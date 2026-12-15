<?php
// Cardoscope Business worker: what can't wait for a request.
//   - delivers the queued changes to the shops' management databases (retries)
//   - sends new quantities to eBay
//   - every 5 minutes: new eBay orders, inquiries, returns and payment disputes; new CardTrader orders
//   - every 10 minutes: the numbers of published social posts
//   - every hour: the shops' backups that are due (biz/archive.php); the rows of files imported 30 days ago
//   - every 5 minutes: the Team's monthly deletion, when due (biz/retention.php)
//
//   php bin/worker.php            runs forever (the "account-worker" container)
//   php bin/worker.php --once     one round (cron, tests)
declare(strict_types=1);

require __DIR__ . '/../src/lib.php';
require __DIR__ . '/../src/business.php';

$once = in_array('--once', $argv, true);
$lastEbay = 0;
$lastSocial = 0;
$lastBackup = 0;
$lastPurge = 0;
do {
    $started = time();
    try {
        $delivered = bx_deliver(null, 20000);
        $jobs = bx_run_channel_jobs();
        if ($once || time() - $lastEbay >= 300) {
            foreach (rows("SELECT c.*, s.id AS sid FROM biz_channels c JOIN biz_shops s ON s.id = c.shop_id WHERE c.platform = 'ebay' AND c.status = 'collegato'") as $channel) {
                $shop = row('SELECT * FROM biz_shops WHERE id = ?', [$channel['shop_id']]);
                try {
                    bx_ebay_sync_orders($shop, $channel);
                    bx_ebay_sync_disputes($shop, bx_channel($shop['id'], 'ebay'));
                } catch (Throwable $e) {
                    run('UPDATE biz_channels SET last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 300), $channel['id']]);
                }
            }
            foreach (rows("SELECT c.* FROM biz_channels c WHERE c.platform = 'cardtrader' AND c.status = 'collegato'") as $channel) {
                $shop = row('SELECT * FROM biz_shops WHERE id = ?', [$channel['shop_id']]);
                try {
                    bx_ct_sync_orders($shop, $channel);
                } catch (Throwable $e) {
                    run('UPDATE biz_channels SET last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 300), $channel['id']]);
                }
            }
            $lastEbay = time();
        }
        if ($once || time() - $lastPurge >= 300) {
            $purged = bx_team_purges_due();
            if ($purged > 0) {
                echo date('c'), " dati del Team cancellati (inizio mese): $purged negozi\n";
            }
            $lastPurge = time();
        }
        if ($once || time() - $lastBackup >= 3600) {
            $forgotten = bx_import_forget_old();
            if ($forgotten > 0) {
                echo date('c'), " file d'inventario dimenticati dopo 30 giorni: $forgotten\n";
            }
            $backups = bx_backups_due();
            if ($backups > 0) {
                echo date('c'), " backup dei negozi: $backups\n";
            }
            $lastBackup = time();
        }
        if ($once || time() - $lastSocial >= 600) {
            bx_social_refresh();
            $lastSocial = time();
        }
        if ($delivered['sent'] + $delivered['failed'] + $jobs > 0) {
            echo date('c'), " gestionale: {$delivered['sent']} inviati, {$delivered['failed']} rimandati; eBay quantità: $jobs\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, date('c') . ' worker: ' . $e->getMessage() . "\n");
    }
    if (!$once) {
        sleep(max(1, 15 - (time() - $started)));
    }
} while (!$once);
