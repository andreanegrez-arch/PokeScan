"""Japanese sets in the catalog's lookups: marked (JP), listed after the
international sets, and left out of the scan's code lookup (a Japanese 001/078
must not be taken for an international card with the same code)."""

from app import catalog
from app.codes import parse_code


def add(db, set_id, region, released, cards, total=78, code=None):
    db.execute(
        "INSERT INTO sets (set_id, region, official_count, abbreviation, release_date)"
        " VALUES (%s, %s, %s, %s, %s)",
        (set_id, region, total, code, released),
    )
    db.execute("INSERT INTO set_translations (set_id, lang, name) VALUES (%s, %s, %s)",
               (set_id, "ja" if region == "ja" else "en", f"Set {set_id}"))
    for number, names in cards:
        card_id = f"{set_id}-{number}"
        db.execute("INSERT INTO cards (card_id, set_id, local_number) VALUES (%s, %s, %s)",
                   (card_id, set_id, number))
        for lang, name in names.items():
            db.execute("INSERT INTO card_translations (card_id, lang, name) VALUES (%s, %s, %s)",
                       (card_id, lang, name))


def catalog_with_a_japanese_set(db):
    add(db, "intl1", "intl", "2020-01-01", [("1", {"en": "Pikachu"})])
    add(db, "ja:SV1S", "ja", "2023-01-20", [("001", {"ja": "ピカチュウ", "en": "Pikachu"})])
    db.commit()


def ids(results):
    return [card.card_id for card in results]


def test_the_scan_reads_international_sets_only(db):
    catalog_with_a_japanese_set(db)
    code = parse_code("001/078")

    assert ids(catalog.search_by_code(db, code, "it", 10, intl_only=True)) == ["intl1-1"]
    # Typed in the search: both, international first even though older.
    assert ids(catalog.search_by_code(db, code, "it", 10)) == ["intl1-1", "ja:SV1S-001"]


def test_japanese_sets_are_marked_and_listed_after_international_ones(db):
    catalog_with_a_japanese_set(db)

    results = catalog.search_by_name(db, "Pikachu", "it", 10)
    assert ids(results) == ["intl1-1", "ja:SV1S-001"]
    assert [card.set_name for card in results] == ["Set intl1", "Set ja:SV1S (JP)"]
    # Found by its Japanese name too.
    assert ids(catalog.search_by_name(db, "ピカチュウ", "it", 10)) == ["ja:SV1S-001"]
