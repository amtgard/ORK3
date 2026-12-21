#!/usr/bin/env php
<?php

/**
 * Digital waivers: daily expiry sweep and SmartWaiver reconcile
 * (docs/superpowers/specs/2026-12-21-digital-waivers-design.md §11).
 *
 * Expires waivers whose date has passed (and sends the matching bell
 * notifications), then pulls recent SmartWaiver waivers for every configured
 * kingdom to catch any a webhook missed. Both steps are idempotent, so running
 * it more often is harmless. The MyAmtgard alert is computed at read time, so a
 * missed run leaves only the legacy flag and the bell stale. Cron, daily at
 * 03:17 Central:
 *
 *     # /etc/cron.d/ork-waiver-sweep
 *     17 3 * * * www-data /usr/bin/php /var/www/ORK3/bin/waiver-sweep.php >> /var/log/ork-waiver-sweep.log 2>&1
 *
 * CLI only: bin/ sits under the web docroot, and an anonymous GET must not be
 * able to run the sweep.
 */

if ('cli' !== PHP_SAPI) {
    header('HTTP/1.1 404 Not Found');
    exit(1);
}

// The site config reads $_SERVER['HTTP_HOST'] for its URL constants; a CLI run
// has none. Nothing here builds a URL for a browser, so any well-formed value will do.
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (getenv('HTTP_HOST') ?: 'localhost');
}

require_once dirname(__DIR__) . '/startup.php';

$expiry = Waiver::sweepExpiry(date('Y-m-d'));
$recon = Waiver::reconcileAll(time());

$stamp = date('Y-m-d H:i:s');
$created = 0;
$errors = 0;
foreach ($recon as $r) {
    $created += (int) $r['Created'];
    $errors += $r['Error'] !== null ? 1 : 0;
}
fprintf(
    STDOUT,
    "[%s] waiver-sweep expired=%d notified=%d recomputed=%d kingdoms=%d created=%d errors=%d\n",
    $stamp,
    $expiry['Expired'],
    $expiry['Notified'],
    $expiry['Recomputed'],
    count($recon),
    $created,
    $errors
);
foreach ($recon as $r) {
    if ($r['Created'] > 0 || $r['Unmatched'] > 0 || $r['Error'] !== null) {
        fprintf(
            STDOUT,
            "[%s] kingdom=%d fetched=%d created=%d unmatched=%d%s\n",
            $stamp,
            $r['KingdomId'],
            $r['Fetched'],
            $r['Created'],
            $r['Unmatched'],
            $r['Error'] !== null ? ' error=' . $r['Error'] : ''
        );
    }
}
exit(0);
