<?php
// Cardoscope Business: how long the Team keeps what it records about people.
//
// The Team shows only the month in progress. At the start of every month the
// data of the months before are deleted: days in the shop, overtime, agenda,
// calls, cards and coffees, the trophy case, the targets that ended, and who
// scanned which card. When the 1st is a holiday (a Sunday or an Italian
// national holiday) the deletion waits until 19:00 of the next working day
// (Saturdays are working days for a shop).
//
// What the law asks to keep stays, outside the Team: before deleting, the
// month's days of presence, overtime and targets with their bonuses go into
// the shop's archive (folder Personale, kept 5 years like the Libro Unico del
// Lavoro they feed), for the owner and the payroll consultant. The shop's
// documents (sales, stock moves, orders) keep who made them: they are the
// shop's records, not a measure of people, and the Team no longer reads them
// for past months.
declare(strict_types=1);

/** Years the monthly summary of presence, overtime and bonuses is kept (as the Libro Unico del Lavoro). */
const BX_TEAM_SUMMARY_YEARS = 5;
/** When the deletion runs on a working day that follows a holiday 1st. */
const BX_TEAM_PURGE_HOUR = 19;

/** Midnight of the first day of the month $now falls in (shop time). */
function bx_team_month_start(?int $now = null): int
{
    return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(bx_team_zone())->modify('first day of this month')->setTime(0, 0)->getTimestamp();
}

/** Italian national holidays of a year, as YYYY-MM-DD (Easter Monday included; the local patron saint is not). */
function bx_it_holidays(int $year): array
{
    // Easter Sunday (anonymous Gregorian algorithm).
    $a = $year % 19;
    $b = intdiv($year, 100);
    $c = $year % 100;
    $d = intdiv($b, 4);
    $e = $b % 4;
    $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4);
    $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31);
    $day = (($h + $l - 7 * $m + 114) % 31) + 1;
    $easterMonday = (new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)))->modify('+1 day')->format('Y-m-d');
    $fixed = ['01-01', '01-06', '04-25', '05-01', '06-02', '08-15', '11-01', '12-08', '12-25', '12-26'];
    return [...array_map(fn ($md) => "$year-$md", $fixed), $easterMonday];
}

/** A day the shop works: not a Sunday, not a national holiday. */
function bx_it_working_day(DateTimeImmutable $day): bool
{
    return $day->format('N') !== '7' && !in_array($day->format('Y-m-d'), bx_it_holidays((int) $day->format('Y')), true);
}

/**
 * When the data of the months before $year-$month are deleted: midnight of
 * the 1st if it is a working day, otherwise 19:00 of the first working day after.
 */
function bx_team_purge_at(int $year, int $month): int
{
    $first = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00', $year, $month), bx_team_zone());
    if (bx_it_working_day($first)) {
        return $first->getTimestamp();
    }
    $day = $first->modify('+1 day');
    while (!bx_it_working_day($day)) {
        $day = $day->modify('+1 day');
    }
    return $day->setTime(BX_TEAM_PURGE_HOUR, 0)->getTimestamp();
}

/**
 * The worker: every shop whose deletion for this month is due and not done
 * yet. Returns the shops done.
 */
function bx_team_purges_due(?int $now = null): int
{
    $now ??= time();
    $local = (new DateTimeImmutable('@' . $now))->setTimezone(bx_team_zone());
    $month = $local->format('Y-m');
    if ($now < bx_team_purge_at((int) $local->format('Y'), (int) $local->format('n'))) {
        return 0;
    }
    $done = 0;
    foreach (rows('SELECT * FROM biz_shops') as $shop) {
        if (bx_setting($shop['id'], 'team_purged_month', null) === $month) {
            continue;
        }
        try {
            bx_tx(fn () => bx_team_purge($shop, bx_team_month_start($now), $now));
            $done++;
        } catch (Throwable $e) {
            error_log("[cardoscope] team purge {$shop['id']}: " . $e->getMessage());
        }
    }
    return $done;
}

/**
 * Deletes the Team's data from before $cutoff (the start of this month),
 * after putting the month's presence, overtime and targets in the archive.
 * Returns what was deleted, and the summary's number in the archive.
 */
function bx_team_purge(array $shop, int $cutoff, ?int $now = null): array
{
    $now ??= time();
    $shopId = $shop['id'];
    $zone = bx_team_zone();
    $cutDay = (new DateTimeImmutable('@' . $cutoff))->setTimezone($zone)->format('Y-m-d');
    $summary = bx_team_summary($shop, $cutoff, $cutDay, $now);
    $deleted = [
        'days' => run('DELETE FROM biz_team_days WHERE shop_id = ? AND day < ?', [$shopId, $cutDay]),
        'overtime' => run('DELETE FROM biz_team_overtime WHERE shop_id = ? AND day < ?', [$shopId, $cutDay]),
        'tasks' => run('DELETE FROM biz_team_tasks WHERE shop_id = ? AND day < ?', [$shopId, $cutDay]),
        'calls' => run('DELETE FROM biz_team_calls WHERE shop_id = ? AND created_at < ?', [$shopId, $cutoff]),
        // A red card still running stays until it ends; it goes at the next deletion.
        'alerts' => run('DELETE FROM biz_team_alerts WHERE shop_id = ? AND created_at < ? AND (until_at IS NULL OR until_at < ?)', [$shopId, $cutoff, $now]),
        'badges' => run('DELETE FROM biz_team_badges WHERE shop_id = ? AND earned_at < ?', [$shopId, $cutoff]),
        'targets' => run('DELETE FROM biz_team_targets WHERE shop_id = ? AND day_to < ?', [$shopId, $cutDay]),
        'scans' => run('UPDATE biz_items SET scanned_by = NULL WHERE scanned_by IS NOT NULL AND created_at < ?
                        AND session_id IN (SELECT id FROM biz_sessions WHERE shop_id = ?)', [$cutoff, $shopId]),
    ];
    $month = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m');
    bx_set_setting($shopId, 'team_purged_month', $month);
    bx_set_setting($shopId, 'team_purged_at', $now);
    return ['deleted' => $deleted, 'summary' => $summary];
}

/**
 * The summary kept by law before the deletion: per person, the days in the
 * shop, the overtime, and each target with its result and bonus. Into the
 * archive (folder Personale) as a CSV; null when there is nothing to keep.
 */
function bx_team_summary(array $shop, int $cutoff, string $cutDay, int $now, ?string $only = null, ?string $onlyEmail = null): ?int
{
    $shopId = $shop['id'];
    $people = $only !== null && $onlyEmail !== null ? [$only => $onlyEmail] : [];
    $who = $only !== null ? ' AND user_id = ?' : '';
    $args = fn (array $a) => $only !== null ? [...$a, $only] : $a;
    $email = function (string $userId) use (&$people): string {
        return $people[$userId] ??= (row('SELECT email FROM acct_users WHERE id = ?', [$userId])['email'] ?? 'account cancellato');
    };
    $lines = [];
    foreach (rows("SELECT user_id, day FROM biz_team_days WHERE shop_id = ? AND day < ?$who ORDER BY user_id, day", $args([$shopId, $cutDay])) as $d) {
        $lines[] = [$email($d['user_id']), $d['day'], 'Presenza', '', '', ''];
    }
    foreach (rows("SELECT user_id, day, minutes, note FROM biz_team_overtime WHERE shop_id = ? AND day < ?$who ORDER BY user_id, day", $args([$shopId, $cutDay])) as $o) {
        $lines[] = [$email($o['user_id']), $o['day'], 'Straordinario', sprintf('%d:%02d', intdiv((int) $o['minutes'], 60), (int) $o['minutes'] % 60), $o['note'] ?? '', ''];
    }
    $staff = array_column(rows("SELECT user_id FROM biz_members WHERE shop_id = ? AND role = 'staff'", [$shopId]), 'user_id');
    $zone = bx_team_zone();
    $targets = $only === null
        ? rows('SELECT * FROM biz_team_targets WHERE shop_id = ? AND day_to < ? ORDER BY day_to', [$shopId, $cutDay])
        : rows('SELECT * FROM biz_team_targets WHERE shop_id = ? AND day_from < ? AND (user_id IS NULL OR user_id = ?) ORDER BY day_to', [$shopId, $cutDay, $only]);
    foreach ($targets as $t) {
        $from = (new DateTimeImmutable($t['day_from'], $zone))->getTimestamp();
        $to = (new DateTimeImmutable($t['day_to'], $zone))->modify('+1 day')->getTimestamp();
        $given = array_column(rows('SELECT user_id, given_at FROM biz_team_target_bonuses WHERE target_id = ?', [$t['id']]), 'given_at', 'user_id');
        foreach ($only !== null ? [$only] : ($t['user_id'] !== null ? [$t['user_id']] : array_unique([...$staff, ...array_keys($given)])) as $person) {
            $value = bx_team_figures($shopId, $person, $from, $to)[$t['measure']] ?? 0;
            $money = str_ends_with($t['measure'], '_cents');
            $show = fn ($v) => $money ? number_format(((int) $v) / 100, 2, ',', '.') . ' €' : (string) $v;
            $what = (BX_TEAM_TARGET_MEASURES[$t['measure']]['name'] ?? $t['measure']) . " {$t['day_from']} – {$t['day_to']}: " . $show($value) . ' su ' . $show((int) $t['threshold']);
            $lines[] = [$email($person), $t['day_to'], 'Obiettivo', ($value ?? 0) >= (int) $t['threshold'] ? 'raggiunto' : 'non raggiunto', $what,
                $t['bonus'] . (isset($given[$person]) ? ' – dato il ' . (new DateTimeImmutable('@' . $given[$person]))->setTimezone($zone)->format('Y-m-d') : '')];
        }
    }
    if ($lines === []) {
        return null;
    }
    usort($lines, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
    $h = fopen('php://temp', 'w+');
    fwrite($h, "\xEF\xBB\xBF");
    fputcsv($h, ['Persona', 'Giorno', 'Voce', 'Ore o esito', 'Dettaglio', 'Bonus'], ';', '"', '');
    foreach ($lines as $l) {
        fputcsv($h, $l, ';', '"', '');
    }
    rewind($h);
    $csv = (string) stream_get_contents($h);
    $last = (new DateTimeImmutable('@' . $cutoff))->setTimezone($zone)->modify('-1 day');
    $months = ['', 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
    $label = $months[(int) $last->format('n')] . ' ' . $last->format('Y');
    $title = "Presenze, straordinari e bonus – $label";
    $fileName = 'presenze-' . $last->format('Y-m') . '.csv';
    if ($only !== null) {  // someone leaving the shop: their summary up to today
        $title = 'Presenze, straordinari e bonus – ' . ($people[$only] ?? 'persona') . ' – fino al ' . $last->format('d/m/Y');
        $fileName = 'presenze-' . preg_replace('/[^a-z0-9]+/', '-', strtolower(strtok($people[$only] ?? 'persona', '@'))) . '-' . $last->format('Y-m-d') . '.csv';
    }
    $file = bx_file_store($shopId, null, [
        'folder' => 'personale', 'kind' => 'presenze_mese',
        'title' => $title,
        'file_name' => $fileName,
        'retain_until' => $last->modify('last day of december')->modify('+' . BX_TEAM_SUMMARY_YEARS . ' years')->format('Y-m-d'),
    ], $csv);
    return (int) $file['number'];
}

/**
 * Someone leaves the shop (removed by the owner, leaves, or deletes their
 * account): their summary up to today goes to the archive first, for the last
 * payslip, then their Team data are deleted at once and their scans no longer
 * say who made them. Returns the summary's number in the archive, or null.
 */
function bx_team_person_leaves(array $shop, string $userId, string $email, ?int $now = null): ?int
{
    $now ??= time();
    $shopId = $shop['id'];
    $tomorrow = (new DateTimeImmutable('@' . $now))->setTimezone(bx_team_zone())->modify('+1 day')->setTime(0, 0);
    $summary = bx_team_summary($shop, $tomorrow->getTimestamp(), $tomorrow->format('Y-m-d'), $now, $userId, $email);
    foreach (['biz_team_days', 'biz_team_overtime', 'biz_team_tasks', 'biz_team_alerts', 'biz_team_calls', 'biz_team_badges', 'biz_team_profiles', 'biz_team_targets'] as $table) {
        run("DELETE FROM $table WHERE shop_id = ? AND user_id = ?", [$shopId, $userId]);
    }
    run('DELETE FROM biz_team_target_bonuses WHERE user_id = ? AND target_id IN (SELECT id FROM biz_team_targets WHERE shop_id = ?)', [$userId, $shopId]);
    run('UPDATE biz_items SET scanned_by = NULL WHERE scanned_by = ? AND session_id IN (SELECT id FROM biz_sessions WHERE shop_id = ?)', [$userId, $shopId]);
    return $summary;
}
