"""Rows shared by every game's importer, and how they are saved."""

import datetime as dt
from dataclasses import dataclass, field
from typing import Any


@dataclass
class Catalog:
    game: str
    # set_id -> (set_id, series_id, series_name, abbreviation, official_count,
    #            total_count, symbol_url, release_date, game)
    sets: dict[str, tuple] = field(default_factory=dict)
    set_translations: list[tuple] = field(default_factory=list)   # (set_id, lang, name, logo_url)
    # card_id -> (card_id, set_id, local_number, rarity, illustrator,
    #             cardmarket_id, printed_code, game)
    cards: dict[str, tuple] = field(default_factory=dict)
    card_translations: list[tuple] = field(default_factory=list)  # (card_id, lang, name, image_url)
    # card_id -> the card's id at the catalogue's source (Scryfall's id for
    # Magic): what CardTrader's blueprints give besides the Cardmarket id
    source_ids: dict[str, str] = field(default_factory=dict)
    # card_id -> the printing's border colour (Magic: black, white, borderless…):
    # tells reprints apart, such as white-bordered core sets
    borders: dict[str, str] = field(default_factory=dict)
    # card_id -> what sets the printing apart ('showcase,etched'), '' for none
    tags: dict[str, str] = field(default_factory=dict)
    skipped: int = 0  # entries without what a card needs (set, number)


def as_date(value: Any) -> dt.date | None:
    try:
        return dt.date.fromisoformat(str(value)[:10]) if value else None
    except ValueError:
        return None


def as_int(value: Any) -> int | None:
    try:
        return int(value)
    except (TypeError, ValueError):
        return None


UPSERT_SET = """
    INSERT INTO sets (set_id, series_id, series_name, abbreviation, official_count,
                      total_count, symbol_url, release_date, game)
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)
    ON CONFLICT (set_id) DO UPDATE SET
        series_id = EXCLUDED.series_id, series_name = EXCLUDED.series_name,
        abbreviation = EXCLUDED.abbreviation, official_count = EXCLUDED.official_count,
        total_count = EXCLUDED.total_count, symbol_url = EXCLUDED.symbol_url,
        release_date = EXCLUDED.release_date, game = EXCLUDED.game
"""
UPSERT_SET_TRANSLATION = """
    INSERT INTO set_translations (set_id, lang, name, logo_url) VALUES (%s, %s, %s, %s)
    ON CONFLICT (set_id, lang) DO UPDATE SET name = EXCLUDED.name, logo_url = EXCLUDED.logo_url
"""
UPSERT_CARD = """
    INSERT INTO cards (card_id, set_id, local_number, rarity, illustrator,
                       cardmarket_id, printed_code, game, details_fetched_at)
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s, now())
    ON CONFLICT (card_id) DO UPDATE SET
        set_id = EXCLUDED.set_id, local_number = EXCLUDED.local_number,
        rarity = EXCLUDED.rarity, illustrator = EXCLUDED.illustrator,
        cardmarket_id = COALESCE(EXCLUDED.cardmarket_id, cards.cardmarket_id),
        printed_code = EXCLUDED.printed_code, game = EXCLUDED.game,
        details_fetched_at = now()
"""
UPSERT_CARD_TRANSLATION = """
    INSERT INTO card_translations (card_id, lang, name, image_url) VALUES (%s, %s, %s, %s)
    ON CONFLICT (card_id, lang) DO UPDATE SET name = EXCLUDED.name, image_url = EXCLUDED.image_url
"""


def save(conn: Any, catalog: Catalog) -> None:
    """Upsert every row, in the caller's transaction (psycopg connection)."""
    with conn.cursor() as cur:
        cur.executemany(UPSERT_SET, list(catalog.sets.values()))
        cur.executemany(UPSERT_SET_TRANSLATION, catalog.set_translations)
        cur.executemany(UPSERT_CARD, list(catalog.cards.values()))
        cur.executemany(UPSERT_CARD_TRANSLATION, catalog.card_translations)
        cur.executemany("UPDATE cards SET source_id = %s WHERE card_id = %s AND source_id IS DISTINCT FROM %s",
                        [(sid, cid, sid) for cid, sid in catalog.source_ids.items()])
        cur.executemany("UPDATE cards SET border_color = %s WHERE card_id = %s AND border_color IS DISTINCT FROM %s",
                        [(b, cid, b) for cid, b in catalog.borders.items()])
        cur.executemany("UPDATE cards SET print_tags = %s WHERE card_id = %s AND print_tags IS DISTINCT FROM %s",
                        [(t or None, cid, t or None) for cid, t in catalog.tags.items()])
