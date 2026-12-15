<?php
// Listings: a card of someone's collection for sale on Subito.it, Vinted or Cardmarket.
// Cardoscope only keeps the link and what the seller says (price, condition);
// the sale happens on the other site. Nothing is read from those sites.
//
//   GET  /listings?card_id=sv01-025          active listings of a card (public)
//   GET  /listings/mine                      the signed-in user's listings
//   POST /listings      {card, url, price, condition, variant}
//   POST /listings/{id}/renew | sold | remove   (the seller)
//   POST /listings/{id}/report {reason}      (any other signed-in user)
declare(strict_types=1);

const LISTING_DAYS = 30;
const LISTINGS_ACTIVE_MAX = 100;
const LISTINGS_PER_DAY = 30;
const REPORTS_TO_HIDE = 3;
/** Ended listings (sold, removed, expired, hidden) are deleted after this. */
const LISTING_KEEP_DAYS = 30;
const REPORT_REASONS = ['not_for_sale', 'wrong_card', 'scam', 'offensive', 'other'];
const CONDITIONS = ['mint', 'near_mint', 'excellent', 'good', 'light_played', 'played', 'poor'];

/**
 * Which site a listing link is on, or a 422. Only https links to an item of
 * Subito.it or Vinted (any of its countries), or on Cardmarket to a Pokémon
 * product page or a seller's page (an offer there has no address of its own);
 * query and fragment are dropped (tracking parameters).
 * Returns [platform, clean url].
 *
 * @return array{0: string, 1: string}
 */
function listing_link(mixed $value): array
{
    $url = trim((string) $value);
    $parts = parse_url($url);
    $bad = new HttpError(422, 'Paste the link of a listing on Subito.it, Vinted or Cardmarket.', ['field' => 'url']);
    if (strlen($url) > 500 || $parts === false || ($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        throw $bad;
    }
    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';
    if ($host === 'subito.it' || str_ends_with($host, '.subito.it')) {
        // Subito's item pages end in "<id>.htm".
        if (!preg_match('~/[^/]+-\d+\.htm$~', $path)) {
            throw $bad;
        }
        $platform = 'subito';
    } elseif (preg_match('/(^|\.)vinted\.(it|com|fr|de|es|nl|be|at|pl|pt|lu|cz|sk|lt|lv|ee|fi|dk|se|ro|hu|hr|gr|ie|co\.uk)$/', $host)) {
        // Vinted's item pages: /items/<id>-<name>
        if (!preg_match('~^/items/\d+~', $path)) {
            throw $bad;
        }
        $platform = 'vinted';
    } elseif ($host === 'cardmarket.com' || $host === 'www.cardmarket.com') {
        // /it/Pokemon/Products/Singles/<set>/<card>, or the seller:
        // /it/Pokemon/Users/<name>[/Offers/Singles]
        if (!preg_match('~^/[a-z]{2}/Pokemon/(Products/Singles/[^/]+/[^/]+|Users/[^/]+(/Offers/Singles)?)/?$~', $path)) {
            throw $bad;
        }
        $platform = 'cardmarket';
        $host = 'www.cardmarket.com';
        $path = rtrim($path, '/');
    } else {
        throw $bad;
    }
    return [$platform, "https://$host$path"];
}

/**
 * Whether the link is already active for this card. A Subito.it or Vinted
 * item is one copy: nobody can list it twice. A Cardmarket page is shared
 * (a product's page by all its sellers, a seller's page by all their cards):
 * only the same user can't list it twice for the same card.
 */
function listing_taken(string $platform, string $url, string $cardId, string $userId, ?string $exceptId): bool
{
    $sql = "SELECT 1 AS ok FROM acct_listings WHERE url = ? AND status = 'active' AND expires_at > ? AND id <> ?";
    $params = [$url, time(), $exceptId ?? ''];
    if ($platform === 'cardmarket') {
        $sql .= ' AND card_id = ? AND user_id = ?';
        array_push($params, $cardId, $userId);
    }
    return row($sql, $params) !== null;
}

/** A listing as the app shows it. */
function listing_out(array $row, ?string $userId): array
{
    $status = $row['status'];
    if ($status === 'active' && (int) $row['expires_at'] < time()) {
        $status = 'expired';
    }
    return [
        'id' => $row['id'],
        'card_id' => $row['card_id'],
        'platform' => $row['platform'],
        'url' => $row['url'],
        'price' => (int) $row['price_cents'] / 100,
        'condition' => $row['card_condition'],
        'variant' => $row['variant'],
        'created_at' => (int) $row['created_at'],
        'expires_at' => (int) $row['expires_at'],
        'status' => $status,
        'mine' => $userId !== null && $row['user_id'] === $userId,
    ];
}

/** The signed-in user, or null (public pages). */
function optional_user(): ?array
{
    try {
        return current_user();
    } catch (HttpError) {
        return null;
    }
}

function card_listings(): never
{
    $cardId = (string) ($_GET['card_id'] ?? '');
    if ($cardId === '' || strlen($cardId) > 64) {
        throw new HttpError(422, 'card_id is required.');
    }
    $user = optional_user();
    $statement = db()->prepare(
        "SELECT * FROM acct_listings WHERE card_id = ? AND status = 'active' AND expires_at > ?
         ORDER BY price_cents, created_at"
    );
    $statement->execute([$cardId, time()]);
    $rows = $statement->fetchAll();
    // Which of them this user has already reported.
    $reported = [];
    if ($user !== null && $rows) {
        $ids = array_column($rows, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $statement = db()->prepare("SELECT listing_id FROM acct_listing_reports WHERE user_id = ? AND listing_id IN ($marks)");
        $statement->execute([$user['id'], ...$ids]);
        $reported = array_flip(array_column($statement->fetchAll(), 'listing_id'));
    }
    json_answer(200, ['listings' => array_map(
        fn ($row) => listing_out($row, $user['id'] ?? null) + ['reported' => isset($reported[$row['id']])],
        $rows,
    )]);
}

function my_listings(): never
{
    $user = personal_user();
    $statement = db()->prepare('SELECT * FROM acct_listings WHERE user_id = ? ORDER BY created_at DESC');
    $statement->execute([$user['id']]);
    json_answer(200, ['listings' => array_map(
        fn ($row) => listing_out($row, $user['id']) + [
            'card' => ['name' => $row['card_name'], 'set_name' => $row['set_name'], 'number' => $row['card_number']],
        ],
        $statement->fetchAll(),
    )]);
}

function create_listing(): never
{
    $user = personal_user();
    $body = json_body();
    [$platform, $url] = listing_link($body['url'] ?? '');

    $card = is_array($body['card'] ?? null) ? $body['card'] : [];
    $cardId = (string) ($card['card_id'] ?? '');
    if ($cardId === '' || strlen($cardId) > 64 || row('SELECT 1 AS ok FROM cards WHERE card_id = ?', [$cardId]) === null) {
        throw new HttpError(422, 'Unknown card.', ['field' => 'card']);
    }
    $text = fn (string $key, int $max) => mb_substr(trim((string) ($card[$key] ?? '')), 0, $max);

    $price = $body['price'] ?? null;
    if (!is_int($price) && !is_float($price) || $price < 0.01 || $price > 100000) {
        throw new HttpError(422, 'The price must be between 0.01 and 100000 euros.', ['field' => 'price']);
    }
    $condition = $body['condition'] ?? null;
    if ($condition !== null && !in_array($condition, CONDITIONS, true)) {
        throw new HttpError(422, 'Unknown condition.', ['field' => 'condition']);
    }
    $variant = mb_substr((string) ($body['variant'] ?? 'normal'), 0, 20);

    $now = time();
    $active = row(
        "SELECT COUNT(*) AS n FROM acct_listings WHERE user_id = ? AND status = 'active' AND expires_at > ?",
        [$user['id'], $now],
    );
    $today = row('SELECT COUNT(*) AS n FROM acct_listings WHERE user_id = ? AND created_at > ?', [$user['id'], $now - 86400]);
    if ($active['n'] >= LISTINGS_ACTIVE_MAX || $today['n'] >= LISTINGS_PER_DAY) {
        throw new HttpError(429, 'Too many listings.');
    }
    if (listing_taken($platform, $url, $cardId, $user['id'], null)) {
        throw new HttpError(409, 'This listing is already on Cardoscope.', ['field' => 'url']);
    }

    $id = bin2hex(random_bytes(12));
    run(
        'INSERT INTO acct_listings (id, user_id, card_id, card_name, set_name, card_number, platform, url,
             price_cents, card_condition, variant, status, created_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $user['id'], $cardId, $text('name', 120), $text('set_name', 120), $text('number', 30),
         $platform, $url, (int) round($price * 100), $condition, $variant, 'active', $now, $now + LISTING_DAYS * 86400],
    );
    json_answer(201, listing_out(row('SELECT * FROM acct_listings WHERE id = ?', [$id]), $user['id']));
}

/** renew, sold or remove, by the seller. */
function change_listing(string $id, string $action): never
{
    $user = personal_user();
    $listing = row('SELECT * FROM acct_listings WHERE id = ? AND user_id = ?', [$id, $user['id']]);
    if ($listing === null) {
        throw new HttpError(404, 'Listing not found.');
    }
    $now = time();
    if ($action === 'renew') {
        // A hidden listing stays hidden; sold or removed ones can't come back either.
        if ($listing['status'] !== 'active') {
            throw new HttpError(409, 'Only an active or expired listing can be renewed.');
        }
        if (listing_taken($listing['platform'], $listing['url'], $listing['card_id'], $user['id'], $id)) {
            throw new HttpError(409, 'This listing is already on Cardoscope.');
        }
        run('UPDATE acct_listings SET expires_at = ? WHERE id = ?', [$now + LISTING_DAYS * 86400, $id]);
    } else {
        $status = $action === 'sold' ? 'sold' : 'removed';
        run('UPDATE acct_listings SET status = ?, ended_at = ? WHERE id = ? AND status = ?', [$status, $now, $id, 'active']);
    }
    json_answer(200, listing_out(row('SELECT * FROM acct_listings WHERE id = ?', [$id]), $user['id']));
}

/** Any signed-in user but the seller; enough reports hide the listing until checked. */
function report_listing(string $id): never
{
    $user = personal_user();
    $reason = (string) (json_body()['reason'] ?? '');
    if (!in_array($reason, REPORT_REASONS, true)) {
        throw new HttpError(422, 'Unknown reason.');
    }
    $listing = row("SELECT user_id FROM acct_listings WHERE id = ? AND status = 'active'", [$id]);
    if ($listing === null) {
        throw new HttpError(404, 'Listing not found.');
    }
    if ($listing['user_id'] === $user['id']) {
        throw new HttpError(403, 'You cannot report your own listing.');
    }
    $now = time();
    $db = db();
    $db->beginTransaction();
    if (row('SELECT 1 AS ok FROM acct_listing_reports WHERE listing_id = ? AND user_id = ?', [$id, $user['id']]) === null) {
        run('INSERT INTO acct_listing_reports (listing_id, user_id, reason, created_at) VALUES (?, ?, ?, ?)', [$id, $user['id'], $reason, $now]);
    }
    $reports = row('SELECT COUNT(*) AS n FROM acct_listing_reports WHERE listing_id = ?', [$id]);
    if ($reports['n'] >= REPORTS_TO_HIDE) {
        run("UPDATE acct_listings SET status = 'hidden', ended_at = ? WHERE id = ? AND status = 'active'", [$now, $id]);
    }
    $db->commit();
    error_log("[cardoscope] Listing $id reported ($reason), {$reports['n']} report(s)");
    json_answer(204);
}

/** Ended listings, with their reports, go LISTING_KEEP_DAYS after they end. */
function delete_old_listings(int $now): void
{
    $before = $now - LISTING_KEEP_DAYS * 86400;
    $old = "SELECT id FROM acct_listings WHERE (status <> 'active' AND ended_at < ?) OR expires_at < ?";
    run("DELETE FROM acct_listing_reports WHERE listing_id IN ($old)", [$before, $before]);
    run("DELETE FROM acct_listings WHERE id IN ($old)", [$before, $before]);
}

/** Routes under /listings; false if the path isn't one of them. */
function route_listings(string $method, string $path): bool
{
    if ($path === '/listings' && $method === 'GET') {
        card_listings();
    }
    if ($path === '/listings' && $method === 'POST') {
        create_listing();
    }
    if ($path === '/listings/mine' && $method === 'GET') {
        my_listings();
    }
    if ($method === 'POST' && preg_match('~^/listings/([0-9a-f]{24})/(renew|sold|remove|report)$~', $path, $m)) {
        $m[2] === 'report' ? report_listing($m[1]) : change_listing($m[1], $m[2]);
    }
    return false;
}
