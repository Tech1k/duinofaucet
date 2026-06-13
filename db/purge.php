<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2020-2026 Tech1k

/**
 * purge.php: data-retention / privacy purge. Run from cron (CLI only).
 *
 *   # daily at 04:00
 *   0 4 * * *  /usr/bin/php /var/www/faucet/db/purge.php >> /var/log/duinofaucet-purge.log 2>&1
 *
 * Deletes old raw payout rows to minimise retained user data (wallet usernames,
 * IP hashes), while keeping the table fully functional. For each coin it keeps:
 *
 *   - every row within the rate-limit safety window (RETAIN_DAYS), so the
 *     12-hour rate-limit check can never be defeated by purging, AND
 *   - the most recent DISPLAY_ROWS rows, so the "recent transactions" table
 *     stays populated even on a quiet day (your "don't purge below 25" rule).
 *
 * Cumulative totals live in `counters` (never touched here) and per-day history
 * lives in `daily_stats` (refreshed below before deleting), so deleting raw rows
 * does NOT affect the headline stats or the 30-day chart.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("This script may only be run from the command line.\n");
}

require __DIR__ . '/../config.php';

// Keep at least this many days of raw rows. Must comfortably exceed the 12h
// rate-limit window; 2 days gives margin for clock skew / long-running claims.
const RETAIN_DAYS  = 2;
// Always keep at least this many of the most recent rows for the display table.
const DISPLAY_ROWS = 25;

$db_file = $db_file ?? 'db/duinofaucet.db'; // path from config.php (web-root-relative)
$db_path = dirname(__DIR__) . '/' . $db_file; // dirname(__DIR__) is the web root
$db = new SQLite3($db_path);
$db->busyTimeout(10000);
$db->enableExceptions(true);

$cutoff = date('Y-m-d H:i:s', strtotime('-' . RETAIN_DAYS . ' days'));
// The calendar day OF the cutoff is only partially retained (rows before the cutoff
// time are deleted below), so it must NOT be recomputed from raw. Only days strictly
// after it are fully intact and safe to refresh.
$cutoff_day = date('Y-m-d', strtotime('-' . RETAIN_DAYS . ' days'));

$tables = array('DUCO' => 'duco_payouts', 'XMG' => 'magi_payouts');

$db->exec('BEGIN IMMEDIATE');
try {
    foreach ($tables as $coin => $table) {
        // 1. Refresh daily_stats only for days that are fully retained (strictly after
        //    the cutoff day). The live code already wrote each day's totals as it went,
        //    so this is just a backstop. Recomputing the cutoff day (or older) would
        //    undercount it from the rows that survive deletion, so we skip those.
        $stmt = $db->prepare(
            "INSERT OR REPLACE INTO daily_stats (date, coin, claims, amount_sent, unique_users)
             SELECT substr(timestamp, 1, 10) AS d,
                    :coin,
                    COUNT(*),
                    COALESCE(SUM(payout_amount), 0),
                    COUNT(DISTINCT payout_address)
             FROM {$table}
             WHERE payout_amount > 0 AND transaction_id IS NOT NULL
               AND substr(timestamp, 1, 10) > :cutoff_day
             GROUP BY substr(timestamp, 1, 10)"
        );
        $stmt->bindValue(':coin', $coin, SQLITE3_TEXT);
        $stmt->bindValue(':cutoff_day', $cutoff_day, SQLITE3_TEXT);
        $stmt->execute();

        // 2. Delete rows older than the retention window, except the most recent
        //    DISPLAY_ROWS (keeps the recent-transactions table alive).
        $stmt = $db->prepare(
            "DELETE FROM {$table}
             WHERE timestamp < :cutoff
               AND id NOT IN (SELECT id FROM {$table} ORDER BY id DESC LIMIT :keep)"
        );
        $stmt->bindValue(':cutoff', $cutoff, SQLITE3_TEXT);
        $stmt->bindValue(':keep', DISPLAY_ROWS, SQLITE3_INTEGER);
        $stmt->execute();

        $deleted = $db->changes();
        echo date('c') . " {$coin}: purged {$deleted} rows older than {$cutoff}.\n";
    }
    $db->exec('COMMIT');
} catch (Exception $e) {
    $db->exec('ROLLBACK');
    fwrite(STDERR, date('c') . " purge failed, rolled back: " . $e->getMessage() . "\n");
    exit(1);
}

$db->close();
