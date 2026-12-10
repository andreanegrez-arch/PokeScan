"""Yu-Gi-Oh! (ready).

Catalog: YGOPRODeck API v7 (cardinfo.php), with the card's printings
(card_sets: set code, rarity) and names in Italian (language=it). Its terms:
no more than 20 requests a second, and card images downloaded and served
from our own server, never linked from theirs.

Printed code, right under the illustration: set code, dash, language
letters, number: 'LOB-EN001', 'MP22-IT123'. The oldest prints have no
language letters ('LOB-001').
"""

from app.games.base import Game, dash_code

parse_code = dash_code(
    r"(?P<set_code>[A-Z0-9]{2,5})-(?P<lang>EN|IT|DE|FR|SP|PT|JP|KR|AE|E|G|F|I|S|P)?(?P<number>\d{2,3})"
)

GAME = Game(
    id="yugioh",
    name="Yu-Gi-Oh!",
    status="ready",
    cardmarket_game_id=3,
    cardmarket_id_verified=True,
    catalog_source="YGOPRODeck API v7",
    catalog_url="https://db.ygoprodeck.com/api/v7/cardinfo.php",
    code_example="LOB-EN001",
    code_location="below-art",
    parse_code=parse_code,
    languages=("en", "it"),
    notes="Prezzi Cardmarket legati per nome della carta + nome dell'espansione (il catalogo non ha l'idProduct).",
)
