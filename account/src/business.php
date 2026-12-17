<?php
// Cardoscope Business: shops (comic shops, big collectors) with staff,
// shared scanning sessions, exports for Cardmarket and CardTrader, plans.
//
//   GET    /business/me                         the user's shop, role, plan and limits
//   POST   /business/shops        {name}        creates a shop; the user is its owner
//   PATCH  /business/shops        {name, vat}   (owner)
//   GET    /business/members                    staff of the shop
//   POST   /business/invites      {email}       e-mails a 6-digit invite code (owner)
//   POST   /business/invites/accept {code}      joins the shop as staff
//   DELETE /business/members/{user_id}          (owner) removes a member
//   POST   /business/leave                      (staff) leaves the shop
//   GET    /business/sessions                   scanning sessions of the shop
//   POST   /business/sessions     {name, game}  opens a session
//   GET    /business/sessions/{id}              a session and its cards
//   POST   /business/sessions/{id}/items {items: [...]}  adds scanned cards
//   POST   /business/sessions/{id}/close | reopen
//   DELETE /business/sessions/{id}              (owner)
//   PATCH  /business/items/{id}   {quantity, condition, price, variant, lang}
//   DELETE /business/items/{id}
//   GET    /business/sessions/{id}/export?format=csv|cardmarket|cardtrader
//   POST   /business/sessions/{id}/fill-prices {rule}  proposed price on lines without one
//   PUT    /business/price-rule   {rule}        trend | low | none, for new cards (owner)
//   POST   /business/subscription/webhook       RevenueCat (stores) and, later, Stripe
//   ...and stock, sales, orders, channels, gestionale, social, Help: see biz/routes.php
//
// A user belongs to at most one shop. Everything a member does is on the
// shop's data; only the owner manages members, the shop and deletions.
declare(strict_types=1);

// Stock, sales, orders, channels, the management database, social studio, Help.
require __DIR__ . '/biz/routes.php';
// Personale and Lavoro: the area chosen at sign-in, checked at every request.
require __DIR__ . '/areas.php';
require __DIR__ . '/profile.php';

const BIZ_INVITE_HOURS = 72;
const BIZ_INVITE_ATTEMPTS = 5;
const BIZ_ITEMS_PER_REQUEST = 200;
const BIZ_GAMES = ['pokemon', 'magic', 'yugioh', 'onepiece', 'dragonball'];
const BIZ_LANGS = ['it', 'en', 'de', 'fr', 'es', 'pt', 'ja', 'ko', 'zh'];
const BIZ_CONDITIONS = ['mint', 'near_mint', 'excellent', 'good', 'light_played', 'played', 'poor'];
/** Which market price becomes the proposed price of a new line: Cardmarket trend, Cardmarket low, or none. */
const BIZ_PRICE_RULES = ['trend', 'low', 'none'];

/**
 * The latest Cardmarket price guide row of a card (alias c), from the
 * Pokémon table or the other games' table. A product the guide no longer
 * lists has no market price. {v} is the SQL expression of the line's variant:
 * reverse and foil read the *_holo columns; normal falls back to them when
 * the guide has only those (a card printed only as holo).
 */
const BIZ_MARKET_JOIN = <<<SQL
    LEFT JOIN LATERAL (
        SELECT p.trend, p.low, p.trend_holo, p.low_holo, p.listed FROM cardmarket_prices p
        WHERE c.game = 'pokemon' AND p.id_product = c.cardmarket_id
        ORDER BY p.snapshot_date DESC LIMIT 1
    ) pk ON true
    LEFT JOIN LATERAL (
        SELECT p.trend, p.low, p.trend_holo, p.low_holo, p.listed FROM game_prices p
        WHERE c.game <> 'pokemon' AND p.game = c.game AND p.id_product = c.cardmarket_id
        ORDER BY p.snapshot_date DESC LIMIT 1
    ) gp ON true
    SQL;

function business_market_columns(string $variant): string
{
    $pick = fn (string $col) => "CASE WHEN COALESCE(pk.listed, gp.listed) THEN round(100 * (CASE WHEN $variant IN ('reverse', 'foil')
        THEN COALESCE(pk.{$col}_holo, gp.{$col}_holo)
        ELSE COALESCE(pk.$col, gp.$col, pk.{$col}_holo, gp.{$col}_holo) END))::int END";
    return $pick('trend') . ' AS market_trend_cents, ' . $pick('low') . ' AS market_low_cents';
}

/** Trend and low of one card and variant in cents, null when the guide has none. */
function business_market_price(string $cardId, string $variant): array
{
    $found = row(
        'SELECT ' . business_market_columns('x.v') . ' FROM (SELECT CAST(? AS TEXT) AS v) x CROSS JOIN cards c '
            . BIZ_MARKET_JOIN . ' WHERE c.card_id = ?',
        [$variant, $cardId],
    );
    return [
        'trend' => isset($found['market_trend_cents']) ? (int) $found['market_trend_cents'] : null,
        'low' => isset($found['market_low_cents']) ? (int) $found['market_low_cents'] : null,
    ];
}

/** The proposed price in cents for a rule, or null. */
function business_proposed_price(array $market, string $rule): ?int
{
    return match ($rule) {
        'trend' => $market['trend'],
        'low' => $market['low'],
        default => null,
    };
}

function business_price_rule(array $shop): string
{
    $rule = bx_setting($shop['id'], 'price_rule', 'trend');
    return in_array($rule, BIZ_PRICE_RULES, true) ? $rule : 'trend';
}

/** Day of the latest saved price guide (Pokémon), shown as "prices of". */
function business_prices_date(): ?string
{
    $found = row('SELECT max(snapshot_date)::text AS day FROM price_guide_runs');
    return $found['day'] ?? null;
}

/**
 * Plans and their limits, in one place. null = no limit. The scan limit of
 * the free plan is still to be decided (Andrea): until then it is null.
 * Prices live in the stores (App Store, Google Play) and in Stripe, not here.
 *
 * @return array<string, array<string, mixed>>
 */
function business_plans(): array
{
    return [
        'free' => [
            'members' => 1,             // the owner only
            'open_sessions' => 1,
            'items_per_session' => 300,
            'scans_per_month' => null,  // to be decided
            'exports' => ['csv'],
        ],
        'pro' => [
            'members' => (int) env('BUSINESS_PRO_MEMBERS', '5'),
            'open_sessions' => null,
            'items_per_session' => 5000,
            'scans_per_month' => null,
            'exports' => ['csv', 'cardmarket', 'cardtrader'],
        ],
    ];
}

function business_migrate(PDO $db): void
{
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_shops (
        id          TEXT PRIMARY KEY,
        name        TEXT NOT NULL,
        vat         TEXT,
        plan        TEXT NOT NULL DEFAULT 'free',
        plan_until  BIGINT,
        plan_source TEXT,
        created_at  BIGINT NOT NULL
    )
    SQL);
    // Which version of the Business terms (with the data processing agreement) the owner accepted, when, and who.
    $db->exec('ALTER TABLE biz_shops ADD COLUMN IF NOT EXISTS terms_version TEXT');
    $db->exec('ALTER TABLE biz_shops ADD COLUMN IF NOT EXISTS terms_accepted_at BIGINT');
    $db->exec('ALTER TABLE biz_shops ADD COLUMN IF NOT EXISTS terms_accepted_by TEXT');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_members (
        shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        user_id     TEXT NOT NULL UNIQUE REFERENCES acct_users (id) ON DELETE CASCADE,
        role        TEXT NOT NULL,
        created_at  BIGINT NOT NULL,
        PRIMARY KEY (shop_id, user_id)
    )
    SQL);
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_invites (
        id          TEXT PRIMARY KEY,
        shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        email       TEXT NOT NULL,
        code_hash   TEXT NOT NULL,
        attempts    INTEGER NOT NULL DEFAULT 0,
        created_at  BIGINT NOT NULL,
        expires_at  BIGINT NOT NULL,
        used_at     BIGINT
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_invites_email ON biz_invites (email, expires_at)');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_sessions (
        id          TEXT PRIMARY KEY,
        shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
        name        TEXT NOT NULL,
        game        TEXT NOT NULL,
        created_by  TEXT,
        created_at  BIGINT NOT NULL,
        closed_at   BIGINT
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_sessions_shop ON biz_sessions (shop_id, created_at)');
    $db->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS biz_items (
        id          TEXT PRIMARY KEY,
        session_id  TEXT NOT NULL REFERENCES biz_sessions (id) ON DELETE CASCADE,
        card_id     TEXT NOT NULL,
        variant     TEXT NOT NULL DEFAULT 'normal',
        lang        TEXT NOT NULL DEFAULT 'it',
        card_condition TEXT,
        quantity    INTEGER NOT NULL DEFAULT 1,
        price_cents INTEGER,
        scanned_by  TEXT,
        created_at  BIGINT NOT NULL
    )
    SQL);
    $db->exec('CREATE INDEX IF NOT EXISTS biz_items_session ON biz_items (session_id, created_at)');
    bx_ops_migrate($db);
}

/** The shop the user belongs to, or null. */
function business_membership(array $user): ?array
{
    $found = row('SELECT s.* FROM biz_members m JOIN biz_shops s ON s.id = m.shop_id WHERE m.user_id = ?', [$user['id']]);
    return $found ?: null;
}

/** The signed-in user's membership: [user, shop, role], or a 403 if none. */
function business_member(bool $ownerOnly = false): array
{
    $user = current_user();
    $found = row(
        'SELECT s.*, m.role FROM biz_members m JOIN biz_shops s ON s.id = m.shop_id WHERE m.user_id = ?',
        [$user['id']],
    );
    if ($found === null) {
        throw new HttpError(403, 'Not a member of a shop.', ['field' => 'shop']);
    }
    if ($ownerOnly && $found['role'] !== 'owner') {
        throw new HttpError(403, 'Only the shop owner can do this.');
    }
    area_require($user, AREA_WORK);  // the shop only in the Lavoro area (areas.php)
    bx_rls_enter_shop($found['id']);  // from here on PostgreSQL itself keeps this request inside the shop (biz/rls.php)
    $role = $found['role'];
    unset($found['role']);
    return [$user, $found, $role];
}

/** The shop's plan now: a paid plan past its end date is free again. */
function business_plan(array $shop): string
{
    $plan = $shop['plan'] ?? 'free';
    if ($plan !== 'free' && $shop['plan_until'] !== null && (int) $shop['plan_until'] < time()) {
        return 'free';
    }
    return isset(business_plans()[$plan]) ? $plan : 'free';
}

function business_limits(array $shop): array
{
    return business_plans()[business_plan($shop)];
}

/**
 * The version of the Business terms in force, with the data processing
 * agreement (frontend/src/legal.ts, "Cardoscope Business"). A new version
 * asks every owner to accept again.
 */
const BUSINESS_TERMS_VERSION = '2026-12-16';

/** The owner accepts the Business terms in force, data processing agreement included. */
function business_accept_terms(): never
{
    [$user, $shop] = business_member(true);
    if ((json_body()['version'] ?? '') !== BUSINESS_TERMS_VERSION) {
        throw new HttpError(409, 'I termini sono cambiati: ricarica la pagina e leggili di nuovo.', ['field' => 'version']);
    }
    run('UPDATE biz_shops SET terms_version = ?, terms_accepted_at = ?, terms_accepted_by = ? WHERE id = ?', [BUSINESS_TERMS_VERSION, time(), $user['id'], $shop['id']]);
    json_answer(200, business_shop_out(row('SELECT * FROM biz_shops WHERE id = ?', [$shop['id']]), 'owner'));
}

function business_shop_out(array $shop, string $role): array
{
    $plan = business_plan($shop);
    return [
        'terms' => ['version' => BUSINESS_TERMS_VERSION, 'accepted' => ($shop['terms_version'] ?? null) === BUSINESS_TERMS_VERSION,
            'accepted_at' => isset($shop['terms_accepted_at']) ? (int) $shop['terms_accepted_at'] : null,
            // The onerous clauses, approved with a code by e-mail (biz/terms.php).
            'clauses' => bx_clauses(), 'clauses_signed' => bx_clauses_signed($shop),
            'clauses_signed_at' => isset($shop['clauses_signed_at']) && bx_clauses_signed($shop) ? (int) $shop['clauses_signed_at'] : null],
        'id' => $shop['id'],
        'name' => $shop['name'],
        'vat' => $shop['vat'],
        'role' => $role,
        'plan' => $plan,
        'plan_until' => $plan === 'free' ? null : ($shop['plan_until'] === null ? null : (int) $shop['plan_until']),
        'limits' => business_plans()[$plan],
        'members' => (int) row('SELECT COUNT(*) AS n FROM biz_members WHERE shop_id = ?', [$shop['id']])['n'],
    ];
}

function business_text(array $body, string $key, int $max, bool $required = true): ?string
{
    $value = trim((string) ($body[$key] ?? ''));
    if ($value === '') {
        if ($required) {
            throw new HttpError(422, "$key is required.", ['field' => $key]);
        }
        return null;
    }
    if (mb_strlen($value) > $max) {
        throw new HttpError(422, "$key is too long.", ['field' => $key]);
    }
    return $value;
}

// ---------------------------------------------------------------------------
// Shop and members
// ---------------------------------------------------------------------------

function business_me(): never
{
    $user = current_user();
    $found = row(
        'SELECT s.*, m.role FROM biz_members m JOIN biz_shops s ON s.id = m.shop_id WHERE m.user_id = ?',
        [$user['id']],
    );
    if ($found === null) {
        json_answer(200, ['shop' => null, 'plans' => business_plans()]);
    }
    $role = $found['role'];
    unset($found['role']);
    json_answer(200, ['shop' => business_shop_out($found, $role), 'plans' => business_plans()]);
}

function business_create_shop(): never
{
    $user = current_user();
    $body = json_body();
    $name = business_text($body, 'name', 80);
    if (($body['accept_terms'] ?? null) !== BUSINESS_TERMS_VERSION) {
        throw new HttpError(422, 'Per aprire il negozio accetta i termini di Cardoscope Business e l’accordo sul trattamento dei dati.', ['field' => 'accept_terms']);
    }
    if (row('SELECT 1 AS x FROM biz_members WHERE user_id = ?', [$user['id']]) !== null) {
        throw new HttpError(409, 'Already a member of a shop.', ['field' => 'shop']);
    }
    $id = bin2hex(random_bytes(12));
    $now = time();
    $db = db();
    $db->beginTransaction();
    run('INSERT INTO biz_shops (id, name, plan, created_at, terms_version, terms_accepted_at, terms_accepted_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $name, 'free', $now, BUSINESS_TERMS_VERSION, $now, $user['id']]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$id, $user['id'], 'owner', $now]);
    area_join_work($user);
    $db->commit();
    json_answer(201, business_shop_out(row('SELECT * FROM biz_shops WHERE id = ?', [$id]), 'owner'));
}

function business_update_shop(): never
{
    [, $shop, $role] = business_member(true);
    $body = json_body();
    $name = array_key_exists('name', $body) ? business_text($body, 'name', 80) : $shop['name'];
    $vat = array_key_exists('vat', $body) ? business_text($body, 'vat', 30, false) : $shop['vat'];
    run('UPDATE biz_shops SET name = ?, vat = ? WHERE id = ?', [$name, $vat, $shop['id']]);
    json_answer(200, business_shop_out(row('SELECT * FROM biz_shops WHERE id = ?', [$shop['id']]), $role));
}

function business_members(): never
{
    [, $shop] = business_member();
    $statement = db()->prepare(
        'SELECT u.id, u.email, m.role, m.created_at FROM biz_members m JOIN acct_users u ON u.id = m.user_id
         WHERE m.shop_id = ? ORDER BY m.role DESC, m.created_at'
    );
    $statement->execute([$shop['id']]);
    $members = array_map(fn ($r) => ['user_id' => $r['id'], 'email' => $r['email'], 'role' => $r['role'],
                                     'since' => (int) $r['created_at']], $statement->fetchAll());
    $pending = db()->prepare('SELECT email, expires_at FROM biz_invites WHERE shop_id = ? AND used_at IS NULL AND expires_at > ?');
    $pending->execute([$shop['id'], time()]);
    json_answer(200, ['members' => $members, 'invites' => array_map(
        fn ($r) => ['email' => $r['email'], 'expires_at' => (int) $r['expires_at']], $pending->fetchAll())]);
}

function business_invite(): never
{
    [$user, $shop] = business_member(true);
    $body = json_body();
    $email = normal_email($body['email'] ?? '');
    $limits = business_limits($shop);
    $members = (int) row('SELECT COUNT(*) AS n FROM biz_members WHERE shop_id = ?', [$shop['id']])['n'];
    if ($limits['members'] !== null && $members >= $limits['members']) {
        throw new HttpError(402, 'Your plan does not allow more members.', ['field' => 'plan']);
    }
    $now = time();
    $sentToday = (int) row('SELECT COUNT(*) AS n FROM biz_invites WHERE shop_id = ? AND created_at > ?', [$shop['id'], $now - 86400])['n'];
    if ($sentToday >= 20) {
        throw new HttpError(429, 'Too many invites today.');
    }
    run('UPDATE biz_invites SET used_at = ? WHERE shop_id = ? AND email = ? AND used_at IS NULL', [$now, $shop['id'], $email]);
    $id = bin2hex(random_bytes(16));
    $code = new_code();
    run(
        'INSERT INTO biz_invites (id, shop_id, email, code_hash, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $email, code_hash($id, $code), $now, $now + BIZ_INVITE_HOURS * 3600],
    );
    $lang = ($body['lang'] ?? 'it') === 'en' ? 'en' : 'it';
    $message = business_invite_message($shop['name'], $user['email'], $code, $lang);
    // From the support address, so an answer reaches Cardoscope and not a noreply.
    send_email($email, $message['subject'], $message['text'], $message['html'], null,
        ['email' => support_email(), 'name' => 'Cardoscope Business']);
    json_answer(204);
}

/** The page that opens the invite with its code filled in. */
function business_invite_link(string $code): string
{
    return site_url() . '/business?invito=' . rawurlencode($code);
}

/**
 * The invite e-mail: subject, text and HTML, with the link that opens the
 * invite and the code to type if the link can't be used.
 *
 * @return array{subject: string, text: string, html: string}
 */
function business_invite_message(string $shopName, string $ownerEmail, string $code, string $lang): array
{
    $hours = BIZ_INVITE_HOURS;
    $link = business_invite_link($code);
    $support = support_email();
    $en = $lang === 'en';
    $subject = $en ? "Invitation to $shopName on Cardoscope Business" : "Invito a $shopName su Cardoscope Business";
    $lines = $en ? [
        'hello' => 'Hi!',
        'invites' => "$ownerEmail invites you to join \"$shopName\" on Cardoscope Business.",
        'open' => 'Open the invite (sign in with this e-mail address if asked):',
        'button' => 'Accept the invite',
        'code' => "Or type this invite code in the Business section of the app:",
        'valid' => "The invite is valid for $hours hours.",
        'help' => "Questions about the shop? Write to $ownerEmail. Trouble with the app? Write to: $support",
    ] : [
        'hello' => 'Ciao!',
        'invites' => "$ownerEmail ti invita a far parte di \"$shopName\" su Cardoscope Business.",
        'open' => "Apri l'invito (se te lo chiede, accedi con questo indirizzo email):",
        'button' => "Accetta l'invito",
        'code' => "Oppure scrivi questo codice d'invito nella sezione Business dell'app:",
        'valid' => "L'invito vale $hours ore.",
        'help' => "Domande sul negozio? Scrivi a $ownerEmail. Problemi con l'app? Scrivi a: $support",
    ];
    $text = "{$lines['hello']}\n\n{$lines['invites']}\n\n{$lines['open']}\n$link\n\n{$lines['code']}\n\n$code\n\n{$lines['valid']}\n\n{$lines['help']}";
    $e = fn (string $value): string => htmlspecialchars($value, ENT_QUOTES);
    $html = "<p>{$e($lines['hello'])}</p><p>{$e($lines['invites'])}</p><p>{$e($lines['open'])}</p>"
        . '<p><a href="' . $e($link) . '" style="display:inline-block;padding:12px 20px;background:#2b59c3;color:#ffffff;'
        . 'border-radius:8px;text-decoration:none;font-weight:600">' . $e($lines['button']) . '</a></p>'
        . "<p>{$e($lines['code'])}</p><p style=\"font-size:24px;font-weight:700;letter-spacing:4px\">{$e($code)}</p>"
        . "<p>{$e($lines['valid'])}</p><p style=\"color:#555555\">{$e($lines['help'])}</p>";
    return ['subject' => $subject, 'text' => $text, 'html' => $html];
}

/**
 * A shop by its id or by its owner's e-mail address (for bin/shop-plan.php).
 */
function business_find_shop(string $who): ?array
{
    $who = trim($who);
    if (str_contains($who, '@')) {
        return row(
            "SELECT s.* FROM biz_shops s JOIN biz_members m ON m.shop_id = s.id AND m.role = 'owner'"
            . ' JOIN acct_users u ON u.id = m.user_id WHERE lower(u.email) = lower(?)',
            [$who],
        );
    }
    return row('SELECT * FROM biz_shops WHERE id = ?', [$who]);
}

/**
 * Sets a shop's plan by hand (bin/shop-plan.php): 'pro' until a time (null:
 * no end) or back to 'free'. Members already in stay; the plan's limit only
 * stops new invites.
 */
function business_set_plan(array $shop, string $plan, ?int $until): array
{
    if (!isset(business_plans()[$plan])) {
        throw new InvalidArgumentException("Unknown plan $plan: " . implode(', ', array_keys(business_plans())));
    }
    if ($until !== null && $until <= time()) {
        throw new InvalidArgumentException('The end date is already past.');
    }
    run(
        'UPDATE biz_shops SET plan = ?, plan_until = ?, plan_source = ? WHERE id = ?',
        [$plan, $plan === 'free' ? null : $until, $plan === 'free' ? null : 'manual', $shop['id']],
    );
    return row('SELECT * FROM biz_shops WHERE id = ?', [$shop['id']]);
}

/**
 * Every shop, for bin/shop-plan.php: plan, end, owner, members.
 *
 * @return list<array<string, mixed>>
 */
function business_shops_overview(): array
{
    return rows(
        "SELECT s.id, s.name, s.plan, s.plan_until, s.plan_source, u.email AS owner,"
        . ' (SELECT COUNT(*) FROM biz_members x WHERE x.shop_id = s.id) AS members'
        . " FROM biz_shops s LEFT JOIN biz_members m ON m.shop_id = s.id AND m.role = 'owner'"
        . ' LEFT JOIN acct_users u ON u.id = m.user_id ORDER BY s.created_at',
    );
}

function business_accept_invite(): never
{
    $user = current_user();
    $code = preg_replace('/\D/', '', (string) (json_body()['code'] ?? ''));
    if (row('SELECT 1 AS x FROM biz_members WHERE user_id = ?', [$user['id']]) !== null) {
        throw new HttpError(409, 'Already a member of a shop.', ['field' => 'shop']);
    }
    $invite = row(
        'SELECT * FROM biz_invites WHERE email = ? AND used_at IS NULL AND expires_at > ? ORDER BY created_at DESC LIMIT 1',
        [$user['email'], time()],
    );
    if ($invite === null) {
        throw new HttpError(404, 'No invite for this e-mail address.', ['field' => 'code']);
    }
    if ((int) $invite['attempts'] >= BIZ_INVITE_ATTEMPTS || !hash_equals($invite['code_hash'], code_hash($invite['id'], $code))) {
        run('UPDATE biz_invites SET attempts = attempts + 1 WHERE id = ?', [$invite['id']]);
        throw new HttpError(422, 'Wrong code.', ['field' => 'code']);
    }
    $shop = row('SELECT * FROM biz_shops WHERE id = ?', [$invite['shop_id']]);
    $limits = business_limits($shop);
    $members = (int) row('SELECT COUNT(*) AS n FROM biz_members WHERE shop_id = ?', [$shop['id']])['n'];
    if ($limits['members'] !== null && $members >= $limits['members']) {
        throw new HttpError(402, "The shop's plan does not allow more members.", ['field' => 'plan']);
    }
    $now = time();
    $db = db();
    $db->beginTransaction();
    run('UPDATE biz_invites SET used_at = ? WHERE id = ?', [$now, $invite['id']]);
    run('INSERT INTO biz_members (shop_id, user_id, role, created_at) VALUES (?, ?, ?, ?)', [$shop['id'], $user['id'], 'staff', $now]);
    area_join_work($user);
    $db->commit();
    json_answer(200, business_shop_out($shop, 'staff'));
}

function business_remove_member(string $userId): never
{
    [$user, $shop] = business_member(true);
    if ($userId === $user['id']) {
        throw new HttpError(422, 'The owner cannot remove themselves.');
    }
    $member = row("SELECT u.email FROM biz_members m JOIN acct_users u ON u.id = m.user_id WHERE m.shop_id = ? AND m.user_id = ? AND m.role = 'staff'", [$shop['id'], $userId])
        ?? throw new HttpError(404, 'Member not found.');
    bx_tx(function () use ($shop, $userId, $member) {
        bx_team_person_leaves($shop, $userId, $member['email']);  // summary to the archive, Team data deleted (biz/retention.php)
        run("DELETE FROM biz_members WHERE shop_id = ? AND user_id = ? AND role = 'staff'", [$shop['id'], $userId]);
    });
    json_answer(204);
}

function business_leave(): never
{
    [$user, $shop, $role] = business_member();
    if ($role === 'owner') {
        throw new HttpError(422, 'The owner cannot leave the shop: delete the account or the shop instead.');
    }
    bx_tx(function () use ($user, $shop) {
        bx_team_person_leaves($shop, $user['id'], $user['email']);
        run('DELETE FROM biz_members WHERE user_id = ?', [$user['id']]);
    });
    json_answer(204);
}

/**
 * Called by delete_account(): an owner's shop goes with everything in it;
 * a member just leaves, and the cards they scanned stay with the shop.
 */
function business_delete_user(string $userId, string $email): void
{
    $owned = row("SELECT shop_id FROM biz_members WHERE user_id = ? AND role = 'owner'", [$userId]);
    if ($owned !== null) {
        $shopId = $owned['shop_id'];
        run('DELETE FROM biz_items WHERE session_id IN (SELECT id FROM biz_sessions WHERE shop_id = ?)', [$shopId]);
        run('DELETE FROM biz_sessions WHERE shop_id = ?', [$shopId]);
        run('DELETE FROM biz_invites WHERE shop_id = ?', [$shopId]);
        run('DELETE FROM biz_members WHERE shop_id = ?', [$shopId]);
        run('DELETE FROM biz_shops WHERE id = ?', [$shopId]);
    }
    foreach (rows("SELECT s.* FROM biz_members m JOIN biz_shops s ON s.id = m.shop_id WHERE m.user_id = ? AND m.role = 'staff'", [$userId]) as $staffOf) {
        bx_team_person_leaves($staffOf, $userId, $email);  // the shop keeps the summary for the last payslip
    }
    run('DELETE FROM biz_members WHERE user_id = ?', [$userId]);
    run('UPDATE biz_items SET scanned_by = NULL WHERE scanned_by = ?', [$userId]);
    run('UPDATE biz_sessions SET created_by = NULL WHERE created_by = ?', [$userId]);
    run('DELETE FROM biz_invites WHERE email = ?', [$email]);
}

// ---------------------------------------------------------------------------
// Scanning sessions and their cards
// ---------------------------------------------------------------------------

function business_session(array $shop, string $id): array
{
    $session = row('SELECT * FROM biz_sessions WHERE id = ? AND shop_id = ?', [$id, $shop['id']]);
    if ($session === null) {
        throw new HttpError(404, 'Session not found.');
    }
    return $session;
}

function business_session_out(array $session): array
{
    $stats = row('SELECT COUNT(*) AS lines, COALESCE(SUM(quantity), 0) AS cards FROM biz_items WHERE session_id = ?', [$session['id']]);
    return [
        'id' => $session['id'],
        'name' => $session['name'],
        'game' => $session['game'],
        'created_at' => (int) $session['created_at'],
        'closed_at' => $session['closed_at'] === null ? null : (int) $session['closed_at'],
        'lines' => (int) $stats['lines'],
        'cards' => (int) $stats['cards'],
    ];
}

function business_item_out(array $item): array
{
    return [
        'id' => $item['id'],
        'card_id' => $item['card_id'],
        'variant' => $item['variant'],
        'lang' => $item['lang'],
        'condition' => $item['card_condition'],
        'quantity' => (int) $item['quantity'],
        'price' => $item['price_cents'] === null ? null : ((int) $item['price_cents']) / 100,
        'trend' => isset($item['market_trend_cents']) ? bx_eur((int) $item['market_trend_cents']) : null,
        'low' => isset($item['market_low_cents']) ? bx_eur((int) $item['market_low_cents']) : null,
        'created_at' => (int) $item['created_at'],
        'name' => $item['name'] ?? null,
        'set_name' => $item['set_name'] ?? null,
        'number' => $item['local_number'] ?? null,
        'set_code' => $item['set_code'] ?? null,
    ];
}

function business_sessions(): never
{
    [, $shop] = business_member();
    $statement = db()->prepare('SELECT * FROM biz_sessions WHERE shop_id = ? ORDER BY closed_at IS NOT NULL, created_at DESC LIMIT 200');
    $statement->execute([$shop['id']]);
    json_answer(200, ['sessions' => array_map('business_session_out', $statement->fetchAll())]);
}

function business_open_session(): never
{
    [$user, $shop] = business_member();
    $body = json_body();
    $name = business_text($body, 'name', 80);
    $game = (string) ($body['game'] ?? 'pokemon');
    if (!in_array($game, BIZ_GAMES, true)) {
        throw new HttpError(422, 'Unknown game.', ['field' => 'game']);
    }
    $limits = business_limits($shop);
    $open = (int) row('SELECT COUNT(*) AS n FROM biz_sessions WHERE shop_id = ? AND closed_at IS NULL', [$shop['id']])['n'];
    if ($limits['open_sessions'] !== null && $open >= $limits['open_sessions']) {
        throw new HttpError(402, 'Your plan allows fewer open sessions: close one first.', ['field' => 'plan']);
    }
    $id = bin2hex(random_bytes(12));
    run('INSERT INTO biz_sessions (id, shop_id, name, game, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $name, $game, $user['id'], time()]);
    json_answer(201, business_session_out(row('SELECT * FROM biz_sessions WHERE id = ?', [$id])));
}

function business_get_session(string $id): never
{
    [, $shop] = business_member();
    $session = business_session($shop, $id);
    $items = array_reverse(business_export_rows($id));  // newest first, with the catalog's names and prices
    json_answer(200, business_session_out($session) + [
        'items' => array_map('business_item_out', $items),
        'price_rule' => business_price_rule($shop),
        'prices_date' => business_prices_date(),
    ]);
}

/** Validates one card line of a request; returns its column values. */
function business_item_values(array $item, bool $partial = false): array
{
    $values = [];
    if (!$partial || array_key_exists('card_id', $item)) {
        $cardId = trim((string) ($item['card_id'] ?? ''));
        if ($cardId === '' || strlen($cardId) > 80) {
            throw new HttpError(422, 'card_id is required.', ['field' => 'card_id']);
        }
        $values['card_id'] = $cardId;
    }
    if (!$partial || array_key_exists('quantity', $item)) {
        $quantity = (int) ($item['quantity'] ?? 1);
        if ($quantity < 1 || $quantity > 9999) {
            throw new HttpError(422, 'Quantity must be between 1 and 9999.', ['field' => 'quantity']);
        }
        $values['quantity'] = $quantity;
    }
    if (!$partial || array_key_exists('variant', $item)) {
        $variant = (string) ($item['variant'] ?? 'normal');
        if (!in_array($variant, ['normal', 'reverse', 'foil'], true)) {
            throw new HttpError(422, 'Unknown variant.', ['field' => 'variant']);
        }
        $values['variant'] = $variant;
    }
    if (!$partial || array_key_exists('lang', $item)) {
        $lang = (string) ($item['lang'] ?? 'it');
        if (!in_array($lang, BIZ_LANGS, true)) {
            throw new HttpError(422, 'Unknown language.', ['field' => 'lang']);
        }
        $values['lang'] = $lang;
    }
    if (!$partial || array_key_exists('condition', $item)) {
        $condition = $item['condition'] ?? null;
        if ($condition !== null && !in_array($condition, BIZ_CONDITIONS, true)) {
            throw new HttpError(422, 'Unknown condition.', ['field' => 'condition']);
        }
        $values['card_condition'] = $condition;
    }
    if (!$partial || array_key_exists('price', $item)) {
        $price = $item['price'] ?? null;
        if ($price !== null && (!is_numeric($price) || $price < 0 || $price > 100000)) {
            throw new HttpError(422, 'Price must be between 0 and 100,000 €.', ['field' => 'price']);
        }
        $values['price_cents'] = $price === null ? null : (int) round(((float) $price) * 100);
    }
    return $values;
}

function business_add_items(string $id): never
{
    [$user, $shop] = business_member();
    $session = business_session($shop, $id);
    if ($session['closed_at'] !== null) {
        throw new HttpError(409, 'The session is closed.');
    }
    $items = json_body()['items'] ?? null;
    if (!is_array($items) || $items === [] || count($items) > BIZ_ITEMS_PER_REQUEST) {
        throw new HttpError(422, 'Send 1 to ' . BIZ_ITEMS_PER_REQUEST . ' items.', ['field' => 'items']);
    }
    $rows = array_map(fn ($item) => business_item_values(is_array($item) ? $item : []), $items);
    $limit = business_limits($shop)['items_per_session'];
    $count = (int) row('SELECT COUNT(*) AS n FROM biz_items WHERE session_id = ?', [$id])['n'];
    if ($limit !== null && $count + count($rows) > $limit) {
        throw new HttpError(402, 'Your plan allows fewer cards per session.', ['field' => 'plan']);
    }
    $rule = business_price_rule($shop);
    foreach ($rows as $i => $values) {
        if ($values['price_cents'] === null && $rule !== 'none') {
            $rows[$i]['price_cents'] = business_proposed_price(business_market_price($values['card_id'], $values['variant']), $rule);
        }
    }
    $now = time();
    $db = db();
    $db->beginTransaction();
    $added = [];
    foreach ($rows as $values) {
        $itemId = bin2hex(random_bytes(12));
        run(
            'INSERT INTO biz_items (id, session_id, card_id, variant, lang, card_condition, quantity, price_cents, scanned_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$itemId, $id, $values['card_id'], $values['variant'], $values['lang'], $values['card_condition'],
             $values['quantity'], $values['price_cents'], $user['id'], $now],
        );
        $added[] = $itemId;
    }
    $db->commit();
    json_answer(201, ['added' => $added, 'session' => business_session_out($session)]);
}

function business_item(array $shop, string $itemId): array
{
    $item = row(
        'SELECT i.*, s.closed_at FROM biz_items i JOIN biz_sessions s ON s.id = i.session_id WHERE i.id = ? AND s.shop_id = ?',
        [$itemId, $shop['id']],
    );
    if ($item === null) {
        throw new HttpError(404, 'Card not found.');
    }
    if ($item['closed_at'] !== null) {
        throw new HttpError(409, 'The session is closed.');
    }
    return $item;
}

function business_update_item(string $itemId): never
{
    [, $shop] = business_member();
    business_item($shop, $itemId);
    $values = business_item_values(json_body(), true);
    unset($values['card_id']);
    if ($values !== []) {
        $set = implode(', ', array_map(fn ($c) => "$c = ?", array_keys($values)));
        run("UPDATE biz_items SET $set WHERE id = ?", [...array_values($values), $itemId]);
    }
    json_answer(200, business_item_out(row('SELECT * FROM biz_items WHERE id = ?', [$itemId])));
}

function business_delete_item(string $itemId): never
{
    [, $shop] = business_member();
    business_item($shop, $itemId);
    run('DELETE FROM biz_items WHERE id = ?', [$itemId]);
    json_answer(204);
}

function business_change_session(string $id, string $action): never
{
    [, $shop, $role] = business_member();
    business_session($shop, $id);
    if ($action === 'delete') {
        if ($role !== 'owner') {
            throw new HttpError(403, 'Only the shop owner can do this.');
        }
        run('DELETE FROM biz_items WHERE session_id = ?', [$id]);
        run('DELETE FROM biz_sessions WHERE id = ?', [$id]);
        json_answer(204);
    }
    if ($action === 'reopen') {
        $limits = business_limits($shop);
        $open = (int) row('SELECT COUNT(*) AS n FROM biz_sessions WHERE shop_id = ? AND closed_at IS NULL', [$shop['id']])['n'];
        if ($limits['open_sessions'] !== null && $open >= $limits['open_sessions']) {
            throw new HttpError(402, 'Your plan allows fewer open sessions: close one first.', ['field' => 'plan']);
        }
    }
    run('UPDATE biz_sessions SET closed_at = ? WHERE id = ?', [$action === 'close' ? time() : null, $id]);
    json_answer(200, business_session_out(row('SELECT * FROM biz_sessions WHERE id = ?', [$id])));
}

// ---------------------------------------------------------------------------
// Exports
// ---------------------------------------------------------------------------

/**
 * Cardmarket's condition codes, language names and CardTrader's condition
 * names. The column layouts below follow the two sites' stock import pages:
 * check them with a test upload before telling shops they work.
 */
const CARDMARKET_CONDITIONS = ['mint' => 'MT', 'near_mint' => 'NM', 'excellent' => 'EX', 'good' => 'GD',
    'light_played' => 'LP', 'played' => 'PL', 'poor' => 'PO'];
const CARDTRADER_CONDITIONS = ['mint' => 'Mint', 'near_mint' => 'Near Mint', 'excellent' => 'Slightly Played',
    'good' => 'Moderately Played', 'light_played' => 'Moderately Played', 'played' => 'Played', 'poor' => 'Poor'];
const LANG_NAMES = ['it' => 'Italian', 'en' => 'English', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish',
    'pt' => 'Portuguese', 'ja' => 'Japanese', 'ko' => 'Korean', 'zh' => 'S-Chinese'];

/** The session's lines with what the catalog knows of each card. */
function business_export_rows(string $sessionId): array
{
    $statement = db()->prepare(
        "SELECT i.*, c.cardmarket_id, c.local_number, c.printed_code, c.set_id, " . business_market_columns('i.variant') . ",
                (SELECT t.name FROM card_translations t WHERE t.card_id = i.card_id ORDER BY t.lang = 'en' DESC LIMIT 1) AS name,
                (SELECT t.name FROM set_translations t WHERE t.set_id = c.set_id ORDER BY t.lang = 'en' DESC LIMIT 1) AS set_name,
                (SELECT s.abbreviation FROM sets s WHERE s.set_id = c.set_id) AS set_code
         FROM biz_items i LEFT JOIN cards c ON c.card_id = i.card_id " . BIZ_MARKET_JOIN . "
         WHERE i.session_id = ? ORDER BY i.created_at, i.id"
    );
    $statement->execute([$sessionId]);
    return $statement->fetchAll();
}

/** @return array{0: list<string>, 1: list<list<mixed>>} header and lines */
function business_export_table(array $rows, string $format): array
{
    $cents = fn ($v) => $v === null ? '' : number_format(((int) $v) / 100, 2, '.', '');
    $price = fn ($r) => $cents($r['price_cents']);
    return match ($format) {
        'cardmarket' => [
            ['idProduct', 'Count', 'Language', 'Condition', 'isFoil', 'isSigned', 'isPlayset', 'isAltered', 'Price', 'Comments'],
            array_map(fn ($r) => [
                $r['cardmarket_id'] ?? '', (int) $r['quantity'], LANG_NAMES[$r['lang']] ?? 'English',
                CARDMARKET_CONDITIONS[$r['card_condition'] ?? 'near_mint'] ?? 'NM',
                in_array($r['variant'], ['reverse', 'foil'], true) ? 'true' : 'false', 'false', 'false', 'false',
                $price($r), '',
            ], $rows),
        ],
        'cardtrader' => [
            ['Quantity', 'Name', 'Expansion code', 'Collector number', 'Language', 'Condition', 'Foil', 'Price'],
            array_map(fn ($r) => [
                (int) $r['quantity'], $r['name'] ?? $r['card_id'], $r['set_code'] ?? '', $r['local_number'] ?? '',
                strtolower(LANG_NAMES[$r['lang']] ?? 'English'),
                CARDTRADER_CONDITIONS[$r['card_condition'] ?? 'near_mint'] ?? 'Near Mint',
                in_array($r['variant'], ['reverse', 'foil'], true) ? 'true' : 'false', $price($r),
            ], $rows),
        ],
        default => [
            ['card_id', 'name', 'set', 'set_code', 'number', 'printed_code', 'variant', 'language', 'condition',
             'quantity', 'price_eur', 'trend_eur', 'low_eur', 'cardmarket_id'],
            array_map(fn ($r) => [
                $r['card_id'], $r['name'] ?? '', $r['set_name'] ?? '', $r['set_code'] ?? '', $r['local_number'] ?? '',
                $r['printed_code'] ?? '', $r['variant'], $r['lang'], $r['card_condition'] ?? '',
                (int) $r['quantity'], $price($r), $cents($r['market_trend_cents'] ?? null), $cents($r['market_low_cents'] ?? null),
                $r['cardmarket_id'] ?? '',
            ], $rows),
        ],
    };
}

/** Puts the proposed price on the open session's lines that have none. */
function business_fill_prices(string $id): never
{
    [, $shop] = business_member();
    $session = business_session($shop, $id);
    if ($session['closed_at'] !== null) {
        throw new HttpError(409, 'The session is closed.');
    }
    $rule = (string) (json_body()['rule'] ?? business_price_rule($shop));
    if (!in_array($rule, ['trend', 'low'], true)) {
        throw new HttpError(422, 'Choose trend or low.', ['field' => 'rule']);
    }
    $filled = 0;
    foreach (business_export_rows($id) as $line) {
        $cents = $line['price_cents'] === null ? ($rule === 'trend' ? $line['market_trend_cents'] : $line['market_low_cents']) : null;
        if ($cents !== null) {
            run('UPDATE biz_items SET price_cents = ? WHERE id = ? AND price_cents IS NULL', [(int) $cents, $line['id']]);
            $filled++;
        }
    }
    json_answer(200, ['filled' => $filled, 'session' => business_session_out($session)]);
}

function business_set_price_rule(): never
{
    [, $shop] = business_member(true);
    $rule = (string) (json_body()['rule'] ?? '');
    if (!in_array($rule, BIZ_PRICE_RULES, true)) {
        throw new HttpError(422, 'Choose trend, low or none.', ['field' => 'rule']);
    }
    bx_set_setting($shop['id'], 'price_rule', $rule);
    json_answer(200, ['price_rule' => $rule]);
}

function business_export(string $id): never
{
    [, $shop] = business_member();
    $session = business_session($shop, $id);
    $format = (string) ($_GET['format'] ?? 'csv');
    if (!in_array($format, ['csv', 'cardmarket', 'cardtrader'], true)) {
        throw new HttpError(422, 'Unknown format.', ['field' => 'format']);
    }
    if (!in_array($format, business_limits($shop)['exports'], true)) {
        throw new HttpError(402, 'This export needs a paid plan.', ['field' => 'plan']);
    }
    [$header, $lines] = business_export_table(business_export_rows($id), $format);
    $out = fopen('php://temp', 'r+');
    fputcsv($out, $header, ',', '"', '');
    foreach ($lines as $line) {
        fputcsv($out, $line, ',', '"', '');
    }
    rewind($out);
    $csv = stream_get_contents($out);
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($session['name'])), '-') ?: 'sessione';
    http_response_code(200);
    header('Cache-Control: no-store');
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"cardoscope-$slug-$format.csv\"");
    echo $csv;
    exit;
}

// ---------------------------------------------------------------------------
// Subscriptions
// ---------------------------------------------------------------------------

/**
 * RevenueCat webhook (App Store and Google Play subscriptions). RevenueCat
 * sends the Authorization header set in its dashboard: it must equal
 * BUSINESS_WEBHOOK_SECRET. The app gives RevenueCat the shop id as
 * app_user_id, so the event names the shop. Without the secret the
 * endpoint is off.
 */
function business_subscription_webhook(): never
{
    $secret = env('BUSINESS_WEBHOOK_SECRET');
    $given = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($secret === '' || !hash_equals('Bearer ' . $secret, $given)) {
        throw new HttpError(401, 'Not allowed.');
    }
    $event = json_body()['event'] ?? null;
    if (!is_array($event) || !isset($event['type'], $event['app_user_id'])) {
        throw new HttpError(422, 'Not a RevenueCat event.');
    }
    $shop = row('SELECT * FROM biz_shops WHERE id = ?', [(string) $event['app_user_id']]);
    if ($shop === null) {
        json_answer(200, ['ignored' => 'unknown shop']);  // answer 200, or RevenueCat retries forever
    }
    $until = isset($event['expiration_at_ms']) ? intdiv((int) $event['expiration_at_ms'], 1000) : null;
    $source = strtolower((string) ($event['store'] ?? 'store'));
    switch ($event['type']) {
        case 'INITIAL_PURCHASE':
        case 'RENEWAL':
        case 'UNCANCELLATION':
        case 'PRODUCT_CHANGE':
        case 'NON_RENEWING_PURCHASE':
            run('UPDATE biz_shops SET plan = ?, plan_until = ?, plan_source = ? WHERE id = ?', ['pro', $until, $source, $shop['id']]);
            break;
        case 'EXPIRATION':
            run("UPDATE biz_shops SET plan = 'free', plan_until = NULL WHERE id = ?", [$shop['id']]);
            break;
        default:
            // CANCELLATION, BILLING_ISSUE...: the plan stays until it expires.
            break;
    }
    json_answer(200, ['ok' => true]);
}

/** Routes under /business; returns false when the path isn't one of them. */
function route_business(string $method, string $path): bool
{
    if (!str_starts_with($path, '/business')) {
        return false;
    }
    $id = '([0-9a-f]{24})';
    match (true) {
        $method === 'GET' && $path === '/business/me' => business_me(),
        $method === 'POST' && $path === '/business/shops' => business_create_shop(),
        $method === 'PATCH' && $path === '/business/shops' => business_update_shop(),
        $method === 'POST' && $path === '/business/terms' => business_accept_terms(),
        $method === 'POST' && $path === '/business/terms/clauses/code' => (function (): never {
            [$user, $shop] = business_member(true);
            json_answer(200, bx_clauses_send_code($shop, $user));
        })(),
        $method === 'POST' && $path === '/business/terms/clauses/sign' => (function (): never {
            [$user, $shop] = business_member(true);
            json_answer(200, bx_clauses_sign($shop, $user, json_body()['code'] ?? '') + ['shop' => business_shop_out(row('SELECT * FROM biz_shops WHERE id = ?', [$shop['id']]), 'owner')]);
        })(),
        $method === 'GET' && $path === '/business/members' => business_members(),
        $method === 'POST' && $path === '/business/invites' => business_invite(),
        $method === 'POST' && $path === '/business/invites/accept' => business_accept_invite(),
        $method === 'POST' && $path === '/business/leave' => business_leave(),
        $method === 'DELETE' && (bool) preg_match('~^/business/members/([0-9a-f]{32})$~', $path, $m) => business_remove_member($m[1]),
        $method === 'GET' && $path === '/business/sessions' => business_sessions(),
        $method === 'POST' && $path === '/business/sessions' => business_open_session(),
        $method === 'GET' && (bool) preg_match("~^/business/sessions/$id$~", $path, $m) => business_get_session($m[1]),
        $method === 'DELETE' && (bool) preg_match("~^/business/sessions/$id$~", $path, $m) => business_change_session($m[1], 'delete'),
        $method === 'POST' && (bool) preg_match("~^/business/sessions/$id/items$~", $path, $m) => business_add_items($m[1]),
        $method === 'POST' && (bool) preg_match("~^/business/sessions/$id/(close|reopen)$~", $path, $m) => business_change_session($m[1], $m[2]),
        $method === 'GET' && (bool) preg_match("~^/business/sessions/$id/export$~", $path, $m) => business_export($m[1]),
        $method === 'POST' && (bool) preg_match("~^/business/sessions/$id/fill-prices$~", $path, $m) => business_fill_prices($m[1]),
        $method === 'PUT' && $path === '/business/price-rule' => business_set_price_rule(),
        $method === 'PATCH' && (bool) preg_match("~^/business/items/$id$~", $path, $m) => business_update_item($m[1]),
        $method === 'DELETE' && (bool) preg_match("~^/business/items/$id$~", $path, $m) => business_delete_item($m[1]),
        $method === 'POST' && $path === '/business/subscription/webhook' => business_subscription_webhook(),
        default => route_business_ops($method, $path) ?: throw new HttpError(404, 'Not found.'),
    };
    return true;
}
