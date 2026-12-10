"""Pokémon TCG: the game Cardoscope started with (live)."""

from app.games.base import Game, GameCode


def parse_code(text: str) -> GameCode | None:
    """Codes as read today by app.codes ('SVI 025/198', '136/189', 'SWSH020')."""
    from app.codes import parse_code as parse  # needs pydantic: imported when used

    code = parse(text)
    if code is None:
        return None
    return GameCode(raw=code.raw, set_code=code.set_code, number=code.number, total=code.total)


GAME = Game(
    id="pokemon",
    name="Pokémon",
    status="live",
    cardmarket_game_id=6,
    cardmarket_id_verified=True,
    catalog_source="TCGdex",
    catalog_url="https://api.tcgdex.net/v2",
    code_example="SVI 025/198",
    code_location="bottom-left",
    parse_code=parse_code,
    languages=("it", "en"),
    notes="Catalogo TCGdex (licenza MIT), prezzi Cardmarket con consenso scritto del 04/12/2026.",
)
