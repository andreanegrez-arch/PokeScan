<?php
// Cardoscope Business <-> the shop's own management database ("gestionale").
//
// The shop enters the address and credentials of its database (PostgreSQL or
// MySQL/MariaDB). Cardoscope reads its structure, proposes which tables and
// columns hold articles, stock movements and documents (the shop checks and
// corrects the proposal), then writes every purchase, sale, refund and stock
// change there as it happens.
//
// Nothing is lost when the database is unreachable: each change is first
// written to the outbox, in the same transaction as the change itself
// (transactional outbox). Delivery is tried at once; what fails is retried
// by the worker (bin/worker.php) with growing waits, in order, per database.
// Every write is idempotent (external reference or document number), so a
// retry never doubles a movement.
//
// Safety: credentials are encrypted (libsodium, BUSINESS_SECRET_KEY); the
// password never leaves the server again. Table and column names come only
// from the database's own structure (no free SQL); values are always bound.
// Addresses inside private networks are refused (the server must not be
// used to reach its own neighbours), unless BUSINESS_CONNECTOR_ALLOW_PRIVATE=1.
declare(strict_types=1);

const BX_CONNECTOR_KINDS = ['pgsql', 'mysql'];
const BX_RETRY_WAITS = [60, 300, 900, 1800, 3600, 7200, 14400, 28800, 43200, 86400];  // then "dead"

function bx_connector_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_connectors (
        id              TEXT PRIMARY KEY,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        kind            TEXT NOT NULL,
        label           TEXT NOT NULL,
        host            TEXT NOT NULL,
        port            INTEGER NOT NULL,
        dbname          TEXT NOT NULL,
        username        TEXT NOT NULL,
        secret          TEXT NOT NULL,
        options         TEXT NOT NULL DEFAULT '{}',
        schema_cache    TEXT,
        mapping         TEXT,
        active          INTEGER NOT NULL DEFAULT 0,
        last_ok_at      BIGINT,
        last_error      TEXT,
        created_at      BIGINT NOT NULL,
        updated_at      BIGINT NOT NULL
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_outbox (
        id              TEXT PRIMARY KEY,
        seq             BIGINT NOT NULL,
        shop_id         TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        connector_id    TEXT NOT NULL REFERENCES biz_connectors (id) ON DELETE CASCADE,
        event           TEXT NOT NULL,
        ref             TEXT NOT NULL,
        payload         TEXT NOT NULL,
        status          TEXT NOT NULL DEFAULT 'pending',
        attempts        INTEGER NOT NULL DEFAULT 0,
        next_try_at     BIGINT NOT NULL,
        last_error      TEXT,
        created_at      BIGINT NOT NULL,
        sent_at         BIGINT,
        latency_ms      INTEGER,
        UNIQUE (connector_id, event, ref)
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_outbox_due ON biz_outbox (connector_id, status, seq)');
}

// ---------------------------------------------------------------------------
// Secrets
// ---------------------------------------------------------------------------

function bx_secret_key(): string
{
    $key = base64_decode(env('BUSINESS_SECRET_KEY'), true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new HttpError(503, 'Encryption is not set up on the server (BUSINESS_SECRET_KEY).');
    }
    return $key;
}

function bx_encrypt(string $plain): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, bx_secret_key()));
}

function bx_decrypt(string $stored): string
{
    $raw = str_starts_with($stored, 'v1:') ? base64_decode(substr($stored, 3), true) : false;
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        throw new RuntimeException('Unreadable secret.');
    }
    $plain = sodium_crypto_secretbox_open(
        substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), bx_secret_key(),
    );
    if ($plain === false) {
        throw new RuntimeException('Secret encrypted with another key.');
    }
    return $plain;
}

// ---------------------------------------------------------------------------
// Opening the shop's database
// ---------------------------------------------------------------------------

/** The host's addresses, refusing private and reserved ones (unless allowed). */
function bx_resolve_public_host(string $host): string
{
    if (!preg_match('/^[A-Za-z0-9.\-:]{1,253}$/', $host)) {
        throw new HttpError(422, 'Invalid host name.', ['field' => 'host']);
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_merge(
        gethostbynamel($host) ?: [],
        array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
    );
    if ($ips === []) {
        throw new HttpError(422, 'The host name does not resolve.', ['field' => 'host']);
    }
    if (env('BUSINESS_CONNECTOR_ALLOW_PRIVATE') !== '1') {
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new HttpError(422, 'Private or reserved addresses are not allowed.', ['field' => 'host']);
            }
        }
    }
    return $ips[0];
}

/** Opens a connection to the shop's database. */
function bx_connect(array $connector): PDO
{
    $ip = bx_resolve_public_host($connector['host']);
    $password = bx_decrypt($connector['secret']);
    $options = json_decode($connector['options'] ?: '{}', true) ?: [];
    $attrs = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5];
    if ($connector['kind'] === 'pgsql') {
        $ssl = in_array($options['sslmode'] ?? 'prefer', ['disable', 'prefer', 'require', 'verify-ca', 'verify-full'], true) ? ($options['sslmode'] ?? 'prefer') : 'prefer';
        // host = name (for TLS checks), hostaddr = the address checked above (no DNS tricks in between).
        $dsn = sprintf('pgsql:host=%s;hostaddr=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=5;application_name=cardoscope',
            $connector['host'], $ip, (int) $connector['port'], $connector['dbname'], $ssl);
        $pdo = new PDO($dsn, $connector['username'], $password, $attrs);
        $pdo->exec('SET statement_timeout = 10000');
        return $pdo;
    }
    if ($connector['kind'] === 'mysql') {
        if (!empty($options['ssl_ca'])) {
            $attrs[PDO::MYSQL_ATTR_SSL_CA] = $options['ssl_ca'];
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $ip, (int) $connector['port'], $connector['dbname']);
        return new PDO($dsn, $connector['username'], $password, $attrs);
    }
    throw new HttpError(422, 'Unknown database kind.', ['field' => 'kind']);
}

function bx_quote_ident(string $kind, string $name): string
{
    $parts = explode('.', $name);
    foreach ($parts as $part) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $part)) {
            throw new HttpError(422, "Invalid name $name.");
        }
    }
    $q = $kind === 'mysql' ? '`' : '"';
    return implode('.', array_map(fn ($p) => $q . $p . $q, $parts));
}

/**
 * Tables and columns of the database (user tables only).
 *
 * @return array<string, list<string>> table => columns
 */
function bx_introspect(PDO $pdo, string $kind): array
{
    $sql = $kind === 'mysql'
        ? 'SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position'
        : "SELECT CASE WHEN table_schema = 'public' THEN table_name ELSE table_schema || '.' || table_name END AS t, column_name AS c
           FROM information_schema.columns WHERE table_schema NOT IN ('pg_catalog', 'information_schema') ORDER BY table_schema, table_name, ordinal_position";
    $schema = [];
    foreach ($pdo->query($sql)->fetchAll() as $r) {
        $schema[$r['t']][] = $r['c'];
    }
    return $schema;
}

// ---------------------------------------------------------------------------
// Mapping: which of their tables and columns hold what
// ---------------------------------------------------------------------------

/**
 * The entities Cardoscope writes, their fields (required ones first) and the
 * names those fields usually have in Italian and English management software.
 */
function bx_mapping_model(): array
{
    return [
        'articoli' => [
            'tables' => ['articoli', 'articolo', 'prodotti', 'prodotto', 'anagrafica_articoli', 'magazzino_articoli', 'products', 'items', 'product'],
            'required' => ['sku', 'descrizione'],
            'fields' => [
                'sku' => ['codice', 'cod_articolo', 'codice_articolo', 'codart', 'sku', 'code', 'item_code', 'product_code'],
                'descrizione' => ['descrizione', 'nome', 'denominazione', 'titolo', 'name', 'description', 'title'],
                'prezzo' => ['prezzo', 'prezzo_vendita', 'prezzo_listino', 'listino', 'price', 'sale_price', 'list_price'],
                'costo' => ['costo', 'costo_medio', 'prezzo_acquisto', 'costo_acquisto', 'cost', 'purchase_price', 'average_cost'],
                'giacenza' => ['giacenza', 'esistenza', 'quantita', 'qta', 'disponibilita', 'stock', 'qty', 'quantity', 'on_hand'],
                'categoria' => ['categoria', 'gruppo', 'famiglia', 'category'],
            ],
        ],
        'movimenti' => [
            'tables' => ['movimenti', 'movimenti_magazzino', 'movimenti_mag', 'mov_magazzino', 'stock_movements', 'inventory_movements', 'stock_moves'],
            'required' => ['sku', 'data', 'quantita'],
            'fields' => [
                'sku' => ['codice', 'cod_articolo', 'codice_articolo', 'codart', 'articolo', 'sku', 'item_code', 'product_code'],
                'data' => ['data', 'data_movimento', 'data_mov', 'date', 'moved_at', 'created_at'],
                'quantita' => ['quantita', 'qta', 'quantity', 'qty'],
                'causale' => ['causale', 'tipo', 'tipo_movimento', 'reason', 'type', 'kind'],
                'costo_unitario' => ['costo', 'costo_unitario', 'unit_cost', 'cost'],
                'prezzo_unitario' => ['prezzo', 'prezzo_unitario', 'unit_price', 'price'],
                'documento' => ['documento', 'rif_documento', 'numero_documento', 'doc', 'document', 'document_number'],
                'rif_esterno' => ['rif_esterno', 'riferimento_esterno', 'id_esterno', 'external_ref', 'external_id', 'ref'],
            ],
        ],
        'documenti' => [
            'tables' => ['documenti', 'documento', 'testate', 'testata_documenti', 'vendite', 'fatture', 'orders', 'documents', 'sales'],
            'required' => ['numero', 'data', 'totale'],
            'fields' => [
                'numero' => ['numero', 'numero_documento', 'num_doc', 'number', 'document_number', 'order_number'],
                'data' => ['data', 'data_documento', 'data_doc', 'date', 'document_date', 'created_at'],
                'totale' => ['totale', 'importo', 'totale_documento', 'total', 'amount', 'grand_total'],
                'tipo' => ['tipo', 'tipo_documento', 'type', 'document_type'],
                'canale' => ['canale', 'canale_vendita', 'channel', 'source'],
                'controparte' => ['cliente', 'fornitore', 'controparte', 'ragione_sociale', 'customer', 'party', 'customer_name'],
                'commissioni' => ['commissioni', 'spese_commissioni', 'fees', 'commission'],
                'regime_iva' => ['regime_iva', 'regime', 'vat_regime', 'tax_regime'],
                'rif_esterno' => ['rif_esterno', 'riferimento_esterno', 'id_esterno', 'external_ref', 'external_id'],
                'id' => ['id', 'id_documento', 'documento_id'],
            ],
        ],
        'righe' => [
            'tables' => ['righe', 'righe_documento', 'righe_documenti', 'dettaglio', 'dettaglio_documenti', 'document_lines', 'order_lines', 'lines', 'order_items'],
            'required' => ['documento', 'sku', 'quantita', 'prezzo'],
            'fields' => [
                'documento' => ['documento_id', 'id_documento', 'documento', 'numero_documento', 'document_id', 'order_id', 'doc_id'],
                'sku' => ['codice', 'cod_articolo', 'codice_articolo', 'articolo', 'sku', 'item_code', 'product_code'],
                'descrizione' => ['descrizione', 'nome', 'description', 'title', 'name'],
                'quantita' => ['quantita', 'qta', 'quantity', 'qty'],
                'prezzo' => ['prezzo', 'prezzo_unitario', 'unit_price', 'price'],
                'costo' => ['costo', 'costo_unitario', 'unit_cost', 'cost'],
            ],
        ],
    ];
}

/**
 * Proposes a mapping from the database's structure. For each entity: the
 * table with the best name and the most recognised columns. What it can't
 * find is left out; required fields missing are listed in "missing".
 */
function bx_auto_map(array $schema): array
{
    $norm = fn (string $s) => strtolower(preg_replace('/[^a-z0-9]/i', '', basename(str_replace('.', '/', $s))));
    $mapping = [];
    $missing = [];
    foreach (bx_mapping_model() as $entity => $model) {
        $best = null;
        $bestScore = 0;
        foreach ($schema as $table => $columns) {
            $score = 0;
            foreach ($model['tables'] as $rank => $name) {
                if ($norm($table) === $norm($name)) {
                    $score += 100 - $rank;
                    break;
                }
            }
            $found = bx_map_columns($columns, $model['fields']);
            $requiredFound = count(array_intersect($model['required'], array_keys($found)));
            $score += $requiredFound * 20 + count($found) * 3;
            if ($requiredFound === 0 && $score < 100) {
                continue;
            }
            if ($score > $bestScore) {
                $best = $table;
                $bestScore = $score;
            }
        }
        if ($best === null) {
            $missing[$entity] = ['table'];
            continue;
        }
        $columns = bx_map_columns($schema[$best], $model['fields']);
        $mapping[$entity] = ['table' => $best, 'columns' => $columns];
        $lack = array_values(array_diff($model['required'], array_keys($columns)));
        if ($lack !== []) {
            $missing[$entity] = $lack;
        }
    }
    if (isset($mapping['righe'], $mapping['documenti'])) {
        // Lines point to the document by its id when the documents table has one, else by number.
        $docHasId = isset($mapping['documenti']['columns']['id']);
        $lineColumn = strtolower($mapping['righe']['columns']['documento'] ?? '');
        $mapping['righe']['link'] = $docHasId && str_contains($lineColumn, 'id') ? 'id' : 'numero';
    }
    if (isset($mapping['articoli'])) {
        // When movements are written, the gestionale computes stock itself: Cardoscope doesn't overwrite it.
        $mapping['articoli']['giacenza'] = isset($mapping['movimenti']) ? 'lascia' : 'scrivi';
    }
    $mapping['causali'] = array_combine(BX_MOVE_KINDS, BX_MOVE_KINDS);
    return ['mapping' => $mapping, 'missing' => $missing];
}

/** @return array<string, string> field => column */
function bx_map_columns(array $columns, array $fields): array
{
    $norm = fn (string $s) => strtolower(preg_replace('/[^a-z0-9]/i', '', $s));
    $byNorm = [];
    foreach ($columns as $c) {
        $byNorm[$norm($c)] = $c;
    }
    $out = [];
    $used = [];
    foreach ($fields as $field => $names) {
        foreach ($names as $name) {
            $hit = $byNorm[$norm($name)] ?? null;
            if ($hit !== null && !isset($used[$hit])) {
                $out[$field] = $hit;
                $used[$hit] = true;
                break;
            }
        }
    }
    return $out;
}

/** Checks a mapping (from the app) against the database's real structure. */
function bx_validate_mapping(array $mapping, array $schema): array
{
    $clean = [];
    foreach (bx_mapping_model() as $entity => $model) {
        if (!isset($mapping[$entity])) {
            continue;
        }
        $table = (string) ($mapping[$entity]['table'] ?? '');
        if (!isset($schema[$table])) {
            throw new HttpError(422, "Table $table does not exist.", ['field' => "mapping.$entity"]);
        }
        $cols = [];
        foreach ((array) ($mapping[$entity]['columns'] ?? []) as $field => $column) {
            if (!isset($model['fields'][$field])) {
                continue;
            }
            if (!in_array($column, $schema[$table], true)) {
                throw new HttpError(422, "Column $column is not in $table.", ['field' => "mapping.$entity.$field"]);
            }
            $cols[$field] = $column;
        }
        foreach ($model['required'] as $field) {
            if (!isset($cols[$field])) {
                throw new HttpError(422, "$entity needs the column for $field.", ['field' => "mapping.$entity.$field"]);
            }
        }
        $clean[$entity] = ['table' => $table, 'columns' => $cols];
    }
    if (!isset($clean['articoli'])) {
        throw new HttpError(422, 'At least the articles table is needed.', ['field' => 'mapping.articoli']);
    }
    $clean['articoli']['giacenza'] = ($mapping['articoli']['giacenza'] ?? 'lascia') === 'scrivi' ? 'scrivi' : 'lascia';
    if (isset($clean['righe'])) {
        if (!isset($clean['documenti'])) {
            throw new HttpError(422, 'Document lines need the documents table.', ['field' => 'mapping.righe']);
        }
        $clean['righe']['link'] = ($mapping['righe']['link'] ?? 'numero') === 'id' ? 'id' : 'numero';
        if ($clean['righe']['link'] === 'id' && !isset($clean['documenti']['columns']['id'])) {
            throw new HttpError(422, 'Lines linked by id need the documents id column.', ['field' => 'mapping.documenti.id']);
        }
    }
    $causali = [];
    foreach (BX_MOVE_KINDS as $kind) {
        $value = (string) ($mapping['causali'][$kind] ?? $kind);
        $causali[$kind] = mb_substr($value, 0, 40);
    }
    $clean['causali'] = $causali;
    return $clean;
}

// ---------------------------------------------------------------------------
// Connectors (API side)
// ---------------------------------------------------------------------------

/** Saves the address and credentials, connects once and proposes a mapping. */
function bx_save_connector(string $shopId, array $body, ?array $existing = null): array
{
    $kind = (string) ($body['kind'] ?? $existing['kind'] ?? 'pgsql');
    if (!in_array($kind, BX_CONNECTOR_KINDS, true)) {
        throw new HttpError(422, 'Choose PostgreSQL or MySQL/MariaDB.', ['field' => 'kind']);
    }
    $host = trim((string) ($body['host'] ?? $existing['host'] ?? ''));
    $port = (int) ($body['port'] ?? $existing['port'] ?? ($kind === 'mysql' ? 3306 : 5432));
    $dbname = trim((string) ($body['dbname'] ?? $existing['dbname'] ?? ''));
    $username = trim((string) ($body['username'] ?? $existing['username'] ?? ''));
    $password = (string) ($body['password'] ?? '');
    if ($host === '' || $dbname === '' || $username === '' || $port < 1 || $port > 65535) {
        throw new HttpError(422, 'Host, port, database and user are required.', ['field' => 'host']);
    }
    if ($password === '' && $existing === null) {
        throw new HttpError(422, 'The password is required.', ['field' => 'password']);
    }
    if (!preg_match('/^[A-Za-z0-9_\-.$]{1,63}$/', $dbname)) {
        throw new HttpError(422, 'Invalid database name.', ['field' => 'dbname']);
    }
    $options = ['sslmode' => (string) ($body['sslmode'] ?? 'prefer')];
    $connector = [
        'id' => $existing['id'] ?? bx_id(), 'shop_id' => $shopId, 'kind' => $kind,
        'label' => mb_substr(trim((string) ($body['label'] ?? $existing['label'] ?? 'Gestionale')), 0, 60) ?: 'Gestionale',
        'host' => $host, 'port' => $port, 'dbname' => $dbname, 'username' => $username,
        'secret' => $password === '' ? $existing['secret'] : bx_encrypt($password),
        'options' => json_encode($options),
    ];
    try {
        $pdo = bx_connect($connector);
        $schema = bx_introspect($pdo, $kind);
    } catch (PDOException $e) {
        throw new HttpError(422, 'Connection failed: ' . bx_safe_error($e->getMessage()), ['field' => 'host']);
    }
    $proposal = bx_auto_map($schema);
    $now = time();
    run('DELETE FROM biz_connectors WHERE id = ?', [$connector['id']]);
    run(
        'INSERT INTO biz_connectors (id, shop_id, kind, label, host, port, dbname, username, secret, options, schema_cache, mapping,
                                     active, last_ok_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)',
        [$connector['id'], $shopId, $kind, $connector['label'], $host, $port, $dbname, $username, $connector['secret'],
         $connector['options'], json_encode($schema), $existing['mapping'] ?? null, $now, $existing['created_at'] ?? $now, $now],
    );
    return ['connector' => bx_connector_out(row('SELECT * FROM biz_connectors WHERE id = ?', [$connector['id']])), 'proposal' => $proposal, 'tables' => $schema];
}

/** A driver's error without anything that could reveal the password. */
function bx_safe_error(string $message): string
{
    return mb_substr(preg_replace('/password[^\s,;]*\s*[=:]\s*\S+/i', 'password=***', $message), 0, 300);
}

function bx_activate_connector(string $shopId, string $connectorId, array $mapping): array
{
    $connector = row('SELECT * FROM biz_connectors WHERE id = ? AND shop_id = ?', [$connectorId, $shopId]);
    if ($connector === null) {
        throw new HttpError(404, 'Connector not found.');
    }
    $clean = bx_validate_mapping($mapping, json_decode($connector['schema_cache'] ?: '[]', true) ?: []);
    run('UPDATE biz_connectors SET mapping = ?, active = 1, updated_at = ? WHERE id = ?', [json_encode($clean), time(), $connectorId]);
    return bx_connector_out(row('SELECT * FROM biz_connectors WHERE id = ?', [$connectorId]));
}

function bx_connector_out(array $c): array
{
    $counts = row(
        "SELECT COUNT(*) FILTER (WHERE status = 'pending') AS pending, COUNT(*) FILTER (WHERE status = 'dead') AS dead,
                COUNT(*) FILTER (WHERE status = 'sent') AS sent, AVG(latency_ms) FILTER (WHERE status = 'sent') AS latency
         FROM biz_outbox WHERE connector_id = ?",
        [$c['id']],
    );
    return [
        'id' => $c['id'], 'kind' => $c['kind'], 'label' => $c['label'], 'host' => $c['host'], 'port' => (int) $c['port'],
        'dbname' => $c['dbname'], 'username' => $c['username'], 'password' => 'impostata',
        'active' => (bool) $c['active'], 'mapping' => json_decode($c['mapping'] ?: 'null', true),
        'last_ok_at' => $c['last_ok_at'] === null ? null : (int) $c['last_ok_at'], 'last_error' => $c['last_error'],
        'queue' => ['pending' => (int) $counts['pending'], 'dead' => (int) $counts['dead'], 'sent' => (int) $counts['sent'],
            'avg_latency_ms' => $counts['latency'] === null ? null : (int) round((float) $counts['latency'])],
    ];
}

// ---------------------------------------------------------------------------
// Outbox
// ---------------------------------------------------------------------------

/** Queues an event for every active database of the shop (same transaction as the change). */
function bx_outbox_add(string $shopId, string $event, string $ref, array $payload): void
{
    static $seq = 0;
    $connectors = rows('SELECT id FROM biz_connectors WHERE shop_id = ? AND active = 1', [$shopId]);
    if ($connectors === []) {
        return;
    }
    $now = time();
    foreach ($connectors as $c) {
        $order = (int) (microtime(true) * 1000) * 1000 + (++$seq % 1000);
        run(
            'INSERT INTO biz_outbox (id, seq, shop_id, connector_id, event, ref, payload, next_try_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (connector_id, event, ref) DO NOTHING',
            [bx_id(), $order, $shopId, $c['id'], $event, mb_substr($ref, 0, 200), json_encode($payload, JSON_UNESCAPED_UNICODE), $now, $now],
        );
    }
}

/**
 * Delivers what is due for the shop's databases, oldest first, within a time
 * budget. A failure stops that database's queue (so an article is always
 * written before the movements that use it) and schedules the next try.
 *
 * @return array{sent: int, failed: int}
 */
function bx_deliver(?string $shopId = null, int $budgetMs = 1500, ?int $now = null): array
{
    $now ??= time();
    $start = microtime(true);
    $sent = 0;
    $failed = 0;
    $connectors = $shopId === null
        ? rows("SELECT DISTINCT c.* FROM biz_connectors c JOIN biz_outbox o ON o.connector_id = c.id AND o.status = 'pending' WHERE c.active = 1")
        : rows('SELECT * FROM biz_connectors WHERE shop_id = ? AND active = 1', [$shopId]);
    foreach ($connectors as $connector) {
        $due = rows("SELECT * FROM biz_outbox WHERE connector_id = ? AND status = 'pending' ORDER BY seq LIMIT 200", [$connector['id']]);
        if ($due === [] || (int) $due[0]['next_try_at'] > $now) {
            continue;  // the oldest waits: the rest wait behind it
        }
        try {
            $pdo = bx_connect($connector);
        } catch (Throwable $e) {
            bx_outbox_failed($due[0], $connector, $e, $now);
            $failed++;
            continue;
        }
        $mapping = json_decode($connector['mapping'], true);
        foreach ($due as $item) {
            if ((microtime(true) - $start) * 1000 > $budgetMs) {
                break 2;
            }
            try {
                $pdo->beginTransaction();
                bx_write_event($pdo, $connector['kind'], $mapping, $item['event'], json_decode($item['payload'], true));
                $pdo->commit();
                $latency = (int) round(microtime(true) * 1000) - intdiv((int) $item['seq'], 1000);
                run("UPDATE biz_outbox SET status = 'sent', sent_at = ?, attempts = attempts + 1, last_error = NULL, latency_ms = ? WHERE id = ?",
                    [time(), max(0, $latency), $item['id']]);
                run('UPDATE biz_connectors SET last_ok_at = ?, last_error = NULL WHERE id = ?', [time(), $connector['id']]);
                $sent++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                bx_outbox_failed($item, $connector, $e, $now);
                $failed++;
                break;
            }
        }
    }
    return ['sent' => $sent, 'failed' => $failed];
}

function bx_outbox_failed(array $item, array $connector, Throwable $e, int $now): void
{
    $attempts = (int) $item['attempts'] + 1;
    $dead = $attempts > count(BX_RETRY_WAITS);
    $wait = BX_RETRY_WAITS[min($attempts, count(BX_RETRY_WAITS)) - 1];
    $message = bx_safe_error($e->getMessage());
    run('UPDATE biz_outbox SET attempts = ?, status = ?, next_try_at = ?, last_error = ? WHERE id = ?',
        [$attempts, $dead ? 'dead' : 'pending', $now + $wait, $message, $item['id']]);
    run('UPDATE biz_connectors SET last_error = ? WHERE id = ?', [$message, $connector['id']]);
}

/** Puts the stopped events of a database back in the queue (after the shop fixed it). */
function bx_outbox_retry(string $shopId, string $connectorId): int
{
    return run("UPDATE biz_outbox SET status = 'pending', next_try_at = ?, attempts = 0 WHERE shop_id = ? AND connector_id = ? AND status IN ('dead', 'pending')",
        [time(), $shopId, $connectorId]);
}

// ---------------------------------------------------------------------------
// Writing into the shop's database
// ---------------------------------------------------------------------------

function bx_write_event(PDO $pdo, string $kind, array $mapping, string $event, array $payload): void
{
    match ($event) {
        'articolo' => bx_upsert_article($pdo, $kind, $mapping, $payload['product']),
        'movimento' => bx_write_move($pdo, $kind, $mapping, $payload['product'], $payload['move']),
        'documento' => bx_write_document($pdo, $kind, $mapping, $payload['document'], $payload['lines'] ?? []),
        'stato_ordine' => null,  // documents don't change once written; the state lives in Cardoscope
        default => throw new RuntimeException("Unknown event $event"),
    };
}

/** Inserts the values in a mapped table. @param array<string, mixed> $fields field => value */
function bx_insert(PDO $pdo, string $kind, array $entity, array $fields): void
{
    $cols = [];
    $values = [];
    foreach ($fields as $field => $value) {
        if (isset($entity['columns'][$field])) {
            $cols[] = bx_quote_ident($kind, $entity['columns'][$field]);
            $values[] = $value;
        }
    }
    $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', bx_quote_ident($kind, $entity['table']), implode(', ', $cols),
        implode(', ', array_fill(0, count($cols), '?')));
    $pdo->prepare($sql)->execute($values);
}

function bx_exists(PDO $pdo, string $kind, array $entity, string $field, mixed $value): bool
{
    if (!isset($entity['columns'][$field])) {
        return false;
    }
    $statement = $pdo->prepare(sprintf('SELECT 1 FROM %s WHERE %s = ? LIMIT 1', bx_quote_ident($kind, $entity['table']),
        bx_quote_ident($kind, $entity['columns'][$field])));
    $statement->execute([$value]);
    return $statement->fetchColumn() !== false;
}

function bx_upsert_article(PDO $pdo, string $kind, array $mapping, array $product): void
{
    $entity = $mapping['articoli'];
    $fields = ['sku' => $product['sku'], 'descrizione' => bx_article_title($product), 'prezzo' => $product['price'],
        'costo' => $product['cost'], 'categoria' => 'Carte ' . ucfirst((string) $product['game'])];
    if (($entity['giacenza'] ?? 'lascia') === 'scrivi') {
        $fields['giacenza'] = $product['on_hand'];
    }
    if (!bx_exists($pdo, $kind, $entity, 'sku', $product['sku'])) {
        bx_insert($pdo, $kind, $entity, $fields);
        return;
    }
    unset($fields['sku'], $fields['categoria']);  // keep their category if they changed it
    $sets = [];
    $values = [];
    foreach ($fields as $field => $value) {
        if (isset($entity['columns'][$field]) && $value !== null) {
            $sets[] = bx_quote_ident($kind, $entity['columns'][$field]) . ' = ?';
            $values[] = $value;
        }
    }
    if ($sets === []) {
        return;
    }
    $values[] = $product['sku'];
    $pdo->prepare(sprintf('UPDATE %s SET %s WHERE %s = ?', bx_quote_ident($kind, $entity['table']), implode(', ', $sets),
        bx_quote_ident($kind, $entity['columns']['sku'])))->execute($values);
}

function bx_article_title(array $p): string
{
    $cond = ['mint' => 'MT', 'near_mint' => 'NM', 'excellent' => 'EX', 'good' => 'GD', 'light_played' => 'LP', 'played' => 'PL', 'poor' => 'PO'][$p['condition']] ?? '';
    return mb_substr(trim(sprintf('%s %s %s %s %s%s', $p['name'], $p['set_code'] ?? '', $p['number'] ?? '', strtoupper($p['lang']), $cond,
        $p['variant'] !== 'normal' ? ' ' . $p['variant'] : '')), 0, 200);
}

function bx_write_move(PDO $pdo, string $kind, array $mapping, array $product, array $move): void
{
    bx_upsert_article($pdo, $kind, $mapping, $product);
    if (!isset($mapping['movimenti'])) {
        return;
    }
    $entity = $mapping['movimenti'];
    if (bx_exists($pdo, $kind, $entity, 'rif_esterno', 'cardoscope:' . $move['id'])) {
        return;  // already there (a retry after a lost answer)
    }
    bx_insert($pdo, $kind, $entity, [
        'sku' => $product['sku'], 'data' => date('Y-m-d H:i:s', $move['at']), 'quantita' => $move['qty'],
        'causale' => $mapping['causali'][$move['kind']] ?? $move['kind'], 'costo_unitario' => $move['unit_cost'],
        'prezzo_unitario' => $move['unit_price'], 'documento' => $move['doc_id'], 'rif_esterno' => 'cardoscope:' . $move['id'],
    ]);
}

function bx_write_document(PDO $pdo, string $kind, array $mapping, array $doc, array $lines): void
{
    if (!isset($mapping['documenti'])) {
        return;
    }
    $entity = $mapping['documenti'];
    $ref = 'cardoscope:' . $doc['external_ref'];
    if (bx_exists($pdo, $kind, $entity, 'rif_esterno', $ref) || (!isset($entity['columns']['rif_esterno']) && bx_exists($pdo, $kind, $entity, 'numero', $doc['number']))) {
        return;
    }
    bx_insert($pdo, $kind, $entity, [
        'numero' => $doc['number'], 'data' => $doc['date'], 'totale' => $doc['total'], 'tipo' => $doc['type'],
        'canale' => $doc['channel'], 'controparte' => $doc['party'], 'commissioni' => $doc['fees'],
        'regime_iva' => $doc['vat_regime'], 'rif_esterno' => $ref,
    ]);
    if (!isset($mapping['righe']) || $lines === []) {
        return;
    }
    $link = $doc['number'];
    if ($mapping['righe']['link'] === 'id') {
        $idColumn = bx_quote_ident($kind, $entity['columns']['id']);
        $statement = $pdo->prepare(sprintf('SELECT %s FROM %s WHERE %s = ? ORDER BY %s DESC LIMIT 1',
            $idColumn, bx_quote_ident($kind, $entity['table']), bx_quote_ident($kind, $entity['columns']['numero']), $idColumn));
        $statement->execute([$doc['number']]);
        $link = $statement->fetchColumn();
    }
    foreach ($lines as $line) {
        bx_insert($pdo, $kind, $mapping['righe'], [
            'documento' => $link, 'sku' => $line['sku'], 'descrizione' => $line['title'] ?? $line['sku'],
            'quantita' => $line['qty'], 'prezzo' => $line['unit_price'] ?? $line['unit_cost'] ?? 0, 'costo' => $line['unit_cost'] ?? null,
        ]);
    }
}

// ---------------------------------------------------------------------------
// Reading from the shop's database
// ---------------------------------------------------------------------------

/**
 * Their articles with stock, to compare with Cardoscope's (or to import
 * non-card products). Read-only; at most $limit rows.
 */
function bx_read_articles(array $connector, int $limit = 500): array
{
    $mapping = json_decode($connector['mapping'] ?: 'null', true);
    if (!isset($mapping['articoli'])) {
        throw new HttpError(409, 'Map the articles table first.');
    }
    $kind = $connector['kind'];
    $entity = $mapping['articoli'];
    $select = [];
    foreach (['sku', 'descrizione', 'prezzo', 'costo', 'giacenza'] as $field) {
        if (isset($entity['columns'][$field])) {
            $select[] = bx_quote_ident($kind, $entity['columns'][$field]) . ' AS ' . $field;
        }
    }
    $pdo = bx_connect($connector);
    $statement = $pdo->prepare(sprintf('SELECT %s FROM %s ORDER BY 1 LIMIT %d', implode(', ', $select), bx_quote_ident($kind, $entity['table']), max(1, min(5000, $limit))));
    $statement->execute();
    return $statement->fetchAll();
}

/**
 * Differences between the two sides' stock: what to look at before trusting
 * either. Only articles both know (same SKU) and only when their side keeps
 * a stock column.
 */
function bx_reconcile(string $shopId, array $connector): array
{
    $theirs = [];
    foreach (bx_read_articles($connector, 5000) as $a) {
        $theirs[(string) $a['sku']] = $a;
    }
    $diff = [];
    foreach (rows('SELECT sku, name, qty_on_hand FROM biz_products WHERE shop_id = ?', [$shopId]) as $p) {
        $other = $theirs[$p['sku']] ?? null;
        if ($other === null) {
            $diff[] = ['sku' => $p['sku'], 'name' => $p['name'], 'cardoscope' => (int) $p['qty_on_hand'], 'gestionale' => null];
        } elseif (array_key_exists('giacenza', $other) && (int) $other['giacenza'] !== (int) $p['qty_on_hand']) {
            $diff[] = ['sku' => $p['sku'], 'name' => $p['name'], 'cardoscope' => (int) $p['qty_on_hand'], 'gestionale' => (int) $other['giacenza']];
        }
    }
    return $diff;
}
