"""From a photo to a Magic card: the scan behind POST /scan?game=magic.

Magic prints its collector code at the bottom left, in small type on the
border (card frames from 2015 on), on two lines:

    0123/280 R        collector number, set size (older frames), rarity letter
    DMU • EN          set code, language

Recent sets print the number alone ('0123 R'). Cards before 2015 print no
number: they are found by their name, printed at the top left.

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

import re
from collections.abc import Iterator

import numpy as np
import psycopg

from app import catalog
from app.games.magic import LANGS
from app.recognition import detect, text
from app.schemas import CardSummary, CollectorCode, Lang, ScanResult

GAME = "magic"
MAX_CANDIDATES = 20

LANG_WORDS = set(LANGS.split("|"))
LOOKALIKE_DIGITS = str.maketrans("OIL", "011")
# 0123/280: the number, then the set size printed on older frames.
NUMBER_AND_TOTAL = re.compile(r"(?<![A-Z0-9])([0-9OIL]{1,4}[A-Z]?)\s*/\s*([0-9OIL]{1,4})(?![0-9])")
TOKEN = re.compile(r"[A-Z0-9★]+")
# Lines of the corner that are not the code: the copyright and the artist.
NOT_CODE = re.compile(r"©|WIZARDS|ILLUS|™|\bTM\b")


def code_corner(card: np.ndarray) -> np.ndarray:
    """Bottom left of the card, where the collector code is printed."""
    height, width = card.shape[:2]
    return card[int(height * 0.90):, : int(width * 0.62)]


def name_strip(card: np.ndarray) -> np.ndarray:
    """Top of the card, where the name is printed (mana cost to its right)."""
    height = card.shape[0]
    return card[: int(height * 0.13), :]


def _number(token: str) -> str | None:
    """A collector number as read ('0123', '12a', 'O12' with an O for 0)."""
    if not 1 <= len(token) <= 5 or not any(ch.isdigit() for ch in token):
        return None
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
        line = line.upper()
        if NOT_CODE.search(line):
            continue
        sizes = set()
        for number, total in NUMBER_AND_TOTAL.findall(line):
            found = _number(number)
            if found and found not in numbers:
                numbers.append(found)
            sizes.add(total)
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


def magic_set_codes(conn: psycopg.Connection) -> set[str]:
    return {row[0] for row in conn.execute(
        "SELECT DISTINCT upper(abbreviation) FROM sets WHERE game = %s AND abbreviation IS NOT NULL",
        (GAME,))}


def _ids(conn: psycopg.Connection, sql: str, params: tuple) -> list[str]:
    return [row[0] for row in conn.execute(sql, params)]


NEWEST_FIRST = " ORDER BY s.release_date DESC NULLS LAST, c.card_id LIMIT 200"


def cards_with_code(conn: psycopg.Connection, set_code: str | None, number: str | None) -> list[str]:
    """Magic cards with this set code and/or number."""
    where, params = ["c.game = %s"], [GAME]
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


def identify(conn: psycopg.Connection, image: np.ndarray, lang: Lang) -> ScanResult:
    """Identify the Magic card in a photo (see detect.decode)."""
    set_codes = magic_set_codes(conn)
    first_code: CollectorCode | None = None
    for view, is_card, _turned in _views(image):
        corner_lines = text.read_lines(code_corner(view) if is_card else view)
        numbers, codes = read_magic_code(corner_lines, set_codes)
        name_lines = text.read_lines(name_strip(view)) if is_card else corner_lines
        raw = " ".join(corner_lines).strip()

        # 1. Set code and number: the printing.
        exact = [i for code in codes for number in numbers for i in cards_with_code(conn, code, number)]
        exact = list(dict.fromkeys(exact))
        if exact:
            ids = by_name(conn, exact, name_lines)
            cards = catalog.summaries_of(conn, ids[:MAX_CANDIDATES], lang)
            if cards:
                code = _code(cards[0].set_code, cards[0].local_number, raw)
                if len(cards) == 1:
                    return _result("matched", code, match=cards[0])
                return _result("ambiguous", code, candidates=cards)

        # 2. The name, among the cards of the set codes or numbers read, else everywhere.
        named = cards_named(conn, name_lines) if is_card else []
        if named:
            read = {i for c in codes[:1] for i in cards_with_code(conn, c, None)}
            read |= {i for n in numbers[:2] for i in cards_with_code(conn, None, n)}
            within = [i for i in named if i in read]
            ids = within or named
            cards = catalog.summaries_of(conn, ids[:MAX_CANDIDATES], lang)
            if cards:
                code = _code(cards[0].set_code, cards[0].local_number, raw) if within else None
                if len(cards) == 1:
                    return _result("matched", code, match=cards[0])
                return _result("ambiguous", code, candidates=cards)

        if first_code is None and (codes or numbers):
            first_code = _code(codes[0] if codes else None, numbers[0] if numbers else None, raw)
    if first_code is not None:
        return _result("not_found", first_code)
    return _result("unreadable")
