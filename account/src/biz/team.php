<?php
// Cardoscope Business, the team: what the staff see of their own work and
// what the owner uses to lead them.
//
// Staff      GET   /team/me                    own number, month figures, today's agenda, alerts, badges, avatars, shop activity
//            GET   /team/notifications         how many alerts, badges (and calls, for the owner) are waiting
//            PUT   /team/me/avatar             {avatar: {skin, hair, hair_color, shirt, extra}}
//            POST  /team/alerts/{id}/seen
//            POST  /team/tasks/{id}/done       {done}
//            POST  /team/calls                 {topic, message}           "Chiama il capo"
// Owner      GET   /team?period=YYYY-MM|YYYY   members, figures, rankings, calls, agenda, overtime
//            GET   /team/members/{user_id}     a person's card: avatar, figures, targets (the trophy case is the person's own)
//            POST  /team/alerts                {user_id, kind, note}       giallo | rosso | pausa
//            POST  /team/tasks                 {user_id, day, title, extra}
//            DELETE /team/tasks/{id}
//            POST  /team/overtime              {user_id, day, minutes, note}
//            POST  /team/calls/{id}/seen
//            PUT   /team/settings              {ironic_badges}
//            POST  /team/targets               {user_id|null, measure, threshold, from, to, bonus, note}   a target with its bonus
//            DELETE /team/targets/{id}
//            POST  /team/targets/{id}/bonus    {user_id, given}            the bonus was given (or not)
//
// Figures come from what the app already records while people work (cards
// scanned, sales, shipments) and from the days each person opens the shop's
// page. Everyone sees their own figures; only the owner sees everybody's.
// Badges (the trophy case, "medagliere") are seen only by the person who
// earned them: not by the owner, not by colleagues. What the owner uses for
// bonuses are targets: set by the owner when and how they choose (who, which
// figure, how much, in which period, which bonus), seen with their progress
// by the person concerned and by the owner.
// A red card takes the person out of rankings and new badges for 24 hours;
// it does not lock them out of the app and does not touch targets.
declare(strict_types=1);

const BX_TEAM_GAP = 600;          // seconds between two scans counted as work (longer = a break)
const BX_TEAM_RED_HOURS = 24;
const BX_TEAM_CALL_TOPICS = [
    'cliente' => 'Borbottii da banco (cliente ostico)',
    'problema' => 'Houston, abbiamo un problema',
    'agenda' => "Sull'agenda di oggi",
    'pausa' => 'Mi serve una pausa',
    'altro' => 'Altro',
];
const BX_TEAM_ALERTS = ['giallo', 'rosso', 'pausa'];

function bx_team_migrate(PDO $db): void
{
    foreach ([
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_profiles (
            shop_id      TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id      TEXT NOT NULL,
            staff_no     INTEGER NOT NULL,
            display_name TEXT,
            avatar       TEXT,
            created_at   BIGINT NOT NULL,
            PRIMARY KEY (shop_id, user_id),
            UNIQUE (shop_id, staff_no)
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_days (
            shop_id   TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id   TEXT NOT NULL,
            day       TEXT NOT NULL,
            first_at  BIGINT NOT NULL,
            PRIMARY KEY (shop_id, user_id, day)
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_alerts (
            id          TEXT PRIMARY KEY,
            shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id     TEXT NOT NULL,
            kind        TEXT NOT NULL,
            note        TEXT,
            until_at    BIGINT,
            created_by  TEXT NOT NULL,
            created_at  BIGINT NOT NULL,
            seen_at     BIGINT
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_team_alerts_user ON biz_team_alerts (shop_id, user_id, created_at)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_calls (
            id          TEXT PRIMARY KEY,
            shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id     TEXT NOT NULL,
            topic       TEXT NOT NULL,
            message     TEXT,
            created_at  BIGINT NOT NULL,
            seen_at     BIGINT
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_team_calls_shop ON biz_team_calls (shop_id, created_at)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_tasks (
            id          TEXT PRIMARY KEY,
            shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id     TEXT NOT NULL,
            day         TEXT NOT NULL,
            title       TEXT NOT NULL,
            extra       BOOLEAN NOT NULL DEFAULT false,
            done_at     BIGINT,
            created_by  TEXT NOT NULL,
            created_at  BIGINT NOT NULL
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_team_tasks_day ON biz_team_tasks (shop_id, day)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_overtime (
            id          TEXT PRIMARY KEY,
            shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id     TEXT NOT NULL,
            day         TEXT NOT NULL,
            minutes     INTEGER NOT NULL,
            note        TEXT,
            created_by  TEXT NOT NULL,
            created_at  BIGINT NOT NULL
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_badges (
            shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id     TEXT NOT NULL,
            badge       TEXT NOT NULL,
            earned_at   BIGINT NOT NULL,
            seen_at     BIGINT,
            PRIMARY KEY (shop_id, user_id, badge)
        )
        SQL,
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_targets (
            id          TEXT PRIMARY KEY,
            shop_id     TEXT NOT NULL REFERENCES biz_shops (id) ON DELETE CASCADE,
            user_id     TEXT,
            measure     TEXT NOT NULL,
            threshold   BIGINT NOT NULL,
            day_from    TEXT NOT NULL,
            day_to      TEXT NOT NULL,
            bonus       TEXT NOT NULL,
            note        TEXT,
            created_by  TEXT NOT NULL,
            created_at  BIGINT NOT NULL
        )
        SQL,
        'CREATE INDEX IF NOT EXISTS biz_team_targets_shop ON biz_team_targets (shop_id, day_to)',
        <<<SQL
        CREATE TABLE IF NOT EXISTS biz_team_target_bonuses (
            target_id   TEXT NOT NULL REFERENCES biz_team_targets (id) ON DELETE CASCADE,
            user_id     TEXT NOT NULL,
            given_at    BIGINT NOT NULL,
            given_by    TEXT NOT NULL,
            PRIMARY KEY (target_id, user_id)
        )
        SQL,
        // Who shipped an order: shipments count in the team's figures.
        'ALTER TABLE biz_orders ADD COLUMN IF NOT EXISTS shipped_by TEXT',
    ] as $sql) {
        $db->exec($sql);
    }
}

// ---------------------------------------------------------------- time

function bx_team_zone(): DateTimeZone
{
    return new DateTimeZone('Europe/Rome');
}

function bx_team_today(?int $at = null): string
{
    return (new DateTimeImmutable('@' . ($at ?? time())))->setTimezone(bx_team_zone())->format('Y-m-d');
}

/**
 * A period as [from, to) in Unix seconds: 'YYYY-MM' or 'YYYY'.
 *
 * @return array{0: int, 1: int}
 */
function bx_team_period(string $period): array
{
    if (preg_match('/^\d{4}-\d{2}$/', $period)) {
        $from = DateTimeImmutable::createFromFormat('!Y-m', $period, bx_team_zone());
        if ($from !== false && $from->format('Y-m') === $period) {
            return [$from->getTimestamp(), $from->modify('+1 month')->getTimestamp()];
        }
    }
    if (preg_match('/^\d{4}$/', $period)) {
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', "$period-01-01", bx_team_zone());
        return [$from->getTimestamp(), $from->modify('+1 year')->getTimestamp()];
    }
    throw new HttpError(422, 'period must be YYYY-MM or YYYY.', ['field' => 'period']);
}

// ---------------------------------------------------------------- people

/** The person's staff number in the shop (the owner is usually 1); made on first use. */
function bx_team_profile(string $shopId, string $userId): array
{
    $found = row('SELECT * FROM biz_team_profiles WHERE shop_id = ? AND user_id = ?', [$shopId, $userId]);
    if ($found !== null) {
        return $found;
    }
    $next = (int) row('SELECT COALESCE(MAX(staff_no), 0) + 1 AS n FROM biz_team_profiles WHERE shop_id = ?', [$shopId])['n'];
    run('INSERT INTO biz_team_profiles (shop_id, user_id, staff_no, created_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
        [$shopId, $userId, $next, time()]);
    return row('SELECT * FROM biz_team_profiles WHERE shop_id = ? AND user_id = ?', [$shopId, $userId]);
}

/** Records that the person opened the shop's page today (once a day). */
function bx_team_mark_day(string $shopId, string $userId, ?int $at = null): void
{
    $at ??= time();
    run('INSERT INTO biz_team_days (shop_id, user_id, day, first_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
        [$shopId, $userId, bx_team_today($at), $at]);
}

function bx_team_member(string $shopId, string $userId): array
{
    return row(
        'SELECT m.user_id, m.role, u.email FROM biz_members m JOIN acct_users u ON u.id = m.user_id WHERE m.shop_id = ? AND m.user_id = ?',
        [$shopId, $userId],
    ) ?? throw new HttpError(404, 'Not a member of this shop.', ['field' => 'user_id']);
}

/** Until when a red card keeps the person out of rankings and new badges; null if none. */
function bx_team_red_until(string $shopId, string $userId, ?int $now = null): ?int
{
    $found = row("SELECT MAX(until_at) AS u FROM biz_team_alerts WHERE shop_id = ? AND user_id = ? AND kind = 'rosso'", [$shopId, $userId]);
    $until = $found['u'] === null ? null : (int) $found['u'];
    return $until !== null && $until > ($now ?? time()) ? $until : null;
}

// ---------------------------------------------------------------- avatars

/** The pieces an avatar is made of (2D, drawn by the app): each key, its allowed values. */
const BX_TEAM_AVATAR = [
    'skin' => ['s1', 's2', 's3', 's4', 's5', 's6'],
    'hair' => ['corti', 'lunghi', 'raccolti', 'cresta', 'ricci', 'calvo'],
    'hair_color' => ['nero', 'castano', 'biondo', 'rosso', 'grigio', 'blu', 'rosa'],
    'shirt' => ['rosso', 'blu', 'verde', 'giallo', 'viola', 'nero', 'arancio'],
    'extra' => ['niente', 'occhiali', 'cappello', 'cuffie', 'barba'],
];

/** A valid avatar (unknown keys and values dropped; missing ones made from the user id, so everyone looks different). */
function bx_team_avatar(?array $wanted, string $userId): array
{
    $avatar = [];
    $seed = hexdec(substr(hash('sha256', $userId), 0, 8));
    foreach (BX_TEAM_AVATAR as $key => $values) {
        $value = $wanted[$key] ?? null;
        $avatar[$key] = in_array($value, $values, true) ? $value : $values[$seed % count($values)];
        $seed = intdiv($seed, 7) + 3;
    }
    return $avatar;
}

function bx_team_avatar_of(string $shopId, string $userId): array
{
    $profile = bx_team_profile($shopId, $userId);
    return bx_team_avatar($profile['avatar'] ? (json_decode($profile['avatar'], true) ?: null) : null, $userId);
}

function bx_team_save_avatar(array $shop, array $user, mixed $wanted): array
{
    if (!is_array($wanted)) {
        throw new HttpError(422, 'avatar must be an object.', ['field' => 'avatar']);
    }
    bx_team_profile($shop['id'], $user['id']);
    $avatar = bx_team_avatar($wanted, $user['id']);
    run('UPDATE biz_team_profiles SET avatar = ? WHERE shop_id = ? AND user_id = ?', [json_encode($avatar), $shop['id'], $user['id']]);
    return $avatar;
}

/** Things waiting for the person: alerts and badges not seen (staff), calls not seen (owner). */
function bx_team_notifications(array $shop, array $user, string $role): array
{
    $alerts = (int) row('SELECT COUNT(*) AS n FROM biz_team_alerts WHERE shop_id = ? AND user_id = ? AND seen_at IS NULL', [$shop['id'], $user['id']])['n'];
    $badges = (int) row('SELECT COUNT(*) AS n FROM biz_team_badges WHERE shop_id = ? AND user_id = ? AND seen_at IS NULL', [$shop['id'], $user['id']])['n'];
    $calls = $role === 'owner'
        ? (int) row('SELECT COUNT(*) AS n FROM biz_team_calls WHERE shop_id = ? AND seen_at IS NULL', [$shop['id']])['n']
        : 0;
    return ['count' => $alerts + $badges + $calls, 'alerts' => $alerts, 'badges' => $badges, 'calls' => $calls];
}

/** Cards scanned by anyone in the shop in the last 30 minutes (the boss's clock looks at the whole shop). */
function bx_team_shop_activity(string $shopId, ?int $now = null): int
{
    return (int) row('SELECT COUNT(*) AS n FROM biz_items i JOIN biz_sessions s ON s.id = i.session_id WHERE s.shop_id = ? AND i.created_at > ?',
        [$shopId, ($now ?? time()) - 1800])['n'];
}

// ---------------------------------------------------------------- figures

/**
 * A person's figures between two times: cards scanned (and how fast),
 * sessions, sales and margin, shipments, days in the app, overtime, extra
 * tasks done, cards received.
 *
 * @return array<string, int|float|null>
 */
function bx_team_figures(string $shopId, string $userId, int $from, int $to): array
{
    $items = rows(
        'SELECT i.session_id, i.quantity, i.created_at FROM biz_items i JOIN biz_sessions s ON s.id = i.session_id'
        . ' WHERE s.shop_id = ? AND i.scanned_by = ? AND i.created_at >= ? AND i.created_at < ? ORDER BY i.session_id, i.created_at',
        [$shopId, $userId, $from, $to],
    );
    $cards = 0;
    $working = 0;
    $previous = null;
    foreach ($items as $item) {
        $cards += max(1, (int) $item['quantity']);
        if ($previous !== null && $previous['session_id'] === $item['session_id']) {
            $gap = (int) $item['created_at'] - (int) $previous['created_at'];
            if ($gap > 0 && $gap <= BX_TEAM_GAP) {
                $working += $gap;
            }
        }
        $previous = $item;
    }
    $sales = row(
        "SELECT COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(l.qty * l.unit_price_cents), 0) AS revenue,"
        . " COALESCE(SUM(l.qty * l.unit_price_cents - COALESCE(l.cost_total_cents, l.qty * l.unit_cost_cents)), 0) AS margin"
        . " FROM biz_orders o LEFT JOIN biz_order_lines l ON l.order_id = o.id"
        . " WHERE o.shop_id = ? AND o.created_by = ? AND o.placed_at >= ? AND o.placed_at < ? AND o.status NOT IN ('annullato', 'rimborsato')",
        [$shopId, $userId, $from, $to],
    );
    $count = fn (string $sql, array $params): int => (int) (row($sql, $params)['n'] ?? 0);
    $fromDay = bx_team_today($from);
    $toDay = bx_team_today($to - 1);
    return [
        'cards' => $cards,
        'scans' => count($items),
        'sessions' => $count('SELECT COUNT(*) AS n FROM biz_sessions WHERE shop_id = ? AND created_by = ? AND created_at >= ? AND created_at < ?',
            [$shopId, $userId, $from, $to]),
        // Cards an hour, over the time spent scanning (at least 5 minutes of it).
        'cards_per_hour' => $working >= 300 ? round($cards / ($working / 3600), 1) : null,
        'orders' => (int) $sales['orders'],
        'revenue_cents' => (int) $sales['revenue'],
        'margin_cents' => (int) $sales['margin'],
        'margin_pct' => (int) $sales['revenue'] > 0 ? round(100 * (int) $sales['margin'] / (int) $sales['revenue'], 1) : null,
        'shipments' => $count('SELECT COUNT(*) AS n FROM biz_orders WHERE shop_id = ? AND shipped_by = ? AND shipped_at >= ? AND shipped_at < ?',
            [$shopId, $userId, $from, $to]),
        'days' => $count('SELECT COUNT(*) AS n FROM biz_team_days WHERE shop_id = ? AND user_id = ? AND day >= ? AND day <= ?',
            [$shopId, $userId, $fromDay, $toDay]),
        'overtime_minutes' => (int) (row('SELECT COALESCE(SUM(minutes), 0) AS n FROM biz_team_overtime WHERE shop_id = ? AND user_id = ? AND day >= ? AND day <= ?',
            [$shopId, $userId, $fromDay, $toDay])['n']),
        'extra_tasks' => $count('SELECT COUNT(*) AS n FROM biz_team_tasks WHERE shop_id = ? AND user_id = ? AND extra AND done_at IS NOT NULL AND day >= ? AND day <= ?',
            [$shopId, $userId, $fromDay, $toDay]),
        'tasks_done' => $count('SELECT COUNT(*) AS n FROM biz_team_tasks WHERE shop_id = ? AND user_id = ? AND done_at IS NOT NULL AND day >= ? AND day <= ?',
            [$shopId, $userId, $fromDay, $toDay]),
        'yellow_cards' => $count("SELECT COUNT(*) AS n FROM biz_team_alerts WHERE shop_id = ? AND user_id = ? AND kind = 'giallo' AND created_at >= ? AND created_at < ?",
            [$shopId, $userId, $from, $to]),
        'red_cards' => $count("SELECT COUNT(*) AS n FROM biz_team_alerts WHERE shop_id = ? AND user_id = ? AND kind = 'rosso' AND created_at >= ? AND created_at < ?",
            [$shopId, $userId, $from, $to]),
        'coffees' => $count("SELECT COUNT(*) AS n FROM biz_team_alerts WHERE shop_id = ? AND user_id = ? AND kind = 'pausa' AND created_at >= ? AND created_at < ?",
            [$shopId, $userId, $from, $to]),
    ];
}

/**
 * Who leads each ranking in the period, among the people not under a red
 * card. Speed needs at least 100 cards to count.
 *
 * @param array<string, array<string, mixed>> $figures user id => figures
 * @param list<string> $excluded user ids out of the rankings
 * @return array<string, list<array{user_id: string, value: int|float}>>
 */
function bx_team_rankings(array $figures, array $excluded = []): array
{
    $rankings = [];
    foreach (['margin_cents', 'cards', 'cards_per_hour', 'shipments', 'tasks_done'] as $measure) {
        $list = [];
        foreach ($figures as $userId => $f) {
            if (in_array($userId, $excluded, true) || $f[$measure] === null || $f[$measure] <= 0) {
                continue;
            }
            if ($measure === 'cards_per_hour' && $f['cards'] < 100) {
                continue;
            }
            $list[] = ['user_id' => (string) $userId, 'value' => $f[$measure]];
        }
        usort($list, fn ($a, $b) => $b['value'] <=> $a['value']);
        $rankings[$measure] = $list;
    }
    return $rankings;
}

// ---------------------------------------------------------------- badges

/**
 * Every badge: what it measures (all-time figure) and the threshold.
 * Ironic ones only where the owner turned them on.
 *
 * @return array<string, array{name: string, text: string, measure: string, at: int|float, ironic: bool}>
 */
function bx_team_badges(): array
{
    $b = fn (string $name, string $text, string $measure, int|float $at, bool $ironic = false) => compact('name', 'text', 'measure', 'at', 'ironic');
    return [
        'scan_100' => $b('Occhio di falco', '100 carte scansionate', 'cards', 100),
        'scan_1000' => $b('Scanner umano', '1.000 carte scansionate', 'cards', 1000),
        'scan_10000' => $b('Leggenda del lotto', '10.000 carte scansionate', 'cards', 10000),
        'speed_300' => $b('Fulmine', '300 carte l\'ora (su almeno 100 carte)', 'cards_per_hour', 300),
        'ship_10' => $b('Postino', '10 spedizioni', 'shipments', 10),
        'ship_100' => $b('Corriere espresso', '100 spedizioni', 'shipments', 100),
        'days_20' => $b('Sempre presente', '20 giorni in negozio', 'days', 20),
        'days_100' => $b('Colonna del negozio', '100 giorni in negozio', 'days', 100),
        'margin_1000' => $b('Fiuto per l\'affare', '1.000 € di margine sulle vendite', 'margin_cents', 100000),
        'margin_10000' => $b('Re del banco', '10.000 € di margine sulle vendite', 'margin_cents', 1000000),
        'overtime_10h' => $b('Ultimo a uscire', '10 ore di straordinario', 'overtime_minutes', 600),
        'tasks_50' => $b('Agenda impeccabile', '50 compiti dell\'agenda fatti', 'tasks_done', 50),
        'extra_1' => $b('Mozzo', 'Un compito extra per il capo', 'extra_tasks', 1, true),
        'extra_5' => $b('Sguattero', '5 compiti extra per il capo', 'extra_tasks', 5, true),
        'extra_15' => $b('Spugna', '15 compiti extra per il capo', 'extra_tasks', 15, true),
        'extra_40' => $b('Lecchino d\'oro', '40 compiti extra per il capo', 'extra_tasks', 40, true),
        'coffee_10' => $b('Caffeinomane', '10 inviti al caffè dal capo', 'coffees', 10, true),
        'yellow_1' => $b('Ammonito', 'Il primo cartellino giallo', 'yellow_cards', 1, true),
    ];
}

function bx_team_ironic(string $shopId): bool
{
    return (bool) bx_setting($shopId, 'team_ironic_badges', false);
}

/**
 * Gives the badges the person has reached this month and returns
 * the new ones. Nothing new while a red card lasts.
 *
 * @return list<string>
 */
function bx_team_award(string $shopId, string $userId, ?int $now = null): array
{
    $now ??= time();
    if (bx_team_red_until($shopId, $userId, $now) !== null) {
        return [];
    }
    $all = bx_team_figures($shopId, $userId, bx_team_month_start($now), $now + 1);  // the trophy case starts again every month
    $ironic = bx_team_ironic($shopId);
    $new = [];
    foreach (bx_team_badges() as $id => $badge) {
        if (($badge['ironic'] && !$ironic) || $all[$badge['measure']] === null || $all[$badge['measure']] < $badge['at']) {
            continue;
        }
        if ($badge['measure'] === 'cards_per_hour' && $all['cards'] < 100) {
            continue;
        }
        if (run('INSERT INTO biz_team_badges (shop_id, user_id, badge, earned_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
            [$shopId, $userId, $id, $now]) > 0) {
            $new[] = $id;
        }
    }
    return $new;
}

/** @return list<array<string, mixed>> */
function bx_team_badges_out(string $shopId, string $userId): array
{
    $all = bx_team_badges();
    $out = [];
    foreach (rows('SELECT badge, earned_at, seen_at FROM biz_team_badges WHERE shop_id = ? AND user_id = ? ORDER BY earned_at, badge',
        [$shopId, $userId]) as $row) {
        if (!isset($all[$row['badge']])) {
            continue;
        }
        $out[] = ['id' => $row['badge'], 'name' => $all[$row['badge']]['name'], 'text' => $all[$row['badge']]['text'],
            'ironic' => $all[$row['badge']]['ironic'], 'earned_at' => (int) $row['earned_at'], 'new' => $row['seen_at'] === null];
    }
    return $out;
}

// ---------------------------------------------------------------- the staff side

function bx_team_alert_out(array $a): array
{
    return ['id' => $a['id'], 'kind' => $a['kind'], 'note' => $a['note'], 'created_at' => (int) $a['created_at'],
        'until_at' => $a['until_at'] === null ? null : (int) $a['until_at'], 'seen' => $a['seen_at'] !== null];
}

function bx_team_task_out(array $t): array
{
    return ['id' => $t['id'], 'user_id' => $t['user_id'], 'day' => $t['day'], 'title' => $t['title'],
        'extra' => (bool) $t['extra'], 'done' => $t['done_at'] !== null];
}

/** What a member sees of their own work. Marks today's presence and gives the badges reached. */
function bx_team_me(array $shop, array $user, string $role, ?int $now = null): array
{
    $now ??= time();
    $shopId = $shop['id'];
    bx_team_mark_day($shopId, $user['id'], $now);
    $profile = bx_team_profile($shopId, $user['id']);
    $month = bx_team_period(substr(bx_team_today($now), 0, 7));
    $new = bx_team_award($shopId, $user['id'], $now);
    $owner = row("SELECT u.email FROM biz_members m JOIN acct_users u ON u.id = m.user_id WHERE m.shop_id = ? AND m.role = 'owner'", [$shopId]);
    return [
        'staff_no' => (int) $profile['staff_no'],
        'user_id' => $user['id'],
        'role' => $role,
        'owner_email' => $owner['email'] ?? null,
        'month' => bx_team_figures($shopId, $user['id'], $month[0], $month[1]),
        'agenda' => array_map('bx_team_task_out', rows(
            'SELECT * FROM biz_team_tasks WHERE shop_id = ? AND user_id = ? AND day = ? ORDER BY extra, created_at',
            [$shopId, $user['id'], bx_team_today($now)])),
        'alerts' => array_map('bx_team_alert_out', rows(
            'SELECT * FROM biz_team_alerts WHERE shop_id = ? AND user_id = ? ORDER BY created_at DESC LIMIT 10',
            [$shopId, $user['id']])),
        'red_until' => bx_team_red_until($shopId, $user['id'], $now),
        'badges' => bx_team_badges_out($shopId, $user['id']),
        'badges_possible' => count(array_filter(bx_team_badges(), fn ($b) => !$b['ironic'] || bx_team_ironic($shopId))),
        'new_badges' => $new,
        'targets' => bx_team_targets_out($shopId, $user['id'], $now),
        'topics' => BX_TEAM_CALL_TOPICS,
        'ironic_badges' => bx_team_ironic($shopId),
        'avatar' => bx_team_avatar_of($shopId, $user['id']),
        'avatar_parts' => BX_TEAM_AVATAR,
        'boss' => $owner === null ? null : [
            'email' => $owner['email'],
            'avatar' => bx_team_avatar_of($shopId, row("SELECT user_id FROM biz_members WHERE shop_id = ? AND role = 'owner'", [$shopId])['user_id']),
        ],
        'shop_recent_scans' => bx_team_shop_activity($shopId, $now),
        'tasks_done_today' => count(array_filter(rows('SELECT done_at FROM biz_team_tasks WHERE shop_id = ? AND user_id = ? AND day = ? AND done_at IS NOT NULL',
            [$shopId, $user['id'], bx_team_today($now)]))),
    ];
}

function bx_team_seen_alert(array $shop, array $user, string $alertId): void
{
    run('UPDATE biz_team_alerts SET seen_at = COALESCE(seen_at, ?) WHERE id = ? AND shop_id = ? AND user_id = ?',
        [time(), $alertId, $shop['id'], $user['id']]);
}

function bx_team_seen_badges(array $shop, array $user): void
{
    run('UPDATE biz_team_badges SET seen_at = ? WHERE shop_id = ? AND user_id = ? AND seen_at IS NULL', [time(), $shop['id'], $user['id']]);
}

function bx_team_task_done(array $shop, array $user, string $taskId, bool $done): array
{
    $task = row('SELECT * FROM biz_team_tasks WHERE id = ? AND shop_id = ? AND user_id = ?', [$taskId, $shop['id'], $user['id']])
        ?? throw new HttpError(404, 'Task not found.');
    run('UPDATE biz_team_tasks SET done_at = ? WHERE id = ?', [$done ? time() : null, $taskId]);
    return bx_team_task_out(row('SELECT * FROM biz_team_tasks WHERE id = ?', [$taskId]) ?? $task);
}

/** "Chiama il capo": stored for the owner's page and e-mailed to the owner (answers go to the caller). */
function bx_team_call(array $shop, array $user, string $topic, string $message): array
{
    if (!isset(BX_TEAM_CALL_TOPICS[$topic])) {
        throw new HttpError(422, 'Unknown topic.', ['field' => 'topic']);
    }
    $message = mb_substr(trim($message), 0, 1000);
    $recent = (int) row('SELECT COUNT(*) AS n FROM biz_team_calls WHERE shop_id = ? AND user_id = ? AND created_at > ?',
        [$shop['id'], $user['id'], time() - 3600])['n'];
    if ($recent >= 10) {
        throw new HttpError(429, 'Too many calls in an hour.');
    }
    $id = bx_id();
    run('INSERT INTO biz_team_calls (id, shop_id, user_id, topic, message, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $user['id'], $topic, $message === '' ? null : $message, time()]);
    $owner = row("SELECT u.email FROM biz_members m JOIN acct_users u ON u.id = m.user_id WHERE m.shop_id = ? AND m.role = 'owner'", [$shop['id']]);
    if ($owner !== null && $owner['email'] !== $user['email']) {
        $no = bx_team_profile($shop['id'], $user['id'])['staff_no'];
        $text = "{$user['email']} (staff n. $no) ti chiama: " . BX_TEAM_CALL_TOPICS[$topic] . "\n\n"
            . ($message === '' ? '(nessun messaggio)' : $message)
            . "\n\nRispondi a questa email per scrivergli, oppure apri il Team nella sezione Business di Cardoscope.";
        try {
            send_email($owner['email'], "[{$shop['name']}] " . BX_TEAM_CALL_TOPICS[$topic], $text, null, $user['email'],
                ['email' => support_email(), 'name' => 'Cardoscope Business']);
        } catch (HttpError) {
            // The call is saved: the owner sees it in the Team page even if the e-mail fails.
        }
    }
    return ['id' => $id, 'topic' => $topic];
}

// ---------------------------------------------------------------- the owner side

function bx_team_alert(array $shop, array $owner, string $userId, string $kind, string $note): array
{
    if (!in_array($kind, BX_TEAM_ALERTS, true)) {
        throw new HttpError(422, 'kind must be giallo, rosso or pausa.', ['field' => 'kind']);
    }
    $member = bx_team_member($shop['id'], $userId);
    if ($member['role'] === 'owner') {
        throw new HttpError(422, 'Alerts go to the staff.', ['field' => 'user_id']);
    }
    $now = time();
    $id = bx_id();
    run('INSERT INTO biz_team_alerts (id, shop_id, user_id, kind, note, until_at, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $userId, $kind, mb_substr(trim($note), 0, 300) ?: null,
            $kind === 'rosso' ? $now + BX_TEAM_RED_HOURS * 3600 : null, $owner['id'], $now]);
    return bx_team_alert_out(row('SELECT * FROM biz_team_alerts WHERE id = ?', [$id]));
}

function bx_team_add_task(array $shop, array $owner, string $userId, string $day, string $title, bool $extra): array
{
    bx_team_member($shop['id'], $userId);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, bx_team_zone());
    if ($date === false || $date->format('Y-m-d') !== $day) {
        throw new HttpError(422, 'day must be YYYY-MM-DD.', ['field' => 'day']);
    }
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 200) {
        throw new HttpError(422, 'title is required (200 characters at most).', ['field' => 'title']);
    }
    $id = bx_id();
    run('INSERT INTO biz_team_tasks (id, shop_id, user_id, day, title, extra, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $userId, $day, $title, $extra ? 'true' : 'false', $owner['id'], time()]);
    return bx_team_task_out(row('SELECT * FROM biz_team_tasks WHERE id = ?', [$id]));
}

function bx_team_add_overtime(array $shop, array $owner, string $userId, string $day, int $minutes, string $note): void
{
    bx_team_member($shop['id'], $userId);
    if ($minutes < 1 || $minutes > 720) {
        throw new HttpError(422, 'minutes must be between 1 and 720.', ['field' => 'minutes']);
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
        throw new HttpError(422, 'day must be YYYY-MM-DD.', ['field' => 'day']);
    }
    run('INSERT INTO biz_team_overtime (id, shop_id, user_id, day, minutes, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [bx_id(), $shop['id'], $userId, $day, $minutes, mb_substr(trim($note), 0, 200) ?: null, $owner['id'], time()]);
}

/** The owner's Team page: every member with figures, rankings, calls, today's agenda. */
function bx_team_overview(array $shop, string $period, ?int $now = null): array
{
    $now ??= time();
    $current = substr(bx_team_today($now), 0, 7);
    if ($period !== $current) {  // the Team keeps only the month in progress (biz/retention.php)
        throw preg_match('/^\d{4}-\d{2}$/', $period) && $period < $current
            ? new HttpError(410, 'I dati del Team dei mesi passati si cancellano a inizio mese: presenze, straordinari e bonus sono nel riepilogo mensile in Archivio, cartella Personale.', ['field' => 'period'])
            : new HttpError(422, 'Il Team mostra solo il mese in corso.', ['field' => 'period']);
    }
    [$from, $to] = bx_team_period($period);
    $shopId = $shop['id'];
    $members = rows(
        'SELECT m.user_id, m.role, u.email FROM biz_members m JOIN acct_users u ON u.id = m.user_id WHERE m.shop_id = ? ORDER BY m.role DESC, m.created_at',
        [$shopId],
    );
    $figures = [];
    $excluded = [];
    $out = [];
    foreach ($members as $member) {
        $userId = $member['user_id'];
        $figures[$userId] = bx_team_figures($shopId, $userId, $from, $to);
        $red = bx_team_red_until($shopId, $userId, $now);
        if ($red !== null) {
            $excluded[] = $userId;
        }
        $out[] = [
            'user_id' => $userId, 'email' => $member['email'], 'role' => $member['role'],
            'staff_no' => (int) bx_team_profile($shopId, $userId)['staff_no'],
            'figures' => $figures[$userId], 'red_until' => $red, 'avatar' => bx_team_avatar_of($shopId, $userId),
            'last_day' => row('SELECT MAX(day) AS d FROM biz_team_days WHERE shop_id = ? AND user_id = ?', [$shopId, $userId])['d'],
        ];
    }
    return [
        'period' => $period,
        'members' => $out,
        'rankings' => bx_team_rankings($figures, $excluded),
        'calls' => array_map(fn ($c) => ['id' => $c['id'], 'user_id' => $c['user_id'], 'topic' => $c['topic'],
            'topic_name' => BX_TEAM_CALL_TOPICS[$c['topic']] ?? $c['topic'], 'message' => $c['message'],
            'created_at' => (int) $c['created_at'], 'seen' => $c['seen_at'] !== null],
            rows('SELECT * FROM biz_team_calls WHERE shop_id = ? ORDER BY created_at DESC LIMIT 30', [$shopId])),
        'agenda' => array_map('bx_team_task_out', rows(
            'SELECT * FROM biz_team_tasks WHERE shop_id = ? AND day = ? ORDER BY user_id, created_at', [$shopId, bx_team_today($now)])),
        'ironic_badges' => bx_team_ironic($shopId),
        'targets' => bx_team_targets_out($shopId, null, $now),
        'target_measures' => BX_TEAM_TARGET_MEASURES,
        // Is the shop busy? Cards scanned by anyone in the last 30 minutes (the
        // boss's clock in the app looks at the whole shop, never at one person).
        'shop_recent_scans' => bx_team_shop_activity($shopId, $now),
        'avatar_parts' => BX_TEAM_AVATAR,
    ];
}

/**
 * A person's card for the owner: who they are in the shop (number, e-mail,
 * role, since when, last day seen), their avatar, all-time and this year's
 * figures, cards received, and their targets. Not their badges: the trophy
 * case is theirs alone.
 */
function bx_team_member_card(array $shop, string $userId, ?int $now = null): array
{
    $now ??= time();
    $shopId = $shop['id'];
    $member = row(
        'SELECT m.user_id, m.role, m.created_at, u.email FROM biz_members m JOIN acct_users u ON u.id = m.user_id WHERE m.shop_id = ? AND m.user_id = ?',
        [$shopId, $userId],
    ) ?? throw new HttpError(404, 'Not a member of this shop.');
    return [
        'user_id' => $userId, 'email' => $member['email'], 'role' => $member['role'],
        'staff_no' => (int) bx_team_profile($shopId, $userId)['staff_no'],
        'since' => (int) $member['created_at'],
        'last_day' => row('SELECT MAX(day) AS d FROM biz_team_days WHERE shop_id = ? AND user_id = ?', [$shopId, $userId])['d'],
        'avatar' => bx_team_avatar_of($shopId, $userId),
        'targets' => bx_team_targets_out($shopId, $userId, $now),
        'month' => bx_team_figures($shopId, $userId, bx_team_month_start($now), $now + 1),  // only the month in progress is kept
        'red_until' => bx_team_red_until($shopId, $userId, $now),
    ];
}

// ---------------------------------------------------------------- targets and bonuses

/** What a target can count: the person's own figures, in the target's period. */
const BX_TEAM_TARGET_MEASURES = [
    'cards' => ['name' => 'Carte scansionate', 'unit' => 'carte'],
    'revenue_cents' => ['name' => 'Vendite registrate', 'unit' => '€'],
    'margin_cents' => ['name' => 'Margine sulle vendite', 'unit' => '€'],
    'orders' => ['name' => 'Ordini registrati', 'unit' => 'ordini'],
    'shipments' => ['name' => 'Spedizioni fatte', 'unit' => 'spedizioni'],
    'tasks_done' => ['name' => 'Compiti dell’agenda fatti', 'unit' => 'compiti'],
    'cards_per_hour' => ['name' => 'Velocità di scansione', 'unit' => 'carte all’ora'],
    'days' => ['name' => 'Giorni di presenza', 'unit' => 'giorni'],
];

/** A new target with its bonus. user_id null: one target for each member of the staff. */
function bx_team_add_target(array $shop, array $owner, array $body): array
{
    $measure = (string) ($body['measure'] ?? '');
    if (!isset(BX_TEAM_TARGET_MEASURES[$measure])) {
        throw new HttpError(422, 'Scegli che cosa conta per l’obiettivo.', ['field' => 'measure']);
    }
    $userId = isset($body['user_id']) && $body['user_id'] !== '' ? (string) $body['user_id'] : null;
    if ($userId !== null && row("SELECT 1 AS x FROM biz_members WHERE shop_id = ? AND user_id = ? AND role = 'staff'", [$shop['id'], $userId]) === null) {
        throw new HttpError(422, 'Gli obiettivi sono per lo staff del negozio.', ['field' => 'user_id']);
    }
    $money = str_ends_with($measure, '_cents');
    $threshold = $money ? (bx_imp_cents((string) ($body['threshold'] ?? '')) ?? 0) : (int) round((float) str_replace(',', '.', (string) ($body['threshold'] ?? '0')));
    if ($threshold <= 0) {
        throw new HttpError(422, 'Indica quanto bisogna raggiungere.', ['field' => 'threshold']);
    }
    $from = (string) ($body['from'] ?? '');
    $to = (string) ($body['to'] ?? '');
    foreach ([$from, $to] as $d) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || strtotime($d) === false) {
            throw new HttpError(422, 'Indica il periodo con le date di inizio e fine.', ['field' => 'period']);
        }
    }
    if ($to < $from) {
        throw new HttpError(422, 'La fine del periodo viene prima dell’inizio.', ['field' => 'period']);
    }
    if (substr($from, 0, 7) !== substr($to, 0, 7) || substr($from, 0, 7) < substr(bx_team_today(), 0, 7)) {
        throw new HttpError(422, 'Un obiettivo sta dentro un mese, questo o uno dei prossimi: a inizio mese i dati del Team si cancellano.', ['field' => 'period']);
    }
    $bonus = (string) business_text($body, 'bonus', 120, false);
    if ($bonus === '') {
        throw new HttpError(422, 'Scrivi il bonus (per esempio “Buono da 50 €”).', ['field' => 'bonus']);
    }
    $id = bx_id();
    run('INSERT INTO biz_team_targets (id, shop_id, user_id, measure, threshold, day_from, day_to, bonus, note, created_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $shop['id'], $userId, $measure, $threshold, $from, $to, $bonus, business_text($body, 'note', 300, false) ?: null, $owner['id'], time()]);
    return bx_team_targets_out($shop['id'], null, time(), $id)[0];
}

/**
 * Targets with their progress. $userId: what that person sees (their own and
 * the team's targets, their own progress); null: what the owner sees (each
 * person's progress). $only: one target.
 */
function bx_team_targets_out(string $shopId, ?string $userId, ?int $now = null, ?string $only = null): array
{
    $now ??= time();
    $zone = bx_team_zone();
    $staff = array_column(rows("SELECT user_id FROM biz_members WHERE shop_id = ? AND role = 'staff' ORDER BY created_at", [$shopId]), 'user_id');
    $where = 'shop_id = ?';
    $params = [$shopId];
    if ($userId !== null) {
        $where .= ' AND (user_id IS NULL OR user_id = ?)';
        $params[] = $userId;
    }
    if ($only !== null) {
        $where .= ' AND id = ?';
        $params[] = $only;
    }
    $out = [];
    foreach (rows("SELECT * FROM biz_team_targets WHERE $where ORDER BY day_to DESC, created_at DESC LIMIT 100", $params) as $t) {
        $from = (new DateTimeImmutable($t['day_from'], $zone))->getTimestamp();
        $to = (new DateTimeImmutable($t['day_to'], $zone))->modify('+1 day')->getTimestamp();
        $people = $userId !== null ? [$userId] : ($t['user_id'] !== null ? [$t['user_id']] : $staff);
        $given = array_column(rows('SELECT user_id, given_at FROM biz_team_target_bonuses WHERE target_id = ?', [$t['id']]), 'given_at', 'user_id');
        $progress = [];
        foreach ($people as $person) {
            $value = bx_team_figures($shopId, $person, $from, min($to, $now + 1))[$t['measure']] ?? 0;
            $progress[] = ['user_id' => $person, 'value' => $value ?? 0, 'reached' => ($value ?? 0) >= (int) $t['threshold'],
                'bonus_given_at' => isset($given[$person]) ? (int) $given[$person] : null];
        }
        $out[] = [
            'id' => $t['id'], 'user_id' => $t['user_id'], 'measure' => $t['measure'], 'measure_name' => BX_TEAM_TARGET_MEASURES[$t['measure']]['name'] ?? $t['measure'],
            'unit' => BX_TEAM_TARGET_MEASURES[$t['measure']]['unit'] ?? '', 'threshold' => (int) $t['threshold'],
            'from' => $t['day_from'], 'to' => $t['day_to'], 'bonus' => $t['bonus'], 'note' => $t['note'],
            'state' => $now < $from ? 'futuro' : ($now >= $to ? 'chiuso' : 'in_corso'),
            'progress' => $progress,
        ];
    }
    return $out;
}

/** The owner notes that a bonus was given (or takes the note back). */
function bx_team_target_bonus(array $shop, array $owner, string $targetId, string $userId, bool $given): array
{
    $t = row('SELECT * FROM biz_team_targets WHERE id = ? AND shop_id = ?', [$targetId, $shop['id']]) ?? throw new HttpError(404, 'Obiettivo non trovato.');
    if ($t['user_id'] !== null && $t['user_id'] !== $userId) {
        throw new HttpError(422, 'Questo obiettivo è di un’altra persona.', ['field' => 'user_id']);
    }
    if ($given) {
        run('INSERT INTO biz_team_target_bonuses (target_id, user_id, given_at, given_by) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
            [$targetId, $userId, time(), $owner['id']]);
    } else {
        run('DELETE FROM biz_team_target_bonuses WHERE target_id = ? AND user_id = ?', [$targetId, $userId]);
    }
    return bx_team_targets_out($shop['id'], null, time(), $targetId)[0];
}

// ---------------------------------------------------------------- routes

function bx_team_route(string $method, string $p): bool
{
    $id = '([0-9a-f]{24})';
    $m = [];
    $is = function (string $verb, string $pattern) use ($method, $p, &$m): bool {
        return $method === $verb && (bool) preg_match("~^$pattern$~", $p, $m);
    };
    if (!str_starts_with($p, '/team')) {
        return false;
    }
    if ($is('GET', '/team/me')) {
        [$user, $shop, $role] = business_member();
        json_answer(200, bx_team_me($shop, $user, $role));
    }
    if ($is('GET', '/team/notifications')) {
        [$user, $shop, $role] = business_member();
        json_answer(200, bx_team_notifications($shop, $user, $role));
    }
    if ($is('PUT', '/team/me/avatar')) {
        [$user, $shop] = business_member();
        json_answer(200, ['avatar' => bx_team_save_avatar($shop, $user, json_body()['avatar'] ?? null)]);
    }
    if ($is('POST', "/team/alerts/$id/seen")) {
        [$user, $shop] = business_member();
        bx_team_seen_alert($shop, $user, $m[1]);
        json_answer(204);
    }
    if ($is('POST', '/team/badges/seen')) {
        [$user, $shop] = business_member();
        bx_team_seen_badges($shop, $user);
        json_answer(204);
    }
    if ($is('POST', "/team/tasks/$id/done")) {
        [$user, $shop] = business_member();
        json_answer(200, bx_team_task_done($shop, $user, $m[1], (bool) (json_body()['done'] ?? true)));
    }
    if ($is('POST', '/team/calls')) {
        [$user, $shop] = business_member();
        $body = json_body();
        json_answer(201, bx_team_call($shop, $user, (string) ($body['topic'] ?? ''), (string) ($body['message'] ?? '')));
    }
    // The owner from here on.
    if ($is('GET', '/team')) {
        [, $shop] = business_member(true);
        json_answer(200, bx_team_overview($shop, (string) ($_GET['period'] ?? substr(bx_team_today(), 0, 7))));
    }
    if ($is('GET', '/team/members/([0-9A-Za-z]{8,64})')) {
        [, $shop] = business_member(true);
        json_answer(200, bx_team_member_card($shop, $m[1]));
    }
    if ($is('POST', '/team/alerts')) {
        [$owner, $shop] = business_member(true);
        $body = json_body();
        json_answer(201, bx_team_alert($shop, $owner, (string) ($body['user_id'] ?? ''), (string) ($body['kind'] ?? ''), (string) ($body['note'] ?? '')));
    }
    if ($is('POST', '/team/tasks')) {
        [$owner, $shop] = business_member(true);
        $body = json_body();
        json_answer(201, bx_team_add_task($shop, $owner, (string) ($body['user_id'] ?? ''), (string) ($body['day'] ?? bx_team_today()),
            (string) ($body['title'] ?? ''), (bool) ($body['extra'] ?? false)));
    }
    if ($is('DELETE', "/team/tasks/$id")) {
        [, $shop] = business_member(true);
        run('DELETE FROM biz_team_tasks WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]);
        json_answer(204);
    }
    if ($is('POST', '/team/overtime')) {
        [$owner, $shop] = business_member(true);
        $body = json_body();
        bx_team_add_overtime($shop, $owner, (string) ($body['user_id'] ?? ''), (string) ($body['day'] ?? bx_team_today()),
            (int) ($body['minutes'] ?? 0), (string) ($body['note'] ?? ''));
        json_answer(204);
    }
    if ($is('POST', "/team/calls/$id/seen")) {
        [, $shop] = business_member(true);
        run('UPDATE biz_team_calls SET seen_at = COALESCE(seen_at, ?) WHERE id = ? AND shop_id = ?', [time(), $m[1], $shop['id']]);
        json_answer(204);
    }
    if ($is('POST', '/team/targets')) {
        [$owner, $shop] = business_member(true);
        json_answer(201, bx_team_add_target($shop, $owner, json_body()));
    }
    if ($is('DELETE', "/team/targets/$id")) {
        [, $shop] = business_member(true);
        run('DELETE FROM biz_team_targets WHERE id = ? AND shop_id = ?', [$m[1], $shop['id']]);
        json_answer(204);
    }
    if ($is('POST', "/team/targets/$id/bonus")) {
        [$owner, $shop] = business_member(true);
        $body = json_body();
        json_answer(200, bx_team_target_bonus($shop, $owner, $m[1], (string) ($body['user_id'] ?? ''), (bool) ($body['given'] ?? true)));
    }
    if ($is('PUT', '/team/settings')) {
        [, $shop] = business_member(true);
        bx_set_setting($shop['id'], 'team_ironic_badges', (bool) (json_body()['ironic_badges'] ?? false));
        json_answer(200, ['ironic_badges' => bx_team_ironic($shop['id'])]);
    }
    throw new HttpError(404, 'Not found.');
}
