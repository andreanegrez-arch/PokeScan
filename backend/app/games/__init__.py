"""Trading card games Cardoscope knows (see base.py for what a game describes).

To add a game: write a module like magic.py with its GAME, add it to GAMES,
then write its catalog importer in backend/jobs/catalogs.
"""

from app.games import dragonball, magic, onepiece, pokemon, yugioh
from app.games.base import Game, GameCode

GAMES: dict[str, Game] = {
    game.id: game
    for game in (pokemon.GAME, magic.GAME, yugioh.GAME, onepiece.GAME, dragonball.GAME)
}


def get_game(game_id: str) -> Game:
    try:
        return GAMES[game_id]
    except KeyError:
        raise KeyError(f"Unknown game {game_id!r}; known: {', '.join(GAMES)}") from None


def games_with_status(*statuses: str) -> list[Game]:
    return [game for game in GAMES.values() if game.status in statuses]


def guess_game(text: str) -> list[tuple[Game, GameCode]]:
    """Games whose code format the text fits, most specific first.

    A scan that doesn't know the game yet tries them all: 'OP01-001' fits only
    One Piece, '136/189' only Pokémon. Pokémon is tried last among the dash
    codes, because its promo numbers ('SWSH020') look like many things.
    """
    order = ["onepiece", "dragonball", "yugioh", "magic", "pokemon"]
    found = []
    for game_id in order:
        try:
            code = GAMES[game_id].parse_code(text)
        except ImportError:  # Pokémon's parser needs the app's models
            continue
        if code is not None:
            found.append((GAMES[game_id], code))
    return found


__all__ = ["GAMES", "Game", "GameCode", "get_game", "games_with_status", "guess_game"]
