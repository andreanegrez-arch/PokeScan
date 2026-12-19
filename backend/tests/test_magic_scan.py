"""Scanning Magic cards (app/recognition/magic.py), offline.

Cards are drawn with OpenCV like Magic's: black border, the name at the top
left, the code at the bottom left in small white type on two lines; then
turned into phone-like photos (jobs/evaluate_scan.py). The OCR runs for real.
"""

import cv2
import numpy as np
import pytest

from fastapi.testclient import TestClient

from app.db import get_conn
from app.main import app
from app.recognition import detect, magic
from jobs.evaluate_scan import make_photo

WOOD_TABLE = (70, 110, 150)
SET_CODES = {"DMU", "ONE", "M21", "SLD", "LEA", "STA", "TMT"}


def drawn_magic_card(name: str, code_lines: tuple[str, ...]) -> np.ndarray:
    width, height = detect.CARD_SIZE
    card = np.full((height, width, 3), 15, np.uint8)  # black border
    cv2.rectangle(card, (40, 40), (width - 40, height - 95), (200, 215, 225), -1)  # the frame
    cv2.rectangle(card, (70, 140), (width - 70, 560), (90, 120, 70), -1)  # the art
    cv2.putText(card, name, (70, 105), cv2.FONT_HERSHEY_DUPLEX, 1.3, (20, 20, 20), 2, cv2.LINE_AA)
    for i, line in enumerate(code_lines):
        cv2.putText(card, line, (48, height - 28 - 32 * (len(code_lines) - 1 - i)), cv2.FONT_HERSHEY_SIMPLEX, 0.85,
                    (235, 235, 235), 2, cv2.LINE_AA)
    return card


def jpeg(name: str, *code_lines: str, turn: int = 0) -> bytes:
    return make_photo(drawn_magic_card(name, code_lines), np.random.default_rng(3), turn=turn,
                      background=WOOD_TABLE)


def photo(name: str, *code_lines: str, turn: int = 0) -> np.ndarray:
    return detect.decode(jpeg(name, *code_lines, turn=turn))


# ---------------------------------------------------------------------------
# Reading the corner
# ---------------------------------------------------------------------------

@pytest.mark.parametrize(("lines", "numbers", "codes"), [
    (["0107/281 M", "DMU • EN"], ["107"], ["DMU"]),
    (["0107 R", "DMUEN"], ["107"], ["DMU"]),  # recent frames: no set size; the dot lost
    (["R 0107", "DMU-EN Chris Rahn"], ["107"], ["DMU"]),
    (["O107/28I M", "ONE • IT"], ["107"], ["ONE"]),  # O and I for 0 and 1
    (["0045 C", "M21 EN"], ["45"], ["M21"]),  # a set code with digits
    (["0107/281 M", "XYZ EN"], ["107"], []),  # not a Magic set of the catalog
    (["™ & © 2022 Wizards of the Coast"], [], []),
    (["3/3", "0107/281 M", "DMU EN"], ["107"], ["DMU"]),  # power and toughness are no code
    (["Illus. Matt Cavotta", "TM & © 1993-2002 Wizards of the Coast, Inc. 107/143"], ["107"], []),  # older frames
    (["044/063 U", "STA • IT ANATO FINNSTARK ™ & © 2021 Wizards of the Coast"], ["44"], ["STA"]),  # one OCR line
    (["L 0257", "TMT ★ EN"], ["257"], ["TMT"]),  # rarity before the number; the foil star
    (["L0257", "TMT★EN"], ["257"], ["TMT"]),  # the same, read without spaces
    (["0107R", "DMU EN"], ["107"], ["DMU"]),
])
def test_the_corner_gives_numbers_and_set_codes(lines, numbers, codes):
    assert magic.read_magic_code(lines, SET_CODES) == (numbers, codes)


@pytest.mark.parametrize("line", [  # as the server's log showed them on 19/12/2026
    "&  1993-2001 Wizards of the Coast, Ine. 334/350",
    "&  1993 2001 Woards of the Coast, Ine. 334350",
    "& c 1993- 2001 Wizards of the Coast, Ioc. 334 350",
    " &  1093-2001 Wizards of the Coast, Ine. 334/350",
    "& 1903-2001 Wiards of the Coast, Ine. 334 350",
])
def test_the_copyright_line_however_ocr_reads_it(line):
    lines = ["Illus. Rob Alexander", line]
    assert magic.read_magic_code(lines, SET_CODES) == (["334"], [])
    assert magic.read_print_details(lines) == ({"334": 350}, 2001)


def test_older_frames_give_the_set_size_and_the_copyright_year():
    lines = ["Illus. Rob Alexander", "TM & (c) 1993-2001 Wizards of the Coast, Inc. 334/350", "3/3"]
    assert magic.read_print_details(lines) == ({"334": 350}, 2001)


# ---------------------------------------------------------------------------
# Whole scan
# ---------------------------------------------------------------------------

@pytest.fixture
def catalog(db):
    sets = [("magic:dmu", "DMU", "2022-09-09", 281), ("magic:one", "ONE", "2023-02-10", 271),
            ("magic:lea", "LEA", "1993-08-05", None), ("magic:ody", "ODY", "2001-10-01", 350),
            ("magic:8ed", "8ED", "2003-07-28", 350), ("magic:ons", "ONS", "2002-10-07", 350),
            ("magic:7ed", "7ED", "2001-04-11", 350)]  # same year and size as Odyssey: white-bordered
    for set_id, code, released, size in sets:
        db.execute("INSERT INTO sets (set_id, abbreviation, release_date, official_count, game)"
                   " VALUES (%s, %s, %s, %s, 'magic')", (set_id, code, released, size))
        db.execute("INSERT INTO set_translations (set_id, lang, name) VALUES (%s, 'en', %s)", (set_id, code))
    cards = [("magic:dmu-107", "magic:dmu", "107", "Sheoldred, the Apocalypse"),
             ("magic:dmu-168", "magic:dmu", "168", "Llanowar Elves"),
             ("magic:one-107", "magic:one", "107", "Elesh Norn, Mother of Machines"),
             ("magic:lea-210", "magic:lea", "210", "Llanowar Elves"),
             ("magic:ody-334", "magic:ody", "334", "Plains"),
             ("magic:8ed-334", "magic:8ed", "334", "Forest"),
             ("magic:8ed-331", "magic:8ed", "331", "Plains"),
             ("magic:ons-334", "magic:ons", "334", "Plains"),  # same number and set size, a year later
             ("magic:7ed-334", "magic:7ed", "334", "Plains")]  # the name alone: two printings
    for card_id, set_id, number, name in cards:
        border = "white" if set_id == "magic:7ed" else "black"
        db.execute("INSERT INTO cards (card_id, set_id, local_number, game, border_color)"
                   " VALUES (%s, %s, %s, 'magic', %s)", (card_id, set_id, number, border))
        db.execute("INSERT INTO card_translations (card_id, lang, name) VALUES (%s, 'en', %s)",
                   (card_id, name))
    db.commit()
    return db


def test_set_code_and_number_find_the_printing(catalog):
    result = magic.identify(catalog, photo("Sheoldred, the Apocalypse", "0107/281 M", "DMU EN"), "it")

    assert result.status == "matched"
    assert result.match.card_id == "magic:dmu-107"
    assert (result.code.set_code, result.code.number) == ("DMU", "107")
    assert result.condition is None


def test_the_same_number_in_another_set(catalog):
    result = magic.identify(catalog, photo("Elesh Norn", "0107 M", "ONE EN"), "it")

    assert result.match.card_id == "magic:one-107"


def test_an_upside_down_card_is_read(catalog):
    result = magic.identify(catalog, photo("Sheoldred", "0107/281 M", "DMU EN", turn=180), "it")

    assert result.match.card_id == "magic:dmu-107"


def test_without_a_code_the_name_offers_every_printing_newest_first(catalog):
    result = magic.identify(catalog, photo("Llanowar Elves"), "it")

    assert result.status == "ambiguous"
    assert [c.card_id for c in result.candidates] == ["magic:dmu-168", "magic:lea-210"]
    assert result.code is None


def test_the_name_and_the_set_code_read_pick_one_printing(catalog):
    result = magic.identify(catalog, photo("Llanowar Elves", "DMU EN"), "it")

    assert result.status == "matched"
    assert result.match.card_id == "magic:dmu-168"


def test_an_older_frame_is_found_by_number_set_size_and_copyright_year(catalog):
    result = magic.identify(catalog, photo("Plains", "Illus. Rob Alexander",
                                           "TM & (c) 1993-2001 Wizards 334/350"), "it")

    assert result.status == "matched"
    assert result.match.card_id == "magic:ody-334"


def test_without_a_number_the_copyright_year_narrows_the_printings(catalog):
    result = magic.identify(catalog, photo("Plains", "TM & (c) 1993-2001 Wizards"), "it")

    assert result.status == "matched"
    assert result.match.card_id == "magic:ody-334"


def test_the_border_tells_a_white_bordered_reprint_apart():
    black = drawn_magic_card("Plains", ())
    white = black.copy()
    white[:22, :] = white[-22:, :] = 235
    white[:, :22] = white[:, -22:] = 235
    assert (magic.border_of(black), magic.border_of(white)) == ("black", "white")


def test_a_misread_digit_is_fixed_when_the_name_agrees(catalog):
    # As the server's log showed it on 19/12/2026: 354 for 334, 'Cas' for Coast.
    result = magic.identify(catalog, photo("Plains", "Illus. Rob Alexander", "d od dhe Cas, Inc. 354 350"), "it")

    # No year read: the black-bordered 334 of a 350-card set, Odyssey or Onslaught;
    # Seventh Edition's is white-bordered, and every other Plains is left out.
    assert result.status == "ambiguous"
    assert {c.card_id for c in result.candidates} == {"magic:ody-334", "magic:ons-334"}


@pytest.mark.parametrize(("lines", "foil"), [
    (["L 0257", "TMT ★ EN"], True),
    (["0257 L", "DMU*EN"], True),
    (["0107 R", "DMU • EN"], False),
    (["Illus. Rob Alexander", "TM & (c) 1993-2001 Wizards 334/350"], False),  # older foils: no star
    (["TM & (c) 1993-2001 Wizards ★334/350"], True),  # some older premium printings
])
def test_the_foil_star(lines, foil):
    assert magic.reads_foil(lines) is foil


def test_lookalike_numbers():
    assert "334" in magic.lookalikes("354") and "107" in magic.lookalikes("101")


def test_a_code_no_card_has_is_not_found(catalog):
    result = magic.identify(catalog, photo("Nobody Known", "0999 R", "DMU EN"), "it")

    assert result.status == "not_found"
    assert (result.code.set_code, result.code.number) == ("DMU", "999")


def test_a_photo_without_a_card_is_unreadable(catalog):
    blank = np.full((1200, 900, 3), WOOD_TABLE, np.uint8)
    assert magic.identify(catalog, blank, "it").status == "unreadable"


def test_the_scan_endpoint_reads_magic_when_asked(catalog):
    app.dependency_overrides[get_conn] = lambda: catalog
    try:
        client = TestClient(app)
        files = {"front": ("card.jpg", jpeg("Sheoldred", "0107/281 M", "DMU EN"), "image/jpeg")}
        body = client.post("/scan?game=magic", files=files).json()
        assert (body["status"], body["match"]["card_id"], body["match"]["game"]) == ("matched", "magic:dmu-107", "magic")
        assert client.post("/scan?game=chess", files=files).status_code == 422
    finally:
        app.dependency_overrides.clear()
