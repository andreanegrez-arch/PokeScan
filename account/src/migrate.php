<?php
// Creates the account tables if they are missing. Run at every container start.
// Times are Unix seconds; the SQL also runs on SQLite (tests).
declare(strict_types=1);

require __DIR__ . '/lib.php';

$attempts = 0;
while (true) {
    try {
        $db = db();
        break;
    } catch (PDOException $e) {
        if (++$attempts >= 30) {
            fwrite(STDERR, "Database not reachable: {$e->getMessage()}\n");
            exit(1);
        }
        sleep(2);
    }
}

$db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS acct_users (
    id          TEXT PRIMARY KEY,
    email       TEXT NOT NULL UNIQUE,
    lang        TEXT NOT NULL DEFAULT 'it',
    created_at  BIGINT NOT NULL
)
SQL);
// Sign-in codes e-mailed to the user (the earlier links table is gone).
$db->exec('DROP TABLE IF EXISTS acct_login_tokens');
$db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS acct_login_codes (
    id          TEXT PRIMARY KEY,
    email       TEXT NOT NULL,
    code_hash   TEXT NOT NULL,
    lang        TEXT NOT NULL,
    ip          TEXT NOT NULL,
    created_at  BIGINT NOT NULL,
    expires_at  BIGINT NOT NULL,
    attempts    INTEGER NOT NULL DEFAULT 0,
    used_at     BIGINT
)
SQL);
$db->exec('CREATE INDEX IF NOT EXISTS acct_login_codes_email ON acct_login_codes (email, created_at)');
$db->exec('CREATE INDEX IF NOT EXISTS acct_login_codes_ip ON acct_login_codes (ip, created_at)');
$db->exec('CREATE INDEX IF NOT EXISTS acct_login_codes_expires ON acct_login_codes (expires_at)');
$db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS acct_sessions (
    token_hash  TEXT PRIMARY KEY,
    user_id     TEXT NOT NULL REFERENCES acct_users (id) ON DELETE CASCADE,
    created_at  BIGINT NOT NULL,
    expires_at  BIGINT NOT NULL
)
SQL);
$db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS acct_collections (
    user_id     TEXT PRIMARY KEY REFERENCES acct_users (id) ON DELETE CASCADE,
    items       TEXT NOT NULL,
    updated_at  BIGINT NOT NULL
)
SQL);

$db->exec('CREATE INDEX IF NOT EXISTS acct_sessions_expires ON acct_sessions (expires_at)');

echo "Account tables ready.\n";
