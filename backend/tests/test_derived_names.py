"""Tests of the names worked out from the catalog (jobs/derived_names.py).

The pure rules first, then the database: Italian names of EX to HGSS Pokémon,
English names of Japanese Pokémon cards, and a name from TCGdex always winning.
"""

from jobs.derived_names import (
    derive_english_for_japanese,
    derive_italian,
    english_from_japanese,
    italian_name,
    plain_english,
    plain_japanese,
    species_names,
)

SPECIES_EN = {25: "Pikachu", 282: "Gardevoir", 382: "Kyogre", 29: "Nidoran♀", 351: "Castform",
              150: "Mewtwo", 448: "Lucario", 6: "Charizard", 154: "Meganium"}
SPECIES_JA = {25: "ピカチュウ", 282: "サーナイト", 150: "ミュウツー", 448: "ルカリオ", 6: "リザードン",
              154: "メガニウム"}


# ---------------------------------------------------------------------------
# Rules
# ---------------------------------------------------------------------------


def test_plain_names_are_a_pokemon_alone():
    assert all(map(plain_english, ["Pikachu", "Mr. Mime", "Nidoran♀", "Mime Jr."]))
    assert not any(map(plain_english, [
        "Pikachu ex", "Charizard-GX", "Team Aqua's Kyogre", "Kyogre ☆", "Dratini δ",
        "Entei & Raikou LEGEND", "Alolan Vulpix", "Arceus LV.X", "Burmy Sandy Cloak", "",
    ]))
    assert plain_japanese("ピカチュウ") and plain_japanese("ニドラン♀")
    assert not any(map(plain_japanese, ["ピカチュウex", "ロケット団のミュウツーex", "アローラ ロコン", "Mareep"]))


def test_the_species_name_is_the_most_frequent_plain_name():
    rows = [(448, "Cynthia's Garchomp ex"), (448, "Cynthia's Garchomp ex"), (448, "Cynthia's Garchomp ex"),
            (448, "Garchomp"), (448, "Garchomp"), (25, "Pikachu"), (25, "Pikachu ex"), (None, "Zorua")]
    assert species_names(rows, plain_english) == {448: "Garchomp", 25: "Pikachu"}


def test_italian_names_keep_the_pokemon_and_its_printed_marks():
    assert italian_name("Pikachu", 25, SPECIES_EN) == "Pikachu"
    assert italian_name("Gardevoir ex δ", 282, SPECIES_EN) == "Gardevoir ex δ"
    assert italian_name("Kyogre Star", 382, SPECIES_EN) == "Kyogre ☆"  # TCGdex writes it both ways
    assert italian_name("Nidoran ♀", 29, SPECIES_EN) == "Nidoran ♀"  # spaced in the EX series


def test_italian_names_are_left_out_when_the_wording_is_not_known():
    assert italian_name("Team Aqua's Kyogre", 382, SPECIES_EN) is None
    assert italian_name("Sunny Castform", 351, SPECIES_EN) is None
    assert italian_name("Mewtwo LV.X", 150, SPECIES_EN) is None
    assert italian_name("Pikachu", 150, SPECIES_EN) is None  # name and Pokédex number disagree
    assert italian_name("Unown", 201, SPECIES_EN) is None  # Pokémon not known


def test_english_names_of_japanese_cards():
    def en(name, dex):
        return english_from_japanese(name, dex, SPECIES_JA, SPECIES_EN)

    assert en("ピカチュウ", 25) == "Pikachu"
    assert en("ピカチュウex", 25) == "Pikachu ex"
    assert en("ミュウツーGX", 150) == "Mewtwo-GX"
    assert en("ルカリオVSTAR", 448) == "Lucario VSTAR"
    assert en("サーナイト（デルタ種）", 282) == "Gardevoir δ"
    assert en("メガルカリオex", 448) == "Mega Lucario ex"
    assert en("メガリザードンEX", 6) == "M Charizard-EX"
    assert en("メガニウム", 154) == "Meganium"  # its own name starts with メガ
    assert en("ロケット団のミュウツーex", 150) is None
    assert en("メガリザードンXex", 6) is None
    assert en("ピカチュウ", 999) is None


# ---------------------------------------------------------------------------
# Database
# ---------------------------------------------------------------------------


def add_set(db, set_id, series, region="intl"):
    db.execute(
        "INSERT INTO sets (set_id, series_id, region, release_date) VALUES (%s, %s, %s, '2020-01-01')",
        (set_id, series, region),
    )


def add_card(db, card_id, set_id, dex, names, category="Pokemon"):
    db.execute(
        "INSERT INTO cards (card_id, set_id, local_number, category, dex_ids) VALUES (%s, %s, %s, %s, %s)",
        (card_id, set_id, card_id.rsplit("-", 1)[1], category, [dex] if dex else None),
    )
    for lang, name in names.items():
        db.execute(
            "INSERT INTO card_translations (card_id, lang, name) VALUES (%s, %s, %s)",
            (card_id, lang, name),
        )


def names(db, lang):
    return dict(db.execute(
        "SELECT card_id, name || ' [' || origin || ']' FROM card_translations WHERE lang = %s ORDER BY card_id",
        (lang,),
    ).fetchall())


def catalog_with_old_and_japanese_cards(db):
    add_set(db, "sv01", "sv")
    add_card(db, "sv01-1", "sv01", 25, {"en": "Pikachu", "it": "Pikachu"})
    add_card(db, "sv01-2", "sv01", 25, {"en": "Pikachu"})
    add_card(db, "sv01-3", "sv01", 282, {"en": "Gardevoir", "it": "Gardevoir"})
    add_set(db, "ex1", "ex")
    add_card(db, "ex1-1", "ex1", 25, {"en": "Pikachu"})
    add_card(db, "ex1-2", "ex1", 282, {"en": "Gardevoir ex δ"})
    add_card(db, "ex1-3", "ex1", 282, {"en": "Team Aqua's Gardevoir"})
    add_card(db, "ex1-4", "ex1", None, {"en": "Rare Candy"}, category="Trainer")
    add_card(db, "ex1-5", "ex1", 25, {"en": "Pikachu", "it": "Pikachu (TCGdex)"})
    add_set(db, "ja:SV1S", None, region="ja")
    add_card(db, "ja:SV1S-1", "ja:SV1S", 25, {"ja": "ピカチュウ"})
    add_card(db, "ja:SV1S-2", "ja:SV1S", 25, {"ja": "ピカチュウex"})
    add_card(db, "ja:SV1S-3", "ja:SV1S", 25, {"ja": "ナンジャモのピカチュウex"})
    db.commit()


def test_italian_names_are_worked_out_for_the_old_series_only(db):
    catalog_with_old_and_japanese_cards(db)
    db.autocommit = True

    assert derive_italian(db) == (2, 1)
    assert names(db, "it") == {
        "ex1-1": "Pikachu [derived]",
        "ex1-2": "Gardevoir ex δ [derived]",
        "ex1-5": "Pikachu (TCGdex) [tcgdex]",  # TCGdex's own name is kept
        "sv01-1": "Pikachu [tcgdex]",
        "sv01-3": "Gardevoir [tcgdex]",
    }
    assert derive_italian(db) == (2, 1)  # again: nothing doubled
    assert len(names(db, "it")) == 5


def test_english_names_of_japanese_cards_are_saved_and_tcgdex_wins_later(db):
    catalog_with_old_and_japanese_cards(db)
    db.autocommit = True

    assert derive_english_for_japanese(db) == (2, 1)
    assert {k: v for k, v in names(db, "en").items() if k.startswith("ja:")} == {
        "ja:SV1S-1": "Pikachu [derived]",
        "ja:SV1S-2": "Pikachu ex [derived]",
    }

    # TCGdex adds an English name: it replaces the derived one, and stays.
    db.execute(
        "UPDATE card_translations SET name = 'Pikachu (TCGdex)', origin = 'tcgdex'"
        " WHERE card_id = 'ja:SV1S-1' AND lang = 'en'"
    )
    derive_english_for_japanese(db)
    assert names(db, "en")["ja:SV1S-1"] == "Pikachu (TCGdex) [tcgdex]"


def test_a_derived_name_goes_when_its_card_no_longer_qualifies(db):
    catalog_with_old_and_japanese_cards(db)
    db.autocommit = True
    derive_italian(db)
    db.execute("UPDATE card_translations SET name = 'Gardevoir ex δ (Holon)' WHERE card_id = 'ex1-2' AND lang = 'en'")

    derive_italian(db)
    assert "ex1-2" not in names(db, "it")
