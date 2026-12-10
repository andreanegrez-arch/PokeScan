"""Joining a game's catalog to Cardmarket's product ids by name.

Scryfall gives Magic cards their idProduct; Yu-Gi-Oh!'s source doesn't.
Cardmarket's public product list (products_singles_<idGame>.json) has every
single with its name and expansion id. A card whose name matches exactly
one product gets its id; names shared by several printings stay unmatched
(no guess), to be fixed by hand like Pokémon's CARDMARKET_ID_FIXES.
"""

from collections import defaultdict
from typing import Any


def unique_names(product_list: dict[str, Any]) -> dict[str, int]:
    """Product name (case-insensitive) -> idProduct, for names used once."""
    by_name: dict[str, list[int]] = defaultdict(list)
    for product in product_list.get("products", []):
        if product.get("name") and product.get("idProduct"):
            by_name[product["name"].casefold()].append(product["idProduct"])
    return {name: ids[0] for name, ids in by_name.items() if len(ids) == 1}


def join_ids(cards: dict[str, tuple], names: dict[str, str], product_list: dict[str, Any]) -> int:
    """Fill cardmarket_id (index 5 of a card row) where the name is unique.

    `names`: card_id -> English name. Returns how many cards got an id.
    """
    ids = unique_names(product_list)
    joined = 0
    for card_id, row in list(cards.items()):
        if row[5] is None and (pid := ids.get(names.get(card_id, "").casefold())):
            cards[card_id] = (*row[:5], pid, *row[6:])
            joined += 1
    return joined
