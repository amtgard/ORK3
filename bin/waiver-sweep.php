#!/usr/bin/env php
<?php

/**
 * Digital waivers: OPTIONAL, MANUALLY RUN provider reconciliation
 * (docs/superpowers/specs/2026-12-21-digital-waivers-design.md §17.6).
 *
 * Asks each kingdom's waiver provider (SmartWaiver, WaiverForever) for recent
 * waivers a webhook may have missed and re-checks stored waivers for provider
 * revocations. It is not scheduled and nothing depends on it: expiry is read
 * from ork_mundane.waiver_expires at read time, and officers have "Sync now"
 * buttons that do the same work. Idempotent, so running it more often is
 * harmless.
 *
 * CLI only: bin/ sits under the web docroot, and an anonymous GET must not be
 * able to run it.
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

$recon = Waiver::reconcileAll(time());

$stamp = date('Y-m-d H:i:s');
$created = 0;
$revoked = 0;
$expired = 0;
$errors = 0;
foreach ($recon as $r) {
    $created += (int) $r['Created'];
    $revoked += (int) $r['Revoked'];
    $expired += (int) $r['Expired'];
    $errors += $r['Error'] !== null ? 1 : 0;
}
fprintf(
    STDOUT,
    "[%s] waiver-reconcile kingdoms=%d created=%d revoked=%d expired=%d errors=%d\n",
    $stamp,
    count($recon),
    $created,
    $revoked,
    $expired,
    $errors
);
foreach ($recon as $r) {
    if ($r['Created'] > 0 || $r['Unmatched'] > 0 || $r['Revoked'] > 0 || $r['Expired'] > 0 || ($r['Errors'] ?? 0) > 0 || $r['Error'] !== null) {
        fprintf(
            STDOUT,
            "[%s] kingdom=%d mode=%s fetched=%d created=%d unmatched=%d rechecked=%d revoked=%d expired=%d recheck_errors=%d%s\n",
            $stamp,
            $r['KingdomId'],
            $r['Mode'],
            $r['Fetched'],
            $r['Created'],
            $r['Unmatched'],
            $r['Rechecked'],
            $r['Revoked'],
            $r['Expired'],
            $r['Errors'] ?? 0,
            $r['Error'] !== null ? ' error=' . $r['Error'] : ''
        );
    }
}
exit(0);
