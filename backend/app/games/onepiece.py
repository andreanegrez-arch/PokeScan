"""One Piece Card Game (planned).

Printed code, bottom right: 'OP01-001', 'ST10-005', 'EB01-012', 'PRB01-001',
promos 'P-001'.

Catalog: no open source verified yet. Candidates: the official card list
(onepiece-cardgame.com/cardlist, terms to check before reading it), or a
community API. Cardmarket's product list has names and expansions but no
collector numbers, so it can join prices to a catalog, not replace one.
Cardmarket's game id for One Piece is believed to be 18: check it against
the real file before the first import.
"""

from app.games.base import Game, dash_code

parse_code = dash_code(r"(?P<set_code>(?:OP|ST|EB|PRB)\d{2}|P)-(?P<number>\d{3})")

GAME = Game(
    id="onepiece",
    name="One Piece",
    status="planned",
    cardmarket_game_id=18,
    cardmarket_id_verified=False,
    catalog_source="da scegliere (lista ufficiale o API della comunità)",
    catalog_url="https://www.onepiece-cardgame.com/cardlist/",
    code_example="OP01-001",
    code_location="bottom-right",
    parse_code=parse_code,
    languages=("en",),
)
