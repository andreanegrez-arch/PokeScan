"""Magic: The Gathering from Scryfall's bulk data.

`default_cards` lists every printing once, in English or in its only
language, with `cardmarket_id`. `all_cards` adds the printings in other
languages (Italian names); it is much larger, so it is optional.
Scryfall asks for its bulk files at most once a day.
"""

from collections.abc import Iterable
from typing import Any

from jobs.catalogs.common import Catalog, as_date

GAME = "magic"
BULK_INDEX = "https://api.scryfall.com/bulk-data"
# Layouts that are not cards one can own (tokens are, but have no prices on
# Cardmarket's singles list and would crowd the search).
SKIPPED_LAYOUTS = {"art_series", "token", "double_faced_token", "emblem", "vanguard", "scheme", "planar"}


def set_id(code: str) -> str:
    return f"{GAME}:{code.lower()}"


def card_id(card: dict[str, Any]) -> str:
    return f"{GAME}:{card['set'].lower()}-{card['collector_number']}"


def image(card: dict[str, Any]) -> str | None:
    uris = card.get("image_uris") or ((card.get("card_faces") or [{}])[0].get("image_uris") or {})
    return uris.get("normal") or uris.get("large")


# Scryfall's frame effects and promo types worth telling a printing apart by,
# with the tag we keep (shown by the scan's choices).
FRAME_EFFECTS = {"showcase": "showcase", "extendedart": "extendedart", "etched": "etched",
                 "inverted": "inverted", "shatteredglass": "showcase"}
PROMO_TYPES = {"prerelease": "prerelease", "datestamped": "prerelease", "planeswalkerstamped": "stamped",
               "stamped": "stamped", "promopack": "promopack", "serialized": "serialized",
               "textured": "textured", "galaxyfoil": "galaxyfoil", "surgefoil": "surgefoil",
               "doublerainbow": "doublerainbow", "buyabox": "buyabox", "bundle": "bundle",
               "boxtopper": "boxtopper", "gilded": "gilded", "halofoil": "halofoil"}


def print_tags(card: dict[str, Any]) -> list[str]:
    """What sets this printing apart from the same card's others, in a stable order."""
    tags: list[str] = []

    def add(tag: str) -> None:
        if tag not in tags:
            tags.append(tag)

    if card.get("border_color") == "borderless":
        add("borderless")
    for effect in card.get("frame_effects") or []:
        if effect in FRAME_EFFECTS:
            add(FRAME_EFFECTS[effect])
    if card.get("full_art") and "borderless" not in tags:
        add("fullart")
    # An old frame on a recent card: a retro reprint.
    if card.get("frame") in ("1993", "1997") and str(card.get("released_at") or "") >= "2019":
        add("retro")
    if "etched" in (card.get("finishes") or []) and "etched" not in tags:
        add("etched")
    for promo in card.get("promo_types") or []:
        if promo in PROMO_TYPES:
            add(PROMO_TYPES[promo])
    return tags


def build(cards: Iterable[dict[str, Any]]) -> Catalog:
    catalog = Catalog(game=GAME)
    for card in cards:
        # Digital-only printings (Arena, MTGO) are not cards one can scan.
        if card.get("digital") or card.get("layout") in SKIPPED_LAYOUTS or not card.get("set") or not card.get("collector_number"):
            catalog.skipped += 1
            continue
        sid = set_id(card["set"])
        lang = card.get("lang", "en")
        if sid not in catalog.sets:
            catalog.sets[sid] = (
                sid, card.get("set_type"), None, card["set"].upper(), None, None,
                card.get("set_uri"), as_date(card.get("released_at")), GAME,
            )
            catalog.set_translations.append((sid, "en", card.get("set_name") or card["set"].upper(), None))
        cid = card_id(card)
        if lang == "en" or cid not in catalog.cards:
            catalog.cards[cid] = (
                cid, sid, card["collector_number"], card.get("rarity"), card.get("artist"),
                card.get("cardmarket_id"), None, GAME,
            )
            if card.get("id"):  # the English printing's Scryfall id, as CardTrader gives it
                catalog.source_ids[cid] = str(card["id"])
            if card.get("border_color"):
                catalog.borders[cid] = card["border_color"]
            catalog.tags[cid] = ",".join(print_tags(card))
        name = card.get("printed_name") if lang != "en" else None
        catalog.card_translations.append((cid, "it" if lang == "it" else "en", name or card["name"], image(card)))
    # The set's size as printed on older cards ('107/143'): its numbered cards.
    numbered: dict[str, int] = {}
    for row in catalog.cards.values():
        if str(row[2]).isdigit():
            numbered[row[1]] = numbered.get(row[1], 0) + 1
    for sid, row in catalog.sets.items():
        if numbered.get(sid):
            catalog.sets[sid] = row[:4] + (numbered[sid],) + row[5:]
    # One name per card and language: the last read wins.
    catalog.card_translations = list({(row[0], row[1]): row for row in catalog.card_translations}.values())
    return catalog


def bulk_item(index: dict[str, Any], kind: str = "default_cards") -> dict[str, Any]:
    for item in index.get("data", []):
        if item.get("type") == kind:
            return item
    raise ValueError(f"Scryfall's bulk index has no {kind!r} file")


# Where the file is, in the order we prefer. Since December 2026 Scryfall
# gives it as JSON Lines (one card per line, jsonl_download_uri); before, as
# one JSON array (download_uri).
DOWNLOAD_KEYS = (("jsonl_download_uri", "jsonl"), ("download_uri", "json"), ("permalink_uri", "json"))


def download(item: dict[str, Any]) -> tuple[str, str] | None:
    """(address, "jsonl" or "json") of a bulk item; None: ask the item's own page (uri)."""
    for key, kind in DOWNLOAD_KEYS:
        if isinstance(item.get(key), str) and item[key]:
            return item[key], kind
    return None


def download_url(item: dict[str, Any]) -> str | None:
    found = download(item)
    return found[0] if found else None


def bulk_url(index: dict[str, Any], kind: str = "default_cards") -> str:
    item = bulk_item(index, kind)
    url = download_url(item)
    if url is None:
        raise ValueError(f"Scryfall's {kind!r} item has no download address (keys: {sorted(item)})")
    return url
