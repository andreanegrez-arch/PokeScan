<?php
// Simulazione di una compravendita completa con Cardoscope Business, contro
// un gestionale vero (PostgreSQL o MySQL): acquisto di una collezione,
// carico in magazzino, vendita al banco, ordine eBay, spedizione con
// tracking, ordine Cardmarket da file, contestazione con rimborso parziale,
// caduta del gestionale e recupero, storia Instagram con metriche, report.
//
// Usa il codice vero di Cardoscope; eBay e Instagram sono "in simulazione"
// (rispondono le piattaforme finte di channels.php). Crea un negozio di prova
// e lo cancella alla fine (--keep per tenerlo). Non usarla sul database di
// produzione: usa un database di prova.
//
//   DB_DSN=... DB_USER=... DB_PASSWORD=... BUSINESS_SECRET_KEY=... \
//   php account/bin/simulate.php --gestionale "pgsql://utente:password@host:5432/gestionale_demo"
declare(strict_types=1);

require __DIR__ . '/../src/lib.php';
require __DIR__ . '/../src/business.php';

$args = getopt('', ['gestionale:', 'keep']);
$url = parse_url((string) ($args['gestionale'] ?? 'pgsql://pokescan:test@localhost:5432/gestionale_demo'));
if (env('BUSINESS_SECRET_KEY') === '') {
    putenv('BUSINESS_SECRET_KEY=' . base64_encode(random_bytes(32)));
}
putenv('BUSINESS_CONNECTOR_ALLOW_PRIVATE=1');  // the demo database is on this machine
$started = microtime(true);
$step = 0;
function say(string $title, string ...$lines): void
{
    global $step, $started;
    printf("\n[%5.2fs] %d. %s\n", microtime(true) - $started, ++$step, $title);
    foreach ($lines as $line) {
        echo "         $line\n";
    }
}
function money(int|float $cents): string
{
    return number_format($cents / 100, 2, ',', '.') . ' €';
}
function sync_now(string $shopId): string
{
    $t = microtime(true);
    $r = bx_deliver($shopId, 10000);
    return sprintf('gestionale: %d scritture in %d ms%s', $r['sent'], (int) ((microtime(true) - $t) * 1000), $r['failed'] ? ", {$r['failed']} rimandate" : '');
}

// --- a demo shop and a few demo cards in the catalog (removed at the end)
$cards = [['demo-obf-125', '125', 'Charizard ex', 4500, 'excellent', 1], ['demo-ssp-057', '057', 'Pikachu ex', 900, 'near_mint', 2],
    ['demo-twm-106', '106', 'Greninja ex', 650, 'near_mint', 1], ['demo-mew-151', '151', 'Mew ex', 1100, 'near_mint', 1],
    ['demo-svi-013', '013', 'Sprigatito', 40, 'near_mint', 8], ['demo-obf-164', '164', 'Pidgeot ex', 380, 'good', 2]];
db()->exec("DELETE FROM card_translations WHERE card_id LIKE 'demo-%'; DELETE FROM cards WHERE card_id LIKE 'demo-%'; DELETE FROM set_translations WHERE set_id = 'demo'; DELETE FROM sets WHERE set_id = 'demo'");
db()->exec("INSERT INTO sets (set_id, abbreviation, game) VALUES ('demo', 'DEMO', 'pokemon')");
foreach ($cards as [$id, $n, $name]) {
    run("INSERT INTO cards (card_id, set_id, local_number, game) VALUES (?, 'demo', ?, 'pokemon')", [$id, $n]);
    run("INSERT INTO card_translations (card_id, lang, name) VALUES (?, 'it', ?)", [$id, $name]);
}
$userId = bin2hex(random_bytes(16));
run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$userId, "simulazione-$userId@esempio.test", 'it', time()]);
$user = row('SELECT * FROM acct_users WHERE id = ?', [$userId]);
$shopId = bx_id();
run("INSERT INTO biz_shops (id, name, plan, created_at) VALUES (?, 'La Tana del Drago (simulazione)', 'pro', ?)", [$shopId, time()]);
run("INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, 'owner', ?)", [$shopId, $userId, time()]);
$shop = row('SELECT * FROM biz_shops WHERE id = ?', [$shopId]);
bx_save_company($shopId, ['legal_name' => 'La Tana del Drago di Esempio Srl', 'vat_number' => '01234567897', 'city' => 'Gallarate', 'province' => 'VA', 'vat_regime' => 'margine']);

try {
    // 1. The shop's database
    $saved = bx_save_connector($shopId, ['kind' => $url['scheme'] === 'mysql' ? 'mysql' : 'pgsql', 'host' => $url['host'], 'port' => $url['port'] ?? 5432,
        'dbname' => ltrim($url['path'], '/'), 'username' => urldecode($url['user'] ?? ''), 'password' => urldecode($url['pass'] ?? ''), 'label' => 'Gestionale di esempio']);
    $map = $saved['proposal']['mapping'];
    $connector = bx_activate_connector($shopId, $saved['connector']['id'], $map);
    $gpdo = bx_connect(row('SELECT * FROM biz_connectors WHERE id = ?', [$connector['id']]));
    $gpdo->exec("DELETE FROM righe_documento WHERE cod_articolo LIKE 'POKEMON-DEMO%'; DELETE FROM documenti WHERE rif_esterno LIKE 'cardoscope:%';
                 DELETE FROM movimenti_magazzino WHERE cod_articolo LIKE 'POKEMON-DEMO%'; DELETE FROM articoli WHERE codice LIKE 'POKEMON-DEMO%'");
    say('Collegamento al gestionale', "Tabelle lette: " . count($saved['tables']) . '. Mappatura proposta e attivata:',
        "articoli → {$map['articoli']['table']} (giacenza calcolata dal gestionale: Cardoscope non la sovrascrive)",
        "movimenti → {$map['movimenti']['table']}, documenti → {$map['documenti']['table']}, righe → {$map['righe']['table']} (per id documento)",
        'Password cifrata nel database di Cardoscope; nelle risposte compare solo "impostata".');

    // 2. Buying a private collection
    $sessionId = bx_id();
    run('INSERT INTO biz_sessions (id, shop_id, name, game, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$sessionId, $shopId, 'Collezione di un privato', 'pokemon', $userId, time()]);
    foreach ($cards as $i => [$id, , , $price, $cond, $qty]) {
        run('INSERT INTO biz_items (id, session_id, card_id, variant, lang, card_condition, quantity, price_cents, scanned_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [bx_id(), $sessionId, $id, 'normal', 'it', $cond, $qty, $price, $userId, time() + $i]);
    }
    run('UPDATE biz_sessions SET closed_at = ? WHERE id = ?', [time(), $sessionId]);
    $listed = array_sum(array_map(fn ($c) => $c[3] * $c[5], $cards));
    $purchase = bx_purchase_from_session($shop, $user, $sessionId, ['total' => 55, 'seller_name' => 'Privato (documento registrato, cifrato)', 'seller_kind' => 'privato', 'payment_method' => 'bonifico']);
    say('Acquisto di una collezione da un privato', count($cards) . ' carte diverse, ' . array_sum(array_column($cards, 5)) . " pezzi scansionati in serie; valore di listino " . money($listed) . '.',
        "Pagati 55,00 €: documento {$purchase['number']}, costo ripartito sulle carte in proporzione al valore (somma al centesimo).",
        sync_now($shopId));
    $articoli = $gpdo->query("SELECT codice, giacenza, costo_medio FROM articoli WHERE codice LIKE 'POKEMON-DEMO%' ORDER BY costo_medio DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($articoli as $a) {
        echo "         nel gestionale: {$a['codice']}  giacenza {$a['giacenza']}  costo medio {$a['costo_medio']} €\n";
    }

    // 3. Prices
    $products = array_column(rows('SELECT * FROM biz_products WHERE shop_id = ?', [$shopId]), null, 'card_id');
    bx_set_price($shopId, $products['demo-obf-125']['id'], 4800, time() - 40 * 86400);
    bx_set_price($shopId, $products['demo-obf-125']['id'], 4600, time() - 12 * 86400);
    say('Prezzi di vendita', 'Charizard ex: 48,00 € (40 giorni fa), poi 46,00 € (12 giorni fa): lo storico serve per gli sconti.', sync_now($shopId));

    // 4. Counter sale
    $sale = bx_record_order($shop, $user, ['channel' => 'banco', 'lines' => [
        ['product_id' => $products['demo-ssp-057']['id'], 'qty' => 1, 'unit_price' => 9.5],
        ['product_id' => $products['demo-svi-013']['id'], 'qty' => 4, 'unit_price' => 0.5]]]);
    say('Vendita al banco', "Scontrino {$sale['number']}: 1 Pikachu ex a 9,50 € e 4 Sprigatito a 0,50 €. Magazzino scalato subito.", sync_now($shopId));

    // 5. eBay order
    $GLOBALS['bx_sim'] = bx_sim_defaults(new BxSim());
    $channel = bx_save_channel($shopId, 'ebay', 'simulazione', ['token' => 'sim'], ['marketplace' => 'EBAY_IT', 'sync_qty' => true], 'eBay (prova)');
    $ebayOrder = ['orderId' => '27-13579-24680', 'creationDate' => gmdate('Y-m-d\TH:i:s.000\Z'), 'orderPaymentStatus' => 'PAID', 'buyer' => ['username' => 'collezionista_bg'],
        'pricingSummary' => ['deliveryCost' => ['value' => '3.90']], 'totalMarketplaceFee' => ['value' => '6.43'],
        'fulfillmentStartInstructions' => [['shippingStep' => ['shipTo' => ['contactAddress' => ['countryCode' => 'IT']]]]],
        'lineItems' => [['lineItemId' => '9001', 'sku' => $products['demo-obf-125']['sku'], 'title' => 'Charizard ex 125 EX', 'quantity' => 1, 'lineItemCost' => ['value' => '46.00']]]];
    $GLOBALS['bx_sim']->on('GET', '~sell/fulfillment/v1/order\?~', fn () => [200, ['total' => 1, 'orders' => [$ebayOrder]]]);
    $r = bx_ebay_sync_orders($shop, $channel);
    $order = row("SELECT * FROM biz_orders WHERE shop_id = ? AND external_id = '27-13579-24680'", [$shopId]);
    $pushed = bx_run_channel_jobs();
    say('Ordine da eBay', "Letto con la Fulfillment API: {$r['new']} nuovo, pagato. Ordine {$order['number']}: Charizard ex 46,00 € + spedizione 3,90 €, commissioni eBay 6,43 € (dati di eBay).",
        "Quantità aggiornate su eBay per $pushed articoli (bulk_update_price_quantity).", sync_now($shopId));

    // 6. Shipping and tracking
    $hook = bx_new_hook($shopId, 'tracking');
    bx_ship_order($shop, $user, $order['id'], 'POSTE_ITALIANE', 'RR123456789IT');
    $token = substr($hook, strrpos($hook, '/') + 1);
    bx_tracking_webhook($token, ['events' => [
        ['tracking_number' => 'RR123456789IT', 'status' => 'in_transito', 'description' => 'In lavorazione al centro di smistamento', 'at' => time() + 3600, 'location' => 'Milano'],
        ['tracking_number' => 'RR123456789IT', 'status' => 'in_consegna', 'description' => 'In consegna', 'at' => time() + 86400, 'location' => 'Bergamo'],
        ['tracking_number' => 'RR123456789IT', 'status' => 'consegnato', 'description' => 'Consegnato', 'at' => time() + 90000, 'location' => 'Bergamo']]]);
    $order = row('SELECT * FROM biz_orders WHERE id = ?', [$order['id']]);
    say('Spedizione e tracking', "Numero RR123456789IT inviato a eBay (createShippingFulfillment). Link per il cliente: {$order['tracking_url']}",
        "Il servizio di tracking ha mandato 3 eventi all'indirizzo segreto del negozio: stato ordine \"{$order['status']}\".");

    // 7. Cardmarket orders from a file
    $csv = "OrderID;Username;Country;Comments;Product;Amount;Price;Commission;Shipping costs;Date of purchase\n"
        . "1300001;trainer_mi;IT;{$products['demo-twm-106']['sku']};Greninja ex;1;6,80;0,34;1,15;" . date('Y-m-d') . "\n"
        . "1300002;deck_de;DE;{$products['demo-svi-013']['sku']};Sprigatito;2;0,45;0,05;1,90;" . date('Y-m-d') . "\n";
    $cm = bx_cardmarket_import($shop, $user, $csv);
    say('Ordini Cardmarket da file', "Importati {$cm['new']} ordini dal file scaricato da Cardmarket (niente API: Cardmarket non la concede a software di terzi).", sync_now($shopId));

    // 8. A dispute
    $d = bx_open_dispute($shop, $user, ['kind' => 'condizione', 'order_id' => $order['id'], 'description' => 'Il cliente vede un angolo segnato: per lui è GD, non EX.']);
    bx_dispute_action($shop, $user, $d['id'], ['action' => 'attesa_cliente', 'note' => 'Chieste foto con luce radente']);
    $d = bx_dispute_action($shop, $user, $d['id'], ['action' => 'risolvi', 'outcome' => 'rimborso_parziale', 'amount' => 8]);
    say('Contestazione', "{$d['number']} \"{$d['kind_label']}\" sull'ordine eBay: foto chieste, accordo per un rimborso parziale di 8,00 €.",
        'Nota di credito scritta nel gestionale; la carta resta al cliente (nessun movimento di magazzino).', sync_now($shopId));

    // 9. The gestionale goes down, then comes back
    run('UPDATE biz_connectors SET port = 1 WHERE id = ?', [$connector['id']]);
    bx_record_order($shop, $user, ['channel' => 'banco', 'lines' => [['product_id' => $products['demo-mew-151']['id'], 'qty' => 1, 'unit_price' => 11]]]);
    $down = sync_now($shopId);
    $pending = (int) row("SELECT COUNT(*) AS n FROM biz_outbox WHERE shop_id = ? AND status = 'pending'", [$shopId])['n'];
    run('UPDATE biz_connectors SET port = ? WHERE id = ?', [$url['port'] ?? 5432, $connector['id']]);
    $r = bx_deliver($shopId, 10000, time() + 120);
    say('Il gestionale non risponde', "Vendita di Mew ex al banco mentre il gestionale è spento: $down; $pending eventi in coda, nell'ordine.",
        "Il gestionale torna: al tentativo successivo la coda si svuota ({$r['sent']} scritture), senza doppioni.");

    // 10. Social: a story about the new arrivals
    bx_connect_simple($shopId, 'instagram', ['mode' => 'simulazione']);
    $fresh = array_column(rows('SELECT id FROM biz_products WHERE shop_id = ? AND qty_on_hand > 0 ORDER BY price_cents DESC NULLS LAST LIMIT 3', [$shopId]), 'id');
    $made = bx_social_create($shop, $user, ['goal' => 'nuovi_arrivi', 'style' => 'energico', 'platforms' => ['instagram'], 'product_ids' => $fresh,
        'hashtags' => ['pokemontcg', 'gallarate'], 'kind' => ['instagram' => 'storia']]);
    $post = $made['posts'][0];
    $published = bx_social_publish($shop, $user, $post['id']);
    run('UPDATE biz_social_posts SET published_at = ? WHERE id = ?', [time() - 20 * 3600, $post['id']]);
    bx_social_refresh($shopId, true);
    $m = bx_post_out(bx_post($shopId, $post['id']))['metrics'];
    say('Storia Instagram "Nuovi arrivi", stile Energico', 'Controllo regole: ' . ($post['compliance']['ok'] ? 'nessun blocco' : 'bloccata') . '; immagine 1080x1920 disegnata da Cardoscope.',
        "Pubblicata (simulazione): stato {$published['status']}. Dopo 20 ore (numeri simulati, non previsioni):",
        "visualizzazioni {$m['views']}, copertura {$m['reach']}, risposte {$m['replies']}, condivisioni {$m['shares']}, interazioni {$m['interactions']}");

    // 11. The report
    $rep = bx_report($shopId, strtotime('today'), time() + 86400);
    $lines = array_map(fn ($c) => sprintf('%-11s ordini %d  incasso %8s  costo %8s  commissioni %6s  rimborsi %6s  margine %8s', $c['channel'], $c['orders'],
        money($c['revenue'] * 100), money($c['cost'] * 100), money($c['fees'] * 100), money($c['refunded'] * 100), money($c['margin'] * 100)), $rep['channels']);
    $t = $rep['totals'];
    $docs = (int) $gpdo->query("SELECT COUNT(*) FROM documenti WHERE rif_esterno LIKE 'cardoscope:%'")->fetchColumn();
    $moves = (int) $gpdo->query("SELECT COUNT(*) FROM movimenti_magazzino WHERE cod_articolo LIKE 'POKEMON-DEMO%'")->fetchColumn();
    $diff = bx_reconcile($shopId, row('SELECT * FROM biz_connectors WHERE id = ?', [$connector['id']]));
    $latency = bx_connector_out(row('SELECT * FROM biz_connectors WHERE id = ?', [$connector['id']]))['queue']['avg_latency_ms'];
    say('Report del giorno', ...array_merge($lines, [
        sprintf('TOTALE      ordini %d  incasso %8s  margine dopo commissioni e rimborsi %8s', $t['orders'], money($t['revenue'] * 100), money($t['margin'] * 100)),
        sprintf('Base del regime del margine (vendite nette - costo d\'acquisto, senza commissioni): %s, da passare al commercialista', money($t['margin_base'] * 100)),
        sprintf('Magazzino: %d carte, valore a costo %s, a prezzo di vendita %s', $rep['stock']['cards'], money($rep['stock']['value_at_cost'] * 100), money($rep['stock']['value_at_price'] * 100)),
        "Gestionale: $docs documenti e $moves movimenti scritti; differenze di giacenza: " . count($diff) . "; ritardo medio di scrittura $latency ms.",
    ]));
} finally {
    if (!isset($args['keep'])) {
        run('DELETE FROM biz_shops WHERE id = ?', [$shopId]);
        run('DELETE FROM acct_users WHERE id = ?', [$userId]);
        db()->exec("DELETE FROM card_translations WHERE card_id LIKE 'demo-%'; DELETE FROM cards WHERE card_id LIKE 'demo-%'; DELETE FROM sets WHERE set_id = 'demo'");
        echo "\nNegozio di prova cancellato (--keep per tenerlo). I dati scritti nel gestionale di esempio restano lì da guardare.\n";
    }
}
