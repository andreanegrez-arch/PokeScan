"""Import the catalog of a game other than Pokémon (Cardoscope Business).

    python -m jobs.import_game_catalog --game magic
    python -m jobs.import_game_catalog --game yugioh --dry-run

Pokémon keeps its own job (jobs.import_catalog, from TCGdex). Games whose
status is 'planned' have no importer yet and are refused. The import is
safe to run again: rows are updated in place.
"""

import argparse
import logging
import sys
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


def build_magic(client: httpx.Client, with_italian: bool) -> common.Catalog:
    index = fetch(client, scryfall.BULK_INDEX)
    cards = fetch(client, scryfall.bulk_url(index, "default_cards"))
    if with_italian:
        cards += [c for c in fetch(client, scryfall.bulk_url(index, "all_cards")) if c.get("lang") == "it"]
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
