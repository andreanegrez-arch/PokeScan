<?php
// Cardoscope Business, Help: problems with the app (tickets to Cardoscope)
// and disputes with customers (contestazioni) on every channel.
//
// A dispute follows the same steps whatever the channel: opened (by the
// customer, the platform or the shop), waiting for one side, possibly
// escalated to the platform, resolved (refund, partial refund, return,
// replacement, nothing owed) and closed. For eBay, the inquiries, returns
// and payment disputes the buyer opens arrive by themselves (channels.php);
// the answer is given on eBay, Cardoscope keeps the file and the money side.
declare(strict_types=1);

/**
 * The most common disputes in card trading. For each: who usually opens
 * it, what to collect, what usually solves it and the channel's own name.
 * "days" is an internal reminder for the next step, not a platform rule:
 * each platform's own deadlines are shown on the platform.
 */
function bx_dispute_kinds(): array
{
    return [
        'non_ricevuto' => ['label' => 'Ordine non ricevuto', 'opened_by' => 'cliente', 'days' => 3,
            'evidence' => ['Numero di tracking e stato del corriere', 'Ricevuta di spedizione', 'Foto del pacco chiuso'],
            'solutions' => ['Condividi il tracking e chiedi di attendere', 'Reclamo al corriere', 'Rispedizione', 'Rimborso totale'],
            'platforms' => ['ebay' => 'Item Not Received (richiesta "oggetto non ricevuto")', 'cardmarket' => 'Ordine non arrivato']],
        'non_conforme' => ['label' => 'Carta diversa dalla descrizione', 'opened_by' => 'cliente', 'days' => 3,
            'evidence' => ['Foto fronte e retro prima della spedizione', 'Annuncio com\'era al momento della vendita', 'Foto del cliente'],
            'solutions' => ['Reso con rimborso', 'Rimborso parziale', 'Sostituzione'],
            'platforms' => ['ebay' => 'Return "not as described"', 'cardmarket' => 'Problema con l\'articolo']],
        'condizione' => ['label' => 'Condizione peggiore di quella indicata', 'opened_by' => 'cliente', 'days' => 3,
            'evidence' => ['Foto ad alta risoluzione di bordi, angoli e superficie', 'Scala delle condizioni usata (NM, EX, GD...)'],
            'solutions' => ['Rimborso della differenza', 'Reso con rimborso'],
            'platforms' => ['ebay' => 'Return "not as described"', 'cardmarket' => 'Condizione non corretta']],
        'carta_sbagliata' => ['label' => 'Carta, edizione o lingua sbagliata', 'opened_by' => 'cliente', 'days' => 2,
            'evidence' => ['Codice stampato sulla carta (set e numero)', 'Lingua e variante (normale, reverse, foil)'],
            'solutions' => ['Invio della carta giusta e ritiro di quella sbagliata', 'Rimborso'],
            'platforms' => ['ebay' => 'Return "wrong item"', 'cardmarket' => 'Articolo sbagliato']],
        'danneggiata' => ['label' => 'Arrivata danneggiata', 'opened_by' => 'cliente', 'days' => 2,
            'evidence' => ['Foto della busta o del pacco all\'arrivo', 'Imballo usato (toploader, bustina, cartone)'],
            'solutions' => ['Reclamo al corriere (se assicurato)', 'Rimborso', 'Sostituzione'],
            'platforms' => ['ebay' => 'Return "damaged"', 'cardmarket' => 'Articolo danneggiato']],
        'articoli_mancanti' => ['label' => 'Mancano delle carte', 'opened_by' => 'cliente', 'days' => 2,
            'evidence' => ['Distinta dell\'ordine', 'Peso del pacco alla spedizione', 'Foto della preparazione'],
            'solutions' => ['Invio delle carte mancanti', 'Rimborso parziale'],
            'platforms' => ['ebay' => 'Return "missing parts"', 'cardmarket' => 'Articoli mancanti']],
        'contraffazione' => ['label' => 'Sospetta carta falsa', 'opened_by' => 'cliente', 'days' => 2,
            'evidence' => ['Provenienza della carta (acquisto, lotto)', 'Foto con luce radente e retro', 'Eventuale perizia'],
            'solutions' => ['Ritiro e verifica', 'Rimborso totale'],
            'platforms' => ['ebay' => 'Return "counterfeit"', 'cardmarket' => 'Articolo contraffatto']],
        'reso_ripensamento' => ['label' => 'Recesso (ripensamento)', 'opened_by' => 'cliente', 'days' => 14,
            'evidence' => ['Data di consegna', 'Condizioni di vendita mostrate al cliente'],
            'solutions' => ['Reso e rimborso entro 14 giorni dal recesso'],
            'platforms' => ['ebay' => 'Return "no longer needed" / recesso UE', 'cardmarket' => 'Recesso (venditori professionali)'],
            'note' => 'Per le vendite a distanza (online) il consumatore può recedere entro 14 giorni dalla consegna, senza motivo (Codice del consumo, artt. 52 e seguenti). Non vale per le vendite al banco.'],
        'pagamento_non_ricevuto' => ['label' => 'Il cliente non ha pagato', 'opened_by' => 'negozio', 'days' => 4,
            'evidence' => ['Data dell\'ordine', 'Messaggi inviati'],
            'solutions' => ['Promemoria al cliente', 'Annullamento dell\'ordine (le carte tornano disponibili)'],
            'platforms' => ['ebay' => 'Unpaid item / annullamento', 'cardmarket' => 'Ordine non pagato']],
        'contestazione_pagamento' => ['label' => 'Contestazione del pagamento (chargeback)', 'opened_by' => 'banca', 'days' => 5,
            'evidence' => ['Tracking con consegna', 'Comunicazioni con il cliente', 'Descrizione dell\'articolo'],
            'solutions' => ['Accetta la contestazione', 'Contesta con le prove'],
            'platforms' => ['ebay' => 'Payment dispute', 'cardmarket' => 'Contestazione del pagamento']],
        'annullamento' => ['label' => 'Richiesta di annullamento', 'opened_by' => 'cliente', 'days' => 1,
            'evidence' => ['Stato della spedizione'],
            'solutions' => ['Annulla e rimborsa (se non ancora spedito)', 'Spiega che è già partito'],
            'platforms' => ['ebay' => 'Cancellation request', 'cardmarket' => 'Cancellazione']],
        'rimborso_non_ricevuto' => ['label' => 'Il cliente non vede il rimborso', 'opened_by' => 'cliente', 'days' => 2,
            'evidence' => ['Data e importo del rimborso', 'Ricevuta della piattaforma o della banca'],
            'solutions' => ['Invio della ricevuta del rimborso'],
            'platforms' => ['ebay' => 'Refund not received', 'cardmarket' => 'Rimborso non arrivato']],
    ];
}

const BX_DISPUTE_STATUSES = ['aperta', 'attesa_cliente', 'attesa_negozio', 'piattaforma', 'risolta', 'chiusa'];
const BX_DISPUTE_OUTCOMES = ['rimborso_totale', 'rimborso_parziale', 'reso', 'sostituzione', 'nessun_rimborso', 'annullato'];
const BX_TICKET_CATEGORIES = [
    'scansione' => 'Una carta riconosciuta male', 'prezzo' => 'Un prezzo sbagliato', 'gestionale' => 'Il collegamento al gestionale',
    'canale' => 'eBay, Cardmarket o un social', 'ordine' => 'Un ordine o una spedizione', 'abbonamento' => "L'abbonamento",
    'account' => "L'account o lo staff", 'altro' => 'Altro',
];

/** What a user without a shop can report (the app, not a shop's tools). */
const BX_REPORT_CATEGORIES = [
    'scansione' => 'Una carta riconosciuta male', 'prezzo' => 'Un prezzo sbagliato', 'collezione' => 'La collezione o il salvataggio online',
    'annunci' => 'Un annuncio', 'account' => "L'account", 'altro' => 'Altro',
];
const BX_REPORTS_PER_DAY = 5;

function bx_support_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS acct_reports (
        id          TEXT PRIMARY KEY,
        user_id     TEXT NOT NULL REFERENCES acct_users (id) ON DELETE CASCADE,
        category    TEXT NOT NULL,
        subject     TEXT NOT NULL,
        body        TEXT NOT NULL,
        context     TEXT NOT NULL DEFAULT '{}',
        created_at  BIGINT NOT NULL
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS acct_reports_user ON acct_reports (user_id, created_at)');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_disputes (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        order_id        TEXT REFERENCES biz_orders (id) ON DELETE SET NULL,
        number          TEXT NOT NULL,
        channel         TEXT NOT NULL,
        external_id     TEXT,
        kind            TEXT NOT NULL,
        status          TEXT NOT NULL DEFAULT 'aperta',
        outcome         TEXT,
        amount_cents    INTEGER,
        platform_state  TEXT,
        due_at          BIGINT,
        opened_by       TEXT,
        created_at      BIGINT NOT NULL,
        updated_at      BIGINT NOT NULL,
        closed_at       BIGINT
    )
    SQL);
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS biz_disputes_external ON biz_disputes (shop_id, channel, external_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS biz_disputes_status ON biz_disputes (shop_id, status, due_at)');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_dispute_notes (
        id              TEXT PRIMARY KEY,
        dispute_id      TEXT NOT NULL REFERENCES biz_disputes (id) ON DELETE CASCADE,
        author          TEXT,
        kind            TEXT NOT NULL,
        body            TEXT NOT NULL,
        created_at      BIGINT NOT NULL
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_tickets (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        number          TEXT NOT NULL,
        category        TEXT NOT NULL,
        subject         TEXT NOT NULL,
        body            TEXT NOT NULL,
        context         TEXT NOT NULL DEFAULT '{}',
        status          TEXT NOT NULL DEFAULT 'aperto',
        created_by      TEXT,
        created_at      BIGINT NOT NULL,
        updated_at      BIGINT NOT NULL
    )
    SQL);
}

// ---------------------------------------------------------------------------
// Tickets: "Segnala un problema"
// ---------------------------------------------------------------------------

function bx_open_ticket(array $shop, array $user, array $body): array
{
    $category = (string) ($body['category'] ?? 'altro');
    if (!isset(BX_TICKET_CATEGORIES[$category])) {
        throw new HttpError(422, 'Choose what the problem is about.', ['field' => 'category']);
    }
    $subject = business_text($body, 'subject', 120);
    $text = business_text($body, 'body', 4000);
    $context = array_intersect_key((array) ($body['context'] ?? []), array_flip(['screen', 'order_id', 'product_id', 'session_id', 'platform']));
    $id = bx_id();
    $number = bx_next_number($shop['id'], 'T');
    $now = time();
    run('INSERT INTO biz_tickets (id, shop_id, number, category, subject, body, context, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $number, $category, $subject, $text, json_encode($context), $user['id'], $now, $now]);
    $to = env('SUPPORT_EMAIL', 'info@cardoscope.app');
    send_email($to, "[Cardoscope Business] $number – $subject",
        "Negozio: {$shop['name']} ({$shop['id']})\nDa: {$user['email']}\nArgomento: " . BX_TICKET_CATEGORIES[$category]
        . "\nContesto: " . json_encode($context) . "\n\n$text");
    return bx_ticket_out(row('SELECT * FROM biz_tickets WHERE id = ?', [$id]));
}

/**
 * A report from a signed-in user who is not in a shop: kept, e-mailed to
 * support, at most BX_REPORTS_PER_DAY a day. Shop members open tickets instead.
 */
function bx_open_report(array $user, array $body): array
{
    $category = (string) ($body['category'] ?? 'altro');
    if (!isset(BX_REPORT_CATEGORIES[$category])) {
        throw new HttpError(422, 'Choose what the problem is about.', ['field' => 'category']);
    }
    $subject = business_text($body, 'subject', 120);
    $text = business_text($body, 'body', 4000);
    $now = time();
    $today = row('SELECT COUNT(*) AS n FROM acct_reports WHERE user_id = ? AND created_at > ?', [$user['id'], $now - 86400]);
    if ((int) $today['n'] >= BX_REPORTS_PER_DAY) {
        throw new HttpError(429, 'Too many reports today.');
    }
    $context = array_intersect_key((array) ($body['context'] ?? []), array_flip(['screen', 'card_id']));
    $id = bx_id();
    run('INSERT INTO acct_reports (id, user_id, category, subject, body, context, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $user['id'], $category, $subject, $text, json_encode($context), $now]);
    $number = 'S-' . strtoupper(substr($id, 0, 8));
    send_email(env('SUPPORT_EMAIL', 'info@cardoscope.app'), "[Cardoscope] $number – $subject",
        "Da: {$user['email']}\nArgomento: " . BX_REPORT_CATEGORIES[$category] . "\nContesto: " . json_encode($context) . "\n\n$text");
    return ['id' => $id, 'number' => $number, 'category' => $category, 'subject' => $subject, 'created_at' => $now];
}

function bx_ticket_out(array $t): array
{
    return ['id' => $t['id'], 'number' => $t['number'], 'category' => $t['category'], 'subject' => $t['subject'], 'body' => $t['body'],
        'context' => json_decode($t['context'], true), 'status' => $t['status'], 'created_at' => (int) $t['created_at']];
}

// ---------------------------------------------------------------------------
// Disputes: "Apri una contestazione", "Lista contestazioni"
// ---------------------------------------------------------------------------

function bx_open_dispute(array $shop, ?array $user, array $body, ?string $externalId = null, ?string $platformState = null): array
{
    $kind = (string) ($body['kind'] ?? '');
    $kinds = bx_dispute_kinds();
    if (!isset($kinds[$kind])) {
        throw new HttpError(422, 'Choose the kind of dispute.', ['field' => 'kind']);
    }
    $order = null;
    if (!empty($body['order_id'])) {
        $order = row('SELECT * FROM biz_orders WHERE id = ? AND shop_id = ?', [(string) $body['order_id'], $shop['id']]);
        if ($order === null) {
            throw new HttpError(404, 'Order not found.');
        }
    }
    $channel = $order['channel'] ?? (in_array($body['channel'] ?? '', BX_CHANNELS, true) ? $body['channel'] : 'banco');
    if ($kind === 'reso_ripensamento' && $channel === 'banco') {
        throw new HttpError(422, 'Il recesso di 14 giorni vale per le vendite a distanza, non al banco.', ['field' => 'kind']);
    }
    $now = time();
    $id = bx_id();
    $number = bx_next_number($shop['id'], 'C');
    $amount = isset($body['amount']) && $body['amount'] !== '' ? bx_cents($body['amount'], 'amount') : null;
    run('INSERT INTO biz_disputes (id, shop_id, order_id, number, channel, external_id, kind, status, amount_cents, platform_state, due_at, opened_by, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $order['id'] ?? null, $number, $channel, $externalId, $kind, 'aperta', $amount, $platformState,
         $now + $kinds[$kind]['days'] * 86400, $user['id'] ?? $channel, $now, $now]);
    $description = trim((string) ($body['description'] ?? ''));
    if ($description !== '') {
        bx_dispute_note($id, $user['id'] ?? null, 'descrizione', mb_substr($description, 0, 4000));
    }
    return bx_dispute_out(row('SELECT * FROM biz_disputes WHERE id = ?', [$id]));
}

/** A dispute opened on a platform (eBay inquiry, return, payment dispute): created once, then its state updated. */
function bx_dispute_from_platform(array $shop, string $channel, string $externalId, string $kind, string $externalOrderId, string $state): int
{
    $existing = row('SELECT * FROM biz_disputes WHERE shop_id = ? AND channel = ? AND external_id = ?', [$shop['id'], $channel, $externalId]);
    if ($existing !== null) {
        if ($existing['platform_state'] !== $state) {
            run('UPDATE biz_disputes SET platform_state = ?, updated_at = ? WHERE id = ?', [$state, time(), $existing['id']]);
        }
        return 0;
    }
    $order = row('SELECT id FROM biz_orders WHERE shop_id = ? AND channel = ? AND external_id = ?', [$shop['id'], $channel, $externalOrderId]);
    bx_open_dispute($shop, null, ['kind' => $kind, 'order_id' => $order['id'] ?? null, 'channel' => $channel,
        'description' => "Aperta dal cliente su $channel ($externalId)."], $externalId, $state);
    return 1;
}

function bx_dispute_note(string $disputeId, ?string $author, string $kind, string $body): void
{
    run('INSERT INTO biz_dispute_notes (id, dispute_id, author, kind, body, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [bx_id(), $disputeId, $author, $kind, $body, time()]);
}

/**
 * The next step of a dispute. $action: nota, attesa_cliente, attesa_negozio,
 * piattaforma, risolvi (outcome, amount, restock), chiudi.
 */
function bx_dispute_action(array $shop, array $user, string $disputeId, array $body): array
{
    $d = row('SELECT * FROM biz_disputes WHERE id = ? AND shop_id = ?', [$disputeId, $shop['id']]);
    if ($d === null) {
        throw new HttpError(404, 'Dispute not found.');
    }
    if ($d['status'] === 'chiusa') {
        throw new HttpError(409, 'The dispute is closed.');
    }
    $action = (string) ($body['action'] ?? '');
    $note = mb_substr(trim((string) ($body['note'] ?? '')), 0, 4000);
    $now = time();
    return bx_tx(function () use ($shop, $user, $d, $action, $note, $body, $now) {
        switch ($action) {
            case 'nota':
                if ($note === '') {
                    throw new HttpError(422, 'Write the note.', ['field' => 'note']);
                }
                bx_dispute_note($d['id'], $user['id'], 'nota', $note);
                break;
            case 'attesa_cliente':
            case 'attesa_negozio':
            case 'piattaforma':
                run('UPDATE biz_disputes SET status = ?, due_at = ?, updated_at = ? WHERE id = ?', [$action, $now + 3 * 86400, $now, $d['id']]);
                bx_dispute_note($d['id'], $user['id'], 'stato', ['attesa_cliente' => 'In attesa del cliente', 'attesa_negozio' => 'In attesa del negozio',
                    'piattaforma' => 'Passata alla piattaforma'][$action] . ($note !== '' ? ": $note" : ''));
                break;
            case 'risolvi':
                $outcome = (string) ($body['outcome'] ?? '');
                if (!in_array($outcome, BX_DISPUTE_OUTCOMES, true)) {
                    throw new HttpError(422, 'Choose how it was solved.', ['field' => 'outcome']);
                }
                $amount = 0;
                if (in_array($outcome, ['rimborso_totale', 'rimborso_parziale', 'reso'], true) && $d['order_id'] !== null) {
                    $order = row('SELECT * FROM biz_orders WHERE id = ?', [$d['order_id']]);
                    $left = (int) $order['goods_cents'] + (int) $order['shipping_cents'] - (int) $order['refunded_cents'];
                    $amount = $outcome === 'rimborso_parziale' ? bx_cents($body['amount'] ?? null, 'amount') : $left;
                    if ($amount > 0) {
                        bx_refund($shop['id'], $d['order_id'], $amount, 'contestazione ' . $d['number'], $d['id'], $outcome === 'reso' && !empty($body['restock']), $user['id']);
                    }
                }
                if ($outcome === 'annullato' && $d['order_id'] !== null) {
                    bx_set_order_status($shop['id'], $d['order_id'], 'annullato', $user['id']);
                }
                run('UPDATE biz_disputes SET status = ?, outcome = ?, amount_cents = ?, due_at = NULL, updated_at = ? WHERE id = ?',
                    ['risolta', $outcome, $amount ?: $d['amount_cents'], $now, $d['id']]);
                bx_dispute_note($d['id'], $user['id'], 'esito', str_replace('_', ' ', $outcome) . ($amount ? ' – ' . bx_money(bx_eur($amount)) : '') . ($note !== '' ? ". $note" : ''));
                break;
            case 'chiudi':
                run("UPDATE biz_disputes SET status = 'chiusa', closed_at = ?, due_at = NULL, updated_at = ? WHERE id = ?", [$now, $now, $d['id']]);
                bx_dispute_note($d['id'], $user['id'], 'stato', 'Chiusa' . ($note !== '' ? ": $note" : ''));
                break;
            default:
                throw new HttpError(422, 'Unknown action.', ['field' => 'action']);
        }
        return bx_dispute_out(row('SELECT * FROM biz_disputes WHERE id = ?', [$d['id']]), true);
    });
}

function bx_dispute_out(array $d, bool $withNotes = false): array
{
    $kind = bx_dispute_kinds()[$d['kind']];
    $order = $d['order_id'] === null ? null : row('SELECT number, channel, buyer_name, goods_cents, shipping_cents FROM biz_orders WHERE id = ?', [$d['order_id']]);
    $out = [
        'id' => $d['id'], 'number' => $d['number'], 'channel' => $d['channel'], 'external_id' => $d['external_id'],
        'kind' => $d['kind'], 'kind_label' => $kind['label'], 'status' => $d['status'], 'outcome' => $d['outcome'],
        'amount' => $d['amount_cents'] === null ? null : bx_eur($d['amount_cents']), 'platform_state' => $d['platform_state'],
        'due_at' => $d['due_at'] === null ? null : (int) $d['due_at'], 'overdue' => $d['due_at'] !== null && (int) $d['due_at'] < time(),
        'created_at' => (int) $d['created_at'], 'order' => $order === null ? null : [
            'id' => $d['order_id'], 'number' => $order['number'], 'buyer_name' => $order['buyer_name'],
            'total' => bx_eur((int) $order['goods_cents'] + (int) $order['shipping_cents'])],
        'guide' => ['evidence' => $kind['evidence'], 'solutions' => $kind['solutions'], 'platform_name' => $kind['platforms'][$d['channel']] ?? null, 'note' => $kind['note'] ?? null],
    ];
    if ($withNotes) {
        $out['notes'] = array_map(fn ($n) => ['kind' => $n['kind'], 'body' => $n['body'], 'at' => (int) $n['created_at']],
            rows('SELECT * FROM biz_dispute_notes WHERE dispute_id = ? ORDER BY created_at, id', [$d['id']]));
    }
    return $out;
}
