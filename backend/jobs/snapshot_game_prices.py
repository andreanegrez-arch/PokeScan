"""Daily job: save what changed in another game's Cardmarket price guide.

Same rules as jobs.snapshot_prices (Pokémon), into game_prices and
game_price_runs, keyed by game: each game has its own file, so a product
missing from one file says nothing about the other games.

    python -m jobs.snapshot_game_prices --game magic
    python -m jobs.snapshot_game_prices --game yugioh --dry-run

Refused for a game whose Cardmarket id is not verified (see app/games).
"""

import argparse
import datetime as dt
import logging
import sys

import psycopg
from psycopg import sql

from app.db import CONNECTION_HINT, connect
from app.games import get_game
from jobs.snapshot_prices import (
    COLUMNS, COMPARED_COLUMNS, STORED_COLUMNS, SnapshotResult, _columns, created_at,
    download_price_guide, to_rows,
)

log = logging.getLogger("snapshot_game_prices")
# Each game's file is smaller than Pokémon's: refuse only clearly broken files.
MIN_EXPECTED_PRODUCTS = 1_000


def latest_saved_day(conn: psycopg.Connection, game: str) -> dt.date | None:
    return conn.execute(
        "SELECT max(snapshot_date) FROM game_price_runs WHERE game = %s", (game,)
    ).fetchone()[0]


def save_snapshot(conn: psycopg.Connection, game: str, created: dt.datetime, rows: list) -> SnapshotResult:
    """Store what changed since the game's latest saved day (caller's transaction)."""
    day = created.date()
    conn.execute(
        "CREATE TEMP TABLE staging (LIKE cardmarket_prices INCLUDING DEFAULTS) ON COMMIT DROP"
    )
    copy_sql = sql.SQL("COPY staging ({}) FROM STDIN").format(_columns(COLUMNS))
    with conn.cursor() as cur, cur.copy(copy_sql) as copy:
        for row in rows:
            copy.write_row(row)
    conn.execute(
        "CREATE TEMP TABLE latest ON COMMIT DROP AS"
        " SELECT DISTINCT ON (id_product) * FROM game_prices WHERE game = %s"
        " ORDER BY id_product, snapshot_date DESC",
        (game,),
    )
    changed = conn.execute(
        sql.SQL(
            "INSERT INTO game_prices (game, {stored})"
            " SELECT %s, {staged} FROM staging s"
            " LEFT JOIN latest l ON l.id_product = s.id_product"
            " WHERE l.id_product IS NULL"
            " OR ROW({latest_values}) IS DISTINCT FROM ROW({staged_values})"
        ).format(
            stored=_columns(STORED_COLUMNS),
            staged=_columns(STORED_COLUMNS, "s"),
            latest_values=_columns(COMPARED_COLUMNS, "l"),
            staged_values=_columns(COMPARED_COLUMNS, "s"),
        ),
        (game,),
    ).rowcount
    removed = conn.execute(
        "INSERT INTO game_prices (game, id_product, id_category, snapshot_date, listed)"
        " SELECT %s, l.id_product, l.id_category, %s, false FROM latest l"
        " WHERE l.listed AND NOT EXISTS (SELECT 1 FROM staging s WHERE s.id_product = l.id_product)",
        (game, day),
    ).rowcount
    conn.execute(
        "INSERT INTO game_price_runs (game, snapshot_date, created_at, products, changed, removed)"
        " VALUES (%s, %s, %s, %s, %s, %s)",
        (game, day, created, len(rows), changed, removed),
    )
    return SnapshotResult(day, len(rows), changed, removed)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--game", required=True)
    parser.add_argument("--dry-run", action="store_true")
    args = parser.parse_args(argv)
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    game = get_game(args.game)
    if game.id == "pokemon":
        log.error("Pokémon has its own job: python -m jobs.snapshot_prices")
        return 2
    if not game.cardmarket_id_verified or game.price_guide_url is None:
        log.error("%s: Cardmarket game id not verified, see app/games/%s.py", game.name, game.id)
        return 2

    guide = download_price_guide(game.price_guide_url)
    created = created_at(guide)
    rows = to_rows(guide)
    log.info("%s price guide created at %s: %d products", game.name, guide["createdAt"], len(rows))
    if len(rows) < MIN_EXPECTED_PRODUCTS:
        log.error("Only %d products: not saving", len(rows))
        return 1
    if args.dry_run:
        return 0
    try:
        conn = connect()
    except psycopg.OperationalError as error:
        log.error("%s\n%s", CONNECTION_HINT, error)
        return 1
    with conn:
        last = latest_saved_day(conn, game.id)
        if last is not None and created.date() <= last:
            log.info("%s: prices of %s already saved", game.name, created.date())
            return 0
        result = save_snapshot(conn, game.id, created, rows)
    log.info("%s: saved %s, %d products, %d changed, %d no longer listed",
             game.name, result.day, result.products, result.changed, result.removed)
    return 0


if __name__ == "__main__":
    sys.exit(main())
