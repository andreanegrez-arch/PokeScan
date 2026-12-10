"""Dragon Ball Super Card Game: Fusion World (planned).

Printed code, bottom right: 'FB01-001' (boosters), 'FS01-01' (starter
decks), 'SB01-...', promos 'FP-001'. The older Masters line uses 'BT1-001',
'SD1-01', 'EX01-01', 'TB1-001', 'P-001': read too, so its cards are at
least recognised.

Catalog: no open source verified yet (official card list or a community
API). Cardmarket's game id for Fusion World is not verified: left empty
until checked against the real file.
"""

from app.games.base import Game, dash_code

parse_code = dash_code(
    r"(?P<set_code>(?:FB|FS|SB|EB)\d{2}|FP|BT\d{1,2}|SD\d{1,2}|EX\d{1,2}|TB\d|P)-(?P<number>\d{2,3})"
)

GAME = Game(
    id="dragonball",
    name="Dragon Ball Super Fusion World",
    status="planned",
    cardmarket_game_id=None,
    cardmarket_id_verified=False,
    catalog_source="da scegliere (lista ufficiale o API della comunità)",
    catalog_url="https://www.dbs-cardgame.com/fw/en/cardlist/",
    code_example="FB01-001",
    code_location="bottom-right",
    parse_code=parse_code,
    languages=("en",),
)
