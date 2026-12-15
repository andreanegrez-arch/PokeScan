<?php
// Cardoscope Business: the owner's specific approval of the onerous clauses.
//
// Between businesses, the clauses listed in art. 1341, second paragraph, of
// the Italian civil code (limits of liability, suspending the service,
// changing the terms alone, choice of court) bind the shop only if approved
// specifically and in writing. Online, ticking a box (even twice) is not
// enough (Cassazione, ord. 20945/2026): a simple electronic signature tied to
// those clauses is. So the owner asks for a code by e-mail, the e-mail lists
// the clauses, and typing the code signs them. What is kept as proof: the
// clauses' text and its fingerprint, the version, who, which address the code
// went to, when, from which IP and browser.
//
// Accepting the terms as a whole stays a tick (business.php,
// business_accept_terms): that is valid for everything else.
declare(strict_types=1);

const BX_CLAUSE_CODE_MINUTES = 15;
const BX_CLAUSE_CODE_ATTEMPTS = 5;
const BX_CLAUSE_CODES_PER_HOUR = 5;

/** The clauses to approve specifically, as the e-mail and the app show them (frontend/src/legal.ts has the full text). */
function bx_clauses(): array
{
    return [
        'Termini d’uso, “Il servizio”: in fase di prova (beta) il servizio può cambiare, avere interruzioni o essere sospeso, anche senza preavviso.',
        'Termini d’uso, “Cardoscope Business”, “Che cosa spetta al negozio”: il negozio usa i dati del Team solo per organizzare il lavoro e, se vuole, per premi allo staff; mai per contestazioni, sanzioni disciplinari, valutazioni negative o licenziamenti.',
        'Termini d’uso, “Cardoscope Business”, “Strumenti, non decisioni”: Cardoscope si impegna a far funzionare gli strumenti sul server e a garantire le prestazioni dell’app descritte nei termini, oltre agli obblighi di responsabile del trattamento; come il negozio usa strumenti e dati, e le decisioni che ne prende, restano di sua esclusiva responsabilità, e il negozio tiene indenne Cardoscope dalle pretese di terzi che nascono da un suo uso contrario ai termini o alla legge.',
        'Termini d’uso, “Cardoscope Business”, “Responsabilità per Business”: verso il negozio Cardoscope risponde per dolo o colpa grave e, negli altri casi, fino a quanto il negozio ha pagato per Business nei 12 mesi precedenti; non risponde delle decisioni prese in base a prezzi o numeri mostrati dall’app, né di ciò che fanno le piattaforme collegate.',
        'Termini d’uso, “Modifiche ai termini”: Cardoscope può aggiornare i termini, avvisando nell’app e via email per i cambiamenti importanti.',
        'Accordo sul trattamento dei dati (Business), punto 14, “Legge e foro”: per le controversie tra il negozio e Cardoscope è competente in via esclusiva il Tribunale di Milano.',
    ];
}

function bx_clauses_hash(): string
{
    return hash('sha256', BUSINESS_TERMS_VERSION . "\n" . implode("\n", bx_clauses()));
}

function bx_terms_migrate(PDO $db): void
{
    $db->exec('ALTER TABLE biz_shops ADD COLUMN IF NOT EXISTS clauses_hash TEXT');
    $db->exec('ALTER TABLE biz_shops ADD COLUMN IF NOT EXISTS clauses_signed_at BIGINT');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_clause_codes (
        id          TEXT PRIMARY KEY,
        shop_id     TEXT   NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        user_id     TEXT   NOT NULL,
        email       TEXT   NOT NULL,
        code_hash   TEXT   NOT NULL,
        clauses_hash TEXT  NOT NULL,
        attempts    INTEGER NOT NULL DEFAULT 0,
        created_at  BIGINT NOT NULL,
        expires_at  BIGINT NOT NULL,
        used_at     BIGINT
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_clause_signatures (
        id           TEXT PRIMARY KEY,
        shop_id      TEXT   NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        user_id      TEXT   NOT NULL,
        email        TEXT   NOT NULL,
        version      TEXT   NOT NULL,
        clauses      TEXT   NOT NULL,
        clauses_hash TEXT   NOT NULL,
        code_id      TEXT   NOT NULL,
        ip           TEXT,
        user_agent   TEXT,
        signed_at    BIGINT NOT NULL
    )
    SQL);
}

/** Whether the shop's owner approved the clauses in force. */
function bx_clauses_signed(array $shop): bool
{
    return ($shop['clauses_hash'] ?? null) === bx_clauses_hash();
}

/** Sends the owner a code to approve the clauses; the e-mail lists them. */
function bx_clauses_send_code(array $shop, array $user, ?int $now = null): array
{
    $now ??= time();
    if (($shop['terms_version'] ?? null) !== BUSINESS_TERMS_VERSION) {
        throw new HttpError(409, 'Prima accetta i termini di Cardoscope Business.', ['field' => 'terms']);
    }
    $recent = (int) row('SELECT COUNT(*) AS n FROM biz_clause_codes WHERE shop_id = ? AND created_at > ?', [$shop['id'], $now - 3600])['n'];
    if ($recent >= BX_CLAUSE_CODES_PER_HOUR) {
        throw new HttpError(429, 'Troppi codici chiesti: riprova tra un’ora.');
    }
    run('UPDATE biz_clause_codes SET used_at = ? WHERE shop_id = ? AND used_at IS NULL', [$now, $shop['id']]);  // only the latest works
    $id = bin2hex(random_bytes(16));
    $code = new_code();
    run('INSERT INTO biz_clause_codes (id, shop_id, user_id, email, code_hash, clauses_hash, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $user['id'], $user['email'], code_hash($id, $code), bx_clauses_hash(), $now, $now + BX_CLAUSE_CODE_MINUTES * 60]);
    $list = implode("\n", array_map(fn ($c, $i) => ($i + 1) . '. ' . $c, bx_clauses(), array_keys(bx_clauses())));
    $minutes = BX_CLAUSE_CODE_MINUTES;
    $text = "Ciao,\n\nper il negozio “{$shop['name']}” hai chiesto di approvare specificamente, ai sensi degli artt. 1341 e 1342 del codice civile, "
        . "queste clausole dei termini di Cardoscope Business (versione " . BUSINESS_TERMS_VERSION . "):\n\n$list\n\n"
        . "Per approvarle scrivi nell’app questo codice entro $minutes minuti:\n\n$code\n\n"
        . "Scrivendolo firmi l’approvazione con una firma elettronica semplice: ne restano la data, l’ora, questo indirizzo email e il testo delle clausole. "
        . "Se non l’hai chiesto tu, ignora questa email.";
    $html = '<p>Ciao,</p><p>per il negozio “' . htmlspecialchars($shop['name'], ENT_QUOTES) . '” hai chiesto di approvare specificamente, ai sensi degli artt. 1341 e 1342 del codice civile, '
        . 'queste clausole dei termini di Cardoscope Business (versione ' . BUSINESS_TERMS_VERSION . '):</p><ol>'
        . implode('', array_map(fn ($c) => '<li>' . htmlspecialchars($c, ENT_QUOTES) . '</li>', bx_clauses())) . '</ol>'
        . "<p>Per approvarle scrivi nell’app questo codice entro $minutes minuti:</p>"
        . "<p style=\"font-size:32px;font-weight:bold;letter-spacing:6px;font-family:monospace\">$code</p>"
        . '<p>Scrivendolo firmi l’approvazione con una firma elettronica semplice: ne restano la data, l’ora, questo indirizzo email e il testo delle clausole. Se non l’hai chiesto tu, ignora questa email.</p>';
    send_email($user['email'], "Approva le clausole di Cardoscope Business: $code", $text, $html);
    $at = strpos($user['email'], '@');
    return ['sent_to' => substr($user['email'], 0, min(2, (int) $at)) . '…' . substr($user['email'], (int) $at), 'expires_at' => $now + BX_CLAUSE_CODE_MINUTES * 60];
}

/** The owner types the code: the clauses are approved, and the proof kept. */
function bx_clauses_sign(array $shop, array $user, mixed $code, ?int $now = null): array
{
    $now ??= time();
    $code = preg_replace('/\D/', '', (string) $code);
    $row = row('SELECT * FROM biz_clause_codes WHERE shop_id = ? AND used_at IS NULL AND expires_at > ? ORDER BY created_at DESC LIMIT 1', [$shop['id'], $now]);
    if ($row === null || (int) $row['attempts'] >= BX_CLAUSE_CODE_ATTEMPTS) {
        throw new HttpError(410, 'Il codice è scaduto o è stato provato troppe volte: chiedine un altro.', ['field' => 'code']);
    }
    if ($row['clauses_hash'] !== bx_clauses_hash()) {
        throw new HttpError(409, 'Le clausole sono cambiate dopo l’invio del codice: chiedine un altro.', ['field' => 'code']);
    }
    if ($row['user_id'] !== $user['id'] || !hash_equals($row['code_hash'], code_hash($row['id'], $code))) {
        run('UPDATE biz_clause_codes SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        throw new HttpError(400, 'Codice sbagliato.', ['field' => 'code', 'attempts_left' => BX_CLAUSE_CODE_ATTEMPTS - (int) $row['attempts'] - 1]);
    }
    bx_tx(function () use ($shop, $user, $row, $now) {
        if (run('UPDATE biz_clause_codes SET used_at = ? WHERE id = ? AND used_at IS NULL', [$now, $row['id']]) !== 1) {
            throw new HttpError(410, 'Il codice è già stato usato: chiedine un altro.', ['field' => 'code']);
        }
        run('INSERT INTO biz_clause_signatures (id, shop_id, user_id, email, version, clauses, clauses_hash, code_id, ip, user_agent, signed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [bin2hex(random_bytes(12)), $shop['id'], $user['id'], $row['email'], BUSINESS_TERMS_VERSION, json_encode(bx_clauses(), JSON_UNESCAPED_UNICODE),
             bx_clauses_hash(), $row['id'], function_exists('client_ip') && PHP_SAPI !== 'cli' ? client_ip() : null,
             mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300) ?: null, $now]);
        run('UPDATE biz_shops SET clauses_hash = ?, clauses_signed_at = ? WHERE id = ?', [bx_clauses_hash(), $now, $shop['id']]);
    });
    return ['signed_at' => $now];
}
