<?php
// Cardoscope Business, the overview page (Riepilogo): stock, shipments in
// progress and closed, and the month by channel, in one call.
//
//   GET /overview   any member of the shop
declare(strict_types=1);

const BX_TRACK_MOVING = ['etichetta_creata', 'in_transito', 'in_consegna'];
const BX_TRACK_TROUBLE = ['eccezione', 'in_giacenza', 'reso_al_mittente'];

function bx_overview(array $shop, ?int $now = null): array
{
    $now ??= time();
    $shopId = $shop['id'];
    $month = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Rome'))->modify('first day of this month')->setTime(0, 0)->getTimestamp();

    $stock = row(
        'SELECT COUNT(*) FILTER (WHERE qty_on_hand > 0) AS products, COALESCE(SUM(qty_on_hand), 0) AS cards, COALESCE(SUM(qty_reserved), 0) AS reserved,'
        . ' (SELECT COALESCE(SUM(qty_left * COALESCE(unit_cost_cents, 0)), 0) FROM biz_lots WHERE shop_id = ?) AS at_cost,'
        . ' COALESCE(SUM(qty_on_hand * COALESCE(price_cents, 0)), 0) AS at_price,'
        . ' COUNT(*) FILTER (WHERE qty_on_hand > 0 AND first_in_at < ?) AS aging_products,'
        . ' COALESCE(SUM(qty_on_hand) FILTER (WHERE qty_on_hand > 0 AND first_in_at < ?), 0) AS aging_cards,'
        . ' (SELECT COALESCE(SUM(l.qty_left * COALESCE(l.unit_cost_cents, 0)), 0) FROM biz_lots l JOIN biz_products p ON p.id = l.product_id'
        . '   WHERE l.shop_id = ? AND p.qty_on_hand > 0 AND p.first_in_at < ?) AS aging_cost,'
        . ' COUNT(*) FILTER (WHERE qty_on_hand > 0 AND price_cents IS NULL) AS no_price,'
        . ' COUNT(*) FILTER (WHERE qty_on_hand = 0) AS sold_out'
        . ' FROM biz_products WHERE shop_id = ?',
        [$shopId, $now - 90 * 86400, $now - 90 * 86400, $shopId, $now - 90 * 86400, $shopId],
    );

    $open = rows(
        "SELECT id, number, channel, buyer_name, buyer_country, status, tracking_status, placed_at, shipped_at, goods_cents"
        . " FROM biz_orders WHERE shop_id = ? AND status IN ('da_pagare', 'pagato', 'spedito') ORDER BY placed_at",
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
        . " COALESCE(SUM(goods_cents) FILTER (WHERE status = 'consegnato'), 0) AS delivered_cents"
        . " FROM biz_orders WHERE shop_id = ? AND status IN ('consegnato', 'annullato', 'rimborsato') AND updated_at >= ?",
        [$shopId, $month],
    );
    $channels = [];
    foreach (rows(
        "SELECT channel, COUNT(*) FILTER (WHERE placed_at >= ? AND status <> 'annullato') AS month_orders,"
        . " COALESCE(SUM(goods_cents) FILTER (WHERE placed_at >= ? AND status NOT IN ('annullato', 'rimborsato')), 0) AS month_cents,"
        . " COUNT(*) FILTER (WHERE status IN ('da_pagare', 'pagato', 'spedito')) AS open"
        . ' FROM biz_orders WHERE shop_id = ? GROUP BY channel ORDER BY channel',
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
    return [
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
