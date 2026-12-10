"""What every trading card game supported by Cardoscope has to describe.

A game plugs into the same pipeline as Pokémon: a catalog of sets and cards,
Cardmarket's public price guide, and a collector code printed on the card
that the scan reads. A `Game` says where each of these comes from for one
game, and how its code is printed. Nothing here touches the network or the
database: importers and jobs read these settings (see backend/jobs/catalogs).

Status of a game:
    live     in the app today (Pokémon)
    ready    catalog, prices and code reading written and tested on sample
             data; switched on once the catalog is imported on the server
    planned  described, but a source is missing or unverified
"""

import re
from collections.abc import Callable
from dataclasses import dataclass, field
from typing import Literal

Status = Literal["live", "ready", "planned"]

# Cardmarket's public files, one per game (idGame in the file name).
PRICE_GUIDE_URL = "https://downloads.s3.cardmarket.com/productCatalog/priceGuide/price_guide_{}.json"
PRODUCT_LIST_URL = "https://downloads.s3.cardmarket.com/productCatalog/productList/products_singles_{}.json"


@dataclass(frozen=True)
class GameCode:
    """A collector code as printed on a card, split into its parts.

    set_code: the set's printed code ('OP01', 'LOB', 'SVI'); None if the
    card prints none. number: the number within the set, as printed.
    total: the set size printed after a slash, if any.
    """

    raw: str
    set_code: str | None
    number: str
    total: str | None = None
    lang: str | None = None  # language letters printed in the code ('EN' in LOB-EN001)


@dataclass(frozen=True)
class Game:
    id: str                      # 'pokemon', 'magic', ... (stored in the database)
    name: str                    # as shown to users
    status: Status
    # Cardmarket: game id of its public files, and whether it was checked
    # against the real file. An unchecked id must be verified before the
    # first import (see docs/business/multi-gioco.md).
    cardmarket_game_id: int | None
    cardmarket_id_verified: bool
    # Where the catalog (sets, cards, names, images) comes from.
    catalog_source: str
    catalog_url: str
    # Code printed on the card, and where: the scan reads that strip first.
    code_example: str
    code_location: Literal["bottom-left", "bottom-right", "below-art", "bottom-center"]
    parse_code: Callable[[str], GameCode | None] = field(repr=False, compare=False)
    # Languages the catalog has names in (the app shows Italian, then English).
    languages: tuple[str, ...] = ("en",)
    notes: str = ""

    @property
    def price_guide_url(self) -> str | None:
        if self.cardmarket_game_id is None:
            return None
        return PRICE_GUIDE_URL.format(self.cardmarket_game_id)

    @property
    def product_list_url(self) -> str | None:
        if self.cardmarket_game_id is None:
            return None
        return PRODUCT_LIST_URL.format(self.cardmarket_game_id)

    def card_id(self, source_id: str) -> str:
        """Catalog id stored in the database. Pokémon keeps its TCGdex ids
        ('swsh3-136'); other games are prefixed so ids never collide."""
        return source_id if self.id == "pokemon" else f"{self.id}:{source_id}"


def clean(text: str) -> str:
    """Upper case, single spaces, OCR's usual confusions in codes left alone."""
    return " ".join(text.upper().replace("—", "-").replace("–", "-").split())


def dash_code(pattern: str) -> Callable[[str], GameCode | None]:
    """Parser for codes like 'OP01-001' or 'LOB-EN001': set code, dash,
    optional language letters, number. `pattern` must name the groups
    set_code, lang (optional) and number."""
    regex = re.compile(pattern)

    def parse(text: str) -> GameCode | None:
        match = regex.fullmatch(clean(text).replace(" ", ""))
        if not match:
            return None
        groups = match.groupdict()
        return GameCode(
            raw=text.strip(),
            set_code=groups.get("set_code"),
            number=groups["number"],
            lang=groups.get("lang") or None,
        )

    return parse
