"""CardTrader's API, as the CardTrader jobs use it: read-only GET calls.

The token comes from the environment (CARDTRADER_TOKEN, in the server's
.env) and is never logged. CardTrader allows 1 marketplace call a second;
every call here waits before it goes, and a call that fails for a reason
waiting can fix (no connection, a server error, too many requests) is tried
again a few times before giving up with SourceUnavailable.

Checked on 11 December 2026 (jobs.cardtrader_probe): Pokémon is game 5;
blueprints carry Cardmarket ids (card_market_ids); offers carry condition,
pokemon_language, pokemon_reverse, first_edition, signed, altered, graded.
Checked on 18 December 2026 (API documentation): Magic is game 1; its
blueprints carry card_market_ids and scryfall_id; its offers carry
condition, mtg_language, mtg_foil, signed, altered.

Terms (CardTrader's terms of service, "Web Services, Applications & APIs",
read 18 December 2026): the API may be used without asking to handle one's
inventory; market data (prices, availability) is given on request.
"""

import logging
import os
import time
from collections.abc import Callable
from typing import Any

log = logging.getLogger("cardtrader")

API = "https://api.cardtrader.com/api/v2"
POKEMON_GAME = 5
# CardTrader's game ids, as last checked; game_ids() reads them again from /games.
GAMES = {"pokemon": POKEMON_GAME, "magic": 1}
MARKETPLACE_WAIT = 1.1  # CardTrader: at most 1 marketplace call a second
WAIT = 0.3
RETRY_WAITS = (5, 20, 60)
TIMEOUT = 120  # a popular expansion's offers are a big answer

Get = Callable[[str, dict[str, Any] | None], Any]


class Refused(Exception):
    """CardTrader said no (wrong token, a request it won't serve): waiting won't help."""


class SourceUnavailable(Exception):
    """CardTrader could not be read for now: worth trying again later."""


def token() -> str | None:
    value = os.environ.get("CARDTRADER_TOKEN", "").strip()
    return value or None


def getter(api_token: str, sleep: Callable[[float], None] = time.sleep) -> Get:
    """GET on CardTrader's API: the answer's JSON."""
    import httpx

    client = httpx.Client(timeout=TIMEOUT, follow_redirects=True,
                          headers={"Authorization": f"Bearer {api_token}",
                                   "User-Agent": "Cardoscope (cardoscope.app)"})

    def get(path: str, params: dict[str, Any] | None = None) -> Any:
        sleep(MARKETPLACE_WAIT if path.startswith("/marketplace") else WAIT)
        for wait in (*RETRY_WAITS, None):
            try:
                response = client.get(API + path, params=params)
            except httpx.HTTPError as error:
                problem = type(error).__name__
            else:
                status = response.status_code
                if status == 401:
                    raise Refused("CardTrader refused the token (401): check "
                                  "CARDTRADER_TOKEN in .env")
                if status < 400:
                    try:
                        return response.json()
                    except ValueError:
                        problem = "an answer that is not JSON (cut off?)"
                elif status == 429 or status >= 500:
                    problem = f"HTTP {status}"
                else:
                    raise Refused(f"{path}: HTTP {status}")
            if wait is None:
                raise SourceUnavailable(f"{path} {params or ''}: {problem}, "
                                        f"after {len(RETRY_WAITS)} more tries")
            log.warning("%s: %s, trying again in %d s", path, problem, wait)
            sleep(wait)
        raise AssertionError("unreachable")

    return get


def pokemon_expansions(get: Get) -> list[dict[str, Any]]:
    return game_expansions(get, POKEMON_GAME)


def game_expansions(get: Get, game_id: int) -> list[dict[str, Any]]:
    return [e for e in get("/expansions", None) if e.get("game_id") == game_id]


def _plain(text: Any) -> str:
    import unicodedata
    folded = unicodedata.normalize("NFKD", str(text or "")).encode("ascii", "ignore").decode()
    return "".join(ch for ch in folded.lower() if ch.isalnum())


def game_ids(get: Get, games: list[str]) -> dict[str, int]:
    """Our games -> CardTrader's game id, read from /games by name ("Pokemon",
    "Magic"); a game /games does not name keeps the id last checked (GAMES)."""
    listed = get("/games", None) or []
    if isinstance(listed, dict):  # {"array": [...]} on some versions of the API
        listed = listed.get("array") or listed.get("games") or []
    found: dict[str, int] = {}
    for game in games:
        for item in listed:
            names = (_plain(item.get("name")), _plain(item.get("display_name")))
            if any(n.startswith(game) for n in names) and isinstance(item.get("id"), int):
                found[game] = item["id"]
                break
        else:
            log.warning("CardTrader's /games does not name %s: using id %s", game, GAMES[game])
            found[game] = GAMES[game]
        if found[game] != GAMES[game]:
            log.warning("CardTrader's id for %s is now %s (was %s)", game, found[game], GAMES[game])
    return found


def cardmarket_ids(blueprint: dict[str, Any]) -> list[int]:
    """Cardmarket ids a blueprint carries, whatever the field is called."""
    ids: list[int] = []
    for key in ("card_market_ids", "cardmarket_ids", "mkm_ids"):
        ids += [int(i) for i in blueprint.get(key) or [] if str(i).isdigit()]
    for key in ("card_market_id", "cardmarket_id", "mkm_id"):
        if str(blueprint.get(key) or "").isdigit():
            ids.append(int(blueprint[key]))
    return sorted(set(ids))
