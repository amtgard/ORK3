#!/usr/bin/env php
<?php

/**
 * Opens elections at their opening time and closes them at their closing time
 * (Voting::cycle_event_status()).
 *
 * Every voting page also does this, so nothing depends on the schedule: without
 * it an election simply opens or closes on the books when somebody next looks,
 * and no late ballot is ever accepted. With it, the moment is exact. Running it
 * often is harmless; when nothing is due it is one indexed read.
 *
 *     # /etc/cron.d/ork-voting-sweep
 *     * * * * * www-data /usr/bin/php /var/www/ORK3/bin/voting-sweep.php >> /var/log/ork-voting-sweep.log 2>&1
 *
 * CLI only: bin/ sits under the web docroot.
 */

if ('cli' !== PHP_SAPI) {
    header('HTTP/1.1 404 Not Found');
    exit(1);
}

// The site config reads $_SERVER['HTTP_HOST'] for its URL constants; a CLI run has none.
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (getenv('HTTP_HOST') ?: 'localhost');
}

require_once dirname(__DIR__) . '/startup.php';

$done = (new Voting())->cycle_event_status();
if ($done['opened'] || $done['closed']) {
    fprintf(STDOUT, "[%s] opened=%d closed=%d\n", VotingClock::label(VotingClock::now()), $done['opened'], $done['closed']);
}
exit(0);
