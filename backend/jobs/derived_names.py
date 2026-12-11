"""Card names TCGdex doesn't have, worked out from the names it does have.

Two cases, both only for Pokémon cards (never Trainers or Energies, whose
names were translated differently over the years: "Psychic Energy" was both
"Energia Psiche" and "Energia Psico" in Italian):

- Italian names of the EX, Diamond & Pearl, Platinum, HeartGold & SoulSilver
  and Call of Legends series. TCGdex has none, but these cards were printed in
  Italian, and Italian keeps the English names of the Pokémon. A name is
  derived only when it is the plain name of the card's Pokémon, alone or with
  a mark printed the same in Italian (ex, δ, ☆): 'Pikachu', 'Gardevoir ex δ'.
  "Team Aqua's Kyogre", 'Sunny Castform' or 'Entei & Raikou LEGEND' are left
  out, as their Italian wording is not known here.
- English names of Japanese Pokémon cards, so they can be found typing
  'Pikachu': the Japanese name must be the Pokémon's Japanese name, alone or
  with a mark (ex, GX, V, VMAX, VSTAR, …), or Mega + name + ex.

The Pokémon's plain name per National Pokédex number is the most frequent
plain name among the catalog's cards of that one Pokémon. Derived names are
saved with origin = 'derived'; a name from TCGdex always replaces them.

Run from the backend folder (the catalog import runs it at the end too):
    python -m jobs.derived_names
"""

import logging
import re
import sys
from collections import Counter, defaultdict
from collections.abc import Iterable

import psycopg

from app.db import CONNECTION_HINT, connect

log = logging.getLogger("derived_names")

# Series printed in Italian whose names TCGdex lacks.
ITALIAN_SERIES = ("ex", "dp", "pl", "hgss", "col")

# English name = Pokémon + one of these: its Italian name (Italian keeps them).
ITALIAN_MARKS = {
    "": "",
    " ex": " ex",
    " δ": " δ",
    " ex δ": " ex δ",
    " ☆": " ☆",
    " Star": " ☆",  # TCGdex writes the star both ways
    " ☆ δ": " ☆ δ",
    " Star δ": " ☆ δ",
}

# Japanese mark -> English mark.
JAPANESE_MARKS = {
    "": "",
    "ex": " ex",
    "EX": "-EX",
    "GX": "-GX",
    "V": " V",
    "VMAX": " VMAX",
    "VSTAR": " VSTAR",
    "V-UNION": " V-UNION",
    "（デルタ種）": " δ",
}
JAPANESE_MEGA = "メガ"

# A word that makes an English name more than a Pokémon's plain name.
_NOT_PLAIN_WORDS = {
    "ex", "EX", "GX", "V", "VMAX", "VSTAR", "V-UNION", "δ", "☆", "Star", "LV.X", "BREAK",
    "Prime", "LEGEND", "G", "GL", "C", "FB", "4", "◇", "Dark", "Light", "Shining", "Radiant",
    "Alolan", "Galarian", "Hisuian", "Paldean", "Mega", "M", "Team", "Holon's", "Rocket's",
    "&", "Forme", "Form", "Cloak", "Sea", "Prism", "TAG", "TEAM",
}
_NOT_PLAIN_ENDINGS = ("-EX", "-GX", "'s", "’s")
# Katakana (with ー and ・) and the two Nidoran signs: a Japanese plain name.
_JAPANESE_PLAIN = re.compile(r"^[ァ-ヺー・♀♂]+$")


def plain_english(name: str) -> bool:
    """'Pikachu', 'Mr. Mime', 'Nidoran ♀': yes. 'Pikachu ex', "Team Aqua's Kyogre": no."""
    words = name.split()
    if not words:
        return False
    return not any(w in _NOT_PLAIN_WORDS or w.endswith(_NOT_PLAIN_ENDINGS) for w in words)


def plain_japanese(name: str) -> bool:
    """'ピカチュウ': yes. 'ピカチュウex', 'ロケット団のミュウツーex': no."""
    return bool(_JAPANESE_PLAIN.match(name))


def species_names(rows: Iterable[tuple[int, str]], plain) -> dict[int, str]:
    """(dex number, name) of one-Pokémon cards -> the most frequent plain name per number."""
    counts: dict[int, Counter] = defaultdict(Counter)
    for dex, name in rows:
        if dex is not None and name and plain(name):
            counts[dex][name] += 1
    # Most frequent; on a tie, the shortest, then alphabetical: the same every run.
    return {
        dex: min(names.items(), key=lambda item: (-item[1], len(item[0]), item[0]))[0]
        for dex, names in counts.items()
    }


def italian_name(english: str, dex: int, species_en: dict[int, str]) -> str | None:
    """The Italian name of an EX to HGSS Pokémon card, or None if not certain."""
    species = species_en.get(dex)
    # 'Nidoran ♀' in the EX series, 'Nidoran♀' later: the same Pokémon.
    compact = english.replace(" ♀", "♀").replace(" ♂", "♂")
    if not species or not compact.startswith(species):
        return None
    mark = ITALIAN_MARKS.get(compact[len(species) :])
    if mark is None:
        return None
    return english[: len(english) - len(compact) + len(species)] + mark


def english_from_japanese(
    japanese: str, dex: int, species_ja: dict[int, str], species_en: dict[int, str]
) -> str | None:
    """The English name of a Japanese Pokémon card, or None if not certain."""
    ja, en = species_ja.get(dex), species_en.get(dex)
    if not ja or not en:
        return None
    mega = japanese.startswith(JAPANESE_MEGA) and not ja.startswith(JAPANESE_MEGA)
    name = japanese.removeprefix(JAPANESE_MEGA) if mega else japanese
    if not name.startswith(ja):
        return None
    mark = JAPANESE_MARKS.get(name[len(ja) :])
    if mark is None:
        return None
    if not mega:
        return en + mark
    if mark == " ex":  # Mega Evolution series: 'Mega Lucario ex'
        return f"Mega {en} ex"
    if mark == "-EX":  # XY series: 'M Charizard-EX'
        return f"M {en}-EX"
    return None


# ---------------------------------------------------------------------------
# Database
# ---------------------------------------------------------------------------

# One-Pokémon cards and their names from TCGdex, per region and language.
SPECIES_ROWS = """
    SELECT c.dex_ids[1], t.name
    FROM cards c
    JOIN sets s ON s.set_id = c.set_id
    JOIN card_translations t ON t.card_id = c.card_id AND t.lang = %(lang)s AND t.origin = 'tcgdex'
    WHERE c.game = 'pokemon' AND s.region = %(region)s
      AND c.category = 'Pokemon' AND cardinality(c.dex_ids) = 1
"""

# One-Pokémon cards of a region with a name in `from_lang` and none from TCGdex in `to_lang`.
WITHOUT_NAME = """
    SELECT c.card_id, c.dex_ids[1], t.name
    FROM cards c
    JOIN sets s ON s.set_id = c.set_id
    JOIN card_translations t
      ON t.card_id = c.card_id AND t.lang = %(from_lang)s AND t.origin = 'tcgdex'
    WHERE c.game = 'pokemon' AND s.region = %(region)s
      AND (%(series)s::text[] IS NULL OR s.series_id = ANY(%(series)s::text[]))
      AND c.category = 'Pokemon' AND cardinality(c.dex_ids) = 1
      AND NOT EXISTS (
          SELECT 1 FROM card_translations o
          WHERE o.card_id = c.card_id AND o.lang = %(to_lang)s AND o.origin = 'tcgdex'
      )
"""

# A derived name never replaces one from TCGdex.
UPSERT_DERIVED = """
    INSERT INTO card_translations (card_id, lang, name, image_url, origin)
    VALUES (%s, %s, %s, NULL, 'derived')
    ON CONFLICT (card_id, lang) DO UPDATE SET name = EXCLUDED.name
    WHERE card_translations.origin = 'derived'
"""

# Derived names whose card no longer qualifies (TCGdex fixed its name or Pokédex number).
DELETE_DERIVED = """
    DELETE FROM card_translations WHERE card_id = %s AND lang = %s AND origin = 'derived'
"""


def _species(conn: psycopg.Connection, region: str, lang: str, plain) -> dict[int, str]:
    rows = conn.execute(SPECIES_ROWS, {"region": region, "lang": lang}).fetchall()
    return species_names(rows, plain)


def _save(conn: psycopg.Connection, lang: str, found: dict[str, str | None]) -> int:
    with conn.transaction(), conn.cursor() as cur:
        named = [(card_id, lang, name) for card_id, name in found.items() if name]
        unnamed = [(card_id, lang) for card_id, name in found.items() if not name]
        if named:
            cur.executemany(UPSERT_DERIVED, named)
        if unnamed:
            cur.executemany(DELETE_DERIVED, unnamed)
    return len(named)


def derive_italian(conn: psycopg.Connection) -> tuple[int, int]:
    """Italian names for the EX to HGSS series: (named, without a name)."""
    species_en = _species(conn, "intl", "en", plain_english)
    rows = conn.execute(
        WITHOUT_NAME,
        {"region": "intl", "series": list(ITALIAN_SERIES), "from_lang": "en", "to_lang": "it"},
    ).fetchall()
    found = {card_id: italian_name(name, dex, species_en) for card_id, dex, name in rows}
    named = _save(conn, "it", found)
    return named, len(found) - named


def derive_english_for_japanese(conn: psycopg.Connection) -> tuple[int, int]:
    """English names for Japanese Pokémon cards: (named, without a name)."""
    species_en = _species(conn, "intl", "en", plain_english)
    species_ja = _species(conn, "ja", "ja", plain_japanese)
    rows = conn.execute(
        WITHOUT_NAME, {"region": "ja", "series": None, "from_lang": "ja", "to_lang": "en"}
    ).fetchall()
    found = {
        card_id: english_from_japanese(name, dex, species_ja, species_en)
        for card_id, dex, name in rows
    }
    named = _save(conn, "en", found)
    return named, len(found) - named


def derive_names(conn: psycopg.Connection) -> None:
    it_named, it_left = derive_italian(conn)
    log.info("Italian names worked out (EX to HGSS): %d, left without: %d", it_named, it_left)
    en_named, en_left = derive_english_for_japanese(conn)
    log.info("English names of Japanese cards: %d, left without: %d", en_named, en_left)


def main() -> int:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    try:
        conn = connect(autocommit=True)
    except psycopg.OperationalError as error:
        log.error("%s\n%s", CONNECTION_HINT, error)
        return 1
    with conn:
        derive_names(conn)
    return 0


if __name__ == "__main__":
    sys.exit(main())
