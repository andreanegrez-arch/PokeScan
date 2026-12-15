<?php
// The two areas of Cardoscope: Personale and Lavoro.
//
// Whoever belongs to a shop (owner or staff) chooses, at every sign-in, one of
// the two, and the whole session stays there:
//   Personale  the person's own collection, scans, listings (the owner's
//              collection is the treasure room). The shop does not exist here.
//   Lavoro     the shop (sessions, stock, orders, team). The person's
//              collection does not exist here.
// To go to the other area: sign out and sign in again. A session never
// changes area once chosen. Someone with no shop has only the personal area
// and is never asked.
//
// The choice is kept on the session (acct_sessions.area) and checked on the
// server at every request, not only hidden in the app. And the database keeps
// the two apart a second time: a Lavoro request runs as the role
// cardoscope_shop, which cannot read or write any personal table, and a
// Personale request runs as cardoscope_personal, which cannot read or write
// any shop table and, in the collection and scan counts, sees only the
// signed-in person's row (biz/rls.php sets up both roles).
//
// The employee pass: a member of a real, active Pro shop has the Pro
// advantages of the app in the personal area too (no ads). It ends by itself
// when they leave the shop or the shop stops being Pro.
declare(strict_types=1);

const AREA_PERSONAL = 'personale';
const AREA_WORK = 'lavoro';
const AREA_ROLE_PERSONAL = 'cardoscope_personal';
/** A shop counts as active if it worked (scans, stock moves) in these days. */
const PASS_ACTIVE_DAYS = 30;

function area_migrate(PDO $db): void
{
    $db->exec('ALTER TABLE acct_sessions ADD COLUMN IF NOT EXISTS area TEXT');
}

/**
 * Where this session stands: the area chosen (null: not yet), whether it must
 * choose (a shop member who has not chosen), and the shop the person belongs to.
 *
 * @param array{id: string, area?: ?string} $user
 */
function area_state(array $user): array
{
    $shop = row('SELECT s.id, s.name, m.role FROM biz_members m JOIN biz_shops s ON s.id = m.shop_id WHERE m.user_id = ?', [$user['id']]);
    $area = $user['area'] ?? null;
    return [
        'area' => $area,
        'needs_area' => $shop !== null && $area === null,
        'shop' => $shop === null ? null : ['name' => $shop['name'], 'role' => $shop['role']],
        'pass' => area_pass($user['id']),
    ];
}

/**
 * The area for this session, once. Lavoro only for a shop member. Refused if
 * the session already has an area: the other one means signing out and in.
 *
 * @param array{id: string, area?: ?string, session: string} $user
 */
function area_choose(array $user, mixed $area): array
{
    if ($area !== AREA_PERSONAL && $area !== AREA_WORK) {
        throw new HttpError(422, 'Choose personale or lavoro.', ['field' => 'area']);
    }
    $member = row('SELECT 1 AS x FROM biz_members WHERE user_id = ?', [$user['id']]) !== null;
    if ($area === AREA_WORK && !$member) {
        throw new HttpError(403, 'Lavoro is for shop members.', ['field' => 'area']);
    }
    $current = $user['area'] ?? null;
    if ($current !== null && $current !== $area) {
        throw new HttpError(409, 'This session is already in the other area: sign out and sign in again to change.', ['field' => 'area', 'area' => $current]);
    }
    run('UPDATE acct_sessions SET area = ? WHERE token_hash = ? AND area IS NULL', [$area, $user['session']]);
    $user['area'] = $area;
    return $user;
}

/**
 * Whoever creates a shop or joins one is doing it from the shop's pages: that
 * session goes on in Lavoro. Their collection: at the next sign-in, choosing
 * Personale.
 */
function area_join_work(array $user): void
{
    if (isset($user['session'])) {
        run('UPDATE acct_sessions SET area = ? WHERE token_hash = ?', [AREA_WORK, $user['session']]);
    }
}

/**
 * Stops a request that is in the wrong area. Someone with no shop is always
 * in the personal area. A member who has not chosen gets 409 (the app then
 * shows the choice); in the other area, 403 with that area.
 */
function area_require(array $user, string $need): void
{
    $area = $user['area'] ?? null;
    if ($area === $need) {
        return;
    }
    $member = row('SELECT 1 AS x FROM biz_members WHERE user_id = ?', [$user['id']]) !== null;
    if (!$member) {
        return;  // no shop: always personal; for the shop, business_member() answers 403 itself
    }
    if ($area === null) {
        throw new HttpError(409, 'Choose Personale or Lavoro first.', ['field' => 'area', 'area' => null]);
    }
    throw new HttpError(403, $need === AREA_WORK
        ? 'You are in the personal area: sign out and sign in again choosing Lavoro.'
        : 'You are in the work area: sign out and sign in again choosing Personale.', ['field' => 'area', 'area' => $area]);
}

/**
 * From here on this request works as the person, in the personal area: no
 * shop table can be reached, and in the collection and scan counts only this
 * person's row. If the role is missing, the request goes on without this
 * second lock (logged once).
 */
function area_enter_personal(string $userId): void
{
    if (($GLOBALS['area_personal_user'] ?? null) === $userId || getenv('BUSINESS_RLS') === '0') {
        return;
    }
    try {
        $db = db();
        $db->prepare("SELECT set_config('app.user_id', ?, false)")->execute([$userId]);
        $db->exec('SET ROLE ' . AREA_ROLE_PERSONAL);
        $GLOBALS['area_personal_user'] = $userId;
    } catch (Throwable $e) {
        static $logged = false;
        if (!$logged) {
            error_log('[cardoscope] personal area lock not active: ' . $e->getMessage());
            $logged = true;
        }
    }
}

/** The signed-in person, in the personal area (collection, scans, listings), under the personal lock. */
function personal_user(): array
{
    $user = current_user();
    area_require($user, AREA_PERSONAL);
    area_enter_personal($user['id']);
    return $user;
}

/** Back to the owner role (tests). */
function area_leave_personal(): void
{
    db()->exec('RESET ROLE');
    db()->exec("SELECT set_config('app.user_id', '', false)");
    $GLOBALS['area_personal_user'] = null;
}

/**
 * The employee pass: the shop, if the person belongs to one that is Pro now,
 * has its VAT number filled in (a real business) and worked in the last
 * PASS_ACTIVE_DAYS days. Null otherwise.
 */
function area_pass(string $userId): ?array
{
    $now = time();
    $shop = row(
        "SELECT s.id, s.name FROM biz_members m JOIN biz_shops s ON s.id = m.shop_id
         WHERE m.user_id = ? AND s.plan = 'pro' AND (s.plan_until IS NULL OR s.plan_until > ?)
           AND COALESCE(trim(s.vat), '') <> ''",
        [$userId, $now],
    );
    if ($shop === null) {
        return null;
    }
    $since = $now - PASS_ACTIVE_DAYS * 86400;
    $active = row(
        'SELECT (EXISTS (SELECT 1 FROM biz_moves WHERE shop_id = ? AND created_at > ?)
              OR EXISTS (SELECT 1 FROM biz_sessions WHERE shop_id = ? AND created_at > ?)) AS yes',
        [$shop['id'], $since, $shop['id'], $since],
    );
    return $active && $active['yes'] ? ['shop' => $shop['name'], 'perks' => ['no_ads']] : null;
}
