#!/usr/bin/env php
<?php

/**
 * Queues email to new players who have stopped signing in (see PlayerEmails). Run
 * it once a day, at an hour people read mail; bin/send-mail-queue.php then sends what it queued.
 * HTTP_HOST is required, because the links in the email are built from it:
 *
 *     # /etc/cron.d/ork-player-emails
 *     17 11 * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/queue-player-emails.php >> /var/log/ork-player-emails.log 2>&1
 *
 * CLI only: bin/ sits under the web docroot.
 */

if ('cli' !== PHP_SAPI) {
    header('HTTP/1.1 404 Not Found');
    exit(1);
}

$host = (string) getenv('HTTP_HOST');
if ($host === '') {
    fwrite(STDERR, "Set HTTP_HOST to the site's host name, e.g. HTTP_HOST=ork.amtgard.com\n");
    exit(1);
}
$_SERVER['HTTP_HOST'] = $host;

require_once dirname(__DIR__) . '/startup.php';
define('UIR', HTTP_UI_REMOTE . 'index.php?Route=');

$queued = Ork3::$Lib->playeremails->Run();
if ($queued > 0) {
    fprintf(STDOUT, "[%s] queued %d\n", date('Y-m-d H:i:s'), $queued);
}
