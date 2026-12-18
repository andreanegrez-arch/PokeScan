"""Game adapters: settings and printed codes of every game."""

import pytest

from app.games import GAMES, get_game, games_with_status, guess_game


def test_every_game_is_described():
    assert set(GAMES) == {"pokemon", "magic", "yugioh", "onepiece", "dragonball"}
    for game in GAMES.values():
        assert game.name and game.code_example and game.catalog_source
        if game.cardmarket_game_id is not None:
            assert game.price_guide_url.endswith(f"price_guide_{game.cardmarket_game_id}.json")
    assert [g.id for g in games_with_status("live")] == ["pokemon", "magic"]


def test_card_ids_never_collide():
    assert get_game("pokemon").card_id("swsh3-136") == "swsh3-136"
    assert get_game("magic").card_id("dmu-123") == "magic:dmu-123"
    with pytest.raises(KeyError):
        get_game("chess")


@pytest.mark.parametrize(
    ("game", "text", "set_code", "number", "lang"),
    [
        ("yugioh", "LOB-EN001", "LOB", "001", "EN"),
        ("yugioh", "mp22-it123", "MP22", "123", "IT"),
        ("yugioh", "LOB-001", "LOB", "001", None),
        ("onepiece", "OP01-001", "OP01", "001", None),
        ("onepiece", "P-045", "P", "045", None),
        ("onepiece", "PRB01 - 012", "PRB01", "012", None),
        ("dragonball", "FB01-001", "FB01", "001", None),
        ("dragonball", "FS01-05", "FS01", "05", None),
        ("dragonball", "BT1-001", "BT1", "001", None),
        ("magic", "0123/280 R DMU • EN", "DMU", "123", "EN"),
        ("magic", "0123 R DMU EN", "DMU", "123", "EN"),
        ("magic", "DMU 123", "DMU", "123", None),
    ],
)
def test_codes_are_read(game, text, set_code, number, lang):
    code = get_game(game).parse_code(text)
    assert code is not None
    assert (code.set_code, code.number, code.lang) == (set_code, number, lang)


@pytest.mark.parametrize(
    ("game", "text"),
    [
        ("yugioh", "Blue-Eyes White Dragon"),
        ("onepiece", "OP1-001"),
        ("dragonball", "FB01"),
        ("magic", "Lightning Bolt"),
        ("magic", "123 456"),
    ],
)
def test_names_are_not_codes(game, text):
    assert get_game(game).parse_code(text) is None


def test_guess_game_from_the_code():
    # The most specific format comes first; looser ones (Yu-Gi-Oh! without
    # language letters) may fit too, and the catalog decides.
    assert guess_game("OP01-001")[0][0].id == "onepiece"
    assert guess_game("FB01-001")[0][0].id == "dragonball"
    assert guess_game("LOB-EN001")[0][0].id == "yugioh"
    assert guess_game("Pikachu") == []
