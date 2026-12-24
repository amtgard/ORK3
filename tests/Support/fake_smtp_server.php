<?php

/**
 * A scripted SMTP server for the mail tests: php fake_smtp_server.php <log file>
 * Prints its port, then logs every line it receives. The recipient decides the
 * reply: reject@ is refused for good, busy@ for now, quota@ as over the limit.
 * The password "wrong" is refused. It never offers TLS.
 */

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0');
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";
$log = fopen($argv[1], 'ab');

while ($c = @stream_socket_accept($server, 60)) {
    $say = static fn (string $line) => fwrite($c, $line . "\r\n");
    $say('220 fake');
    fwrite($log, "<connect>\n");
    $inBody = false;
    while (($line = fgets($c)) !== false) {
        $line = rtrim($line, "\r\n");
        fwrite($log, $line . "\n");
        if ($inBody) {
            if ($line === '.') {
                $inBody = false;
                $say('250 accepted');
            }
            continue;
        }
        $verb = strtoupper(strtok($line, ' :') ?: '');
        if ($verb === 'EHLO') {
            $say('250-fake');
            $say('250 AUTH PLAIN');
        } elseif ($verb === 'AUTH') {
            $say('334');
            $login = rtrim((string) fgets($c), "\r\n");
            fwrite($log, $login . "\n");
            $parts = explode("\0", (string) base64_decode($login));
            $say(end($parts) === 'wrong' ? '535 bad login' : '235 ok');
        } elseif ($verb === 'RCPT' && str_contains($line, 'reject@')) {
            $say('550 no such mailbox');
        } elseif ($verb === 'RCPT' && str_contains($line, 'busy@')) {
            $say('451 try later');
        } elseif ($verb === 'RCPT' && str_contains($line, 'quota@')) {
            $say('454 Throttling failure: Daily message quota exceeded');
        } elseif ($verb === 'DATA') {
            $inBody = true;
            $say('354 go');
        } elseif ($verb === 'QUIT') {
            $say('221 bye');
            break;
        } else {
            $say('250 ok');
        }
    }
    fclose($c);
}
