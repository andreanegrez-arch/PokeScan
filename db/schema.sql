-- PostgreSQL schema for PokeScan.
-- Safe to run more than once: existing tables and indexes are left as they are.
-- Catalog ids come from TCGdex (e.g. set 'swsh3', card 'swsh3-136');
-- prices come from Cardmarket's daily price guide.

-- ---------------------------------------------------------------------------
-- Catalog (imported from TCGdex by backend/jobs/import_catalog.py)
-- Image columns hold TCGdex base URLs: add "/high.webp" (cards) or ".webp"
-- (logos, symbols) to get the file.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS sets (
    set_id          TEXT PRIMARY KEY,
    series_id       TEXT,               -- e.g. 'sv'
    series_name     TEXT,               -- e.g. 'Scarlet & Violet'
    abbreviation    TEXT,               -- e.g. 'SVI'; printed on recent cards only
    official_count  INTEGER,            -- printed after the slash: 198 in '025/198'
    total_count     INTEGER,            -- including secret rares numbered above it
    symbol_url      TEXT,               -- set symbol, to tell apart sets of equal size
    release_date    DATE
);

-- Set names and logos differ by language.
CREATE TABLE IF NOT EXISTS set_translations (
    set_id    TEXT NOT NULL REFERENCES sets (set_id),
    lang      TEXT NOT NULL,            -- 'it', 'en'
    name      TEXT NOT NULL,
    logo_url  TEXT,
    PRIMARY KEY (set_id, lang)
);

CREATE TABLE IF NOT EXISTS cards (
    card_id             TEXT PRIMARY KEY,
    set_id              TEXT NOT NULL REFERENCES sets (set_id),
    local_number        TEXT NOT NULL,  -- number within the set; may contain letters
    category            TEXT,           -- 'Pokemon', 'Trainer' or 'Energy'
    rarity              TEXT,           -- in English, e.g. 'Uncommon'
    illustrator         TEXT,
    regulation_mark     TEXT,           -- e.g. 'G'
    hp                  INTEGER,
    stage               TEXT,           -- e.g. 'Basic', 'Stage1'
    types               TEXT[],         -- e.g. {Fire}
    dex_ids             INTEGER[],      -- National Pokédex numbers
    variants            TEXT[],         -- printed versions, e.g. {normal,reverse}
    cardmarket_id       INTEGER,        -- Cardmarket idProduct: joins to cardmarket_prices
    details_fetched_at  TIMESTAMPTZ,    -- when the card's own TCGdex page was read
    UNIQUE (set_id, local_number)
);

CREATE INDEX IF NOT EXISTS cards_cardmarket_id_idx ON cards (cardmarket_id);

-- Card names and images differ by language (an Italian card is printed in Italian).
CREATE TABLE IF NOT EXISTS card_translations (
    card_id    TEXT NOT NULL REFERENCES cards (card_id),
    lang       TEXT NOT NULL,           -- 'it', 'en'
    name       TEXT NOT NULL,
    image_url  TEXT,
    PRIMARY KEY (card_id, lang)
);

-- ---------------------------------------------------------------------------
-- Price history (filled daily by backend/jobs/snapshot_prices.py)
-- ---------------------------------------------------------------------------

-- One row per saved day, even when nothing changed: it tells
-- "prices unchanged that day" apart from "day not saved".
CREATE TABLE IF NOT EXISTS price_guide_runs (
    snapshot_date  DATE PRIMARY KEY,    -- day of the file's createdAt (Italian time)
    created_at     TIMESTAMPTZ NOT NULL,-- the file's createdAt
    products       INTEGER NOT NULL,    -- products listed in the file
    changed        INTEGER NOT NULL,    -- rows added for new products or changed prices
    removed        INTEGER NOT NULL,    -- rows added for products no longer listed
    saved_at       TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Cardmarket prices in EUR, stored only when something changes: a row holds
-- a product's prices from snapshot_date until the product's next row.
-- listed = false: the product disappeared from the price guide that day.
-- Keyed by Cardmarket's product id, so the history is saved even before the
-- catalog is imported. The *_holo columns are the reverse holo version.
CREATE TABLE IF NOT EXISTS cardmarket_prices (
    id_product     INTEGER NOT NULL,
    id_category    INTEGER,             -- Cardmarket category; 51 = single cards
    snapshot_date  DATE NOT NULL,       -- first day these values were seen
    avg            NUMERIC(10, 2),
    low            NUMERIC(10, 2),
    trend          NUMERIC(10, 2),
    avg1           NUMERIC(10, 2),
    avg7           NUMERIC(10, 2),
    avg30          NUMERIC(10, 2),
    avg_holo       NUMERIC(10, 2),
    low_holo       NUMERIC(10, 2),
    trend_holo     NUMERIC(10, 2),
    avg1_holo      NUMERIC(10, 2),
    avg7_holo      NUMERIC(10, 2),
    avg30_holo     NUMERIC(10, 2),
    listed         BOOLEAN NOT NULL DEFAULT true,
    PRIMARY KEY (id_product, snapshot_date)
);

-- Upgrade for databases created before the "listed" column existed.
ALTER TABLE cardmarket_prices ADD COLUMN IF NOT EXISTS listed BOOLEAN NOT NULL DEFAULT true;

-- The primary key already serves "history of one product";
-- this index serves "everything that changed on a given day".
CREATE INDEX IF NOT EXISTS cardmarket_prices_date_idx ON cardmarket_prices (snapshot_date);

-- Full price list of every saved day, rebuilt from the changes:
-- one row per listed product per day, as if every day had been stored in full.
CREATE OR REPLACE VIEW cardmarket_prices_daily AS
WITH versions AS (
    SELECT p.*,
           LEAD(p.snapshot_date) OVER (
               PARTITION BY p.id_product ORDER BY p.snapshot_date
           ) AS valid_until
    FROM cardmarket_prices p
)
SELECT r.snapshot_date AS day,
       v.id_product, v.id_category,
       v.avg, v.low, v.trend, v.avg1, v.avg7, v.avg30,
       v.avg_holo, v.low_holo, v.trend_holo, v.avg1_holo, v.avg7_holo, v.avg30_holo
FROM versions v
JOIN price_guide_runs r
  ON r.snapshot_date >= v.snapshot_date
 AND (v.valid_until IS NULL OR r.snapshot_date < v.valid_until)
WHERE v.listed;

-- ---------------------------------------------------------------------------
-- Other games (Cardoscope Business, multi-game skeleton: backend/app/games)
-- ---------------------------------------------------------------------------

-- Which game a set or card belongs to. Pokémon rows keep their TCGdex ids;
-- other games' ids are prefixed ('magic:dmu', 'magic:dmu-123').
ALTER TABLE sets  ADD COLUMN IF NOT EXISTS game TEXT NOT NULL DEFAULT 'pokemon';
ALTER TABLE cards ADD COLUMN IF NOT EXISTS game TEXT NOT NULL DEFAULT 'pokemon';
-- The code as printed when it is a single token ('LOB-EN001', 'OP01-001'):
-- the scan and the search look it up directly.
ALTER TABLE cards ADD COLUMN IF NOT EXISTS printed_code TEXT;
-- The card's id at its catalogue's source (Scryfall's id for Magic): links
-- CardTrader's Magic blueprints to the exact printing.
ALTER TABLE cards ADD COLUMN IF NOT EXISTS source_id TEXT;
-- The printing's border colour (Magic, from Scryfall: black, white, borderless…):
-- the scan tells reprints apart with it (white-bordered core sets).
ALTER TABLE cards ADD COLUMN IF NOT EXISTS border_color TEXT;
-- What sets a printing apart from the same card's others (Magic, from Scryfall),
-- comma separated: showcase, extendedart, borderless, fullart, retro, etched,
-- prerelease, stamped, promopack, serialized, textured… Shown by the choices.
ALTER TABLE cards ADD COLUMN IF NOT EXISTS print_tags TEXT;
CREATE INDEX IF NOT EXISTS cards_game_set_idx ON cards (game, set_id);
CREATE INDEX IF NOT EXISTS cards_printed_code_idx ON cards (upper(printed_code));

-- Prices of the other games, from each game's own Cardmarket price guide.
-- Same columns and rules as cardmarket_prices (only changes are stored), kept
-- apart per game: each file lists only its game, so a product missing from
-- the Magic file must not mark a Pokémon card as no longer listed.
CREATE TABLE IF NOT EXISTS game_price_runs (
    game           TEXT NOT NULL,
    snapshot_date  DATE NOT NULL,
    created_at     TIMESTAMPTZ NOT NULL,
    products       INTEGER NOT NULL,
    changed        INTEGER NOT NULL,
    removed        INTEGER NOT NULL,
    saved_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (game, snapshot_date)
);

CREATE TABLE IF NOT EXISTS game_prices (
    game           TEXT NOT NULL,
    id_product     INTEGER NOT NULL,
    id_category    INTEGER,
    snapshot_date  DATE NOT NULL,
    avg            NUMERIC(10, 2),
    low            NUMERIC(10, 2),
    trend          NUMERIC(10, 2),
    avg1           NUMERIC(10, 2),
    avg7           NUMERIC(10, 2),
    avg30          NUMERIC(10, 2),
    avg_holo       NUMERIC(10, 2),
    low_holo       NUMERIC(10, 2),
    trend_holo     NUMERIC(10, 2),
    avg1_holo      NUMERIC(10, 2),
    avg7_holo      NUMERIC(10, 2),
    avg30_holo     NUMERIC(10, 2),
    listed         BOOLEAN NOT NULL DEFAULT true,
    PRIMARY KEY (game, id_product, snapshot_date)
);
CREATE INDEX IF NOT EXISTS game_prices_date_idx ON game_prices (game, snapshot_date);

-- ---------------------------------------------------------------------------
-- Japanese sets and names worked out from the catalog (jobs/derived_names.py)
-- ---------------------------------------------------------------------------

-- 'intl' for the international sets, 'ja' for the Japanese ones (ids
-- prefixed 'ja:', as TCGdex reuses some international ids, e.g. 'neo1').
-- The scan's code lookup reads international sets only.
ALTER TABLE sets ADD COLUMN IF NOT EXISTS region TEXT NOT NULL DEFAULT 'intl';

-- 'tcgdex' for names read from TCGdex; 'derived' for names worked out by
-- jobs/derived_names.py (Italian names of Pokémon of the EX to HeartGold &
-- SoulSilver series, English names of Japanese Pokémon cards). A name from
-- TCGdex always replaces a derived one.
ALTER TABLE card_translations ADD COLUMN IF NOT EXISTS origin TEXT NOT NULL DEFAULT 'tcgdex';

-- ---------------------------------------------------------------------------
-- CardTrader: prices by condition (backend/jobs/import_cardtrader.py weekly,
-- backend/jobs/snapshot_cardtrader.py daily). Conditions are as the sellers
-- declare them, on CardTrader's scale for Pokémon: Near Mint, Slightly
-- Played, Moderately Played, Played, Poor. Graded, signed, altered and sealed
-- offers are left out.
-- ---------------------------------------------------------------------------

-- CardTrader's Pokémon expansions, as last read.
CREATE TABLE IF NOT EXISTS cardtrader_expansions (
    expansion_id  INTEGER PRIMARY KEY,
    code          TEXT,
    name          TEXT NOT NULL,
    blueprints    INTEGER NOT NULL DEFAULT 0,  -- items CardTrader lists in it
    linked        INTEGER NOT NULL DEFAULT 0,  -- of which linked to cards of our catalog
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
-- The game the expansion is of (Pokémon, Magic): the links serve the shops'
-- listings for every game; the daily prices read Pokémon only.
ALTER TABLE cardtrader_expansions ADD COLUMN IF NOT EXISTS game TEXT NOT NULL DEFAULT 'pokemon';

-- CardTrader items (blueprints) that are cards of our catalog. Linked through
-- the Cardmarket ids CardTrader gives each blueprint; boosters, boxes and
-- accessories match no card and are not kept.
CREATE TABLE IF NOT EXISTS cardtrader_blueprints (
    blueprint_id    INTEGER PRIMARY KEY,
    expansion_id    INTEGER NOT NULL,
    name            TEXT NOT NULL,
    cardmarket_ids  INTEGER[] NOT NULL DEFAULT '{}',
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS cardtrader_blueprints_expansion_idx ON cardtrader_blueprints (expansion_id);

-- Card <-> blueprint. shared = the blueprint stands for several of our cards,
-- or the card has several blueprints: its condition prices are uncertain.
CREATE TABLE IF NOT EXISTS cardtrader_cards (
    card_id       TEXT NOT NULL,
    blueprint_id  INTEGER NOT NULL,
    shared        BOOLEAN NOT NULL DEFAULT false,
    PRIMARY KEY (card_id, blueprint_id)
);
CREATE INDEX IF NOT EXISTS cardtrader_cards_blueprint_idx ON cardtrader_cards (blueprint_id);
-- exact = linked by the printing's own id (Scryfall's, for Magic), not only by
-- the Cardmarket id: a card with an exact link keeps that one alone.
ALTER TABLE cardtrader_cards ADD COLUMN IF NOT EXISTS exact BOOLEAN NOT NULL DEFAULT false;

-- One row per saved day. complete = false: some expansions could not be read
-- that day; their prices stay as last saved.
CREATE TABLE IF NOT EXISTS cardtrader_runs (
    snapshot_date  DATE PRIMARY KEY,         -- Italian day of the run
    expansions     INTEGER NOT NULL,         -- expansions read
    failed         INTEGER NOT NULL,         -- expansions that could not be read
    offers         INTEGER NOT NULL,         -- offers counted (after the filters)
    groups         INTEGER NOT NULL,         -- price rows of the day (blueprint, variant, ...)
    changed        INTEGER NOT NULL,         -- rows added: new or changed
    removed        INTEGER NOT NULL,         -- rows added: no longer on sale
    complete       BOOLEAN NOT NULL,
    saved_at       TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Offers on sale for one blueprint, variant, first edition, condition and
-- language, in EUR cents. Stored only when something changes, like
-- cardmarket_prices. entry = median of the (up to) 5 cheapest offers.
-- listed = false: nothing on sale any more that day.
CREATE TABLE IF NOT EXISTS cardtrader_prices (
    blueprint_id   INTEGER NOT NULL,
    variant        TEXT NOT NULL,            -- 'normal' or 'reverse'
    first_edition  BOOLEAN NOT NULL,
    condition      TEXT NOT NULL,            -- CardTrader's scale
    lang           TEXT NOT NULL,            -- CardTrader's code: 'it', 'en', 'jp'...
    snapshot_date  DATE NOT NULL,
    low_cents      INTEGER,
    entry_cents    INTEGER,
    offers         INTEGER,                  -- offers on sale
    copies         INTEGER,                  -- copies on sale (an offer can have several)
    listed         BOOLEAN NOT NULL DEFAULT true,
    PRIMARY KEY (blueprint_id, variant, first_edition, condition, lang, snapshot_date)
);
CREATE INDEX IF NOT EXISTS cardtrader_prices_date_idx ON cardtrader_prices (snapshot_date);

-- Every saved day in full, rebuilt from the changes (as cardmarket_prices_daily).
CREATE OR REPLACE VIEW cardtrader_prices_daily AS
WITH versions AS (
    SELECT p.*,
           LEAD(p.snapshot_date) OVER (
               PARTITION BY p.blueprint_id, p.variant, p.first_edition, p.condition, p.lang
               ORDER BY p.snapshot_date
           ) AS valid_until
    FROM cardtrader_prices p
)
SELECT r.snapshot_date AS day,
       v.blueprint_id, v.variant, v.first_edition, v.condition, v.lang,
       v.low_cents, v.entry_cents, v.offers, v.copies
FROM versions v
JOIN cardtrader_runs r
  ON r.snapshot_date >= v.snapshot_date
 AND (v.valid_until IS NULL OR r.snapshot_date < v.valid_until)
WHERE v.listed;
