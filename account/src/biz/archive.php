<?php
// Cardoscope Business: the shop's archive, and backup and restore of the stock.
//
// The archive (biz_files): every file of a shop with its number (1, 2, 3… in
// that shop, like a protocol), folder, kind, versions, fingerprint (sha256)
// and words to search. The content sits in the database too (biz_file_blobs),
// so the server's backups cover it with nothing else to set up. A revised
// document is never overwritten: a new version points to the one it replaces.
// Files meant for the staff (the employee notice) can be confirmed as read.
//
// Backup and restore, three ways that work together:
//   1. Snapshots (biz_snapshots): the whole stock at a moment, taken before
//      every import and when the owner asks.
//   2. The ledger: every stock change is already a move (biz_moves) and every
//      price change is in biz_price_history; changes of category, grading and
//      place go to biz_product_changes. So the stock can be taken back to any
//      moment, or a single document (an import, a purchase, a restore) undone.
//      Sales are never undone: what was sold stays sold, and is listed.
//   3. Backups (folder "backup" of the archive): a .zip with products, lots
//      and moves in CSV, monthly for Pro shops or when the owner asks. It can
//      be downloaded, and loaded again through the import ("Porta le quantità
//      a quelle del file").
// A restore never rewrites history: it is a preview first, then adjustments
// ("Ripristino n. X") applied in blocks, and it can be undone in its turn.
declare(strict_types=1);

const BX_FILE_FOLDERS = ['legale' => 'Legale', 'personale' => 'Personale', 'backup' => 'Backup', 'import' => 'Import',
    'acquisti' => 'Acquisti', 'altro' => 'Altro'];
const BX_FILE_MAX_BYTES = 8 * 1024 * 1024;
/** Kinds of moves a restore never touches: sales and what comes back from them. */
const BX_SALE_KINDS = ['scarico_vendita', 'storno_vendita', 'reso_cliente'];
/** Product fields whose changes are kept (the rest are moves or prices). */
const BX_TRACKED_FIELDS = ['category', 'grader', 'grade', 'cert', 'location'];
const BX_RESTORE_CHUNK = 400;
const BX_SNAPSHOTS_KEPT = 10;
const BX_BACKUP_EVERY = ['mai' => null, 'settimana' => 7, 'mese' => 30];

function bx_archive_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_files (
        id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        shop_id       TEXT    NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        number        INTEGER NOT NULL,
        folder        TEXT    NOT NULL,
        kind          TEXT    NOT NULL,
        title         TEXT    NOT NULL,
        file_name     TEXT    NOT NULL,
        version       INTEGER NOT NULL DEFAULT 1,
        replaces_id   BIGINT  REFERENCES biz_files (id),
        mime          TEXT    NOT NULL,
        size_bytes    BIGINT  NOT NULL,
        sha256        TEXT    NOT NULL,
        storage_key   TEXT    NOT NULL,
        search_text   TSVECTOR,
        for_staff     BOOLEAN NOT NULL DEFAULT false,
        created_by    TEXT,
        created_at    BIGINT  NOT NULL,
        retain_until  DATE,
        deleted_at    BIGINT,
        UNIQUE (shop_id, number)
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_files_find ON biz_files (shop_id, folder, kind, created_at DESC)');
    $db->exec('CREATE INDEX IF NOT EXISTS biz_files_search ON biz_files USING GIN (search_text)');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_file_blobs (
        file_id  BIGINT PRIMARY KEY REFERENCES biz_files (id) ON DELETE CASCADE,
        shop_id  TEXT   NOT NULL,
        content  BYTEA  NOT NULL
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_file_acks (
        file_id   BIGINT NOT NULL REFERENCES biz_files (id) ON DELETE CASCADE,
        shop_id   TEXT   NOT NULL,
        user_id   TEXT   NOT NULL,
        acked_at  BIGINT NOT NULL,
        PRIMARY KEY (file_id, user_id)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_product_changes (
        id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        shop_id     TEXT   NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        product_id  TEXT   NOT NULL,
        field       TEXT   NOT NULL,
        old_value   TEXT,
        new_value   TEXT,
        user_id     TEXT,
        doc         TEXT,
        at          BIGINT NOT NULL
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_product_changes_at ON biz_product_changes (shop_id, at)');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_restore_points (
        id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        shop_id     TEXT   NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        label       TEXT   NOT NULL,
        at          BIGINT NOT NULL,
        created_by  TEXT
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_snapshots (
        id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        shop_id     TEXT    NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        number      INTEGER NOT NULL,
        reason      TEXT    NOT NULL,
        import_id   TEXT,
        products    INTEGER NOT NULL,
        copies      INTEGER NOT NULL,
        value_cost  BIGINT  NOT NULL,
        created_by  TEXT,
        created_at  BIGINT  NOT NULL,
        UNIQUE (shop_id, number)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_snapshot_rows (
        snapshot_id BIGINT  NOT NULL REFERENCES biz_snapshots (id) ON DELETE CASCADE,
        product_id  TEXT    NOT NULL,
        sku         TEXT    NOT NULL,
        qty         INTEGER NOT NULL,
        price_cents INTEGER,
        fields      JSONB   NOT NULL,
        lots        JSONB   NOT NULL,
        PRIMARY KEY (snapshot_id, product_id)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_restores (
        id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
        shop_id     TEXT    NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        number      INTEGER NOT NULL,
        target      JSONB   NOT NULL,
        label       TEXT    NOT NULL,
        plan        JSONB   NOT NULL,
        applied     INTEGER NOT NULL DEFAULT 0,
        result      JSONB   NOT NULL DEFAULT '{}',
        status      TEXT    NOT NULL,
        created_by  TEXT,
        created_at  BIGINT  NOT NULL,
        done_at     BIGINT,
        UNIQUE (shop_id, number)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_backup_plans (
        shop_id      TEXT    PRIMARY KEY REFERENCES biz_shops (id) ON DELETE CASCADE,
        every        TEXT    NOT NULL,
        keep_last    INTEGER NOT NULL DEFAULT 12,
        last_run_at  BIGINT,
        last_file_id BIGINT REFERENCES biz_files (id) ON DELETE SET NULL,
        last_error   TEXT
    )
    SQL);
}

/** A per-shop progressive number (1, 2, 3…) for a series: no gaps or doubles with two requests at once. */
function bx_seq(string $shopId, string $series): int
{
    return bx_tx(function () use ($shopId, $series) {
        $found = row('SELECT value FROM biz_counters WHERE shop_id = ? AND name = ? AND year = 0 FOR UPDATE', [$shopId, $series]);
        $value = $found === null ? 1 : (int) $found['value'] + 1;
        $found === null
            ? run('INSERT INTO biz_counters (shop_id, name, year, value) VALUES (?, ?, 0, ?)', [$shopId, $series, $value])
            : run('UPDATE biz_counters SET value = ? WHERE shop_id = ? AND name = ? AND year = 0', [$value, $shopId, $series]);
        return $value;
    });
}

// ---------------------------------------------------------------------------
// The archive
// ---------------------------------------------------------------------------

/**
 * Stores a file in the shop's archive. `replaces`: the number of the file this
 * is a new version of (same folder and kind, version + 1).
 */
function bx_file_store(string $shopId, ?string $userId, array $meta, string $bytes): array
{
    if ($bytes === '') {
        throw new HttpError(422, 'Il file è vuoto.', ['field' => 'file']);
    }
    if (strlen($bytes) > BX_FILE_MAX_BYTES) {
        throw new HttpError(413, 'Il file supera 8 MB.', ['field' => 'file']);
    }
    $folder = (string) ($meta['folder'] ?? 'altro');
    if (!isset(BX_FILE_FOLDERS[$folder])) {
        throw new HttpError(422, 'Cartella sconosciuta.', ['field' => 'folder']);
    }
    $fileName = bx_file_safe_name((string) ($meta['file_name'] ?? 'file'));
    $title = mb_substr(trim((string) ($meta['title'] ?? '')), 0, 160) ?: preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $fileName);
    $kind = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($meta['kind'] ?? 'documento'))) ?: 'documento';
    $retain = null;
    if (!empty($meta['retain_until'])) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $meta['retain_until']);
        if ($d === false) {
            throw new HttpError(422, 'Data di conservazione non valida (AAAA-MM-GG).', ['field' => 'retain_until']);
        }
        $retain = $d->format('Y-m-d');
    }
    $version = 1;
    $replacesId = null;
    $forStaff = !empty($meta['for_staff']);
    if (isset($meta['replaces']) && $meta['replaces'] !== null && $meta['replaces'] !== '') {
        $old = row('SELECT * FROM biz_files WHERE shop_id = ? AND number = ? AND deleted_at IS NULL', [$shopId, (int) $meta['replaces']])
            ?? throw new HttpError(404, 'Il file da sostituire non c’è.', ['field' => 'replaces']);
        $later = row('SELECT number FROM biz_files WHERE replaces_id = ? AND deleted_at IS NULL', [$old['id']]);
        if ($later !== null) {
            throw new HttpError(409, "Esiste già una versione più recente: il file n. {$later['number']}.", ['field' => 'replaces']);
        }
        [$folder, $kind, $version, $replacesId] = [$old['folder'], $old['kind'], (int) $old['version'] + 1, (int) $old['id']];
        $title = mb_substr(trim((string) ($meta['title'] ?? '')), 0, 160) ?: $old['title'];
        $forStaff = array_key_exists('for_staff', $meta) ? !empty($meta['for_staff']) : (bool) $old['for_staff'];
        $retain ??= $old['retain_until'];
    }
    $mime = bx_file_mime($fileName, $bytes);
    $number = bx_seq($shopId, 'FILE');
    $text = bx_file_text($fileName, $mime, $bytes);
    $id = (int) row(
        "INSERT INTO biz_files (shop_id, number, folder, kind, title, file_name, version, replaces_id, mime, size_bytes, sha256, storage_key,
                                search_text, for_staff, created_by, created_at, retain_until)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'db', to_tsvector('simple', ?), ?, ?, ?, ?) RETURNING id",
        [$shopId, $number, $folder, $kind, $title, $fileName, $version, $replacesId, $mime, strlen($bytes), hash('sha256', $bytes),
         $title . ' ' . $fileName . ' ' . $text, $forStaff ? 't' : 'f', $userId, time(), $retain],
    )['id'];
    $stmt = db()->prepare('INSERT INTO biz_file_blobs (file_id, shop_id, content) VALUES (?, ?, ?)');
    $stmt->bindValue(1, $id, PDO::PARAM_INT);
    $stmt->bindValue(2, $shopId);
    $stmt->bindValue(3, $bytes, PDO::PARAM_LOB);
    $stmt->execute();
    return row('SELECT * FROM biz_files WHERE id = ?', [$id]);
}

function bx_file_safe_name(string $name): string
{
    $name = trim(preg_replace('/[\x00-\x1f\/\\\\:*?"<>|]+/', '_', $name) ?? '');
    return mb_substr($name === '' ? 'file' : $name, 0, 120);
}

/** What the file is, from its first bytes and its name. Never served as a page: downloads are attachments. */
function bx_file_mime(string $name, string $bytes): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (str_starts_with($bytes, '%PDF')) {
        return 'application/pdf';
    }
    if (str_starts_with($bytes, "PK\x03\x04")) {
        return match ($ext) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'odt' => 'application/vnd.oasis.opendocument.text',
            default => 'application/zip',
        };
    }
    if (str_starts_with($bytes, "\x89PNG")) {
        return 'image/png';
    }
    if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
        return 'image/jpeg';
    }
    if (in_array($ext, ['csv', 'txt', 'md'], true) && mb_check_encoding($bytes, 'UTF-8')) {
        return $ext === 'csv' ? 'text/csv' : 'text/plain';
    }
    return 'application/octet-stream';
}

/** Words to search inside the file: plain text, CSV, and the text of a Word document. At most 100 KB of text. */
function bx_file_text(string $name, string $mime, string $bytes): string
{
    $text = '';
    if (str_starts_with($mime, 'text/')) {
        $text = $bytes;
    } elseif (str_contains($mime, 'wordprocessingml') && class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive();
        if ($zip->open($tmp) === true) {
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if (is_string($xml)) {
                $text = html_entity_decode(strip_tags(str_replace(['</w:p>', '</w:t>'], ["\n", ' '], $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }
        @unlink($tmp);
    }
    $text = mb_substr(preg_replace('/\s+/u', ' ', $text) ?? '', 0, 100_000);
    return mb_check_encoding($text, 'UTF-8') ? $text : '';
}

function bx_file_get(array $shop, int $number, bool $staffView = false): array
{
    $file = row('SELECT * FROM biz_files WHERE shop_id = ? AND number = ? AND deleted_at IS NULL', [$shop['id'], $number]);
    if ($file === null || ($staffView && !$file['for_staff'])) {
        throw new HttpError(404, 'File non trovato.');
    }
    return $file;
}

function bx_file_bytes(array $file): string
{
    $blob = row('SELECT content FROM biz_file_blobs WHERE file_id = ?', [$file['id']]);
    if ($blob === null) {
        throw new HttpError(404, 'Il contenuto del file non c’è.');
    }
    $content = $blob['content'];
    return is_resource($content) ? (string) stream_get_contents($content) : (string) $content;
}

function bx_file_out(array $f, ?int $members = null): array
{
    $acks = (int) row('SELECT COUNT(*) AS n FROM biz_file_acks WHERE file_id = ?', [$f['id']])['n'];
    $newer = row('SELECT number FROM biz_files WHERE replaces_id = ? AND deleted_at IS NULL', [$f['id']]);
    $older = $f['replaces_id'] ? row('SELECT number FROM biz_files WHERE id = ?', [$f['replaces_id']]) : null;
    return [
        'number' => (int) $f['number'], 'folder' => $f['folder'], 'folder_label' => BX_FILE_FOLDERS[$f['folder']] ?? $f['folder'],
        'kind' => $f['kind'], 'title' => $f['title'], 'file_name' => $f['file_name'], 'version' => (int) $f['version'],
        'replaces' => $older ? (int) $older['number'] : null, 'replaced_by' => $newer ? (int) $newer['number'] : null,
        'mime' => $f['mime'], 'size' => (int) $f['size_bytes'], 'sha256' => $f['sha256'], 'for_staff' => (bool) $f['for_staff'],
        'created_at' => (int) $f['created_at'], 'retain_until' => $f['retain_until'], 'acks' => $acks,
        'staff' => $members,
    ];
}

/** The archive, newest first: by folder, kind, words (title, name, content), only the latest versions if asked. */
function bx_files_list(array $shop, array $q, bool $staffView, ?string $userId = null): array
{
    $where = ['f.shop_id = ?', 'f.deleted_at IS NULL'];
    $args = [$shop['id']];
    if ($staffView) {
        $where[] = 'f.for_staff';
    }
    if (!empty($q['folder']) && isset(BX_FILE_FOLDERS[$q['folder']])) {
        $where[] = 'f.folder = ?';
        $args[] = $q['folder'];
    }
    if (!empty($q['kind'])) {
        $where[] = 'f.kind = ?';
        $args[] = (string) $q['kind'];
    }
    if (empty($q['all_versions'])) {
        $where[] = 'NOT EXISTS (SELECT 1 FROM biz_files n WHERE n.replaces_id = f.id AND n.deleted_at IS NULL)';
    }
    $text = trim((string) ($q['q'] ?? ''));
    if ($text !== '') {
        if (ctype_digit($text)) {
            $where[] = '(f.number = ? OR f.search_text @@ plainto_tsquery(\'simple\', ?))';
            array_push($args, (int) $text, $text);
        } else {
            $where[] = "(f.search_text @@ plainto_tsquery('simple', ?) OR f.title ILIKE ? OR f.file_name ILIKE ?)";
            array_push($args, $text, '%' . $text . '%', '%' . $text . '%');
        }
    }
    $staff = (int) row("SELECT COUNT(*) AS n FROM biz_members WHERE shop_id = ? AND role = 'staff'", [$shop['id']])['n'];
    $files = rows('SELECT f.* FROM biz_files f WHERE ' . implode(' AND ', $where) . ' ORDER BY f.created_at DESC, f.number DESC LIMIT 300', $args);
    $out = array_map(fn ($f) => bx_file_out($f, $f['for_staff'] ? $staff : null), $files);
    if ($userId !== null) {
        $mine = array_column(rows('SELECT f.number FROM biz_file_acks a JOIN biz_files f ON f.id = a.file_id WHERE a.user_id = ? AND f.shop_id = ?', [$userId, $shop['id']]), 'number');
        foreach ($out as &$f) {
            $f['acked'] = in_array($f['number'], array_map('intval', $mine), true);
        }
        unset($f);
    }
    return ['files' => $out, 'folders' => BX_FILE_FOLDERS];
}

/** Who confirmed reading a file meant for the staff, and who not yet. */
function bx_file_acks(array $shop, array $file): array
{
    $acked = [];
    foreach (rows('SELECT a.user_id, a.acked_at FROM biz_file_acks a WHERE a.file_id = ?', [$file['id']]) as $a) {
        $acked[$a['user_id']] = (int) $a['acked_at'];
    }
    $people = rows("SELECT m.user_id, u.email FROM biz_members m JOIN acct_users u ON u.id = m.user_id WHERE m.shop_id = ? AND m.role = 'staff' ORDER BY u.email", [$shop['id']]);
    return array_map(fn ($p) => ['email' => $p['email'], 'acked_at' => $acked[$p['user_id']] ?? null], $people);
}

function bx_file_ack(array $shop, array $user, int $number): array
{
    $file = bx_file_get($shop, $number, true);
    run('INSERT INTO biz_file_acks (file_id, shop_id, user_id, acked_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING', [$file['id'], $shop['id'], $user['id'], time()]);
    return bx_file_out($file) + ['acked' => true];
}

/** Out of the archive (the owner). Not before its keeping date; a backup can always go. */
function bx_file_delete(array $shop, int $number): void
{
    $file = bx_file_get($shop, $number);
    if ($file['retain_until'] !== null && $file['retain_until'] >= date('Y-m-d')) {
        throw new HttpError(409, "Questo file va conservato fino al {$file['retain_until']}.", ['field' => 'retain_until']);
    }
    run('UPDATE biz_files SET deleted_at = ? WHERE id = ?', [time(), $file['id']]);
    run('DELETE FROM biz_file_blobs WHERE file_id = ?', [$file['id']]);
}

// ---------------------------------------------------------------------------
// The ledger of product changes (what is not a move nor a price)
// ---------------------------------------------------------------------------

/** Records what changed between two versions of a product row. */
function bx_product_changes(string $shopId, array $before, array $after, ?string $userId, ?string $doc = null): void
{
    $now = time();
    foreach (BX_TRACKED_FIELDS as $field) {
        $old = $before[$field] ?? null;
        $new = $after[$field] ?? null;
        if ((string) $old !== (string) $new || ($old === null) !== ($new === null)) {
            run('INSERT INTO biz_product_changes (shop_id, product_id, field, old_value, new_value, user_id, doc, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$shopId, $after['id'], $field, $old, $new, $userId, $doc, $now]);
        }
    }
}

// ---------------------------------------------------------------------------
// Restore points and snapshots
// ---------------------------------------------------------------------------

function bx_restore_point_add(array $shop, array $user, array $body): array
{
    $label = business_text($body, 'label', 80);
    $id = (int) row('INSERT INTO biz_restore_points (shop_id, label, at, created_by) VALUES (?, ?, ?, ?) RETURNING id', [$shop['id'], $label, time(), $user['id']])['id'];
    return bx_restore_point_out(row('SELECT * FROM biz_restore_points WHERE id = ?', [$id]));
}

function bx_restore_point_out(array $p): array
{
    return ['id' => (int) $p['id'], 'label' => $p['label'], 'at' => (int) $p['at']];
}

/** The whole stock now: every product with its quantity, price, fields and lots. The oldest beyond BX_SNAPSHOTS_KEPT go. */
function bx_snapshot_take(string $shopId, string $reason, ?string $userId, ?string $importId = null): array
{
    return bx_tx(function () use ($shopId, $reason, $userId, $importId) {
        $now = time();
        $number = bx_seq($shopId, 'FOTO');
        $id = (int) row('INSERT INTO biz_snapshots (shop_id, number, reason, import_id, products, copies, value_cost, created_by, created_at)
                         VALUES (?, ?, ?, ?, 0, 0, 0, ?, ?) RETURNING id', [$shopId, $number, $reason, $importId, $userId, $now])['id'];
        run("INSERT INTO biz_snapshot_rows (snapshot_id, product_id, sku, qty, price_cents, fields, lots)
             SELECT ?, p.id, p.sku, p.qty_on_hand, p.price_cents,
                    jsonb_build_object('category', p.category, 'grader', p.grader, 'grade', p.grade, 'cert', p.cert, 'location', p.location),
                    COALESCE((SELECT jsonb_agg(jsonb_build_object('qty_left', l.qty_left, 'unit_cost_cents', l.unit_cost_cents, 'location', l.location, 'created_at', l.created_at) ORDER BY l.created_at, l.seq)
                              FROM biz_lots l WHERE l.product_id = p.id AND l.qty_left > 0), '[]'::jsonb)
             FROM biz_products p WHERE p.shop_id = ?", [$id, $shopId]);
        $tot = row('SELECT COUNT(*) AS products, COALESCE(SUM(qty), 0) AS copies FROM biz_snapshot_rows WHERE snapshot_id = ?', [$id]);
        $cost = row('SELECT COALESCE(SUM(qty_left * COALESCE(unit_cost_cents, 0)), 0) AS v FROM biz_lots WHERE shop_id = ? AND qty_left > 0', [$shopId]);
        run('UPDATE biz_snapshots SET products = ?, copies = ?, value_cost = ? WHERE id = ?', [(int) $tot['products'], (int) $tot['copies'], (int) $cost['v'], $id]);
        run('DELETE FROM biz_snapshots WHERE shop_id = ? AND id NOT IN (SELECT id FROM biz_snapshots WHERE shop_id = ? ORDER BY created_at DESC, id DESC LIMIT ?)',
            [$shopId, $shopId, BX_SNAPSHOTS_KEPT]);
        return bx_snapshot_out(row('SELECT * FROM biz_snapshots WHERE id = ?', [$id]));
    });
}

function bx_snapshot_out(array $s): array
{
    return ['number' => (int) $s['number'], 'reason' => $s['reason'], 'import_id' => $s['import_id'], 'products' => (int) $s['products'],
        'copies' => (int) $s['copies'], 'value_cost' => bx_eur((int) $s['value_cost']), 'at' => (int) $s['created_at']];
}

// ---------------------------------------------------------------------------
// Restores
// ---------------------------------------------------------------------------

/**
 * A restore's preview: what would change. Target, one of:
 *   at        a moment (unix time): every stock change after it is undone, except sales
 *   point     a restore point's id (its moment)
 *   snapshot  a snapshot's number: as `at` its moment, then aligned to what it recorded
 *   doc       "import:<id>", "acquisto:<id>" or "ripristino:<number>": that document only
 * The plan undoes moves one by one (in the lots they touched), sets back
 * prices and fields, and lists what was sold meanwhile and cannot come back.
 */
function bx_restore_preview(array $shop, array $user, array $target): array
{
    $shopId = $shop['id'];
    if (row("SELECT 1 AS x FROM biz_restores WHERE shop_id = ? AND status = 'in_corso'", [$shopId]) !== null) {
        throw new HttpError(409, 'C’è già un ripristino in corso: finiscilo prima.', ['field' => 'target']);
    }
    $snapshot = null;
    $doc = null;
    if (isset($target['snapshot'])) {
        $snapshot = row('SELECT * FROM biz_snapshots WHERE shop_id = ? AND number = ?', [$shopId, (int) $target['snapshot']])
            ?? throw new HttpError(404, 'Fotografia non trovata.', ['field' => 'snapshot']);
        $at = (int) $snapshot['created_at'];
        $label = "Fotografia n. {$snapshot['number']} del " . date('d/m/Y H:i', $at);
    } elseif (isset($target['point'])) {
        $point = row('SELECT * FROM biz_restore_points WHERE shop_id = ? AND id = ?', [$shopId, (int) $target['point']])
            ?? throw new HttpError(404, 'Punto di ripristino non trovato.', ['field' => 'point']);
        $at = (int) $point['at'];
        $label = '“' . $point['label'] . '” del ' . date('d/m/Y H:i', $at);
    } elseif (isset($target['at'])) {
        $at = is_numeric($target['at']) ? (int) $target['at'] : (int) strtotime((string) $target['at']);
        if ($at <= 0 || $at > time()) {
            throw new HttpError(422, 'Scegli un momento passato.', ['field' => 'at']);
        }
        $label = 'Magazzino del ' . date('d/m/Y H:i', $at);
    } elseif (isset($target['doc'])) {
        $doc = bx_restore_doc($shopId, (string) $target['doc']);
        $at = null;
        $label = $doc['label'];
    } else {
        throw new HttpError(422, 'Scegli a cosa tornare.', ['field' => 'target']);
    }

    // The moves to undo, newest first.
    if ($doc !== null) {
        $moves = rows('SELECT m.*, p.sku, p.name FROM biz_moves m JOIN biz_products p ON p.id = m.product_id
                       WHERE m.shop_id = ? AND m.doc_type = ? AND m.doc_id = ? ORDER BY m.created_at DESC, m.id DESC',
            [$shopId, $doc['type'], $doc['id']]);
    } else {
        $moves = rows('SELECT m.*, p.sku, p.name FROM biz_moves m JOIN biz_products p ON p.id = m.product_id
                       WHERE m.shop_id = ? AND m.created_at > ? AND m.kind <> ALL (CAST(? AS text[])) ORDER BY m.created_at DESC, m.id DESC',
            [$shopId, $at, '{' . implode(',', BX_SALE_KINDS) . '}']);
    }
    $lines = [];
    $byProduct = [];
    foreach ($moves as $mv) {
        if (in_array($mv['kind'], BX_SALE_KINDS, true)) {
            continue;  // never undone, also inside a document
        }
        $lines[] = ['move' => $mv['id'], 'product' => $mv['product_id'], 'sku' => $mv['sku'], 'name' => $mv['name'], 'qty' => -(int) $mv['qty'],
            'kind' => $mv['kind'], 'when' => (int) $mv['created_at'], 'idem' => $mv['idem']];
        $byProduct[$mv['product_id']] = ($byProduct[$mv['product_id']] ?? 0) - (int) $mv['qty'];
    }

    // Prices and fields as they were.
    $prices = [];
    $fields = [];
    if ($doc !== null && $doc['type'] === 'ripristino') {
        $undone = json_decode((string) $doc['row']['result'], true) ?: [];
        foreach ($undone['prices_before'] ?? [] as $pid => $cents) {
            $prices[$pid] = $cents;
        }
        foreach ($undone['fields_before'] ?? [] as $pid => $f) {
            $fields[$pid] = $f;
        }
    } elseif ($at !== null) {
        foreach (rows('SELECT DISTINCT ON (h.product_id) h.product_id,
                              (SELECT h2.price_cents FROM biz_price_history h2 WHERE h2.product_id = h.product_id AND h2.valid_from <= ? ORDER BY h2.valid_from DESC LIMIT 1) AS then_cents
                       FROM biz_price_history h JOIN biz_products p ON p.id = h.product_id
                       WHERE p.shop_id = ? AND h.valid_from > ?', [$at, $shopId, $at]) as $h) {
            if ($h['then_cents'] !== null) {
                $prices[$h['product_id']] = (int) $h['then_cents'];
            }
        }
        foreach (rows('SELECT DISTINCT ON (product_id, field) product_id, field, old_value FROM biz_product_changes
                       WHERE shop_id = ? AND at > ? ORDER BY product_id, field, at, id', [$shopId, $at]) as $c) {
            $fields[$c['product_id']][$c['field']] = $c['old_value'];
        }
    }
    $align = [];
    if ($snapshot !== null) {
        // What the snapshot recorded wins: prices, fields, and the quantity (plus what was sold since, which stays sold).
        $sold = [];
        foreach (rows('SELECT product_id, SUM(qty) AS q FROM biz_moves WHERE shop_id = ? AND created_at > ? AND kind = ANY (CAST(? AS text[])) GROUP BY product_id',
            [$shopId, $at, '{' . implode(',', BX_SALE_KINDS) . '}']) as $s) {
            $sold[$s['product_id']] = (int) $s['q'];
        }
        $now = [];
        foreach (rows('SELECT id, qty_on_hand FROM biz_products WHERE shop_id = ?', [$shopId]) as $p) {
            $now[$p['id']] = (int) $p['qty_on_hand'];
        }
        foreach (rows('SELECT r.*, p.name FROM biz_snapshot_rows r JOIN biz_products p ON p.id = r.product_id WHERE r.snapshot_id = ?', [$snapshot['id']]) as $r) {
            $pid = $r['product_id'];
            if ($r['price_cents'] !== null) {
                $prices[$pid] = (int) $r['price_cents'];
            }
            $fields[$pid] = json_decode($r['fields'], true);
            $expected = max(0, (int) $r['qty'] + ($sold[$pid] ?? 0));
            $predicted = ($now[$pid] ?? 0) + ($byProduct[$pid] ?? 0);
            if ($expected !== $predicted) {
                $align[] = ['product' => $pid, 'sku' => $r['sku'], 'name' => $r['name'], 'qty' => $expected - $predicted];
            }
        }
    }
    // Only what actually differs from now.
    $current = [];
    $ids = array_values(array_unique(array_merge(array_keys($prices), array_keys($fields))));
    foreach (array_chunk($ids, 2000) as $chunk) {
        foreach (rows('SELECT * FROM biz_products WHERE shop_id = ? AND id IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))', [$shopId, json_encode($chunk)]) as $p) {
            $current[$p['id']] = $p;
        }
    }
    $priceLines = [];
    foreach ($prices as $pid => $cents) {
        if (isset($current[$pid]) && (int) ($current[$pid]['price_cents'] ?? -1) !== $cents) {
            $priceLines[] = ['product' => $pid, 'sku' => $current[$pid]['sku'], 'name' => $current[$pid]['name'], 'from' => $current[$pid]['price_cents'] === null ? null : (int) $current[$pid]['price_cents'], 'to' => $cents];
        }
    }
    $fieldLines = [];
    foreach ($fields as $pid => $set) {
        if (!isset($current[$pid])) {
            continue;
        }
        $diff = [];
        foreach ($set as $field => $value) {
            if (in_array($field, BX_TRACKED_FIELDS, true) && (string) ($current[$pid][$field] ?? '') !== (string) ($value ?? '')) {
                $diff[$field] = $value;
            }
        }
        if ($diff) {
            $fieldLines[] = ['product' => $pid, 'sku' => $current[$pid]['sku'], 'name' => $current[$pid]['name'], 'set' => $diff];
        }
    }
    // Copies that can't be taken back: sold (or reserved) meanwhile.
    $short = bx_restore_shortfall($shopId, $lines);

    $plan = ['lines' => $lines, 'align' => $align, 'prices' => $priceLines, 'fields' => $fieldLines, 'short' => $short];
    $number = bx_seq($shopId, 'RIPRISTINO');
    $id = (int) row("INSERT INTO biz_restores (shop_id, number, target, label, plan, status, created_by, created_at)
                     VALUES (?, ?, ?, ?, ?, 'anteprima', ?, ?) RETURNING id",
        [$shopId, $number, json_encode($target), $label, json_encode($plan), $user['id'], time()])['id'];
    return bx_restore_out(row('SELECT * FROM biz_restores WHERE id = ?', [$id]), true);
}

/** The document a restore undoes: an import, a purchase, or an earlier restore. */
function bx_restore_doc(string $shopId, string $doc): array
{
    if (!preg_match('/^(import|acquisto|ripristino):([A-Za-z0-9-]{1,40})$/', $doc, $m)) {
        throw new HttpError(422, 'Documento non valido.', ['field' => 'doc']);
    }
    if ($m[1] === 'ripristino') {
        $r = row("SELECT * FROM biz_restores WHERE shop_id = ? AND number = ? AND status = 'fatto'", [$shopId, (int) $m[2]])
            ?? throw new HttpError(404, 'Ripristino non trovato o non ancora applicato.', ['field' => 'doc']);
        return ['type' => 'ripristino', 'id' => (string) $r['id'], 'label' => "Annulla il ripristino n. {$r['number']}", 'row' => $r];
    }
    $any = row('SELECT 1 AS x FROM biz_moves WHERE shop_id = ? AND doc_type = ? AND doc_id = ? LIMIT 1', [$shopId, $m[1], $m[2]]);
    if ($any === null) {
        throw new HttpError(404, 'Questo documento non ha movimenti di magazzino.', ['field' => 'doc']);
    }
    $label = $m[1] === 'import' ? 'Annulla l’import ' . (row('SELECT file_name FROM biz_imports WHERE id = ?', [$m[2]])['file_name'] ?? $m[2]) : 'Annulla l’acquisto ' . $m[2];
    return ['type' => $m[1], 'id' => $m[2], 'label' => $label, 'row' => null];
}

/**
 * The lots an incoming move put copies into, with how many of those copies
 * can still be taken out: lots it created, and lots it gave copies back to.
 *
 * @return list<array{id: string, can: int}>
 */
function bx_restore_lots_of_move(string $moveId): array
{
    $lots = [];
    foreach (rows('SELECT id, qty_left, qty_in FROM biz_lots WHERE move_id = ? AND qty_left > 0 ORDER BY created_at, seq', [$moveId]) as $l) {
        $lots[] = ['id' => $l['id'], 'can' => (int) $l['qty_left']];
    }
    foreach (rows('SELECT r.lot_id, r.qty, l.qty_left FROM biz_lot_returns r JOIN biz_lots l ON l.id = r.lot_id WHERE r.move_id = ? AND l.qty_left > 0', [$moveId]) as $r) {
        $lots[] = ['id' => $r['lot_id'], 'can' => min((int) $r['qty'], (int) $r['qty_left'])];
    }
    return $lots;
}

/** For each undone incoming move: the copies already gone from its lots (sold, given away) or reserved for an order. */
function bx_restore_shortfall(string $shopId, array $lines): array
{
    $short = [];
    $free = [];
    foreach ($lines as $l) {
        if ($l['qty'] >= 0) {
            continue;
        }
        $left = array_sum(array_column(bx_restore_lots_of_move($l['move']), 'can'));
        if (!isset($free[$l['product']])) {
            $p = row('SELECT qty_on_hand, qty_reserved FROM biz_products WHERE id = ?', [$l['product']]);
            $free[$l['product']] = max(0, (int) $p['qty_on_hand'] - (int) $p['qty_reserved']);
        }
        $can = min(-$l['qty'], $left, $free[$l['product']]);
        $free[$l['product']] -= $can;
        if ($can < -$l['qty']) {
            $short[] = ['sku' => $l['sku'], 'name' => $l['name'], 'copies' => -$l['qty'] - $can];
        }
    }
    return $short;
}

/** Applies the next block of a restore. Called again until `finished`. Each line is idempotent. */
function bx_restore_apply(array $shop, array $user, int $number): array
{
    $shopId = $shop['id'];
    $r = row('SELECT * FROM biz_restores WHERE shop_id = ? AND number = ?', [$shopId, $number]) ?? throw new HttpError(404, 'Ripristino non trovato.');
    if (!in_array($r['status'], ['anteprima', 'in_corso'], true)) {
        throw new HttpError(409, $r['status'] === 'fatto' ? 'Questo ripristino è già stato applicato.' : 'Questo ripristino è stato scartato.');
    }
    $other = row("SELECT number FROM biz_restores WHERE shop_id = ? AND status = 'in_corso' AND id <> ?", [$shopId, $r['id']]);
    if ($other !== null) {
        throw new HttpError(409, "C’è già il ripristino n. {$other['number']} in corso.");
    }
    run("UPDATE biz_restores SET status = 'in_corso' WHERE id = ?", [$r['id']]);
    $plan = json_decode($r['plan'], true);
    $result = json_decode($r['result'], true) ?: [];
    $result += ['copies_out' => 0, 'copies_in' => 0, 'already_gone' => [], 'prices_before' => [], 'fields_before' => []];
    $steps = array_merge(
        array_map(fn ($l) => ['line', $l], $plan['lines']),
        array_map(fn ($l) => ['align', $l], $plan['align']),
        array_map(fn ($l) => ['price', $l], $plan['prices']),
        array_map(fn ($l) => ['fields', $l], $plan['fields']),
    );
    $docNote = "Ripristino n. {$r['number']}";
    $common = ['doc_type' => 'ripristino', 'doc_id' => (string) $r['id'], 'user_id' => $user['id'], 'channel' => 'banco'];
    $start = (int) $r['applied'];
    $end = min(count($steps), $start + BX_RESTORE_CHUNK);
    for ($i = $start; $i < $end; $i++) {
        [$type, $l] = $steps[$i];
        if ($type === 'line' && $l['qty'] < 0) {  // copies that came in: out again, from the lots they came in with
            $want = -$l['qty'];
            $p = row('SELECT qty_on_hand, qty_reserved FROM biz_products WHERE id = ?', [$l['product']]);
            $free = max(0, (int) $p['qty_on_hand'] - (int) $p['qty_reserved']);
            foreach (bx_restore_lots_of_move($l['move']) as $lot) {
                $take = min($want, $lot['can'], $free);
                if ($take <= 0) {
                    break;
                }
                bx_move($shopId, $l['product'], 'rettifica', -$take, $common + ['lot_id' => $lot['id'], 'idem' => "restore:{$r['id']}:{$l['move']}:{$lot['id']}",
                    'note' => "$docNote: tolte le copie di un " . bx_restore_kind_word($l['kind'])]);
                $want -= $take;
                $free -= $take;
                $result['copies_out'] += $take;
            }
            if ($want > 0) {
                $result['already_gone'][] = ['sku' => $l['sku'], 'name' => $l['name'], 'copies' => $want];
            }
        } elseif ($type === 'line' && $l['qty'] > 0) {  // copies that went out (not sold): back into the lots they left
            bx_move($shopId, $l['product'], 'rettifica', $l['qty'], $common + ['restore_from' => $l['idem'], 'idem' => "restore:{$r['id']}:{$l['move']}",
                'note' => "$docNote: rimesse le copie di un " . bx_restore_kind_word($l['kind'])]);
            $result['copies_in'] += $l['qty'];
        } elseif ($type === 'align') {
            $qty = $l['qty'];
            if ($qty < 0) {
                $p = row('SELECT qty_on_hand, qty_reserved FROM biz_products WHERE id = ?', [$l['product']]);
                $qty = -min(-$qty, max(0, (int) $p['qty_on_hand'] - (int) $p['qty_reserved']));
            }
            if ($qty !== 0) {
                bx_move($shopId, $l['product'], 'rettifica', $qty, $common + ['idem' => "restore:{$r['id']}:align:{$l['product']}", 'note' => "$docNote: allineato alla fotografia"]);
                $result[$qty > 0 ? 'copies_in' : 'copies_out'] += abs($qty);
            }
        } elseif ($type === 'price') {
            $p = row('SELECT price_cents FROM biz_products WHERE id = ?', [$l['product']]);
            if ($p !== null && (int) ($p['price_cents'] ?? -1) !== (int) $l['to']) {
                $result['prices_before'][$l['product']] = $p['price_cents'] === null ? null : (int) $p['price_cents'];
                bx_set_price($shopId, $l['product'], (int) $l['to']);
            }
        } elseif ($type === 'fields') {
            $before = row('SELECT * FROM biz_products WHERE id = ? AND shop_id = ?', [$l['product'], $shopId]);
            if ($before !== null) {
                $result['fields_before'][$l['product']] = array_intersect_key($before, array_flip(array_keys($l['set'])));
                $sets = [];
                $args = [];
                foreach ($l['set'] as $field => $value) {
                    $sets[] = "$field = ?";
                    $args[] = $value;
                }
                run('UPDATE biz_products SET ' . implode(', ', $sets) . ', updated_at = ? WHERE id = ?', [...$args, time(), $l['product']]);
                bx_product_changes($shopId, $before, row('SELECT * FROM biz_products WHERE id = ?', [$l['product']]), $user['id'], "ripristino:{$r['number']}");
            }
        }
        run('UPDATE biz_restores SET applied = ?, result = ? WHERE id = ?', [$i + 1, json_encode($result), $r['id']]);
    }
    $finished = $end >= count($steps);
    if ($finished) {
        run("UPDATE biz_restores SET status = 'fatto', done_at = ?, applied = ?, result = ? WHERE id = ?", [time(), count($steps), json_encode($result), $r['id']]);
    }
    return bx_restore_out(row('SELECT * FROM biz_restores WHERE id = ?', [$r['id']]), true) + ['finished' => $finished];
}

function bx_restore_kind_word(string $kind): string
{
    return match ($kind) {
        'carico_acquisto' => 'acquisto', 'carico_iniziale' => 'import', 'scarico_omaggio' => 'omaggio', default => 'rettifica',
    };
}

function bx_restore_discard(array $shop, int $number): array
{
    $r = row('SELECT * FROM biz_restores WHERE shop_id = ? AND number = ?', [$shop['id'], $number]) ?? throw new HttpError(404, 'Ripristino non trovato.');
    if ($r['status'] !== 'anteprima') {
        throw new HttpError(409, 'Si scarta solo un’anteprima: un ripristino applicato si annulla con un nuovo ripristino.');
    }
    run("UPDATE biz_restores SET status = 'scartato' WHERE id = ?", [$r['id']]);
    return bx_restore_out(row('SELECT * FROM biz_restores WHERE id = ?', [$r['id']]));
}

/** A restore for the shop. With the plan: totals and the first lines of each part (the preview). */
function bx_restore_out(array $r, bool $withPlan = false): array
{
    $plan = json_decode($r['plan'], true);
    $result = json_decode($r['result'], true) ?: [];
    $steps = count($plan['lines']) + count($plan['align']) + count($plan['prices']) + count($plan['fields']);
    $products = count(array_unique(array_merge(array_column($plan['lines'], 'product'), array_column($plan['align'], 'product'),
        array_column($plan['prices'], 'product'), array_column($plan['fields'], 'product'))));
    $out = [
        'number' => (int) $r['number'], 'label' => $r['label'], 'status' => $r['status'], 'target' => json_decode($r['target'], true),
        'created_at' => (int) $r['created_at'], 'done_at' => $r['done_at'] === null ? null : (int) $r['done_at'],
        'steps' => $steps, 'applied' => (int) $r['applied'], 'products' => $products,
        'copies_out' => array_sum(array_map(fn ($l) => $l['qty'] < 0 ? -$l['qty'] : 0, [...$plan['lines'], ...$plan['align']])),
        'copies_in' => array_sum(array_map(fn ($l) => $l['qty'] > 0 ? $l['qty'] : 0, [...$plan['lines'], ...$plan['align']])),
        'prices' => count($plan['prices']), 'fields' => count($plan['fields']),
        'short' => array_slice($plan['short'], 0, 50), 'short_copies' => array_sum(array_column($plan['short'], 'copies')),
        'result' => ['copies_out' => $result['copies_out'] ?? 0, 'copies_in' => $result['copies_in'] ?? 0, 'already_gone' => array_slice($result['already_gone'] ?? [], 0, 50)],
    ];
    if ($withPlan) {
        $sample = [];
        foreach (array_slice($plan['lines'], 0, 40) as $l) {
            $sample[] = ['sku' => $l['sku'], 'name' => $l['name'], 'qty' => $l['qty'], 'what' => bx_restore_kind_word($l['kind']), 'when' => $l['when']];
        }
        foreach (array_slice($plan['align'], 0, 20) as $l) {
            $sample[] = ['sku' => $l['sku'], 'name' => $l['name'], 'qty' => $l['qty'], 'what' => 'allineamento', 'when' => null];
        }
        $out['sample'] = $sample;
        $out['price_sample'] = array_map(fn ($l) => ['sku' => $l['sku'], 'name' => $l['name'], 'from' => bx_eur($l['from']), 'to' => bx_eur($l['to'])], array_slice($plan['prices'], 0, 20));
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Backups (exports into the archive)
// ---------------------------------------------------------------------------

/** The backup plan: monthly for Pro shops, none for Free ones, unless the owner chose. */
function bx_backup_plan(array $shop): array
{
    $plan = row('SELECT * FROM biz_backup_plans WHERE shop_id = ?', [$shop['id']]);
    $every = $plan['every'] ?? (business_plan($shop) === 'pro' ? 'mese' : 'mai');
    if ($every !== 'mai' && business_plan($shop) !== 'pro') {
        $every = 'mai';  // automatic backups are a Pro feature; by hand, always
    }
    return ['every' => $every, 'keep_last' => (int) ($plan['keep_last'] ?? 12), 'last_run_at' => isset($plan['last_run_at']) ? (int) $plan['last_run_at'] : null,
        'last_error' => $plan['last_error'] ?? null, 'automatic' => business_plan($shop) === 'pro'];
}

function bx_backup_plan_save(array $shop, array $body): array
{
    $every = (string) ($body['every'] ?? '');
    if (!array_key_exists($every, BX_BACKUP_EVERY)) {
        throw new HttpError(422, 'Scegli: mai, ogni settimana o ogni mese.', ['field' => 'every']);
    }
    if ($every !== 'mai') {
        bx_require($shop, 'backup_automatico');
    }
    $keep = max(1, min(60, (int) ($body['keep_last'] ?? 12)));
    run('INSERT INTO biz_backup_plans (shop_id, every, keep_last) VALUES (?, ?, ?)
         ON CONFLICT (shop_id) DO UPDATE SET every = excluded.every, keep_last = excluded.keep_last', [$shop['id'], $every, $keep]);
    return bx_backup_plan($shop);
}

/**
 * The whole stock in a .zip, into the archive (folder backup): products.csv
 * (one row per lot, with its cost: the file the import loads back), lots,
 * moves, prices, and a note. Older backups beyond keep_last go.
 */
function bx_backup_export(array $shop, ?string $userId, string $why = 'manuale'): array
{
    $shopId = $shop['id'];
    $now = time();
    $csv = function (array $header, iterable $rows): string {
        $h = fopen('php://temp', 'w+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, $header, ';', '"', '');
        foreach ($rows as $r) {
            fputcsv($h, $r, ';', '"', '');
        }
        rewind($h);
        return (string) stream_get_contents($h);
    };
    $money = fn (?int $c) => $c === null ? '' : number_format($c / 100, 2, ',', '');
    $conditions = ['mint' => 'MT', 'near_mint' => 'NM', 'excellent' => 'EX', 'good' => 'GD', 'light_played' => 'LP', 'played' => 'PL', 'poor' => 'PO'];
    $productRows = [];
    $products = rows('SELECT * FROM biz_products WHERE shop_id = ? ORDER BY sku', [$shopId]);
    foreach ($products as $p) {
        $lots = rows('SELECT * FROM biz_lots WHERE product_id = ? AND qty_left > 0 ORDER BY created_at, seq', [$p['id']]);
        $base = [$p['sku'], $p['name'], $p['set_code'] ?? '', $p['number'] ?? '', $p['lang'] ?? '', $conditions[$p['card_condition']] ?? ($p['card_condition'] ?? ''),
            $p['variant'] ?? '', null, $money($p['price_cents'] === null ? null : (int) $p['price_cents']), null, $p['category'], $p['grader'] ?? '', $p['grade'] ?? '', $p['cert'] ?? '', null];
        $inLots = 0;
        foreach ($lots as $l) {
            $row = $base;
            [$row[7], $row[9], $row[14]] = [(int) $l['qty_left'], $l['unit_cost_cents'] === null ? '' : ((int) $l['unit_cost_cents'] === 0 ? 'Gratis' : $money((int) $l['unit_cost_cents'])), $l['location'] ?? ($p['location'] ?? '')];
            $productRows[] = $row;
            $inLots += (int) $l['qty_left'];
        }
        if ($inLots !== (int) $p['qty_on_hand'] || $lots === []) {  // copies without a lot (or none at all): one more row
            $row = $base;
            [$row[7], $row[9], $row[14]] = [max(0, (int) $p['qty_on_hand'] - $inLots), '', $p['location'] ?? ''];
            if ($row[7] > 0 || $lots === []) {
                $productRows[] = $row;
            }
        }
    }
    $files = [
        'prodotti.csv' => $csv(['Codice', 'Nome', 'Sigla', 'Numero', 'Lingua', 'Condizione', 'Variante', 'Quantità', 'Prezzo', 'Costo', 'Categoria',
            'Casa di grading', 'Voto', 'Certificato', 'Posizione'], $productRows),
        'lotti.csv' => $csv(['Codice', 'Entrate', 'Rimaste', 'Costo unitario', 'Provenienza', 'Documento', 'Posizione', 'Data'],
            array_map(fn ($l) => [$l['sku'], $l['qty_in'], $l['qty_left'], $money($l['unit_cost_cents'] === null ? null : (int) $l['unit_cost_cents']), $l['source'],
                trim(($l['doc_type'] ?? '') . ' ' . ($l['doc_id'] ?? '')), $l['location'] ?? '', date('Y-m-d H:i', (int) $l['created_at'])],
                rows('SELECT l.*, p.sku FROM biz_lots l JOIN biz_products p ON p.id = l.product_id WHERE l.shop_id = ? ORDER BY p.sku, l.created_at, l.seq', [$shopId]))),
        'movimenti.csv' => $csv(['Data', 'Codice', 'Tipo', 'Quantità', 'Costo unitario', 'Prezzo unitario', 'Documento', 'Canale', 'Nota'],
            array_map(fn ($m) => [date('Y-m-d H:i:s', (int) $m['created_at']), $m['sku'], $m['kind'], $m['qty'], $money($m['unit_cost_cents'] === null ? null : (int) $m['unit_cost_cents']),
                $money($m['unit_price_cents'] === null ? null : (int) $m['unit_price_cents']), trim(($m['doc_type'] ?? '') . ' ' . ($m['doc_id'] ?? '')), $m['channel'] ?? '', $m['note'] ?? ''],
                rows('SELECT m.*, p.sku FROM biz_moves m JOIN biz_products p ON p.id = m.product_id WHERE m.shop_id = ? ORDER BY m.created_at, m.id', [$shopId]))),
        'prezzi.csv' => $csv(['Codice', 'Prezzo', 'Dal'],
            array_map(fn ($h) => [$h['sku'], $money((int) $h['price_cents']), date('Y-m-d H:i', (int) $h['valid_from'])],
                rows('SELECT h.*, p.sku FROM biz_price_history h JOIN biz_products p ON p.id = h.product_id WHERE p.shop_id = ? ORDER BY p.sku, h.valid_from', [$shopId]))),
        'LEGGIMI.txt' => "Backup del magazzino di {$shop['name']}, fatto da Cardoscope il " . date('d/m/Y \a\l\l\e H:i', $now) . ".\r\n\r\n"
            . "prodotti.csv   ogni prodotto, una riga per lotto con il suo costo d'acquisto (si apre con Excel).\r\n"
            . "               Per tornare a queste quantità: Cardoscope Business > Inventario > Importa, carica questo file\r\n"
            . "               e scegli \"Porta le quantità a quelle del file\".\r\n"
            . "lotti.csv      tutti i lotti, anche quelli finiti.\r\n"
            . "movimenti.csv  ogni carico e scarico dall'inizio.\r\n"
            . "prezzi.csv     la storia dei prezzi.\r\n",
    ];
    $tmp = tempnam(sys_get_temp_dir(), 'bk');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);
    $copies = array_sum(array_map(fn ($p) => (int) $p['qty_on_hand'], $products));
    $file = bx_file_store($shopId, $userId, ['folder' => 'backup', 'kind' => 'backup_magazzino',
        'title' => 'Backup del magazzino ' . date('d/m/Y H:i', $now) . ($why === 'pianificato' ? ' (automatico)' : '') . " – " . count($products) . " prodotti, $copies copie",
        'file_name' => 'backup-magazzino-' . date('Y-m-d-His', $now) . '.zip'], $bytes);
    $plan = bx_backup_plan($shop);
    run('INSERT INTO biz_backup_plans (shop_id, every, keep_last, last_run_at, last_file_id, last_error) VALUES (?, ?, ?, ?, ?, NULL)
         ON CONFLICT (shop_id) DO UPDATE SET last_run_at = excluded.last_run_at, last_file_id = excluded.last_file_id, last_error = NULL',
        [$shopId, $plan['every'], $plan['keep_last'], $now, $file['id']]);
    // Only the last keep_last backups stay.
    foreach (rows("SELECT id FROM biz_files WHERE shop_id = ? AND kind = 'backup_magazzino' AND deleted_at IS NULL ORDER BY created_at DESC, id DESC OFFSET ?", [$shopId, $plan['keep_last']]) as $old) {
        run('UPDATE biz_files SET deleted_at = ? WHERE id = ?', [$now, $old['id']]);
        run('DELETE FROM biz_file_blobs WHERE file_id = ?', [$old['id']]);
    }
    return bx_file_out($file);
}

/** The worker: backups that are due (Pro shops with a plan). Returns how many it made. */
function bx_backups_due(int $max = 20): int
{
    $made = 0;
    foreach (rows("SELECT * FROM biz_shops WHERE plan = 'pro' AND (plan_until IS NULL OR plan_until > ?)", [time()]) as $shop) {
        if ($made >= $max) {
            break;
        }
        $plan = bx_backup_plan($shop);
        $days = BX_BACKUP_EVERY[$plan['every']] ?? null;
        if ($days === null || ($plan['last_run_at'] !== null && time() - $plan['last_run_at'] < $days * 86400)) {
            continue;
        }
        if (row('SELECT 1 AS x FROM biz_products WHERE shop_id = ? LIMIT 1', [$shop['id']]) === null) {
            continue;  // nothing to save yet
        }
        try {
            bx_backup_export($shop, null, 'pianificato');
            $made++;
        } catch (Throwable $e) {
            run('INSERT INTO biz_backup_plans (shop_id, every, last_error) VALUES (?, ?, ?) ON CONFLICT (shop_id) DO UPDATE SET last_error = excluded.last_error',
                [$shop['id'], $plan['every'], mb_substr($e->getMessage(), 0, 300)]);
        }
    }
    return $made;
}

/** Loads a backup's products.csv back as an import, set to "bring quantities to the file's". */
function bx_backup_to_import(array $shop, array $user, int $number): array
{
    bx_require($shop, 'import_inventario');
    $file = bx_file_get($shop, $number);
    if ($file['kind'] !== 'backup_magazzino') {
        throw new HttpError(422, 'Questo file non è un backup del magazzino.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'bk');
    file_put_contents($tmp, bx_file_bytes($file));
    $zip = new ZipArchive();
    $csv = $zip->open($tmp) === true ? $zip->getFromName('prodotti.csv') : false;
    if ($zip->status !== ZipArchive::ER_OK || $csv === false) {
        @unlink($tmp);
        throw new HttpError(422, 'Nel backup manca prodotti.csv.');
    }
    $zip->close();
    @unlink($tmp);
    $imp = bx_import_create($shop, $user, ['file_name' => "prodotti.csv (backup n. {$file['number']})", 'text' => $csv]);
    return bx_import_update($shop, $imp['id'], ['options' => ['mode' => 'allinea']]);
}

// ---------------------------------------------------------------------------
// The ledger check: the sum of the moves is the stock
// ---------------------------------------------------------------------------

/** Products whose stock differs from the sum of their moves (the ledger would restore them wrong). */
function bx_stock_check(string $shopId): array
{
    $bad = rows('SELECT p.sku, p.name, p.qty_on_hand, COALESCE(m.total, 0) AS moves
                 FROM biz_products p LEFT JOIN (SELECT product_id, SUM(qty) AS total FROM biz_moves WHERE shop_id = ? GROUP BY product_id) m ON m.product_id = p.id
                 WHERE p.shop_id = ? AND p.qty_on_hand <> COALESCE(m.total, 0) ORDER BY p.sku LIMIT 100', [$shopId, $shopId]);
    return ['ok' => $bad === [], 'checked_at' => time(),
        'differences' => array_map(fn ($b) => ['sku' => $b['sku'], 'name' => $b['name'], 'stock' => (int) $b['qty_on_hand'], 'moves' => (int) $b['moves']], $bad)];
}

// ---------------------------------------------------------------------------
// Routes: /business/files, /business/restore…, /business/backups (biz/routes.php)
// ---------------------------------------------------------------------------

function bx_archive_route(string $method, string $p): bool
{
    $m = [];
    $is = function (string $verb, string $pattern) use ($method, $p, &$m): bool {
        return $method === $verb && (bool) preg_match("~^$pattern$~", $p, $m);
    };
    $n = '([0-9]{1,9})';

    // The archive: the owner sees and manages all; the staff the files meant for them (and confirms reading).
    if ($is('GET', '/files')) {
        [$user, $shop, $role] = business_member();
        json_answer(200, bx_files_list($shop, $_GET, $role !== 'owner', $user['id']));
    }
    if ($is('POST', '/files')) {
        [$user, $shop] = business_member(true);
        $body = json_body();
        $bytes = base64_decode((string) ($body['content'] ?? ''), true);
        if ($bytes === false) {
            throw new HttpError(422, 'Il file non è arrivato intero: riprova.', ['field' => 'file']);
        }
        json_answer(201, bx_file_out(bx_file_store($shop['id'], $user['id'], $body, $bytes)));
    }
    if ($is('GET', "/files/$n")) {
        [, $shop, $role] = business_member();
        $file = bx_file_get($shop, (int) $m[1], $role !== 'owner');
        $versions = [];
        for ($f = $file; $f !== null; $f = $f['replaces_id'] ? row('SELECT * FROM biz_files WHERE id = ?', [$f['replaces_id']]) : null) {
            $versions[] = ['number' => (int) $f['number'], 'version' => (int) $f['version'], 'created_at' => (int) $f['created_at'], 'deleted' => $f['deleted_at'] !== null];
        }
        json_answer(200, bx_file_out($file) + ['versions' => $versions, 'readers' => $role === 'owner' && $file['for_staff'] ? bx_file_acks($shop, $file) : null]);
    }
    if ($is('GET', "/files/$n/download")) {
        [, $shop, $role] = business_member();
        $file = bx_file_get($shop, (int) $m[1], $role !== 'owner');
        $bytes = bx_file_bytes($file);
        header('Content-Type: ' . $file['mime']);
        header("Content-Disposition: attachment; filename=\"" . preg_replace('/[^A-Za-z0-9._-]+/', '_', $file['file_name']) . "\"; filename*=UTF-8''" . rawurlencode($file['file_name']));
        header('Content-Length: ' . strlen($bytes));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: no-store');
        header('X-File-Sha256: ' . $file['sha256']);
        echo $bytes;
        exit;
    }
    if ($is('POST', "/files/$n/ack")) {
        [$user, $shop] = business_member();
        json_answer(200, bx_file_ack($shop, $user, (int) $m[1]));
    }
    if ($is('DELETE', "/files/$n")) {
        [, $shop] = business_member(true);
        bx_file_delete($shop, (int) $m[1]);
        json_answer(204);
    }

    // Backup and restore: the owner only.
    if (!preg_match('~^/(restore|restores|restore-points|snapshots|backups|backup-plan)(/|$)~', $p)) {
        return false;
    }
    [$user, $shop] = business_member(true);
    if ($is('GET', '/restore')) {  // everything the page shows
        json_answer(200, [
            'points' => array_map('bx_restore_point_out', rows('SELECT * FROM biz_restore_points WHERE shop_id = ? ORDER BY at DESC LIMIT 50', [$shop['id']])),
            'snapshots' => array_map('bx_snapshot_out', rows('SELECT * FROM biz_snapshots WHERE shop_id = ? ORDER BY created_at DESC', [$shop['id']])),
            'restores' => array_map('bx_restore_out', rows("SELECT * FROM biz_restores WHERE shop_id = ? AND status <> 'scartato' ORDER BY created_at DESC LIMIT 20", [$shop['id']])),
            'backups' => bx_files_list($shop, ['kind' => 'backup_magazzino'], false)['files'],
            'plan' => bx_backup_plan($shop),
            'documents' => array_merge(
                array_map(fn ($i) => ['doc' => "import:{$i['id']}", 'label' => 'Import ' . $i['file_name'], 'at' => (int) $i['created_at']],
                    rows("SELECT id, file_name, created_at FROM biz_imports WHERE shop_id = ? AND status = 'importato' ORDER BY created_at DESC LIMIT 15", [$shop['id']])),
                array_map(fn ($d) => ['doc' => "acquisto:{$d['doc_id']}", 'label' => 'Acquisto ' . $d['doc_id'], 'at' => (int) $d['at']],
                    rows("SELECT doc_id, MAX(created_at) AS at FROM biz_moves WHERE shop_id = ? AND doc_type = 'acquisto' GROUP BY doc_id ORDER BY MAX(created_at) DESC LIMIT 15", [$shop['id']])),
            ),
            'check' => bx_stock_check($shop['id']),
            'import' => in_array('import_inventario', bx_plan_features(business_plan($shop)), true),
        ]);
    }
    if ($is('POST', '/restore-points')) {
        json_answer(201, bx_restore_point_add($shop, $user, json_body()));
    }
    if ($is('DELETE', '/restore-points/([0-9]{1,18})')) {
        run('DELETE FROM biz_restore_points WHERE shop_id = ? AND id = ?', [$shop['id'], (int) $m[1]]);
        json_answer(204);
    }
    if ($is('POST', '/snapshots')) {
        json_answer(201, bx_snapshot_take($shop['id'], 'manuale', $user['id']));
    }
    if ($is('POST', '/restores')) {
        json_answer(201, bx_restore_preview($shop, $user, json_body()));
    }
    if ($is('GET', "/restores/$n")) {
        $r = row('SELECT * FROM biz_restores WHERE shop_id = ? AND number = ?', [$shop['id'], (int) $m[1]]) ?? throw new HttpError(404, 'Ripristino non trovato.');
        json_answer(200, bx_restore_out($r, true));
    }
    if ($is('POST', "/restores/$n/apply")) {
        bx_answer(200, bx_restore_apply($shop, $user, (int) $m[1]), $shop['id']);
    }
    if ($is('POST', "/restores/$n/discard")) {
        json_answer(200, bx_restore_discard($shop, (int) $m[1]));
    }
    if ($is('POST', '/backups')) {
        json_answer(201, bx_backup_export($shop, $user['id']));
    }
    if ($is('POST', "/backups/$n/import")) {
        json_answer(201, bx_backup_to_import($shop, $user, (int) $m[1]));
    }
    if ($is('PUT', '/backup-plan')) {
        json_answer(200, bx_backup_plan_save($shop, json_body()));
    }
    return false;
}
