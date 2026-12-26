<?php

/**
 * Outbound email. Every message the ORK sends goes through this class, which
 * wraps PHPMailer (system/lib/vendor/PHPMailer) over SMTP.
 *
 * Production's config.php requires this file by path, so it has to stay here,
 * and every setting it reads may be missing from that config: see config().
 *
 * One message goes to one person. There is deliberately no way to pass several
 * recipients, so nobody's address is ever shown to anyone else.
 *
 * Send directly only when the person is waiting for the message (a password
 * reset, a sign-in code). Everything else belongs in MailQueue.
 */

require_once __DIR__ . '/vendor/PHPMailer/Exception.php';
require_once __DIR__ . '/vendor/PHPMailer/SMTP.php';
require_once __DIR__ . '/vendor/PHPMailer/PHPMailer.php';

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

final class Mail
{
    /** No usable connection, or the provider is refusing everything for now. Trying other messages is pointless. */
    public const FAIL_SERVICE = 'service';
    /** This message was turned away for now; the same message may be accepted later. */
    public const FAIL_TEMPORARY = 'temporary';
    /** This message will never be accepted as it stands. */
    public const FAIL_PERMANENT = 'permanent';

    private const DEFAULT_FROM = 'ork3@amtgard.com';
    private const FROM_NAME = 'Amtgard ORK';
    private const TIMEOUT_SECONDS = 10;

    /** @var array<string, string>|null settings used instead of the site config (tests) */
    private static ?array $override = null;

    private ?PHPMailer $mailer = null;
    private string $error = '';
    private string $failure = '';

    /**
     * Whether this server has the settings it needs to send mail.
     */
    public static function configured(): bool
    {
        $c = self::config();

        return $c['host'] !== '' && $c['username'] !== '' && $c['password'] !== '';
    }

    /**
     * Use these settings instead of the site config; null goes back to it.
     *
     * @param array<string, string>|null $config
     */
    public static function useConfig(?array $config): void
    {
        self::$override = $config;
    }

    /**
     * Send one message to one person.
     *
     * @param string                $html    '' sends plain text only
     * @param string                $text    '' derives the plain-text part from $html
     * @param array<string, string> $headers extra headers, e.g. List-Unsubscribe
     *
     * @return bool true once the mail server has accepted it; on false see error() and failure()
     */
    public function send(string $to, string $subject, string $html, string $text = '', array $headers = []): bool
    {
        if (!$this->connect()) {
            return false;
        }

        $m = $this->mailer;
        try {
            $m->clearAllRecipients();
            $m->clearCustomHeaders();
            $m->addAddress(trim($to));
            $m->Subject = $subject;
            foreach ($headers as $name => $value) {
                $m->addCustomHeader($name, $value);
            }
            if ($html === '') {
                $m->isHTML(false);
                $m->Body = $text;
                $m->AltBody = '';
            } else {
                $m->isHTML(true);
                $m->Body = '<!DOCTYPE html><html><body>' . $html . '</body></html>';
                $m->AltBody = $text !== '' ? $text : self::plainText($html);
            }
            $m->send();
        } catch (MailerException $e) {
            // The address is in PHPMailer's message, and this text is logged.
            $this->fail(str_ireplace(trim($to), '[recipient]', $e->getMessage()), $this->classify());
            $this->close();

            return false;
        }

        return true;
    }

    /**
     * Open the connection, or keep the open one. send() does this itself; call
     * it first only to find out whether the server is reachable at all.
     */
    public function connect(): bool
    {
        $this->error = '';
        $this->failure = '';
        if (!self::configured()) {
            $this->fail('outbound mail is not configured (AMAZON_SES_HOST, _USERNAME and _PASSWORD are required)', self::FAIL_SERVICE);

            return false;
        }
        $this->mailer ??= self::newMailer();
        try {
            if ($this->mailer->smtpConnect()) {
                return true;
            }
            $reason = $this->mailer->ErrorInfo ?: 'could not connect to the mail server';
        } catch (MailerException $e) {
            $reason = $e->getMessage();
        }
        $this->fail($reason, self::FAIL_SERVICE);
        $this->close();

        return false;
    }

    public function close(): void
    {
        if ($this->mailer !== null) {
            $this->mailer->smtpClose();
            $this->mailer = null;
        }
    }

    /** Why the last call failed, for the log. Never contains the recipient's address. */
    public function error(): string
    {
        return $this->error;
    }

    /** One of the FAIL_* values after a failed call, '' after a good one. */
    public function failure(): string
    {
        return $this->failure;
    }

    /**
     * @return array{host: string, username: string, password: string, port: string, from: string, encryption: string}
     */
    private static function config(): array
    {
        $c = self::$override ?? [
            'host'       => self::setting('AMAZON_SES_HOST'),
            'username'   => self::setting('AMAZON_SES_USERNAME'),
            'password'   => self::setting('AMAZON_SES_PASSWORD'),
            'port'       => self::setting('AMAZON_SES_PORT'),
            'from'       => self::setting('AMAZON_SES_FROM_EMAIL'),
            'encryption' => self::setting('AMAZON_SES_ENCRYPTION'),
        ];

        return [
            'host'       => $c['host'] ?? '',
            'username'   => $c['username'] ?? '',
            'password'   => $c['password'] ?? '',
            'port'       => ($c['port'] ?? '') ?: '587',
            'from'       => ($c['from'] ?? '') ?: self::DEFAULT_FROM,
            'encryption' => ($c['encryption'] ?? '') ?: 'tls',
        ];
    }

    /** Whether mail goes out through the real Amazon SES, not a local catcher. */
    public static function usesSes(): bool
    {
        return str_ends_with(strtolower(self::config()['host']), '.amazonaws.com');
    }

    /** The config constant, else the environment variable of the same name, else ''. */
    public static function setting(string $name): string
    {
        return trim((string) (defined($name) ? constant($name) : getenv($name)));
    }

    private static function newMailer(): PHPMailer
    {
        $c = self::config();
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = $c['host'];
        $m->Port = (int) $c['port'];
        $m->SMTPAuth = true;
        $m->Username = $c['username'];
        $m->Password = $c['password'];
        // Anything but an explicit 'none' insists on TLS: with SMTPSecure set,
        // PHPMailer gives up before logging in when TLS cannot be started.
        if (strtolower($c['encryption']) === 'none') {
            $m->SMTPSecure = '';
            $m->SMTPAutoTLS = false;
        } else {
            $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }
        $m->SMTPKeepAlive = true;
        $m->Timeout = self::TIMEOUT_SECONDS;
        $m->CharSet = PHPMailer::CHARSET_UTF8;
        $m->Hostname = substr((string) strrchr($c['from'], '@'), 1);
        $m->XMailer = ' ';
        $m->setFrom($c['from'], self::FROM_NAME);

        return $m;
    }

    /** The plain-text version of an HTML body: one line per block, links kept as "text: address". */
    private static function plainText(string $html): string
    {
        $text = preg_replace('~<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)</a>~is', '$2: $1 ', $html);
        $text = preg_replace('~<br\s*/?>|</(p|div|li|tr|h[1-6])>~i', "$0\n", (string) $text);

        return trim(html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function classify(): string
    {
        $reply = $this->mailer->getSMTPInstance()->getError();
        $code = (int) ($reply['smtp_code'] ?? 0);
        // SES answers 454 when the account is over its sending rate or daily quota.
        if ($code === 454 || ($code >= 500 && self::aboutUs((string) $reply['error'], (string) $reply['detail']))) {
            return self::FAIL_SERVICE;
        }
        if ($code >= 400 && $code < 500) {
            return self::FAIL_TEMPORARY;
        }
        if ($code >= 500) {
            return self::FAIL_PERMANENT;
        }

        // No reply code: a dropped connection if we lost it, otherwise PHPMailer
        // refused the message itself (bad address, empty body).
        return $this->mailer->getSMTPInstance()->connected() ? self::FAIL_PERMANENT : self::FAIL_TEMPORARY;
    }

    /**
     * Whether a refusal is about our account or From address, so every message would get it.
     * SES also answers 554 when sending is paused, the sender is not verified or our login may not send.
     */
    private static function aboutUs(string $command, string $detail): bool
    {
        return str_starts_with($command, 'MAIL FROM')
            || (!str_starts_with($command, 'RCPT') && preg_match('/\b(paused|suspended|not verified|access denied|not authorized)\b/i', $detail) === 1);
    }

    private function fail(string $error, string $failure): void
    {
        $this->error = trim((string) preg_replace('/\s+/', ' ', strip_tags($error)));
        $this->failure = $failure;
    }
}
