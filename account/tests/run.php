<?php
// Tests of Cardoscope Business (stock, sales, channels, gestionale, social, Help).
// They need two PostgreSQL databases: Cardoscope's (with db/schema.sql and the
// account tables) and a shop's management database (docs/business/gestionale-esempio.sql).
//
//   TEST_DB_DSN='pgsql:host=localhost;dbname=cs_test' TEST_DB_USER=pokescan TEST_DB_PASSWORD=test \
//   TEST_GESTIONALE='localhost:5432/gestionale_demo' php account/tests/run.php
declare(strict_types=1);

putenv('DB_DSN=' . (getenv('TEST_DB_DSN') ?: 'pgsql:host=localhost;dbname=cs_test'));
putenv('DB_USER=' . (getenv('TEST_DB_USER') ?: 'pokescan'));
putenv('DB_PASSWORD=' . (getenv('TEST_DB_PASSWORD') ?: 'test'));
putenv('BUSINESS_SECRET_KEY=' . base64_encode(str_repeat("\x07", 32)));
putenv('BUSINESS_CONNECTOR_ALLOW_PRIVATE=1');
putenv('SITE_URL=https://app.esempio.test');
putenv('EBAY_DELETION_TOKEN=token-di-verifica-ebay-lungo-almeno-trentadue');

require __DIR__ . '/../src/lib.php';
require __DIR__ . '/../src/business.php';

// ---------------------------------------------------------------- harness
$passed = 0;
$failed = [];
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "  ok  $name\n";
    } catch (Throwable $e) {
        $failed[] = $name;
        echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}
function eq(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("$what: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function ok(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException("not true: $what");
    }
}
function fails(int $status, callable $fn, string $what = ''): HttpError
{
    try {
        $fn();
    } catch (HttpError $e) {
        eq($status, $e->status, "status of $what ({$e->getMessage()})");
        return $e;
    }
    throw new RuntimeException("expected HTTP $status: $what");
}

// ---------------------------------------------------------------- fixtures
foreach (['biz_shops', 'acct_users'] as $t) {
    db()->exec("DELETE FROM $t WHERE id LIKE 'test%'");
}
db()->exec("DELETE FROM card_translations WHERE card_id LIKE 'tst-%'");
db()->exec("DELETE FROM cards WHERE card_id LIKE 'tst-%'");
db()->exec("DELETE FROM set_translations WHERE set_id = 'tst'");
db()->exec("DELETE FROM sets WHERE set_id = 'tst'");
db()->exec("INSERT INTO sets (set_id, abbreviation, game) VALUES ('tst', 'OBF', 'pokemon')");
db()->exec("INSERT INTO set_translations (set_id, lang, name) VALUES ('tst', 'en', 'Obsidian Flames')");
$cards = [['tst-125', '125', 'Charizard ex'], ['tst-057', '057', 'Pikachu ex'], ['tst-086', '086', 'Gardevoir ex'], ['tst-013', '013', 'Sprigatito']];
foreach ($cards as [$id, $n, $name]) {
    run("INSERT INTO cards (card_id, set_id, local_number, game) VALUES (?, 'tst', ?, 'pokemon')", [$id, $n]);
    run("INSERT INTO card_translations (card_id, lang, name) VALUES (?, 'en', ?)", [$id, $name]);
}

function make_shop(string $suffix, string $plan = 'pro'): array
{
    $userId = 'test' . $suffix . str_repeat('0', 28 - strlen($suffix));
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$userId, "$suffix@esempio.test", 'it', time()]);
    $shopId = 'test' . substr(bin2hex(random_bytes(10)), 0, 20);
    run('INSERT INTO biz_shops (id, name, plan, created_at) VALUES (?, ?, ?, ?)', [$shopId, 'La Tana del Drago', $plan, time()]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$shopId, $userId, 'owner', time()]);
    return [row('SELECT * FROM biz_shops WHERE id = ?', [$shopId]), row('SELECT * FROM acct_users WHERE id = ?', [$userId])];
}

/** A closed scanning session with cards: Charizard x1 (40 €), Pikachu x2 (8 €), Sprigatito x6 (0,50 €). */
function make_session(array $shop, array $user): string
{
    $id = bx_id();
    run('INSERT INTO biz_sessions (id, shop_id, name, game, created_by, created_at, closed_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], 'Collezione Rossi', 'pokemon', $user['id'], time() - 100, time() - 10]);
    foreach ([['tst-125', 1, 4000, 'excellent'], ['tst-057', 2, 800, 'near_mint'], ['tst-013', 6, 50, 'near_mint']] as $i => [$card, $qty, $price, $cond]) {
        run('INSERT INTO biz_items (id, session_id, card_id, variant, lang, card_condition, quantity, price_cents, scanned_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [bx_id(), $id, $card, 'normal', 'it', $cond, $qty, $price, $user['id'], time() - 50 + $i]);
    }
    return $id;
}

function sim(): BxSim
{
    $GLOBALS['bx_sim'] = bx_sim_defaults(new BxSim());
    return $GLOBALS['bx_sim'];
}

echo "Cardoscope Business\n";

// ---------------------------------------------------------------- pure functions
test('allocate: parts add up to the cent and follow the weights', function () {
    $parts = bx_allocate(6000, [4000, 1600, 300]);
    eq(6000, array_sum($parts), 'sum');
    eq([4068, 1627, 305], $parts, 'parts');
    eq([334, 333, 333], bx_allocate(1000, [0, 0, 0]), 'equal split without weights');
});
test('partita IVA check digit', function () {
    ok(bx_valid_partita_iva('01234567897'), 'valid');
    ok(bx_valid_partita_iva('IT 01234567897'), 'with prefix');
    ok(!bx_valid_partita_iva('01234567890'), 'wrong digit');
});
test('SKU is readable and stable', function () {
    eq('POKEMON-OBF-125-IT-EX-N', bx_sku(['game' => 'pokemon', 'set_code' => 'OBF', 'number' => '125/197', 'lang' => 'it', 'card_condition' => 'excellent', 'variant' => 'normal']), 'sku');
});
test('invented numbers are caught, known ones pass', function () {
    $facts = ['products' => [['name' => 'Charizard ex', 'set' => 'OBF', 'number' => '125', 'price' => 45.0]], 'event' => ['date' => '14/12']];
    eq([], bx_invented_numbers('Charizard ex OBF 125 a 45,00 € il 14/12', $facts), 'known');
    eq(['39', '50'], bx_invented_numbers('Solo 39 euro, -50%!', $facts), 'invented');
});

// ---------------------------------------------------------------- stock and purchases
[$shop, $user] = make_shop('owner1');
$sessionId = make_session($shop, $user);

test('purchase: session becomes stock, cost spread by value, numbered document', function () use ($shop, $user, $sessionId) {
    $result = bx_purchase_from_session($shop, $user, $sessionId, ['total' => 60, 'seller_name' => 'Mario Rossi', 'seller_document' => 'CI AB1234567']);
    eq('A-' . date('Y') . '-000001', $result['number'], 'number');
    $charizard = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-125'", [$shop['id']]);
    eq(1, (int) $charizard['qty_on_hand'], 'charizard qty');
    eq(4068, (int) $charizard['cost_cents'], 'charizard cost');
    eq('POKEMON-OBF-125-IT-EX-N', $charizard['sku'], 'sku from catalog');
    eq('Charizard ex', $charizard['name'], 'name from catalog');
    $total = row('SELECT SUM(qty * unit_cost_cents) AS s FROM biz_moves WHERE shop_id = ?', [$shop['id']])['s'];
    eq(6000, (int) $total, 'ledger total equals the price paid');
    $private = row('SELECT seller_private FROM biz_purchases WHERE id = ?', [$result['id']])['seller_private'];
    ok(str_starts_with($private, 'v1:') && bx_decrypt($private) === 'CI AB1234567', 'seller document encrypted');
    fails(409, fn () => bx_purchase_from_session($shop, $user, $sessionId, ['total' => 60, 'seller_name' => 'Mario Rossi']), 'loading twice');
});

test('moves: every lot keeps its own cost (no average), FIFO out, idempotent key, no negative stock', function () use ($shop, $user) {
    $p = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-057'", [$shop['id']]);
    $cents = fn (array $lots) => array_map(fn ($l) => [$l['qty_left'], $l['cost'] === null ? null : (int) round($l['cost'] * 100)], $lots);
    $before = $cents(bx_lots_of($p['id']));  // the purchase: 2 copies, the cents that don't divide on one of them
    eq(2, array_sum(array_column($before, 0)), 'two copies from the purchase');
    [$m1, $new1] = bx_move($shop['id'], $p['id'], 'carico_acquisto', 2, ['unit_cost_cents' => 700, 'idem' => 'k1']);
    [$m2, $new2] = bx_move($shop['id'], $p['id'], 'carico_acquisto', 2, ['unit_cost_cents' => 700, 'idem' => 'k1']);
    ok($new1 && !$new2 && $m1['id'] === $m2['id'], 'same key, one move');
    $after = row('SELECT * FROM biz_products WHERE id = ?', [$p['id']]);
    eq(4, (int) $after['qty_on_hand'], 'qty');
    eq([...$before, [2, 700]], $cents(bx_lots_of($p['id'])), 'the new lot keeps its own cost');
    eq($before[0][1], (int) $after['cost_cents'], 'shown cost: the next copy out, never an average');
    [$out] = bx_move($shop['id'], $p['id'], 'rettifica', -3, []);
    $oldest = array_sum(array_map(fn ($l) => $l[0] * $l[1], $before));
    eq([$oldest + 700, 0], bx_move_cost($out['id']), 'out: the oldest copies first, then one of the new');
    eq([[1, 700]], $cents(bx_lots_of($p['id'])), 'what is left');
    fails(409, fn () => bx_move($shop['id'], $p['id'], 'rettifica', -99, []), 'negative stock');
    bx_move($shop['id'], $p['id'], 'carico_acquisto', 3, ['unit_cost_cents' => 700, 'idem' => 'k2']);  // back to 4 copies for the next tests
});

test('lots: a gift costs 0, an unknown cost stays empty; the cost can be set later', function () use ($shop) {
    $p = bx_product_for($shop['id'], ['card_id' => 'tst-086', 'set_code' => 'OBF', 'number' => '086', 'name' => 'Gardevoir ex']);
    bx_move($shop['id'], $p['id'], 'carico_iniziale', 3, ['lots' => [[1, 5, 'Raccoglitore 1', null], [1, 300, 'Vetrina', null], [1, null, null, null]]]);
    $lots = bx_lots_of($p['id']);
    eq([0.05, 3.0, null], array_column($lots, 'cost'), '0,05 € and 3 € kept apart, one unknown');
    eq([0, 0, 350, null], [bx_lot_cost_from_text('Gratis'), bx_lot_cost_from_text('0'), bx_lot_cost_from_text('3,50'), bx_lot_cost_from_text('')], 'what the shop types');
    $lots = bx_set_lot_cost($shop['id'], $lots[2]['id'], 'regalata');
    eq(0.0, $lots[2]['cost'], 'a gift: 0, not unknown');
    fails(422, fn () => bx_set_lot_cost($shop['id'], $lots[0]['id'], 'boh'), 'not a cost');
});

test('lots: a sale costs what its copies cost; a return gives the same lots back', function () use ($shop, $user) {
    $p = bx_product_for($shop['id'], ['card_id' => 'tst-013', 'set_code' => 'OBF', 'number' => '013', 'name' => 'Sprigatito', 'lang' => 'en']);
    bx_move($shop['id'], $p['id'], 'carico_iniziale', 2, ['lots' => [[1, 5, null, null], [1, 300, null, null]]]);
    $order = bx_record_order($shop, $user, ['channel' => 'ebay', 'external_id' => 'LOT-1', 'status' => 'pagato', 'placed_at' => time() - 7200, 'lines' => [['sku' => $p['sku'], 'qty' => 1, 'unit_price' => 3.5]]]);
    $line = row('SELECT * FROM biz_order_lines WHERE order_id = ?', [$order['id']]);
    eq(5, (int) $line['cost_total_cents'], 'the 0,05 € copy left first: margin 3,45 €, not 3,50 - 1,525 average');
    bx_refund($shop['id'], $order['id'], 350, 'reso', null, true, $user['id']);
    eq([0.05, 3.0], array_column(bx_lots_of($p['id']), 'cost'), 'back with its own cost');
});

test('lowest price of the last 30 days (Omnibus)', function () use ($shop) {
    $p = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-125'", [$shop['id']]);
    run('DELETE FROM biz_price_history WHERE product_id = ?', [$p['id']]);
    $now = time();
    run('INSERT INTO biz_price_history (product_id, price_cents, valid_from) VALUES (?, 5000, ?), (?, 4000, ?), (?, 4500, ?)',
        [$p['id'], $now - 40 * 86400, $p['id'], $now - 20 * 86400, $p['id'], $now - 5 * 86400]);
    $low = bx_lowest_price($p['id'], $now);
    eq(4000, $low['lowest_cents'], 'lowest');
    eq(30, $low['days_known'], 'days');
    run('DELETE FROM biz_price_history WHERE product_id = ?', [$p['id']]);
    run('INSERT INTO biz_price_history (product_id, price_cents, valid_from) VALUES (?, 4500, ?)', [$p['id'], $now - 10 * 86400]);
    eq(['lowest_cents' => 4500, 'days_known' => 10], bx_lowest_price($p['id'], $now), 'short history');
    run('UPDATE biz_products SET price_cents = 4500 WHERE id = ?', [$p['id']]);
});

// ---------------------------------------------------------------- sales
test('counter sale: stock checked, sold, delivered at once; report margin', function () use ($shop, $user) {
    $pika = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-057'", [$shop['id']]);
    fails(409, fn () => bx_record_order($shop, $user, ['channel' => 'banco', 'lines' => [['sku' => $pika['sku'], 'qty' => 50, 'unit_price' => 9]]]), 'not enough');
    $order = bx_record_order($shop, $user, ['channel' => 'banco', 'lines' => [['sku' => $pika['sku'], 'qty' => 2, 'unit_price' => 9.5]]]);
    eq('consegnato', $order['status'], 'status');
    eq(2, (int) row('SELECT qty_on_hand FROM biz_products WHERE id = ?', [$pika['id']])['qty_on_hand'], 'stock left');
    $report = bx_report($shop['id'], time() - 3600, time() + 60);
    eq(19.0, $report['totals']['revenue'], 'revenue');
    ok($report['totals']['margin'] > 0, 'margin positive');
});

test('eBay: orders in (fees from eBay), oversold flagged, idempotent, paid later', function () use ($shop) {
    $channel = bx_save_channel($shop['id'], 'ebay', 'simulazione', ['token' => 'sim'], ['marketplace' => 'EBAY_IT', 'sync_qty' => true]);
    $charizard = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-125'", [$shop['id']]);
    $orders = [
        ['orderId' => '12-34567-89012', 'creationDate' => gmdate('Y-m-d\TH:i:s.000\Z'), 'orderPaymentStatus' => 'PAID', 'buyer' => ['username' => 'collezionista_bg'],
         'pricingSummary' => ['deliveryCost' => ['value' => '2.50']], 'totalMarketplaceFee' => ['value' => '6.12'],
         'fulfillmentStartInstructions' => [['shippingStep' => ['shipTo' => ['contactAddress' => ['countryCode' => 'IT']]]]],
         'lineItems' => [['lineItemId' => '10001', 'sku' => $charizard['sku'], 'title' => 'Charizard ex 125/197', 'quantity' => 1, 'lineItemCost' => ['value' => '48.00']]]],
        ['orderId' => '12-99999-00001', 'creationDate' => gmdate('Y-m-d\TH:i:s.000\Z'), 'orderPaymentStatus' => 'PENDING', 'buyer' => ['username' => 'altro'],
         'lineItems' => [['lineItemId' => '10002', 'sku' => 'NON-IN-MAGAZZINO', 'title' => 'Mew ex', 'quantity' => 1, 'lineItemCost' => ['value' => '5.00']]]],
    ];
    $sim = sim();
    $sim->on('GET', '~sell/fulfillment/v1/order\?~', function () use (&$orders) { return [200, ['total' => count($orders), 'orders' => $orders]]; });
    eq(['new' => 2, 'paid' => 1], bx_ebay_sync_orders($shop, $channel), 'first sync');
    eq(['new' => 0, 'paid' => 0], bx_ebay_sync_orders($shop, $channel), 'second sync changes nothing');
    $o = row("SELECT * FROM biz_orders WHERE external_id = '12-34567-89012'");
    eq(['pagato', 612, 250, 4800], [$o['status'], (int) $o['fees_cents'], (int) $o['shipping_cents'], (int) $o['goods_cents']], 'eBay order');
    eq(0, (int) row('SELECT qty_on_hand FROM biz_products WHERE id = ?', [$charizard['id']])['qty_on_hand'], 'charizard sold');
    eq(1, (int) row("SELECT oversold FROM biz_orders WHERE external_id = '12-99999-00001'")['oversold'], 'unknown sku flagged');
    $orders[1]['orderPaymentStatus'] = 'PAID';
    eq(['new' => 0, 'paid' => 1], bx_ebay_sync_orders($shop, $channel), 'paid later');
    eq(1, bx_run_channel_jobs() > 0 ? 1 : 0, 'quantities pushed to eBay');
    $push = array_values(array_filter($sim->calls, fn ($c) => str_contains($c['url'], 'bulk_update_price_quantity')));
    ok($push !== [] && str_contains($push[0]['body'], $charizard['sku']), 'charizard quantity sent');
});

test('shipping: tracking to eBay, tracking events, delivered closes the order', function () use ($shop, $user) {
    $o = row("SELECT * FROM biz_orders WHERE external_id = '12-34567-89012'");
    $sim = $GLOBALS['bx_sim'];
    $before = count($sim->calls);
    $shipped = bx_ship_order($shop, $user, $o['id'], 'poste', 'RR 1234 5678 9IT');
    eq('spedito', $shipped['status'], 'status');
    eq('https://t.17track.net/it#nums=RR123456789IT', $shipped['tracking_url'], 'link');
    $call = $sim->calls[$before];
    ok(str_contains($call['url'], '/order/12-34567-89012/shipping_fulfillment'), 'eBay called');
    eq(['lineItemId' => '10001', 'quantity' => 1], json_decode($call['body'], true)['lineItems'][0], 'line items to eBay');
    $hook = bx_new_hook($shop['id'], 'tracking');
    $token = substr($hook, strrpos($hook, '/') + 1);
    eq(2, bx_tracking_webhook($token, ['events' => [
        ['tracking_number' => 'RR123456789IT', 'status' => 'in_transito', 'description' => 'In lavorazione', 'at' => '2026-12-11T09:00:00+01:00'],
        ['tracking_number' => 'RR123456789IT', 'status' => 'consegnato', 'description' => 'Consegnato', 'at' => '2026-12-12T11:30:00+01:00'],
    ]]), 'events');
    eq('consegnato', row('SELECT status FROM biz_orders WHERE id = ?', [$o['id']])['status'], 'delivered');
    fails(401, fn () => bx_tracking_webhook('sbagliato-sbagliato-sbagliato', []), 'wrong token');
});

test('refunds and disputes: partial refund, restock on return, rules on withdrawal', function () use ($shop, $user) {
    $o = row("SELECT * FROM biz_orders WHERE external_id = '12-34567-89012'");
    $d = bx_open_dispute($shop, $user, ['kind' => 'condizione', 'order_id' => $o['id'], 'description' => 'Il cliente dice che è LP, non EX.']);
    eq('ebay', $d['channel'], 'channel from order');
    ok($d['guide']['platform_name'] !== null, 'eBay name of the case');
    $d = bx_dispute_action($shop, $user, $d['id'], ['action' => 'attesa_cliente', 'note' => 'Chieste foto']);
    eq('attesa_cliente', $d['status'], 'waiting');
    $d = bx_dispute_action($shop, $user, $d['id'], ['action' => 'risolvi', 'outcome' => 'rimborso_parziale', 'amount' => 8]);
    eq(['risolta', 8.0], [$d['status'], $d['amount']], 'partial refund');
    eq(800, (int) row('SELECT refunded_cents FROM biz_orders WHERE id = ?', [$o['id']])['refunded_cents'], 'refunded');
    fails(422, fn () => bx_refund($shop['id'], $o['id'], 99999, 'troppo', null, false, $user['id']), 'refund over paid');
    $banco = row("SELECT * FROM biz_orders WHERE shop_id = ? AND channel = 'banco' LIMIT 1", [$shop['id']]);
    fails(422, fn () => bx_open_dispute($shop, $user, ['kind' => 'reso_ripensamento', 'order_id' => $banco['id']]), 'withdrawal at the counter');
    $r = bx_open_dispute($shop, $user, ['kind' => 'non_conforme', 'order_id' => $banco['id']]);
    $pika = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-057'", [$shop['id']]);
    $before = (int) $pika['qty_on_hand'];
    bx_dispute_action($shop, $user, $r['id'], ['action' => 'risolvi', 'outcome' => 'reso', 'restock' => true]);
    eq($before + 2, (int) row('SELECT qty_on_hand FROM biz_products WHERE id = ?', [$pika['id']])['qty_on_hand'], 'cards back in stock');
    eq('rimborsato', row('SELECT status FROM biz_orders WHERE id = ?', [$banco['id']])['status'], 'fully refunded');
});

test('Cardmarket: orders from a CSV file, grouped by order, idempotent', function () use ($shop, $user) {
    $spr = row("SELECT sku FROM biz_products WHERE shop_id = ? AND card_id = 'tst-013'", [$shop['id']])['sku'];
    $csv = "OrderID;Username;Country;Comments;Product;Amount;Price;Commission;Shipping costs;Date of purchase\n"
        . "1200001;trainer_mi;IT;$spr;Sprigatito;2;0,60;0,06;1,15;2026-12-09\n"
        . "1200001;trainer_mi;IT;;Busta extra;1;1,00;0,05;1,15;2026-12-09\n"
        . "1200002;deck_de;DE;$spr;Sprigatito;1;0,60;0,03;1,90;2026-12-10\n";
    eq(['orders' => 2, 'new' => 2], bx_cardmarket_import($shop, $user, $csv), 'import');
    eq(['orders' => 2, 'new' => 0], bx_cardmarket_import($shop, $user, $csv), 'again');
    $o = row("SELECT * FROM biz_orders WHERE channel = 'cardmarket' AND external_id = '1200001'");
    eq([220, 11, 115, 1], [(int) $o['goods_cents'], (int) $o['fees_cents'], (int) $o['shipping_cents'], (int) $o['oversold']], 'grouped order');
});

// ---------------------------------------------------------------- the shop's database
$gest = getenv('TEST_GESTIONALE') ?: 'localhost:5432/gestionale_demo';
[$hostPort, $gestDb] = explode('/', $gest);
[$gestHost, $gestPort] = explode(':', $hostPort);
$gpdo = new PDO("pgsql:host=$gestHost;port=$gestPort;dbname=$gestDb", 'pokescan', 'test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$gpdo->exec("DELETE FROM righe_documento; DELETE FROM documenti; DELETE FROM movimenti_magazzino; DELETE FROM articoli WHERE codice LIKE 'POKEMON-%'");

[$shop2, $user2] = make_shop('owner2');
$connector = null;
test('gestionale: private addresses refused unless allowed', function () {
    putenv('BUSINESS_CONNECTOR_ALLOW_PRIVATE=0');
    fails(422, fn () => bx_resolve_public_host('127.0.0.1'), 'loopback');
    fails(422, fn () => bx_resolve_public_host('10.1.2.3'), 'private');
    fails(422, fn () => bx_resolve_public_host('db;drop'), 'bad name');
    putenv('BUSINESS_CONNECTOR_ALLOW_PRIVATE=1');
});
test('gestionale: connect, read structure, propose the mapping', function () use ($shop2, $gestHost, $gestPort, $gestDb, &$connector) {
    fails(422, fn () => bx_save_connector($shop2['id'], ['kind' => 'pgsql', 'host' => $gestHost, 'port' => $gestPort, 'dbname' => $gestDb, 'username' => 'pokescan', 'password' => 'sbagliata']), 'wrong password');
    $saved = bx_save_connector($shop2['id'], ['kind' => 'pgsql', 'host' => $gestHost, 'port' => $gestPort, 'dbname' => $gestDb, 'username' => 'pokescan', 'password' => 'test']);
    $p = $saved['proposal'];
    eq([], $p['missing'], 'nothing missing');
    eq('articoli', $p['mapping']['articoli']['table'], 'articles table');
    eq(['sku' => 'codice', 'descrizione' => 'descrizione', 'prezzo' => 'prezzo_vendita', 'costo' => 'costo_medio', 'giacenza' => 'giacenza', 'categoria' => 'categoria'],
        $p['mapping']['articoli']['columns'], 'articles columns');
    eq('movimenti_magazzino', $p['mapping']['movimenti']['table'], 'moves table');
    eq('rif_esterno', $p['mapping']['movimenti']['columns']['rif_esterno'], 'external ref');
    eq(['righe_documento', 'id'], [$p['mapping']['righe']['table'], $p['mapping']['righe']['link']], 'lines by document id');
    eq('lascia', $p['mapping']['articoli']['giacenza'], 'stock computed by their triggers');
    eq('impostata', $saved['connector']['password'], 'password not given back');
    ok(!str_contains(json_encode($saved), 'test"'), 'no password in the answer');
    fails(422, fn () => bx_activate_connector($shop2['id'], $saved['connector']['id'], ['articoli' => ['table' => 'articoli; drop table x', 'columns' => []]]), 'unknown table');
    $mapping = $p['mapping'];
    $mapping['causali']['carico_acquisto'] = 'CAR-ACQ';
    $connector = bx_activate_connector($shop2['id'], $saved['connector']['id'], $mapping);
    ok($connector['active'], 'active');
});
test('gestionale: purchase and sales written at once, in order, idempotent', function () use ($shop2, $user2, $gpdo, &$connector) {
    $sessionId = make_session($shop2, $user2);
    bx_purchase_from_session($shop2, $user2, $sessionId, ['total' => 60, 'seller_name' => 'Mario Rossi']);
    $sent = bx_deliver($shop2['id'], 10000);
    eq(0, $sent['failed'], 'no failures');
    ok($sent['sent'] >= 4, 'events sent: ' . $sent['sent']);
    $art = $gpdo->query("SELECT codice, giacenza, descrizione FROM articoli WHERE codice = 'POKEMON-OBF-057-IT-NM-N'")->fetch(PDO::FETCH_ASSOC);
    eq(2, (int) $art['giacenza'], 'their trigger computed the stock');
    ok(str_contains($art['descrizione'], 'Pikachu ex'), 'article description');
    eq('CAR-ACQ', $gpdo->query("SELECT causale FROM movimenti_magazzino LIMIT 1")->fetchColumn(), 'their reason code');
    $pika = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-057'", [$shop2['id']]);
    $order = bx_record_order($shop2, $user2, ['channel' => 'banco', 'lines' => [['product_id' => $pika['id'], 'qty' => 1, 'unit_price' => 9]]]);
    bx_deliver($shop2['id'], 10000);
    eq(1, (int) $gpdo->query("SELECT giacenza FROM articoli WHERE codice = 'POKEMON-OBF-057-IT-NM-N'")->fetchColumn(), 'sale reached their stock');
    $doc = $gpdo->query("SELECT * FROM documenti WHERE tipo = 'vendita'")->fetch(PDO::FETCH_ASSOC);
    eq([$order['number'], '9.00', 'banco', 'margine'], [$doc['numero'], $doc['totale'], $doc['canale'], $doc['regime_iva']], 'sale document');
    eq(1, (int) $gpdo->query("SELECT COUNT(*) FROM righe_documento WHERE documento_id = {$doc['id']}")->fetchColumn(), 'document line');
    $moves = (int) $gpdo->query('SELECT COUNT(*) FROM movimenti_magazzino')->fetchColumn();
    run("UPDATE biz_outbox SET status = 'pending', next_try_at = 0 WHERE shop_id = ?", [$shop2['id']]);  // as if the answers were lost
    bx_deliver($shop2['id'], 10000);
    eq($moves, (int) $gpdo->query('SELECT COUNT(*) FROM movimenti_magazzino')->fetchColumn(), 'retry writes nothing twice');
    eq([], bx_reconcile($shop2['id'], row('SELECT * FROM biz_connectors WHERE id = ?', [$connector['id']])), 'both sides agree');
    $out = bx_connector_out(row('SELECT * FROM biz_connectors WHERE id = ?', [$connector['id']]));
    ok($out['queue']['avg_latency_ms'] !== null && $out['queue']['avg_latency_ms'] < 5000, 'latency measured: ' . $out['queue']['avg_latency_ms'] . ' ms');
});
test('gestionale: database down -> queue waits in order, then catches up', function () use ($shop2, $user2, $gpdo, &$connector) {
    run('UPDATE biz_connectors SET port = 1 WHERE id = ?', [$connector['id']]);
    $spr = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-013'", [$shop2['id']]);
    bx_record_order($shop2, $user2, ['channel' => 'banco', 'lines' => [['product_id' => $spr['id'], 'qty' => 2, 'unit_price' => 0.6]]]);
    $r = bx_deliver($shop2['id'], 5000);
    eq(['sent' => 0, 'failed' => 1], $r, 'failure');
    $pending = rows("SELECT * FROM biz_outbox WHERE shop_id = ? AND status = 'pending' ORDER BY seq", [$shop2['id']]);
    ok(count($pending) >= 2 && (int) $pending[0]['next_try_at'] > time(), 'retry scheduled, the rest waits');
    ok(!str_contains((string) $pending[0]['last_error'], 'password=test'), 'no password in errors');
    run('UPDATE biz_connectors SET port = 5432 WHERE id = ?', [$connector['id']]);
    eq(0, bx_deliver($shop2['id'], 5000)['sent'], 'not before its time');
    $r = bx_deliver($shop2['id'], 10000, time() + 120);
    ok($r['sent'] >= 2 && $r['failed'] === 0, 'caught up');
    eq(4, (int) $gpdo->query("SELECT giacenza FROM articoli WHERE codice = 'POKEMON-OBF-013-IT-NM-N'")->fetchColumn(), 'their stock right');
});

// ---------------------------------------------------------------- social
test('rules: discount without history blocked; with history, previous price added', function () use ($shop) {
    $p = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-086'", [$shop['id']]) ?? bx_product_for($shop['id'], ['card_id' => 'tst-086', 'name' => 'Gardevoir ex', 'set_code' => 'OBF', 'number' => '086']);
    run('DELETE FROM biz_price_history WHERE product_id = ?', [$p['id']]);
    $facts = bx_social_facts($shop, ['goal' => 'offerta', 'product_ids' => [$p['id']], 'new_prices' => [$p['id'] => 3]]);
    $check = bx_check_compliance($facts, ['title' => 'Offerta', 'text' => 'Gardevoir a 3 € (-40%)', 'cta' => 'Vieni'], 'instagram', 'post');
    ok(!$check['ok'], 'blocked without history');
    run('INSERT INTO biz_price_history (product_id, price_cents, valid_from) VALUES (?, 500, ?)', [$p['id'], time() - 45 * 86400]);
    $facts = bx_social_facts($shop, ['goal' => 'offerta', 'product_ids' => [$p['id']], 'new_prices' => [$p['id'] => 3]]);
    $check = bx_check_compliance($facts, ['title' => 'Offerta', 'text' => 'Gardevoir a 3 € (-40%)', 'cta' => 'Vieni'], 'instagram', 'post');
    ok($check['ok'], 'ok with history');
    ok(str_contains($check['footnotes'][0], "prezzo più basso negli ultimi 30 giorni 5,00\u{00A0}€") && str_contains($check['footnotes'][0], '-40%'), 'footnote: ' . $check['footnotes'][0]);
    ok(!str_contains($check['text'], '%'), 'percent removed from the text');
    $facts = bx_social_facts($shop, ['goal' => 'offerta', 'product_ids' => [$p['id']], 'new_prices' => [$p['id'] => 6]]);
    ok(!bx_check_compliance($facts, ['title' => 'x', 'text' => 'y', 'cta' => 'z'], 'instagram', 'post')['ok'], 'higher price is not a discount');
});
test('rules: contests, lotteries, children, sponsored, personal data, platform limits', function () use ($shop) {
    $base = bx_social_facts($shop, ['goal' => 'ringraziamento']);
    $levels = fn (array $c) => array_column($c['issues'], 'level', 'rule');
    $c = bx_check_compliance($base, ['title' => 'Giveaway!', 'text' => 'Vinci un booster box', 'cta' => 'Partecipa'], 'instagram', 'post');
    eq('block', $levels($c)['concorso_senza_comunicazione'] ?? null, 'contest without the Ministry');
    $contest = bx_social_facts($shop, ['goal' => 'giveaway', 'contest' => ['prize' => 'Un booster box', 'starts' => '01/01/2027', 'ends' => '31/01/2027', 'prema_ref' => 'CO/1 n. 123', 'rules_url' => 'https://esempio.test/regolamento']]);
    $c = bx_check_compliance($contest, ['title' => 'Concorso', 'text' => 'In palio un booster box', 'cta' => 'Leggi'], 'instagram', 'post');
    ok($c['ok'] && str_contains(implode(' ', $c['footnotes']), 'Regolamento: https://esempio.test/regolamento'), 'contest with rules');
    ok(!bx_check_compliance($base, ['title' => 'Riffa di Natale', 'text' => 'Biglietti a 2 €', 'cta' => 'x'], 'discord', 'messaggio')['ok'], 'raffle');
    ok(!bx_check_compliance($base, ['title' => 'Novità', 'text' => 'Chiedi ai tuoi genitori di regalartela!', 'cta' => 'x'], 'instagram', 'post')['ok'], 'ask your parents');
    eq('warn', $levels(bx_check_compliance($base, ['title' => 'x', 'text' => 'Compralo subito!', 'cta' => 'x'], 'instagram', 'post'))['esortazione_diretta'] ?? null, 'buy now');
    $sponsored = bx_social_facts($shop, ['goal' => 'ringraziamento', 'sponsored' => true, 'sponsor' => 'Marchio']);
    ok(str_starts_with(bx_check_compliance($sponsored, ['title' => 'x', 'text' => 'Grazie', 'cta' => 'x'], 'instagram', 'post')['text'], '#adv'), '#adv added');
    ok(!bx_check_compliance($base, ['title' => 'x', 'text' => 'Scrivi a mario.rossi@email.it', 'cta' => 'x'], 'discord', 'messaggio')['ok'], 'email in text');
    eq('warn', $levels(bx_check_compliance($base, ['title' => 'x', 'text' => 'I prezzi più bassi della città', 'cta' => 'x'], 'facebook', 'post'))['affermazione_da_provare'] ?? null, 'claim');
    $long = bx_check_compliance($base, ['title' => 'x', 'text' => str_repeat('carte ', 150), 'cta' => 'x'], 'twitch', 'annuncio');
    ok(mb_strlen($long['text']) <= 500, 'Twitch 500 characters');
});
test('social: drafts per platform, story image, publish (simulation), metrics, report, plan', function () use ($shop, $user) {
    sim();
    foreach (['instagram', 'discord', 'twitch', 'youtube'] as $platform) {
        bx_connect_simple($shop['id'], $platform, ['mode' => 'simulazione']);
    }
    $ids = array_column(rows('SELECT id FROM biz_products WHERE shop_id = ? AND qty_on_hand > 0 LIMIT 3', [$shop['id']]), 'id');
    $made = bx_social_create($shop, $user, ['goal' => 'nuovi_arrivi', 'style' => 'energico', 'platforms' => ['instagram', 'discord', 'twitch', 'youtube'],
        'product_ids' => $ids, 'hashtags' => ['pokemontcg', 'gallarate'], 'kind' => ['instagram' => 'storia']]);
    eq('modello', $made['source'], 'templates without a model key');
    eq(4, count($made['posts']), 'one post per platform');
    $story = array_values(array_filter($made['posts'], fn ($p) => $p['platform'] === 'instagram'))[0];
    eq('storia', $story['kind'], 'story');
    $media = row('SELECT data FROM biz_media WHERE id = ?', [substr(basename($story['content']['image_url']), 0, 32)]);
    $size = getimagesizefromstring(base64_decode($media['data']));
    eq([1080, 1920], [$size[0], $size[1]], 'story image size');
    file_put_contents(sys_get_temp_dir() . '/cardoscope-storia.png', base64_decode($media['data']));
    $published = bx_social_publish($shop, $user, $story['id']);
    eq('pubblicato', $published['status'], 'published');
    $calls = $GLOBALS['bx_sim']->calls;
    ok(str_contains($calls[0]['body'], '"media_type":"STORIES"'), 'story container');
    $yt = array_values(array_filter($made['posts'], fn ($p) => $p['platform'] === 'youtube'))[0];
    eq('pubblicato', bx_social_publish($shop, $user, $yt['id'])['status'], 'YouTube in simulation');
    eq(1, bx_social_refresh($shop['id'], true) >= 1 ? 1 : 0, 'metrics fetched');
    $m = bx_post_out(bx_post($shop['id'], $story['id']))['metrics'];
    ok(isset($m['reach'], $m['views'], $m['interactions']) && $m['reach'] > 0, 'normalized metrics');
    $report = bx_social_report($shop['id']);
    ok(isset($report['by_platform']['instagram']['avg_reach']), 'report by platform');
    $plan = bx_social_plan($shop['id']);
    ok(count($plan['plan']) >= 2 && $plan['plan'][0]['reason'] !== '', 'plan with reasons');
    $blocked = bx_social_create($shop, $user, ['goal' => 'giveaway', 'style' => 'amichevole', 'platforms' => ['instagram'], 'contest' => ['prize' => 'Booster']]);
    fails(409, fn () => bx_social_publish($shop, $user, $blocked['posts'][0]['id']), 'blocked post not published');
});
test('social: a model draft that invents a price is thrown away', function () use ($shop) {
    putenv('SOCIAL_AI_KEY=chiave-di-prova');
    $GLOBALS['bx_live_transport'] = (new BxSim())->on('POST', '~chat/completions~', fn () => [200, ['choices' => [['message' => ['content' => json_encode(
        ['discord' => ['title' => 'Arrivi', 'text' => 'Charizard a soli 19 €!', 'cta' => 'Corri']])]]]]]);
    $ids = array_column(rows('SELECT id FROM biz_products WHERE shop_id = ? AND qty_on_hand > 0 LIMIT 1', [$shop['id']]), 'id');
    $draft = bx_social_draft(bx_social_facts($shop, ['goal' => 'nuovi_arrivi', 'product_ids' => $ids]), 'amichevole', ['discord']);
    eq('modello', $draft['source'], 'fell back to the template');
    $GLOBALS['bx_live_transport'] = (new BxSim())->on('POST', '~chat/completions~', fn () => [200, ['choices' => [['message' => ['content' => json_encode(
        ['discord' => ['title' => 'Arrivi', 'text' => 'Nuove carte in negozio, passate a vederle!', 'cta' => 'Ti aspettiamo']])]]]]]);
    eq('ia', bx_social_draft(bx_social_facts($shop, ['goal' => 'nuovi_arrivi', 'product_ids' => $ids]), 'amichevole', ['discord'])['source'], 'model draft kept');
    putenv('SOCIAL_AI_KEY=');
    unset($GLOBALS['bx_live_transport']);
});

// ---------------------------------------------------------------- Help and platforms' duties
test('tickets: numbered, sent to support', function () use ($shop, $user) {
    $t = bx_open_ticket($shop, $user, ['category' => 'scansione', 'subject' => 'Carta letta male', 'body' => 'Il codice OBF 125 diventa 126.', 'context' => ['screen' => 'quick-scan', 'secret' => 'x']]);
    eq('T-' . date('Y') . '-000001', $t['number'], 'number');
    eq(['screen' => 'quick-scan'], $t['context'], 'only known context');
});
test('eBay account deletion: challenge answer and data removed', function () use ($shop) {
    eq(hash('sha256', 'abc' . 'token-di-verifica-ebay-lungo-almeno-trentadue' . 'https://app.esempio.test/account/business/hooks/ebay-deletion'),
        bx_ebay_deletion_challenge('abc'), 'challenge');
    eq(1, bx_ebay_deletion(['notification' => ['data' => ['username' => 'collezionista_bg']]]), 'buyer name removed');
});
test('market prices: trend and low per variant, latest guide row, other games, delisted', function () use ($shop, $user) {
    db()->exec("DELETE FROM cardmarket_prices WHERE id_product BETWEEN 990001 AND 990009");
    db()->exec("DELETE FROM game_prices WHERE id_product BETWEEN 990001 AND 990009");
    db()->exec("DELETE FROM cards WHERE card_id LIKE 'tst-mk%'");
    $add = [['tst-mk1', 990001, 'pokemon'], ['tst-mk2', 990002, 'pokemon'], ['tst-mk3', 990003, 'pokemon'], ['tst-mk4', 990004, 'magic']];
    foreach ($add as [$id, $product, $game]) {
        run("INSERT INTO cards (card_id, set_id, local_number, game, cardmarket_id) VALUES (?, 'tst', ?, ?, ?)", [$id, 'M' . $product, $game, $product]);
    }
    // an old row and a newer one: the newer wins
    run("INSERT INTO cardmarket_prices (id_product, snapshot_date, trend, low, trend_holo, low_holo) VALUES (990001, '2026-12-01', 40.00, 30.00, 60.00, 50.00)");
    run("INSERT INTO cardmarket_prices (id_product, snapshot_date, trend, low, trend_holo, low_holo) VALUES (990001, '2026-12-10', 46.00, 38.50, 61.20, 52.00)");
    run("INSERT INTO cardmarket_prices (id_product, snapshot_date, trend_holo, low_holo) VALUES (990002, '2026-12-10', 12.30, 9.99)");  // holo only
    run("INSERT INTO cardmarket_prices (id_product, snapshot_date, trend, low, listed) VALUES (990003, '2026-12-10', 5.00, 4.00, false)");  // no longer listed
    run("INSERT INTO game_prices (game, id_product, snapshot_date, trend, low) VALUES ('magic', 990004, '2026-12-10', 3.20, 2.75)");
    eq(['trend' => 4600, 'low' => 3850], business_market_price('tst-mk1', 'normal'), 'normal');
    eq(['trend' => 6120, 'low' => 5200], business_market_price('tst-mk1', 'reverse'), 'reverse');
    eq(['trend' => 1230, 'low' => 999], business_market_price('tst-mk2', 'normal'), 'holo only');
    eq(['trend' => null, 'low' => null], business_market_price('tst-mk3', 'normal'), 'delisted');
    eq(['trend' => 320, 'low' => 275], business_market_price('tst-mk4', 'normal'), 'other game');
    eq(['trend' => null, 'low' => null], business_market_price('tst-nope', 'normal'), 'unknown card');
    eq(4600, business_proposed_price(['trend' => 4600, 'low' => 3850], 'trend'), 'rule trend');
    eq(3850, business_proposed_price(['trend' => 4600, 'low' => 3850], 'low'), 'rule low');
    eq(null, business_proposed_price(['trend' => 4600, 'low' => 3850], 'none'), 'rule none');
    eq('trend', business_price_rule($shop), 'default rule');
    bx_set_setting($shop['id'], 'price_rule', 'low');
    eq('low', business_price_rule($shop), 'saved rule');
    bx_set_setting($shop['id'], 'price_rule', 'trend');

    $sid = 'test' . substr(bin2hex(random_bytes(10)), 0, 20);
    run("INSERT INTO biz_sessions (id, shop_id, name, game, created_at) VALUES (?, ?, 'Prezzi', 'pokemon', ?)", [$sid, $shop['id'], time()]);
    run("INSERT INTO biz_items (id, session_id, card_id, variant, quantity, price_cents, created_at) VALUES ('testi1', ?, 'tst-mk1', 'reverse', 2, NULL, 1)", [$sid]);
    run("INSERT INTO biz_items (id, session_id, card_id, variant, quantity, price_cents, created_at) VALUES ('testi2', ?, 'tst-mk4', 'normal', 1, 350, 2)", [$sid]);
    $rows = business_export_rows($sid);
    $out = array_map('business_item_out', $rows);
    eq([61.2, 52.0], [$out[0]['trend'], $out[0]['low']], 'line 1 market');
    eq([3.2, 2.75, 3.5], [$out[1]['trend'], $out[1]['low'], $out[1]['price']], 'line 2 market and own price');
    [$header, $lines] = business_export_table($rows, 'csv');
    $at = array_flip($header);
    eq(['', '61.20', '52.00'], [$lines[0][$at['price_eur']], $lines[0][$at['trend_eur']], $lines[0][$at['low_eur']]], 'csv line 1');
    eq('3.50', $lines[1][$at['price_eur']], 'csv line 2 price');
    [$cmHeader] = business_export_table($rows, 'cardmarket');
    ok(!in_array('trend_eur', $cmHeader, true), 'Cardmarket upload format unchanged');
    run('DELETE FROM biz_sessions WHERE id = ?', [$sid]);
});

test('Help for everyone: reports from users without a shop, daily limit; members get shop tickets', function () use ($shop, $user) {
    business_migrate(db());  // new table acct_reports
    db()->exec("DELETE FROM acct_users WHERE id = 'testnoshop00000000000000000000'");
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', ['testnoshop00000000000000000000', 'noshop@esempio.test', 'it', time()]);
    $plain = row('SELECT * FROM acct_users WHERE id = ?', ['testnoshop00000000000000000000']);
    eq(null, business_membership($plain), 'no shop');
    ok(business_membership($user) !== null, 'member has a shop');
    $r = bx_open_report($plain, ['category' => 'scansione', 'subject' => 'Carta sbagliata', 'body' => 'OBF 125 letta come 126.', 'context' => ['screen' => 'scan', 'secret' => 'x']]);
    ok(str_starts_with($r['number'], 'S-'), 'report number');
    eq('{"screen":"scan"}', row('SELECT context FROM acct_reports WHERE id = ?', [$r['id']])['context'], 'only known context kept');
    fails(422, fn () => bx_open_report($plain, ['category' => 'gestionale', 'subject' => 'x', 'body' => 'y']), 'shop-only category');
    for ($i = 0; $i < BX_REPORTS_PER_DAY - 1; $i++) {
        bx_open_report($plain, ['category' => 'altro', 'subject' => "n$i", 'body' => 'testo']);
    }
    fails(429, fn () => bx_open_report($plain, ['category' => 'altro', 'subject' => 'troppi', 'body' => 'testo']), 'daily limit');
    db()->exec("DELETE FROM acct_users WHERE id = 'testnoshop00000000000000000000'");
    eq(0, (int) row("SELECT COUNT(*) AS n FROM acct_reports WHERE user_id = 'testnoshop00000000000000000000'")['n'], 'reports go with the account');
});

// ---------------------------------------------------------------- invites and plans by hand
require_once __DIR__ . '/../bin/shop-plan.php';

test('e-mails: noreply by default; reply-to and sender when given', function () {
    $plain = brevo_message('a@esempio.test', 'Oggetto', 'Testo');
    ok(!isset($plain['replyTo']), 'no reply-to');
    eq('noreply@cardoscope.app', $plain['sender']['email'], 'sender');
    $answered = brevo_message('a@esempio.test', 'Oggetto', 'Testo', null, 'titolare@esempio.test');
    eq(['email' => 'titolare@esempio.test'], $answered['replyTo'], 'reply-to');
    $support = brevo_message('a@esempio.test', 'Oggetto', 'Testo', null, null, ['email' => support_email(), 'name' => 'Cardoscope Business']);
    eq(['email' => 'info@cardoscope.app', 'name' => 'Cardoscope Business'], $support['sender'], 'support sender');
});

test('invite e-mail: link with the code, code, owner, support to answer', function () {
    $it = business_invite_message('La Tana del Drago', 'titolare@esempio.test', '482913', 'it');
    eq('Invito a La Tana del Drago su Cardoscope Business', $it['subject'], 'subject');
    $link = 'https://app.esempio.test/business?invito=482913';
    foreach (['titolare@esempio.test', '"La Tana del Drago"', $link, "\n\n482913\n\n", '72 ore',
              'Problemi con l\'app? Scrivi a: info@cardoscope.app'] as $part) {
        ok(str_contains($it['text'], $part), "it text has $part");
    }
    ok(!str_contains($it['text'], 'noreply'), 'no noreply in the text');
    ok(str_contains($it['html'], 'href="' . $link . '"'), 'html button');
    ok(str_contains($it['html'], 'La Tana del Drago') && str_contains($it['html'], '&quot;La Tana del Drago&quot;'), 'html escaped');
    $en = business_invite_message('<b>Shop</b>', 'titolare@esempio.test', '482913', 'en');
    ok(str_contains($en['text'], 'Write to: info@cardoscope.app') && str_contains($en['text'], '72 hours'), 'en text');
    ok(!str_contains($en['html'], '<b>Shop</b>'), 'shop name escaped in html');
});

test('plans by hand: find by owner, Pro with an end, back to free', function () {
    [$shop, $owner] = make_shop('planner');
    run("UPDATE biz_shops SET plan = 'free' WHERE id = ?", [$shop['id']]);
    $staffId = 'teststaffplan' . str_repeat('0', 17);
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$staffId, 'commesso@esempio.test', 'it', time()]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$shop['id'], $staffId, 'staff', time()]);

    eq($shop['id'], business_find_shop('PLANNER@esempio.test')['id'], 'by owner e-mail, any case');
    eq($shop['id'], business_find_shop($shop['id'])['id'], 'by id');
    eq(null, business_find_shop('commesso@esempio.test'), 'a staff member is not the owner');

    $until = strtotime('+30 days');
    $pro = business_set_plan(business_find_shop($shop['id']), 'pro', $until);
    eq('pro', business_plan($pro), 'pro');
    eq(5, business_limits($pro)['members'], 'pro members');
    eq('manual', $pro['plan_source'], 'source');

    run('UPDATE biz_shops SET plan_until = ? WHERE id = ?', [time() - 1, $shop['id']]);
    eq('free', business_plan(business_find_shop($shop['id'])), 'expired pro is free');

    $free = business_set_plan(business_find_shop($shop['id']), 'free', null);
    eq(['free', null, null], [$free['plan'], $free['plan_until'], $free['plan_source']], 'free clears the end');
    eq(2, (int) row('SELECT COUNT(*) AS n FROM biz_members WHERE shop_id = ?', [$shop['id']])['n'], 'members stay');

    try {
        business_set_plan($free, 'gold', null);
        throw new RuntimeException('gold accepted');
    } catch (InvalidArgumentException) {
    }
    try {
        business_set_plan($free, 'pro', time() - 60);
        throw new RuntimeException('past end accepted');
    } catch (InvalidArgumentException) {
    }
    db()->exec("DELETE FROM acct_users WHERE id = '$staffId'");
});

test('shop-plan command: pro until a day included, list, free', function () {
    [$shop] = make_shop('cli');
    date_default_timezone_set('Europe/Rome');
    ob_start();
    $code = shop_plan_main(['pro', 'cli@esempio.test', '2099-01-31']);
    $out = ob_get_clean();
    eq(0, $code, 'exit code');
    ok(str_contains($out, 'pro until 2099-01-31'), "printed: $out");
    $saved = row('SELECT plan_until FROM biz_shops WHERE id = ?', [$shop['id']]);
    eq((new DateTimeImmutable('2099-02-01 00:00', new DateTimeZone('Europe/Rome')))->getTimestamp(), (int) $saved['plan_until'], 'end after the last day');

    ob_start();
    eq(0, shop_plan_main(['list']), 'list');
    ok(str_contains(ob_get_clean(), 'owner cli@esempio.test, members: 1'), 'listed with owner');

    ob_start();
    eq(0, shop_plan_main(['free', $shop['id']]), 'free by id');
    ob_end_clean();
    eq('free', row('SELECT plan FROM biz_shops WHERE id = ?', [$shop['id']])['plan'], 'back to free');

    ob_start();
    eq(1, shop_plan_main(['pro', 'nessuno@esempio.test']), 'unknown shop');
    eq(2, shop_plan_main(['pro', 'cli@esempio.test', '31/01/2099']), 'bad day');
    eq(2, shop_plan_main(['gold', 'cli@esempio.test']), 'unknown command');
    ob_end_clean();
});

// ---------------------------------------------------------------- team
[$teamShop, $boss] = make_shop('teamboss');
$clerkId = 'testteamclerk' . str_repeat('0', 17);
db()->exec("DELETE FROM acct_users WHERE id = '$clerkId'");
run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$clerkId, 'commessa@esempio.test', 'it', time()]);
run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$teamShop['id'], $clerkId, 'staff', time()]);
$clerk = row('SELECT * FROM acct_users WHERE id = ?', [$clerkId]);
$teamNow = (new DateTimeImmutable('2026-12-12 15:00', bx_team_zone()))->getTimestamp();

/** A session of $count cards scanned by $userId, one every $every seconds, ending at $end. */
function team_scans(array $shop, string $userId, int $count, int $every, int $end): void
{
    $sid = bx_id();
    run('INSERT INTO biz_sessions (id, shop_id, name, game, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$sid, $shop['id'], 'Lotto', 'pokemon', $userId, $end - $count * $every]);
    for ($i = 0; $i < $count; $i++) {
        run('INSERT INTO biz_items (id, session_id, card_id, quantity, scanned_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [bx_id(), $sid, 'tst-013', 1, $userId, $end - ($count - 1 - $i) * $every]);
    }
}

test('team: staff numbers, periods, figures from scans, sales and shipments', function () use ($teamShop, $boss, $clerk, $teamNow) {
    eq(1, (int) bx_team_profile($teamShop['id'], $boss['id'])['staff_no'], 'owner first');
    eq(2, (int) bx_team_profile($teamShop['id'], $clerk['id'])['staff_no'], 'clerk second');
    eq(2, (int) bx_team_profile($teamShop['id'], $clerk['id'])['staff_no'], 'stable');
    [$from, $to] = bx_team_period('2026-12');
    eq('2026-12-01', bx_team_today($from), 'month start');
    eq('2027-01-01', bx_team_today($to), 'month end');
    fails(422, fn () => bx_team_period('dicembre'), 'bad period');

    team_scans($teamShop, $clerk['id'], 120, 10, $teamNow - 3600);  // 120 cards, one every 10 s
    $orderId = bx_id();
    run("INSERT INTO biz_orders (id, shop_id, channel, number, status, goods_cents, placed_at, created_by, created_at, updated_at, shipped_at, shipped_by)"
        . " VALUES (?, ?, 'banco', ?, 'spedito', 5000, ?, ?, ?, ?, ?, ?)",
        [$orderId, $teamShop['id'], 'V-T-1', $teamNow - 600, $clerk['id'], $teamNow, $teamNow, $teamNow - 300, $clerk['id']]);
    run('INSERT INTO biz_order_lines (id, order_id, sku, title, qty, unit_price_cents, unit_cost_cents) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [bx_id(), $orderId, 'SKU', 'Charizard', 2, 2500, 1000]);
    run("INSERT INTO biz_orders (id, shop_id, channel, number, status, goods_cents, placed_at, created_by, created_at, updated_at)"
        . " VALUES (?, ?, 'banco', ?, 'annullato', 9999, ?, ?, ?, ?)",
        [bx_id(), $teamShop['id'], 'V-T-2', $teamNow - 500, $clerk['id'], $teamNow, $teamNow]);

    $f = bx_team_figures($teamShop['id'], $clerk['id'], $from, $to);
    eq(120, $f['cards'], 'cards');
    eq(1, $f['sessions'], 'sessions');
    eq(363.0, $f['cards_per_hour'], '120 cards in 1190 s of work');
    eq([1, 5000, 3000, 60.0], [$f['orders'], $f['revenue_cents'], $f['margin_cents'], $f['margin_pct']], 'sales without the cancelled one');
    eq(1, $f['shipments'], 'shipments');
});

test('team: the staff page marks the day, gives badges once, shows the agenda and alerts', function () use ($teamShop, $boss, $clerk, $teamNow) {
    bx_team_add_task($teamShop, $boss, $clerk['id'], bx_team_today($teamNow), 'Riordinare la vetrina', false);
    $extra = bx_team_add_task($teamShop, $boss, $clerk['id'], bx_team_today($teamNow), 'Caffè per il capo', true);
    fails(422, fn () => bx_team_add_task($teamShop, $boss, $clerk['id'], '12/12/2026', 'x', false), 'bad day');

    $me = bx_team_me($teamShop, $clerk, 'staff', $teamNow);
    eq(2, $me['staff_no'], 'staff number');
    eq(1, $me['month']['days'], 'today counted');
    eq(['scan_100', 'speed_300'], $me['new_badges'], 'badges reached');
    eq(2, count($me['agenda']), 'agenda');
    eq('boss@esempio.test', str_replace('teamboss', 'boss', $me['owner_email']), 'owner e-mail');
    eq([], bx_team_me($teamShop, $clerk, 'staff', $teamNow)['new_badges'], 'not given twice');
    eq(1, bx_team_me($teamShop, $clerk, 'staff', $teamNow)['month']['days'], 'one day however many visits');

    bx_team_task_done($teamShop, $clerk, $extra['id'], true);
    eq([], bx_team_award($teamShop['id'], $clerk['id'], $teamNow), 'ironic badges off by default');
    bx_set_setting($teamShop['id'], 'team_ironic_badges', true);
    eq(['extra_1'], bx_team_award($teamShop['id'], $clerk['id'], $teamNow), 'Mozzo once turned on');
    fails(404, fn () => bx_team_task_done($teamShop, $boss, $extra['id'], true), 'only the assignee ticks it');
    bx_team_seen_badges($teamShop, $clerk);
    ok(!array_filter(bx_team_badges_out($teamShop['id'], $clerk['id']), fn ($b) => $b['new']), 'badges seen');
});

test('team: cards and coffee from the owner; a red card keeps out of rankings and badges for 24 h', function () use ($teamShop, $boss, $clerk) {
    $yellow = bx_team_alert($teamShop, $boss, $clerk['id'], 'giallo', 'Ritardo');
    eq(null, $yellow['until_at'], 'yellow has no end');
    run('UPDATE biz_team_alerts SET created_at = created_at - 1 WHERE id = ?', [$yellow['id']]);  // two alerts in the same second: keep their order
    $red = bx_team_alert($teamShop, $boss, $clerk['id'], 'rosso', '');
    ok($red['until_at'] >= time() + 24 * 3600 - 5, 'red lasts 24 h');
    fails(422, fn () => bx_team_alert($teamShop, $boss, $clerk['id'], 'viola', ''), 'unknown kind');
    fails(422, fn () => bx_team_alert($teamShop, $boss, $boss['id'], 'pausa', ''), 'not to the owner');
    ok(bx_team_red_until($teamShop['id'], $clerk['id']) !== null, 'red now');
    eq(null, bx_team_red_until($teamShop['id'], $clerk['id'], time() + 25 * 3600), 'over after 24 h');

    bx_team_add_task($teamShop, $boss, $clerk['id'], bx_team_today(), 'Extra', true);
    $overview = bx_team_overview($teamShop, substr(bx_team_today(), 0, 7));
    eq([], array_column($overview['rankings']['cards'], 'user_id'), 'out of the rankings');
    eq([], bx_team_award($teamShop['id'], $clerk['id']), 'no new badges');
    $me = bx_team_me($teamShop, $clerk, 'staff');
    ok($me['red_until'] !== null, 'the clerk sees the red card');
    eq('rosso', $me['alerts'][0]['kind'], 'latest alert first');
    bx_team_seen_alert($teamShop, $clerk, $red['id']);
    eq(true, bx_team_me($teamShop, $clerk, 'staff')['alerts'][0]['seen'], 'seen');
});

test('team: calls to the boss, overtime, rankings and the shop clock', function () use ($teamShop, $boss, $clerk) {
    $call = bx_team_call($teamShop, $clerk, 'cliente', 'Vuole lo sconto sul Charizard');
    fails(422, fn () => bx_team_call($teamShop, $clerk, 'gossip', ''), 'unknown topic');
    bx_team_add_overtime($teamShop, $boss, $clerk['id'], bx_team_today(), 90, 'Inventario');
    fails(422, fn () => bx_team_add_overtime($teamShop, $boss, $clerk['id'], bx_team_today(), 0, ''), 'no minutes');

    $overview = bx_team_overview($teamShop, substr(bx_team_today(), 0, 7));
    eq('Borbottii da banco (cliente ostico)', $overview['calls'][0]['topic_name'], 'call');
    eq($call['id'], $overview['calls'][0]['id'], 'latest first');
    $clerkRow = array_values(array_filter($overview['members'], fn ($m) => $m['user_id'] === $clerk['id']))[0];
    eq(90, $clerkRow['figures']['overtime_minutes'], 'overtime');
    eq(2, $clerkRow['staff_no'], 'staff number');
    ok($overview['shop_recent_scans'] >= 0, 'shop activity');

    $rank = bx_team_rankings(['a' => ['margin_cents' => 10, 'cards' => 50, 'cards_per_hour' => 900.0, 'shipments' => 0, 'tasks_done' => 1],
        'b' => ['margin_cents' => 30, 'cards' => 200, 'cards_per_hour' => 400.0, 'shipments' => 2, 'tasks_done' => 0]]);
    eq(['b', 'a'], array_column($rank['margin_cents'], 'user_id'), 'margin');
    eq(['b'], array_column($rank['cards_per_hour'], 'user_id'), 'speed needs 100 cards');
    eq(['a'], array_column($rank['tasks_done'], 'user_id'), 'zeros left out');
});

test('team: avatars made per person, saved and checked; notifications counted', function () use ($teamShop, $boss, $clerk) {
    $auto = bx_team_avatar(null, $clerk['id']);
    eq(array_keys(BX_TEAM_AVATAR), array_keys($auto), 'every piece');
    eq($auto, bx_team_avatar(null, $clerk['id']), 'same person, same look');
    $saved = bx_team_save_avatar($teamShop, $clerk, ['skin' => 's3', 'hair' => 'cresta', 'shirt' => 'viola', 'extra' => 'occhiali', 'hair_color' => 'verde-acido', 'evil' => 'x']);
    eq(['s3', 'cresta', 'viola', 'occhiali'], [$saved['skin'], $saved['hair'], $saved['shirt'], $saved['extra']], 'chosen pieces');
    ok(in_array($saved['hair_color'], BX_TEAM_AVATAR['hair_color'], true), 'unknown colour replaced');
    ok(!isset($saved['evil']), 'unknown key dropped');
    eq($saved, bx_team_avatar_of($teamShop['id'], $clerk['id']), 'read back');
    fails(422, fn () => bx_team_save_avatar($teamShop, $clerk, 'blu'), 'not an object');

    $me = bx_team_me($teamShop, $clerk, 'staff');
    eq($saved, $me['avatar'], 'own avatar');
    ok($me['boss'] !== null && count($me['boss']['avatar']) === 5, 'boss avatar for the map');
    ok(is_int($me['shop_recent_scans']), 'shop activity');

    run('UPDATE biz_team_alerts SET seen_at = NULL WHERE shop_id = ? AND user_id = ?', [$teamShop['id'], $clerk['id']]);
    $n = bx_team_notifications($teamShop, $clerk, 'staff');
    ok($n['alerts'] >= 2 && $n['count'] === $n['alerts'] + $n['badges'] && $n['calls'] === 0, 'staff: alerts and badges');
    $o = bx_team_notifications($teamShop, $boss, 'owner');
    ok($o['calls'] >= 1, 'owner: calls');
});

test('team: the owner sees the card of a person, but not their trophy case', function () use ($teamShop, $clerk) {
    $card = bx_team_member_card($teamShop, $clerk['id']);
    eq(['commessa@esempio.test', 'staff', 2], [$card['email'], $card['role'], $card['staff_no']], 'who');
    eq(bx_team_avatar_of($teamShop['id'], $clerk['id']), $card['avatar'], 'avatar');
    ok(!array_key_exists('badges', $card), 'the badges are the person\'s own');
    ok($card['month']['cards'] >= 120, 'figures of the month');
    ok(!array_key_exists('all_time', $card) && !array_key_exists('this_year', $card), 'nothing older than the month');
    ok(!array_key_exists('badges', bx_team_overview($teamShop, substr(bx_team_today(), 0, 7))['members'][1] ?? []), 'not in the team list either');
    fails(404, fn () => bx_team_member_card($teamShop, 'sconosciuto00000000'), 'not in the shop');
});

test('team: targets with a bonus, set by the owner, seen with their progress by the person', function () use ($teamShop, $boss, $clerk, $teamNow) {
    $day = bx_team_today($teamNow);
    $month = substr($day, 0, 7);
    $t = bx_team_add_target($teamShop, $boss, ['user_id' => $clerk['id'], 'measure' => 'cards', 'threshold' => 100,
        'from' => "$month-01", 'to' => date('Y-m-t', strtotime("$month-01")), 'bonus' => 'Buono da 50 €']);
    $team = bx_team_add_target($teamShop, $boss, ['measure' => 'revenue_cents', 'threshold' => '1.000,00',
        'from' => "$month-01", 'to' => date('Y-m-t', strtotime("$month-01")), 'bonus' => 'Cena di squadra']);
    eq(100000, $team['threshold'], 'euro read as cents');
    $mine = bx_team_me($teamShop, $clerk, 'staff', $teamNow)['targets'];
    eq(2, count($mine), 'the person sees their target and the team\'s');
    $cards = array_values(array_filter($mine, fn ($x) => $x['id'] === $t['id']))[0];
    eq([true, 1], [$cards['progress'][0]['reached'], count($cards['progress'])], 'reached, only their own progress');
    $given = bx_team_target_bonus($teamShop, $boss, $t['id'], $clerk['id'], true);
    ok($given['progress'][0]['bonus_given_at'] !== null, 'bonus noted as given');
    fails(422, fn () => bx_team_add_target($teamShop, $boss, ['measure' => 'cards', 'threshold' => 10, 'from' => "$month-10", 'to' => "$month-01", 'bonus' => 'x']), 'period backwards');
    fails(422, fn () => bx_team_add_target($teamShop, $boss, ['user_id' => $boss['id'], 'measure' => 'cards', 'threshold' => 10, 'from' => "$month-01", 'to' => "$month-02", 'bonus' => 'x']), 'not for the owner');
    fails(422, fn () => bx_team_add_target($teamShop, $boss, ['measure' => 'cards', 'threshold' => 10, 'from' => "$month-01", 'to' => "$month-02", 'bonus' => '']), 'a bonus is needed');
});

test('team: shipping an order records who shipped it', function () use ($teamShop, $clerk) {
    $orderId = bx_id();
    run("INSERT INTO biz_orders (id, shop_id, channel, number, status, placed_at, created_at, updated_at) VALUES (?, ?, 'banco', ?, 'pagato', ?, ?, ?)",
        [$orderId, $teamShop['id'], 'V-T-3', time(), time(), time()]);
    bx_set_order_status($teamShop['id'], $orderId, 'spedito', $clerk['id'], ['carrier' => 'poste', 'tracking_number' => 'X1']);
    eq($clerk['id'], row('SELECT shipped_by FROM biz_orders WHERE id = ?', [$orderId])['shipped_by'], 'shipped_by');
});

// ---------------------------------------------------------------- CardTrader channel
[$ctShop, $ctOwner] = make_shop('ctowner');
db()->exec("DELETE FROM cardtrader_cards WHERE card_id LIKE 'tst-%'");
run('INSERT INTO cardtrader_cards (card_id, blueprint_id, shared) VALUES (?, ?, false), (?, ?, false)', ['tst-125', 555001, 'tst-057', 555002]);

test('CardTrader: connect needs a real-looking token; simulation connects at once', function () use ($ctShop) {
    fails(422, fn () => bx_connect_simple($ctShop['id'], 'cardtrader', ['token' => 'corto']), 'short token');
    sim();
    $channel = bx_connect_simple($ctShop['id'], 'cardtrader', ['mode' => 'simulazione']);
    eq('simulazione', $channel['mode'], 'mode');
    eq(true, bx_channel_settings($channel)['sync_qty'], 'quantities follow');
    ok(in_array('cardtrader', array_keys(bx_platform_info()), true), 'listed among the channels');
});

test('CardTrader: publish from stock with condition, language, reverse and SKU; skips with reasons', function () use ($ctShop, $ctOwner) {
    $sim = sim();
    $channel = bx_channel($ctShop['id'], 'cardtrader');
    $charizard = bx_product_for($ctShop['id'], ['card_id' => 'tst-125', 'set_code' => 'OBF', 'number' => '125', 'lang' => 'it',
        'card_condition' => 'excellent', 'variant' => 'reverse', 'name' => 'Charizard ex', 'price_cents' => 4500]);
    bx_move($ctShop['id'], $charizard['id'], 'carico_acquisto', 3, ['unit_cost_cents' => 2000]);
    $noPrice = bx_product_for($ctShop['id'], ['card_id' => 'tst-057', 'set_code' => 'OBF', 'number' => '057', 'name' => 'Pikachu ex']);
    bx_move($ctShop['id'], $noPrice['id'], 'carico_acquisto', 1, ['unit_cost_cents' => 100]);
    $unknown = bx_product_for($ctShop['id'], ['card_id' => 'tst-013', 'set_code' => 'OBF', 'number' => '013', 'name' => 'Sprigatito', 'price_cents' => 50]);
    bx_move($ctShop['id'], $unknown['id'], 'carico_acquisto', 2, ['unit_cost_cents' => 10]);

    $result = bx_ct_publish($ctShop, $channel);
    eq(1, $result['published'], 'published');
    $reasons = array_column($result['skipped'], 'reason', 'sku');
    eq('manca il prezzo di vendita', $reasons[$noPrice['sku']], 'no price');
    eq('carta non trovata su CardTrader', $reasons[$unknown['sku']], 'not on CardTrader');
    $post = array_values(array_filter($sim->calls, fn ($c) => $c['method'] === 'POST' && str_ends_with($c['url'], '/products')))[0];
    $body = json_decode($post['body'], true);
    eq([555001, 45, 3], [$body['blueprint_id'], $body['price'], $body['quantity']], 'blueprint, price, quantity');
    eq(['condition' => 'Slightly Played', 'pokemon_language' => 'it', 'pokemon_reverse' => true], $body['properties'], 'properties');
    eq($charizard['sku'], $body['user_data_field'], 'our SKU travels with it');
    ok(bx_ct_listing($channel, $charizard['id']) !== null, 'listing saved');
    eq(['published' => 0, 'updated' => 1], array_slice(bx_ct_publish($ctShop, $channel, [$charizard['id']]), 0, 2), 'published again = updated');
});

test('CardTrader: stock changes update the listing; sold out removes it', function () use ($ctShop) {
    $sim = sim();
    $channel = bx_channel($ctShop['id'], 'cardtrader');
    $charizard = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-125'", [$ctShop['id']]);
    bx_move($ctShop['id'], $charizard['id'], 'rettifica', -1, ['note' => 'rovinata']);
    bx_run_channel_jobs();
    $put = array_values(array_filter($sim->calls, fn ($c) => $c['method'] === 'PUT'))[0];
    eq(['quantity' => 2], json_decode($put['body'], true), 'new quantity');
    eq(2, (int) bx_ct_listing($channel, $charizard['id'])['quantity'], 'listing quantity');
    bx_move($ctShop['id'], $charizard['id'], 'rettifica', -2, ['note' => 'venduta a mano']);
    bx_run_channel_jobs();
    ok((bool) array_filter($sim->calls, fn ($c) => $c['method'] === 'DELETE'), 'removed on CardTrader');
    eq(null, bx_ct_listing($channel, $charizard['id']), 'listing gone');
});

test('CardTrader: orders come in once, move stock, follow the state; Zero merged orders skipped', function () use ($ctShop) {
    $sim = sim();
    $channel = bx_channel($ctShop['id'], 'cardtrader');
    $charizard = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-125'", [$ctShop['id']]);
    bx_move($ctShop['id'], $charizard['id'], 'carico_acquisto', 2, ['unit_cost_cents' => 2000]);
    bx_ct_publish($ctShop, $channel, [$charizard['id']]);
    $ctId = (int) bx_ct_listing($channel, $charizard['id'])['ct_product_id'];
    $state = 'paid';
    $sim->on('GET', '~api\.cardtrader\.com/api/v2/orders\?~', function () use (&$state, $ctId) {
        return [200, [
            ['id' => 9001, 'code' => 'CT1', 'state' => $state, 'via_cardtrader_zero' => false, 'paid_at' => '2026-12-12T10:00:00Z',
             'buyer' => ['username' => 'ash'], 'order_shipping_address' => ['country_code' => 'DE'],
             'seller_subtotal' => ['cents' => 4500, 'currency' => 'EUR'], 'seller_total' => ['cents' => 4990, 'currency' => 'EUR'],
             'seller_fee_amount' => ['cents' => 225, 'currency' => 'EUR'],
             'order_items' => [['id' => 1, 'product_id' => $ctId, 'blueprint_id' => 555001, 'quantity' => 1, 'name' => 'Charizard ex',
                 'seller_price' => ['cents' => 4500, 'currency' => 'EUR']]]],
            ['id' => 9002, 'state' => 'paid', 'via_cardtrader_zero' => true, 'order_items' => [['id' => 2, 'quantity' => 1, 'seller_price' => ['cents' => 100]]]],
        ]];
    });
    eq(['new' => 1, 'updated' => 0], bx_ct_sync_orders($ctShop, $channel), 'first sync');
    $order = row("SELECT * FROM biz_orders WHERE shop_id = ? AND channel = 'cardtrader' AND external_id = '9001'", [$ctShop['id']]);
    eq(['pagato', 4500, 490, 225, 'DE'], [$order['status'], (int) $order['goods_cents'], (int) $order['shipping_cents'], (int) $order['fees_cents'], $order['buyer_country']], 'order');
    eq(1, (int) row('SELECT qty_on_hand FROM biz_products WHERE id = ?', [$charizard['id']])['qty_on_hand'], 'stock down');
    eq(['new' => 0, 'updated' => 0], bx_ct_sync_orders($ctShop, bx_channel($ctShop['id'], 'cardtrader')), 'not twice');
    eq(null, row("SELECT id FROM biz_orders WHERE shop_id = ? AND external_id = '9002'", [$ctShop['id']]), 'Zero merged order skipped');
    $state = 'arrived';
    eq(['new' => 0, 'updated' => 1], bx_ct_sync_orders($ctShop, bx_channel($ctShop['id'], 'cardtrader')), 'state follows');
    eq('consegnato', row('SELECT status FROM biz_orders WHERE id = ?', [$order['id']])['status'], 'delivered');
});

test('CardTrader: shipping from Cardoscope sends tracking and "shipped" to CardTrader', function () use ($ctShop, $ctOwner) {
    $sim = sim();
    $order = bx_record_order($ctShop, null, ['channel' => 'cardtrader', 'external_id' => '9100', 'status' => 'pagato',
        'lines' => [['sku' => 'NESSUNO', 'title' => 'Carta', 'qty' => 1, 'unit_price' => 5]]]);
    bx_ship_order($ctShop, $ctOwner, $order['id'], 'poste', 'RR123456789IT');
    $urls = array_map(fn ($c) => $c['method'] . ' ' . $c['url'], $sim->calls);
    ok(in_array('PUT https://api.cardtrader.com/api/v2/orders/9100/tracking_code', $urls, true), 'tracking code');
    ok(in_array('PUT https://api.cardtrader.com/api/v2/orders/9100/ship', $urls, true), 'shipped');
    eq(null, bx_channel($ctShop['id'], 'cardtrader')['last_error'], 'no error');
});

test('CardTrader: import of the existing stock adds what is missing and links the listings', function () use ($ctShop, $ctOwner) {
    $sim = sim();
    $sim->on('GET', '~api\.cardtrader\.com/api/v2/products/export~', fn () => [200, [
        ['id' => 777, 'blueprint_id' => 555002, 'quantity' => 4, 'price_cents' => 900, 'name_en' => 'Pikachu ex',
         'properties_hash' => ['condition' => 'Near Mint', 'pokemon_language' => 'jp', 'pokemon_reverse' => false]],
        ['id' => 778, 'blueprint_id' => 999999, 'quantity' => 1, 'price_cents' => 100, 'properties_hash' => []],
    ]]);
    $channel = bx_channel($ctShop['id'], 'cardtrader');
    eq(['read' => 2, 'linked' => 1, 'added_copies' => 4, 'skipped' => 1], bx_ct_import_stock($ctShop, $ctOwner, $channel), 'import');
    $pikachu = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-057' AND lang = 'ja'", [$ctShop['id']]);
    eq([4, 900, 'near_mint'], [(int) $pikachu['qty_on_hand'], (int) $pikachu['price_cents'], $pikachu['card_condition']], 'product');
    eq(777, (int) bx_ct_listing($channel, $pikachu['id'])['ct_product_id'], 'linked');
    eq(['read' => 2, 'linked' => 1, 'added_copies' => 0, 'skipped' => 1], bx_ct_import_stock($ctShop, $ctOwner, bx_channel($ctShop['id'], 'cardtrader')), 'again: nothing added');
});

test('CardTrader: Magic cards too, with Magic\'s properties (language, foil, Heavily Played); stock import keeps the game', function () use ($ctShop, $ctOwner) {
    db()->exec("DELETE FROM cardtrader_cards WHERE card_id LIKE 'magic:ctt-%'");
    db()->exec("DELETE FROM cards WHERE card_id LIKE 'magic:ctt-%'");
    db()->exec("DELETE FROM sets WHERE set_id = 'magic:ctt'");
    db()->exec("INSERT INTO sets (set_id, abbreviation, game) VALUES ('magic:ctt', 'CTT', 'magic')");
    db()->exec("INSERT INTO cards (card_id, set_id, local_number, rarity, game) VALUES ('magic:ctt-1', 'magic:ctt', '1', 'mythic', 'magic'), ('magic:ctt-2', 'magic:ctt', '2', 'rare', 'magic')");
    run('INSERT INTO cardtrader_cards (card_id, blueprint_id, shared) VALUES (?, ?, false), (?, ?, false)', ['magic:ctt-1', 555101, 'magic:ctt-2', 555102]);
    $sim = sim();
    $channel = bx_channel($ctShop['id'], 'cardtrader');
    $mtg = bx_product_for($ctShop['id'], ['card_id' => 'magic:ctt-1', 'set_code' => 'CTT', 'number' => '1', 'lang' => 'ja',
        'card_condition' => 'played', 'variant' => 'foil', 'name' => 'Sheoldred', 'price_cents' => 9000]);
    eq('magic', $mtg['game'], 'a Magic product');
    bx_move($ctShop['id'], $mtg['id'], 'carico_acquisto', 1, ['unit_cost_cents' => 5000]);
    eq(1, bx_ct_publish($ctShop, $channel, [$mtg['id']])['published'], 'published');
    $post = array_values(array_filter($sim->calls, fn ($c) => $c['method'] === 'POST' && str_ends_with($c['url'], '/products')))[0];
    $body = json_decode($post['body'], true);
    eq([555101, ['condition' => 'Heavily Played', 'mtg_language' => 'jp', 'mtg_foil' => true]], [$body['blueprint_id'], $body['properties']], 'Magic properties');
    run('INSERT INTO cardtrader_cards (card_id, blueprint_id, shared, exact) VALUES (?, ?, false, true)', ['magic:ctt-1', 555199]);
    eq(555199, bx_ct_blueprint('magic:ctt-1'), 'the exact printing (by Scryfall id) first');
    run('DELETE FROM cardtrader_cards WHERE blueprint_id = 555199');

    $sim->on('GET', '~api\.cardtrader\.com/api/v2/products/export~', fn () => [200, [
        ['id' => 880, 'blueprint_id' => 555102, 'quantity' => 2, 'price_cents' => 300, 'name_en' => 'Some Rare',
         'properties_hash' => ['condition' => 'Slightly Played', 'mtg_language' => 'it', 'mtg_foil' => true]],
    ]]);
    eq(['read' => 1, 'linked' => 1, 'added_copies' => 2, 'skipped' => 0], bx_ct_import_stock($ctShop, $ctOwner, $channel), 'Magic stock imported');
    $rare = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'magic:ctt-2'", [$ctShop['id']]);
    eq(['magic', 'it', 'foil', 'excellent', 2], [$rare['game'], $rare['lang'], $rare['variant'], $rare['card_condition'], (int) $rare['qty_on_hand']], 'game, language, foil, condition');
});

test('CardTrader: account report for a period', function () use ($ctShop) {
    $r = bx_ct_report($ctShop, strtotime('2026-12-01'), strtotime('2027-01-01'));
    ok($r['orders'] >= 2, 'orders');
    eq(45.0, $r['top'][0]['total'], 'best seller');
    ok($r['net'] > 0 && $r['fees'] >= 2.25, 'net and fees');
    eq('Negozio di prova', $r['account'], 'account');
    ok($r['listings']['products'] >= 1, 'listings');
});

test('overview: stock, shipments in progress and closed, channels, what to watch', function () {
    [$shop] = make_shop('overview');
    $now = time();
    $old = bx_product_for($shop['id'], ['card_id' => 'tst-125', 'set_code' => 'OBF', 'number' => '125', 'name' => 'Charizard ex', 'price_cents' => 5000]);
    bx_move($shop['id'], $old['id'], 'carico_acquisto', 2, ['unit_cost_cents' => 2000]);
    run('UPDATE biz_products SET first_in_at = ? WHERE id = ?', [$now - 100 * 86400, $old['id']]);
    $new = bx_product_for($shop['id'], ['card_id' => 'tst-057', 'set_code' => 'OBF', 'number' => '057', 'name' => 'Pikachu ex']);
    bx_move($shop['id'], $new['id'], 'carico_acquisto', 3, ['unit_cost_cents' => 100]);
    $order = fn (string $status, ?string $track, int $placed, string $channel = 'ebay') => run(
        'INSERT INTO biz_orders (id, shop_id, channel, number, status, tracking_status, goods_cents, placed_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [bx_id(), $shop['id'], $channel, 'O-' . random_int(1000, 99999), $status, $track, 1000, $placed, $now, $now]);
    $order('pagato', null, $now - 3 * 86400);           // late
    $order('pagato', null, $now - 3600, 'cardtrader');  // to ship
    $order('da_pagare', null, $now - 3600);
    $order('spedito', 'in_transito', $now - 86400);
    $order('spedito', 'in_giacenza', $now - 5 * 86400); // trouble
    $order('consegnato', 'consegnato', $now - 10 * 86400);
    $order('annullato', null, $now - 86400);

    $o = bx_overview($shop, $now);
    eq([2, 5, 4300.0 / 100, 100.0], [$o['stock']['products'], $o['stock']['cards'], $o['stock']['value_at_cost'], $o['stock']['value_at_price']], 'stock');
    eq(['products' => 1, 'cards' => 2], array_intersect_key($o['stock']['aging'], ['products' => 0, 'cards' => 0]), 'over 90 days');
    eq(1, $o['stock']['no_price'], 'no price');
    eq(['da_pagare' => 1, 'da_spedire' => 2, 'in_ritardo' => 1, 'in_viaggio' => 1, 'problemi' => 1, 'open' => 5], $o['shipments'], 'in progress');
    eq([1, 1], [$o['closed_this_month']['delivered'], $o['closed_this_month']['cancelled']], 'closed');
    eq(['cardtrader', 'ebay'], array_column($o['channels'], 'channel'), 'channels');
    ok($o['to_watch'][0]['trouble'] && $o['to_watch'][1]['late'], 'problems first, then late');
});

test('inventory and overview by game: all together, or one game only (stock, orders, amounts)', function () {
    db()->exec("DELETE FROM cards WHERE card_id = 'magic:tov-1'");
    db()->exec("DELETE FROM sets WHERE set_id = 'magic:tov'");
    db()->exec("INSERT INTO sets (set_id, abbreviation, game) VALUES ('magic:tov', 'TOV', 'magic')");
    db()->exec("INSERT INTO cards (card_id, set_id, local_number, rarity, game) VALUES ('magic:tov-1', 'magic:tov', '1', 'mythic', 'magic')");
    [$shop] = make_shop('bygame');
    $now = time();
    $poke = bx_product_for($shop['id'], ['card_id' => 'tst-125', 'set_code' => 'OBF', 'number' => '125', 'name' => 'Charizard ex', 'price_cents' => 5000]);
    bx_move($shop['id'], $poke['id'], 'carico_acquisto', 2, ['unit_cost_cents' => 2000]);
    // A Magic card from a session marked Pokémon: the product is Magic all the same.
    $mtg = bx_product_for($shop['id'], ['card_id' => 'magic:tov-1', 'game' => 'pokemon', 'set_code' => 'TOV', 'number' => '1', 'name' => 'Sheoldred', 'price_cents' => 8000]);
    eq('magic', $mtg['game'], 'a catalogue card keeps its game');
    bx_move($shop['id'], $mtg['id'], 'carico_acquisto', 1, ['unit_cost_cents' => 6000]);
    run('UPDATE biz_products SET first_in_at = ? WHERE id = ?', [strtotime('2026-11-02 10:00 Europe/Rome'), $mtg['id']]);
    run('UPDATE biz_products SET first_in_at = ? WHERE id = ?', [strtotime('2026-12-05 10:00 Europe/Rome'), $poke['id']]);
    // One order with a card of each game: 50 + 80 euros.
    $orderId = bx_id();
    run('INSERT INTO biz_orders (id, shop_id, channel, number, status, goods_cents, placed_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$orderId, $shop['id'], 'ebay', 'O-MIX', 'pagato', 13000, $now - 3600, $now, $now]);
    foreach ([[$poke, 5000], [$mtg, 8000]] as [$p, $cents]) {
        run('INSERT INTO biz_order_lines (id, order_id, product_id, sku, title, qty, unit_price_cents) VALUES (?, ?, ?, ?, ?, 1, ?)',
            [bx_id(), $orderId, $p['id'], $p['sku'], $p['name'], $cents]);
    }

    $all = bx_products_list($shop, []);
    eq([2, 3, 100.0, 180.0], [$all['total'], $all['stock']['cards'], $all['stock']['value_at_cost'], $all['stock']['value_at_price']], 'every game together');
    eq(['magic' => 1, 'pokemon' => 1], $all['games'], 'games in stock');
    $m = bx_products_list($shop, ['game' => 'magic']);
    eq([1, 'Sheoldred', 1, 60.0, 80.0], [$m['total'], $m['products'][0]['name'], $m['stock']['cards'], $m['stock']['value_at_cost'], $m['stock']['value_at_price']], 'Magic only, totals too');
    eq(['Charizard ex'], array_column(bx_products_list($shop, ['from' => '2026-12-01', 'to' => '2026-12-31'])['products'], 'name'), 'came in in December');
    eq(['Sheoldred'], array_column(bx_products_list($shop, ['to' => '2026-11-02'])['products'], 'name'), 'the last day is included');
    eq(['Charizard ex', 'Sheoldred'], array_column(bx_products_list($shop, ['sort' => 'name'])['products'], 'name'), 'by name');
    eq(['Sheoldred', 'Charizard ex'], array_column(bx_products_list($shop, ['sort' => 'oldest'])['products'], 'name'), 'oldest first');
    fails(422, fn () => bx_products_list($shop, ['game' => 'scacchi']), 'unknown game');

    $o = bx_overview($shop, $now);
    eq([2, 3, 130.0], [$o['stock']['products'], $o['stock']['cards'], $o['to_watch'][0]['total']], 'overview: every game');
    $om = bx_overview($shop, $now, 'magic');
    eq(['magic', 1, 1, 60.0, 80.0], [$om['game'], $om['stock']['products'], $om['stock']['cards'], $om['stock']['value_at_cost'], $om['stock']['value_at_price']], 'overview: Magic stock');
    eq([1, 80.0], [$om['shipments']['da_spedire'], $om['to_watch'][0]['total']], 'the mixed order counts, with its Magic lines only');
    $oy = bx_overview($shop, $now, 'yugioh');
    eq([0, 0], [$oy['stock']['products'], $oy['shipments']['open']], 'a game with nothing: zeros');

    // Several games together, and the totals split game by game.
    eq(['pokemon' => ['cards' => 2, 'value_at_cost' => 40.0, 'value_at_price' => 100.0], 'magic' => ['cards' => 1, 'value_at_cost' => 60.0, 'value_at_price' => 80.0]],
        $all['by_game'], 'inventory: every game, split by game');
    eq([], $m['by_game'], 'one game: nothing to split');
    $two = bx_products_list($shop, ['game' => 'magic,pokemon']);
    eq([2, 3, 180.0, 2], [$two['total'], $two['stock']['cards'], $two['stock']['value_at_price'], count($two['by_game'])], 'two games: their sum, and the split');
    $py = bx_products_list($shop, ['game' => 'yugioh,pokemon,pokemon']);
    eq([1, ['pokemon', 'yugioh']], [$py['total'], array_keys($py['by_game'])], 'each game once; a game with nothing shows its zeros');
    fails(422, fn () => bx_products_list($shop, ['game' => 'pokemon,scacchi']), 'one unknown game in the list');
    eq(['pokemon', 'magic'], array_keys($o['by_game']), 'overview: every game, split, in the games\' order');
    eq([60.0, 20.0], [$o['by_game']['pokemon']['potential_margin'], $o['by_game']['magic']['potential_margin']], 'margin by game');
    run("UPDATE biz_orders SET status = 'consegnato', updated_at = ? WHERE id = ?", [$now, $orderId]);
    $o2 = bx_overview($shop, $now, ['pokemon', 'magic']);
    eq(['pokemon,magic', 130.0, 50.0, 80.0], [$o2['game'], $o2['closed_this_month']['delivered_total'], $o2['by_game']['pokemon']['delivered_total'], $o2['by_game']['magic']['delivered_total']],
        'delivered this month, in total and by game');
    eq([], bx_overview($shop, $now, 'pokemon')['by_game'], 'overview of one game: no split');
});

// ---------------------------------------------------------------- inventory import (biz/import.php)
require __DIR__ . '/xlsx.php';

// A second set printed with the same total as Obsidian Flames, and Cardmarket ids.
db()->exec("DELETE FROM card_translations WHERE card_id LIKE 'tsi-%'");
db()->exec("DELETE FROM cards WHERE card_id LIKE 'tsi-%'");
db()->exec("DELETE FROM set_translations WHERE set_id = 'tsi'");
db()->exec("DELETE FROM sets WHERE set_id = 'tsi'");
db()->exec("UPDATE sets SET official_count = 197 WHERE set_id = 'tst'");
db()->exec("INSERT INTO set_translations (set_id, lang, name) VALUES ('tst', 'it', 'Ossidiana Infuocata') ON CONFLICT DO NOTHING");
db()->exec("INSERT INTO sets (set_id, abbreviation, official_count, game) VALUES ('tsi', 'TSI', 197, 'pokemon')");
db()->exec("INSERT INTO set_translations (set_id, lang, name) VALUES ('tsi', 'en', 'Test Island')");
foreach ([['tsi-086', '086', 'Pidgey', 900086], ['tsi-200', '200', 'Mew ex', 900200]] as [$cid, $n, $name, $cm]) {
    run("INSERT INTO cards (card_id, set_id, local_number, game, cardmarket_id) VALUES (?, 'tsi', ?, 'pokemon', ?)", [$cid, $n, $cm]);
    run("INSERT INTO card_translations (card_id, lang, name) VALUES (?, 'en', ?)", [$cid, $name]);
}
run("UPDATE cards SET cardmarket_id = 900125 WHERE card_id = 'tst-125'");
[$ishop, $iuser] = make_shop('import1');
[$fshop] = make_shop('import2', 'free');

test('import: numbers, prices, conditions and languages as files write them', function () {
    eq([1250, 123456, 320, 4500, null, null], [bx_imp_cents('12,50'), bx_imp_cents('1.234,56 €'), bx_imp_cents('$3.20'), bx_imp_cents('45'), bx_imp_cents(''), bx_imp_cents('n.d.')], 'cents');
    eq(['25', 'TG5', 'SWSH50', '125A'], [bx_imp_num('025'), bx_imp_num('TG05'), bx_imp_num('SWSH050'), bx_imp_num('125a')], 'numbers');
    eq(['near_mint', 'light_played', 'excellent', 'good', 'poor', null], [bx_import_condition('NM', 'foglio'), bx_import_condition('LP', 'foglio'),
        bx_import_condition('Lightly Played', 'tcgplayer'), bx_import_condition('Buona', 'foglio'), bx_import_condition('7', 'cardmarket'), bx_import_condition('boh', 'foglio')], 'conditions');
    eq(['it', 'en', 'ja', 'it', null], [bx_import_lang('ITA'), bx_import_lang('1'), bx_import_lang('Giapponese'), bx_import_lang('Italiano'), bx_import_lang('Klingon')], 'languages');
    eq([['199', '165'], ['TG12', 'TG30'], null], [bx_import_number_in('Charizard ex 199/165 MEW ITA'), bx_import_number_in('Pikachu TG12/TG30'), bx_import_number_in('Box Scarlatto')], 'number in text');
});

test('import: Business Pro only', function () use ($fshop) {
    $e = fails(402, fn () => bx_require($fshop, 'import_inventario'), 'free shop');
    eq('import_inventario', $e->extra['feature'] ?? null, 'feature named');
});

test('import: own spreadsheet (CSV ;, Windows-1252, title above) recognised without scanning', function () use ($ishop, $iuser) {
    $csv = "Inventario negozio dicembre;;;;;;;\n"
        . "Nome;Espansione;Numero;Quantità;Condizione;Lingua;Prezzo;Costo\n"
        . "Charizard ex;OBF;125/197;2;NM;ITA;45,00;30,00\n"
        . "Pikachu ex;Obsidian Flames;57;3;EX;Inglese;8,00;\n"
        . "Gardevoir ex 086/197;;;1;;;12;6\n"
        . "Box Scarlatto e Violetto;;;3;;;150;110\n"
        . "Charizard ex;OBF;125;1;NM;ITA;45;34,5\n"
        . "Pikachu;OBF;999;1;;;;\n"
        . "Sprigatito;OBF;13;abc;;;;\n"
        . "Sprigatito;OBF;13;0;;;;\n"
        . "Charizard ex PSA 10;OBF;125;1;;;;\n";
    $csv = str_replace(['Charizard ex PSA 10;OBF;125;1;;;;'], ['Charizard ex PSA 10;OBF;125;1;;;;'], mb_convert_encoding($csv, 'Windows-1252', 'UTF-8'));
    $csv = str_replace("Nome;Espansione;Numero;Quantit\xE0;Condizione;Lingua;Prezzo;Costo", "Nome;Espansione;Numero;Quantit\xE0;Condizione;Lingua;Prezzo;Costo;Gradazione", $csv);
    $csv = str_replace("Charizard ex PSA 10;OBF;125;1;;;;", "Charizard ex PSA 10;OBF;125;1;;;;;PSA 10", $csv);
    $p = bx_import_create($ishop, $iuser, ['file_name' => 'magazzino.csv', 'content' => base64_encode($csv)]);
    eq(['foglio', 2], [$p['format']['key'], $p['header_row']], 'format and row of titles');
    $fields = array_column(array_filter($p['columns'], fn ($c) => $c['field'] !== null), 'field', 'title');
    eq('qty', $fields['Quantità'] ?? null, 'Quantità read from Windows-1252');
    $s = $p['summary'];
    eq([9, 5, 0, 2, 2], [$s['rows'], $s['cards'], $s['doubtful'], $s['generic'], $s['skipped']], 'rows by status (the PSA 10 is a card too)');
    $byRow = array_column($p['rows'], null, 'row');
    eq('tst-125', $byRow[3]['card']['card_id'] ?? null, 'set code + number with total');
    eq('tst-057', $byRow[4]['card']['card_id'] ?? null, 'set name + number without zeros');
    eq(['tst-086', 'set riconosciuto dal numero 086/197'], [$byRow[5]['card']['card_id'] ?? null, $byRow[5]['how']], 'number in the description, set chosen by name among two sets of 197');
    ok(str_contains((string) $byRow[8]['problem'], 'non esiste nel set'), 'unknown number');
    eq(['tst-125', 'graded', 'PSA', '10'], [$byRow[11]['card']['card_id'] ?? null, $byRow[11]['category'], $byRow[11]['grader'], $byRow[11]['grade']], 'graded: the card, in Graded, with company and grade');
    eq(1, $s['merged_rows'], 'Charizard twice: one product');
    eq(2 + 3 + 1 + 3 + 1 + 1 + 1, $s['copies'], 'copies of the rows that enter (Charizard rows added together)');
    ok(in_array('saltata', array_column($s['problems'], 'code'), true), 'skipped rows listed');
});

test('import: confirm in chunks, opening stock with cost and price, idempotent; same file again flagged', function () use ($ishop, $iuser) {
    $imp = row("SELECT id FROM biz_imports WHERE shop_id = ? ORDER BY created_at DESC LIMIT 1", [$ishop['id']]);
    $r = bx_import_confirm($ishop, $iuser, $imp['id']);
    ok($r['finished'], 'small file in one call');
    $char = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-125' AND variant = 'normal' AND lang = 'it'", [$ishop['id']]);
    eq([3, 4500], [(int) $char['qty_on_hand'], (int) $char['price_cents']], 'Charizard: 2+1 copies, price');
    eq([[2, 30.0, 'Riga 3 di magazzino.csv'], [1, 34.5, 'Riga 7 di magazzino.csv']], array_map(fn ($l) => [$l['qty_left'], $l['cost'], $l['note']], bx_lots_of($char['id'])),
        'one lot per row, each with what it cost: no average');
    $slab = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-125' AND grader = 'PSA'", [$ishop['id']]);
    eq(['graded', '10', 1], [$slab['category'], $slab['grade'], (int) $slab['qty_on_hand']], 'the slab: its own product, in Graded');
    $pika = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-057'", [$ishop['id']]);
    eq(['en', 'excellent', 3], [$pika['lang'], $pika['card_condition'], (int) $pika['qty_on_hand']], 'Pikachu');
    $box = row("SELECT * FROM biz_products WHERE shop_id = ? AND name = 'Box Scarlatto e Violetto'", [$ishop['id']]);
    ok($box !== null && $box['card_id'] === null && str_starts_with($box['sku'], 'GEN-'), 'generic product');
    eq('carico_iniziale', row('SELECT kind FROM biz_moves WHERE product_id = ?', [$char['id']])['kind'], 'opening stock move');
    fails(409, fn () => bx_import_confirm($ishop, $iuser, $imp['id']), 'confirm twice');
    // A big file: several calls, each going on from where the last stopped.
    $big = "Descrizione;Codice;Pezzi\n";
    for ($i = 1; $i <= 1700; $i++) {
        $big .= "Bustina promo $i;P$i;1\n";
    }
    $b = bx_import_create($ishop, $iuser, ['file_name' => 'grande.csv', 'text' => $big]);
    $calls = 0;
    do {
        $r = bx_import_confirm($ishop, $iuser, $b['id']);
        $calls++;
    } while (!$r['finished']);
    eq([3, 1700, 1700], [$calls, $r['done'], $r['tally']['loaded_copies']], 'three chunks, every product once');
    eq(1700, (int) row("SELECT COUNT(*) AS n FROM biz_products WHERE shop_id = ? AND sku LIKE 'GEN-P%'", [$ishop['id']])['n'], 'products');
});

test('import: same file twice -> warned; "align to the file" does not double', function () use ($ishop, $iuser) {
    $csv = "Nome;Set;Numero;Qta\nCharizard ex;OBF;125;3\n";
    $a = bx_import_create($ishop, $iuser, ['file_name' => 'a.csv', 'text' => $csv]);
    bx_import_confirm($ishop, $iuser, $a['id']);
    $b = bx_import_create($ishop, $iuser, ['file_name' => 'a.csv', 'text' => $csv]);
    ok(in_array('doppio', array_column($b['summary']['problems'], 'code'), true), 'already imported');
    $b = bx_import_update($ishop, $b['id'], ['options' => ['mode' => 'allinea']]);
    ok(!in_array('doppio', array_column($b['summary']['problems'], 'code'), true), 'align: no warning');
    bx_import_confirm($ishop, $iuser, $b['id']);
    $char = row("SELECT qty_on_hand FROM biz_products WHERE shop_id = ? AND sku = 'POKEMON-OBF-125-IT-NM-N'", [$ishop['id']]);
    eq(3, (int) $char['qty_on_hand'], 'aligned to 3 (it was 3 + 3 = 6)');
});

test('import: Cardmarket stock file, TCGplayer scale, Excel with two sheets', function () use ($ishop, $iuser) {
    $cm = "idArticle;idProduct;English Name;Local Name;Exp.;Price;Language;Condition;Foil?;Amount\n"
        . "1;900200;Mew ex;Mew ex;TSI;20.00;5;EX;X;2\n1;900125;Charizard ex;Charizard ex;OBF;40.00;1;NM;;1\n";
    $p = bx_import_create($ishop, $iuser, ['file_name' => 'stock.csv', 'text' => $cm]);
    eq(['cardmarket', 2], [$p['format']['key'], $p['summary']['cards']], 'Cardmarket ids');
    $mew = array_values(array_filter($p['rows'], fn ($r) => ($r['card']['card_id'] ?? '') === 'tsi-200'))[0];
    eq(['it', 'excellent', 'reverse', 'id Cardmarket'], [$mew['lang'], $mew['condition'], $mew['variant'], $mew['how']], 'language number, condition, foil flag');

    $tcg = "Product Line,Set Name,Product Name,Number,Condition,Total Quantity,Add to Quantity,TCG Marketplace Price\n"
        . "Pokemon,Obsidian Flames,Pikachu ex,057/197,Lightly Played,4,0,\$7.50\n";
    $t = bx_import_create($ishop, $iuser, ['file_name' => 'tcg.csv', 'text' => $tcg]);
    eq(['tcgplayer', 'excellent', 4], [$t['format']['key'], $t['rows'][0]['condition'], $t['rows'][0]['qty']], 'US scale, total quantity');
    $codes = array_column($t['summary']['problems'], 'code');
    ok(in_array('scala', $codes, true) && in_array('valuta', $codes, true), 'scale and dollars flagged');

    $xlsx = make_xlsx(['Note' => [['Leggimi'], ['Inventario aggiornato a mano']],
        'Carte' => [['Carta', 'Set', 'N.', 'Pezzi', 'Prezzo'], ['Mew ex', 'Test Island', '200', 2, 19.9], ['Pidgey', 'TSI', '86', 5, 0.3]]]);
    $x = bx_import_create($ishop, $iuser, ['file_name' => 'inventario.xlsx', 'content' => base64_encode($xlsx)]);
    eq(['Carte', 2, 1], [$x['sheet'], $x['summary']['cards'], $x['header_row']], 'sheet with the titles chosen');
    eq(['19.9', '0.3'], array_map(fn ($r) => (string) $r['price'], $x['rows']), 'numbers as written');
    $x2 = bx_import_update($ishop, $x['id'], ['mapping' => ['name' => 0, 'qty' => 3]]);
    eq([0, 2], [$x2['summary']['cards'], $x2['summary']['generic']], 'columns changed by hand: without set and number, generic');
    fails(422, fn () => bx_import_update($ishop, $x['id'], ['mapping' => ['name' => 0, 'qty' => 0]]), 'one column, two meanings');
    fails(422, fn () => bx_import_create($ishop, $iuser, ['file_name' => 'vecchio.xls', 'content' => base64_encode("\xD0\xCF\x11\xE0rest")]), 'old .xls');
});

test('import: from the gestionale -> not written back; undo takes back what is still there', function () use ($ishop, $iuser) {
    run("INSERT INTO biz_connectors (id, shop_id, kind, label, host, port, dbname, username, secret, active, created_at, updated_at)
         VALUES (?, ?, 'pgsql', 'Danea', 'esempio.test', 5432, 'x', 'x', 'x', 1, 0, 0)", [bx_id(), $ishop['id']]);
    $csv = "Codice;Descrizione;Giacenza;Prezzo\nA1;Mew ex 200/197 TSI;4;18\nA2;Buste protettive;50;0,10\n";
    $p = bx_import_create($ishop, $iuser, ['file_name' => 'articoli.csv', 'text' => $csv]);
    eq('gestionale', $p['format']['key'], 'retail program export');
    ok(in_array('gestionale', array_column($p['summary']['problems'], 'code'), true), 'warned about writing back');
    $p = bx_import_update($ishop, $p['id'], ['options' => ['from_gestionale' => true]]);
    eq([1, 1], [$p['summary']['cards'], $p['summary']['generic']], 'card read in the description; sleeves generic');
    $before = (int) row('SELECT COUNT(*) AS n FROM biz_outbox WHERE shop_id = ?', [$ishop['id']])['n'];
    bx_import_confirm($ishop, $iuser, $p['id']);
    eq($before, (int) row('SELECT COUNT(*) AS n FROM biz_outbox WHERE shop_id = ?', [$ishop['id']])['n'], 'nothing queued for the gestionale');
    $sleeves = row("SELECT * FROM biz_products WHERE shop_id = ? AND sku = 'GEN-A2'", [$ishop['id']]);
    eq(50, (int) $sleeves['qty_on_hand'], 'their code kept as SKU');
    run('DELETE FROM biz_connectors WHERE shop_id = ?', [$ishop['id']]);
    // Two sleeves sold, then the import is undone.
    bx_move($ishop['id'], $sleeves['id'], 'scarico_vendita', -2, []);
    $u = bx_import_undo($ishop, $iuser, $p['id']);
    eq([48 + 4, [['sku' => 'GEN-A2', 'copies' => 2]]], [$u['copies_taken_back'], $u['already_sold']], 'sold copies cannot come back');
    eq(null, row("SELECT id FROM biz_products WHERE shop_id = ? AND card_id = 'tsi-200' AND lang = 'it' AND card_condition = 'near_mint' AND variant = 'normal'", [$ishop['id']]), 'product created by the import and untouched: deleted');
    ok(row("SELECT id FROM biz_products WHERE id = ?", [$sleeves['id']]) !== null, 'product with a sale: kept');
    eq('annullato', row('SELECT status FROM biz_imports WHERE id = ?', [$p['id']])['status'], 'status');
});

test('import: a gift costs 0 (not unknown); hand corrections: choose the card, point to the set, category, exclude', function () use ($ishop, $iuser) {
    $csv = "Nome;Set;Numero;Qta;Costo;Prezzo\n"
        . ";;086/197;1;Gratis;12\n"                     // 2: two sets have 086/197, no name to tell -> choose
        . "Charizard ex;;;2;;40\n"                      // 3: only a name -> candidates by name
        . "Pidgey;;;1;0;1\n"                            // 4: only a name; point it to the set
        . "Display Ossidiana Infuocata;;;1;110;160\n"   // 5: sealed
        . "Carta rovinata;;;1;;\n"                      // 6: to exclude
        . "Pikachu & Zekrom GX TAG TEAM;;;1;;\n"        // 7: a card name, not a slab
        . "Mew ex;TSI;200;1;;30\n";                     // 8: no cost written
    $p = bx_import_create($ishop, $iuser, ['file_name' => 'misto.csv', 'text' => $csv, 'options' => ['cost_pct' => 50]]);
    $row = fn (array $p, int $n) => array_values(array_filter($p['rows'], fn ($r) => $r['row'] === $n))[0];
    eq([0.0, true], [$row($p, 2)['cost'], $row($p, 2)['cost_free']], 'Gratis read as 0');
    $ids = array_column($row($p, 2)['candidates'], 'card_id');
    sort($ids);
    eq(['tsi-086', 'tst-086'], $ids, 'two cards to choose from');
    ok(in_array('tst-125', array_column($row($p, 3)['candidates'], 'card_id'), true), 'a name alone: the cards with that name');
    eq(['sigillato', null], [$row($p, 5)['category'], $row($p, 7)['grader']], 'a display is sealed; TAG TEAM is a name');
    $p = bx_import_update($ishop, $p['id'], ['overrides' => [
        '2' => ['card_id' => 'tst-086'], '3' => ['card_id' => 'tst-125'], '4' => ['set_id' => 'tsi'], '6' => ['skip' => true],
        '7' => ['category' => 'altro'],
    ]]);
    eq(['carta', 'tst-086', 'scelta a mano'], [$row($p, 2)['status'], $row($p, 2)['card']['card_id'], $row($p, 2)['how']], 'chosen card');
    eq(['carta', 'tsi-086'], [$row($p, 4)['status'], $row($p, 4)['card']['card_id'] ?? null], 'set pointed by hand, found by name');
    eq(['saltata', 'esclusa a mano'], [$row($p, 6)['status'], $row($p, 6)['problem']], 'excluded');
    $p = bx_import_update($ishop, $p['id'], ['overrides' => ['6' => null]]);
    eq('generico', $row($p, 6)['status'], 'back to what the file says');
    fails(422, fn () => bx_import_update($ishop, $p['id'], ['overrides' => ['2' => ['card_id' => 'non-esiste']]]), 'unknown card');
    bx_import_confirm($ishop, $iuser, $p['id']);
    $garde = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tst-086' AND lang = 'it' AND grader IS NULL AND sku LIKE '%OBF%'", [$ishop['id']]);
    $costs = array_column(bx_lots_of($garde['id']), 'cost');
    eq(0.0, end($costs), 'the gift stays 0 (the 50% rule only fills missing costs)');
    $mew = row("SELECT * FROM biz_products WHERE shop_id = ? AND card_id = 'tsi-200' AND sku LIKE '%TSI-200-IT-NM-N'", [$ishop['id']]);
    eq([15.0], array_column(bx_lots_of($mew['id']), 'cost'), 'missing cost: 50% of the price, as asked');
    $listed = bx_products_with_costs([row("SELECT * FROM biz_products WHERE shop_id = ? AND name = 'Display Ossidiana Infuocata'", [$ishop['id']])])[0];
    eq(['sigillato', 110.0, 110.0, 1], [$listed['category'], $listed['cost_min'], $listed['cost_max'], $listed['lots']], 'listed with category and lot costs');
});

test('row-level security: inside a shop, PostgreSQL itself shows and accepts only that shop\'s rows', function () use ($ishop, $iuser, $shop) {
    $tables = rows("SELECT c.relname, c.relrowsecurity, EXISTS (SELECT 1 FROM pg_policies p WHERE p.tablename = c.relname AND p.policyname = 'shop_rows') AS policy
                    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relname LIKE 'biz\\_%'");
    $open = array_column(array_filter($tables, fn ($t) => !$t['relrowsecurity'] || !$t['policy']), 'relname');
    eq([], $open, 'every biz_ table is locked (a new table without a rule shows up here)');
    $mine = (int) row('SELECT COUNT(*) AS n FROM biz_products WHERE shop_id = ?', [$ishop['id']])['n'];
    $lines = (int) row('SELECT COUNT(*) AS n FROM biz_order_lines l JOIN biz_orders o ON o.id = l.order_id WHERE o.shop_id = ?', [$ishop['id']])['n'];
    ok((int) row('SELECT COUNT(*) AS n FROM biz_products')['n'] > $mine, 'outside a shop (worker, tools) every row is there');
    bx_rls_enter_shop($ishop['id']);
    try {
        eq($mine, (int) row('SELECT COUNT(*) AS n FROM biz_products')['n'], 'no WHERE, still only this shop');
        eq($lines, (int) row('SELECT COUNT(*) AS n FROM biz_order_lines')['n'], 'order lines through their orders');
        eq(0, (int) row('SELECT COUNT(*) AS n FROM biz_shops WHERE id = ?', [$shop['id']])['n'], 'another shop does not exist');
        $refused = false;
        try {
            run("INSERT INTO biz_products (id, shop_id, sku, name, created_at, updated_at) VALUES (?, ?, 'X-RLS', 'Intruso', 0, 0)", [bx_id(), $shop['id']]);
        } catch (PDOException $e) {
            $refused = $e->getCode() === '42501';
        }
        ok($refused, 'a row for another shop is refused');
        $stmt = db()->prepare('UPDATE biz_products SET name = name WHERE shop_id = ?');
        $stmt->execute([$shop['id']]);
        eq(0, $stmt->rowCount(), 'another shop\'s rows cannot be changed');
        // The shop's own work runs as before under the lock.
        $p = bx_import_create($ishop, $iuser, ['file_name' => 'rls.csv', 'text' => "Nome;Set;Numero;Qta;Costo\nSprigatito;OBF;13;2;0,20\n"]);
        $r = bx_import_confirm($ishop, $iuser, $p['id']);
        ok($r['finished'] && $r['tally']['loaded_copies'] === 2, 'import under the lock');
        $sprig = row("SELECT * FROM biz_products WHERE card_id = 'tst-013' AND lang = 'it' AND grader IS NULL");
        $sale = bx_record_order($ishop, $iuser, ['channel' => 'banco', 'lines' => [['product_id' => $sprig['id'], 'qty' => 1, 'unit_price' => 1]]]);
        eq('consegnato', $sale['status'], 'counter sale under the lock');
        ok(bx_overview($ishop)['stock']['products'] > 0, 'overview under the lock');
    } finally {
        bx_rls_leave();
    }
    ok((int) row('SELECT COUNT(*) AS n FROM biz_products')['n'] > $mine, 'back outside: everything visible again');
});

test('areas: a shop member chooses Personale or Lavoro once per session, and each area refuses the other', function () {
    [$ashop, $owner] = make_shop('area');
    $loose = bin2hex(random_bytes(16));
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$loose, 'sciolto@esempio.test', 'it', time()]);
    $session = function (string $userId): array {
        $hash = bin2hex(random_bytes(32));
        run('INSERT INTO acct_sessions (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)', [$hash, $userId, time(), time() + 3600]);
        return row('SELECT u.*, s.token_hash AS session, s.area FROM acct_sessions s JOIN acct_users u ON u.id = s.user_id WHERE s.token_hash = ?', [$hash]);
    };
    // Someone with no shop: never asked, always personal.
    $l = $session($loose);
    eq(false, area_state($l)['needs_area'], 'no shop: no choice');
    area_require($l, AREA_PERSONAL);
    fails(403, fn () => area_choose($l, AREA_WORK), 'Lavoro without a shop');
    // A member: must choose first.
    $o = $session($owner['id']);
    ok(area_state($o)['needs_area'], 'member: choice needed');
    eq('owner', area_state($o)['shop']['role'], 'role told');
    fails(409, fn () => area_require($o, AREA_PERSONAL), 'collection before choosing');
    fails(409, fn () => area_require($o, AREA_WORK), 'shop before choosing');
    fails(422, fn () => area_choose($o, 'tutti'), 'unknown area');
    $o = area_choose($o, AREA_PERSONAL);
    eq(AREA_PERSONAL, row('SELECT area FROM acct_sessions WHERE token_hash = ?', [$o['session']])['area'], 'saved on the session');
    area_require($o, AREA_PERSONAL);
    $e = fails(403, fn () => area_require($o, AREA_WORK), 'shop from Personale');
    eq(AREA_PERSONAL, $e->extra['area'], 'says where it is');
    fails(409, fn () => area_choose($o, AREA_WORK), 'switching without signing out');
    area_choose($o, AREA_PERSONAL);  // the same again: harmless
    // A new sign-in: a new choice.
    $w = area_choose($session($owner['id']), AREA_WORK);
    area_require($w, AREA_WORK);
    fails(403, fn () => area_require($w, AREA_PERSONAL), 'collection from Lavoro');
    // Creating or joining a shop: that session goes on in Lavoro.
    $l2 = $session($loose);
    area_join_work($l2);
    eq(AREA_WORK, row('SELECT area FROM acct_sessions WHERE token_hash = ?', [$l2['session']])['area'], 'joined: Lavoro');
    db()->exec("DELETE FROM acct_users WHERE id = '$loose'");
});

test('areas: the database keeps Personale and Lavoro apart, and the collection to its owner', function () use ($ishop) {
    $a = bin2hex(random_bytes(16));
    $b = bin2hex(random_bytes(16));
    foreach ([$a, $b] as $i => $u) {
        run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$u, "pers$i@esempio.test", 'it', time()]);
        run('INSERT INTO acct_collections (user_id, items, updated_at) VALUES (?, ?, ?)', [$u, '[{"id":"x","cardId":"tst-013","quantity":' . ($i + 1) . '}]', time()]);
    }
    $refused = function (string $sql, array $args = []): bool {
        try {
            run($sql, $args);
        } catch (PDOException $e) {
            return $e->getCode() === '42501';
        }
        return false;
    };
    area_enter_personal($a);
    try {
        eq(1, (int) row('SELECT COUNT(*) AS n FROM acct_collections')['n'], 'only my collection');
        eq($a, row('SELECT user_id FROM acct_collections')['user_id'], 'and it is mine');
        ok($refused('SELECT 1 FROM biz_products LIMIT 1'), 'no shop table from Personale');
        ok($refused('SELECT 1 FROM biz_shops LIMIT 1'), 'not even the shops');
        ok($refused('SELECT 1 FROM acct_sessions LIMIT 1'), 'no sign-in data');
        ok($refused('UPDATE acct_collections SET items = ? WHERE user_id = ?', ['[]', $b]) || (int) row("SELECT COUNT(*) AS n FROM acct_collections WHERE items = '[]'")['n'] === 0, 'someone else\'s collection untouched');
        run('UPDATE acct_collections SET updated_at = updated_at + 1 WHERE user_id = ?', [$a]);
        ok(row('SELECT COUNT(*) AS n FROM cards')['n'] >= 0, 'catalogue readable');
    } finally {
        area_leave_personal();
    }
    eq('[{"id":"x","cardId":"tst-013","quantity":2}]', str_replace(' ', '', row('SELECT items FROM acct_collections WHERE user_id = ?', [$b])['items']), 'b intact');
    bx_rls_enter_shop($ishop['id']);
    try {
        ok($refused('SELECT 1 FROM acct_collections LIMIT 1'), 'no collection from Lavoro');
        ok($refused('SELECT 1 FROM acct_scan_counts LIMIT 1'), 'no scan counts from Lavoro');
        ok($refused('SELECT 1 FROM acct_listings LIMIT 1'), 'no listings from Lavoro');
        ok((int) row('SELECT COUNT(*) AS n FROM acct_users')['n'] > 0, 'e-mail addresses for the team');
    } finally {
        bx_rls_leave();
    }
    db()->exec("DELETE FROM acct_users WHERE id IN ('$a', '$b')");
});

test('employee pass: Pro, a VAT number and work in the last 30 days; gone when one is missing', function () {
    [$pshop, $powner] = make_shop('pass');
    $staff = bin2hex(random_bytes(16));
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$staff, 'commesso.pass@esempio.test', 'it', time()]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$pshop['id'], $staff, 'staff', time()]);
    eq(null, area_pass($staff), 'no VAT number: no pass');
    run('UPDATE biz_shops SET vat = ? WHERE id = ?', ['IT01234567890', $pshop['id']]);
    eq(null, area_pass($staff), 'no work yet: no pass');
    make_session($pshop, $powner);
    eq('La Tana del Drago', area_pass($staff)['shop'] ?? null, 'pass');
    ok(area_pass($powner['id']) !== null, 'the owner too');
    run("UPDATE biz_shops SET plan = 'free' WHERE id = ?", [$pshop['id']]);
    eq(null, area_pass($staff), 'Free: no pass');
    run("UPDATE biz_shops SET plan = 'pro', plan_until = ? WHERE id = ?", [time() - 10, $pshop['id']]);
    eq(null, area_pass($staff), 'Pro expired: no pass');
    run('UPDATE biz_shops SET plan_until = NULL WHERE id = ?', [$pshop['id']]);
    run('DELETE FROM biz_members WHERE user_id = ?', [$staff]);
    eq(null, area_pass($staff), 'left the shop: no pass');
    db()->exec("DELETE FROM acct_users WHERE id = '$staff'");
});

// ---------------------------------------------------------------- archive, backup and restore
function arch_qty(string $shopId, string $sku): int
{
    return (int) (row('SELECT qty_on_hand FROM biz_products WHERE shop_id = ? AND sku = ?', [$shopId, $sku])['qty_on_hand'] ?? -1);
}
/** Everything the shop has so far happened $seconds ago (restores work by time). */
function arch_age(string $shopId, int $seconds): void
{
    run('UPDATE biz_moves SET created_at = created_at - ? WHERE shop_id = ?', [$seconds, $shopId]);
    run('UPDATE biz_lots SET created_at = created_at - ? WHERE shop_id = ?', [$seconds, $shopId]);
    run('UPDATE biz_price_history SET valid_from = valid_from - ? WHERE product_id IN (SELECT id FROM biz_products WHERE shop_id = ?)', [$seconds, $shopId]);
    run('UPDATE biz_product_changes SET at = at - ? WHERE shop_id = ?', [$seconds, $shopId]);
}
function arch_shop(string $suffix): array
{
    [$shop, $user] = make_shop($suffix);
    $imp = bx_import_create($shop, $user, ['file_name' => 'magazzino.csv', 'text' => "Nome;Codice;Qta;Costo;Prezzo;Categoria\nBustina Alfa;BA1;10;2,00;4,00;sigillato\nBox Beta;BB2;3;50,00;90,00;sigillato\nRaccoglitore;RC3;5;Gratis;12,00;accessorio\n"]);
    $done = bx_import_confirm($shop, $user, $imp['id']);
    ok($done['finished'], 'stock loaded');
    return [$shop, $user, $imp['id']];
}

test('archive: numbers per shop, versions, search, files for the staff and who read them, keeping dates', function () {
    [$shop, $owner] = make_shop('archivio');
    [$other] = make_shop('archivio2');
    $a = bx_file_store($shop['id'], $owner['id'], ['folder' => 'legale', 'kind' => 'dpa', 'title' => 'Accordo sul trattamento', 'file_name' => 'dpa.txt', 'retain_until' => '2099-12-31'],
        "Accordo ai sensi dell'art. 28 GDPR tra La Tana del Drago e Cardoscope");
    $b = bx_file_store($shop['id'], $owner['id'], ['folder' => 'legale', 'kind' => 'informativa_dipendenti', 'title' => 'Informativa', 'file_name' => 'informativa.txt', 'for_staff' => true], 'Informativa per i dipendenti, art. 13');
    $x = bx_file_store($other['id'], null, ['folder' => 'altro', 'file_name' => 'x.txt'], 'altro negozio');
    eq([1, 2, 1], [(int) $a['number'], (int) $b['number'], (int) $x['number']], 'numbers count per shop');
    eq(hash('sha256', 'Informativa per i dipendenti, art. 13'), $b['sha256'], 'fingerprint');
    eq('Informativa per i dipendenti, art. 13', bx_file_bytes($b), 'content back intact');
    // A new version: same folder and kind, version 2, the old one still there.
    $b2 = bx_file_store($shop['id'], $owner['id'], ['replaces' => 2, 'file_name' => 'informativa-2027.txt'], 'Informativa aggiornata, art. 13 e videosorveglianza');
    eq([3, 2, 'legale', true], [(int) $b2['number'], (int) $b2['version'], $b2['folder'], (bool) $b2['for_staff']], 'version 2');
    fails(409, fn () => bx_file_store($shop['id'], $owner['id'], ['replaces' => 2, 'file_name' => 'z.txt'], 'z'), 'a version of an old version');
    $list = bx_files_list($shop, [], false)['files'];
    eq([3, 1], array_column($list, 'number'), 'latest versions only');
    eq([1], array_column(bx_files_list($shop, ['q' => 'GDPR'], false)['files'], 'number'), 'found by a word inside');
    eq([3], array_column(bx_files_list($shop, ['q' => 'videosorveglianza'], false)['files'], 'number'), 'and inside the new version');
    eq(2, count(bx_files_list($shop, ['all_versions' => 1, 'folder' => 'legale'], false)['files']) - 1, 'all versions on request');
    // The staff: only what is meant for them; they confirm reading.
    $staff = bin2hex(random_bytes(16));
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$staff, 'lettore@esempio.test', 'it', time()]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$shop['id'], $staff, 'staff', time()]);
    $seen = bx_files_list($shop, [], true, $staff)['files'];
    eq([3], array_column($seen, 'number'), 'staff see the notice only');
    eq(false, $seen[0]['acked'], 'not read yet');
    fails(404, fn () => bx_file_get($shop, 1, true), 'staff and the agreement');
    bx_file_ack($shop, ['id' => $staff], 3);
    eq(true, bx_files_list($shop, [], true, $staff)['files'][0]['acked'], 'read');
    eq('lettore@esempio.test', bx_file_acks($shop, bx_file_get($shop, 3))[0]['email'], 'the owner sees who');
    // Keeping dates.
    fails(409, fn () => bx_file_delete($shop, 1), 'kept until 2099');
    bx_file_delete($shop, 3);
    fails(404, fn () => bx_file_get($shop, 3), 'gone');
    fails(413, fn () => bx_file_store($shop['id'], null, ['file_name' => 'big.bin'], str_repeat('x', BX_FILE_MAX_BYTES + 1)), 'too big');
    db()->exec("DELETE FROM acct_users WHERE id = '$staff'");
});

test('restore to a moment: purchases, adjustments and gifts undone, sales kept, prices and category back; then the restore undone', function () {
    [$shop, $user] = arch_shop('ripristino');
    $alfa = row("SELECT * FROM biz_products WHERE shop_id = ? AND sku = 'GEN-BA1'", [$shop['id']]);
    arch_age($shop['id'], 300);
    $point = bx_restore_point_add($shop, $user, ['label' => 'Prima di sabato']);
    run('UPDATE biz_restore_points SET at = ? WHERE id = ?', [time() - 200, $point['id']]);
    // After the point: a purchase, a loss, a gift, a sale, a new price, a new category.
    bx_move($shop['id'], $alfa['id'], 'carico_acquisto', 6, ['unit_cost_cents' => 150, 'doc_type' => 'acquisto', 'doc_id' => 'A-1']);
    bx_move($shop['id'], $alfa['id'], 'rettifica', -2, ['note' => 'rovinate']);
    $box = row("SELECT * FROM biz_products WHERE shop_id = ? AND sku = 'GEN-BB2'", [$shop['id']]);
    bx_move($shop['id'], $box['id'], 'scarico_omaggio', -1);
    bx_record_order($shop, $user, ['channel' => 'banco', 'lines' => [['product_id' => $alfa['id'], 'qty' => 3, 'unit_price' => 4]]]);
    bx_set_price($shop['id'], $alfa['id'], 550);
    run("UPDATE biz_products SET category = 'altro' WHERE id = ?", [$alfa['id']]);
    bx_product_changes($shop['id'], $alfa, row('SELECT * FROM biz_products WHERE id = ?', [$alfa['id']]), $user['id']);
    eq(11, arch_qty($shop['id'], 'GEN-BA1'), '10 + 6 - 2 - 3');
    eq(2, arch_qty($shop['id'], 'GEN-BB2'), '3 - 1');

    $preview = bx_restore_preview($shop, $user, ['point' => $point['id']]);
    eq('anteprima', $preview['status'], 'a preview first');
    eq([6, 3], [$preview['copies_out'], $preview['copies_in']], 'the purchase out; the loss and the gift back');
    eq([1, 1], [$preview['prices'], $preview['fields']], 'a price and a category');
    eq(11, arch_qty($shop['id'], 'GEN-BA1'), 'nothing changed by the preview');
    $other = bx_restore_preview($shop, $user, ['at' => time() - 100]);  // two previews may wait side by side
    eq('scartato', bx_restore_discard($shop, $other['number'])['status'], 'a preview discarded');
    $done = bx_restore_apply($shop, $user, $preview['number']);
    ok($done['finished'], 'applied');
    // Back to 10, minus the 3 sold (they stay sold) = 7. The purchase's lot is gone; the lost copies are back in their lot.
    eq(7, arch_qty($shop['id'], 'GEN-BA1'), 'Bustina Alfa back, sales kept');
    eq(3, arch_qty($shop['id'], 'GEN-BB2'), 'the gift back');
    $alfaNow = row('SELECT * FROM biz_products WHERE id = ?', [$alfa['id']]);
    eq([400, 'sigillato'], [(int) $alfaNow['price_cents'], $alfaNow['category']], 'price and category back');
    eq(0, (int) row("SELECT COALESCE(SUM(qty_left), 0) AS n FROM biz_lots WHERE product_id = ? AND unit_cost_cents = 150", [$alfa['id']])['n'], 'no copies left from the purchase');
    fails(409, fn () => bx_restore_apply($shop, $user, $preview['number']), 'not twice');
    eq(true, bx_stock_check($shop['id'])['ok'], 'ledger still adds up');

    // Undo the restore: everything as before it.
    $undo = bx_restore_preview($shop, $user, ['doc' => 'ripristino:' . $preview['number']]);
    bx_restore_apply($shop, $user, $undo['number']);
    eq([11, 2], [arch_qty($shop['id'], 'GEN-BA1'), arch_qty($shop['id'], 'GEN-BB2')], 'the restore undone');
    $alfaNow = row('SELECT * FROM biz_products WHERE id = ?', [$alfa['id']]);
    eq([550, 'altro'], [(int) $alfaNow['price_cents'], $alfaNow['category']], 'price and category as after');
    eq(true, bx_stock_check($shop['id'])['ok'], 'ledger adds up');
});

test('restore: one document undone; copies already sold listed, never taken from other lots', function () {
    [$shop, $user, $importId] = arch_shop('undodoc');
    $alfa = row("SELECT * FROM biz_products WHERE shop_id = ? AND sku = 'GEN-BA1'", [$shop['id']]);
    bx_move($shop['id'], $alfa['id'], 'carico_acquisto', 4, ['unit_cost_cents' => 100, 'doc_type' => 'acquisto', 'doc_id' => 'A-9']);
    bx_record_order($shop, $user, ['channel' => 'banco', 'lines' => [['product_id' => $alfa['id'], 'qty' => 12, 'unit_price' => 4]]]);  // FIFO: all 10 from the import, 2 from the purchase
    $p = bx_restore_preview($shop, $user, ['doc' => 'acquisto:A-9']);
    eq([4, 2], [$p['copies_out'], $p['short_copies']], 'undo 4, but 2 are sold');
    bx_restore_apply($shop, $user, $p['number']);
    eq(0, arch_qty($shop['id'], 'GEN-BA1'), 'only the 2 left of that purchase taken out');
    $r = bx_restore_out(row('SELECT * FROM biz_restores WHERE shop_id = ? AND number = ?', [$shop['id'], $p['number']]));
    eq(2, $r['result']['already_gone'][0]['copies'] ?? null, 'listed as already gone');
    // An import undone as a document: what is left of it.
    $q = bx_restore_preview($shop, $user, ['doc' => "import:$importId"]);
    bx_restore_apply($shop, $user, $q['number']);
    eq([0, 0, 0], [arch_qty($shop['id'], 'GEN-BA1'), arch_qty($shop['id'], 'GEN-BB2'), arch_qty($shop['id'], 'GEN-RC3')], 'import undone');
    fails(404, fn () => bx_restore_preview($shop, $user, ['doc' => 'acquisto:NESSUNO']), 'unknown document');
});

test('snapshot before every import, and a snapshot restore that aligns a stock the ledger lost track of', function () {
    [$shop, $user, $importId] = arch_shop('foto');
    $snap = row('SELECT * FROM biz_snapshots WHERE shop_id = ? AND import_id = ?', [$shop['id'], $importId]);
    ok($snap !== null, 'taken before the import');
    eq(0, (int) $snap['copies'], 'empty shop then');
    arch_age($shop['id'], 300);
    run('UPDATE biz_snapshots SET created_at = created_at - 400 WHERE shop_id = ?', [$shop['id']]);
    $manual = bx_snapshot_take($shop['id'], 'manuale', $user['id']);
    run('UPDATE biz_snapshots SET created_at = ? WHERE shop_id = ? AND number = ?', [time() - 200, $shop['id'], $manual['number']]);
    eq([3, 18], [$manual['products'], $manual['copies']], '3 products, 10 + 3 + 5 copies');
    $alfa = row("SELECT * FROM biz_products WHERE shop_id = ? AND sku = 'GEN-BA1'", [$shop['id']]);
    bx_move($shop['id'], $alfa['id'], 'carico_acquisto', 5, ['unit_cost_cents' => 100]);
    run("UPDATE biz_products SET qty_on_hand = qty_on_hand + 7 WHERE id = ?", [$alfa['id']]);  // changed without a move
    $check = bx_stock_check($shop['id']);
    eq(false, $check['ok'], 'the check sees it');
    eq(['GEN-BA1', 22, 15], [$check['differences'][0]['sku'], $check['differences'][0]['stock'], $check['differences'][0]['moves']], 'stock 22, moves 15');
    $p = bx_restore_preview($shop, $user, ['snapshot' => $manual['number']]);
    bx_restore_apply($shop, $user, $p['number']);
    eq(10, arch_qty($shop['id'], 'GEN-BA1'), 'back to what the snapshot recorded');
    // Only the last BX_SNAPSHOTS_KEPT stay.
    for ($i = 0; $i < BX_SNAPSHOTS_KEPT + 2; $i++) {
        bx_snapshot_take($shop['id'], 'manuale', null);
    }
    eq(BX_SNAPSHOTS_KEPT, (int) row('SELECT COUNT(*) AS n FROM biz_snapshots WHERE shop_id = ?', [$shop['id']])['n'], 'old snapshots go');
});

test('backup: a .zip in the archive, loaded back through the import to the same quantities; monthly by the worker for Pro', function () use ($ishop) {
    [$shop, $user] = arch_shop('backup');
    $alfa = row("SELECT * FROM biz_products WHERE shop_id = ? AND sku = 'GEN-BA1'", [$shop['id']]);
    bx_move($shop['id'], $alfa['id'], 'carico_acquisto', 4, ['unit_cost_cents' => 150]);  // a second lot, another cost
    $file = bx_backup_export($shop, $user['id']);
    eq(['backup', 'backup_magazzino'], [$file['folder'], $file['kind']], 'in the backup folder');
    $tmp = tempnam(sys_get_temp_dir(), 't');
    file_put_contents($tmp, bx_file_bytes(bx_file_get($shop, $file['number'])));
    $zip = new ZipArchive();
    $zip->open($tmp);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    $products = $zip->getFromName('prodotti.csv');
    $zip->close();
    unlink($tmp);
    sort($names);
    eq(['LEGGIMI.txt', 'lotti.csv', 'movimenti.csv', 'prezzi.csv', 'prodotti.csv'], $names, 'the files inside');
    ok(str_contains($products, 'GEN-BA1;"Bustina Alfa"') || str_contains($products, 'GEN-BA1;Bustina Alfa;'), 'rows by product code');
    ok(str_contains($products, ';Gratis;'), 'a free lot written as Gratis');
    eq(2, substr_count($products, "\nGEN-BA1;"), 'two lots, two rows');
    // Stock changes, then back to the backup's quantities through the import.
    bx_move($shop['id'], $alfa['id'], 'rettifica', -9, ['note' => 'contate male']);
    $box = row("SELECT * FROM biz_products WHERE shop_id = ? AND sku = 'GEN-BB2'", [$shop['id']]);
    bx_move($shop['id'], $box['id'], 'carico_acquisto', 2, ['unit_cost_cents' => 5000]);
    $imp = bx_backup_to_import($shop, $user, $file['number']);
    eq('allinea', $imp['options']['mode'] ?? null, 'set to bring quantities to the file');
    do {
        $r = bx_import_confirm($shop, $user, $imp['id']);
    } while (!$r['finished']);
    eq([14, 3, 5], [arch_qty($shop['id'], 'GEN-BA1'), arch_qty($shop['id'], 'GEN-BB2'), arch_qty($shop['id'], 'GEN-RC3')], 'quantities of the backup');
    eq(3, (int) row('SELECT COUNT(*) AS n FROM biz_products WHERE shop_id = ?', [$shop['id']])['n'], 'the same products, none new');
    // The plan: monthly for Pro; Free shops by hand only.
    eq('mese', bx_backup_plan($shop)['every'], 'Pro: monthly');
    run('UPDATE biz_backup_plans SET last_run_at = ? WHERE shop_id = ?', [time() - 31 * 86400, $shop['id']]);
    ok(bx_backups_due(500) >= 1, 'the worker makes the due one');
    eq(0, count(array_filter(rows("SELECT shop_id FROM biz_backup_plans WHERE shop_id = ? AND last_run_at < ?", [$shop['id'], time() - 60]))), 'and it is recent now');
    bx_backup_plan_save($shop, ['every' => 'mese', 'keep_last' => 2]);
    bx_backup_export($shop, $user['id']);
    bx_backup_export($shop, $user['id']);
    eq(2, count(bx_files_list($shop, ['kind' => 'backup_magazzino'], false)['files']), 'only the last 2 kept');
    [$free] = make_shop('backupfree', 'free');
    eq('mai', bx_backup_plan($free)['every'], 'Free: none by default');
    fails(402, fn () => bx_backup_plan_save($free, ['every' => 'mese']), 'automatic is Pro');
    eq('backup_magazzino', bx_backup_export($free, null)['kind'], 'by hand: Free too');
});

test('team retention: holidays, and when the monthly deletion runs (midnight of the 1st, or 19:00 of the next working day)', function () {
    ok(in_array('2026-04-06', bx_it_holidays(2026), true), 'Easter Monday 2026');
    ok(in_array('2027-03-29', bx_it_holidays(2027), true), 'Easter Monday 2027');
    $at = fn (int $y, int $m) => (new DateTimeImmutable('@' . bx_team_purge_at($y, $m)))->setTimezone(bx_team_zone())->format('Y-m-d H:i');
    eq('2027-02-01 00:00', $at(2027, 2), 'a Monday 1st: at midnight');
    eq('2027-01-02 19:00', $at(2027, 1), '1 January: Saturday 2nd is a working day for a shop');
    eq('2026-11-02 19:00', $at(2026, 11), 'All Saints on a Sunday: Monday');
    eq('2027-05-03 19:00', $at(2027, 5), '1 May on a Saturday, then Sunday: Monday');
    eq('2027-08-02 19:00', $at(2027, 8), 'a Sunday 1st');
    eq('2029-04-03 19:00', $at(2029, 4), 'a Sunday 1st, then Easter Monday: Tuesday');
    eq(0, bx_team_purges_due((new DateTimeImmutable('2027-01-02 18:59', bx_team_zone()))->getTimestamp()), 'not before 19:00');
});

test('team retention: the summary goes to the archive, then the months before are deleted; the month in progress stays', function () {
    [$shop, $owner] = make_shop('retention');
    $staff = bin2hex(random_bytes(16));
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$staff, 'mese@esempio.test', 'it', time()]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$shop['id'], $staff, 'staff', time()]);
    $cutoff = bx_team_month_start();
    $old = $cutoff - 10 * 86400;
    $oldDay = (new DateTimeImmutable('@' . $old))->setTimezone(bx_team_zone())->format('Y-m-d');
    $today = bx_team_today();
    $sid = $shop['id'];
    foreach ([$oldDay, $today] as $d) {
        run('INSERT INTO biz_team_days (shop_id, user_id, day, first_at) VALUES (?, ?, ?, ?)', [$sid, $staff, $d, time()]);
        run('INSERT INTO biz_team_overtime (id, shop_id, user_id, day, minutes, note, created_by, created_at) VALUES (?, ?, ?, ?, 75, ?, ?, ?)', [bx_id(), $sid, $staff, $d, 'Inventario', $owner['id'], time()]);
        run('INSERT INTO biz_team_tasks (id, shop_id, user_id, day, title, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [bx_id(), $sid, $staff, $d, 'Vetrina', $owner['id'], time()]);
    }
    run("INSERT INTO biz_team_alerts (id, shop_id, user_id, kind, created_by, created_at) VALUES (?, ?, ?, 'giallo', ?, ?)", [bx_id(), $sid, $staff, $owner['id'], $old]);
    run("INSERT INTO biz_team_alerts (id, shop_id, user_id, kind, until_at, created_by, created_at) VALUES (?, ?, ?, 'rosso', ?, ?, ?)", [bx_id(), $sid, $staff, time() + 3600, $owner['id'], $cutoff - 60]);
    run('INSERT INTO biz_team_calls (id, shop_id, user_id, topic, created_at) VALUES (?, ?, ?, ?, ?)', [bx_id(), $sid, $staff, 'cliente', $old]);
    run('INSERT INTO biz_team_badges (shop_id, user_id, badge, earned_at) VALUES (?, ?, ?, ?)', [$sid, $staff, 'scan_100', $old]);
    $target = bx_id();
    $lastDay = (new DateTimeImmutable('@' . ($cutoff - 1)))->setTimezone(bx_team_zone())->format('Y-m-d');
    run("INSERT INTO biz_team_targets (id, shop_id, user_id, measure, threshold, day_from, day_to, bonus, created_by, created_at) VALUES (?, ?, ?, 'days', 1, ?, ?, 'Buono da 30 €', ?, ?)",
        [$target, $sid, $staff, substr($lastDay, 0, 8) . '01', $lastDay, $owner['id'], $old]);
    run('INSERT INTO biz_team_target_bonuses (target_id, user_id, given_at, given_by) VALUES (?, ?, ?, ?)', [$target, $staff, $old, $owner['id']]);
    $session = bx_id();
    run("INSERT INTO biz_sessions (id, shop_id, name, game, created_by, created_at) VALUES (?, ?, 'Lotto', 'pokemon', ?, ?)", [$session, $sid, $staff, $old]);
    run("INSERT INTO biz_items (id, session_id, card_id, quantity, scanned_by, created_at) VALUES (?, ?, 'tst-013', 1, ?, ?)", [bx_id(), $session, $staff, $old]);
    run("INSERT INTO biz_items (id, session_id, card_id, quantity, scanned_by, created_at) VALUES (?, ?, 'tst-013', 1, ?, ?)", [bx_id(), $session, $staff, time()]);

    $r = bx_team_purge($shop, $cutoff);
    eq(['days' => 1, 'overtime' => 1, 'tasks' => 1, 'calls' => 1, 'alerts' => 1, 'badges' => 1, 'targets' => 1, 'scans' => 1], $r['deleted'], 'what went');
    $file = bx_file_get($shop, $r['summary']);
    eq(['personale', 'presenze_mese'], [$file['folder'], $file['kind']], 'summary in the archive, folder Personale');
    ok($file['retain_until'] >= date('Y') + 5 . '-12-31' || $file['retain_until'] >= (date('Y') + 4) . '-12-31', 'kept 5 years');
    $csv = bx_file_bytes($file);
    ok(str_contains($csv, "mese@esempio.test;$oldDay;Presenza"), 'the day of presence');
    ok(str_contains($csv, "Straordinario;1:15;Inventario"), 'the overtime');
    ok(str_contains($csv, 'raggiunto') && str_contains($csv, 'Buono da 30 €') && str_contains($csv, 'dato il'), 'the target, its bonus, given');
    ok(!str_contains($csv, $today), 'nothing of this month');
    eq(1, (int) row('SELECT COUNT(*) AS n FROM biz_team_days WHERE shop_id = ?', [$sid])['n'], 'this month stays');
    eq(1, (int) row("SELECT COUNT(*) AS n FROM biz_team_alerts WHERE shop_id = ? AND kind = 'rosso'", [$sid])['n'], 'a red card still running stays');
    eq(1, (int) row('SELECT COUNT(*) AS n FROM biz_items WHERE session_id = ? AND scanned_by IS NOT NULL', [$session])['n'], 'this month\'s scans keep who');
    eq(substr($today, 0, 7), bx_setting($sid, 'team_purged_month'), 'done for this month');
    // The Team shows only the month in progress.
    $past = (new DateTimeImmutable('@' . $old))->setTimezone(bx_team_zone())->format('Y-m');
    fails(410, fn () => bx_team_overview($shop, $past), 'a past month');
    fails(422, fn () => bx_team_overview($shop, substr($today, 0, 4)), 'a whole year');
    fails(422, fn () => bx_team_add_target($shop, $owner, ['measure' => 'cards', 'threshold' => 10, 'from' => $oldDay, 'to' => $today, 'bonus' => 'x']), 'a target across months');
    // Nothing more to do this month; a shop with nothing gets no summary.
    eq(null, bx_team_purge($shop, $cutoff)['summary'], 'no second summary');
    db()->exec("DELETE FROM acct_users WHERE id = '$staff'");
});

test('someone leaving the shop: their summary to the archive first, then their Team data go at once', function () {
    [$shop, $owner] = make_shop('uscita');
    $staff = bin2hex(random_bytes(16));
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$staff, 'esce@esempio.test', 'it', time()]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$shop['id'], $staff, 'staff', time()]);
    $today = bx_team_today();
    run('INSERT INTO biz_team_days (shop_id, user_id, day, first_at) VALUES (?, ?, ?, ?)', [$shop['id'], $staff, $today, time()]);
    run('INSERT INTO biz_team_overtime (id, shop_id, user_id, day, minutes, created_by, created_at) VALUES (?, ?, ?, ?, 30, ?, ?)', [bx_id(), $shop['id'], $staff, $today, $owner['id'], time()]);
    run('INSERT INTO biz_team_days (shop_id, user_id, day, first_at) VALUES (?, ?, ?, ?)', [$shop['id'], $owner['id'], $today, time()]);
    $n = bx_team_person_leaves($shop, $staff, 'esce@esempio.test');
    $file = bx_file_get($shop, $n);
    ok(str_contains($file['title'], 'esce@esempio.test'), 'a summary named after the person');
    $csv = bx_file_bytes($file);
    ok(str_contains($csv, "esce@esempio.test;$today;Presenza") && str_contains($csv, 'Straordinario;0:30'), 'today included');
    eq(0, (int) row('SELECT COUNT(*) AS n FROM biz_team_days WHERE shop_id = ? AND user_id = ?', [$shop['id'], $staff])['n'], 'their days gone');
    eq(1, (int) row('SELECT COUNT(*) AS n FROM biz_team_days WHERE shop_id = ?', [$shop['id']])['n'], 'the others stay');
    db()->exec("DELETE FROM acct_users WHERE id = '$staff'");
});

test('imported files: their rows go 30 days after the import; stock, summary and undo stay', function () {
    [$shop, $user] = make_shop('dimentica');
    $imp = bx_import_create($shop, $user, ['file_name' => 'fornitore.csv', 'text' => "Nome;Codice;Qta;Costo\nBustina;BX1;4;2,00\n"]);
    bx_import_confirm($shop, $user, $imp['id']);
    eq(0, bx_import_forget_old(), 'not yet');
    run('UPDATE biz_imports SET applied_at = ?, created_at = ? WHERE id = ?', [time() - 31 * 86400, time() - 31 * 86400, $imp['id']]);
    ok(bx_import_forget_old() >= 1, 'forgotten after 30 days');
    $row = row('SELECT raw, lines, result, summary, status FROM biz_imports WHERE id = ?', [$imp['id']]);
    eq(['{}', '[]', 'importato'], [$row['raw'], $row['lines'], $row['status']], 'rows gone');
    ok(isset(json_decode($row['result'], true)['tally']) && json_decode($row['summary'], true) !== null, 'tally and summary kept');
    bx_import_out(bx_import_get($shop, $imp['id']));  // still opens
    eq(0, bx_import_undo($shop, $user, $imp['id'])['copies_taken_back'] - 4, 'undo still works');
});

test('onerous clauses: approved with a code by e-mail, proof kept; a wrong code or other clauses refused', function () {
    [$shop, $owner] = make_shop('clausole');
    run('UPDATE biz_shops SET terms_version = NULL WHERE id = ?', [$shop['id']]);
    $shop = row('SELECT * FROM biz_shops WHERE id = ?', [$shop['id']]);
    fails(409, fn () => bx_clauses_send_code($shop, $owner), 'terms first');
    run('UPDATE biz_shops SET terms_version = ? WHERE id = ?', [BUSINESS_TERMS_VERSION, $shop['id']]);
    $shop = row('SELECT * FROM biz_shops WHERE id = ?', [$shop['id']]);
    eq(false, bx_clauses_signed($shop), 'not yet');
    $sent = bx_clauses_send_code($shop, $owner);
    ok(str_contains($sent['sent_to'], '@esempio.test'), 'masked address');
    // The code went by e-mail; here a known one replaces it.
    $id = row('SELECT id FROM biz_clause_codes WHERE shop_id = ? AND used_at IS NULL', [$shop['id']])['id'];
    run('UPDATE biz_clause_codes SET code_hash = ? WHERE id = ?', [code_hash($id, '123456'), $id]);
    $e = fails(400, fn () => bx_clauses_sign($shop, $owner, '000000'), 'wrong code');
    eq(BX_CLAUSE_CODE_ATTEMPTS - 1, $e->extra['attempts_left'], 'attempts left');
    bx_clauses_sign($shop, $owner, '123 456');
    $shop = row('SELECT * FROM biz_shops WHERE id = ?', [$shop['id']]);
    eq(true, bx_clauses_signed($shop), 'signed');
    $proof = row('SELECT * FROM biz_clause_signatures WHERE shop_id = ?', [$shop['id']]);
    eq([$owner['email'], BUSINESS_TERMS_VERSION, bx_clauses_hash()], [$proof['email'], $proof['version'], $proof['clauses_hash']], 'proof: who, version, fingerprint');
    ok(str_contains($proof['clauses'], 'Tribunale di Milano'), 'the clauses\' text kept');
    fails(410, fn () => bx_clauses_sign($shop, $owner, '123456'), 'a code works once');
    eq(true, business_shop_out($shop, 'owner')['terms']['clauses_signed'], 'told to the app');
    ok(str_contains($proof['clauses'], 'sanzioni disciplinari') && str_contains($proof['clauses'], 'tiene indenne'), 'Team use and the tools clause among those signed');
    $old = array_merge($shop, ['terms_version' => '2026-12-15', 'clauses_hash' => 'old']);
    eq([false, false], [business_shop_out($old, 'owner')['terms']['accepted'], business_shop_out($old, 'owner')['terms']['clauses_signed']], 'new terms: accept and sign again');
});

// ---------------------------------------------------------------- trainer profile
db()->exec("DELETE FROM card_translations WHERE card_id LIKE 'tpr-%' OR card_id LIKE 'magic:tpr-%'");
db()->exec("DELETE FROM cards WHERE card_id LIKE 'magic:tpr-%'");
db()->exec("DELETE FROM sets WHERE set_id = 'magic:tpr'");
db()->exec("DELETE FROM cards WHERE card_id LIKE 'tpr-%'");
db()->exec("DELETE FROM set_translations WHERE set_id = 'tpr'");
db()->exec("DELETE FROM sets WHERE set_id = 'tpr'");
db()->exec("INSERT INTO sets (set_id, abbreviation, official_count, game) VALUES ('tpr', 'TPR', 3, 'pokemon')");
db()->exec("INSERT INTO set_translations (set_id, lang, name) VALUES ('tpr', 'it', 'Set di prova')");
foreach ([['tpr-1', '1', 'Common', '{Fire}', 'Charmander'], ['tpr-2', '2', 'Uncommon', '{Fire}', 'Charmeleon'],
          ['tpr-3', '3', 'Special illustration rare', '{Fire}', 'Charizard ex'], ['tpr-4', '4', 'Hyper rare', '{Water}', 'Squirtle']] as [$id, $n, $rarity, $types, $name]) {
    run("INSERT INTO cards (card_id, set_id, local_number, rarity, types, game) VALUES (?, 'tpr', ?, ?, ?::text[], 'pokemon')", [$id, $n, $rarity, $types]);
    run("INSERT INTO card_translations (card_id, lang, name, image_url) VALUES (?, 'it', ?, ?)", [$id, $name, "https://img.test/$id"]);
}

db()->exec("INSERT INTO sets (set_id, abbreviation, release_date, game) VALUES ('magic:tpr', 'TPR', '1999-02-15', 'magic')");
foreach ([['magic:tpr-1', '1', 'mythic'], ['magic:tpr-2', '2', 'common'], ['magic:tpr-3', '3', 'special']] as [$id, $n, $rarity]) {
    run("INSERT INTO cards (card_id, set_id, local_number, rarity, game) VALUES (?, 'magic:tpr', ?, ?, 'magic')", [$id, $n, $rarity]);
    run("INSERT INTO card_translations (card_id, lang, name, image_url) VALUES (?, 'en', ?, ?)", [$id, "Magic $n", "https://cards.scryfall.io/normal/front/$n.jpg?1"]);
}

function profile_user(string $suffix): string
{
    $id = 'test' . $suffix . str_repeat('1', 28 - strlen($suffix));
    run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$id, "$suffix@esempio.test", 'it', time()]);
    return $id;
}

test('profile: name, birth date and province required; from 14 years; the rest optional and checked', function () {
    $base = ['nickname' => 'Ash', 'birth_date' => '2000-05-22', 'province' => 'va'];
    $in = profile_input($base, '2026-12-17');
    eq(['Ash', 'VA', null, [], null], [$in['nickname'], $in['province'], $in['sex'], $in['interests'], $in['fav_card_id']], 'minimum');
    eq('nickname', fails(422, fn () => profile_input(['nickname' => 'A'] + $base, '2026-12-17'))->extra['field'], 'name too short');
    eq('birth_date', fails(422, fn () => profile_input(['birth_date' => '2000-02-30'] + $base, '2026-12-17'))->extra['field'], 'no 30 February');
    eq('birth_date', fails(422, fn () => profile_input(['birth_date' => '2030-01-01'] + $base, '2026-12-17'))->extra['field'], 'not born yet');
    $young = fails(422, fn () => profile_input(['birth_date' => '2012-12-18'] + $base, '2026-12-17'), 'under 14');
    eq(true, $young->extra['too_young'], 'told why');
    profile_input(['birth_date' => '2012-12-17'] + $base, '2026-12-17');  // 14 today
    eq('province', fails(422, fn () => profile_input(['province' => 'XX'] + $base, '2026-12-17'))->extra['field'], 'unknown province');
    profile_input(['province' => 'EE'] + $base, '2026-12-17');  // outside Italy
    eq('sex', fails(422, fn () => profile_input(['sex' => 'z'] + $base, '2026-12-17'))->extra['field'], 'sex among the choices');
    eq('nd', profile_input(['sex' => 'nd'] + $base, '2026-12-17')['sex'], 'prefer not to say');
    eq(['collezione', 'scambi'], profile_input(['interests' => ['scambi', 'collezione', 'scambi']] + $base, '2026-12-17')['interests'], 'interests: fixed order, once');
    fails(422, fn () => profile_input(['interests' => ['ballo']] + $base, '2026-12-17'), 'unknown interest');
    eq(['pokemon', 'magic', 'yugioh'], profile_input(['games' => ['yugioh', 'pokemon', 'magic', 'pokemon']] + $base, '2026-12-17')['games'], 'games: several, fixed order, once');
    eq('games', fails(422, fn () => profile_input(['games' => ['scacchi']] + $base, '2026-12-17'))->extra['field'], 'unknown game');
    fails(422, fn () => profile_input(['fav_card_id' => 'nope'] + $base, '2026-12-17'), 'favourite must exist');
    eq('tpr-3', profile_input(['fav_card_id' => 'tpr-3'] + $base, '2026-12-17')['fav_card_id'], 'favourite card');
    eq('fav_card_id', fails(422, fn () => profile_input(['fav_card_id' => 'magic:tpr-1'] + $base, '2026-12-17'))->extra['field'], 'the favourite Pokémon is never a Magic card');
    eq(['14-17', '18-24', '25-34', '55+'], [profile_age_band(14), profile_age_band(18), profile_age_band(34), profile_age_band(70)], 'age bands');
});

test('profile: saved, shown in /me, the age band and the adult flag instead of the date to show', function () {
    $u = profile_user('prof');
    $user = row('SELECT * FROM acct_users WHERE id = ?', [$u]);
    eq(['profile' => null], profile_state($user), 'not filled in: the app asks');
    profile_save($user, ['nickname' => 'Misty', 'birth_date' => '2010-01-10', 'province' => 'GE', 'sex' => 'f', 'fav_card_id' => 'tpr-4', 'playing_since' => '3-10', 'interests' => ['gioco'], 'games' => ['pokemon', 'onepiece']]);
    eq(['pokemon', 'onepiece'], profile_out($u)['games'], 'games kept');
    eq('Misty', profile_state($user)['profile']['nickname'], '/me knows');
    $out = profile_out($u);
    eq(['14-17', false, 'Squirtle', 'Water', 'Set di prova', '4/3'], [$out['age_band'], $out['adult'], $out['fav_card']['name'], $out['fav_card']['type'], $out['fav_card']['set_name'], $out['fav_card']['number']], 'shown');
    profile_save($user, ['nickname' => 'Misty', 'birth_date' => '2010-01-10', 'province' => 'GE', 'drawn' => ['skin' => 's3', 'hair' => 'ricci']]);
    eq(['s3', 'ricci', 'nero'], [profile_out($u)['drawn']['skin'], profile_out($u)['drawn']['hair'], profile_out($u)['drawn']['hair_color']], 'drawn avatar, missing pieces filled');
    profile_save($user, ['nickname' => 'Misty Waterflower', 'birth_date' => '2010-01-10', 'province' => 'GE']);
    eq('ricci', profile_out($u)['drawn']['hair'], 'changing the profile keeps the avatar');
    fails(422, fn () => profile_drawn(['hair' => 'arcobaleno']), 'unknown piece');
    db()->exec("DELETE FROM acct_users WHERE id = '$u'");
    eq(null, row('SELECT 1 AS x FROM acct_profiles WHERE user_id = ?', [$u]), 'gone with the account');
});

test('photo: any common format in, a 512 px square JPEG out, nothing hidden kept', function () {
    $img = imagecreatetruecolor(1200, 800);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
    foreach (['png' => 'imagepng', 'gif' => 'imagegif', 'webp' => 'imagewebp', 'jpeg' => 'imagejpeg'] as $kind => $save) {
        ob_start();
        $save($img);
        $bytes = (string) ob_get_clean();
        $out = profile_avatar_image($bytes);
        $info = getimagesizefromstring($out);
        eq([512, 512, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]], $kind);
    }
    // A JPEG with a comment and camera data: re-drawn, none of it kept.
    ob_start();
    imagejpeg($img);
    $jpeg = (string) ob_get_clean();
    $marker = "\xFF\xFE" . pack('n', 2 + strlen('GPS 45.66N 8.79E')) . 'GPS 45.66N 8.79E';
    $tagged = substr($jpeg, 0, 2) . $marker . substr($jpeg, 2);
    ok(!str_contains(profile_avatar_image($tagged), 'GPS'), 'hidden data dropped');
    fails(422, fn () => profile_avatar_image('not a picture'), 'not a picture');
    fails(422, fn () => profile_avatar_image('<svg xmlns="http://www.w3.org/2000/svg"/>'), 'no SVG (could hold scripts)');
});

test('badges: from the collection, scans, listings, wishlist and profile; a level reached stays', function () {
    $u = profile_user('badg');
    $user = row('SELECT * FROM acct_users WHERE id = ?', [$u]);
    profile_save($user, ['nickname' => 'Brock', 'birth_date' => '1990-03-01', 'province' => 'MI', 'fav_card_id' => 'tpr-2', 'playing_since' => 'gt10', 'interests' => ['gioco', 'scambi']]);
    $items = json_encode([['id' => 'a', 'cardId' => 'tpr-1', 'quantity' => 1], ['id' => 'b', 'cardId' => 'tpr-2', 'quantity' => 2], ['id' => 'c', 'cardId' => 'tpr-3', 'quantity' => 1], ['id' => 'd', 'cardId' => 'tpr-4', 'quantity' => 1],
        ['id' => 'e', 'cardId' => 'magic:tpr-1', 'quantity' => 1], ['id' => 'f', 'cardId' => 'magic:tpr-2', 'quantity' => 1], ['id' => 'g', 'cardId' => 'magic:tpr-3', 'quantity' => 1]]);
    run('INSERT INTO acct_collections (user_id, items, updated_at) VALUES (?, ?, ?)', [$u, $items, time()]);
    run('INSERT INTO acct_scan_counts (user_id, scans, ad_free, updated_at) VALUES (?, ?, ?, ?)', [$u, 120, 0, time()]);
    wishlist_put($u, 'tst-125', null);
    wishlist_put($u, 'magic:tpr-2', null);
    wishlist_put($u, 'magic:tpr-3', 10);
    $by = fn () => array_column(profile_badges($u), null, 'id');
    $b = $by();
    eq([0, 4], [$b['collezionista']['level'], $b['collezionista']['value']], '4 cards: not yet a collector');
    eq([1, 2], [$b['cacciatore']['level'], $b['cacciatore']['value']], 'two rare hunts (special illustration, hyper)');
    eq([1, 1], [$b['completista']['level'], $b['completista']['value']], 'the set of 3 is complete (the 4th is a secret)');
    eq(2, $b['occhio']['level'], '120 scans');
    eq(1, $b['mercante']['level'], 'trading counts once');
    eq([4, 3], [$b['duellante']['level'], $b['veterano']['level']], 'plays for over 10 years');
    eq([1, 1], [$b['sognatore']['level'], $b['sognatore']['value']], 'one Pokémon wish');
    eq([1, 'Fire'], [$b['tipo']['level'], $b['tipo']['value']], 'fire type');
    // Magic: its own series, from its own cards only.
    eq([3, 2, 1, 3, 2], [$b['mtg_collezionista']['value'], $b['mtg_mitiche']['value'], $b['mtg_piani']['value'], $b['mtg_antiquario']['value'], $b['mtg_sognatore']['value']],
        'Magic: 3 cards, a mythic and a special, one plane, all old frame, two wishes');
    eq([0, 1, 1, 1, 1], [$b['mtg_collezionista']['level'], $b['mtg_mitiche']['level'], $b['mtg_piani']['level'], $b['mtg_antiquario']['level'], $b['mtg_sognatore']['level']], 'Magic levels');
    eq(['general', 'pokemon', 'magic'], [$b['occhio']['group'], $b['cacciatore']['group'], $b['mtg_mitiche']['group']], 'groups');
    eq(5, $b['cacciatore']['next'], 'next step shown');
    run('UPDATE acct_collections SET items = ? WHERE user_id = ?', ['[]', $u]);
    eq([1, 0], [$by()['cacciatore']['level'], $by()['cacciatore']['value']], 'cards gone, level kept');
    db()->exec("DELETE FROM acct_users WHERE id = '$u'");
});

test('wishlist: cards of the catalogue, a price ceiling, no doubles, removable', function () {
    $u = profile_user('wish');
    wishlist_put($u, 'tpr-3', 120.5);
    wishlist_put($u, 'tpr-3', 99);
    wishlist_put($u, 'tpr-1', null);
    $list = wishlist_out($u, 'it');
    eq(2, count($list), 'no doubles');
    $byId = array_column($list, null, 'card_id');
    eq([99.0, 'Charizard ex', 'https://img.test/tpr-3/low.webp'], [$byId['tpr-3']['max_price'], $byId['tpr-3']['name'], $byId['tpr-3']['image_url']], 'price updated, card shown');
    fails(404, fn () => wishlist_put($u, 'nope', null), 'unknown card');
    eq(['https://img.test/x/low.webp', 'https://cards.scryfall.io/normal/front/a.jpg?1'], [profile_image('https://img.test/x'), profile_image('https://cards.scryfall.io/normal/front/a.jpg?1')], 'TCGdex sized, other games as stored');
    fails(422, fn () => wishlist_put($u, 'tpr-2', -3), 'no negative price');
    db()->exec("DELETE FROM acct_users WHERE id = '$u'");
});

test('profile, photo and wishlist: from Personale only the person\'s own rows; nothing from Lavoro', function () {
    $a = profile_user('rlsa');
    $b = profile_user('rlsb');
    foreach ([$a, $b] as $u) {
        profile_save(row('SELECT * FROM acct_users WHERE id = ?', [$u]), ['nickname' => 'Utente', 'birth_date' => '1995-01-01', 'province' => 'TO']);
        wishlist_put($u, 'tpr-1', null);
        profile_avatar_save($u, 'jpeg');
    }
    [$ishop] = make_shop('rlsp');
    $refused = function (string $sql): bool {
        try {
            row($sql);
        } catch (PDOException $e) {
            return $e->getCode() === '42501';
        }
        return false;
    };
    area_enter_personal($a);
    try {
        foreach (['acct_profiles', 'acct_avatars', 'acct_wishlist'] as $t) {
            eq([1, $a], [(int) row("SELECT COUNT(*) AS n FROM $t WHERE user_id LIKE 'testrls%'")['n'], row("SELECT user_id FROM $t WHERE user_id LIKE 'testrls%'")['user_id']], "$t: mine only");
        }
        ok(count(profile_badges($a)) > 0, 'badges work under the lock');
    } finally {
        area_leave_personal();
    }
    bx_rls_enter_shop($ishop['id']);
    try {
        foreach (['acct_profiles', 'acct_avatars', 'acct_wishlist'] as $t) {
            ok($refused("SELECT 1 FROM $t LIMIT 1"), "no $t from Lavoro");
        }
    } finally {
        bx_rls_leave();
    }
    db()->exec("DELETE FROM acct_users WHERE id IN ('$a', '$b')");
});

test('migrations run twice', function () {
    business_migrate(db());
    business_migrate(db());
});

echo "\n$passed passed, " . count($failed) . " failed\n";
exit($failed === [] ? 0 : 1);
