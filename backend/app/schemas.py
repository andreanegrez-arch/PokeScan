"""API contract: the shapes of every request parameter and response.

The frontend's TypeScript types are generated from these models
(via the OpenAPI schema), so changing a field here changes it there too.
"""

import datetime as dt
from typing import Literal

from pydantic import BaseModel, Field, field_validator

Lang = Literal["it", "en"]

# Cardmarket prices every card in two versions: the regular printing
# (which for holo rares is itself holo) and the reverse holo.
Variant = Literal["normal", "reverse"]

ScanStatus = Literal["matched", "ambiguous", "unreadable", "not_found"]

# Cardmarket's condition scale.
Condition = Literal[
    "mint", "near_mint", "excellent", "good", "light_played", "played", "poor"
]


class CardBase(BaseModel):
    card_id: str = Field(description="TCGdex card id; other games prefixed ('magic:dmu-123')", examples=["swsh3-136"])
    game: str = Field(default="pokemon", description="The card's game (see GET /games)", examples=["pokemon"])
    name: str = Field(description="In the requested language when available, else English")
    set_name: str
    set_code: str | None = Field(
        description="Set abbreviation; printed on recent cards only", examples=["DAA"]
    )
    local_number: str = Field(description="Number within the set", examples=["136"])
    set_total: int | None = Field(
        description="Official set size, printed after the slash", examples=[189]
    )
    image_url: str | None = Field(
        description="Card image (WebP): small in search results, large in card details"
    )
    image_fallback_url: str | None = Field(
        default=None,
        description="The English image, when image_url is another language's: TCGdex "
        "lists a few images it doesn't have, so show this one if image_url fails to load",
    )
    print_tags: list[str] = Field(
        default_factory=list,
        description="What sets this printing apart from the same card's others (Magic, "
                    "from Scryfall): showcase, extendedart, borderless, fullart, retro, "
                    "etched, prerelease, stamped, promopack, serialized, textured, "
                    "galaxyfoil, surgefoil, doublerainbow…",
        examples=[["showcase"]],
    )

    @field_validator("print_tags", mode="before")
    @classmethod
    def _tags(cls, value):
        if value is None:
            return []
        if isinstance(value, str):
            return [tag for tag in value.split(",") if tag]
        return value


class CardSummary(CardBase):
    price_eur: float | None = Field(
        description="Cardmarket trend price of the normal variant, in EUR"
    )


# ---------------------------------------------------------------------------
# Codes and search
# ---------------------------------------------------------------------------


class CollectorCode(BaseModel):
    """The code printed at the bottom of the card (typed, or read with OCR)."""

    raw: str = Field(description="Text as read", examples=["SVI 025/198"])
    set_code: str | None = Field(
        description="Set abbreviation; printed only on recent cards", examples=["SVI"]
    )
    number: str = Field(examples=["025"])
    total: str | None = Field(
        description="Official set size, printed after the slash", examples=["198"]
    )


class SearchResult(BaseModel):
    code: CollectorCode | None = Field(
        description="The card code read from the query; null when it was searched as a name"
    )
    results: list[CardSummary]


# ---------------------------------------------------------------------------
# Scan
# ---------------------------------------------------------------------------


class Centering(BaseModel):
    left_pct: float = Field(
        description="Left border as % of left + right borders (50 = perfect)",
        examples=[55.0],
    )
    top_pct: float = Field(
        description="Top border as % of top + bottom borders (50 = perfect)",
        examples=[48.0],
    )
    left_minus_right_mm: float | None = Field(
        default=None,
        description="How much wider the left border is than the right, in mm "
        "(negative: the right is wider); unknown when the card's size in the photo is",
        examples=[0.32],
    )
    top_minus_bottom_mm: float | None = Field(
        default=None,
        description="How much wider the top border is than the bottom, in mm "
        "(negative: the bottom is wider)",
        examples=[-0.1],
    )


class ConditionEstimate(BaseModel):
    """Indicative estimate from photos; not a professional grade."""

    estimate: Condition | None = Field(
        description="Indicative condition on Cardmarket's scale"
    )
    front_centering: Centering | None
    back_centering: Centering | None = Field(
        description="Null when no back photo was sent"
    )
    edge_whitening_pct: float | None = Field(
        description="% of the back border showing whitening; null without a back photo"
    )
    notes: list[str] = Field(
        description="Findings in plain words, e.g. 'whitening on the top-left corner'"
    )


class ScanResult(BaseModel):
    status: ScanStatus = Field(
        description=(
            "matched: one card identified from its code, checked or corrected by its "
            "illustration where the edition has fingerprints, or from the illustration "
            "alone when no code could be read. "
            "ambiguous: the code fits several sets; the user picks from candidates. "
            "unreadable: no code could be read; ask for a sharper photo. "
            "not_found: the code was read but matches no known card."
        )
    )
    code: CollectorCode | None = Field(
        description="Null when status is unreadable, or when the card was recognized "
                    "from its illustration alone. Corrected when the illustration showed "
                    "the number was misread (raw keeps what was read)"
    )
    match: CardSummary | None = Field(description="Set only when status is matched")
    candidates: list[CardSummary] = Field(
        description="Cards sharing the code, when status is ambiguous"
    )
    condition: ConditionEstimate | None = Field(
        description="Set when status is matched, ambiguous or not_found"
    )


# ---------------------------------------------------------------------------
# Card details and prices
# ---------------------------------------------------------------------------
    foil: bool | None = Field(
        None,
        description="True when the code reads as a foil's (Magic since 2015 prints a "
                    "star between set and language: 'TMT ★ EN'); null when unknown: older "
                    "foils have no star, and the star may not be read",
    )

class VariantPrices(BaseModel):
    """Cardmarket prices for one variant, in EUR."""

    trend: float | None
    low: float | None
    avg7: float | None
    avg30: float | None


class CardPrices(BaseModel):
    updated_at: dt.date = Field(description="Day of the Cardmarket price guide they come from")
    normal: VariantPrices | None
    reverse: VariantPrices | None = Field(description="Reverse holo; null if not printed")
    shared_with: list[str] = Field(
        description=(
            "Other cards linked to the same Cardmarket product. If not empty, the "
            "catalog may have linked the wrong product, so the prices are uncertain."
        )
    )


class CardDetail(CardBase):
    rarity: str | None = Field(examples=["Uncommon"])
    category: str | None = Field(examples=["Pokemon"], description="Pokemon, Trainer or Energy")
    hp: int | None
    types: list[str] = Field(examples=[["Colorless"]])
    illustrator: str | None
    variants: list[str] = Field(
        description="Printed versions", examples=[["normal", "reverse"]]
    )
    release_date: dt.date | None = Field(description="Release date of the set")
    cardmarket_id: int | None = Field(description="Cardmarket product id")
    prices: CardPrices | None = Field(
        description="Null when the card has no Cardmarket product or it is no longer listed"
    )


class PricePoint(BaseModel):
    date: dt.date
    price: float


class PriceHistory(BaseModel):
    card_id: str
    variant: Variant
    points: list[PricePoint]
