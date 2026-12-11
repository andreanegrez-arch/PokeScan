"""One-off check of CardTrader's API before building condition prices.

Reads, never writes: no database change, no order, no cart. It answers what
the plan in the project doc "prezzi-per-condizione" leaves open:

- does the token work, and which game id is Pokémon;
- how many Pokémon expansions CardTrader has;
- for a few sample expansions: the blueprints' fields, whether they carry
  Cardmarket ids (and how many of those are cards in our catalog), and the
  offers on sale: their properties (condition, language, reverse...),
  currencies and how many per condition.

Sellers' names and details are never printed. The token is read from the
environment (CARDTRADER_TOKEN, set in the server's .env) and never printed.

Run on the server:
    docker compose -f docker-compose.prod.yml run --rm -T api python -m jobs.cardtrader_probe
    ... python -m jobs.cardtrader_probe --expansion "Base Set" --expansion "Evolving Skies"
"""

import argparse
import json
import logging
import os
import sys
import time
from collections import Counter
from collections.abc import Callable, Iterable
from typing import Any

log = logging.getLogger("cardtrader_probe")

API = "https://api.cardtrader.com/api/v2"
# The marketplace allows 1 call a second; every other call waits less.
MARKETPLACE_WAIT = 1.1
WAIT = 0.3
RETRY_WAITS = (5, 20, 60)
DEFAULT_SAMPLES = ("Base Set", "Evolving Skies")  # plus the newest expansion
# Fields of an offer that say who sells it: never printed.
SELLER_FIELDS = {"user", "seller", "username", "hub_sha", "description", "uploaded_images"}

Get = Callable[[str, dict[str, Any] | None], Any]


class ProbeError(Exception):
    pass


def http_getter(token: str, sleep: Callable[[float], None] = time.sleep) -> Get:
    """GET on CardTrader's API, tried again on 429 and server errors."""
    import httpx

    client = httpx.Client(timeout=60, headers={"Authorization": f"Bearer {token}",
                                               "User-Agent": "Cardoscope probe"})

    def get(path: str, params: dict[str, Any] | None = None) -> Any:
        sleep(MARKETPLACE_WAIT if path.startswith("/marketplace") else WAIT)
        for wait in (*RETRY_WAITS, None):
            try:
                response = client.get(API + path, params=params)
            except httpx.HTTPError as error:
                problem = f"{type(error).__name__}"
            else:
                if response.status_code == 401:
                    raise ProbeError("CardTrader refused the token (401): check "
                                     "CARDTRADER_TOKEN in .env")
                if response.status_code < 400:
                    return response.json()
                if response.status_code != 429 and response.status_code < 500:
                    raise ProbeError(f"{path}: HTTP {response.status_code}")
                problem = f"HTTP {response.status_code}"
            if wait is None:
                raise ProbeError(f"{path}: {problem}, after {len(RETRY_WAITS)} retries")
            log.warning("%s: %s, trying again in %d s", path, problem, wait)
            sleep(wait)
        raise AssertionError("unreachable")

    return get


def pokemon_game(games: Any) -> dict[str, Any]:
    games = games.get("array", games) if isinstance(games, dict) else games
    for game in games:
        names = f"{game.get('name', '')} {game.get('display_name', '')}".casefold()
        if "pok" in names:
            return game
    raise ProbeError("No Pokémon game in GET /games")


def pick_expansions(expansions: list[dict[str, Any]], wanted: Iterable[str]) -> list[dict[str, Any]]:
    """The expansions named (exact name first, else the first containing it),
    plus the newest one (highest id)."""
    picked: list[dict[str, Any]] = []
    for name in wanted:
        key = name.casefold()
        found = ([e for e in expansions if e.get("name", "").casefold() == key]
                 or [e for e in expansions if key in e.get("name", "").casefold()])
        if found:
            picked.append(found[0])
        else:
            log.warning("No expansion named %r", name)
    if expansions:
        newest = max(expansions, key=lambda e: e.get("id", 0))
        if newest not in picked:
            picked.append(newest)
    return picked


def cardmarket_ids(blueprint: dict[str, Any]) -> list[int]:
    """Cardmarket ids a blueprint carries, whatever the field is called."""
    ids: list[int] = []
    for key in ("card_market_ids", "cardmarket_ids", "mkm_ids"):
        ids += [int(i) for i in blueprint.get(key) or [] if str(i).isdigit()]
    for key in ("card_market_id", "cardmarket_id", "mkm_id"):
        if str(blueprint.get(key) or "").isdigit():
            ids.append(int(blueprint[key]))
    return ids


def property_names(blueprints: list[dict[str, Any]]) -> dict[str, list[Any]]:
    """Editable properties of the blueprints, with their possible values."""
    found: dict[str, list[Any]] = {}
    for blueprint in blueprints:
        for prop in blueprint.get("editable_properties") or []:
            values = found.setdefault(prop.get("name", "?"), [])
            for value in prop.get("possible_values") or []:
                if value not in values:
                    values.append(value)
    return found


def offers_summary(offers: Any) -> dict[str, Any]:
    """What the offers on sale look like: properties, currencies, conditions."""
    groups = offers.values() if isinstance(offers, dict) else [offers]
    flat = [o for group in groups for o in (group if isinstance(group, list) else [])]
    keys: Counter[str] = Counter()
    values: dict[str, Counter[str]] = {}
    currencies: Counter[str] = Counter()
    for offer in flat:
        for key, value in (offer.get("properties_hash") or {}).items():
            keys[key] += 1
            if isinstance(value, (str, bool, int)) and key != "collector_number":
                values.setdefault(key, Counter())[str(value)] += 1
        price = offer.get("price") or {}
        currencies[price.get("currency") or offer.get("price_currency") or "?"] += 1
    sample = next(iter(flat), None)
    return {
        "blueprints with offers": sum(1 for g in groups if g),
        "offers": len(flat),
        "property keys (offers having it)": dict(keys.most_common()),
        "property values": {k: dict(c.most_common(12)) for k, c in values.items()},
        "currencies": dict(currencies),
        "sample offer (seller removed)":
            {k: v for k, v in sample.items() if k not in SELLER_FIELDS} if sample else None,
    }


def catalog_matches(ids: set[int]) -> int | None:
    """How many of these Cardmarket ids are cards in our catalog; None without a database."""
    if not ids:
        return 0
    try:
        from app.db import connect

        with connect() as conn:
            row = conn.execute("SELECT count(DISTINCT cardmarket_id) FROM cards"
                               " WHERE cardmarket_id = ANY(%s)", (list(ids),)).fetchone()
            return int(row[0])
    except Exception as error:  # the probe still reports the rest
        log.warning("Catalog not checked: %s", error)
        return None


def probe(get: Get, wanted: Iterable[str], out=sys.stdout,
          matches: Callable[[set[int]], int | None] = catalog_matches) -> None:
    def show(title: str, value: Any) -> None:
        text = value if isinstance(value, str) else json.dumps(value, ensure_ascii=False, indent=2)
        print(f"{title}: {text}", file=out)

    info = get("/info", None)
    show("Token", f"works (app {info.get('name', '?')!r})" if isinstance(info, dict) else "works")
    game = pokemon_game(get("/games", None))
    show("Pokémon game", {"id": game.get("id"), "name": game.get("name")})
    expansions = [e for e in get("/expansions", None) if e.get("game_id") == game.get("id")]
    show("Pokémon expansions", len(expansions))
    show("First expansions", [{k: e.get(k) for k in ("id", "code", "name")}
                              for e in sorted(expansions, key=lambda e: e.get("id", 0))[:5]])
    for expansion in pick_expansions(expansions, wanted):
        print(f"\n=== {expansion.get('name')} (id {expansion.get('id')}, "
              f"code {expansion.get('code')}) ===", file=out)
        blueprints = get("/blueprints/export", {"expansion_id": expansion["id"]})
        show("Blueprints", len(blueprints))
        if not blueprints:
            continue
        show("Blueprint fields", sorted({k for b in blueprints for k in b}))
        ids = {i for b in blueprints for i in cardmarket_ids(b)}
        with_ids = sum(1 for b in blueprints if cardmarket_ids(b))
        show("With a Cardmarket id", f"{with_ids} of {len(blueprints)}")
        found = matches(ids)
        if found is not None:
            show("Their Cardmarket ids in our catalog", f"{found} of {len(ids)}")
        show("Editable properties", property_names(blueprints))
        show("Sample blueprint", blueprints[0])
        show("Offers", offers_summary(get("/marketplace/products",
                                          {"expansion_id": expansion["id"]})))


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--expansion", action="append", metavar="NAME",
                        help=f"expansion to look at (default: {', '.join(DEFAULT_SAMPLES)},"
                             " plus the newest)")
    args = parser.parse_args(argv)
    logging.basicConfig(level=logging.INFO, format="%(levelname)s %(message)s")
    token = os.environ.get("CARDTRADER_TOKEN", "").strip()
    if not token:
        log.error("CARDTRADER_TOKEN is not set: add it to /opt/pokescan/.env")
        return 1
    try:
        probe(http_getter(token), args.expansion or DEFAULT_SAMPLES)
    except ProbeError as error:
        log.error("%s", error)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
