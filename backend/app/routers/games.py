"""GET /games: the trading card games Cardoscope knows, and their state."""

from typing import Literal

from fastapi import APIRouter
from pydantic import BaseModel

from app.games import GAMES

router = APIRouter(tags=["games"])


class GameInfo(BaseModel):
    id: str
    name: str
    status: Literal["live", "ready", "planned"]
    code_example: str
    languages: list[str]


@router.get("/games", response_model=list[GameInfo])
def list_games() -> list[GameInfo]:
    """Every game, live first: the app offers the live ones and shows the
    others as coming soon."""
    order = {"live": 0, "ready": 1, "planned": 2}
    games = sorted(GAMES.values(), key=lambda g: order[g.status])
    return [
        GameInfo(id=g.id, name=g.name, status=g.status, code_example=g.code_example,
                 languages=list(g.languages))
        for g in games
    ]
