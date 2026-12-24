#!/usr/bin/env php
<?php

/**
 * Sends the email waiting in ork_mail_queue (see MailQueue). Run it from cron
 * every minute; a run that overlaps the last one exits without doing anything.
 * HTTP_HOST is required, because the links in newsletters are built from it:
 *
 *     # /etc/cron.d/ork-mail-queue
 *     * * * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/send-mail-queue.php >> /var/log/ork-mail-queue.log 2>&1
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

$r = Ork3::$Lib->mailqueue->Run();

// Quiet when there was nothing to do, so a log written every minute stays readable.
if ($r['error'] !== '' || $r['sent'] + $r['skipped'] + $r['retry'] + $r['failed'] > 0) {
    fprintf(
        STDOUT,
        "[%s] sent %d, skipped %d, to retry %d, failed %d%s\n",
        date('Y-m-d H:i:s'),
        $r['sent'],
        $r['skipped'],
        $r['retry'],
        $r['failed'],
        $r['error'] === '' ? '' : '; stopped: ' . $r['error']
    );
}
exit($r['error'] === '' ? 0 : 1);
