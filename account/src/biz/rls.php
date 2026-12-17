<?php
// Cardoscope Business: each shop sees only its own rows, enforced by
// PostgreSQL itself (row-level security), not only by the WHERE clauses of
// the code. A second lock: a query that forgets "WHERE shop_id = ?" still
// cannot read or write another shop's rows.
//
// How: once a request has found the shop of the signed-in member
// (business_member), the connection switches to the role cardoscope_shop and
// records the shop in the setting app.shop_id. For that role every biz_ table
// has a policy: rows with shop_id = app.shop_id, or (tables without shop_id)
// rows whose parent row is visible (an order line through its order, a lot use
// through its lot...). Reading and writing alike: a row for another shop is
// neither returned nor accepted.
//
// The personal area has a role of its own (areas.php, AREA_ROLE_PERSONAL),
// set up here too, so that the two can never reach each other's tables.
//
// Everything else keeps the owner role and is not restricted: migrations, the
// worker, the command-line tools, the public hooks (tracking, eBay), sign-in,
// creating a shop and accepting an invite. The catalogue and the account
// tables have no policies: they are shared, or checked by user in the code.
declare(strict_types=1);

const BX_RLS_ROLE = 'cardoscope_shop';

/** Tables without shop_id: the parent table and column that give them a shop. */
const BX_RLS_CHILDREN = [
    'biz_channel_jobs' => ['biz_channels', 'channel_id'],
    'biz_ct_listings' => ['biz_channels', 'channel_id'],
    'biz_dispute_notes' => ['biz_disputes', 'dispute_id'],
    'biz_import_moves' => ['biz_imports', 'import_id'],
    'biz_items' => ['biz_sessions', 'session_id'],
    'biz_lot_uses' => ['biz_lots', 'lot_id'],
    'biz_order_lines' => ['biz_orders', 'order_id'],
    'biz_price_history' => ['biz_products', 'product_id'],
    'biz_refunds' => ['biz_orders', 'order_id'],
    'biz_snapshot_rows' => ['biz_snapshots', 'snapshot_id'],
    'biz_social_metrics' => ['biz_social_posts', 'post_id'],
    'biz_team_target_bonuses' => ['biz_team_targets', 'target_id'],
    'biz_tracking_events' => ['biz_orders', 'order_id'],
];

/**
 * Creates the role, gives it the rights it needs and puts a policy on every
 * biz_ table. Runs at every start, after all tables exist; safe to repeat.
 * Without the right to create roles it leaves things as they are (and the
 * shop requests run without the second lock, as before).
 */
function bx_rls_migrate(PDO $db): void
{
    $roles = [BX_RLS_ROLE, AREA_ROLE_PERSONAL];
    try {
        foreach ($roles as $role) {
            $db->exec("DO \$\$ BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '$role') THEN
                    CREATE ROLE $role NOLOGIN NOSUPERUSER NOBYPASSRLS NOINHERIT;
                END IF;
            END \$\$");
            $db->exec("GRANT $role TO CURRENT_USER");
        }
    } catch (Throwable $e) {
        error_log('[cardoscope] row-level security not set up: ' . $e->getMessage());
        return;
    }
    bx_rls_grants($db);
    foreach (bx_rls_tables($db) as $table => $rule) {
        $db->exec("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
        $db->exec("DROP POLICY IF EXISTS shop_rows ON $table");
        $db->exec('CREATE POLICY shop_rows ON ' . $table . ' FOR ALL TO ' . BX_RLS_ROLE . " USING ($rule) WITH CHECK ($rule)");
    }
    // The personal area: in the collection, the scan counts, the profile, the photo and the wishlist, only the person's own rows.
    $me = "user_id = current_setting('app.user_id', true)";
    foreach (BX_RLS_PERSONAL_OWN as $table) {
        $db->exec("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
        $db->exec("DROP POLICY IF EXISTS own_rows ON $table");
        $db->exec("CREATE POLICY own_rows ON $table FOR ALL TO " . AREA_ROLE_PERSONAL . " USING ($me) WITH CHECK ($me)");
    }
}

/** Personal tables where the personal area sees only the signed-in person's row. */
const BX_RLS_PERSONAL_OWN = ['acct_collections', 'acct_scan_counts', 'acct_profiles', 'acct_avatars', 'acct_wishlist'];
/** Personal tables the personal area writes (listings: everyone's to read, the code checks the seller). */
const BX_RLS_PERSONAL_TABLES = ['acct_collections', 'acct_scan_counts', 'acct_profiles', 'acct_avatars', 'acct_wishlist', 'acct_listings', 'acct_listing_reports', 'acct_reports'];

/**
 * What each role may touch, table by table, rebuilt at every start:
 *   cardoscope_shop      the shop tables (biz_), the card catalogue to read,
 *                        people's e-mail addresses (acct_users) to read. No
 *                        personal table: a Lavoro request cannot see a
 *                        collection, a scan count or a listing.
 *   cardoscope_personal  the personal tables above, the catalogue and
 *                        acct_users to read. No shop table at all.
 * Sign-in data (sessions, codes) belongs to neither.
 */
function bx_rls_grants(PDO $db): void
{
    $shop = BX_RLS_ROLE;
    $personal = AREA_ROLE_PERSONAL;
    foreach ([$shop, $personal] as $role) {
        $db->exec("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM $role");
        $db->exec("ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM $role");
        $db->exec("GRANT USAGE ON SCHEMA public TO $role");
        $db->exec("GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO $role");
    }
    $tables = $db->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        if (str_starts_with($table, 'biz_')) {
            $db->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON $table TO $shop");
        } elseif (in_array($table, BX_RLS_PERSONAL_TABLES, true)) {
            $db->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON $table TO $personal");
        } elseif ($table === 'acct_users') {
            $db->exec("GRANT SELECT ON $table TO $shop, $personal");
        } elseif (!str_starts_with($table, 'acct_')) {
            $db->exec("GRANT SELECT ON $table TO $shop, $personal");  // the card catalogue and prices
        }
    }
}

/**
 * The policy of each biz_ table: by its own shop_id, by its id (the shops),
 * or through its parent. A biz_ table that fits none is reported: it must be
 * given a rule before it can hold a shop's data.
 */
function bx_rls_tables(PDO $db): array
{
    $shop = "current_setting('app.shop_id', true)";
    $columns = [];
    foreach ($db->query("SELECT table_name, column_name FROM information_schema.columns
                         WHERE table_schema = 'public' AND table_name LIKE 'biz\\_%'")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $columns[$c['table_name']][] = $c['column_name'];
    }
    $rules = [];
    foreach ($columns as $table => $cols) {
        if ($table === 'biz_shops') {
            $rules[$table] = "id = $shop";
        } elseif (in_array('shop_id', $cols, true)) {
            $rules[$table] = "shop_id = $shop";
        } elseif (isset(BX_RLS_CHILDREN[$table])) {
            [$parent, $column] = BX_RLS_CHILDREN[$table];
            $rules[$table] = "EXISTS (SELECT 1 FROM $parent p WHERE p.id = $table.$column)";
        } else {
            error_log("[cardoscope] row-level security: no rule for $table");
        }
    }
    ksort($rules);
    return $rules;
}

/**
 * From here on this request works as the shop: the connection takes the
 * restricted role and the shop's id. Called by business_member(). If the role
 * is missing (a database where it could not be created) the request goes on
 * without the second lock and the reason is logged once.
 */
function bx_rls_enter_shop(string $shopId): void
{
    if (($GLOBALS['bx_rls_shop'] ?? null) === $shopId || getenv('BUSINESS_RLS') === '0') {
        return;
    }
    try {
        $db = db();
        $db->prepare("SELECT set_config('app.shop_id', ?, false)")->execute([$shopId]);
        $db->exec('SET ROLE ' . BX_RLS_ROLE);
        $GLOBALS['bx_rls_shop'] = $shopId;
    } catch (Throwable $e) {
        static $logged = false;
        if (!$logged) {
            error_log('[cardoscope] row-level security not active: ' . $e->getMessage());
            $logged = true;
        }
    }
}

/** Back to the owner role (tests, and tools that serve several shops in one process). */
function bx_rls_leave(): void
{
    db()->exec('RESET ROLE');
    db()->exec("SELECT set_config('app.shop_id', '', false)");
    $GLOBALS['bx_rls_shop'] = null;
}
