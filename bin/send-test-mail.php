#!/usr/bin/env php
<?php

/**
 * Sends one test message, to check this server's mail settings:
 *
 *     php bin/send-test-mail.php you@example.com
 *
 * CLI only: bin/ sits under the web docroot, and this mails any address it is given.
 */

if ('cli' !== PHP_SAPI) {
    header('HTTP/1.1 404 Not Found');
    exit(1);
}

$to = $argv[1] ?? '';
if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Usage: php bin/send-test-mail.php you@example.com\n");
    exit(1);
}

// The site config reads $_SERVER['HTTP_HOST'], which a CLI run does not have.
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (getenv('HTTP_HOST') ?: 'localhost');
}

require_once dirname(__DIR__) . '/startup.php';

$mail = new Mail();
if (!$mail->send($to, 'ORK test message', '<p>This server can send email.</p>')) {
    fwrite(STDERR, 'Not sent (' . $mail->failure() . '): ' . $mail->error() . "\n");
    exit(1);
}
$mail->close();
echo "Accepted by the mail server.\n";
