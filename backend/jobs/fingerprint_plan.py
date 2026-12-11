"""Which cards still have no fingerprint, and where their picture comes from.

Kept apart from jobs/build_fingerprints.py (no OpenCV here), so the weekly
plan can be checked on any machine.

A card is fingerprinted when its edition's file (fingerprints/<set_id>.sqlite)
has a printing of it. The catalog's international Pokémon cards with a name
from TCGdex in English or Italian are the ones to fingerprint: Japanese sets
are left out (the scan does not look for them), and a card without such a name
could not be named by the scan anyway.

Pictures: pokemontcg.io's, as always; for a card it doesn't list (trainer
kits, McDonald's, the newest promos), TCGdex's picture of the same card (any
language: the illustration is the same).
"""

import sqlite3
from pathlib import Path

import psycopg

TCGDEX_HOST = "assets.tcgdex.net"
TCGDEX_PICTURE = "/high.png"  # lossless, TCGdex's largest
TCGDEX_SOURCE = "TCGdex"

# The cards to fingerprint, editions in release order.
CATALOG_CARDS = """
    SELECT s.set_id, c.card_id
    FROM cards c
    JOIN sets s ON s.set_id = c.set_id
    WHERE c.game = 'pokemon' AND s.region = 'intl'
      AND EXISTS (
          SELECT 1 FROM card_translations t
          WHERE t.card_id = c.card_id AND t.lang IN ('en', 'it') AND t.origin = 'tcgdex'
      )
    ORDER BY s.release_date NULLS LAST, s.set_id, c.card_id
"""


def fingerprinted(path: Path, set_id: str) -> set[str]:
    """Card ids of the edition's printings in its file (none if there is no file)."""
    if not path.exists():
        return set()
    db = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
    try:
        return {row[0] for row in db.execute(
            "SELECT DISTINCT card_id FROM printings WHERE set_id = ?", (set_id,))}
    except sqlite3.Error:
        return set()  # unreadable: as if missing
    finally:
        db.close()


def missing_cards(conn: psycopg.Connection, folder: Path) -> dict[str, list[str]]:
    """Edition -> its cards without a fingerprint, editions in release order."""
    wanted: dict[str, list[str]] = {}
    for set_id, card_id in conn.execute(CATALOG_CARDS).fetchall():
        wanted.setdefault(set_id, []).append(card_id)
    missing: dict[str, list[str]] = {}
    for set_id, card_ids in wanted.items():
        done = fingerprinted(folder / f"{set_id}.sqlite", set_id)
        if left := [c for c in card_ids if c not in done]:
            missing[set_id] = left
    return missing


def tcgdex_picture(image_url: str | None) -> str | None:
    """TCGdex's picture of a card from the catalog's image base URL."""
    if not image_url or not image_url.startswith(f"https://{TCGDEX_HOST}/"):
        return None
    return image_url.rstrip("/") + TCGDEX_PICTURE


def choose_picture(source_url: str | None, image_url: str | None) -> tuple[str | None, str | None]:
    """(picture URL, where from): pokemontcg.io's first, else TCGdex's."""
    if source_url:
        return source_url, "pokemontcg.io"
    if picture := tcgdex_picture(image_url):
        return picture, TCGDEX_SOURCE
    return None, None
