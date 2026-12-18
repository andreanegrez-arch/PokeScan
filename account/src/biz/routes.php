<?php
// Cardoscope Business: the API of stock, sales, orders, channels, the
// management database, the social studio and Help. Mounted by
// route_business() in business.php (paths below are under /business).
//
// Profile      GET|PUT  /company                       company data (ragione sociale, P.IVA, regime IVA)
// Stock        GET      /products?q=&stock=1&aging=60  products with quantities and value
//              PATCH    /products/{id}                 {price, location}
//              POST     /products/{id}/adjust          {qty, note}         counted again, lost, damaged
//              GET      /products/{id}/moves           its ledger
//              GET      /purchases                     purchases (which sessions are already in stock)
//              POST     /sessions/{id}/purchase        {total, seller_name, seller_kind, ...} session -> stock
// Archive      GET|POST /files, GET /files/{n}[/download], POST /files/{n}/ack, DELETE /files/{n}   (biz/archive.php)
// Restore      GET /restore, POST /restore-points|/snapshots|/restores, POST /restores/{n}/apply|discard,
//              POST /backups, POST /backups/{n}/import, PUT /backup-plan                            (owner; biz/archive.php)
// Import       GET      /imports                       recent imports of the inventory              (owner, Pro; biz/import.php)
//              POST     /imports                       {file_name, content (base64) | text, options} -> preview
//              GET|PUT  /imports/{id}                  preview | {sheet, header_row, mapping, options, filter}
//              POST     /imports/{id}/confirm          loads the next chunk; call again until finished
//              POST     /imports/{id}/undo             takes back what the import loaded
// Sales        GET      /orders?status=&channel=&q=
//              POST     /orders                        counter sale or a manual order
//              GET      /orders/{id}
//              POST     /orders/{id}/status            {status}
//              POST     /orders/{id}/ship              {carrier, tracking_number}
//              POST     /orders/{id}/refund            {amount, reason, restock}     (owner)
//              GET      /report?from=&to=
// Channels     GET      /channels
//              POST     /channels/{platform}           {mode:"simulazione"} | {webhook_url} | {seller_name}   (owner)
//              GET      /channels/{platform}/connect   -> {url} of the platform's sign-in                    (owner)
//              GET      /channels/{platform}/callback  the platform sends the user back here
//              DELETE   /channels/{platform}                                                               (owner)
//              POST     /channels/ebay/sync            orders and disputes now
//              POST     /channels/cardmarket/import    {csv}
//              POST     /channels/cardtrader/sync | publish {product_ids?} | import   GET /channels/cardtrader/report?from=&to=  (biz/cardtrader.php)
//              POST     /tracking/hook                 a new secret URL for a tracking service               (owner)
//              PUT      /tracking/links                {carrier: "https://...{n}"}                          (owner)
// Gestionale   GET      /connector
//              POST     /connector                     {kind, host, port, dbname, username, password, sslmode} (owner)
//              PUT      /connector/{id}/mapping        {mapping}  checks it and turns the sync on              (owner)
//              POST     /connector/{id}/retry          stopped events back in the queue                       (owner)
//              GET      /connector/{id}/reconcile      stock differences between the two sides
//              DELETE   /connector/{id}                                                                      (owner)
// Team         see biz/team.php (staff: /team/me...; owner: /team, alerts, agenda, overtime)
// Social       GET      /social/options
//              POST     /social/posts                  {goal, style, platforms, product_ids, ...} -> drafts
//              GET      /social/posts?batch=
//              PATCH    /social/posts/{id}             {title, text, cta}
//              POST     /social/posts/{id}/publish
//              POST     /social/refresh
//              GET      /social/report?days=30
//              GET      /social/plan
// Help         GET      /help/kinds
//              GET|POST /tickets
//              POST     /support                       any signed-in user: report to Cardoscope (members: a shop ticket)
//              GET|POST /disputes                      list (?status=) | open
//              GET      /disputes/{id}
//              POST     /disputes/{id}/action          {action, note, outcome, amount, restock}
// Public       GET      /media/{id}.png                images for Instagram and Discord (unguessable address)
//              POST     /hooks/tracking/{token}        events from a tracking service
//              GET|POST /hooks/ebay-deletion           eBay's account deletion notifications
declare(strict_types=1);

require __DIR__ . '/store.php';
require __DIR__ . '/connector.php';
require __DIR__ . '/channels.php';
require __DIR__ . '/social.php';
require __DIR__ . '/support.php';
require __DIR__ . '/team.php';
require __DIR__ . '/cardtrader.php';
require __DIR__ . '/overview.php';
require __DIR__ . '/import.php';
require __DIR__ . '/archive.php';
require __DIR__ . '/retention.php';
require __DIR__ . '/terms.php';
require __DIR__ . '/rls.php';

function bx_ops_migrate(PDO $db): void
{
    bx_migrate($db);
    bx_connector_migrate($db);
    bx_channels_migrate($db);
    bx_social_migrate($db);
    bx_support_migrate($db);
    bx_team_migrate($db);
    bx_ct_migrate($db);
    bx_import_migrate($db);
    bx_archive_migrate($db);
    bx_terms_migrate($db);
    profile_migrate($db);
    area_migrate($db);
    bx_rls_migrate($db);  // last: every table exists
}

/** What each plan unlocks besides the limits in business_plans(). */
function bx_plan_features(string $plan): array
{
    $free = ['magazzino', 'vendite', 'ordini', 'help', 'social_bozze', 'simulazione'];
    return $plan === 'pro' ? array_merge($free, ['gestionale', 'ebay', 'cardmarket', 'cardtrader', 'social_pubblica', 'piano_comunicazione', 'import_inventario', 'backup_automatico']) : $free;
}

function bx_require(array $shop, string $feature): void
{
    if (!in_array($feature, bx_plan_features(business_plan($shop)), true)) {
        throw new HttpError(402, 'Questa funzione è inclusa in Business Pro.', ['field' => 'plan', 'feature' => $feature]);
    }
}

/** Answers, after trying to deliver the queued changes to the gestionale (bounded time). */
function bx_answer(int $status, mixed $body, ?string $shopId = null): never
{
    if ($shopId !== null) {
        try {
            bx_deliver($shopId, 1500);
        } catch (Throwable $e) {
            error_log('[cardoscope] delivery: ' . $e->getMessage());  // the worker retries
        }
    }
    json_answer($status, $body);
}

function bx_query_int(string $name, int $default, int $min, int $max, ?array $get = null): int
{
    return max($min, min($max, (int) (($get ?? $_GET)[$name] ?? $default)));
}

// ---------------------------------------------------------------------------

function route_business_ops(string $method, string $path): bool
{
    $id = '([0-9a-f]{24})';
    $p = substr($path, strlen('/business'));
    $m = [];
    $is = function (string $verb, string $pattern) use ($method, $p, &$m): bool {
        return $method === $verb && (bool) preg_match("~^$pattern$~", $p, $m);
    };
    if (bx_team_route($method, $p)) {
        return true;
    }
    if (bx_archive_route($method, $p)) {  // archive, backup and restore (biz/archive.php)
        return true;
    }

    // Public: no session.
    if ($is('GET', '/media/([0-9a-f]{32})\.png')) {
        $media = row('SELECT mime, data FROM biz_media WHERE id = ?', [$m[1]]) ?? throw new HttpError(404, 'Not found.');
        http_response_code(200);
        header('Content-Type: ' . $media['mime']);
        header('Cache-Control: public, max-age=604800, immutable');
        echo base64_decode($media['data']);
        exit;
    }
    if ($is('POST', '/hooks/tracking/([A-Za-z0-9_-]{20,64})')) {
        json_answer(200, ['events' => bx_tracking_webhook($m[1], json_body())]);
    }
    if ($is('GET', '/hooks/ebay-deletion')) {
        json_answer(200, ['challengeResponse' => bx_ebay_deletion_challenge((string) ($_GET['challenge_code'] ?? ''))]);
    }
    if ($is('POST', '/hooks/ebay-deletion')) {
        bx_ebay_deletion(json_body());
        json_answer(204);
    }
    if ($is('GET', '/channels/(ebay|instagram|facebook|twitch|youtube)/callback')) {
        $error = null;
        try {
            bx_oauth_finish($m[1], (string) ($_GET['state'] ?? ''), (string) ($_GET['code'] ?? ''));
        } catch (Throwable $e) {
            $error = $e instanceof HttpError ? $e->getMessage() : 'Collegamento non riuscito.';
        }
        header('Location: ' . site_url() . '/business/profilo?' . http_build_query($error === null ? ['collegato' => $m[1]] : ['errore' => $error]), true, 302);
        exit;
    }

    // Company profile
    if ($is('GET', '/company')) {
        [, $shop] = business_member();
        json_answer(200, bx_company($shop['id']) + ['features' => bx_plan_features(business_plan($shop))]);
    }
    if ($is('PUT', '/company')) {
        [, $shop] = business_member(true);
        json_answer(200, bx_save_company($shop['id'], json_body()));
    }

    // Stock
    if (str_starts_with($p, '/imports')) {
        [$user, $shop] = business_member(true);
        bx_require($shop, 'import_inventario');
        if ($is('GET', '/imports')) {
            json_answer(200, ['imports' => bx_import_list($shop)]);
        }
        if ($is('POST', '/imports')) {
            json_answer(201, bx_import_create($shop, $user, json_body()));
        }
        if ($is('GET', '/imports/sets')) {
            json_answer(200, ['sets' => bx_import_sets()]);
        }
        if ($is('GET', "/imports/$id")) {
            json_answer(200, bx_import_out(bx_import_get($shop, $m[1]), null, null, (string) ($_GET['filter'] ?? 'tutte')));
        }
        if ($is('PUT', "/imports/$id")) {
            json_answer(200, bx_import_update($shop, $m[1], json_body()));
        }
        if ($is('POST', "/imports/$id/confirm")) {
            bx_answer(200, bx_import_confirm($shop, $user, $m[1]), $shop['id']);
        }
        if ($is('POST', "/imports/$id/undo")) {
            bx_answer(200, bx_import_undo($shop, $user, $m[1]), $shop['id']);
        }
    }
    if ($is('GET', '/overview')) {
        [, $shop] = business_member();
        json_answer(200, bx_overview($shop, null, bx_query_games($_GET)));
    }
    if ($is('GET', '/products')) {
        [, $shop] = business_member();
        json_answer(200, bx_products_list($shop, $_GET));
    }
    if ($is('PATCH', "/products/$id")) {
        [$user, $shop] = business_member();
        $body = json_body();
        $before = row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]) ?? throw new HttpError(404, 'Product not found.');
        if (array_key_exists('price', $body)) {
            bx_set_price($shop['id'], $m[1], bx_cents($body['price'], 'price'));
        }
        if (isset($body['category'])) {
            if (!isset(BX_CATEGORIES[$body['category']])) {
                throw new HttpError(422, 'Categoria sconosciuta.', ['field' => 'category']);
            }
            run('UPDATE biz_products SET category = ?, updated_at = ? WHERE id = ? AND shop_id = ?', [$body['category'], time(), $m[1], $shop['id']]);
        }
        if (array_key_exists('grader', $body)) {  // the slab: company, grade, certificate
            run('UPDATE biz_products SET grader = ?, grade = ?, cert = ?, updated_at = ? WHERE id = ? AND shop_id = ?', [
                trim((string) $body['grader']) === '' ? null : mb_strtoupper(mb_substr(trim((string) $body['grader']), 0, 20)),
                isset($body['grade']) && trim((string) $body['grade']) !== '' ? mb_substr(trim((string) $body['grade']), 0, 6) : null,
                isset($body['cert']) && trim((string) $body['cert']) !== '' ? mb_substr(trim((string) $body['cert']), 0, 30) : null,
                time(), $m[1], $shop['id']]);
        }
        if (array_key_exists('location', $body)) {
            run('UPDATE biz_products SET location = ?, updated_at = ? WHERE id = ? AND shop_id = ?', [mb_substr(trim((string) $body['location']), 0, 60) ?: null, time(), $m[1], $shop['id']]);
        }
        $product = row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]) ?? throw new HttpError(404, 'Product not found.');
        bx_product_changes($shop['id'], $before, $product, $user['id']);  // kept for restores (biz/archive.php)
        bx_answer(200, bx_product_out($product), $shop['id']);
    }
    if ($is('POST', "/products/$id/adjust")) {
        [$user, $shop] = business_member();
        $body = json_body();
        $qty = (int) ($body['qty'] ?? 0);
        $note = business_text($body, 'note', 200);
        [$move] = bx_move($shop['id'], $m[1], 'rettifica', $qty, ['note' => $note, 'user_id' => $user['id'], 'doc_type' => 'rettifica', 'channel' => 'banco',
            'idem' => (string) ($body['idem'] ?? bx_id())]);
        bx_answer(201, bx_move_out($move), $shop['id']);
    }
    if ($is('GET', "/products/$id/moves")) {
        [, $shop] = business_member();
        $product = row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]) ?? throw new HttpError(404, 'Product not found.');
        json_answer(200, ['product' => bx_products_with_costs([$product])[0], 'lots' => bx_lots_of($m[1]),
            'moves' => array_map(fn ($mv) => bx_move_out($mv, $product), rows('SELECT * FROM biz_moves WHERE product_id = ? ORDER BY created_at DESC LIMIT 200', [$m[1]])),
            'prices' => array_map(fn ($h) => ['price' => bx_eur($h['price_cents']), 'from' => (int) $h['valid_from']],
                rows('SELECT * FROM biz_price_history WHERE product_id = ? ORDER BY valid_from DESC LIMIT 50', [$m[1]]))]);
    }
    if ($is('PATCH', "/lots/$id")) {  // a lot's purchase cost: "3,50", "Gratis", or empty when not known
        [, $shop] = business_member(true);
        $body = json_body();
        json_answer(200, ['lots' => bx_set_lot_cost($shop['id'], $m[1], $body['cost'] ?? null)]);
    }
    if ($is('GET', '/purchases')) {
        [, $shop] = business_member();
        json_answer(200, ['purchases' => array_map(fn ($p) => ['id' => $p['id'], 'number' => $p['number'], 'session_id' => $p['session_id'],
            'seller_name' => $p['seller_name'], 'total' => bx_eur($p['total_cents']), 'at' => (int) $p['created_at']],
            rows('SELECT * FROM biz_purchases WHERE shop_id = ? ORDER BY created_at DESC LIMIT 200', [$shop['id']]))]);
    }
    if ($is('POST', "/sessions/$id/purchase")) {
        [$user, $shop] = business_member();
        $result = bx_purchase_from_session($shop, $user, $m[1], json_body());
        bx_answer(201, $result, $shop['id']);
    }

    // Sales and orders
    if ($is('GET', '/orders')) {
        [, $shop] = business_member();
        $where = ['shop_id = ?'];
        $params = [$shop['id']];
        if (in_array($_GET['status'] ?? '', BX_ORDER_STATUSES, true)) {
            $where[] = 'status = ?';
            $params[] = $_GET['status'];
        }
        if (($_GET['status'] ?? '') === 'da_spedire') {
            $where[] = "status = 'pagato' AND channel <> 'banco'";
        }
        if (in_array($_GET['channel'] ?? '', BX_CHANNELS, true)) {
            $where[] = 'channel = ?';
            $params[] = $_GET['channel'];
        }
        if (($q = trim((string) ($_GET['q'] ?? ''))) !== '') {
            $where[] = '(number ILIKE ? OR external_id ILIKE ? OR buyer_name ILIKE ? OR tracking_number ILIKE ?)';
            array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
        }
        $limit = bx_query_int('limit', 100, 1, 500);
        $counts = [];
        foreach (rows("SELECT status, COUNT(*) AS n FROM biz_orders WHERE shop_id = ? GROUP BY status", [$shop['id']]) as $c) {
            $counts[$c['status']] = (int) $c['n'];
        }
        $counts['da_spedire'] = (int) row("SELECT COUNT(*) AS n FROM biz_orders WHERE shop_id = ? AND status = 'pagato' AND channel <> 'banco'", [$shop['id']])['n'];
        json_answer(200, ['counts' => $counts, 'orders' => array_map('bx_order_out',
            rows('SELECT * FROM biz_orders WHERE ' . implode(' AND ', $where) . " ORDER BY placed_at DESC LIMIT $limit", $params))]);
    }
    if ($is('POST', '/orders')) {
        [$user, $shop] = business_member();
        $body = json_body();
        if (($body['channel'] ?? 'banco') !== 'banco') {
            $body['status'] ??= 'pagato';
        }
        $order = bx_record_order($shop, $user, $body);
        bx_answer(201, bx_order_out($order, true), $shop['id']);
    }
    if ($is('GET', "/orders/$id")) {
        [, $shop] = business_member();
        $order = row('SELECT * FROM biz_orders WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]) ?? throw new HttpError(404, 'Order not found.');
        $disputes = array_map('bx_dispute_out', rows('SELECT * FROM biz_disputes WHERE order_id = ? ORDER BY created_at DESC', [$m[1]]));
        json_answer(200, bx_order_out($order, true) + ['disputes' => $disputes]);
    }
    if ($is('POST', "/orders/$id/status")) {
        [$user, $shop] = business_member();
        $status = (string) (json_body()['status'] ?? '');
        if (!in_array($status, BX_ORDER_STATUSES, true) || $status === 'spedito' || $status === 'rimborsato') {
            throw new HttpError(422, 'Use /ship to ship and /refund to refund.', ['field' => 'status']);
        }
        $order = bx_set_order_status($shop['id'], $m[1], $status, $user['id']);
        bx_answer(200, bx_order_out($order, true), $shop['id']);
    }
    if ($is('POST', "/orders/$id/ship")) {
        [$user, $shop] = business_member();
        $body = json_body();
        $order = bx_ship_order($shop, $user, $m[1], (string) ($body['carrier'] ?? ''), (string) ($body['tracking_number'] ?? ''));
        bx_answer(200, bx_order_out($order, true), $shop['id']);
    }
    if ($is('POST', "/orders/$id/refund")) {
        [$user, $shop] = business_member(true);
        $body = json_body();
        bx_refund($shop['id'], $m[1], bx_cents($body['amount'] ?? null, 'amount'), business_text($body, 'reason', 120), null, !empty($body['restock']), $user['id']);
        bx_answer(200, bx_order_out(row('SELECT * FROM biz_orders WHERE id = ?', [$m[1]]), true), $shop['id']);
    }
    if ($is('GET', '/report')) {
        [, $shop] = business_member();
        $to = isset($_GET['to']) ? (int) strtotime((string) $_GET['to'] . ' 23:59:59') : time();
        $from = isset($_GET['from']) ? (int) strtotime((string) $_GET['from']) : strtotime('first day of this month 00:00');
        json_answer(200, bx_report($shop['id'], $from, $to) + ['aging' => bx_aging_stock($shop['id'], 60, 10)]);
    }

    // Channels
    if ($is('GET', '/channels')) {
        [, $shop] = business_member();
        $connected = [];
        foreach (rows('SELECT * FROM biz_channels WHERE shop_id = ?', [$shop['id']]) as $c) {
            $connected[$c['platform']] = bx_channel_out($c);
        }
        $list = [];
        foreach (bx_platform_info() as $platform => $info) {
            $config = in_array($info['connect'], ['oauth'], true) ? bx_oauth_config($platform) : null;
            $list[] = ['platform' => $platform] + $info + ['connected' => $connected[$platform] ?? null,
                'live_available' => $config === null || ($config['client_id'] !== '' && $config['client_secret'] !== '')];
        }
        json_answer(200, ['channels' => $list]);
    }
    if ($is('POST', '/channels/(ebay|cardmarket|cardtrader|instagram|facebook|discord|twitch|youtube)')) {
        [, $shop] = business_member(true);
        $body = json_body();
        if (($body['mode'] ?? '') !== 'simulazione') {
            bx_require($shop, in_array($m[1], ['ebay', 'cardmarket', 'cardtrader'], true) ? $m[1] : 'social_pubblica');
        }
        json_answer(201, bx_channel_out(bx_connect_simple($shop['id'], $m[1], $body)));
    }
    if ($is('GET', '/channels/(ebay|instagram|facebook|twitch|youtube)/connect')) {
        [, $shop] = business_member(true);
        bx_require($shop, $m[1] === 'ebay' ? 'ebay' : 'social_pubblica');
        json_answer(200, ['url' => bx_oauth_start($shop['id'], $m[1])]);
    }
    if ($is('DELETE', '/channels/(ebay|cardmarket|cardtrader|instagram|facebook|discord|twitch|youtube)')) {
        [, $shop] = business_member(true);
        run('DELETE FROM biz_channels WHERE shop_id = ? AND platform = ?', [$shop['id'], $m[1]]);
        json_answer(204);
    }
    if ($is('POST', '/channels/ebay/sync')) {
        [, $shop] = business_member();
        $channel = bx_channel($shop['id'], 'ebay') ?? throw new HttpError(409, 'Connect eBay first.');
        try {
            $orders = bx_ebay_sync_orders($shop, $channel);
            $disputes = bx_ebay_sync_disputes($shop, bx_channel($shop['id'], 'ebay'));
        } catch (BxPlatformError $e) {
            run('UPDATE biz_channels SET last_error = ? WHERE id = ?', [$e->getMessage(), $channel['id']]);
            throw new HttpError(502, 'eBay answered with an error: ' . $e->getMessage());
        }
        bx_answer(200, ['orders' => $orders, 'disputes' => $disputes], $shop['id']);
    }
    if (str_starts_with($p, '/channels/cardtrader/')) {
        $ct = function (bool $owner = false) {
            [$user, $shop] = business_member($owner);
            $channel = bx_channel($shop['id'], 'cardtrader') ?? throw new HttpError(409, 'Collega prima CardTrader.');
            return [$user, $shop, $channel];
        };
        $guard = function (array $channel, callable $fn) {
            try {
                return $fn();
            } catch (BxPlatformError $e) {
                run('UPDATE biz_channels SET last_error = ? WHERE id = ?', [$e->getMessage(), $channel['id']]);
                throw new HttpError(502, 'CardTrader ha risposto con un errore: ' . $e->getMessage());
            }
        };
        if ($is('POST', '/channels/cardtrader/sync')) {
            [, $shop, $channel] = $ct();
            bx_answer(200, ['orders' => $guard($channel, fn () => bx_ct_sync_orders($shop, $channel))], $shop['id']);
        }
        if ($is('POST', '/channels/cardtrader/publish')) {
            [, $shop, $channel] = $ct(true);
            $ids = json_body()['product_ids'] ?? null;
            bx_answer(200, $guard($channel, fn () => bx_ct_publish($shop, $channel, is_array($ids) ? $ids : null)), $shop['id']);
        }
        if ($is('POST', '/channels/cardtrader/import')) {
            [$user, $shop, $channel] = $ct(true);
            bx_answer(200, $guard($channel, fn () => bx_ct_import_stock($shop, $user, $channel)), $shop['id']);
        }
        if ($is('GET', '/channels/cardtrader/report')) {
            [, $shop] = $ct();
            $from = strtotime((string) ($_GET['from'] ?? date('Y-m-01'))) ?: strtotime(date('Y-m-01'));
            $to = strtotime((string) ($_GET['to'] ?? date('Y-m-d')) . ' +1 day') ?: time();
            json_answer(200, bx_ct_report($shop, $from, $to));
        }
    }
    if ($is('POST', '/channels/cardmarket/import')) {
        [$user, $shop] = business_member();
        $csv = (string) (json_body()['csv'] ?? '');
        if ($csv === '' || strlen($csv) > 2_000_000) {
            throw new HttpError(422, 'Send the CSV file (max 2 MB).', ['field' => 'csv']);
        }
        bx_answer(200, bx_cardmarket_import($shop, $user, $csv), $shop['id']);
    }
    if ($is('POST', '/tracking/hook')) {
        [, $shop] = business_member(true);
        json_answer(201, ['url' => bx_new_hook($shop['id'], 'tracking'),
            'format' => ['tracking_number' => 'string', 'status' => implode('|', BX_TRACKING_STATUSES), 'description' => 'string', 'at' => 'ISO 8601', 'location' => 'string']]);
    }
    if ($is('PUT', '/tracking/links')) {
        [, $shop] = business_member(true);
        $links = [];
        foreach ((array) json_body() as $carrier => $pattern) {
            if (is_string($pattern) && preg_match('~^https://[^\s]+\{n\}[^\s]*$~', $pattern) && strlen($pattern) < 300) {
                $links[strtolower(mb_substr((string) $carrier, 0, 40))] = $pattern;
            }
        }
        bx_set_setting($shop['id'], 'tracking_links', $links);
        json_answer(200, $links);
    }

    // The shop's management database
    if ($is('GET', '/connector')) {
        [, $shop] = business_member();
        json_answer(200, ['connectors' => array_map('bx_connector_out', rows('SELECT * FROM biz_connectors WHERE shop_id = ?', [$shop['id']])),
            'model' => array_map(fn ($e) => ['required' => $e['required'], 'fields' => array_keys($e['fields'])], bx_mapping_model())]);
    }
    if ($is('POST', '/connector')) {
        [, $shop] = business_member(true);
        bx_require($shop, 'gestionale');
        $body = json_body();
        $existing = isset($body['id']) ? row('SELECT * FROM biz_connectors WHERE id = ? AND shop_id = ?', [(string) $body['id'], $shop['id']]) : null;
        json_answer(201, bx_save_connector($shop['id'], $body, $existing));
    }
    if ($is('PUT', "/connector/$id/mapping")) {
        [, $shop] = business_member(true);
        bx_require($shop, 'gestionale');
        json_answer(200, bx_activate_connector($shop['id'], $m[1], (array) (json_body()['mapping'] ?? [])));
    }
    if ($is('POST', "/connector/$id/retry")) {
        [, $shop] = business_member(true);
        $count = bx_outbox_retry($shop['id'], $m[1]);
        bx_answer(200, ['requeued' => $count], $shop['id']);
    }
    if ($is('GET', "/connector/$id/reconcile")) {
        [, $shop] = business_member();
        $connector = row('SELECT * FROM biz_connectors WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]) ?? throw new HttpError(404, 'Connector not found.');
        try {
            json_answer(200, ['differences' => bx_reconcile($shop['id'], $connector)]);
        } catch (PDOException $e) {
            throw new HttpError(502, 'The gestionale did not answer: ' . bx_safe_error($e->getMessage()));
        }
    }
    if ($is('DELETE', "/connector/$id")) {
        [, $shop] = business_member(true);
        run('DELETE FROM biz_connectors WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]);
        json_answer(204);
    }

    // Social studio
    if ($is('GET', '/social/options')) {
        [, $shop] = business_member();
        json_answer(200, ['styles' => BX_STYLES, 'goals' => BX_GOALS, 'formats' => BX_SOCIAL_FORMATS,
            'connected' => array_column(rows('SELECT platform, mode FROM biz_channels WHERE shop_id = ?', [$shop['id']]), 'mode', 'platform'),
            'ai' => env('SOCIAL_AI_KEY') !== ''] );
    }
    if ($is('POST', '/social/posts')) {
        [$user, $shop] = business_member();
        json_answer(201, bx_social_create($shop, $user, json_body()));
    }
    if ($is('GET', '/social/posts')) {
        [, $shop] = business_member();
        $batch = (string) ($_GET['batch'] ?? '');
        $list = $batch !== ''
            ? rows('SELECT * FROM biz_social_posts WHERE shop_id = ? AND batch_id = ? ORDER BY platform', [$shop['id'], $batch])
            : rows('SELECT * FROM biz_social_posts WHERE shop_id = ? ORDER BY created_at DESC LIMIT 100', [$shop['id']]);
        json_answer(200, ['posts' => array_map('bx_post_out', $list)]);
    }
    if ($is('PATCH', "/social/posts/$id")) {
        [, $shop] = business_member();
        json_answer(200, bx_social_edit($shop, $m[1], json_body()));
    }
    if ($is('POST', "/social/posts/$id/publish")) {
        [$user, $shop] = business_member();
        $post = bx_post($shop['id'], $m[1]);
        $channel = bx_channel($shop['id'], $post['platform']);
        if ($channel === null || $channel['mode'] !== 'simulazione') {
            bx_require($shop, 'social_pubblica');
        }
        json_answer(200, bx_social_publish($shop, $user, $m[1]));
    }
    if ($is('POST', '/social/refresh')) {
        [, $shop] = business_member();
        json_answer(200, ['updated' => bx_social_refresh($shop['id'], true)]);
    }
    if ($is('GET', '/social/report')) {
        [, $shop] = business_member();
        json_answer(200, bx_social_report($shop['id'], bx_query_int('days', 30, 1, 365)));
    }
    if ($is('GET', '/social/plan')) {
        [, $shop] = business_member();
        bx_require($shop, 'piano_comunicazione');
        json_answer(200, bx_social_plan($shop['id']));
    }

    // Help
    if ($is('GET', '/help/kinds')) {
        $user = current_user();
        if (business_membership($user) === null || ($user['area'] ?? null) !== AREA_WORK) {  // no shop, or the personal area: only reports about the app
            json_answer(200, ['member' => false, 'disputes' => (object) [], 'tickets' => BX_REPORT_CATEGORIES, 'outcomes' => []]);
        }
        json_answer(200, ['member' => true, 'disputes' => bx_dispute_kinds(), 'tickets' => BX_TICKET_CATEGORIES, 'outcomes' => BX_DISPUTE_OUTCOMES]);
    }
    if ($is('POST', '/support')) {  // any signed-in user; a shop member's report becomes a shop ticket
        $user = current_user();
        $membership = ($user['area'] ?? null) === AREA_WORK ? business_membership($user) : null;  // a shop ticket only from Lavoro
        if ($membership !== null) {
            json_answer(201, bx_open_ticket($membership, $user, json_body()));
        }
        json_answer(201, bx_open_report($user, json_body()));
    }
    if ($is('GET', '/tickets')) {
        [, $shop] = business_member();
        json_answer(200, ['tickets' => array_map('bx_ticket_out', rows('SELECT * FROM biz_tickets WHERE shop_id = ? ORDER BY created_at DESC LIMIT 100', [$shop['id']]))]);
    }
    if ($is('POST', '/tickets')) {
        [$user, $shop] = business_member();
        json_answer(201, bx_open_ticket($shop, $user, json_body()));
    }
    if ($is('GET', '/disputes')) {
        [, $shop] = business_member();
        $status = (string) ($_GET['status'] ?? '');
        $list = $status === 'aperte'
            ? rows("SELECT * FROM biz_disputes WHERE shop_id = ? AND status NOT IN ('risolta', 'chiusa') ORDER BY due_at NULLS LAST", [$shop['id']])
            : rows('SELECT * FROM biz_disputes WHERE shop_id = ? ORDER BY created_at DESC LIMIT 200', [$shop['id']]);
        json_answer(200, ['disputes' => array_map('bx_dispute_out', $list)]);
    }
    if ($is('POST', '/disputes')) {
        [$user, $shop] = business_member();
        bx_answer(201, bx_open_dispute($shop, $user, json_body()), $shop['id']);
    }
    if ($is('GET', "/disputes/$id")) {
        [, $shop] = business_member();
        $d = row('SELECT * FROM biz_disputes WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]) ?? throw new HttpError(404, 'Dispute not found.');
        json_answer(200, bx_dispute_out($d, true));
    }
    if ($is('POST', "/disputes/$id/action")) {
        [$user, $shop] = business_member();
        $body = json_body();
        if (($body['action'] ?? '') === 'risolvi' && in_array($body['outcome'] ?? '', ['rimborso_totale', 'rimborso_parziale', 'reso'], true)) {
            business_member(true);  // money goes back: the owner decides
        }
        bx_answer(200, bx_dispute_action($shop, $user, $m[1], $body), $shop['id']);
    }
    return false;
}

/**
 * The shop's products, filtered as the inventory asks: text, category,
 * grader, value band, in stock, aging, game, days in (from, to) and order;
 * with the totals of the game chosen (or of every game).
 */
function bx_products_list(array $shop, array $get): array
{
    $where = ['shop_id = ?'];
    $params = [$shop['id']];
    if (($q = trim((string) ($get['q'] ?? ''))) !== '') {
        $where[] = "(name ILIKE ? OR sku ILIKE ? OR set_code ILIKE ? OR number ILIKE ? OR cert ILIKE ? OR (set_code || ' ' || number) ILIKE ?)";
        array_push($params, "%$q%", "%$q%", "%$q%", "$q%", "%$q%", "%$q%");
    }
    if (isset($get['category']) && isset(BX_CATEGORIES[(string) $get['category']])) {
        $where[] = 'category = ?';
        $params[] = (string) $get['category'];
    }
    if (($graders = array_values(array_filter(explode(',', (string) ($get['grader'] ?? ''))))) !== []) {
        $where[] = 'grader IN (' . implode(',', array_fill(0, count($graders), '?')) . ')';
        array_push($params, ...array_map(fn ($g) => mb_strtoupper(mb_substr($g, 0, 20)), array_slice($graders, 0, 30)));
    }
    if (isset($get['min']) && is_numeric($get['min'])) {  // value band, on the sale price
        $where[] = 'price_cents >= ?';
        $params[] = (int) round((float) $get['min'] * 100);
    }
    if (isset($get['max']) && is_numeric($get['max'])) {
        $where[] = 'price_cents < ?';
        $params[] = (int) round((float) $get['max'] * 100);
    }
    if (($get['stock'] ?? '') === '1') {
        $where[] = 'qty_on_hand > 0';
    }
    // The games, and the days the copies came in (Italian dates, both ends included).
    $games = bx_query_games($get);
    if ($games !== null) {
        $where[] = 'game IN (' . implode(',', array_fill(0, count($games), '?')) . ')';
        array_push($params, ...$games);
    }
    foreach (['from' => '>=', 'to' => '<'] as $key => $op) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($get[$key] ?? '')) === 1) {
            $day = new DateTimeImmutable($get[$key], new DateTimeZone('Europe/Rome'));
            $where[] = "COALESCE(first_in_at, created_at) $op ?";
            $params[] = ($key === 'to' ? $day->modify('+1 day') : $day)->getTimestamp();
        }
    }
    if (isset($get['aging'])) {
        $where[] = 'qty_on_hand > 0 AND first_in_at < ?';
        $params[] = time() - bx_query_int('aging', 60, 1, 3650, $get) * 86400;
    }
    $limit = bx_query_int('limit', 100, 1, 500, $get);
    $offset = bx_query_int('offset', 0, 0, 1_000_000, $get);
    $sql = 'FROM biz_products WHERE ' . implode(' AND ', $where);
    $total = (int) row("SELECT COUNT(*) AS n $sql", $params)['n'];
    $order = match ($get['sort'] ?? '') {
        'name' => 'name, set_code, number',
        'newest' => 'COALESCE(first_in_at, created_at) DESC',
        'oldest' => 'COALESCE(first_in_at, created_at)',
        default => 'updated_at DESC',
    };
    $list = rows("SELECT * $sql ORDER BY $order, id LIMIT $limit OFFSET $offset", $params);
    // The totals above the list: of the games chosen, or of every game; with
    // two games or more, also game by game (by_game).
    $gameOnly = $games === null ? '' : ' AND game IN (' . bx_games_sql($games) . ')';
    $value = row("SELECT (SELECT COALESCE(SUM(l.qty_left * COALESCE(l.unit_cost_cents, 0)), 0) FROM biz_lots l JOIN biz_products lp ON lp.id = l.product_id
                          WHERE l.shop_id = ?" . str_replace('game', 'lp.game', $gameOnly) . ") AS c,
                         COALESCE(SUM(qty_on_hand * COALESCE(price_cents, 0)), 0) AS p, COALESCE(SUM(qty_on_hand), 0) AS n
                  FROM biz_products WHERE shop_id = ?$gameOnly", [$shop['id'], $shop['id']]);
    $stockGames = bx_stock_games($shop['id']);
    $byGame = array_map(fn ($n) => ['cards' => $n['cards'], 'value_at_cost' => $n['value_at_cost'], 'value_at_price' => $n['value_at_price']],
        bx_overview_by_game($shop['id'], time(), $games ?? array_keys($stockGames)));
    $categories = [];
    foreach (rows("SELECT category, COUNT(*) FILTER (WHERE qty_on_hand > 0) AS n FROM biz_products WHERE shop_id = ?$gameOnly GROUP BY category", [$shop['id']]) as $c) {
        $categories[$c['category']] = (int) $c['n'];
    }
    return ['total' => $total, 'products' => bx_products_with_costs($list),
        'stock' => ['cards' => (int) $value['n'], 'value_at_cost' => bx_eur($value['c']), 'value_at_price' => bx_eur($value['p'])],
        'categories' => $categories,
        'games' => $stockGames,
        'by_game' => $byGame,
        'graders' => array_column(rows("SELECT grader, COUNT(*) AS n FROM biz_products WHERE shop_id = ?$gameOnly AND grader IS NOT NULL AND qty_on_hand > 0
                                        GROUP BY grader ORDER BY COUNT(*) DESC", [$shop['id']]), 'n', 'grader')];
}
