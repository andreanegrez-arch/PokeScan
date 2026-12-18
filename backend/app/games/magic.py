"""Magic: The Gathering (live: search, card pages, shop sessions and the scan: app/recognition/magic.py).

Catalog: Scryfall bulk data. Every printing has its own Scryfall id, set
code, collector number and, for most cards, Cardmarket's idProduct
(`cardmarket_id`), so prices join without guessing. Scryfall asks for its
bulk files instead of one request per card, at most once a day, and for its
images to be shown with credit and unchanged.

Printed code (card frames from 2015 on), bottom left, two lines:
    0123/280 R        collector number, set size (older), rarity letter
    DMU • EN          set code, language
Recent sets print the number alone ('0123 R'). Cards before 2015 print no
number: they are found by name and illustration only.
"""

import re

from app.games.base import Game, GameCode, clean

LANGS = "EN|IT|DE|FR|ES|SP|PT|JA|JP|KO|RU|ZHS|ZHT|CS|CT"
NUMBER = r"(?P<number>[A-Z]?\d{1,4}[A-Z★]?)(?:\s*/\s*(?P<total>\d{1,4}))?"
SET = r"(?P<set_code>[A-Z0-9]{3,5})"
FORMS = [
    # 0123/280 R DMU • EN   or   0123 R DMU EN
    re.compile(rf"{NUMBER}(?:\s+[CURMLSTP])?\s+{SET}(?:\s*[•·.\-]?\s*(?P<lang>{LANGS}))?"),
    # DMU 0123   (set code typed first in the manual search)
    re.compile(rf"{SET}\s+{NUMBER}"),
]


def parse_code(text: str) -> GameCode | None:
    cleaned = clean(text)
    for form in FORMS:
        match = form.fullmatch(cleaned)
        if match and re.search(r"[A-Z]", match["set_code"]):
            groups = match.groupdict()
            return GameCode(
                raw=text.strip(),
                set_code=groups["set_code"],
                number=groups["number"].lstrip("0") or "0",
                total=groups.get("total"),
                lang=groups.get("lang"),
            )
    return None


GAME = Game(
    id="magic",
    name="Magic: The Gathering",
    status="live",
    cardmarket_game_id=1,
    cardmarket_id_verified=True,
    catalog_source="Scryfall (bulk data)",
    catalog_url="https://api.scryfall.com/bulk-data",
    code_example="0123/280 R · DMU • EN",
    code_location="bottom-left",
    parse_code=parse_code,
    languages=("en", "it"),
    notes="Scryfall: file bulk scaricati al massimo una volta al giorno, immagini mostrate con credito e senza modifiche; termini da rileggere prima del lancio.",
)
