<?php
// Cardoscope accounts. Caddy forwards /account/* here without the prefix.
//
//   GET    /config                      public settings for the app (Turnstile, ads)
//   POST   /login       {email, lang, turnstile}   e-mails a 6-digit sign-in code
//   POST   /verify      {email, code}   the code -> session cookie
//   GET    /me                          who is signed in (401 if nobody), the area and the employee pass
//   POST   /area        {area}          personale | lavoro, once per session (src/areas.php)
//   POST   /logout                      ends this session
//   DELETE /me                          deletes the account and its data
//   GET    /collection                  the saved collection
//   PUT    /collection  {items}         replaces the saved collection
//   GET    /scans                       scans made and ad-free scans left
//   PUT    /scans       {scans, ad_free} saves them (the count never goes down)
//   /profile, /wishlist                  the trainer profile, badges and wishlist (see src/profile.php)
//   /listings...                         cards for sale (see src/listings.php)
//   /business...                         Cardoscope Business (see src/business.php)
declare(strict_types=1);

require __DIR__ . '/../src/lib.php';
require __DIR__ . '/../src/listings.php';
require __DIR__ . '/../src/business.php';

// Before the routing below: a constant declared further down the file does not exist yet when a request is answered.
const MAX_SCANS = 1_000_000_000;
const MAX_AD_FREE = 10;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = '/' . trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');

try {
    if ($path !== '/health') {
        delete_expired();
    }
    if ($method !== 'GET') {
        check_same_origin();
    }
    route_listings($method, $path);
    route_profile($method, $path);
    route_business($method, $path);
    match ([$method, $path]) {
        ['GET', '/config'] => json_answer(200, [
            'turnstile_site_key' => env('TURNSTILE_SITE_KEY') ?: null,
            'ads' => ads_config(),
        ]),
        ['POST', '/login'] => login(),
        ['POST', '/verify'] => verify(),
        ['GET', '/me'] => me(),
        ['POST', '/area'] => choose_area(),
        ['POST', '/logout'] => logout(),
        ['DELETE', '/me'] => delete_account(),
        ['GET', '/collection'] => get_collection(),
        ['PUT', '/collection'] => put_collection(),
        ['GET', '/scans'] => get_scans(),
        ['PUT', '/scans'] => put_scans(),
        ['GET', '/health'] => json_answer(200, ['ok' => true]),
        default => throw new HttpError(404, 'Not found.'),
    };
} catch (HttpError $e) {
    json_answer($e->status, ['detail' => $e->getMessage()] + $e->extra);
} catch (Throwable $e) {
    error_log('[cardoscope] ' . $e);
    json_answer(500, ['detail' => 'Internal error.']);
}

/**
 * Changes come only from the app itself: a JSON body (which other sites
 * can't send without asking first) and, when the browser says it, the
 * app's own origin. With the SameSite cookie, this stops forged requests.
 */
function check_same_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && $origin !== site_url()) {
        throw new HttpError(403, 'Wrong origin.');
    }
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!str_starts_with($type, 'application/json')) {
        throw new HttpError(415, 'Send JSON.');
    }
}

/**
 * Codes (with the IP address that asked for them) go a day after they
 * expire, sessions when they expire: at every request, so nothing waits
 * for a cron job (see the privacy policy).
 */
function delete_expired(): void
{
    $now = time();
    run('DELETE FROM acct_login_codes WHERE expires_at < ?', [$now - 86400]);
    run('DELETE FROM acct_sessions WHERE expires_at < ?', [$now]);
    delete_old_listings($now);
}

/** The signed-in user, or a 401. */
function current_user(): array
{
    $token = $_COOKIE[COOKIE_NAME] ?? '';
    $user = $token === '' ? null : row(
        'SELECT u.id, u.email, u.lang, u.created_at, s.token_hash AS session, s.area FROM acct_sessions s
         JOIN acct_users u ON u.id = s.user_id
         WHERE s.token_hash = ? AND s.expires_at > ?',
        [token_hash($token), time()],
    );
    if ($user === null) {
        throw new HttpError(401, 'Not signed in.');
    }
    return $user;
}

function login(): never
{
    $body = json_body();
    $email = normal_email($body['email'] ?? '');
    $lang = ($body['lang'] ?? '') === 'en' ? 'en' : 'it';

    $now = time();
    $ip = client_ip();
    if (!human_check($body['turnstile'] ?? null, $ip)) {
        throw new HttpError(403, 'The robot check failed. Try again.', ['field' => 'turnstile']);
    }
    $hourAgo = $now - 3600;
    $byEmail = row('SELECT COUNT(*) AS n FROM acct_login_codes WHERE email = ? AND created_at > ?', [$email, $hourAgo]);
    $byIp = row('SELECT COUNT(*) AS n FROM acct_login_codes WHERE ip = ? AND created_at > ?', [$ip, $hourAgo]);
    if ($byEmail['n'] >= CODES_PER_EMAIL_PER_HOUR || $byIp['n'] >= CODES_PER_IP_PER_HOUR) {
        throw new HttpError(429, 'Too many codes requested. Try again in an hour.');
    }

    // Only the latest code works.
    run('UPDATE acct_login_codes SET used_at = ? WHERE email = ? AND used_at IS NULL', [$now, $email]);
    $id = bin2hex(random_bytes(16));
    $code = new_code();
    run(
        'INSERT INTO acct_login_codes (id, email, code_hash, lang, ip, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $email, code_hash($id, $code), $lang, $ip, $now, $now + LOGIN_CODE_MINUTES * 60],
    );
    send_login_code($email, $code, $lang);
    json_answer(204);
}

function normal_email(mixed $value): string
{
    $email = strtolower(trim((string) $value));
    if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new HttpError(422, 'Invalid e-mail address.');
    }
    return $email;
}

function verify(): never
{
    $body = json_body();
    $email = normal_email($body['email'] ?? '');
    $code = preg_replace('/\D/', '', (string) ($body['code'] ?? ''));
    $now = time();

    $db = db();
    $db->beginTransaction();
    $login = row(
        'SELECT id, code_hash, lang, attempts FROM acct_login_codes
         WHERE email = ? AND used_at IS NULL AND expires_at > ? ORDER BY created_at DESC LIMIT 1',
        [$email, $now],
    );
    if ($login === null || $login['attempts'] >= LOGIN_CODE_ATTEMPTS) {
        $db->rollBack();
        throw new HttpError(410, 'The code has expired or was tried too many times.');
    }
    if (!hash_equals($login['code_hash'], code_hash($login['id'], $code))) {
        run('UPDATE acct_login_codes SET attempts = attempts + 1 WHERE id = ?', [$login['id']]);
        $db->commit();
        $left = LOGIN_CODE_ATTEMPTS - $login['attempts'] - 1;
        throw new HttpError($left > 0 ? 400 : 410, 'Wrong code.', ['attempts_left' => $left]);
    }
    // Only one request can use the code up.
    if (run('UPDATE acct_login_codes SET used_at = ? WHERE id = ? AND used_at IS NULL', [$now, $login['id']]) !== 1) {
        $db->rollBack();
        throw new HttpError(410, 'The code has expired or was tried too many times.');
    }

    $user = row('SELECT id, email, created_at FROM acct_users WHERE email = ?', [$email]);
    if ($user === null) {
        $user = ['id' => bin2hex(random_bytes(16)), 'email' => $email, 'created_at' => $now];
        run('INSERT INTO acct_users (id, email, lang, created_at) VALUES (?, ?, ?, ?)', [$user['id'], $email, $login['lang'], $now]);
    }
    $session = new_token();
    $expires = $now + SESSION_DAYS * 86400;
    run('INSERT INTO acct_sessions (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)', [token_hash($session), $user['id'], $now, $expires]);
    $db->commit();

    set_session_cookie($session, $expires);
    // A new session has no area yet: a shop member chooses Personale or Lavoro next (src/areas.php).
    json_answer(200, ['email' => $user['email'], 'created_at' => (int) $user['created_at']] + area_state(['id' => $user['id'], 'area' => null]) + profile_state($user));
}

function me(): never
{
    $user = current_user();
    json_answer(200, ['email' => $user['email'], 'created_at' => (int) $user['created_at']] + area_state($user) + profile_state($user));
}

/** Personale or Lavoro, once per session (src/areas.php). */
function choose_area(): never
{
    $user = area_choose(current_user(), json_body()['area'] ?? null);
    json_answer(200, ['email' => $user['email'], 'created_at' => (int) $user['created_at']] + area_state($user) + profile_state($user));
}

function logout(): never
{
    $token = $_COOKIE[COOKIE_NAME] ?? '';
    if ($token !== '') {
        run('DELETE FROM acct_sessions WHERE token_hash = ?', [token_hash($token)]);
    }
    clear_session_cookie();
    json_answer(204);
}

function delete_account(): never
{
    $user = current_user();
    $db = db();
    $db->beginTransaction();
    business_delete_user($user['id'], $user['email']);
    run('DELETE FROM acct_collections WHERE user_id = ?', [$user['id']]);
    run('DELETE FROM acct_wishlist WHERE user_id = ?', [$user['id']]);
    run('DELETE FROM acct_avatars WHERE user_id = ?', [$user['id']]);
    run('DELETE FROM acct_profiles WHERE user_id = ?', [$user['id']]);
    run('DELETE FROM acct_scan_counts WHERE user_id = ?', [$user['id']]);
    run('DELETE FROM acct_listing_reports WHERE user_id = ? OR listing_id IN (SELECT id FROM acct_listings WHERE user_id = ?)', [$user['id'], $user['id']]);
    run('DELETE FROM acct_listings WHERE user_id = ?', [$user['id']]);
    run('DELETE FROM acct_sessions WHERE user_id = ?', [$user['id']]);
    run('DELETE FROM acct_login_codes WHERE email = ?', [$user['email']]);
    run('DELETE FROM acct_users WHERE id = ?', [$user['id']]);
    $db->commit();
    clear_session_cookie();
    json_answer(204);
}

function get_collection(): never
{
    $user = personal_user();
    $saved = row('SELECT items, updated_at FROM acct_collections WHERE user_id = ?', [$user['id']]);
    json_answer(200, [
        'items' => $saved === null ? [] : json_decode($saved['items'], true),
        'updated_at' => $saved === null ? null : (int) $saved['updated_at'],
    ]);
}

function put_collection(): never
{
    $user = personal_user();
    $items = json_body()['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) > MAX_ITEMS) {
        throw new HttpError(422, 'items must be a list of at most ' . MAX_ITEMS . ' cards.');
    }
    foreach ($items as $item) {
        $valid = is_array($item)
            && is_string($item['id'] ?? null) && strlen($item['id']) <= 64
            && is_string($item['cardId'] ?? null) && strlen($item['cardId']) <= 64
            && is_int($item['quantity'] ?? null) && $item['quantity'] > 0;
        if (!$valid) {
            throw new HttpError(422, 'Every card needs an id, a cardId and a quantity.');
        }
    }
    $json = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $now = time();
    run(
        'INSERT INTO acct_collections (user_id, items, updated_at) VALUES (?, ?, ?)
         ON CONFLICT (user_id) DO UPDATE SET items = excluded.items, updated_at = excluded.updated_at',
        [$user['id'], $json, $now],
    );
    json_answer(200, ['updated_at' => $now]);
}

/**
 * Ads in the app (Google AdSense), off unless ADS_ENABLED=on. The slots are
 * the ids of the ad units made in AdSense; an empty one is a place without ads.
 */
function ads_config(): ?array
{
    if (env('ADS_ENABLED') !== 'on' || env('ADSENSE_CLIENT') === '') {
        return null;
    }
    $slot = fn (string $name): ?string => env($name) ?: null;
    return [
        'client' => env('ADSENSE_CLIENT'),
        'slots' => [
            'result' => $slot('ADSENSE_SLOT_RESULT'),
            'card' => $slot('ADSENSE_SLOT_CARD'),
            'batch' => $slot('ADSENSE_SLOT_BATCH'),
            'rewarded' => $slot('ADSENSE_SLOT_REWARDED'),
        ],
        'test' => env('ADS_TEST') === 'on',
    ];
}

function get_scans(): never
{
    $user = personal_user();
    $saved = row('SELECT scans, ad_free FROM acct_scan_counts WHERE user_id = ?', [$user['id']]);
    json_answer(200, [
        'scans' => $saved === null ? 0 : (int) $saved['scans'],
        'ad_free' => $saved === null ? 0 : (int) $saved['ad_free'],
    ]);
}

function put_scans(): never
{
    $user = personal_user();
    $body = json_body();
    $scans = $body['scans'] ?? null;
    $adFree = $body['ad_free'] ?? null;
    if (!is_int($scans) || $scans < 0 || $scans > MAX_SCANS || !is_int($adFree) || $adFree < 0) {
        throw new HttpError(422, 'scans and ad_free must be whole numbers.');
    }
    $adFree = min($adFree, MAX_AD_FREE);
    $now = time();
    // The count only grows: a device with an older, lower count can't lower it.
    run(
        'INSERT INTO acct_scan_counts (user_id, scans, ad_free, updated_at) VALUES (?, ?, ?, ?)
         ON CONFLICT (user_id) DO UPDATE SET
             scans = CASE WHEN excluded.scans > acct_scan_counts.scans THEN excluded.scans ELSE acct_scan_counts.scans END,
             ad_free = excluded.ad_free,
             updated_at = excluded.updated_at',
        [$user['id'], $scans, $adFree, $now],
    );
    $saved = row('SELECT scans, ad_free FROM acct_scan_counts WHERE user_id = ?', [$user['id']]);
    json_answer(200, ['scans' => (int) $saved['scans'], 'ad_free' => (int) $saved['ad_free']]);
}
