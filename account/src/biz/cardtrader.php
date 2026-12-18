<?php
// Cardoscope Business, CardTrader as a sales channel. Each shop connects its
// OWN CardTrader account with the API token from its CardTrader profile
// (Settings > API); the token is stored encrypted, like the other channels.
//
// What the channel does:
//   - orders: the shop's CardTrader sales become Cardoscope orders (stock goes down);
//   - quantities: when stock changes in Cardoscope, the CardTrader listing follows;
//   - publish: puts products of the stock on sale on CardTrader (price, condition, language);
//   - import: brings the shop's current CardTrader stock into Cardoscope;
//   - report: sales, fees and listings of the CardTrader account for a period.
//
// CardTrader API (checked on 12 December 2026, https://www.cardtrader.com/en/docs/api/full):
// GET /info, GET /products/export, POST /products, PUT|DELETE /products/:id,
// GET /orders?order_as=seller, PUT /orders/:id/tracking_code, PUT /orders/:id/ship;
// 200 calls every 10 seconds. Cards are matched through our cardtrader_cards
// table (CardTrader blueprints linked to our cards by Cardmarket id, for
// Pokémon and Magic: backend/jobs/import_cardtrader.py). Each game has its
// own properties: Pokémon pokemon_language and pokemon_reverse, Magic
// mtg_language and mtg_foil (checked on 18 December 2026). CardTrader's terms
// allow the API without asking to handle one's own inventory.
declare(strict_types=1);

const BX_CT_API = 'https://api.cardtrader.com/api/v2';
const BX_CT_CONDITIONS = [
    'mint' => 'Near Mint', 'near_mint' => 'Near Mint', 'excellent' => 'Slightly Played', 'good' => 'Moderately Played',
    'light_played' => 'Played', 'played' => 'Played', 'poor' => 'Poor',
];
// Magic has Heavily Played as well: Played goes there.
const BX_CT_MTG_CONDITIONS = ['played' => 'Heavily Played'] + BX_CT_CONDITIONS;
// Our languages as CardTrader writes them, where they differ.
const BX_CT_LANGS = ['ja' => 'jp', 'ko' => 'kr', 'zh' => 'zh-CN'];
const BX_CT_LANGS_BACK = ['jp' => 'ja', 'kr' => 'ko', 'zh-CN' => 'zh', 'zh-TW' => 'zh'];
// CardTrader's condition back to ours (the best of the two when two of ours share one).
const BX_CT_FROM_CONDITION = [
    'Mint' => 'mint', 'Near Mint' => 'near_mint', 'Slightly Played' => 'excellent', 'Moderately Played' => 'good',
    'Played' => 'light_played', 'Heavily Played' => 'played', 'Poor' => 'poor',
];

function bx_ct_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_ct_listings (
        channel_id      TEXT NOT NULL REFERENCES biz_channels (id) ON DELETE CASCADE,
        product_id      TEXT NOT NULL REFERENCES biz_products (id) ON DELETE CASCADE,
        ct_product_id   BIGINT NOT NULL,
        blueprint_id    INTEGER NOT NULL,
        quantity        INTEGER NOT NULL,
        price_cents     INTEGER,
        updated_at      BIGINT NOT NULL,
        PRIMARY KEY (channel_id, product_id)
    )
    SQL);
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS biz_ct_listings_ct ON biz_ct_listings (channel_id, ct_product_id)');
}

function bx_ct_headers(array $channel): array
{
    return ['Authorization: Bearer ' . (bx_channel_secret($channel)['token'] ?? '')];
}

/** A money value of the API ({cents, currency} or a number in euro) in cents. */
function bx_ct_cents(mixed $value): int
{
    if (is_array($value)) {
        return (int) ($value['cents'] ?? 0);
    }
    return is_numeric($value) ? (int) round((float) $value * 100) : 0;
}

/** Connects the shop's CardTrader account: the token must answer GET /info. */
function bx_ct_connect(string $shopId, string $token): array
{
    $token = trim($token);
    if (strlen($token) < 20 || strlen($token) > 2000 || preg_match('/\s/', $token)) {
        throw new HttpError(422, 'Incolla il token API del tuo profilo CardTrader (Impostazioni › API).', ['field' => 'token']);
    }
    $probe = ['mode' => 'live', 'secret' => bx_encrypt(json_encode(['token' => $token]))];
    try {
        $info = bx_http($probe, 'GET', BX_CT_API . '/info', bx_ct_headers($probe));
    } catch (BxPlatformError $e) {
        throw new HttpError(422, $e->status === 401 ? 'CardTrader non riconosce questo token.' : 'CardTrader non risponde: ' . $e->getMessage(), ['field' => 'token']);
    }
    $name = mb_substr((string) ($info['name'] ?? 'CardTrader'), 0, 60);
    return bx_save_channel($shopId, 'cardtrader', 'live', ['token' => $token], ['sync_qty' => true, 'account' => $name], "CardTrader ($name)");
}

// ---------------------------------------------------------------- cards and listings

/** The CardTrader blueprint of one of our cards (an exact link first, then one not shared with other cards). */
function bx_ct_blueprint(?string $cardId): ?int
{
    if ($cardId === null) {
        return null;
    }
    $found = row('SELECT blueprint_id FROM cardtrader_cards WHERE card_id = ? ORDER BY exact DESC, shared, blueprint_id LIMIT 1', [$cardId]);
    return $found === null ? null : (int) $found['blueprint_id'];
}

/** What CardTrader needs to tell copies of the same card apart, by game. */
function bx_ct_properties(array $product): array
{
    $lang = (string) ($product['lang'] ?? 'it');
    $lang = BX_CT_LANGS[$lang] ?? $lang;
    $condition = $product['card_condition'] ?? 'near_mint';
    $variant = $product['variant'] ?? 'normal';
    if (($product['game'] ?? 'pokemon') === 'magic') {
        return [
            'condition' => BX_CT_MTG_CONDITIONS[$condition] ?? 'Near Mint',
            'mtg_language' => $lang,
            'mtg_foil' => in_array($variant, ['foil', 'reverse'], true),
        ];
    }
    return [
        'condition' => BX_CT_CONDITIONS[$condition] ?? 'Near Mint',
        'pokemon_language' => $lang,
        'pokemon_reverse' => $variant === 'reverse',
    ];
}

/** Our product's language and variant from a CardTrader offer's properties. */
function bx_ct_lang_variant(array $props, string $game): array
{
    $lang = (string) ($props[$game === 'magic' ? 'mtg_language' : 'pokemon_language'] ?? ($game === 'magic' ? 'en' : 'it'));
    $lang = BX_CT_LANGS_BACK[$lang] ?? $lang;
    $variant = $game === 'magic' ? (!empty($props['mtg_foil']) ? 'foil' : 'normal') : (!empty($props['pokemon_reverse']) ? 'reverse' : 'normal');
    return [in_array($lang, BIZ_LANGS, true) ? $lang : 'en', $variant];
}

function bx_ct_available(array $product): int
{
    return max(0, (int) $product['qty_on_hand'] - (int) $product['qty_reserved']);
}

function bx_ct_listing(array $channel, string $productId): ?array
{
    return row('SELECT * FROM biz_ct_listings WHERE channel_id = ? AND product_id = ?', [$channel['id'], $productId]);
}

function bx_ct_save_listing(array $channel, array $product, int $ctId, int $blueprint, int $qty, ?int $price): void
{
    run('INSERT INTO biz_ct_listings (channel_id, product_id, ct_product_id, blueprint_id, quantity, price_cents, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
         ON CONFLICT (channel_id, product_id) DO UPDATE SET ct_product_id = EXCLUDED.ct_product_id, blueprint_id = EXCLUDED.blueprint_id,
             quantity = EXCLUDED.quantity, price_cents = EXCLUDED.price_cents, updated_at = EXCLUDED.updated_at',
        [$channel['id'], $product['id'], $ctId, $blueprint, $qty, $price, time()]);
}

/**
 * Puts products of the stock on sale on CardTrader, or updates their
 * listing: quantity available (on hand less reserved), the product's price,
 * condition, language and reverse. Products without a price, without stock
 * or whose card CardTrader doesn't list are skipped, with the reason.
 *
 * @param list<string>|null $productIds null: every product with stock and a price
 * @return array{published: int, updated: int, skipped: list<array{sku: string, reason: string}>}
 */
function bx_ct_publish(array $shop, array $channel, ?array $productIds = null, int $limit = 300): array
{
    if ($productIds === null) {
        $products = rows('SELECT * FROM biz_products WHERE shop_id = ? AND grader IS NULL AND qty_on_hand - qty_reserved > 0 ORDER BY updated_at DESC LIMIT ?', [$shop['id'], $limit]);
    } else {
        $ids = array_values(array_map('strval', array_slice($productIds, 0, $limit)));
        $products = $ids === [] ? [] : rows('SELECT * FROM biz_products WHERE shop_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_merge([$shop['id']], $ids));
    }
    $result = ['published' => 0, 'updated' => 0, 'skipped' => []];
    foreach ($products as $product) {
        $skip = function (string $reason) use (&$result, $product): void {
            $result['skipped'][] = ['sku' => $product['sku'], 'reason' => $reason];
        };
        if (!empty($product['grader'])) {
            $skip('carta gradata: su CardTrader va pubblicata come gradata, a mano');
            continue;
        }
        $qty = bx_ct_available($product);
        if ($qty < 1) {
            $skip('nessuna copia disponibile');
            continue;
        }
        if ((int) $product['price_cents'] <= 0) {
            $skip('manca il prezzo di vendita');
            continue;
        }
        $blueprint = bx_ct_blueprint($product['card_id']);
        if ($blueprint === null) {
            $skip(in_array($product['game'] ?? 'pokemon', ['pokemon', 'magic'], true)
                ? 'carta non trovata su CardTrader' : 'su CardTrader per ora pubblichiamo solo Pokémon e Magic');
            continue;
        }
        $body = ['price' => round((int) $product['price_cents'] / 100, 2), 'quantity' => $qty,
            'properties' => bx_ct_properties($product), 'user_data_field' => $product['sku']];
        $listing = bx_ct_listing($channel, $product['id']);
        try {
            if ($listing !== null) {
                bx_http($channel, 'PUT', BX_CT_API . '/products/' . $listing['ct_product_id'], bx_ct_headers($channel), $body);
                bx_ct_save_listing($channel, $product, (int) $listing['ct_product_id'], $blueprint, $qty, (int) $product['price_cents']);
                $result['updated']++;
                continue;
            }
            $answer = bx_http($channel, 'POST', BX_CT_API . '/products', bx_ct_headers($channel),
                ['blueprint_id' => $blueprint, 'error_mode' => 'strict'] + $body);
            $ctId = (int) ($answer['resource']['id'] ?? $answer['id'] ?? 0);
            if ($ctId <= 0) {
                $skip('CardTrader non ha dato il numero del prodotto');
                continue;
            }
            bx_ct_save_listing($channel, $product, $ctId, $blueprint, $qty, (int) $product['price_cents']);
            $result['published']++;
        } catch (BxPlatformError $e) {
            $skip('CardTrader: ' . mb_substr($e->getMessage(), 0, 160));
        }
    }
    run('UPDATE biz_channels SET last_sync_at = ?, last_error = NULL WHERE id = ?', [time(), $channel['id']]);
    return $result;
}

/** New quantities on CardTrader for listed products; 0 left removes the listing. */
function bx_ct_push_quantities(array $channel, array $products): void
{
    foreach ($products as $product) {
        $listing = bx_ct_listing($channel, $product['id']);
        if ($listing === null) {
            continue;
        }
        $qty = bx_ct_available($product);
        $url = BX_CT_API . '/products/' . $listing['ct_product_id'];
        try {
            if ($qty === 0) {
                bx_http($channel, 'DELETE', $url, bx_ct_headers($channel));
                run('DELETE FROM biz_ct_listings WHERE channel_id = ? AND product_id = ?', [$channel['id'], $product['id']]);
            } elseif ($qty !== (int) $listing['quantity']) {
                bx_http($channel, 'PUT', $url, bx_ct_headers($channel), ['quantity' => $qty]);
                run('UPDATE biz_ct_listings SET quantity = ?, updated_at = ? WHERE channel_id = ? AND product_id = ?', [$qty, time(), $channel['id'], $product['id']]);
            }
        } catch (BxPlatformError $e) {
            if ($e->status === 404) {  // sold out or removed on CardTrader already
                run('DELETE FROM biz_ct_listings WHERE channel_id = ? AND product_id = ?', [$channel['id'], $product['id']]);
                continue;
            }
            throw $e;
        }
    }
}

// ---------------------------------------------------------------- import of the existing stock

/**
 * The shop's current CardTrader stock into Cardoscope: each CardTrader
 * product of a card we know becomes (or joins) a Cardoscope product and is
 * linked to its listing. Where CardTrader has more copies than Cardoscope,
 * the difference is loaded as a correction ("Importato da CardTrader", cost
 * unknown: 0). Copies Cardoscope already has are never removed.
 *
 * @return array{read: int, linked: int, added_copies: int, skipped: int}
 */
function bx_ct_import_stock(array $shop, ?array $user, array $channel): array
{
    $products = bx_http($channel, 'GET', BX_CT_API . '/products/export', bx_ct_headers($channel));
    $result = ['read' => 0, 'linked' => 0, 'added_copies' => 0, 'skipped' => 0];
    foreach ($products as $p) {
        $result['read']++;
        $card = row(
            'SELECT c.card_id, c.local_number, c.game, s.abbreviation, t.name FROM cardtrader_cards l JOIN cards c ON c.card_id = l.card_id'
            . ' JOIN sets s ON s.set_id = c.set_id LEFT JOIN card_translations t ON t.card_id = c.card_id AND t.lang = \'en\''
            . ' WHERE l.blueprint_id = ? ORDER BY l.exact DESC, l.shared, c.card_id LIMIT 1',
            [(int) ($p['blueprint_id'] ?? 0)],
        );
        $qty = (int) ($p['quantity'] ?? 0);
        if ($card === null || $qty < 1 || !empty($p['graded'])) {
            $result['skipped']++;
            continue;
        }
        $props = $p['properties_hash'] ?? [];
        $game = (string) ($card['game'] ?? 'pokemon');
        [$lang, $variant] = bx_ct_lang_variant($props, $game);
        $price = bx_ct_cents($p['price'] ?? null) ?: (int) ($p['price_cents'] ?? 0);
        $product = bx_product_for($shop['id'], [
            'card_id' => $card['card_id'], 'game' => $game, 'name' => $card['name'] ?? $p['name_en'] ?? $p['name'] ?? $card['card_id'],
            'set_code' => $card['abbreviation'], 'number' => $card['local_number'], 'lang' => $lang,
            'card_condition' => BX_CT_FROM_CONDITION[$props['condition'] ?? 'Near Mint'] ?? 'near_mint',
            'variant' => $variant,
            'price_cents' => $price > 0 ? $price : null,
        ]);
        $missing = $qty - (int) $product['qty_on_hand'];
        if ($missing > 0) {
            bx_move($shop['id'], $product['id'], 'rettifica', $missing, [
                'unit_cost_cents' => 0, 'note' => 'Importato da CardTrader', 'channel' => 'cardtrader',
                'user_id' => $user['id'] ?? null, 'idem' => 'ctimport:' . $channel['id'] . ':' . ($p['id'] ?? '') . ':' . $qty,
            ]);
            $result['added_copies'] += $missing;
        }
        bx_ct_save_listing($channel, $product, (int) ($p['id'] ?? 0), (int) $p['blueprint_id'], $qty, $price > 0 ? $price : null);
        $result['linked']++;
    }
    run('UPDATE biz_channels SET last_sync_at = ?, last_error = NULL WHERE id = ?', [time(), $channel['id']]);
    return $result;
}

// ---------------------------------------------------------------- orders

/** A CardTrader order (seller side) as a Cardoscope order. */
function bx_ct_order_input(array $channel, array $o): array
{
    $lines = [];
    foreach ($o['order_items'] ?? [] as $item) {
        $qty = max(1, (int) ($item['quantity'] ?? 1));
        $line = ['title' => (string) ($item['name'] ?? 'Articolo CardTrader'), 'qty' => $qty,
            'unit_price' => bx_ct_cents($item['seller_price'] ?? null) / 100, 'external_line_id' => (string) ($item['id'] ?? '')];
        $listing = isset($item['product_id'])
            ? row('SELECT product_id FROM biz_ct_listings WHERE channel_id = ? AND ct_product_id = ?', [$channel['id'], (int) $item['product_id']])
            : null;
        if ($listing !== null) {
            $line['product_id'] = $listing['product_id'];
        } else {
            $line['sku'] = (string) ($item['user_data_field'] ?? '');
        }
        $lines[] = $line;
    }
    $subtotal = bx_ct_cents($o['seller_subtotal'] ?? null);
    $total = bx_ct_cents($o['seller_total'] ?? null);
    $placed = strtotime((string) ($o['paid_at'] ?? $o['created_at'] ?? 'now')) ?: time();
    return [
        'channel' => 'cardtrader', 'external_id' => (string) $o['id'],
        'buyer_name' => (string) ($o['buyer']['username'] ?? ''),
        'buyer_country' => (string) ($o['order_shipping_address']['country_code'] ?? $o['order_shipping_address']['country'] ?? 'IT'),
        'status' => 'pagato',
        'shipping' => $total > $subtotal && $subtotal > 0 ? ($total - $subtotal) / 100 : 0,
        'fees' => bx_ct_cents($o['seller_fee_amount'] ?? null) / 100,
        'placed_at' => $placed,
        'lines' => $lines,
    ];
}

/**
 * The shop's CardTrader sales since the last sync (and 2 days before, to
 * catch late changes) as Cardoscope orders. Already known orders only follow
 * CardTrader's state forward: shipped, arrived, cancelled. CardTrader Zero:
 * only the "hub_pending" orders move stock, not the merged "paid" order.
 *
 * @return array{new: int, updated: int}
 */
function bx_ct_sync_orders(array $shop, array $channel): array
{
    $since = (int) ($channel['last_sync_at'] ?? time() - 30 * 86400) - 2 * 86400;
    $new = 0;
    $updated = 0;
    for ($page = 1; $page <= 20; $page++) {
        $orders = bx_http($channel, 'GET', BX_CT_API . '/orders?' . http_build_query([
            'order_as' => 'seller', 'from' => gmdate('Y-m-d', $since), 'limit' => 100, 'page' => $page, 'sort' => 'id.asc',
        ]), bx_ct_headers($channel));
        foreach ($orders as $o) {
            $state = (string) ($o['state'] ?? '');
            $existing = row("SELECT * FROM biz_orders WHERE shop_id = ? AND channel = 'cardtrader' AND external_id = ?", [$shop['id'], (string) $o['id']]);
            if ($existing === null) {
                if (in_array($state, ['canceled', 'request_for_cancel', 'lost'], true) || ($o['order_items'] ?? []) === []
                    || (!empty($o['via_cardtrader_zero']) && $state === 'paid')) {
                    continue;
                }
                $existing = bx_record_order($shop, null, bx_ct_order_input($channel, $o));
                $new++;
            }
            $target = match ($state) {
                'sent' => 'spedito',
                'arrived', 'done' => 'consegnato',
                'canceled' => 'annullato',
                default => null,
            };
            $order = ['da_pagare' => 0, 'pagato' => 1, 'spedito' => 2, 'consegnato' => 3, 'annullato' => 4, 'rimborsato' => 4];
            if ($target !== null && ($order[$target] ?? 0) > ($order[$existing['status']] ?? 0)) {
                if ($target === 'consegnato' && $existing['status'] === 'pagato') {
                    bx_set_order_status($shop['id'], $existing['id'], 'spedito', null);
                }
                bx_set_order_status($shop['id'], $existing['id'], $target, null);
                $updated++;
            }
        }
        if (count($orders) < 100) {
            break;
        }
    }
    run('UPDATE biz_channels SET last_sync_at = ?, last_error = NULL WHERE id = ?', [time(), $channel['id']]);
    return ['new' => $new, 'updated' => $updated];
}

/** Tells CardTrader the parcel left: tracking code, then shipped. */
function bx_ct_push_tracking(array $channel, array $order, string $number): void
{
    $base = BX_CT_API . '/orders/' . rawurlencode((string) $order['external_id']);
    bx_http($channel, 'PUT', "$base/tracking_code", bx_ct_headers($channel), ['tracking_code' => $number]);
    bx_http($channel, 'PUT', "$base/ship", bx_ct_headers($channel), []);
}

// ---------------------------------------------------------------- report

/**
 * The CardTrader account in a period: orders by state, sold, fees, refunds,
 * net, best-selling products; and what is on sale now (from the listings
 * Cardoscope knows).
 */
function bx_ct_report(array $shop, int $from, int $to): array
{
    $shopId = $shop['id'];
    $orders = rows("SELECT * FROM biz_orders WHERE shop_id = ? AND channel = 'cardtrader' AND placed_at >= ? AND placed_at < ? ORDER BY placed_at",
        [$shopId, $from, $to]);
    $byStatus = [];
    $goods = $shipping = $fees = $refunded = 0;
    foreach ($orders as $o) {
        $byStatus[$o['status']] = ($byStatus[$o['status']] ?? 0) + 1;
        if ($o['status'] === 'annullato') {
            continue;
        }
        $goods += (int) $o['goods_cents'];
        $shipping += (int) $o['shipping_cents'];
        $fees += (int) $o['fees_cents'];
        $refunded += (int) $o['refunded_cents'];
    }
    $top = rows(
        "SELECT l.title, SUM(l.qty) AS qty, SUM(l.qty * l.unit_price_cents) AS cents FROM biz_order_lines l JOIN biz_orders o ON o.id = l.order_id"
        . " WHERE o.shop_id = ? AND o.channel = 'cardtrader' AND o.status <> 'annullato' AND o.placed_at >= ? AND o.placed_at < ?"
        . ' GROUP BY l.title ORDER BY SUM(l.qty * l.unit_price_cents) DESC LIMIT 10',
        [$shopId, $from, $to],
    );
    $channel = bx_channel($shopId, 'cardtrader');
    $listed = $channel === null ? ['n' => 0, 'qty' => 0, 'cents' => 0]
        : row('SELECT COUNT(*) AS n, COALESCE(SUM(quantity), 0) AS qty, COALESCE(SUM(quantity * COALESCE(price_cents, 0)), 0) AS cents'
            . ' FROM biz_ct_listings WHERE channel_id = ?', [$channel['id']]);
    return [
        'from' => $from, 'to' => $to, 'account' => $channel === null ? null : (bx_channel_settings($channel)['account'] ?? null),
        'orders' => count($orders), 'by_status' => $byStatus,
        'goods' => bx_eur($goods), 'shipping' => bx_eur($shipping), 'fees' => bx_eur($fees), 'refunded' => bx_eur($refunded),
        'net' => bx_eur($goods + $shipping - $fees - $refunded),
        'top' => array_map(fn ($t) => ['title' => $t['title'], 'qty' => (int) $t['qty'], 'total' => bx_eur((int) $t['cents'])], $top),
        'listings' => ['products' => (int) $listed['n'], 'copies' => (int) $listed['qty'], 'value' => bx_eur((int) $listed['cents'])],
    ];
}
