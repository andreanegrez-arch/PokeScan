<?php
// Cardoscope Business, the shop's books: company profile, stock (products and
// a ledger of every movement), purchases from collections, sales on every
// channel (counter, eBay, Cardmarket, own site), refunds and the reports.
//
// Rules that hold everywhere in this file:
// - money in euro cents (integers), times in Unix seconds;
// - stock changes only through bx_move(), which writes the ledger line and
//   the product's quantity in the same transaction;
// - every change that the shop's own management database ("gestionale")
//   must see is queued in the outbox in that same transaction
//   (bx_outbox_add, see connector.php), so nothing is lost if it is down.
declare(strict_types=1);

const BX_CHANNELS = ['banco', 'ebay', 'cardmarket', 'cardtrader', 'sito', 'altro'];
const BX_ORDER_STATUSES = ['da_pagare', 'pagato', 'spedito', 'consegnato', 'annullato', 'rimborsato'];
const BX_MOVE_KINDS = [
    'carico_acquisto',   // bought (a collection, a supplier)
    'carico_iniziale',   // already in the shop before Cardoscope (imported inventory)
    'scarico_vendita',   // sold
    'storno_vendita',    // a paid order cancelled before shipping: back in stock
    'reso_cliente',      // returned by the customer and put back on sale
    'rettifica',         // counted again, lost, damaged
    'scarico_omaggio',   // given away (a contest prize, a gift)
];
const BX_REGIMES = ['ordinario', 'margine', 'forfettario'];

function bx_id(): string
{
    return bin2hex(random_bytes(12));
}

function bx_migrate(PDO $db): void
{
    $tables = [
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_company (
            shop_id         TEXT PRIMARY KEY REFERENCES biz_shops (id) ON DELETE CASCADE,
            legal_name      TEXT,
            vat_number      TEXT,
            tax_code        TEXT,
            address         TEXT,
            postcode        TEXT,
            city            TEXT,
            province        TEXT,
            country         TEXT NOT NULL DEFAULT 'IT',
            pec             TEXT,
            sdi_code        TEXT,
            vat_regime      TEXT NOT NULL DEFAULT 'margine',
            updated_at      BIGINT NOT NULL
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_products (
            id              TEXT PRIMARY KEY,
            shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            sku             TEXT NOT NULL,
            card_id         TEXT,
            game            TEXT NOT NULL DEFAULT 'pokemon',
            name            TEXT NOT NULL,
            set_code        TEXT,
            number          TEXT,
            lang            TEXT NOT NULL DEFAULT 'it',
            card_condition  TEXT NOT NULL DEFAULT 'near_mint',
            variant         TEXT NOT NULL DEFAULT 'normal',
            location        TEXT,
            qty_on_hand     INTEGER NOT NULL DEFAULT 0,
            qty_reserved    INTEGER NOT NULL DEFAULT 0,
            cost_cents      INTEGER NOT NULL DEFAULT 0,
            price_cents     INTEGER,
            first_in_at     BIGINT,
            created_at      BIGINT NOT NULL,
            updated_at      BIGINT NOT NULL,
            UNIQUE (shop_id, sku)
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_products_card ON biz_products (shop_id, card_id, lang, card_condition, variant)',
        'CREATE INDEX IF NOT EXISTS biz_products_name ON biz_products (shop_id, name)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_price_history (
            product_id      TEXT NOT NULL REFERENCES biz_products (id) ON DELETE CASCADE,
            price_cents     INTEGER NOT NULL,
            valid_from      BIGINT NOT NULL
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_price_history_product ON biz_price_history (product_id, valid_from)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_moves (
            id              TEXT PRIMARY KEY,
            shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            product_id      TEXT NOT NULL REFERENCES biz_products (id) ON DELETE CASCADE,
            kind            TEXT NOT NULL,
            qty             INTEGER NOT NULL,
            unit_cost_cents INTEGER NOT NULL DEFAULT 0,
            unit_price_cents INTEGER,
            doc_type        TEXT,
            doc_id          TEXT,
            channel         TEXT,
            note            TEXT,
            user_id         TEXT,
            idem            TEXT NOT NULL,
            created_at      BIGINT NOT NULL,
            UNIQUE (shop_id, idem)
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_moves_product ON biz_moves (product_id, created_at)',
        'CREATE INDEX IF NOT EXISTS biz_moves_shop ON biz_moves (shop_id, created_at)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_purchases (
            id              TEXT PRIMARY KEY,
            shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            session_id      TEXT,
            number          TEXT NOT NULL,
            seller_kind     TEXT NOT NULL,
            seller_name     TEXT NOT NULL,
            seller_private  TEXT,
            total_cents     INTEGER NOT NULL,
            payment_method  TEXT,
            vat_regime      TEXT NOT NULL,
            created_by      TEXT,
            created_at      BIGINT NOT NULL,
            UNIQUE (shop_id, number)
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_orders (
            id              TEXT PRIMARY KEY,
            shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            channel         TEXT NOT NULL,
            external_id     TEXT,
            number          TEXT NOT NULL,
            buyer_name      TEXT,
            buyer_country   TEXT,
            status          TEXT NOT NULL,
            currency        TEXT NOT NULL DEFAULT 'EUR',
            goods_cents     INTEGER NOT NULL DEFAULT 0,
            shipping_cents  INTEGER NOT NULL DEFAULT 0,
            fees_cents      INTEGER NOT NULL DEFAULT 0,
            refunded_cents  INTEGER NOT NULL DEFAULT 0,
            oversold        INTEGER NOT NULL DEFAULT 0,
            carrier         TEXT,
            tracking_number TEXT,
            tracking_url    TEXT,
            tracking_status TEXT,
            tracking_checked_at BIGINT,
            placed_at       BIGINT NOT NULL,
            paid_at         BIGINT,
            shipped_at      BIGINT,
            delivered_at    BIGINT,
            cancelled_at    BIGINT,
            created_by      TEXT,
            created_at      BIGINT NOT NULL,
            updated_at      BIGINT NOT NULL,
            UNIQUE (shop_id, number)
        )
        SQL,
        'CREATE UNIQUE INDEX IF NOT EXISTS biz_orders_external ON biz_orders (shop_id, channel, external_id)',
        'CREATE INDEX IF NOT EXISTS biz_orders_status ON biz_orders (shop_id, status, placed_at)',
        'CREATE INDEX IF NOT EXISTS biz_orders_tracking ON biz_orders (tracking_number)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_order_lines (
            id              TEXT PRIMARY KEY,
            order_id        TEXT NOT NULL REFERENCES biz_orders (id) ON DELETE CASCADE,
            product_id      TEXT REFERENCES biz_products (id) ON DELETE SET NULL,
            sku             TEXT NOT NULL,
            title           TEXT NOT NULL,
            external_line_id TEXT,
            qty             INTEGER NOT NULL,
            unit_price_cents INTEGER NOT NULL,
            unit_cost_cents INTEGER NOT NULL DEFAULT 0
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_order_lines_order ON biz_order_lines (order_id)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_tracking_events (
            order_id        TEXT NOT NULL REFERENCES biz_orders (id) ON DELETE CASCADE,
            at              BIGINT NOT NULL,
            status          TEXT NOT NULL,
            description     TEXT,
            location        TEXT,
            UNIQUE (order_id, at, status)
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_refunds (
            id              TEXT PRIMARY KEY,
            order_id        TEXT NOT NULL REFERENCES biz_orders (id) ON DELETE CASCADE,
            amount_cents    INTEGER NOT NULL,
            reason          TEXT NOT NULL,
            dispute_id      TEXT,
            restocked       INTEGER NOT NULL DEFAULT 0,
            created_by      TEXT,
            created_at      BIGINT NOT NULL
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_counters (
            shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            name            TEXT NOT NULL,
            year            INTEGER NOT NULL,
            value           INTEGER NOT NULL,
            PRIMARY KEY (shop_id, name, year)
        )
        SQL,
        // Every arrival of copies is a lot with its own purchase cost: nothing is averaged.
        // unit_cost_cents NULL: the cost was never given; 0: the copies cost nothing (a gift).
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_lots (
            id              TEXT PRIMARY KEY,
            shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            product_id      TEXT NOT NULL REFERENCES biz_products (id) ON DELETE CASCADE,
            move_id         TEXT,
            qty_in          INTEGER NOT NULL,
            qty_left        INTEGER NOT NULL,
            unit_cost_cents INTEGER,
            source          TEXT NOT NULL,
            doc_type        TEXT,
            doc_id          TEXT,
            location        TEXT,
            note            TEXT,
            created_at      BIGINT NOT NULL,
            seq             BIGSERIAL
        )
        SQL,
        'ALTER TABLE biz_lots ADD COLUMN IF NOT EXISTS seq BIGSERIAL',
        'CREATE INDEX IF NOT EXISTS biz_lots_product ON biz_lots (product_id, created_at)',
        'CREATE INDEX IF NOT EXISTS biz_lots_shop ON biz_lots (shop_id) WHERE qty_left > 0',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_lot_uses (
            move_id         TEXT NOT NULL,
            lot_id          TEXT NOT NULL REFERENCES biz_lots (id) ON DELETE CASCADE,
            qty             INTEGER NOT NULL,
            unit_cost_cents INTEGER,
            PRIMARY KEY (move_id, lot_id)
        )
        SQL,
        // Copies coming back into a lot they had left (a cancelled sale, a return, a restore): which move, which lot.
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_lot_returns (
            move_id  TEXT    NOT NULL,
            lot_id   TEXT    NOT NULL REFERENCES biz_lots (id) ON DELETE CASCADE,
            shop_id  TEXT    NOT NULL,
            qty      INTEGER NOT NULL,
            PRIMARY KEY (move_id, lot_id)
        )
        SQL,
        // Category, and the slab of a graded card (company, grade, certificate).
        "ALTER TABLE biz_products ADD COLUMN IF NOT EXISTS category TEXT NOT NULL DEFAULT 'carta'",
        'ALTER TABLE biz_products ADD COLUMN IF NOT EXISTS grader TEXT',
        'ALTER TABLE biz_products ADD COLUMN IF NOT EXISTS grade TEXT',
        'ALTER TABLE biz_products ADD COLUMN IF NOT EXISTS cert TEXT',
        "UPDATE biz_products SET category = 'altro' WHERE card_id IS NULL AND category = 'carta'",
        'CREATE INDEX IF NOT EXISTS biz_products_category ON biz_products (shop_id, category)',
        // What the copies sold really cost (from their lots), set when the order is paid.
        'ALTER TABLE biz_order_lines ADD COLUMN IF NOT EXISTS cost_total_cents INTEGER',
    ];
    foreach ($tables as $sql) {
        $db->exec($sql);
    }
    // Stock from before the lots: one lot per product, at the cost it had.
    $db->exec("INSERT INTO biz_lots (id, shop_id, product_id, qty_in, qty_left, unit_cost_cents, source, note, created_at)
               SELECT substr(md5(p.id || ':lotto0'), 1, 24), p.shop_id, p.id, p.qty_on_hand, p.qty_on_hand, p.cost_cents, 'saldo',
                      'Giacenza registrata prima dei lotti', COALESCE(p.first_in_at, p.created_at)
               FROM biz_products p
               WHERE p.qty_on_hand > 0 AND NOT EXISTS (SELECT 1 FROM biz_lots l WHERE l.product_id = p.id)
               ON CONFLICT (id) DO NOTHING");
}

// ---------------------------------------------------------------------------
// Small helpers
// ---------------------------------------------------------------------------

/** Runs $fn in a transaction, or inside the one already open. */
function bx_tx(callable $fn): mixed
{
    $db = db();
    if ($db->inTransaction()) {
        return $fn();
    }
    $db->beginTransaction();
    try {
        $result = $fn();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** All rows of a query. */
function rows(string $sql, array $params = []): array
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

/** Next number of a yearly series: "V-2026-000042". Safe with concurrent requests (row lock). */
function bx_next_number(string $shopId, string $series, ?int $at = null): string
{
    $year = (int) date('Y', $at ?? time());
    return bx_tx(function () use ($shopId, $series, $year) {
        $found = row('SELECT value FROM biz_counters WHERE shop_id = ? AND name = ? AND year = ? FOR UPDATE', [$shopId, $series, $year]);
        $value = $found === null ? 1 : (int) $found['value'] + 1;
        if ($found === null) {
            run('INSERT INTO biz_counters (shop_id, name, year, value) VALUES (?, ?, ?, ?)', [$shopId, $series, $year, $value]);
        } else {
            run('UPDATE biz_counters SET value = ? WHERE shop_id = ? AND name = ? AND year = ?', [$value, $shopId, $series, $year]);
        }
        return sprintf('%s-%d-%06d', $series, $year, $value);
    });
}

/** Cents to euro, always a float (19.0, not 19). */
function bx_eur(int|string|null $cents): float
{
    return round(((int) $cents) / 100, 2);
}

function bx_cents(mixed $euro, string $field, int $max = 10_000_000): int
{
    if (!is_numeric($euro) || (float) $euro < 0 || (float) $euro * 100 > $max) {
        throw new HttpError(422, "$field must be a positive amount.", ['field' => $field]);
    }
    return (int) round(((float) $euro) * 100);
}

/** A stable, readable SKU: POKEMON-OBF-125-IT-NM-N. */
function bx_sku(array $p): string
{
    $short = ['mint' => 'MT', 'near_mint' => 'NM', 'excellent' => 'EX', 'good' => 'GD', 'light_played' => 'LP',
        'played' => 'PL', 'poor' => 'PO'][$p['card_condition'] ?? 'near_mint'] ?? 'NM';
    $parts = [$p['game'] ?? 'pokemon', $p['set_code'] ?? '', explode('/', (string) ($p['number'] ?? ''))[0],
        $p['lang'] ?? 'it', $short, substr((string) ($p['variant'] ?? 'normal'), 0, 1)];
    if (!empty($p['grader'])) {  // a slab is never the same product as the raw card
        $parts[] = $p['grader'] . ($p['grade'] ?? '');
        if (!empty($p['cert'])) {
            $parts[] = $p['cert'];
        }
    }
    $sku = strtoupper(implode('-', array_map(fn ($x) => preg_replace('/[^A-Za-z0-9]+/', '', (string) $x), $parts)));
    if (($p['set_code'] ?? null) === null || $p['set_code'] === '' || ($p['number'] ?? '') === '') {
        // Without set and number, the catalog id keeps SKUs apart.
        $sku .= '-' . strtoupper(substr(hash('sha256', (string) ($p['card_id'] ?? $p['name'] ?? '')), 0, 6));
    }
    return substr($sku, 0, 64);
}

// ---------------------------------------------------------------------------
// Company profile (ragione sociale): what documents and exports need
// ---------------------------------------------------------------------------

const BX_COMPANY_FIELDS = ['legal_name' => 120, 'vat_number' => 20, 'tax_code' => 20, 'address' => 160,
    'postcode' => 10, 'city' => 80, 'province' => 4, 'country' => 2, 'pec' => 120, 'sdi_code' => 7];

function bx_company(string $shopId): array
{
    $found = row('SELECT * FROM biz_company WHERE shop_id = ?', [$shopId]);
    return $found ?? ['shop_id' => $shopId, 'country' => 'IT', 'vat_regime' => 'margine']
        + array_fill_keys(array_keys(BX_COMPANY_FIELDS), null);
}

function bx_save_company(string $shopId, array $body): array
{
    $current = bx_company($shopId);
    $values = [];
    foreach (BX_COMPANY_FIELDS as $field => $max) {
        if (!array_key_exists($field, $body)) {
            $values[$field] = $current[$field] ?? null;
            continue;
        }
        $value = trim((string) $body[$field]);
        if (mb_strlen($value) > $max) {
            throw new HttpError(422, "$field is too long.", ['field' => $field]);
        }
        $values[$field] = $value === '' ? null : $value;
    }
    $values['country'] = strtoupper($values['country'] ?? 'IT');
    if ($values['vat_number'] !== null && $values['country'] === 'IT' && !bx_valid_partita_iva($values['vat_number'])) {
        throw new HttpError(422, 'Partita IVA non valida.', ['field' => 'vat_number']);
    }
    $regime = (string) ($body['vat_regime'] ?? $current['vat_regime'] ?? 'margine');
    if (!in_array($regime, BX_REGIMES, true)) {
        throw new HttpError(422, 'Unknown VAT regime.', ['field' => 'vat_regime']);
    }
    run('DELETE FROM biz_company WHERE shop_id = ?', [$shopId]);
    run(
        'INSERT INTO biz_company (shop_id, legal_name, vat_number, tax_code, address, postcode, city, province, country, pec, sdi_code, vat_regime, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$shopId, $values['legal_name'], $values['vat_number'], $values['tax_code'], $values['address'], $values['postcode'],
         $values['city'], $values['province'], $values['country'], $values['pec'], $values['sdi_code'], $regime, time()],
    );
    return bx_company($shopId);
}

/** Italian VAT number: 11 digits with the Luhn-like check digit of the Agenzia delle Entrate. */
function bx_valid_partita_iva(string $value): bool
{
    $digits = preg_replace('/^IT/i', '', preg_replace('/\s+/', '', $value));
    if (!preg_match('/^\d{11}$/', $digits)) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $n = (int) $digits[$i];
        if ($i % 2 === 1) {
            $n *= 2;
            if ($n > 9) {
                $n -= 9;
            }
        }
        $sum += $n;
    }
    return (10 - $sum % 10) % 10 === (int) $digits[10];
}

// ---------------------------------------------------------------------------
// Products and the stock ledger
// ---------------------------------------------------------------------------

/**
 * Finds or creates the product for a card line (same card, language,
 * condition and variant = same product). $line: card_id, game, name,
 * set_code, number, lang, card_condition, variant, price_cents.
 */
function bx_product_for(string $shopId, array $line): array
{
    // A catalogue card is of its own game, whatever the line says (a mixed session).
    if (($line['card_id'] ?? null) !== null) {
        $line['game'] = row('SELECT game FROM cards WHERE card_id = ?', [$line['card_id']])['game'] ?? ($line['game'] ?? 'pokemon');
    }
    $line += ['game' => 'pokemon', 'lang' => 'it', 'card_condition' => 'near_mint', 'variant' => 'normal',
        'set_code' => null, 'number' => null, 'card_id' => null, 'price_cents' => null, 'grader' => null, 'grade' => null, 'cert' => null];
    $line['category'] ??= $line['grader'] !== null ? 'graded' : ($line['card_id'] !== null ? 'carta' : 'altro');
    $line['card_condition'] ??= 'near_mint';
    $sku = $line['sku'] ?? bx_sku($line);
    $found = row('SELECT * FROM biz_products WHERE shop_id = ? AND sku = ?', [$shopId, $sku]);
    if ($found !== null) {
        return $found;
    }
    $id = bx_id();
    $now = time();
    run(
        'INSERT INTO biz_products (id, shop_id, sku, card_id, game, name, set_code, number, lang, card_condition, variant,
                                   price_cents, category, grader, grade, cert, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shopId, $sku, $line['card_id'], $line['game'], mb_substr((string) ($line['name'] ?? $sku), 0, 200),
         $line['set_code'], $line['number'], $line['lang'], $line['card_condition'], $line['variant'],
         $line['price_cents'], $line['category'], $line['grader'], $line['grade'], $line['cert'], $now, $now],
    );
    if ($line['price_cents'] !== null) {
        run('INSERT INTO biz_price_history (product_id, price_cents, valid_from) VALUES (?, ?, ?)', [$id, $line['price_cents'], $now]);
    }
    return row('SELECT * FROM biz_products WHERE id = ?', [$id]);
}

/**
 * One stock movement: the ledger line, the product's quantity, its lots and
 * the outbox event. $idem makes a repeated request harmless: the same key
 * twice moves the stock once.
 *
 * Costs are never averaged. Copies coming in form one or more lots, each with
 * its own unit cost ($extra['lots'] = [[qty, cost|null, location, note]], or
 * one lot at $extra['unit_cost_cents']; no cost given = cost unknown, 0 =
 * free). A return of sold copies ($extra['restore_from'] = the idem of the
 * sale) gives back the very lots they came from. Copies going out leave the
 * oldest lots first (FIFO), or the lot named in $extra['lot_id'], or the lots
 * of a document first ($extra['from_doc'] = [type, id]); what they cost is
 * kept per lot (biz_lot_uses).
 *
 * @return array{0: array, 1: bool} the move and whether it was new
 */
function bx_move(string $shopId, string $productId, string $kind, int $qty, array $extra = []): array
{
    if (!in_array($kind, BX_MOVE_KINDS, true)) {
        throw new InvalidArgumentException("Unknown move kind $kind");
    }
    if ($qty === 0) {
        throw new HttpError(422, 'The quantity cannot be zero.', ['field' => 'qty']);
    }
    $idem = (string) ($extra['idem'] ?? bx_id());
    return bx_tx(function () use ($shopId, $productId, $kind, $qty, $extra, $idem) {
        $already = row('SELECT * FROM biz_moves WHERE shop_id = ? AND idem = ?', [$shopId, $idem]);
        if ($already !== null) {
            return [$already, false];
        }
        $product = row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ? FOR UPDATE', [$productId, $shopId]);
        if ($product === null) {
            throw new HttpError(404, 'Product not found.');
        }
        $onHand = (int) $product['qty_on_hand'] + $qty;
        if ($onHand < 0 && empty($extra['allow_negative'])) {
            throw new HttpError(409, "Not enough stock of {$product['sku']}.", ['field' => 'qty', 'sku' => $product['sku']]);
        }
        $now = (int) ($extra['at'] ?? time());
        $id = bx_id();
        // The lots: what comes in, or what goes out of which lot.
        $totalCost = 0;
        if ($qty > 0) {
            $lots = $extra['lots'] ?? (isset($extra['restore_from']) ? bx_lots_restore_plan($shopId, (string) $extra['restore_from'], $qty) : null)
                ?? [[$qty, array_key_exists('unit_cost_cents', $extra) && $extra['unit_cost_cents'] !== null ? (int) $extra['unit_cost_cents'] : null, $extra['location'] ?? null, null]];
            $placed = array_sum(array_map(fn ($l) => (int) $l[0], $lots));
            if ($placed < $qty) {
                $lots[] = [$qty - $placed, null, null, null];
            }
            foreach ($lots as $lotLine) {
                [$n, $cost, $where, $note] = $lotLine;
                if ((int) $n <= 0) {
                    continue;
                }
                if (isset($lotLine[4])) {  // copies coming back to the lot they left
                    run('UPDATE biz_lots SET qty_left = qty_left + ? WHERE id = ?', [(int) $n, $lotLine[4]]);
                    run('INSERT INTO biz_lot_returns (move_id, lot_id, shop_id, qty) VALUES (?, ?, ?, ?)
                         ON CONFLICT (move_id, lot_id) DO UPDATE SET qty = biz_lot_returns.qty + excluded.qty', [$id, $lotLine[4], $shopId, (int) $n]);
                    $totalCost += (int) $n * (int) ($cost ?? 0);
                    continue;
                }
                run('INSERT INTO biz_lots (id, shop_id, product_id, move_id, qty_in, qty_left, unit_cost_cents, source, doc_type, doc_id, location, note, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [bx_id(), $shopId, $productId, $id, (int) $n, (int) $n, $cost === null ? null : (int) $cost, $kind, $extra['doc_type'] ?? null,
                     $extra['doc_id'] ?? null, $where === null || $where === '' ? null : mb_substr((string) $where, 0, 60), $note, $now]);
                $totalCost += (int) $n * (int) ($cost ?? 0);
            }
        } else {
            $need = -$qty;
            $order = 'created_at, seq';
            $params = [$productId];
            $first = '';
            if (isset($extra['lot_id'])) {
                $first = '(id = ?) DESC, ';
                $params[] = (string) $extra['lot_id'];
            } elseif (isset($extra['from_doc'])) {
                $first = '(doc_type = ? AND doc_id = ?) DESC, ';
                array_push($params, (string) $extra['from_doc'][0], (string) $extra['from_doc'][1]);
            }
            foreach (rows("SELECT * FROM biz_lots WHERE product_id = ? AND qty_left > 0 ORDER BY $first$order FOR UPDATE", $params) as $lot) {
                if ($need === 0) {
                    break;
                }
                $take = min($need, (int) $lot['qty_left']);
                run('UPDATE biz_lots SET qty_left = qty_left - ? WHERE id = ?', [$take, $lot['id']]);
                run('INSERT INTO biz_lot_uses (move_id, lot_id, qty, unit_cost_cents) VALUES (?, ?, ?, ?)', [$id, $lot['id'], $take, $lot['unit_cost_cents']]);
                $totalCost += $take * (int) ($lot['unit_cost_cents'] ?? 0);
                $need -= $take;
            }
            // $need > 0: sold on a marketplace beyond the stock (oversold): no lot, cost unknown.
        }
        // The ledger line shows the unit cost when one lot is involved; with several, their total divided (display only: margins read the lots).
        $unitCost = intdiv($totalCost + intdiv(abs($qty), 2), abs($qty));
        run(
            'INSERT INTO biz_moves (id, shop_id, product_id, kind, qty, unit_cost_cents, unit_price_cents, doc_type, doc_id,
                                    channel, note, user_id, idem, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $shopId, $productId, $kind, $qty, $unitCost, $extra['unit_price_cents'] ?? null, $extra['doc_type'] ?? null,
             $extra['doc_id'] ?? null, $extra['channel'] ?? null, $extra['note'] ?? null, $extra['user_id'] ?? null, $idem, $now],
        );
        run(
            'UPDATE biz_products SET qty_on_hand = ?, first_in_at = COALESCE(first_in_at, ?), updated_at = ? WHERE id = ?',
            [$onHand, $qty > 0 ? $now : null, $now, $productId],
        );
        bx_lots_refresh_cost($productId);
        $move = row('SELECT * FROM biz_moves WHERE id = ?', [$id]);
        if (empty($extra['no_outbox'])) {  // an inventory that came from the gestionale is not written back to it
            bx_outbox_add($shopId, 'movimento', $id, [
                'move' => bx_move_out($move, $product),
                'product' => bx_product_out(row('SELECT * FROM biz_products WHERE id = ?', [$productId])),
            ]);
        }
        bx_channel_stock_changed($shopId, $productId);
        return [$move, true];
    });
}

/** The product's cost shown and used for new order lines: the cost of the next copy out (oldest lot left). */
function bx_lots_refresh_cost(string $productId): void
{
    run('UPDATE biz_products SET cost_cents = COALESCE((SELECT COALESCE(unit_cost_cents, 0) FROM biz_lots WHERE product_id = ? AND qty_left > 0
         ORDER BY created_at, seq LIMIT 1), cost_cents) WHERE id = ?', [$productId, $productId]);
}

/** The lots that copies of a sale came from: they go back into those very lots, with their cost and their place in the queue. */
function bx_lots_restore_plan(string $shopId, string $saleIdem, int $qty): ?array
{
    $sale = row('SELECT id FROM biz_moves WHERE shop_id = ? AND idem = ?', [$shopId, $saleIdem]);
    if ($sale === null) {
        return null;
    }
    $plan = [];
    foreach (rows('SELECT u.qty, u.unit_cost_cents, u.lot_id FROM biz_lot_uses u JOIN biz_lots l ON l.id = u.lot_id WHERE u.move_id = ? ORDER BY l.created_at DESC, l.seq DESC', [$sale['id']]) as $u) {
        if ($qty <= 0) {
            break;
        }
        $n = min($qty, (int) $u['qty']);
        $plan[] = [$n, $u['unit_cost_cents'] === null ? null : (int) $u['unit_cost_cents'], null, null, $u['lot_id']];
        $qty -= $n;
    }
    return $plan === [] ? null : $plan;
}

/** What the copies of a move cost, from their lots: [total cents, copies with an unknown cost]. */
function bx_move_cost(string $moveId): array
{
    $r = row('SELECT COALESCE(SUM(qty * COALESCE(unit_cost_cents, 0)), 0) AS total, COALESCE(SUM(qty) FILTER (WHERE unit_cost_cents IS NULL), 0) AS unknown
              FROM biz_lot_uses WHERE move_id = ?', [$moveId]);
    return [(int) $r['total'], (int) $r['unknown']];
}

/** A product's lots still in stock, oldest first. */
function bx_lots_of(string $productId): array
{
    return array_map(fn ($l) => [
        'id' => $l['id'], 'qty_in' => (int) $l['qty_in'], 'qty_left' => (int) $l['qty_left'],
        'cost' => $l['unit_cost_cents'] === null ? null : bx_eur($l['unit_cost_cents']), 'source' => $l['source'],
        'doc' => $l['doc_type'] ? trim($l['doc_type'] . ' ' . ($l['doc_id'] ?? '')) : null, 'location' => $l['location'], 'note' => $l['note'],
        'at' => (int) $l['created_at'],
    ], rows('SELECT * FROM biz_lots WHERE product_id = ? AND qty_left > 0 ORDER BY created_at, seq', [$productId]));
}

/**
 * A lot's purchase cost, as the shop types it: "3,50", "0", "Gratis" or
 * "regalata" (0: it cost nothing), empty (not known).
 */
function bx_lot_cost_from_text(mixed $value): ?int
{
    if ($value === null) {
        return null;
    }
    $t = mb_strtolower(trim((string) $value));
    if ($t === '') {
        return null;
    }
    if (in_array($t, ['gratis', 'regalo', 'regalata', 'regalato', 'omaggio', 'free', 'gift', 'zero'], true)) {
        return 0;
    }
    return bx_imp_cents($t) ?? throw new HttpError(422, 'Scrivi il costo in euro (per esempio 3,50), 0 o “Gratis” se è stata regalata, oppure lascialo vuoto.', ['field' => 'cost']);
}

/** Changes the cost of a lot (it was missing, or wrong). Sales already made keep the cost they had. */
function bx_set_lot_cost(string $shopId, string $lotId, mixed $value): array
{
    $lot = row('SELECT * FROM biz_lots WHERE id = ? AND shop_id = ?', [$lotId, $shopId]) ?? throw new HttpError(404, 'Lotto non trovato.');
    $cost = bx_lot_cost_from_text($value);
    run('UPDATE biz_lots SET unit_cost_cents = ? WHERE id = ?', [$cost, $lotId]);
    bx_lots_refresh_cost($lot['product_id']);
    return bx_lots_of($lot['product_id']);
}

function bx_move_out(array $move, ?array $product = null): array
{
    return [
        'id' => $move['id'],
        'kind' => $move['kind'],
        'qty' => (int) $move['qty'],
        'unit_cost' => bx_eur($move['unit_cost_cents']),
        'unit_price' => $move['unit_price_cents'] === null ? null : bx_eur($move['unit_price_cents']),
        'doc_type' => $move['doc_type'],
        'doc_id' => $move['doc_id'],
        'channel' => $move['channel'],
        'note' => $move['note'],
        'at' => (int) $move['created_at'],
        'sku' => $product['sku'] ?? null,
    ];
}

function bx_product_out(array $p): array
{
    return [
        'id' => $p['id'],
        'sku' => $p['sku'],
        'card_id' => $p['card_id'],
        'game' => $p['game'],
        'name' => $p['name'],
        'set_code' => $p['set_code'],
        'number' => $p['number'],
        'lang' => $p['lang'],
        'condition' => $p['card_condition'],
        'variant' => $p['variant'],
        'location' => $p['location'],
        'on_hand' => (int) $p['qty_on_hand'],
        'reserved' => (int) $p['qty_reserved'],
        'available' => (int) $p['qty_on_hand'] - (int) $p['qty_reserved'],
        'cost' => bx_eur($p['cost_cents']),
        'price' => $p['price_cents'] === null ? null : bx_eur($p['price_cents']),
        'days_in_stock' => $p['first_in_at'] === null ? null : intdiv(time() - (int) $p['first_in_at'], 86400),
        'category' => $p['category'] ?? ($p['card_id'] === null ? 'altro' : 'carta'),
        'grader' => $p['grader'] ?? null,
        'grade' => $p['grade'] ?? null,
        'cert' => $p['cert'] ?? null,
    ];
}

/**
 * Products as the inventory lists them, with their lots' costs: the lowest and
 * highest unit cost still in stock (never an average), how many lots, and how
 * many copies have no cost written.
 */
function bx_products_with_costs(array $products): array
{
    if ($products === []) {
        return [];
    }
    $ids = array_column($products, 'id');
    $costs = [];
    foreach (rows('SELECT product_id, COUNT(*) AS lots, MIN(unit_cost_cents) AS lo, MAX(unit_cost_cents) AS hi,
                          COALESCE(SUM(qty_left) FILTER (WHERE unit_cost_cents IS NULL), 0) AS unknown
                   FROM biz_lots WHERE qty_left > 0 AND product_id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb))) GROUP BY product_id',
        [json_encode($ids)]) as $c) {
        $costs[$c['product_id']] = $c;
    }
    return array_map(function ($p) use ($costs) {
        $c = $costs[$p['id']] ?? null;
        return bx_product_out($p) + [
            'lots' => (int) ($c['lots'] ?? 0),
            'cost_min' => isset($c['lo']) ? bx_eur($c['lo']) : null,
            'cost_max' => isset($c['hi']) ? bx_eur($c['hi']) : null,
            'cost_unknown' => (int) ($c['unknown'] ?? 0),
        ];
    }, $products);
}

/** Sets the list price and keeps its history (needed for the lowest price of the last 30 days). */
function bx_set_price(string $shopId, string $productId, int $priceCents, ?int $at = null, bool $outbox = true): array
{
    $at ??= time();
    return bx_tx(function () use ($shopId, $productId, $priceCents, $at, $outbox) {
        $product = row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ?', [$productId, $shopId]);
        if ($product === null) {
            throw new HttpError(404, 'Product not found.');
        }
        if ((int) ($product['price_cents'] ?? -1) !== $priceCents) {
            run('UPDATE biz_products SET price_cents = ?, updated_at = ? WHERE id = ?', [$priceCents, $at, $productId]);
            run('INSERT INTO biz_price_history (product_id, price_cents, valid_from) VALUES (?, ?, ?)', [$productId, $priceCents, $at]);
            if ($outbox) {
                bx_outbox_add($shopId, 'articolo', $productId . '@' . $at, ['product' => bx_product_out(row('SELECT * FROM biz_products WHERE id = ?', [$productId]))]);
            }
            bx_channel_stock_changed($shopId, $productId);
        }
        return row('SELECT * FROM biz_products WHERE id = ?', [$productId]);
    });
}

/**
 * The lowest price applied in the $days days before $at (art. 17-bis Codice
 * del consumo: the "previous price" of a discount announcement). Returns the
 * price and how many days of history there are (fewer than 30 for a product
 * on sale for a short time: the announcement must then say the period).
 *
 * @return array{lowest_cents: ?int, days_known: int}
 */
function bx_lowest_price(string $productId, int $at, int $days = 30): array
{
    $from = $at - $days * 86400;
    $history = rows('SELECT price_cents, valid_from FROM biz_price_history WHERE product_id = ? AND valid_from <= ? ORDER BY valid_from', [$productId, $at]);
    if ($history === []) {
        return ['lowest_cents' => null, 'days_known' => 0];
    }
    $lowest = null;
    foreach ($history as $i => $h) {
        $next = $history[$i + 1]['valid_from'] ?? $at;
        if ((int) $next > $from) {  // this price was in force for part of the window
            $lowest = $lowest === null ? (int) $h['price_cents'] : min($lowest, (int) $h['price_cents']);
        }
    }
    $known = intdiv($at - max($from, (int) $history[0]['valid_from']), 86400);
    return ['lowest_cents' => $lowest, 'days_known' => min($days, $known)];
}

// ---------------------------------------------------------------------------
// Purchases: a scanned session becomes stock
// ---------------------------------------------------------------------------

/**
 * Spreads a total over lines in proportion to their weights, to the cent:
 * the largest remainders get the leftover cents, so the parts add up.
 *
 * @param list<int> $weights
 * @return list<int>
 */
function bx_allocate(int $total, array $weights): array
{
    $sum = array_sum($weights);
    if ($weights === []) {
        return [];
    }
    if ($sum <= 0) {
        $weights = array_fill(0, count($weights), 1);
        $sum = count($weights);
    }
    $parts = [];
    $remainders = [];
    foreach ($weights as $i => $w) {
        $exact = $total * $w / $sum;
        $parts[$i] = (int) floor($exact);
        $remainders[$i] = $exact - $parts[$i];
    }
    arsort($remainders);
    $left = $total - array_sum($parts);
    foreach (array_keys($remainders) as $i) {
        if ($left-- <= 0) {
            break;
        }
        $parts[$i]++;
    }
    ksort($parts);
    return array_values($parts);
}

/**
 * Loads a closed scanning session into stock as a purchase. The price paid
 * for the whole lot ($totalCents) is spread over the cards by their listed
 * price (or equally when no card has one): that is each card's cost, the
 * base of the margin. Sold later under the margin scheme (regime del
 * margine, art. 36 D.L. 41/1995) only the difference is taxed.
 */
function bx_purchase_from_session(array $shop, array $user, string $sessionId, array $body): array
{
    $session = business_session($shop, $sessionId);
    if ($session['closed_at'] === null) {
        throw new HttpError(409, 'Close the session before loading it into stock.');
    }
    if (row('SELECT 1 AS x FROM biz_purchases WHERE shop_id = ? AND session_id = ?', [$shop['id'], $sessionId]) !== null) {
        throw new HttpError(409, 'This session is already in stock.');
    }
    $total = bx_cents($body['total'] ?? null, 'total');
    $sellerKind = ($body['seller_kind'] ?? 'privato') === 'azienda' ? 'azienda' : 'privato';
    $sellerName = business_text($body, 'seller_name', 120);
    $private = trim((string) ($body['seller_document'] ?? ''));  // ID document of a private seller: stored encrypted
    $regime = (string) ($body['vat_regime'] ?? bx_company($shop['id'])['vat_regime']);
    if (!in_array($regime, BX_REGIMES, true)) {
        throw new HttpError(422, 'Unknown VAT regime.', ['field' => 'vat_regime']);
    }
    $lines = business_export_rows($sessionId);
    if ($lines === []) {
        throw new HttpError(422, 'The session has no cards.');
    }
    // Weight of each line: the shop's price, else today's Cardmarket trend.
    $weights = array_map(fn ($l) => (int) ($l['price_cents'] ?? $l['market_trend_cents'] ?? 0) * (int) $l['quantity'], $lines);
    $lineTotals = bx_allocate($total, $weights);

    return bx_tx(function () use ($shop, $user, $sessionId, $session, $total, $sellerKind, $sellerName, $private, $regime, $lines, $lineTotals, $body) {
        $id = bx_id();
        $number = bx_next_number($shop['id'], 'A');
        run(
            'INSERT INTO biz_purchases (id, shop_id, session_id, number, seller_kind, seller_name, seller_private, total_cents,
                                        payment_method, vat_regime, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $shop['id'], $sessionId, $number, $sellerKind, $sellerName, $private === '' ? null : bx_encrypt($private),
             $total, mb_substr((string) ($body['payment_method'] ?? 'contanti'), 0, 30), $regime, $user['id'], time()],
        );
        $out = [];
        foreach ($lines as $i => $line) {
            $qty = (int) $line['quantity'];
            $product = bx_product_for($shop['id'], [
                'card_id' => $line['card_id'], 'game' => $session['game'], 'name' => $line['name'] ?? $line['card_id'],
                'set_code' => $line['set_code'], 'number' => $line['local_number'], 'lang' => $line['lang'],
                'card_condition' => $line['card_condition'], 'variant' => $line['variant'], 'price_cents' => $line['price_cents'],
            ]);
            // Whole cents per unit: the cents that don't divide go one each on some units
            // (two ledger lines), so the ledger adds up to exactly what was paid.
            $unit = intdiv($lineTotals[$i], $qty);
            $extra = $lineTotals[$i] - $unit * $qty;
            foreach ([[$qty - $extra, $unit, ''], [$extra, $unit + 1, ':+1']] as [$n, $cost, $suffix]) {
                if ($n === 0) {
                    continue;
                }
                bx_move($shop['id'], $product['id'], 'carico_acquisto', $n, [
                    'unit_cost_cents' => $cost, 'doc_type' => 'acquisto', 'doc_id' => $number, 'channel' => 'banco',
                    'user_id' => $user['id'], 'idem' => "acquisto:$id:{$line['id']}$suffix",
                ]);
            }
            $out[] = ['sku' => $product['sku'], 'qty' => $qty, 'unit_cost' => round($lineTotals[$i] / $qty / 100, 4)];
        }
        bx_outbox_add($shop['id'], 'documento', "acquisto:$id", [
            'document' => ['type' => 'acquisto', 'number' => $number, 'date' => date('Y-m-d'), 'channel' => 'banco',
                'party' => $sellerName, 'total' => bx_eur($total), 'fees' => 0, 'vat_regime' => $regime, 'external_ref' => $id],
            'lines' => $out,
        ]);
        return ['id' => $id, 'number' => $number, 'total' => bx_eur($total), 'lines' => $out];
    });
}

// ---------------------------------------------------------------------------
// Orders (sales) on every channel
// ---------------------------------------------------------------------------

/**
 * Records an order. $input: channel, external_id, buyer_name, buyer_country,
 * status (da_pagare|pagato), shipping, fees, placed_at, lines: [{sku |
 * product_id, qty, unit_price, title?, external_line_id?}].
 *
 * Counter sales ("banco") must find the stock; a sale already made on a
 * marketplace is recorded anyway, flagged as oversold, so the shop sees it.
 * Repeating the same external order changes nothing (idempotent import).
 */
function bx_record_order(array $shop, ?array $user, array $input): array
{
    $channel = (string) ($input['channel'] ?? 'banco');
    if (!in_array($channel, BX_CHANNELS, true)) {
        throw new HttpError(422, 'Unknown channel.', ['field' => 'channel']);
    }
    $externalId = isset($input['external_id']) ? mb_substr((string) $input['external_id'], 0, 80) : null;
    if ($externalId !== null) {
        $existing = row('SELECT * FROM biz_orders WHERE shop_id = ? AND channel = ? AND external_id = ?', [$shop['id'], $channel, $externalId]);
        if ($existing !== null) {
            return $existing;
        }
    }
    $lines = $input['lines'] ?? [];
    if (!is_array($lines) || $lines === [] || count($lines) > 200) {
        throw new HttpError(422, 'An order needs 1 to 200 lines.', ['field' => 'lines']);
    }
    $status = (string) ($input['status'] ?? ($channel === 'banco' ? 'pagato' : 'da_pagare'));
    if (!in_array($status, ['da_pagare', 'pagato'], true)) {
        throw new HttpError(422, 'A new order is da_pagare or pagato.', ['field' => 'status']);
    }
    $marketplace = $channel !== 'banco';
    $placedAt = (int) ($input['placed_at'] ?? time());

    return bx_tx(function () use ($shop, $user, $input, $channel, $externalId, $lines, $status, $marketplace, $placedAt) {
        $id = bx_id();
        $number = bx_next_number($shop['id'], 'V', $placedAt);
        $resolved = [];
        $goods = 0;
        $oversold = false;
        foreach ($lines as $line) {
            $qty = (int) ($line['qty'] ?? 0);
            if ($qty < 1 || $qty > 9999) {
                throw new HttpError(422, 'Line quantity must be 1 to 9999.', ['field' => 'qty']);
            }
            $product = isset($line['product_id'])
                ? row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ? FOR UPDATE', [(string) $line['product_id'], $shop['id']])
                : row('SELECT * FROM biz_products WHERE sku = ? AND shop_id = ? FOR UPDATE', [(string) ($line['sku'] ?? ''), $shop['id']]);
            if ($product === null && !$marketplace) {
                throw new HttpError(422, 'Unknown product in a counter sale.', ['field' => 'lines']);
            }
            $price = isset($line['unit_price']) ? bx_cents($line['unit_price'], 'unit_price') : (int) ($product['price_cents'] ?? 0);
            if ($product !== null) {
                $available = (int) $product['qty_on_hand'] - (int) $product['qty_reserved'];
                if ($available < $qty) {
                    if (!$marketplace) {
                        throw new HttpError(409, "Not enough stock of {$product['sku']}.", ['field' => 'lines', 'sku' => $product['sku']]);
                    }
                    $oversold = true;
                }
                run('UPDATE biz_products SET qty_reserved = qty_reserved + ?, updated_at = ? WHERE id = ?', [$qty, time(), $product['id']]);
            } else {
                $oversold = true;  // sold on a marketplace, not in our stock
            }
            $goods += $price * $qty;
            $resolved[] = [
                'id' => bx_id(), 'product_id' => $product['id'] ?? null, 'sku' => $product['sku'] ?? (string) ($line['sku'] ?? 'SCONOSCIUTO'),
                'title' => mb_substr((string) ($line['title'] ?? $product['name'] ?? 'Articolo'), 0, 200),
                'external_line_id' => isset($line['external_line_id']) ? (string) $line['external_line_id'] : null,
                'qty' => $qty, 'unit_price_cents' => $price, 'unit_cost_cents' => (int) ($product['cost_cents'] ?? 0),
            ];
        }
        $shipping = isset($input['shipping']) ? bx_cents($input['shipping'], 'shipping') : 0;
        $fees = isset($input['fees']) ? bx_cents($input['fees'], 'fees') : 0;
        $now = time();
        run(
            'INSERT INTO biz_orders (id, shop_id, channel, external_id, number, buyer_name, buyer_country, status, goods_cents,
                                     shipping_cents, fees_cents, oversold, placed_at, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $shop['id'], $channel, $externalId, $number, mb_substr((string) ($input['buyer_name'] ?? ''), 0, 120) ?: null,
             strtoupper(substr((string) ($input['buyer_country'] ?? 'IT'), 0, 2)), 'da_pagare', $goods, $shipping, $fees,
             $oversold ? 1 : 0, $placedAt, $user['id'] ?? null, $now, $now],
        );
        foreach ($resolved as $l) {
            run(
                'INSERT INTO biz_order_lines (id, order_id, product_id, sku, title, external_line_id, qty, unit_price_cents, unit_cost_cents)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$l['id'], $id, $l['product_id'], $l['sku'], $l['title'], $l['external_line_id'], $l['qty'], $l['unit_price_cents'], $l['unit_cost_cents']],
            );
        }
        if ($status === 'pagato') {
            bx_mark_paid($shop['id'], $id, $user['id'] ?? null, $placedAt);
        }
        if ($channel === 'banco') {
            bx_set_order_status($shop['id'], $id, 'consegnato', $user['id'] ?? null);
        }
        return row('SELECT * FROM biz_orders WHERE id = ?', [$id]);
    });
}

/** Paid: the reserved cards leave the stock, and the sale goes to the gestionale. */
function bx_mark_paid(string $shopId, string $orderId, ?string $userId, ?int $at = null): array
{
    return bx_tx(function () use ($shopId, $orderId, $userId, $at) {
        $order = row('SELECT * FROM biz_orders WHERE id = ? AND shop_id = ? FOR UPDATE', [$orderId, $shopId]);
        if ($order === null) {
            throw new HttpError(404, 'Order not found.');
        }
        if ($order['status'] !== 'da_pagare') {
            return $order;
        }
        $at ??= time();
        foreach (rows('SELECT * FROM biz_order_lines WHERE order_id = ?', [$orderId]) as $line) {
            if ($line['product_id'] === null) {
                continue;
            }
            run('UPDATE biz_products SET qty_reserved = GREATEST(0, qty_reserved - ?) WHERE id = ?', [$line['qty'], $line['product_id']]);
            [$sale] = bx_move($shopId, $line['product_id'], 'scarico_vendita', -(int) $line['qty'], [
                'unit_price_cents' => (int) $line['unit_price_cents'],
                'doc_type' => 'vendita', 'doc_id' => $order['number'], 'channel' => $order['channel'], 'user_id' => $userId,
                'idem' => "vendita:{$line['id']}", 'allow_negative' => (bool) $order['oversold'], 'at' => $at,
            ]);
            // The margin uses what these copies really cost (their lots), not an average.
            [$cost] = bx_move_cost($sale['id']);
            run('UPDATE biz_order_lines SET cost_total_cents = ?, unit_cost_cents = ? WHERE id = ?',
                [$cost, intdiv($cost + intdiv((int) $line['qty'], 2), max(1, (int) $line['qty'])), $line['id']]);
        }
        run('UPDATE biz_orders SET status = ?, paid_at = ?, updated_at = ? WHERE id = ?', ['pagato', $at, time(), $orderId]);
        $order = row('SELECT * FROM biz_orders WHERE id = ?', [$orderId]);
        bx_outbox_add($shopId, 'documento', "vendita:$orderId", bx_order_document($order));
        return $order;
    });
}

/** The sale as a document for the gestionale. */
function bx_order_document(array $order, string $type = 'vendita', ?int $amountCents = null): array
{
    $lines = rows('SELECT sku, title, qty, unit_price_cents, unit_cost_cents FROM biz_order_lines WHERE order_id = ?', [$order['id']]);
    return [
        'document' => [
            'type' => $type,
            'number' => $type === 'vendita' ? $order['number'] : $order['number'] . '-NC' . substr(bx_id(), 0, 4),
            'date' => date('Y-m-d', (int) ($order['paid_at'] ?? $order['placed_at'])),
            'channel' => $order['channel'],
            'party' => $order['buyer_name'] ?? 'Cliente al banco',
            'total' => bx_eur($amountCents ?? (int) $order['goods_cents'] + (int) $order['shipping_cents']),
            'fees' => $type === 'vendita' ? bx_eur($order['fees_cents']) : 0,
            'vat_regime' => bx_company($order['shop_id'])['vat_regime'],
            'external_ref' => $order['id'] . ($type === 'vendita' ? '' : ':' . $type),
        ],
        'lines' => $type === 'vendita' ? array_map(fn ($l) => [
            'sku' => $l['sku'], 'title' => $l['title'], 'qty' => (int) $l['qty'],
            'unit_price' => bx_eur($l['unit_price_cents']), 'unit_cost' => bx_eur($l['unit_cost_cents']),
        ], $lines) : [],
    ];
}

/** Allowed status changes. */
const BX_ORDER_FLOW = [
    'da_pagare' => ['pagato', 'annullato'],
    'pagato' => ['spedito', 'consegnato', 'annullato', 'rimborsato'],
    'spedito' => ['consegnato', 'rimborsato'],
    'consegnato' => ['rimborsato'],
    'annullato' => [],
    'rimborsato' => [],
];

function bx_set_order_status(string $shopId, string $orderId, string $status, ?string $userId, array $extra = []): array
{
    return bx_tx(function () use ($shopId, $orderId, $status, $userId, $extra) {
        $order = row('SELECT * FROM biz_orders WHERE id = ? AND shop_id = ? FOR UPDATE', [$orderId, $shopId]);
        if ($order === null) {
            throw new HttpError(404, 'Order not found.');
        }
        if ($order['status'] === $status) {
            return $order;
        }
        if (!in_array($status, BX_ORDER_FLOW[$order['status']] ?? [], true)) {
            throw new HttpError(409, "An order {$order['status']} cannot become $status.", ['field' => 'status']);
        }
        if ($status === 'pagato') {
            return bx_mark_paid($shopId, $orderId, $userId);
        }
        $now = time();
        if ($status === 'annullato') {
            foreach (rows('SELECT * FROM biz_order_lines WHERE order_id = ?', [$orderId]) as $line) {
                if ($line['product_id'] === null) {
                    continue;
                }
                if ($order['status'] === 'da_pagare') {
                    run('UPDATE biz_products SET qty_reserved = GREATEST(0, qty_reserved - ?) WHERE id = ?', [$line['qty'], $line['product_id']]);
                    bx_channel_stock_changed($shopId, $line['product_id']);
                } else {  // paid, not shipped: back in stock, money back
                    bx_move($shopId, $line['product_id'], 'storno_vendita', (int) $line['qty'], [
                        'restore_from' => "vendita:{$line['id']}", 'doc_type' => 'storno', 'doc_id' => $order['number'],
                        'channel' => $order['channel'], 'user_id' => $userId, 'idem' => "storno:{$line['id']}",
                    ]);
                }
            }
            if ($order['status'] === 'pagato') {
                bx_refund($shopId, $orderId, (int) $order['goods_cents'] + (int) $order['shipping_cents'] - (int) $order['refunded_cents'],
                    'annullamento', null, false, $userId);
            }
            run('UPDATE biz_orders SET status = ?, cancelled_at = ?, updated_at = ? WHERE id = ?', ['annullato', $now, $now, $orderId]);
        } elseif ($status === 'spedito') {
            run('UPDATE biz_orders SET status = ?, shipped_at = ?, shipped_by = COALESCE(?, shipped_by), carrier = COALESCE(?, carrier), tracking_number = COALESCE(?, tracking_number),
                 tracking_url = COALESCE(?, tracking_url), updated_at = ? WHERE id = ?',
                ['spedito', $now, $userId, $extra['carrier'] ?? null, $extra['tracking_number'] ?? null, $extra['tracking_url'] ?? null, $now, $orderId]);
        } elseif ($status === 'consegnato') {
            run('UPDATE biz_orders SET status = ?, delivered_at = ?, updated_at = ? WHERE id = ?', ['consegnato', $now, $now, $orderId]);
        } elseif ($status === 'rimborsato') {
            run('UPDATE biz_orders SET status = ?, updated_at = ? WHERE id = ?', ['rimborsato', $now, $orderId]);
        }
        bx_outbox_add($shopId, 'stato_ordine', "$orderId:$status", ['order' => $order['number'], 'status' => $status, 'at' => $now]);
        return row('SELECT * FROM biz_orders WHERE id = ?', [$orderId]);
    });
}

/**
 * Money back to the customer (full or partial), with or without the cards
 * coming back into stock. Writes a credit note for the gestionale.
 */
function bx_refund(string $shopId, string $orderId, int $amountCents, string $reason, ?string $disputeId, bool $restock, ?string $userId): array
{
    return bx_tx(function () use ($shopId, $orderId, $amountCents, $reason, $disputeId, $restock, $userId) {
        $order = row('SELECT * FROM biz_orders WHERE id = ? AND shop_id = ? FOR UPDATE', [$orderId, $shopId]);
        if ($order === null) {
            throw new HttpError(404, 'Order not found.');
        }
        $paid = (int) $order['goods_cents'] + (int) $order['shipping_cents'];
        if ($amountCents <= 0 || (int) $order['refunded_cents'] + $amountCents > $paid) {
            throw new HttpError(422, 'The refund is more than what was paid.', ['field' => 'amount']);
        }
        $id = bx_id();
        run('INSERT INTO biz_refunds (id, order_id, amount_cents, reason, dispute_id, restocked, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $orderId, $amountCents, mb_substr($reason, 0, 120), $disputeId, $restock ? 1 : 0, $userId, time()]);
        if ($restock) {
            foreach (rows('SELECT * FROM biz_order_lines WHERE order_id = ?', [$orderId]) as $line) {
                if ($line['product_id'] !== null) {
                    bx_move($shopId, $line['product_id'], 'reso_cliente', (int) $line['qty'], [
                        'restore_from' => "vendita:{$line['id']}", 'doc_type' => 'reso', 'doc_id' => $order['number'],
                        'channel' => $order['channel'], 'user_id' => $userId, 'idem' => "reso:$id:{$line['id']}",
                    ]);
                }
            }
        }
        $refunded = (int) $order['refunded_cents'] + $amountCents;
        run('UPDATE biz_orders SET refunded_cents = ?, status = CASE WHEN ? >= ? THEN ? ELSE status END, updated_at = ? WHERE id = ?',
            [$refunded, $refunded, $paid, $order['status'] === 'da_pagare' ? $order['status'] : 'rimborsato', time(), $orderId]);
        bx_outbox_add($shopId, 'documento', "nota_credito:$id", bx_order_document($order, 'nota_credito', $amountCents));
        return row('SELECT * FROM biz_refunds WHERE id = ?', [$id]);
    });
}

function bx_order_out(array $order, bool $withLines = false): array
{
    $out = [
        'id' => $order['id'],
        'number' => $order['number'],
        'channel' => $order['channel'],
        'external_id' => $order['external_id'],
        'buyer_name' => $order['buyer_name'],
        'buyer_country' => $order['buyer_country'],
        'status' => $order['status'],
        'goods' => bx_eur($order['goods_cents']),
        'shipping' => bx_eur($order['shipping_cents']),
        'fees' => bx_eur($order['fees_cents']),
        'refunded' => bx_eur($order['refunded_cents']),
        'total' => bx_eur((int) $order['goods_cents'] + (int) $order['shipping_cents']),
        'oversold' => (bool) $order['oversold'],
        'carrier' => $order['carrier'],
        'tracking_number' => $order['tracking_number'],
        'tracking_url' => $order['tracking_url'],
        'tracking_status' => $order['tracking_status'],
        'placed_at' => (int) $order['placed_at'],
        'paid_at' => $order['paid_at'] === null ? null : (int) $order['paid_at'],
        'shipped_at' => $order['shipped_at'] === null ? null : (int) $order['shipped_at'],
        'delivered_at' => $order['delivered_at'] === null ? null : (int) $order['delivered_at'],
    ];
    if ($withLines) {
        $out['lines'] = array_map(fn ($l) => [
            'id' => $l['id'], 'sku' => $l['sku'], 'title' => $l['title'], 'qty' => (int) $l['qty'],
            'unit_price' => bx_eur($l['unit_price_cents']), 'unit_cost' => bx_eur($l['unit_cost_cents']),
        ], rows('SELECT * FROM biz_order_lines WHERE order_id = ? ORDER BY id', [$order['id']]));
        $out['tracking'] = array_map(fn ($t) => [
            'at' => (int) $t['at'], 'status' => $t['status'], 'description' => $t['description'], 'location' => $t['location'],
        ], rows('SELECT * FROM biz_tracking_events WHERE order_id = ? ORDER BY at', [$order['id']]));
        $out['refunds'] = array_map(fn ($r) => [
            'amount' => bx_eur($r['amount_cents']), 'reason' => $r['reason'], 'restocked' => (bool) $r['restocked'], 'at' => (int) $r['created_at'],
        ], rows('SELECT * FROM biz_refunds WHERE order_id = ? ORDER BY created_at', [$order['id']]));
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Reports
// ---------------------------------------------------------------------------

/**
 * Revenue, cost of goods, margin, fees and refunds per channel between two
 * times; plus the stock's value. Margin = sale price - cost (the purchase
 * price spread over the lot): under the margin scheme, VAT is due on it.
 */
function bx_report(string $shopId, int $from, int $to): array
{
    $byChannel = rows(
        "SELECT o.channel,
                COUNT(DISTINCT o.id) AS orders,
                COALESCE(SUM(l.qty * l.unit_price_cents), 0) AS revenue,
                COALESCE(SUM(COALESCE(l.cost_total_cents, l.qty * l.unit_cost_cents)), 0) AS cost,
                COALESCE(SUM(l.qty), 0) AS cards
         FROM biz_orders o JOIN biz_order_lines l ON l.order_id = o.id
         WHERE o.shop_id = ? AND o.paid_at BETWEEN ? AND ? AND o.status <> 'annullato'
         GROUP BY o.channel ORDER BY revenue DESC",
        [$shopId, $from, $to],
    );
    $money = rows(
        "SELECT channel, COALESCE(SUM(shipping_cents), 0) AS shipping, COALESCE(SUM(fees_cents), 0) AS fees,
                COALESCE(SUM(refunded_cents), 0) AS refunded
         FROM biz_orders WHERE shop_id = ? AND paid_at BETWEEN ? AND ? AND status <> 'annullato' GROUP BY channel",
        [$shopId, $from, $to],
    );
    $moneyBy = array_column($money, null, 'channel');
    $channels = [];
    $totals = ['orders' => 0, 'cards' => 0, 'revenue' => 0, 'cost' => 0, 'fees' => 0, 'refunded' => 0, 'shipping' => 0];
    foreach ($byChannel as $c) {
        $m = $moneyBy[$c['channel']] ?? ['shipping' => 0, 'fees' => 0, 'refunded' => 0];
        $row = [
            'channel' => $c['channel'], 'orders' => (int) $c['orders'], 'cards' => (int) $c['cards'],
            'revenue' => (int) $c['revenue'], 'cost' => (int) $c['cost'], 'fees' => (int) $m['fees'],
            'refunded' => (int) $m['refunded'], 'shipping' => (int) $m['shipping'],
        ];
        $row['margin'] = $row['revenue'] - $row['cost'] - $row['fees'] - $row['refunded'];
        foreach ($totals as $k => $_) {
            $totals[$k] += $row[$k];
        }
        $channels[] = $row;
    }
    $totals['margin'] = $totals['revenue'] - $totals['cost'] - $totals['fees'] - $totals['refunded'];
    // Under the margin scheme VAT is due on sale price minus purchase price (fees don't count):
    // what the shop's accountant needs, not a VAT computation.
    $totals['margin_base'] = $totals['revenue'] - $totals['refunded'] - $totals['cost'];
    $stock = row('SELECT (SELECT COALESCE(SUM(qty_left * COALESCE(unit_cost_cents, 0)), 0) FROM biz_lots WHERE shop_id = ?) AS at_cost, COALESCE(SUM(qty_on_hand * COALESCE(price_cents, 0)), 0) AS at_price,
                         COALESCE(SUM(qty_on_hand), 0) AS cards, COUNT(*) FILTER (WHERE qty_on_hand > 0) AS products
                  FROM biz_products WHERE shop_id = ?', [$shopId, $shopId]);
    $toEuro = function (array $r): array {
        foreach (['revenue', 'cost', 'fees', 'refunded', 'shipping', 'margin', 'margin_base'] as $k) {
            if (!array_key_exists($k, $r)) {
                continue;
            }
            $r[$k] = bx_eur($r[$k]);
        }
        return $r;
    };
    return [
        'from' => $from,
        'to' => $to,
        'channels' => array_map($toEuro, $channels),
        'totals' => $toEuro($totals),
        'stock' => [
            'cards' => (int) $stock['cards'], 'products' => (int) $stock['products'],
            'value_at_cost' => bx_eur($stock['at_cost']), 'value_at_price' => bx_eur($stock['at_price']),
        ],
    ];
}

/** Cards on hand for longer than $days days: candidates for an offer. */
function bx_aging_stock(string $shopId, int $days, int $limit = 50): array
{
    return array_map('bx_product_out', rows(
        'SELECT * FROM biz_products WHERE shop_id = ? AND qty_on_hand > 0 AND first_in_at < ? ORDER BY first_in_at LIMIT ?',
        [$shopId, time() - $days * 86400, $limit],
    ));
}
