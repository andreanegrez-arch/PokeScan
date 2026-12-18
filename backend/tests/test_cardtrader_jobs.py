import datetime as dt

import psycopg

from app.db import connect as real_connect
import pytest

from jobs import import_cardtrader as importer
from jobs import snapshot_cardtrader as snap
from jobs.cardtrader_api import SourceUnavailable

DAY = dt.date(2026, 12, 12)


def dbname(db):
    return db.info.dbname if hasattr(db, "info") else db.dbname


@pytest.fixture
def catalog(db, monkeypatch):
    """Base Set: Alakazam and Blastoise; a promo sharing Blastoise's Cardmarket id."""
    db.execute("INSERT INTO sets (set_id, series_id) VALUES ('base1', 'base'), ('basep', 'base')")
    for card_id, set_id, number, cm in [("base1-1", "base1", "1", 273699),
                                        ("base1-2", "base1", "2", 273700),
                                        ("basep-2", "basep", "2", 273700),
                                        ("base1-3", "base1", "3", None)]:
        db.execute("INSERT INTO cards (card_id, set_id, local_number, cardmarket_id)"
                   " VALUES (%s, %s, %s, %s)", (card_id, set_id, number, cm))
    db.commit()
    for module in (importer, snap):
        monkeypatch.setattr(module, "connect", lambda **k: real_connect(dbname=dbname(db), **k))
    return db


EXPANSIONS = [{"id": 1472, "game_id": 5, "code": "bs", "name": "Base Set"},
              {"id": 2309, "game_id": 5, "code": "evs", "name": "Evolving Skies"},
              {"id": 9, "game_id": 1, "code": "m", "name": "A Magic set"}]
BLUEPRINTS = {
    1472: [{"id": 105159, "name": "Base Set Booster", "card_market_ids": [271823]},
           {"id": 111, "name": "Alakazam", "card_market_ids": [273699]},
           {"id": 112, "name": "Blastoise", "card_market_ids": [273700]}],
    2309: [{"id": 200, "name": "Not ours", "card_market_ids": [999]}],
    9: [{"id": 900, "name": "Sheoldred", "card_market_ids": [700001], "scryfall_id": "sf-107"},
        {"id": 901, "name": "Blastoise lookalike", "card_market_ids": [273700]},
        {"id": 902, "name": "Sheoldred (a printing we don't have)", "card_market_ids": [700001],
         "scryfall_id": "sf-999"},
        {"id": 903, "name": "No Cardmarket id", "card_market_ids": [], "scryfall_id": "sf-300"}],
}


def offer(cents, condition="Near Mint", lang="it", quantity=1, **props):
    return {"price": {"cents": cents, "currency": props.pop("currency", "EUR")},
            "quantity": quantity, "graded": props.pop("graded", False),
            "user": {"username": "seller"},
            "properties_hash": {"condition": condition, "pokemon_language": lang,
                                "pokemon_reverse": False, "first_edition": False, **props}}


def api(offers=None, failing=()):
    """A stand-in for CardTrader: `failing` lists (path, expansion) failing once."""
    failing, calls = list(failing), []

    def get(path, params):
        calls.append((path, params))
        expansion = (params or {}).get("expansion_id")
        if (path, expansion) in failing:
            failing.remove((path, expansion))
            raise SourceUnavailable(f"{path}: HTTP 503")
        if path == "/games":
            return [{"id": 1, "name": "Magic", "display_name": "Magic: the Gathering"},
                    {"id": 5, "name": "Pokemon", "display_name": "Pokémon"}]
        if path == "/expansions":
            return EXPANSIONS
        if path == "/blueprints/export":
            return BLUEPRINTS.get(expansion, [])
        if path == "/marketplace/products":
            return (offers or {}).get(expansion, {})
        raise AssertionError(path)

    get.calls = calls
    return get


# ---------------------------------------------------------------------------
# Linking
# ---------------------------------------------------------------------------

def test_blueprints_are_linked_by_cardmarket_id_and_shared_ones_marked(catalog, capsys):
    assert importer.run(api(), retries=0, retry_wait=0) == importer.DONE

    rows = catalog.execute("SELECT card_id, blueprint_id, shared FROM cardtrader_cards"
                           " ORDER BY card_id").fetchall()
    assert rows == [("base1-1", 111, False), ("base1-2", 112, True), ("basep-2", 112, True)]
    kept = catalog.execute("SELECT blueprint_id FROM cardtrader_blueprints ORDER BY 1").fetchall()
    assert kept == [(111,), (112,)]  # the booster and the card we don't have are not kept
    assert catalog.execute("SELECT name, blueprints, linked FROM cardtrader_expansions"
                           " WHERE expansion_id = 1472").fetchone() == ("Base Set", 3, 2)
    out = capsys.readouterr().out
    assert "Our cards with a CardTrader blueprint: 3 (our cards with a Cardmarket id: 3)" in out
    assert "Shared links (condition prices uncertain): 2" in out


def test_an_unreadable_expansion_is_tried_again_and_else_keeps_its_links(catalog, capsys):
    importer.run(api(), retries=0, retry_wait=0)
    flaky = api(failing=[("/blueprints/export", 1472)] * 2)

    assert importer.run(flaky, retries=1, retry_wait=0) == importer.LEFT_FOR_LATER

    assert flaky.calls.count(("/blueprints/export", {"expansion_id": 1472})) == 2
    assert catalog.execute("SELECT count(*) FROM cardtrader_cards").fetchone() == (3,)
    assert "Expansions not read, left for the next run: 1\n  Base Set" in capsys.readouterr().out

    once = api(failing=[("/blueprints/export", 1472)])
    assert importer.run(once, retries=1, retry_wait=0) == importer.DONE


def test_a_blueprint_gone_from_cardtrader_loses_its_link(catalog, monkeypatch):
    importer.run(api(), retries=0, retry_wait=0)
    monkeypatch.setitem(BLUEPRINTS, 1472, BLUEPRINTS[1472][:2])  # Blastoise gone

    importer.run(api(), retries=0, retry_wait=0)

    assert catalog.execute("SELECT card_id, shared FROM cardtrader_cards").fetchall() == [
        ("base1-1", False)]


def test_magic_is_linked_too_by_its_own_cards_and_kept_out_of_the_daily_prices(catalog, capsys):
    catalog.execute("INSERT INTO sets (set_id, game) VALUES ('magic:dmu', 'magic')")
    catalog.execute("INSERT INTO cards (card_id, set_id, local_number, cardmarket_id, game, source_id)"
                    " VALUES ('magic:dmu-107', 'magic:dmu', '107', 700001, 'magic', 'sf-107'),"
                    "        ('magic:dmu-300', 'magic:dmu', '300', NULL, 'magic', 'sf-300')")
    catalog.commit()

    assert importer.run(api(), retries=0, retry_wait=0) == importer.DONE

    # By Scryfall id: exact, and the other printing sharing the Cardmarket id is not linked to
    # it; a card without a Cardmarket id is linked too; a Pokémon card's id in a Magic set: no link.
    assert catalog.execute("SELECT card_id, blueprint_id, exact, shared FROM cardtrader_cards"
                           " WHERE blueprint_id >= 900 ORDER BY 1").fetchall() == [
        ("magic:dmu-107", 900, True, False), ("magic:dmu-300", 903, True, False)]
    assert catalog.execute("SELECT game FROM cardtrader_expansions WHERE expansion_id = 9").fetchone() == ("magic",)
    out = capsys.readouterr().out
    assert "== Pokémon" in out and "== Magic" in out
    magic = out.split("== Magic")[1]
    assert "Our cards with a CardTrader blueprint: 2 (our cards with a Cardmarket id: 1)" in magic
    assert "Exact links (by the printing's Scryfall id): 2" in magic
    assert 9 not in snap.linked_expansions(catalog)


def test_one_game_only(catalog):
    importer.run(api(), retries=0, retry_wait=0, games=["magic"])
    assert catalog.execute("SELECT count(*) FROM cardtrader_cards").fetchone() == (0,)
    assert catalog.execute("SELECT game FROM cardtrader_expansions").fetchall() == [("magic",)]


# ---------------------------------------------------------------------------
# Offers by condition
# ---------------------------------------------------------------------------

def test_offers_are_summed_up_by_variant_edition_condition_and_language():
    offers = {"111": [offer(900), offer(1000), offer(1100, quantity=3), offer(5000),
                      offer(5200), offer(99999),  # out of the 5 cheapest
                      offer(300, condition="Played"),
                      offer(800, lang="en"),
                      offer(2000, pokemon_reverse=True),
                      offer(9000, first_edition=True),
                      offer(10, graded=True), offer(10, signed=True), offer(10, altered=True),
                      offer(10, currency="USD"), offer(10, condition="Heavily Played")],
              "105159": [offer(400)]}  # a booster: not linked

    prices, counted, left_out = snap.summarize(offers, {111})

    assert prices[(111, "normal", False, "Near Mint", "it")] == (900, 1100, 6, 8)
    assert prices[(111, "normal", False, "Played", "it")] == (300, 300, 1, 1)
    assert prices[(111, "normal", False, "Near Mint", "en")] == (800, 800, 1, 1)
    assert prices[(111, "reverse", False, "Near Mint", "it")] == (2000, 2000, 1, 1)
    assert prices[(111, "normal", True, "Near Mint", "it")] == (9000, 9000, 1, 1)
    assert (counted, left_out) == (10, 5)


def test_the_entry_price_is_the_median_of_the_five_cheapest():
    assert snap.entry_price([100, 200, 300, 400, 500, 10_000]) == 300
    assert snap.entry_price([100, 201]) == 150  # fewer than five: their median
    assert snap.entry_price([700]) == 700


def linked(catalog):
    importer.run(api(), retries=0, retry_wait=0)


def test_only_changes_are_stored_and_every_day_reads_back_in_full(catalog, capsys):
    linked(catalog)
    first = {1472: {"111": [offer(900), offer(300, condition="Played")], "112": [offer(5000)]}}
    assert snap.run(api(first), 0, 0, today=DAY) == snap.DONE

    second = {1472: {"111": [offer(900), offer(350, condition="Played")]}}  # Blastoise sold
    assert snap.run(api(second), 0, 0, today=DAY + dt.timedelta(days=1)) == snap.DONE

    rows = catalog.execute("SELECT blueprint_id, condition, snapshot_date, low_cents, listed"
                           " FROM cardtrader_prices ORDER BY snapshot_date, blueprint_id,"
                           " condition").fetchall()
    assert [(b, c, str(d), low, listed) for b, c, d, low, listed in rows] == [
        (111, "Near Mint", "2026-12-12", 900, True),
        (111, "Played", "2026-12-12", 300, True),
        (112, "Near Mint", "2026-12-12", 5000, True),
        (111, "Played", "2026-12-13", 350, True),  # changed
        (112, "Near Mint", "2026-12-13", None, False),  # gone; Alakazam NM unchanged: no row
    ]
    day2 = catalog.execute("SELECT blueprint_id, condition, low_cents FROM cardtrader_prices_daily"
                           " WHERE day = '2026-12-13' ORDER BY 1, 2").fetchall()
    assert day2 == [(111, "Near Mint", 900), (111, "Played", 350)]
    out = capsys.readouterr().out
    assert "saved: 1 new or changed, 1 no longer on sale" in out
    assert "confirmed (read back from the database): 2 of 2" in out


def test_a_day_already_saved_is_skipped(catalog):
    linked(catalog)
    offers = {1472: {"111": [offer(900)]}}
    snap.run(api(offers), 0, 0, today=DAY)
    again = api(offers)

    assert snap.run(again, 0, 0, today=DAY) == snap.DONE
    assert again.calls == []


def test_an_expansion_failing_every_time_keeps_its_prices_and_the_day_is_incomplete(catalog, capsys):
    linked(catalog)
    snap.run(api({1472: {"111": [offer(900)]}}), 0, 0, today=DAY)
    failing = api({1472: {}}, failing=[("/marketplace/products", 1472)] * 2)

    code = snap.run(failing, retries=1, retry_wait=0, today=DAY + dt.timedelta(days=1))

    assert code == snap.LEFT_FOR_LATER
    assert failing.calls.count(("/marketplace/products", {"expansion_id": 1472})) == 2
    kept = catalog.execute("SELECT low_cents FROM cardtrader_prices_daily"
                           " WHERE day = '2026-12-13'").fetchall()
    assert kept == [(900,)]  # not marked as gone: it was not read
    assert catalog.execute("SELECT complete, failed FROM cardtrader_runs"
                           " WHERE snapshot_date = '2026-12-13'").fetchone() == (False, 1)
    assert "Base Set" in capsys.readouterr().out


def test_a_failure_then_success_on_retry_is_a_complete_day(catalog):
    linked(catalog)
    flaky = api({1472: {"111": [offer(900)]}}, failing=[("/marketplace/products", 1472)])
    assert snap.run(flaky, retries=1, retry_wait=0, today=DAY) == snap.DONE
    assert catalog.execute("SELECT complete FROM cardtrader_runs").fetchone() == (True,)


def test_without_links_it_says_to_run_the_import_first(catalog, caplog):
    assert snap.run(api(), 0, 0, today=DAY) == 1
    assert "import_cardtrader" in caplog.text


def test_a_wrong_read_back_fails_the_confirmation(catalog, monkeypatch, capsys):
    linked(catalog)
    monkeypatch.setattr(snap, "_insert", lambda conn, rows: None)  # nothing really saved

    assert snap.run(api({1472: {"111": [offer(900)]}}), 0, 0, today=DAY) == snap.NOT_CONFIRMED
    assert "NOT CONFIRMED" in capsys.readouterr().out
