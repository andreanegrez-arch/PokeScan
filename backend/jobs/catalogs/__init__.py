"""Catalog importers for the games other than Pokémon (see app/games).

Each module turns its source's JSON into the same rows (common.Catalog),
saved into the tables Pokémon already uses, with the game's id in `game`.
Run: python -m jobs.import_game_catalog --game magic
"""
