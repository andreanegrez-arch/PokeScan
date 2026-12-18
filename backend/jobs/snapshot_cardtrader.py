"""Daily job: save what changed in CardTrader's offers, by condition.

For every CardTrader expansion with cards linked to our catalog
(jobs.import_cardtrader), one marketplace call reads all its offers. They are
summed up, without keeping any single offer or seller, by blueprint, variant
(normal / reverse), first edition, condition and language: lowest price,
"entry" price (median of the 5 cheapest offers, steadier than the lowest),
number of offers and of copies. Offers not in EUR, graded, signed, altered or
sealed are left out.

Only changes are stored (cardtrader_prices, like cardmarket_prices); the view
cardtrader_prices_daily rebuilds any saved day in full. One run a day: a day
already saved is skipped. Expansions CardTrader could not serve are tried
again (--retries, --retry-wait seconds apart); still failing, their prices stay
as last saved and the day is marked incomplete. Then a confirmation: the day
read back from the view must match what was read from CardTrader.

Exit code 0: done; 3: expansions left unread (tried again tomorrow);
4: the confirmation failed; 1: refused, no links yet or no database.

    python -m jobs.snapshot_cardtrader
"""

import argparse
import datetime as dt
import logging
import statistics
import sys
import time
from collections.abc import Callable, Iterable
from dataclasses import dataclass, field
from typing import Any
from zoneinfo import ZoneInfo

import psycopg

from app.db import CONNECTION_HINT, connect
from jobs.cardtrader_api import Get, Refused, SourceUnavailable, getter, token

log = logging.getLogger("snapshot_cardtrader")

DONE, LEFT_FOR_LATER, NOT_CONFIRMED = 0, 3, 4
ITALY = ZoneInfo("Europe/Rome")
CONDITIONS = ("Near Mint", "Slightly Played", "Moderately Played", "Played", "Poor")
ENTRY_OFFERS = 5
BATCH = 5000

# (blueprint_id, variant, first_edition, condition, lang)
Key = tuple[int, str, bool, str, str]
# (low_cents, entry_cents, offers, copies)
Values = tuple[int, int, int, int]


@dataclass
class Day:
    day: dt.date
    expansions: int = 0  # expansions read
    failed: list[str] = field(default_factory=list)
    offers: int = 0  # offers counted
    left_out: int = 0  # offers left out by the filters
    prices: dict[Key, Values] = field(default_factory=dict)
    read_blueprints: set[int] = field(default_factory=set)  # linked blueprints of the expansions read
    changed: int = 0
    removed: int = 0


def _price_cents(offer: dict[str, Any]) -> int | None:
    price = offer.get("price") or {}
    cents = price.get("cents", offer.get("price_cents"))
    currency = price.get("currency") or offer.get("price_currency")
    if currency != "EUR" or not isinstance(cents, int) or cents <= 0:
        return None
    return cents


def offer_key(blueprint_id: int, offer: dict[str, Any]) -> Key | None:
    """Where an offer is counted; None when it is left out."""
    props = offer.get("properties_hash") or {}
    if offer.get("graded") or props.get("signed") or props.get("altered") or props.get("sealed"):
        return None
    condition, lang = props.get("condition"), props.get("pokemon_language")
    if condition not in CONDITIONS or not lang:
        return None
    variant = "reverse" if props.get("pokemon_reverse") else "normal"
    return blueprint_id, variant, bool(props.get("first_edition")), condition, str(lang)


def entry_price(prices: list[int]) -> int:
    """Median of the cheapest ENTRY_OFFERS prices (rounded to the cent)."""
    return round(statistics.median(sorted(prices)[:ENTRY_OFFERS]))


def summarize(offers: Any, linked: set[int]) -> tuple[dict[Key, Values], int, int]:
    """Offers of one expansion (blueprint id -> offers), for the linked blueprints:
    the prices by key; the offers counted; the offers left out."""
    groups: dict[Key, list[tuple[int, int]]] = {}
    counted = left_out = 0
    for blueprint, items in (offers or {}).items():
        if not str(blueprint).isdigit() or int(blueprint) not in linked:
            continue
        for offer in items or []:
            key, cents = offer_key(int(blueprint), offer), _price_cents(offer)
            if key is None or cents is None:
                left_out += 1
                continue
            counted += 1
            groups.setdefault(key, []).append((cents, max(int(offer.get("quantity") or 1), 1)))
    prices = {key: (min(c for c, _ in items), entry_price([c for c, _ in items]), len(items),
                    sum(q for _, q in items))
              for key, items in groups.items()}
    return prices, counted, left_out


def linked_expansions(conn: psycopg.Connection) -> dict[int, tuple[str, set[int]]]:
    """Expansion id -> (name, its blueprints linked to our cards)."""
    found: dict[int, tuple[str, set[int]]] = {}
    for expansion_id, name, blueprint_id in conn.execute(
            "SELECT b.expansion_id, coalesce(e.name, b.expansion_id::text), b.blueprint_id"
            " FROM cardtrader_blueprints b"
            " LEFT JOIN cardtrader_expansions e ON e.expansion_id = b.expansion_id"
            " WHERE EXISTS (SELECT 1 FROM cardtrader_cards c JOIN cards k ON k.card_id = c.card_id"
            "               WHERE c.blueprint_id = b.blueprint_id AND k.game = 'pokemon')"
            " ORDER BY b.expansion_id"):
        found.setdefault(expansion_id, (name, set()))[1].add(blueprint_id)
    return found


def read_day(get: Get, expansions: dict[int, tuple[str, set[int]]], day: dt.date,
             retries: int, retry_wait: int, sleep: Callable[[float], None] = time.sleep) -> Day:
    result = Day(day)
    todo = list(expansions)
    for attempt in range(retries + 1):
        left = []
        for expansion_id in todo:
            name, linked = expansions[expansion_id]
            try:
                offers = get("/marketplace/products", {"expansion_id": expansion_id})
            except SourceUnavailable as error:
                log.warning("%s: %s", name, error)
                left.append(expansion_id)
                continue
            prices, counted, left_out = summarize(offers, linked)
            result.prices.update(prices)
            result.offers += counted
            result.left_out += left_out
            result.read_blueprints |= linked
            result.expansions += 1
        todo = left
        if not todo or attempt == retries:
            break
        log.warning("%d expansions unreadable: trying them again in %d s", len(todo), retry_wait)
        sleep(retry_wait)
    result.failed = [expansions[e][0] for e in todo]
    return result


def latest(conn: psycopg.Connection) -> dict[Key, tuple[Values, bool]]:
    """Latest stored row of every key: its values, and whether still listed."""
    return {
        (b, v, f, c, lang): ((low, entry, offers, copies), listed)
        for b, v, f, c, lang, low, entry, offers, copies, listed in conn.execute(
            "SELECT DISTINCT ON (blueprint_id, variant, first_edition, condition, lang)"
            " blueprint_id, variant, first_edition, condition, lang,"
            " low_cents, entry_cents, offers, copies, listed FROM cardtrader_prices"
            " ORDER BY blueprint_id, variant, first_edition, condition, lang, snapshot_date DESC")
    }


def _insert(conn: psycopg.Connection, rows: list[tuple]) -> None:
    for start in range(0, len(rows), BATCH):
        conn.cursor().executemany(
            "INSERT INTO cardtrader_prices (blueprint_id, variant, first_edition, condition, lang,"
            " snapshot_date, low_cents, entry_cents, offers, copies, listed)"
            " VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
            rows[start:start + BATCH])


def save(conn: psycopg.Connection, result: Day) -> None:
    """Store what changed since the latest saved rows. In the caller's transaction."""
    before = latest(conn)
    changed = [(*key, result.day, *values, True) for key, values in result.prices.items()
               if before.get(key) != (values, True)]
    # On sale until now, in an expansion read today, and gone.
    removed = [(*key, result.day, None, None, None, None, False)
               for key, (_, listed) in before.items()
               if listed and key[0] in result.read_blueprints and key not in result.prices]
    _insert(conn, changed + removed)
    result.changed, result.removed = len(changed), len(removed)
    conn.execute(
        "INSERT INTO cardtrader_runs (snapshot_date, expansions, failed, offers, groups,"
        " changed, removed, complete) VALUES (%s, %s, %s, %s, %s, %s, %s, %s)",
        (result.day, result.expansions, len(result.failed), result.offers, len(result.prices),
         result.changed, result.removed, not result.failed))


def mismatches(conn: psycopg.Connection, result: Day) -> list[Key]:
    """Keys of the expansions read whose prices, read back for the day from the
    view, differ from what CardTrader gave (missing, extra or different)."""
    stored = {
        (b, v, f, c, lang): (low, entry, offers, copies)
        for b, v, f, c, lang, low, entry, offers, copies in conn.execute(
            "SELECT blueprint_id, variant, first_edition, condition, lang,"
            " low_cents, entry_cents, offers, copies FROM cardtrader_prices_daily WHERE day = %s",
            (result.day,))
        if b in result.read_blueprints
    }
    keys = set(stored) | set(result.prices)
    return sorted(k for k in keys if stored.get(k) != result.prices.get(k))


def summary(result: Day, wrong: list[Key]) -> str:
    lines = [
        f"CardTrader prices of {result.day}:",
        f"  expansions read: {result.expansions} of {result.expansions + len(result.failed)}",
        f"  offers counted: {result.offers} (left out: {result.left_out}:"
        " graded, signed, altered, sealed, not in EUR, no condition or language)",
        f"  price rows (card, variant, edition, condition, language): {len(result.prices)}",
        f"  saved: {result.changed} new or changed, {result.removed} no longer on sale",
        f"  confirmed (read back from the database): "
        f"{len(result.prices) - len([k for k in wrong if k in result.prices])} of "
        f"{len(result.prices)}",
        f"  expansions not read, prices kept as last saved: {len(result.failed)}",
    ]
    if result.failed:
        lines.append("    " + ", ".join(result.failed))
    if wrong:
        lines.append("  NOT CONFIRMED: " + ", ".join(map(str, wrong[:20]))
                     + (" ..." if len(wrong) > 20 else ""))
    return "\n".join(lines)


def run(get: Get, retries: int, retry_wait: int, today: dt.date | None = None,
        sleep: Callable[[float], None] = time.sleep) -> int:
    day = today or dt.datetime.now(ITALY).date()
    with connect() as conn:
        if conn.execute("SELECT 1 FROM cardtrader_runs WHERE snapshot_date = %s",
                        (day,)).fetchone():
            log.info("CardTrader prices of %s already saved, nothing to do", day)
            return DONE
        expansions = linked_expansions(conn)
    if not expansions:
        log.error("No CardTrader card linked yet: run jobs.import_cardtrader first")
        return 1
    log.info("%d expansions with linked cards", len(expansions))
    result = read_day(get, expansions, day, retries, retry_wait, sleep)
    with connect() as conn:
        save(conn, result)
        conn.commit()
    with connect() as conn:
        wrong = mismatches(conn, result)
    print(summary(result, wrong))
    if wrong:
        return NOT_CONFIRMED
    return LEFT_FOR_LATER if result.failed else DONE


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--retries", type=int, default=2,
                        help="times to try again the expansions CardTrader could not serve")
    parser.add_argument("--retry-wait", type=int, default=600, metavar="SECONDS",
                        help="wait before trying them again (default 600)")
    args = parser.parse_args(argv)
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    api_token = token()
    if not api_token:
        log.error("CARDTRADER_TOKEN is not set: add it to /opt/pokescan/.env")
        return 1
    try:
        return run(getter(api_token), args.retries, args.retry_wait)
    except Refused as error:
        log.error("%s", error)
        return 1
    except psycopg.OperationalError as error:
        log.error("%s\n%s", CONNECTION_HINT, error)
        return 1


if __name__ == "__main__":
    sys.exit(main())
