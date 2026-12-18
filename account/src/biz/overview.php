<?php
// Cardoscope Business, the overview page (Riepilogo): stock, shipments in
// progress and closed, and the month by channel, in one call.
//
//   GET /overview[?game=magic[,pokemon]]   any member of the shop; with
//       games, every number is of those games only; with two games or more
//       (or every game), by_game splits the main totals game by game
declare(strict_types=1);

/**
 * The games asked in the query (?game=pokemon or ?game=pokemon,magic), among
 * BIZ_GAMES, each once, in BIZ_GAMES order; null: every game.
 */
function bx_query_games(array $get): ?array
{
    $asked = array_filter(array_map('trim', explode(',', (string) ($get['game'] ?? ''))), fn ($g) => $g !== '');
    if ($asked === [] || in_array('tutti', $asked, true)) {
        return null;
    }
    foreach ($asked as $g) {
        if (!in_array($g, BIZ_GAMES, true)) {
            throw new HttpError(422, 'Gioco sconosciuto.', ['field' => 'game']);
        }
    }
    return array_values(array_intersect(BIZ_GAMES, $asked));
}

/** A games choice as a SQL list for IN (...): every one is in BIZ_GAMES. */
function bx_games_sql(array $games): string
{
    return implode(', ', array_map(fn ($g) => db()->quote($g), $games));
}

/** The games in the shop's stock, with how many products of each have copies. */
function bx_stock_games(string $shopId): array
{
    $out = [];
    foreach (rows('SELECT game, COUNT(*) FILTER (WHERE qty_on_hand > 0) AS n, COUNT(*) AS all_n FROM biz_products WHERE shop_id = ? GROUP BY game ORDER BY game', [$shopId]) as $r) {
        $out[$r['game']] = (int) $r['n'];
    }
    return $out;
}

const BX_TRACK_MOVING = ['etichetta_creata', 'in_transito', 'in_consegna'];
const BX_TRACK_TROUBLE = ['eccezione', 'in_giacenza', 'reso_al_mittente'];

function bx_overview(array $shop, ?int $now = null, string|array|null $games = null): array
{
    $now ??= time();
    $shopId = $shop['id'];
    $games = is_string($games) ? [$games] : $games;
    // With games: only their products, only the orders with their cards, and
    // of those orders only their lines' amounts. Each is one of BIZ_GAMES.
    $g = $games === null ? null : bx_games_sql($games);
    $productGame = $g === null ? '' : " AND game IN ($g)";
    $lotGame = $g === null ? '' : " AND p.game IN ($g)";
    $orderGame = $g === null ? '' : " AND id IN (SELECT l.order_id FROM biz_order_lines l JOIN biz_products lp ON lp.id = l.product_id WHERE lp.game IN ($g))";
    $goods = $g === null ? 'goods_cents'
        : "(SELECT COALESCE(SUM(l.qty * l.unit_price_cents), 0) FROM biz_order_lines l JOIN biz_products lp ON lp.id = l.product_id WHERE l.order_id = biz_orders.id AND lp.game IN ($g))";
    $month = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Rome'))->modify('first day of this month')->setTime(0, 0)->getTimestamp();

    $stock = row(
        'SELECT COUNT(*) FILTER (WHERE qty_on_hand > 0) AS products, COALESCE(SUM(qty_on_hand), 0) AS cards, COALESCE(SUM(qty_reserved), 0) AS reserved,'
        . " (SELECT COALESCE(SUM(l.qty_left * COALESCE(l.unit_cost_cents, 0)), 0) FROM biz_lots l JOIN biz_products p ON p.id = l.product_id WHERE l.shop_id = ?$lotGame) AS at_cost,"
        . ' COALESCE(SUM(qty_on_hand * COALESCE(price_cents, 0)), 0) AS at_price,'
        . ' COUNT(*) FILTER (WHERE qty_on_hand > 0 AND first_in_at < ?) AS aging_products,'
        . ' COALESCE(SUM(qty_on_hand) FILTER (WHERE qty_on_hand > 0 AND first_in_at < ?), 0) AS aging_cards,'
        . ' (SELECT COALESCE(SUM(l.qty_left * COALESCE(l.unit_cost_cents, 0)), 0) FROM biz_lots l JOIN biz_products p ON p.id = l.product_id'
        . "   WHERE l.shop_id = ? AND p.qty_on_hand > 0 AND p.first_in_at < ?$lotGame) AS aging_cost,"
        . ' COUNT(*) FILTER (WHERE qty_on_hand > 0 AND price_cents IS NULL) AS no_price,'
        . ' COUNT(*) FILTER (WHERE qty_on_hand = 0) AS sold_out'
        . " FROM biz_products WHERE shop_id = ?$productGame",
        [$shopId, $now - 90 * 86400, $now - 90 * 86400, $shopId, $now - 90 * 86400, $shopId],
    );

    $open = rows(
        "SELECT id, number, channel, buyer_name, buyer_country, status, tracking_status, placed_at, shipped_at, $goods AS goods_cents"
        . " FROM biz_orders WHERE shop_id = ? AND status IN ('da_pagare', 'pagato', 'spedito')$orderGame ORDER BY placed_at",
        [$shopId],
    );
    $count = ['da_pagare' => 0, 'da_spedire' => 0, 'in_ritardo' => 0, 'in_viaggio' => 0, 'problemi' => 0];
    foreach ($open as $o) {
        if ($o['status'] === 'da_pagare') {
            $count['da_pagare']++;
        } elseif ($o['status'] === 'pagato') {
            $count['da_spedire']++;
            if ((int) $o['placed_at'] < $now - 2 * 86400) {
                $count['in_ritardo']++;  // paid more than two days ago and not shipped yet
            }
        } elseif (in_array($o['tracking_status'], BX_TRACK_TROUBLE, true)) {
            $count['problemi']++;
        } else {
            $count['in_viaggio']++;
        }
    }
    $closed = row(
        "SELECT COUNT(*) FILTER (WHERE status = 'consegnato') AS delivered, COUNT(*) FILTER (WHERE status = 'annullato') AS cancelled,"
        . " COUNT(*) FILTER (WHERE status = 'rimborsato') AS refunded,"
        . " COALESCE(SUM($goods) FILTER (WHERE status = 'consegnato'), 0) AS delivered_cents"
        . " FROM biz_orders WHERE shop_id = ? AND status IN ('consegnato', 'annullato', 'rimborsato') AND updated_at >= ?$orderGame",
        [$shopId, $month],
    );
    $channels = [];
    foreach (rows(
        "SELECT channel, COUNT(*) FILTER (WHERE placed_at >= ? AND status <> 'annullato') AS month_orders,"
        . " COALESCE(SUM($goods) FILTER (WHERE placed_at >= ? AND status NOT IN ('annullato', 'rimborsato')), 0) AS month_cents,"
        . " COUNT(*) FILTER (WHERE status IN ('da_pagare', 'pagato', 'spedito')) AS open"
        . " FROM biz_orders WHERE shop_id = ?$orderGame GROUP BY channel ORDER BY channel",
        [$month, $month, $shopId],
    ) as $c) {
        if ((int) $c['month_orders'] + (int) $c['open'] > 0) {
            $channels[] = ['channel' => $c['channel'], 'month_orders' => (int) $c['month_orders'],
                'month_total' => bx_eur((int) $c['month_cents']), 'open' => (int) $c['open']];
        }
    }
    // What needs a hand first: problems, then late, then the oldest to ship.
    $rank = fn (array $o): int => in_array($o['tracking_status'], BX_TRACK_TROUBLE, true) && $o['status'] === 'spedito' ? 0
        : ($o['status'] === 'pagato' && (int) $o['placed_at'] < $now - 2 * 86400 ? 1 : ($o['status'] === 'pagato' ? 2 : 3));
    usort($open, fn ($a, $b) => [$rank($a), (int) $a['placed_at']] <=> [$rank($b), (int) $b['placed_at']]);
    $stockGames = bx_stock_games($shopId);
    return [
        'game' => $games === null ? null : implode(',', $games),
        'games' => $stockGames,
        'by_game' => bx_overview_by_game($shopId, $month, $games ?? array_keys($stockGames)),
        'stock' => [
            'products' => (int) $stock['products'], 'cards' => (int) $stock['cards'], 'reserved' => (int) $stock['reserved'],
            'value_at_cost' => bx_eur((int) $stock['at_cost']), 'value_at_price' => bx_eur((int) $stock['at_price']),
            'potential_margin' => bx_eur((int) $stock['at_price'] - (int) $stock['at_cost']),
            'aging' => ['days' => 90, 'products' => (int) $stock['aging_products'], 'cards' => (int) $stock['aging_cards'], 'value_at_cost' => bx_eur((int) $stock['aging_cost'])],
            'no_price' => (int) $stock['no_price'], 'sold_out' => (int) $stock['sold_out'],
        ],
        'shipments' => $count + ['open' => count($open)],
        'closed_this_month' => ['delivered' => (int) $closed['delivered'], 'cancelled' => (int) $closed['cancelled'],
            'refunded' => (int) $closed['refunded'], 'delivered_total' => bx_eur((int) $closed['delivered_cents'])],
        'channels' => $channels,
        'to_watch' => array_map(fn ($o) => [
            'id' => $o['id'], 'number' => $o['number'], 'channel' => $o['channel'], 'buyer' => $o['buyer_name'],
            'country' => $o['buyer_country'], 'status' => $o['status'], 'tracking_status' => $o['tracking_status'],
            'placed_at' => (int) $o['placed_at'], 'total' => bx_eur((int) $o['goods_cents']),
            'late' => $o['status'] === 'pagato' && (int) $o['placed_at'] < $now - 2 * 86400,
            'trouble' => $o['status'] === 'spedito' && in_array($o['tracking_status'], BX_TRACK_TROUBLE, true),
        ], array_slice($open, 0, 10)),
    ];
}


/**
 * The main totals game by game, for the line under each total when the
 * numbers are of two games or more: stock (cards, products, value at cost
 * and at price, potential margin) and what was delivered this month (that
 * game's lines). Empty with fewer than two games. A line whose product was
 * deleted has no game and counts in the total only.
 */
function bx_overview_by_game(string $shopId, int $month, array $games): array
{
    $games = array_values(array_intersect(BIZ_GAMES, $games));
    if (count($games) < 2) {
        return [];
    }
    $in = bx_games_sql($games);
    $out = [];
    foreach ($games as $game) {
        $out[$game] = ['products' => 0, 'cards' => 0, 'cost' => 0, 'price' => 0, 'delivered' => 0];
    }
    foreach (rows("SELECT game, COUNT(*) FILTER (WHERE qty_on_hand > 0) AS products, COALESCE(SUM(qty_on_hand), 0) AS cards,
                          COALESCE(SUM(qty_on_hand * COALESCE(price_cents, 0)), 0) AS price
                   FROM biz_products WHERE shop_id = ? AND game IN ($in) GROUP BY game", [$shopId]) as $r) {
        $out[$r['game']]['products'] = (int) $r['products'];
        $out[$r['game']]['cards'] = (int) $r['cards'];
        $out[$r['game']]['price'] = (int) $r['price'];
    }
    foreach (rows("SELECT p.game, COALESCE(SUM(l.qty_left * COALESCE(l.unit_cost_cents, 0)), 0) AS cost
                   FROM biz_lots l JOIN biz_products p ON p.id = l.product_id
                   WHERE l.shop_id = ? AND p.game IN ($in) GROUP BY p.game", [$shopId]) as $r) {
        $out[$r['game']]['cost'] = (int) $r['cost'];
    }
    foreach (rows("SELECT lp.game, COALESCE(SUM(l.qty * l.unit_price_cents), 0) AS delivered
                   FROM biz_orders o JOIN biz_order_lines l ON l.order_id = o.id JOIN biz_products lp ON lp.id = l.product_id
                   WHERE o.shop_id = ? AND o.status = 'consegnato' AND o.updated_at >= ? AND lp.game IN ($in) GROUP BY lp.game", [$shopId, $month]) as $r) {
        $out[$r['game']]['delivered'] = (int) $r['delivered'];
    }
    return array_map(fn ($n) => [
        'products' => $n['products'], 'cards' => $n['cards'],
        'value_at_cost' => bx_eur($n['cost']), 'value_at_price' => bx_eur($n['price']),
        'potential_margin' => bx_eur($n['price'] - $n['cost']), 'delivered_total' => bx_eur($n['delivered']),
    ], $out);
}
