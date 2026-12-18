"""Import the catalog of a game other than Pokémon (Cardoscope Business).

    python -m jobs.import_game_catalog --game magic
    python -m jobs.import_game_catalog --game yugioh --dry-run

Pokémon keeps its own job (jobs.import_catalog, from TCGdex). Games whose
status is 'planned' have no importer yet and are refused. The import is
safe to run again: rows are updated in place.
"""

import argparse
import json
import logging
import sys
import zlib
from collections.abc import Iterator
from typing import Any

import httpx

from app.games import get_game
from jobs.catalogs import cardmarket, common, scryfall, ygoprodeck

log = logging.getLogger("import_game_catalog")
TIMEOUT = httpx.Timeout(30, read=300)
HEADERS = {"User-Agent": "Cardoscope/1.0 (info@cardoscope.app)", "Accept": "application/json"}


def fetch(client: httpx.Client, url: str, **params: Any) -> Any:
    response = client.get(url, params=params or None)
    response.raise_for_status()
    return response.json()


def stream_array(client: httpx.Client, url: str) -> Iterator[Any]:
    """The items of a JSON array, one at a time, as they arrive.

    Scryfall's bulk files are big (default_cards about 500 MB, all_cards a
    few GB): read whole, they would not fit in the server's memory.
    """
    decoder = json.JSONDecoder()
    with client.stream("GET", url) as response:
        response.raise_for_status()
        buffer, opened = "", False
        for chunk in response.iter_text():
            buffer += chunk
            pos = 0
            while True:
                while pos < len(buffer) and buffer[pos] in " \t\r\n,":
                    pos += 1
                if pos >= len(buffer):
                    break
                if not opened:
                    if buffer[pos] != "[":
                        raise ValueError("not a JSON array")
                    opened, pos = True, pos + 1
                    continue
                if buffer[pos] == "]":
                    return
                try:
                    item, end = decoder.raw_decode(buffer, pos)
                except json.JSONDecodeError:
                    break  # the item goes on in the next chunk
                yield item
                pos = end
            buffer = buffer[pos:]
    if opened:
        raise ValueError("the JSON array ends early")


def magic_file(client: httpx.Client, index: dict[str, Any], kind: str) -> Iterator[Any]:
    """The cards of one of Scryfall's bulk files, one at a time (asking the item's own page when the index leaves the address out)."""
    item = scryfall.bulk_item(index, kind)
    found = scryfall.download(item)
    if found is None and isinstance(item.get("uri"), str):
        item = fetch(client, item["uri"])
        found = scryfall.download(item)
    if found is None:
        raise ValueError(f"Scryfall's {kind!r} item has no download address (keys: {sorted(item)})")
    url, form = found
    log.info("Scryfall %s (%s): %s", kind, form, url)
    return stream_lines(client, url) if form == "jsonl" else stream_array(client, url)


def stream_lines(client: httpx.Client, url: str) -> Iterator[Any]:
    """The items of a JSON Lines file (one JSON value per line), as they
    arrive; also when the file itself is gzip-compressed."""
    with client.stream("GET", url) as response:
        response.raise_for_status()
        inflate = None
        head = b""  # the first two bytes say whether the file itself is gzip
        pending = b""
        for chunk in response.iter_bytes():
            if head is not None:
                head += chunk
                if len(head) < 2:
                    continue
                chunk, head = head, None
                if chunk[:2] == b"\x1f\x8b":  # a .gz file, not just a compressed transfer
                    inflate = zlib.decompressobj(16 + zlib.MAX_WBITS)
            if inflate is not None:
                chunk = inflate.decompress(chunk)
            pending += chunk
            *lines, pending = pending.split(b"\n")
            for line in lines:
                if line.strip():
                    yield json.loads(line)
        if head:
            pending += head
        if inflate is not None:
            pending += inflate.flush()
        for line in pending.split(b"\n"):
            if line.strip():
                yield json.loads(line)


def build_magic(client: httpx.Client, with_italian: bool) -> common.Catalog:
    index = fetch(client, scryfall.BULK_INDEX)
    cards: Iterator[Any] = magic_file(client, index, "default_cards")
    if with_italian:
        italian = (c for c in magic_file(client, index, "all_cards") if c.get("lang") == "it")
        cards = (card for part in (cards, italian) for card in part)
    return scryfall.build(cards)


def build_yugioh(client: httpx.Client, product_list_url: str | None) -> common.Catalog:
    cards_en = fetch(client, ygoprodeck.API)["data"]
    cards_it = fetch(client, ygoprodeck.API, language="it").get("data", [])
    catalog = ygoprodeck.build(cards_en, ygoprodeck.italian_names(cards_it))
    if product_list_url:
        names = {row[0]: row[2] for row in catalog.card_translations if row[1] == "en"}
        joined = cardmarket.join_ids(catalog.cards, names, fetch(client, product_list_url))
        log.info("Cardmarket ids joined by name: %d of %d cards", joined, len(catalog.cards))
    return catalog


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--game", required=True, choices=["magic", "yugioh"])
    parser.add_argument("--dry-run", action="store_true", help="download and build, save nothing")
    parser.add_argument("--italian", action="store_true", help="Magic: also read Italian printings (large)")
    args = parser.parse_args(argv)
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    game = get_game(args.game)
    with httpx.Client(timeout=TIMEOUT, headers=HEADERS, follow_redirects=True) as client:
        if game.id == "magic":
            catalog = build_magic(client, args.italian)
        else:
            url = game.product_list_url if game.cardmarket_id_verified else None
            catalog = build_yugioh(client, url)
    log.info("%s: %d sets, %d cards (%d entries skipped)",
             game.name, len(catalog.sets), len(catalog.cards), catalog.skipped)
    with_cardmarket = sum(1 for row in catalog.cards.values() if row[5])
    log.info("with a Cardmarket id: %d of %d cards", with_cardmarket, len(catalog.cards))
    for row in list(catalog.cards.values())[:: max(1, len(catalog.cards) // 3)][:3]:
        log.info("sample: %s", row)
    if args.dry_run:
        return 0

    from app.db import CONNECTION_HINT, connect  # needs the app's settings

    try:
        conn = connect()
    except Exception as error:  # psycopg.OperationalError
        log.error("%s\n%s", CONNECTION_HINT, error)
        return 1
    with conn, conn.transaction():
        common.save(conn, catalog)
    log.info("Saved.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
