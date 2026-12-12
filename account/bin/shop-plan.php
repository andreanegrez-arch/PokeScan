<?php
// Cardoscope Business: a shop's plan by hand, until the subscription exists.
// Pro lets the owner invite staff (BUSINESS_PRO_MEMBERS people, 5 by default).
//
//   php bin/shop-plan.php list
//   php bin/shop-plan.php pro  <owner e-mail | shop id> [YYYY-MM-DD]   Pro, until that day (included) or with no end
//   php bin/shop-plan.php free <owner e-mail | shop id>                back to the free plan
//
// On the server:
//   docker compose -f docker-compose.prod.yml exec -T account php /var/www/bin/shop-plan.php list
declare(strict_types=1);

require_once __DIR__ . '/../src/lib.php';
require_once __DIR__ . '/../src/business.php';

function shop_plan_line(array $shop): string
{
    $until = $shop['plan_until'] === null ? '' : ' until ' . date('Y-m-d', (int) $shop['plan_until'] - 1);
    $effective = business_plan($shop) === $shop['plan'] ? '' : ' (expired: free)';
    return sprintf('%s  %-28s %s%s%s', $shop['id'], mb_strimwidth((string) $shop['name'], 0, 28, '…'),
        $shop['plan'], $until, $effective);
}

/** @param list<string> $args */
function shop_plan_main(array $args): int
{
    $command = $args[0] ?? '';
    if ($command === 'list') {
        $shops = business_shops_overview();
        foreach ($shops as $shop) {
            echo shop_plan_line($shop), '  owner ', $shop['owner'] ?? '?', ', members: ', $shop['members'], "\n";
        }
        echo count($shops), " shops\n";
        return 0;
    }
    if (!in_array($command, ['pro', 'free'], true) || !isset($args[1])) {
        fwrite(STDERR, "Use: list | pro <owner e-mail or shop id> [YYYY-MM-DD] | free <owner e-mail or shop id>\n");
        return 2;
    }
    $shop = business_find_shop($args[1]);
    if ($shop === null) {
        fwrite(STDERR, "No shop for {$args[1]} (an owner's e-mail or a shop id; see: list)\n");
        return 1;
    }
    $until = null;
    if ($command === 'pro' && isset($args[2])) {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $args[2], new DateTimeZone('Europe/Rome'));
        if ($day === false || $day->format('Y-m-d') !== $args[2]) {
            fwrite(STDERR, "The end must be a day like 2027-03-31\n");
            return 2;
        }
        $until = $day->modify('+1 day')->getTimestamp();  // the whole last day included
    }
    try {
        $shop = business_set_plan($shop, $command, $until);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 2;
    }
    echo shop_plan_line($shop), "\n";
    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    date_default_timezone_set('Europe/Rome');
    exit(shop_plan_main(array_slice($argv, 1)));
}
