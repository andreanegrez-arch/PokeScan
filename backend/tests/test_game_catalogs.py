"""Importers of the other games, on small samples of their sources."""

from jobs.catalogs import cardmarket, scryfall, ygoprodeck

SCRYFALL = [
    {"set": "dmu", "set_name": "Dominaria United", "set_type": "expansion", "collector_number": "123",
     "released_at": "2022-09-09", "lang": "en", "name": "Llanowar Elves", "rarity": "common",
     "artist": "Chris Rahn", "cardmarket_id": 662001, "layout": "normal", "id": "sf-en-123", "border_color": "black",
     "image_uris": {"normal": "https://cards.scryfall.io/normal/front/x.jpg"}},
    {"set": "dmu", "set_name": "Dominaria United", "collector_number": "123", "lang": "it", "id": "sf-it-123",
     "name": "Llanowar Elves", "printed_name": "Elfi di Llanowar", "layout": "normal",
     "image_uris": {"normal": "https://cards.scryfall.io/normal/front/y.jpg"}},
    {"set": "tdmu", "collector_number": "1", "layout": "token", "name": "Soldier"},
    {"set": "ydmu", "collector_number": "7", "layout": "normal", "name": "Alchemy only", "digital": True},
]

YGO = [
    {"id": 89631139, "name": "Blue-Eyes White Dragon",
     "card_images": [{"image_url": "https://images.ygoprodeck.com/images/cards/89631139.jpg"}],
     "card_sets": [
         {"set_name": "Legend of Blue Eyes White Dragon", "set_code": "LOB-EN001", "set_rarity": "Ultra Rare"},
         {"set_name": "Starter Deck: Kaiba", "set_code": "SDK-001", "set_rarity": "Ultra Rare"},
         {"set_name": "Odd", "set_code": "???"},
     ]},
]


def test_scryfall_build():
    catalog = scryfall.build(SCRYFALL)
    assert catalog.skipped == 2  # the token and the digital-only card
    assert list(catalog.sets) == ["magic:dmu"]
    card = catalog.cards["magic:dmu-123"]
    assert card[5] == 662001 and card[7] == "magic"
    assert catalog.source_ids == {"magic:dmu-123": "sf-en-123"}  # the English printing's, as CardTrader gives
    assert catalog.borders == {"magic:dmu-123": "black"}
    assert catalog.tags == {"magic:dmu-123": ""}
    names = {(r[0], r[1]): r[2] for r in catalog.card_translations}
    assert names[("magic:dmu-123", "en")] == "Llanowar Elves"
    assert names[("magic:dmu-123", "it")] == "Elfi di Llanowar"


def test_scryfall_print_tags():
    from jobs.catalogs.scryfall import print_tags
    assert print_tags({"border_color": "borderless", "frame_effects": ["showcase"], "full_art": True}) == [
        "borderless", "showcase"]
    assert print_tags({"frame": "1997", "released_at": "2023-11-17", "finishes": ["etched"]}) == ["retro", "etched"]
    assert print_tags({"frame": "1997", "released_at": "2001-10-01"}) == []  # an old card, not a retro reprint
    assert print_tags({"promo_types": ["prerelease", "datestamped", "planeswalkerstamped"]}) == [
        "prerelease", "stamped"]


def test_scryfall_bulk_url():
    index = {"data": [{"type": "default_cards", "download_uri": "https://x/default.json"}]}
    assert scryfall.bulk_url(index) == "https://x/default.json"


def test_scryfall_download_address_variants():
    both = {"download_uri": "https://data.scryfall.io/a.json", "jsonl_download_uri": "https://data.scryfall.io/a.jsonl"}
    assert scryfall.download(both) == ("https://data.scryfall.io/a.jsonl", "jsonl")
    assert scryfall.download_url({"download_uri": "https://data.scryfall.io/a.json"}) == "https://data.scryfall.io/a.json"
    assert scryfall.download_url({"permalink_uri": "https://data.scryfall.io/b.json"}) == "https://data.scryfall.io/b.json"
    assert scryfall.download_url({"uri": "https://api.scryfall.com/bulk-data/x"}) is None


def test_ygoprodeck_build_and_join():
    catalog = ygoprodeck.build(YGO, {89631139: "Drago Bianco Occhi Blu"})
    assert set(catalog.cards) == {"yugioh:LOB-001", "yugioh:SDK-001"}
    assert catalog.cards["yugioh:LOB-001"][6] == "LOB-EN001"
    assert catalog.skipped == 1
    names = {r[0]: r[2] for r in catalog.card_translations if r[1] == "en"}
    products = {"products": [{"idProduct": 5, "name": "Blue-Eyes White Dragon"},
                             {"idProduct": 6, "name": "Dark Magician"},
                             {"idProduct": 7, "name": "Dark Magician"}]}
    assert cardmarket.join_ids(catalog.cards, names, products) == 2
    assert catalog.cards["yugioh:SDK-001"][5] == 5
    assert "dark magician" not in cardmarket.unique_names(products)


def test_stream_array_reads_a_big_file_piece_by_piece():
    import json

    import httpx

    from jobs.import_game_catalog import stream_array

    items = [{"name": f"Card {i}", "oracle": "a, b ] [ } {", "faces": [{"n": i}]} for i in range(300)]
    body = ("[\n" + ",\n".join(json.dumps(item) for item in items) + "\n]").encode()

    class _Pieces(httpx.SyncByteStream):
        def __init__(self, data: bytes, size: int):
            self.data, self.size = data, size

        def __iter__(self):
            for start in range(0, len(self.data), self.size):
                yield self.data[start : start + self.size]

    def answer(request: httpx.Request) -> httpx.Response:
        # Small pieces, so that cards are cut across them.
        return httpx.Response(200, stream=_Pieces(body, 37))

    with httpx.Client(transport=httpx.MockTransport(answer)) as client:
        assert list(stream_array(client, "https://data.example/bulk.json")) == items


def test_stream_lines_plain_and_gzip():
    import gzip
    import json

    import httpx

    from jobs.import_game_catalog import stream_lines

    items = [{"name": f"Card {i}", "text": "a\\nb"} for i in range(200)]
    text = "\n".join(json.dumps(item) for item in items).encode() + b"\n"

    class _Pieces(httpx.SyncByteStream):
        def __init__(self, data: bytes):
            self.data = data

        def __iter__(self):
            for start in range(0, len(self.data), 41):
                yield self.data[start : start + 41]

    for body in (text, gzip.compress(text)):
        transport = httpx.MockTransport(lambda request, body=body: httpx.Response(200, stream=_Pieces(body)))
        with httpx.Client(transport=transport) as client:
            assert list(stream_lines(client, "https://data.example/cards.jsonl")) == items
