import io
import json

from jobs import cardtrader_probe as ct

GAMES = {"array": [{"id": 1, "name": "Magic"}, {"id": 5, "name": "Pokemon", "display_name": "Pokémon"}]}
EXPANSIONS = [
    {"id": 10, "game_id": 5, "code": "bs", "name": "Base Set"},
    {"id": 11, "game_id": 5, "code": "bs2", "name": "Base Set 2"},
    {"id": 90, "game_id": 5, "code": "new", "name": "Newest"},
    {"id": 99, "game_id": 1, "code": "m", "name": "Magic set"},
]
BLUEPRINTS = [
    {"id": 1, "name": "Alakazam", "card_market_ids": [273699],
     "editable_properties": [
         {"name": "condition", "possible_values": ["Near Mint", "Slightly Played"]},
         {"name": "pokemon_language", "possible_values": ["en", "it"]}]},
    {"id": 2, "name": "Blastoise", "card_market_ids": [],
     "editable_properties": [{"name": "condition", "possible_values": ["Near Mint", "Played"]}]},
]
OFFERS = {
    "1": [{"id": 7, "price": {"cents": 9000, "currency": "EUR"}, "user": {"username": "secret-seller"},
           "description": "mint!", "properties_hash": {"condition": "Near Mint", "pokemon_language": "it",
                                                     "collector_number": "1"}},
          {"id": 8, "price": {"cents": 5000, "currency": "EUR"}, "user": {"username": "other"},
           "properties_hash": {"condition": "Slightly Played", "pokemon_language": "en"}}],
    "2": [],
}


def fake_get(calls):
    def get(path, params):
        calls.append((path, params))
        return {"/info": {"name": "probe"}, "/games": GAMES, "/expansions": EXPANSIONS,
                "/blueprints/export": BLUEPRINTS, "/marketplace/products": OFFERS}[path]
    return get


def test_the_probe_reports_ids_properties_and_offers_without_sellers():
    calls, out = [], io.StringIO()
    ct.probe(fake_get(calls), ["Base Set"], out=out, matches=lambda ids: len(ids))
    text = out.getvalue()

    assert "Pokémon expansions: 3" in text  # the Magic one left out
    assert "=== Base Set (id 10" in text and "=== Newest (id 90" in text  # named + newest
    assert "With a Cardmarket id: 1 of 2" in text
    assert "Their Cardmarket ids in our catalog: 1 of 1" in text
    assert '"pokemon_language"' in text and '"Slightly Played": 1' in text
    assert '"EUR": 2' in text
    assert "secret-seller" not in text and "mint!" not in text  # sellers never printed
    assert ("/marketplace/products", {"expansion_id": 10}) in calls


def test_expansions_are_picked_by_exact_name_first_then_the_newest():
    picked = ct.pick_expansions([e for e in EXPANSIONS if e["game_id"] == 5], ["base set", "set 2"])
    assert [e["id"] for e in picked] == [10, 11, 90]


def test_cardmarket_ids_whatever_the_field_is_called():
    assert ct.cardmarket_ids({"card_market_ids": [1, "2", None]}) == [1, 2]
    assert ct.cardmarket_ids({"mkm_id": 5}) == [5]
    assert ct.cardmarket_ids({"name": "x"}) == []


def test_without_a_token_it_says_where_to_put_it(monkeypatch, caplog):
    monkeypatch.delenv("CARDTRADER_TOKEN", raising=False)
    assert ct.main([]) == 1
    assert ".env" in caplog.text


def test_the_offers_summary_is_json_printable():
    json.dumps(ct.offers_summary(OFFERS))
