"""The weekly fingerprints of new cards (build_fingerprints --new) and the
per-series test (--test-series), without downloading or OpenCV: pictures,
photos and fingerprints are replaced by small stand-ins."""

from pathlib import Path

import numpy as np

import jobs.build_fingerprints as builder
from app.recognition import artwork
from jobs.build_fingerprints import (
    Card,
    Report,
    build,
    series_summary,
    tcgdex_pictures,
    pick_test_cards,
    unexpected_hosts,
)
from jobs.fingerprint_plan import choose_picture, fingerprinted, missing_cards, tcgdex_picture

LAYOUT = "modern-pokemon"


def print_of(set_id, number, lang="en", key=None):
    card_id = f"{set_id}-{number}"
    return (key or artwork.artwork_key(set_id, number),
            artwork.Printing(lang, set_id, "99", number, card_id, f"Card {number}"))


def fake_fingerprint(seed):
    rng = np.random.default_rng(seed)
    return artwork.Fingerprint(rng.random((40, 2), dtype=np.float32) * 100,
                               rng.integers(0, 255, (40, 32), dtype=np.uint8))


def write_file(folder: Path, set_id: str, numbers, extra_printings=()):
    arts = [artwork.Artwork(artwork.artwork_key(set_id, n), LAYOUT, f"https://images.pokemontcg.io/{n}",
                            fake_fingerprint(i)) for i, n in enumerate(numbers)]
    printings = [print_of(set_id, n) for n in numbers] + list(extra_printings)
    artwork.write_edition(folder / f"{set_id}.sqlite",
                          {"set_id": set_id, "source": "pokemontcg.io", "built_at": "2026-11-26T00:00:00+00:00"},
                          arts, printings)


# ---------------------------------------------------------------------------
# Pictures
# ---------------------------------------------------------------------------


def test_pokemontcg_io_first_then_tcgdex():
    base = "https://assets.tcgdex.net/en/me/mep/001"
    assert tcgdex_picture(base) == base + "/high.png"
    assert tcgdex_picture(base + "/") == base + "/high.png"
    assert tcgdex_picture("https://elsewhere.example.test/x") is None
    assert tcgdex_picture(None) is None
    assert choose_picture("https://images.pokemontcg.io/me1/1_hires.png", base) == (
        "https://images.pokemontcg.io/me1/1_hires.png", "pokemontcg.io")
    assert choose_picture(None, base) == (base + "/high.png", "TCGdex")
    assert choose_picture(None, None) == (None, None)


def test_cards_the_source_lacks_get_tcgdex_pictures_and_its_host_is_agreed_on():
    cards = [Card("mep-1", "mep", "1", None, LAYOUT, url="https://images.scrydex.com/a"),
             Card("mep-2", "mep", "2", None, LAYOUT, image="https://assets.tcgdex.net/en/me/mep/2"),
             Card("mep-3", "mep", "3", None, LAYOUT)]
    assert tcgdex_pictures(cards) == 1
    assert [(c.url, c.source) for c in cards] == [
        ("https://images.scrydex.com/a", "pokemontcg.io"),
        ("https://assets.tcgdex.net/en/me/mep/2/high.png", "TCGdex"),
        (None, None),
    ]
    assert unexpected_hosts(cards) == set()


# ---------------------------------------------------------------------------
# Which cards
# ---------------------------------------------------------------------------


def add_catalog(db):
    for set_id, region, released in [("me06", "intl", "2026-11-06"), ("mep", "intl", "2025-09-26"),
                                     ("ja:SV1S", "ja", "2023-01-20")]:
        db.execute("INSERT INTO sets (set_id, region, release_date) VALUES (%s, %s, %s)",
                   (set_id, region, released))
    for card_id, set_id, number, names in [
        ("me06-1", "me06", "1", {"en": "A"}), ("me06-2", "me06", "2", {"en": "B", "it": "B"}),
        ("mep-1", "mep", "1", {"en": "P"}), ("mep-2", "mep", "2", {"it": "Q"}),
        ("mep-3", "mep", "3", {}),  # no name from TCGdex: the scan could not name it
        ("ja:SV1S-1", "ja:SV1S", "1", {"ja": "ピカチュウ"}),
    ]:
        db.execute("INSERT INTO cards (card_id, set_id, local_number) VALUES (%s, %s, %s)",
                   (card_id, set_id, number))
        for lang, name in names.items():
            db.execute("INSERT INTO card_translations (card_id, lang, name) VALUES (%s, %s, %s)",
                       (card_id, lang, name))
    db.execute("INSERT INTO card_translations (card_id, lang, name, origin)"
               " VALUES ('mep-3', 'it', 'R', 'derived')")
    db.commit()


def test_missing_cards_are_the_international_ones_without_a_printing_in_their_file(db, tmp_path):
    add_catalog(db)
    write_file(tmp_path, "me06", ["1"])

    assert fingerprinted(tmp_path / "me06.sqlite", "me06") == {"me06-1"}
    assert fingerprinted(tmp_path / "mep.sqlite", "mep") == set()
    # Editions in release order; no Japanese set; no card without a TCGdex name.
    assert missing_cards(db, tmp_path) == {"mep": ["mep-1", "mep-2"], "me06": ["me06-2"]}

    write_file(tmp_path, "me06", ["1", "2"])
    write_file(tmp_path, "mep", ["1", "2"])
    assert missing_cards(db, tmp_path) == {}


def test_a_broken_file_counts_as_missing(db, tmp_path):
    add_catalog(db)
    (tmp_path / "me06.sqlite").write_bytes(b"not a database")
    assert missing_cards(db, tmp_path)["me06"] == ["me06-1", "me06-2"]


# ---------------------------------------------------------------------------
# Adding to a file
# ---------------------------------------------------------------------------


def stand_ins(monkeypatch, tmp_path, first=None):
    """No download, no OpenCV: each picture is a blank card, each fingerprint made up."""
    def download(client, url, folder):
        path = folder / (url.rsplit("/", 2)[-2] + ".png")
        path.write_bytes(b"picture")
        return path, False
    monkeypatch.setattr(builder, "_download", download)
    monkeypatch.setattr(builder.detect, "decode", lambda data: np.zeros((10, 10, 3), np.uint8))
    monkeypatch.setattr(builder.detect, "as_card", lambda image: image)
    seeds = iter(range(100, 200))
    monkeypatch.setattr(builder.artwork, "fingerprint", lambda card, layout: fake_fingerprint(next(seeds)))
    monkeypatch.setattr(builder, "_first_printing", lambda card, fingerprint, known: (first, 0))


def test_new_cards_are_added_and_the_file_keeps_what_it_had(monkeypatch, tmp_path):
    # me06-9 links to an illustration of another edition: that link must stay.
    write_file(tmp_path, "me06", ["1", "2"], [print_of("me06", "9", key="me01/5")])
    stand_ins(monkeypatch, tmp_path)
    cards = [Card("me06-3", "me06", "3", "99", LAYOUT, {"en": "C", "it": "C"},
                  url="https://assets.tcgdex.net/en/me/me06/3/high.png", source="TCGdex")]

    report = build(cards, tmp_path, None, tmp_path, {}, 0, tmp_path, None, add=True)

    meta, arts, printings = artwork.read_edition(tmp_path / "me06.sqlite")
    assert sorted(a.key for a in arts) == ["me06/1", "me06/2", "me06/3"]
    assert sorted((key, p.card_id, p.lang) for key, p in printings) == [
        ("me01/5", "me06-9", "en"), ("me06/1", "me06-1", "en"), ("me06/2", "me06-2", "en"),
        ("me06/3", "me06-3", "en"), ("me06/3", "me06-3", "it"),
    ]
    # The illustrations kept are the very same fingerprints.
    kept = {a.key: a.fingerprint.descriptors for a in arts}
    assert np.array_equal(kept["me06/1"], fake_fingerprint(0).descriptors)
    assert meta["built_at"] == "2026-11-26T00:00:00+00:00" and "updated_at" in meta
    assert meta["source"] == "TCGdex, pokemontcg.io"
    assert report.kept == 1


def test_a_new_card_reprinting_an_illustration_links_to_it(monkeypatch, tmp_path):
    write_file(tmp_path, "mep", ["1"])
    first = artwork.Artwork("me01/5", LAYOUT, "https://images.pokemontcg.io/x", fake_fingerprint(7))
    stand_ins(monkeypatch, tmp_path, first=first)
    cards = [Card("mep-2", "mep", "2", None, LAYOUT, {"en": "Reprint"},
                  url="https://images.scrydex.com/b", source="pokemontcg.io")]

    report = build(cards, tmp_path, None, tmp_path, {}, 0, tmp_path, None, add=True)

    _, arts, printings = artwork.read_edition(tmp_path / "mep.sqlite")
    assert [a.key for a in arts] == ["mep/1"]
    assert ("me01/5", "mep-2") in {(key, p.card_id) for key, p in printings}
    assert report.kept == 0 and report.linked == {"me01": ["mep-2"]}


def test_nothing_is_written_when_no_picture_came(monkeypatch, tmp_path):
    write_file(tmp_path, "mep", ["1"])
    before = (tmp_path / "mep.sqlite").stat().st_mtime_ns
    stand_ins(monkeypatch, tmp_path)
    monkeypatch.setattr(builder.detect, "as_card", lambda image: None)  # unreadable picture
    cards = [Card("mep-2", "mep", "2", None, LAYOUT, {"en": "X"}, url="https://images.scrydex.com/c")]

    report = build(cards, tmp_path, None, tmp_path, {}, 0, tmp_path, None, add=True)

    assert report.missing == ["mep-2"]
    assert (tmp_path / "mep.sqlite").stat().st_mtime_ns == before


# ---------------------------------------------------------------------------
# Testing every series
# ---------------------------------------------------------------------------


def test_cards_to_test_are_own_illustrations_drawn_the_same_way_every_run(tmp_path):
    write_file(tmp_path, "me06", ["1", "2", "3", "4", "5"], [print_of("me06", "9", key="me01/5")])
    write_file(tmp_path, "mep", ["1"])

    picked = pick_test_cards(tmp_path, 3)
    assert picked == pick_test_cards(tmp_path, 3)
    assert [s for s, *_ in picked].count("me06") == 3 and [s for s, *_ in picked].count("mep") == 1
    assert all(card_id != "me06-9" for _, card_id, *_ in picked)  # not its own illustration
    assert pick_test_cards(tmp_path, 3, ["mep"]) == [
        ("mep", "mep-1", "99", "https://images.pokemontcg.io/1")]


def test_series_summary_adds_up_each_series():
    reports = {"me05": Report("me05", checks={"size known": [3, 0, 1], "anywhere": [2, 1, 1]}),
               "me06": Report("me06", checks={"size known": [4, 0, 0], "anywhere": [4, 0, 0]}),
               "base1": Report("base1", checks={"anywhere": [1, 0, 1]})}
    text = series_summary(reports, {"me05": "Mega Evolution", "me06": "Mega Evolution", "base1": "Base"})
    lines = text.splitlines()
    assert lines[1].split() == ["Base", "1", "2", "0/0/0", "1/0/1"]
    assert lines[2].split() == ["Mega", "Evolution", "2", "8", "7/0/1", "6/1/1"]
    assert lines[3].split() == ["total", "3", "10", "7/0/1", "7/1/2"]
