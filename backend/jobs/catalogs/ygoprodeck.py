"""Yu-Gi-Oh! from the YGOPRODeck API (v7, cardinfo.php).

One request returns every card with its printings (`card_sets`); the same
call with language=it gives the Italian names. A printing becomes a card of
the catalog: 'LOB-EN001' is card 'yugioh:LOB-001' of set 'yugioh:LOB'
(language letters dropped: the same printing exists in several languages).
Images must be downloaded and served from our own server (their terms);
image_url keeps their address for that download, not for showing it.
"""

import re
from collections.abc import Iterable
from typing import Any

from jobs.catalogs.common import Catalog

GAME = "yugioh"
API = "https://db.ygoprodeck.com/api/v7/cardinfo.php"
SET_CODE = re.compile(r"(?P<set>[A-Z0-9]{2,5})-(?:[A-Z]{1,2})?(?P<number>\d{2,3})")


def build(cards_en: Iterable[dict[str, Any]], names_it: dict[int, str] | None = None) -> Catalog:
    catalog = Catalog(game=GAME)
    names_it = names_it or {}
    for card in cards_en:
        image = ((card.get("card_images") or [{}])[0]).get("image_url")
        for printing in card.get("card_sets") or []:
            match = SET_CODE.fullmatch(str(printing.get("set_code", "")).upper())
            if not match:
                catalog.skipped += 1
                continue
            sid = f"{GAME}:{match['set']}"
            if sid not in catalog.sets:
                catalog.sets[sid] = (sid, None, None, match["set"], None, None, None, None, GAME)
                catalog.set_translations.append((sid, "en", printing.get("set_name") or match["set"], None))
            cid = f"{GAME}:{match['set']}-{match['number']}"
            catalog.cards[cid] = (
                cid, sid, match["number"], printing.get("set_rarity"), None, None,
                printing["set_code"].upper(), GAME,
            )
            catalog.card_translations.append((cid, "en", card["name"], image))
            if card.get("id") in names_it:
                catalog.card_translations.append((cid, "it", names_it[card["id"]], image))
    catalog.card_translations = list({(r[0], r[1]): r for r in catalog.card_translations}.values())
    return catalog


def italian_names(cards_it: Iterable[dict[str, Any]]) -> dict[int, str]:
    return {card["id"]: card["name"] for card in cards_it if card.get("id") and card.get("name")}
