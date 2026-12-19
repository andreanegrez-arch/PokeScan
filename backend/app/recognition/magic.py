"""From a photo to a Magic card: the scan behind POST /scan?game=magic.

Magic prints its collector code at the bottom left, in small type on the
border (card frames from 2015 on), on two lines:

    0123/280 R        collector number, set size (older frames), rarity letter
    DMU • EN          set code, language

Recent sets print the number alone ('0123 R'). Cards from about 1998 to
2014 print the number and the set size at the end of the copyright line
('™ & © 1993-2002 Wizards of the Coast, Inc. 107/143'), with no set code:
the number, the set size and the copyright year find the set. Older cards
print no number: they are found by their name, printed at the top left
(in English, or in Italian when the catalogue has the Italian printings).

1. Find the card in the photo and straighten it (detect.py, as for Pokémon);
   no outline: the photo may be cropped to the card, or the whole photo is read.
2. Read the bottom left corner with OCR: the set codes read are kept only if
   they are Magic sets of the catalog (so 'R' or 'EN' are never one), the
   numbers in the order found (the one before a slash first).
3. A set code and a number: that printing. Several (OCR read two numbers):
   the name at the top picks; else the user does.
4. No set code, or no card with that code: the name at the top, among the
   cards of the set codes or numbers read, else among every printing of
   that name. Every printing of a name is offered, newest first: the user
   picks which (the set symbol is not read).
5. Nothing read anywhere: 'unreadable'. A code read that no card has, and no
   name: 'not_found'.

The condition is not estimated yet for Magic: condition.py measures
Pokémon's yellow and silver borders. Each turn of the card is read too, as
for Pokémon (upside down).
"""

import logging
import re
from collections.abc import Iterator

import cv2
import numpy as np
import psycopg

from app import catalog
from app.games.magic import LANGS
from app.recognition import detect, text
from app.schemas import CardSummary, CollectorCode, Lang, ScanResult

log = logging.getLogger(__name__)

GAME = "magic"
MAX_CANDIDATES = 20

LANG_WORDS = set(LANGS.split("|"))
LOOKALIKE_DIGITS = str.maketrans("OIL", "011")
# 0123/280: the number, then the set size printed on older frames.
NUMBER_AND_TOTAL = re.compile(r"(?<![A-Z0-9])([0-9OIL]{1,4}[A-Z]?)\s*/\s*([0-9OIL]{1,4})(?![0-9])")
# The star between set and language ('TMT ★ EN') marks a foil: a separator here.
TOKEN = re.compile(r"[A-Z0-9]+")
# The rarity letter printed next to the number ('L 0257', 'R 0107', '0107 R'):
# common, uncommon, rare, mythic, land, special, token, promo.
RARITY = "CURMLSTP"
# Lines of the strip that are not the code: the copyright and the artist. Old
# frames print the number and the set size at the end of the copyright line:
# only those are read there. OCR misreads them ('Woards', 'Ine.', no ©), so
# the copyright is also known by its years ('1993-2001') or by 'Coast'.
NOT_CODE = re.compile(r"©|W\w{0,2}ARDS|COAST|ILLUS|™|\bTM\b|\(C\)|\bIN[CE]\b")
YEAR = re.compile(r"(?<!\d)(19[89]\d|20[0-4]\d)(?!\d)")
# '1993-2001', also misread ('1093-2001', '1903-2001', '1993 2001').
YEAR_RANGE = re.compile(r"(?<!\d)1\d{3}\s*[-–—]?\s*(?:19[89]\d|20[0-4]\d)(?!\d)")
# On a copyright line, a 4-digit number from 1000 on before the copyright
# words is a year, read well or not ('1903', '2001'); collector numbers there
# are zero-padded ('0107').
YEARLIKE = re.compile(r"(?<![0-9A-Z])[12][0-9]{3}(?![0-9])")
# The number and the set size at the end of the copyright line, as OCR gives
# them: '334/350', '334 350', or glued '334350'.
TRAILING_PAIR = re.compile(r"(?<![0-9])([0-9OIL]{1,4})\s*[/ ]\s*([0-9OIL]{2,4})\s*\W*$")
TRAILING_GLUED = re.compile(r"(?<![0-9])([0-9]{4,7})\s*\W*$")
# A number over a set size smaller than this is a creature's power and
# toughness ('3/3'), not a code.
MIN_SET_SIZE = 20
MAX_SET_SIZE = 1000


def code_strip(card: np.ndarray) -> np.ndarray:
    """Bottom of the card: the code at the left (recent frames) or at the end
    of the copyright line (older frames)."""
    height = card.shape[0]
    return card[int(height * 0.89):, :]


def _pairs(line: str) -> list[tuple[str, str]]:
    """'number/size' pairs of a line, power and toughness left out."""
    return [(n, t) for n, t in NUMBER_AND_TOTAL.findall(line)
            if int(t.translate(LOOKALIKE_DIGITS)) >= MIN_SET_SIZE]


def split_copyright(line: str) -> tuple[str, str]:
    """(what comes before the copyright or the artist, the rest); no copyright: (line, '')."""
    starts = [m.start() for m in (NOT_CODE.search(line), YEAR_RANGE.search(line)) if m]
    if not starts:
        return line, ""
    return line[: min(starts)], line[min(starts):]


def copyright_pair(tail: str) -> tuple[str, int] | None:
    """The number and the set size at the end of the copyright line, however
    OCR wrote them ('… Inc. 334/350', '… 334 350', '… 334350')."""
    tail = YEAR_RANGE.sub(" ", tail)
    pairs = _pairs(tail)
    if pairs:
        number, total = pairs[-1]
    elif m := TRAILING_PAIR.search(tail):
        number, total = m.groups()
    elif m := TRAILING_GLUED.search(tail):
        digits = m.group(1)  # glued: the split with a plausible number and set size
        splits = [(digits[:i], digits[i:]) for i in range(1, len(digits))]
        splits = [(n, t) for n, t in splits if not t.startswith("0")
                  and MIN_SET_SIZE <= int(t) <= MAX_SET_SIZE and int(n) <= int(t)]
        if len(splits) != 1:
            return None
        number, total = splits[0]
    else:
        return None
    found = _number(number)
    size = int(total.translate(LOOKALIKE_DIGITS))
    if not found or not MIN_SET_SIZE <= size <= MAX_SET_SIZE:
        return None
    return found, size


def read_print_details(lines: list[str]) -> tuple[dict[str, int], int | None]:
    """Set sizes printed after the numbers ('107/143' -> {'107': 143}) and the
    last copyright year; for the older frames' code."""
    sizes: dict[str, int] = {}
    years: list[int] = []
    for line in lines:
        head, tail = split_copyright(line.upper())
        for number, total in _pairs(head):
            found = _number(number)
            if found:
                sizes.setdefault(found, int(total.translate(LOOKALIKE_DIGITS)))
        if tail:
            pair = copyright_pair(tail)
            if pair:
                sizes.setdefault(*pair)
            for span in YEAR_RANGE.findall(line.upper()) or [tail]:  # '1903-2001': its last year
                years.extend(int(y) for y in YEAR.findall(span))
    return sizes, max(years) if years else None


def name_strip(card: np.ndarray) -> np.ndarray:
    """Top of the card, where the name is printed (mana cost to its right)."""
    height = card.shape[0]
    return card[: int(height * 0.13), :]


def _number(token: str) -> str | None:
    """A collector number as read ('0123', '12a', 'O12' with an O for 0)."""
    if not 1 <= len(token) <= 5 or not any(ch.isdigit() for ch in token):
        return None
    # A rarity letter read together with a four-digit number ('L0257', '0107R').
    if len(token) == 5 and token[0] in RARITY and token[1:].isdigit():
        token = token[1:]
    elif len(token) == 5 and token[-1] in RARITY and token[:-1].isdigit():
        token = token[:-1]
    digits, letter = (token[:-1], token[-1]) if token[-1].isalpha() and len(token) > 1 else (token, "")
    if letter in "OIL":  # a lookalike digit, not a letter after the number
        digits, letter = token, ""
    digits = digits.translate(LOOKALIKE_DIGITS)
    if not digits.isdigit() or len(digits) > 4:
        return None
    return (digits.lstrip("0") or "0") + letter.lower()


def read_magic_code(lines: list[str], set_codes: set[str]) -> tuple[list[str], list[str]]:
    """The numbers and the set codes read in the corner's lines, most likely first.

    `set_codes`: the catalog's Magic set codes, upper case: a word is a set
    code only if it is one, or one followed by a language ('DMUEN').
    """
    numbers: list[str] = []
    codes: list[str] = []
    for line in lines:
        # The copyright and the artist: their number/size only, never their
        # years or names. OCR may read them on the code's own line
        # ('STA • IT  ANATO FINNSTARK  ™ & © 2021 WIZARDS'): what comes before is kept.
        line, tail = split_copyright(line.upper())
        sizes = set()
        for number, total in _pairs(line):
            found = _number(number)
            if found and found not in numbers:
                numbers.append(found)
            sizes.add(total)
        pair = copyright_pair(tail) if tail else None
        if pair and pair[0] not in numbers:
            numbers.append(pair[0])
        if tail:  # a year just before the copyright words ('1903-2001 Wiards') is no number
            line = YEARLIKE.sub(" ", line)
        line = NUMBER_AND_TOTAL.sub(" ", line)  # power and toughness ('3/3') too
        for token in TOKEN.findall(line):
            if token in sizes:
                continue
            if any(ch.isalpha() for ch in token):
                word = token
                for lang in sorted(LANG_WORDS, key=len, reverse=True):
                    if word not in set_codes and word.endswith(lang) and word[: -len(lang)] in set_codes:
                        word = word[: -len(lang)]
                if word in set_codes and word not in LANG_WORDS and word not in codes:
                    codes.append(word)
                    continue
            found = _number(token)
            if found and found not in numbers and token not in LANG_WORDS:
                numbers.append(found)
    return numbers, codes


FOIL_STAR = re.compile(r"[★☆✩✭✮*]")


# Some older premium printings put the star by the number in the copyright line ('★334/350').
STAR_BY_NUMBER = re.compile(r"[★☆✩✭✮]\s*\d{1,4}\s*/\s*\d{2,4}|\d{1,4}\s*/\s*\d{2,4}\s*[★☆✩✭✮]")


def reads_foil(lines: list[str]) -> bool:
    """The foil star read in the code ('TMT ★ EN', 'DMU*EN'), before any
    copyright, or by the number of an older premium card ('★334/350')."""
    return any(FOIL_STAR.search(split_copyright(line.upper())[0]) or STAR_BY_NUMBER.search(line)
               for line in lines)


def magic_set_codes(conn: psycopg.Connection) -> set[str]:
    return {row[0] for row in conn.execute(
        "SELECT DISTINCT upper(abbreviation) FROM sets WHERE game = %s AND abbreviation IS NOT NULL",
        (GAME,))}


def _ids(conn: psycopg.Connection, sql: str, params: tuple) -> list[str]:
    return [row[0] for row in conn.execute(sql, params)]


NEWEST_FIRST = " ORDER BY s.release_date DESC NULLS LAST, c.card_id LIMIT 200"


def cards_with_code(conn: psycopg.Connection, set_code: str | None, number: str | None,
                    set_size: int | None = None, year: int | None = None) -> list[str]:
    """Magic cards with this set code and/or number; `set_size` and `year`
    (copyright) narrow the sets when the code has no set code (older frames)."""
    where, params = ["c.game = %s"], [GAME]
    if set_size is not None:
        where.append("s.official_count = %s")
        params.append(set_size)
    if year is not None:  # the set's release year (callers try the year after too)
        where.append("extract(year FROM s.release_date) = %s")
        params.append(year)
    if set_code is not None:
        where.append("upper(s.abbreviation) = %s")
        params.append(set_code)
    if number is not None:
        where.append("ltrim(lower(c.local_number), '0') = %s")
        params.append(number.lstrip("0") or "0")
    return _ids(conn, "SELECT c.card_id FROM cards c JOIN sets s ON s.set_id = c.set_id WHERE "
                + " AND ".join(where) + NEWEST_FIRST, tuple(params))


def cards_named(conn: psycopg.Connection, lines: list[str]) -> list[str]:
    """Every printing of the name read at the top, newest first: the longest
    name found in the lines wins ('Llanowar Elves' over 'Elves')."""
    found_text = " ".join(lines)
    best: tuple[int, list[str]] = (0, [])
    for line in sorted({ln.strip() for ln in lines if len(text.normalize(ln)) >= 3}, key=len, reverse=True):
        for name, ids in _printings_like(conn, line).items():
            if text.name_in_text(name, found_text):
                size = len(text.normalize(name))
                if size > best[0]:
                    best = (size, ids)
                elif size == best[0]:
                    best[1].extend(i for i in ids if i not in best[1])
    return best[1]


def _printings_like(conn: psycopg.Connection, line: str) -> dict[str, list[str]]:
    """Names of Magic cards close to the line, with their printings."""
    words = re.findall(r"[^\W\d_]{3,}", line)
    if not words:
        return {}
    # The words in order, then the longest alone (another word may be misread).
    patterns = ["%" + "%".join(words[:3]) + "%", "%" + max(words, key=len) + "%"]
    found: dict[str, list[str]] = {}
    for pattern in dict.fromkeys(patterns):
        for name, card_id in conn.execute(
                "SELECT t.name, c.card_id FROM card_translations t JOIN cards c ON c.card_id = t.card_id"
                " JOIN sets s ON s.set_id = c.set_id WHERE c.game = %s AND t.name ILIKE %s"
                " ORDER BY s.release_date DESC NULLS LAST, c.card_id LIMIT 400", (GAME, pattern)):
            if card_id not in found.setdefault(name, []):
                found[name].append(card_id)
        if found:
            break
    return found


# Digits OCR mistakes for one another in small print.
CONFUSED = {"3": "58", "5": "36", "8": "36", "6": "58", "1": "7", "7": "1", "0": "8"}


def lookalikes(number: str) -> list[str]:
    """The number with one digit swapped for one OCR confuses it with ('354' -> '334', …)."""
    found = []
    for i, ch in enumerate(number):
        for other in CONFUSED.get(ch, ""):
            candidate = (number[:i] + other + number[i + 1:]).lstrip("0") or "0"
            if candidate not in found and candidate != number:
                found.append(candidate)
    return found


def named_in(conn: psycopg.Connection, ids: list[str], lines: list[str]) -> list[str]:
    """Of these cards, those whose name is read in the lines."""
    if not ids or not lines:
        return []
    names = catalog.names_of(conn, ids)
    found_text = " ".join(lines)
    return [i for i in ids if any(text.name_in_text(n, found_text) for n in names.get(i, []))]


def released_in(conn: psycopg.Connection, ids: list[str], year: int) -> list[str]:
    """Of these cards, those of sets released in the copyright year (else the
    year after: sets out early in the year), in order."""
    for when in (year, year + 1):
        found = set(_ids(conn, "SELECT c.card_id FROM cards c JOIN sets s ON s.set_id = c.set_id"
                               " WHERE c.card_id = ANY(%s) AND extract(year FROM s.release_date) = %s",
                         (ids, when)))
        if found:
            return [i for i in ids if i in found]
    return []


def by_name(conn: psycopg.Connection, ids: list[str], lines: list[str]) -> list[str]:
    """Of these cards, those whose name is read at the top; none read: all of them."""
    if len(ids) < 2 or not lines:
        return ids
    names = catalog.names_of(conn, ids)
    found_text = " ".join(lines)
    scores = {i: max((len(text.normalize(n)) for n in names.get(i, []) if text.name_in_text(n, found_text)), default=0)
              for i in ids}
    best = max(scores.values(), default=0)
    return [i for i in ids if scores[i] == best] if best else ids


def _views(image: np.ndarray) -> Iterator[tuple[np.ndarray, bool, bool]]:
    """(view, is a card, turned upside down), most likely first."""
    corners = detect.find_card_outline(image)
    cards = []
    if corners is not None:
        cards.append(detect.straighten(image, corners))
        cards.append(detect.straighten(image, detect.enlarge(corners)))
    cropped = detect.as_card(image)
    if cropped is not None:
        cards.append(cropped)
    for card in cards:
        yield card, True, False
        yield detect.upside_down(card), True, True
    yield image, False, False


def _result(status, code=None, match=None, candidates=()) -> ScanResult:
    return ScanResult(status=status, code=code, match=match, candidates=list(candidates), condition=None)


def _code(set_code: str | None, number: str | None, raw: str) -> CollectorCode | None:
    if number is None and set_code is None:
        return None
    return CollectorCode(raw=raw, set_code=set_code, number=number or "", total=None)


def border_of(card: np.ndarray) -> str | None:
    """'black' or 'white' for a straightened card's outer border (old core
    sets are white-bordered, expansions black); None when unclear."""
    height, width = card.shape[:2]
    gray = cv2.cvtColor(card, cv2.COLOR_BGR2GRAY) if card.ndim == 3 else card
    dx, dy = max(2, int(width * 0.025)), max(2, int(height * 0.02))
    bands = [gray[int(height * 0.2):int(height * 0.8), int(width * 0.006):dx],
             gray[int(height * 0.2):int(height * 0.8), width - dx:width - int(width * 0.006)],
             gray[int(height * 0.004):dy, int(width * 0.2):int(width * 0.8)],
             gray[height - dy:height - int(height * 0.004), int(width * 0.2):int(width * 0.8)]]
    values = [float(np.median(band)) for band in bands if band.size]
    if not values:
        return None
    level = float(np.median(values))
    return "black" if level < 85 else "white" if level > 170 else None


def with_border(conn: psycopg.Connection, ids: list[str], border: str | None) -> list[str]:
    """Of these cards, those printed with this border, in order; none or no border known: all."""
    if border is None or len(ids) < 2:
        return ids
    found = set(_ids(conn, "SELECT card_id FROM cards WHERE card_id = ANY(%s) AND border_color = %s",
                     (ids, border)))
    kept = [i for i in ids if i in found]
    return kept or ids


def identify(conn: psycopg.Connection, image: np.ndarray, lang: Lang) -> ScanResult:
    """Identify the Magic card in a photo (see detect.decode).

    Each view is tried in turn. One card found is returned at once; several
    are kept (the shortest list) while the other views are tried, since
    another view may read the code, or the year, that picks one.
    """
    set_codes = magic_set_codes(conn)
    first_code: CollectorCode | None = None
    best: ScanResult | None = None  # an ambiguous result, while other views are tried

    def keep(found: ScanResult) -> None:
        nonlocal best
        if best is None or len(found.candidates) < len(best.candidates):
            best = found
    views = list(_views(image))
    # The border, from the first straightened view that shows it: the tight
    # outline may follow the coloured frame inside a black border.
    border = next((b for v, is_card, turned in views if is_card and not turned
                   for b in [border_of(v)] if b), None)

    star = False  # the foil star, read in any view

    def result(ids: list[str], code_of) -> ScanResult | None:
        cards = catalog.summaries_of(conn, with_border(conn, ids, border)[:MAX_CANDIDATES], lang)
        if not cards:
            return None
        code = code_of(cards[0])
        found = (_result("matched", code, match=cards[0]) if len(cards) == 1
                 else _result("ambiguous", code, candidates=cards))
        found.foil = True if star else None
        return found

    for view, is_card, _turned in views:
        corner_lines = text.read_lines(code_strip(view) if is_card else view)
        numbers, codes = read_magic_code(corner_lines, set_codes)
        sizes, year = read_print_details(corner_lines)
        star = star or reads_foil(corner_lines)
        name_lines = text.read_lines(name_strip(view)) if is_card else corner_lines
        raw = " ".join(corner_lines).strip()
        # WARNING so it reaches the container log (no logging set up for INFO); while tuning
        log.warning("magic scan view %s: strip=%r name=%r numbers=%s codes=%s sizes=%s year=%s border=%s foil=%s",
                    "card" if is_card else "photo", corner_lines, name_lines[:3], numbers, codes, sizes,
                    year, border, star)

        # 1. Set code and number: the printing.
        exact = [i for code in codes for number in numbers for i in cards_with_code(conn, code, number)]
        exact = list(dict.fromkeys(exact))
        if exact:
            found = result(by_name(conn, exact, name_lines),
                           lambda card: _code(card.set_code, card.local_number, raw))
            if found and found.status == "matched":
                return found
            if found:
                keep(found)

        # 1b. Older frames: number and set size, no set code; the copyright year helps.
        if not exact:
            for number in numbers[:2]:
                if number not in sizes:
                    continue
                # A set's cards carry the copyright of its release year, or of the
                # year before for sets out early in the year: that year first.
                hits: list[str] = []
                for when in ([year, year + 1] if year is not None else []) + [None]:
                    hits = cards_with_code(conn, None, number, sizes[number], when)
                    if hits:
                        break
                if not hits:
                    # A misread digit ('354' for 334): the lookalike numbers of a set of
                    # that size, kept only when the name read at the top is theirs.
                    near = [i for other in lookalikes(number)
                            for i in cards_with_code(conn, None, other, sizes[number])]
                    named_near = named_in(conn, near, name_lines)
                    dated_near = released_in(conn, named_near, year) if year is not None else []
                    hits = dated_near or named_near
                if hits and len(hits) <= MAX_CANDIDATES:
                    found = result(by_name(conn, hits, name_lines),
                                   lambda card: _code(None, card.local_number, raw))
                    if found and found.status == "matched":
                        return found
                    if found:
                        keep(found)

        # 2. The name, among the cards of the set codes or numbers read, else everywhere.
        named = cards_named(conn, name_lines) if is_card else []
        if named:
            read = {i for c in codes[:1] for i in cards_with_code(conn, c, None)}
            read |= {i for n in numbers[:2] for i in cards_with_code(conn, None, n)}
            within = [i for i in named if i in read]
            # No number read: the copyright year still narrows the printings.
            dated = released_in(conn, named, year) if year is not None and not within else []
            found = result(within or dated or named,
                           lambda card: _code(card.set_code, card.local_number, raw) if within else None)
            if found and found.status == "matched":
                return found
            if found:
                keep(found)  # another view may still read the code

        if first_code is None and (codes or numbers):
            first_code = _code(codes[0] if codes else None, numbers[0] if numbers else None, raw)
    if best is not None:
        best.foil = True if star else None
        return best
    if first_code is not None:
        return _result("not_found", first_code)
    return _result("unreadable")
