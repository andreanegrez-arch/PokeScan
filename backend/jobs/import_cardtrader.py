"""Weekly job: link CardTrader's items (blueprints) to our cards, game by game.

For each game (Pokémon and Magic; --game for one), reads CardTrader's
expansions of that game and, for each, its blueprints; a blueprint whose
Cardmarket id is one of our cards' of that game becomes a link
(cardtrader_cards). The links serve the shops' CardTrader listings
(account/src/biz/cardtrader.php) and, for Pokémon only, the daily prices
(jobs.snapshot_cardtrader). Boosters, boxes and accessories match no card and are not
kept. A blueprint standing for several of our cards, or a card with several
blueprints, is marked shared: its condition prices are uncertain. A Magic
blueprint also carries the printing's Scryfall id: when it is one of our
cards' (cards.source_id), the link is exact, to that card alone, and the
card keeps no other link.

An expansion CardTrader could not serve (see jobs.cardtrader_api) is tried
again after --retry-wait seconds, --retries times; its old links stay as they
were. Exit code 0: done; 3: expansions left for the next run; 1: refused or
no database.

Run on the server after the weekly catalog import (deploy/pokescan.cron):
    python -m jobs.import_cardtrader [--game magic]
"""

import argparse
import logging
import sys
import time
from collections import defaultdict
from collections.abc import Callable, Iterable
from dataclasses import dataclass, field
from typing import Any

import psycopg

from app.db import CONNECTION_HINT, connect
from jobs.cardtrader_api import (GAMES, Get, Refused, SourceUnavailable, cardmarket_ids,
                                 game_expansions, game_ids, getter, token)

log = logging.getLogger("import_cardtrader")

DONE, LEFT_FOR_LATER = 0, 3
GAME_NAMES = {"pokemon": "Pokémon", "magic": "Magic"}


@dataclass
class Linking:
    game: str = "pokemon"
    expansions: int = 0  # the game's expansions at CardTrader
    read: int = 0  # of which read this run
    failed: list[str] = field(default_factory=list)  # names of those that could not be read
    blueprints: int = 0  # blueprints in the expansions read
    linked: int = 0  # of which linked to our cards
    cards: int = 0  # our cards with a blueprint (all expansions)
    with_cardmarket_id: int = 0  # our cards of the game having a Cardmarket id
    shared: int = 0  # links marked shared
    exact: int = 0  # links by the printing's own id (Scryfall's)


def read_blueprints(get: Get, expansions: list[dict[str, Any]], retries: int, retry_wait: int,
                    sleep: Callable[[float], None] = time.sleep
                    ) -> tuple[dict[int, list[dict[str, Any]]], list[dict[str, Any]]]:
    """Blueprints per expansion id; the expansions still unreadable after the retries."""
    found: dict[int, list[dict[str, Any]]] = {}
    todo = list(expansions)
    for attempt in range(retries + 1):
        left = []
        for expansion in todo:
            try:
                found[expansion["id"]] = get("/blueprints/export",
                                             {"expansion_id": expansion["id"]}) or []
            except SourceUnavailable as error:
                log.warning("%s: %s", expansion.get("name"), error)
                left.append(expansion)
        todo = left
        if not todo or attempt == retries:
            break
        log.warning("%d expansions unreadable: trying them again in %d s", len(todo), retry_wait)
        sleep(retry_wait)
    return found, todo


def our_cards(conn: psycopg.Connection, game: str = "pokemon") -> dict[int, list[str]]:
    """Our cards of one game by Cardmarket id."""
    cards: dict[int, list[str]] = defaultdict(list)
    for card_id, cm_id in conn.execute(
            "SELECT card_id, cardmarket_id FROM cards"
            " WHERE game = %s AND cardmarket_id IS NOT NULL ORDER BY card_id", (game,)):
        cards[cm_id].append(card_id)
    return cards


def our_source_ids(conn: psycopg.Connection, game: str) -> dict[str, str]:
    """Our cards of one game by their id at the catalogue's source (Scryfall's)."""
    return {source_id: card_id for card_id, source_id in conn.execute(
        "SELECT card_id, source_id FROM cards WHERE game = %s AND source_id IS NOT NULL", (game,))}


def links(blueprints: Iterable[dict[str, Any]], cards: dict[int, list[str]],
          by_source: dict[str, str] | None = None) -> dict[int, tuple[list[str], bool]]:
    """Blueprint id -> (our cards it stands for, exact): by the printing's own
    id when we have it, else by Cardmarket id (only blueprints standing for some)."""
    found = {}
    for blueprint in blueprints:
        exact = (by_source or {}).get(str(blueprint.get("scryfall_id") or ""))
        if exact:
            found[blueprint["id"]] = ([exact], True)
            continue
        ids = sorted({c for cm in cardmarket_ids(blueprint) for c in cards.get(cm, [])})
        if ids:
            found[blueprint["id"]] = (ids, False)
    return found


def save(conn: psycopg.Connection, expansions: list[dict[str, Any]],
         found: dict[int, list[dict[str, Any]]], cards: dict[int, list[str]],
         game: str = "pokemon", by_source: dict[str, str] | None = None) -> Linking:
    """Store the game's expansions, and replace the links of those read. In
    the caller's transaction."""
    report = Linking(game=game, expansions=len(expansions), read=len(found))
    conn.cursor().executemany(
        "INSERT INTO cardtrader_expansions (expansion_id, code, name, game) VALUES (%s, %s, %s, %s)"
        " ON CONFLICT (expansion_id) DO UPDATE SET code = EXCLUDED.code, name = EXCLUDED.name,"
        " game = EXCLUDED.game, updated_at = now()",
        [(e["id"], e.get("code"), e.get("name") or "?", game) for e in expansions])
    for expansion_id, blueprints in found.items():
        linked = links(blueprints, cards, by_source)
        report.blueprints += len(blueprints)
        report.linked += len(linked)
        kept = [b for b in blueprints if b["id"] in linked]
        conn.execute("DELETE FROM cardtrader_cards WHERE blueprint_id IN"
                     " (SELECT blueprint_id FROM cardtrader_blueprints WHERE expansion_id = %s)",
                     (expansion_id,))
        conn.execute("DELETE FROM cardtrader_blueprints WHERE expansion_id = %s"
                     " AND NOT (blueprint_id = ANY(%s::int[]))",
                     (expansion_id, [b["id"] for b in kept]))
        conn.cursor().executemany(
            "INSERT INTO cardtrader_blueprints (blueprint_id, expansion_id, name, cardmarket_ids)"
            " VALUES (%s, %s, %s, %s::int[]) ON CONFLICT (blueprint_id) DO UPDATE SET"
            " expansion_id = EXCLUDED.expansion_id, name = EXCLUDED.name,"
            " cardmarket_ids = EXCLUDED.cardmarket_ids, updated_at = now()",
            [(b["id"], expansion_id, b.get("name") or "?", cardmarket_ids(b)) for b in kept])
        conn.cursor().executemany(
            "INSERT INTO cardtrader_cards (card_id, blueprint_id, exact) VALUES (%s, %s, %s)"
            " ON CONFLICT (card_id, blueprint_id) DO UPDATE SET exact = EXCLUDED.exact",
            [(card_id, blueprint_id, exact) for blueprint_id, (ids, exact) in linked.items()
             for card_id in ids])
        conn.execute("UPDATE cardtrader_expansions SET blueprints = %s, linked = %s,"
                     " updated_at = now() WHERE expansion_id = %s",
                     (len(blueprints), len(linked), expansion_id))
    # A card linked exactly keeps that link alone.
    conn.execute(
        "DELETE FROM cardtrader_cards f WHERE NOT f.exact AND EXISTS"
        " (SELECT 1 FROM cardtrader_cards e WHERE e.card_id = f.card_id AND e.exact)")
    # Shared, over every expansion: a blueprint with several cards, a card with several blueprints.
    conn.execute(
        "UPDATE cardtrader_cards c SET shared ="
        " (SELECT count(*) FROM cardtrader_cards o WHERE o.blueprint_id = c.blueprint_id) > 1"
        " OR (SELECT count(*) FROM cardtrader_cards o WHERE o.card_id = c.card_id) > 1")
    report.cards, report.shared, report.exact = conn.execute(
        "SELECT count(DISTINCT l.card_id), count(*) FILTER (WHERE l.shared), count(*) FILTER (WHERE l.exact)"
        " FROM cardtrader_cards l JOIN cards c ON c.card_id = l.card_id WHERE c.game = %s", (game,)
    ).fetchone()
    report.with_cardmarket_id = sum(len(ids) for ids in cards.values())
    return report


def summary(report: Linking) -> str:
    lines = [
        f"== {GAME_NAMES.get(report.game, report.game)}",
        f"CardTrader expansions: {report.expansions}, read {report.read}",
        f"Blueprints read: {report.blueprints}, linked to our cards: {report.linked}"
        " (the others are boosters, boxes, accessories or cards we don't have)",
        f"Our cards with a CardTrader blueprint: {report.cards}"
        f" (our cards with a Cardmarket id: {report.with_cardmarket_id})",
        f"Exact links (by the printing's Scryfall id): {report.exact}",
        f"Shared links (condition prices uncertain): {report.shared}",
        f"Expansions not read, left for the next run: {len(report.failed)}",
    ]
    if report.failed:
        lines.append("  " + ", ".join(report.failed))
    return "\n".join(lines)


def run(get: Get, retries: int, retry_wait: int,
        sleep: Callable[[float], None] = time.sleep, games: list[str] | None = None) -> int:
    """Each game in turn, each saved on its own: a game CardTrader could not
    serve leaves the other's links done."""
    games = games or list(GAMES)
    ids = game_ids(get, games)
    left = False
    for game in games:
        expansions = game_expansions(get, ids[game])
        log.info("%d %s expansions at CardTrader", len(expansions), GAME_NAMES.get(game, game))
        found, failed = read_blueprints(get, expansions, retries, retry_wait, sleep)
        with connect() as conn:
            report = save(conn, expansions, found, our_cards(conn, game), game,
                          our_source_ids(conn, game))
            conn.commit()
        report.failed = [e.get("name") or str(e["id"]) for e in failed]
        print(summary(report))
        left = left or bool(failed)
    return LEFT_FOR_LATER if left else DONE


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--retries", type=int, default=2,
                        help="times to try again the expansions CardTrader could not serve")
    parser.add_argument("--retry-wait", type=int, default=600, metavar="SECONDS",
                        help="wait before trying them again (default 600)")
    parser.add_argument("--game", choices=sorted(GAMES), action="append",
                        help="link this game only (may be given twice; default: every game)")
    args = parser.parse_args(argv)
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    api_token = token()
    if not api_token:
        log.error("CARDTRADER_TOKEN is not set: add it to /opt/pokescan/.env")
        return 1
    try:
        return run(getter(api_token), args.retries, args.retry_wait, games=args.game)
    except Refused as error:
        log.error("%s", error)
        return 1
    except SourceUnavailable as error:  # the list of expansions itself
        log.error("CardTrader unreachable, nothing changed: %s", error)
        return LEFT_FOR_LATER
    except psycopg.OperationalError as error:
        log.error("%s\n%s", CONNECTION_HINT, error)
        return 1


if __name__ == "__main__":
    sys.exit(main())
