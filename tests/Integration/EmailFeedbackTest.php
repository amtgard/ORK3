<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/FakeSmtp.php';

/** Bounces and spam complaints from Amazon: who is believed, and what then stops. */
final class EmailFeedbackTest extends TestCase
{
    private const TOPIC = 'arn:aws:sns:us-east-1:123456789012:ork-mail';

    private static ?\OpenSSLAsymmetricKey $key = null;
    private static string $certificate = '';

    private LegendFixture $fixture;
    private EmailFeedback $feedback;
    /** @var list<string> */
    private array $fetched = [];
    private bool $online = true;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        foreach (['email_suppression', 'mail_queue', 'email_optout'] as $table) {
            if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")->fetchColumn() === false) {
                $this->markTestSkipped('Apply the db-migrations/2026-12-24-*.sql files to the test database.');
            }
        }
        if (self::$key === null) {
            self::$key = openssl_pkey_new(['private_key_bits' => 2048]);
            $csr = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], self::$key);
            openssl_x509_export(openssl_csr_sign($csr, null, self::$key, 1), self::$certificate);
        }
        $this->clear();
        $this->fixture->turnOnEmail();
        $this->feedback = new EmailFeedback(function (string $url): ?string {
            $this->fetched[] = $url;

            return $this->online ? self::$certificate : null;
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->feedback)) {
            $this->clear();
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function clear(): void
    {
        foreach (['email_suppression', 'mail_queue', 'email_optout', 'email_unsubscribe'] as $table) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . $table);
        }
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE type = 'email_bounce'");
    }

    private function player(string $email): int
    {
        $id = $this->fixture->addPlayer($this->fixture->firstParkId(), 'fb')['mundane_id'];
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET email = ? WHERE mundane_id = ?')->execute([$email, $id]);

        return $id;
    }

    /** @param array<string, mixed> $change applied after signing */
    private function sns(array $fields, array $change = [], string $version = '1'): string
    {
        static $n = 0;
        $sns = $fields + ['Type' => 'Notification', 'MessageId' => 'm-' . ++$n, 'TopicArn' => self::TOPIC, 'Message' => '{}',
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'), 'SignatureVersion' => $version,
            // A new address each time, so a cached certificate is never used.
            'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-' . bin2hex(random_bytes(8)) . '.pem'];
        // Built here the long way round, from AWS's own validator, not from the class under test.
        $keys = $sns['Type'] === 'Notification' ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        $text = '';
        foreach ($keys as $k) {
            $text .= isset($sns[$k]) ? $k . "\n" . $sns[$k] . "\n" : '';
        }
        openssl_sign($text, $signature, self::$key, $version === '1' ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256);

        return (string) json_encode($change + $sns + ['Signature' => base64_encode($signature)]);
    }

    /** @param array<string, mixed> $about */
    private static function event(string $kind, string $to, array $about = [], string $sent = 'now', string $key = 'notificationType'): string
    {
        $at = gmdate('Y-m-d\TH:i:s.123\Z', (int) strtotime($sent));

        return (string) json_encode([
            $key           => $kind,
            strtolower($kind) => $about + ['timestamp' => $at, 'bounceType' => 'Permanent', 'bounceSubType' => 'General',
                'bouncedRecipients' => [['emailAddress' => 'forwarded@elsewhere.test']]],
            'mail'         => ['timestamp' => $at, 'source' => 'ork3@amtgard.com', 'messageId' => 'x', 'destination' => [$to]],
        ]);
    }

    private function receive(string $kind, string $to, array $about = [], string $sent = 'now', string $key = 'notificationType'): int
    {
        return $this->feedback->Receive($this->sns(['Message' => self::event($kind, $to, $about, $sent, $key)]), self::TOPIC);
    }

    public function test_only_signed_messages_from_our_own_topic_count(): void
    {
        $bounce = ['Message' => self::event('Bounce', 'a@example.test')];
        $refused = [
            'not JSON'            => 'hello',
            'another topic'       => $this->sns($bounce + ['TopicArn' => 'arn:aws:sns:us-east-1:999999999999:theirs']),
            'changed'             => $this->sns($bounce, ['Message' => self::event('Bounce', 'b@example.test')]),
            'no signature'        => $this->sns($bounce, ['Signature' => '']),
            'unknown version'     => $this->sns($bounce, ['SignatureVersion' => '3']),
            'other version'       => $this->sns($bounce, ['SignatureVersion' => '2']),
            'unknown type'        => $this->sns($bounce, ['Type' => 'Other']),
            'split field'         => $this->sns($bounce + ['MessageId' => "a\nSubject\nb"]),
            'array for a field'   => $this->sns($bounce, ['MessageId' => ['x']]),
        ];
        foreach (['http://sns.us-east-1.amazonaws.com/a.pem', 'https://evil.test/a.pem', 'https://sns.us-east-1.amazonaws.com.evil.test/a.pem',
            'https://sns.us-east-1.amazonaws.com@evil.test/a.pem', 'https://sns.us-east-1.amazonaws.com:444/a.pem',
            'https://sns.us-east-1.amazonaws.com/?Action=x', 'https://bucket.s3.amazonaws.com/a.pem'] as $url) {
            $refused[$url] = $this->sns($bounce, ['SigningCertURL' => $url]);
        }
        foreach ($refused as $why => $body) {
            $this->fetched = [];
            $this->assertSame(403, $this->feedback->Receive($body, self::TOPIC), $why);
            foreach ($this->fetched as $url) {
                $this->assertStringStartsWith('https://sns.us-east-1.amazonaws.com/Simple', $url, $why);
            }
        }
        $this->assertSame(403, $this->feedback->Receive($this->sns($bounce), ''), 'not set up');
        $this->assertSame(0, $this->fixture->count('email_suppression', '1 = 1'));

        $this->online = false;
        $this->assertSame(503, $this->feedback->Receive($this->sns($bounce), self::TOPIC), 'asked to send it again later');
        $this->online = true;
        $this->assertSame(200, $this->feedback->Receive($this->sns($bounce + ['Subject' => 'Amazon SES']), self::TOPIC));
        $this->assertSame(200, $this->feedback->Receive($this->sns($bounce, [], '2'), self::TOPIC));
        $this->assertSame(1, $this->fixture->count('email_suppression', '1 = 1'));
    }

    public function test_a_subscription_is_confirmed_only_at_aws(): void
    {
        $ask = static fn (string $url): array => ['Type' => 'SubscriptionConfirmation', 'Token' => 't', 'SubscribeURL' => $url];
        $good = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=t';
        $this->assertSame(200, $this->feedback->Receive($this->sns($ask($good)), self::TOPIC));
        $this->assertSame($good, end($this->fetched));
        $this->assertSame(503, $this->feedback->Receive($this->sns($ask('https://evil.test/')), self::TOPIC));
        $this->assertNotContains('https://evil.test/', $this->fetched);
    }

    public function test_a_bounce_stops_everything_queued_and_a_complaint_only_optional_mail(): void
    {
        $gone = $this->player('Gone@Example.test');
        $spam = $this->player('spam@example.test');
        $fine = $this->player('fine@example.test');
        $queue = new MailQueue();
        $this->assertTrue($queue->Add($gone, 'rec_granted', 'S', 'x'));

        $this->assertSame(200, $this->receive('Bounce', 'gone@example.test'));
        $this->assertSame(200, $this->receive('Complaint', 'Someone <spam@example.test>', ['complaintFeedbackType' => 'abuse'], 'now', 'eventType'));
        $this->receive('Bounce', 'fine@example.test', ['bounceType' => 'Transient', 'bounceSubType' => 'MailboxFull']);
        $this->receive('Complaint', 'fine@example.test', ['complaintFeedbackType' => 'not-spam']);
        $this->receive('Delivery', 'fine@example.test');

        $this->assertSame(['bounce', 'complaint', null], array_map($this->feedback->Problem(...), [$gone, $spam, $fine]));
        $may = static fn (int $id): array => [$queue->Add($id, 'rec_granted', 'S', 'x'), $queue->Add($id, 'welcome', 'S', 'x')];
        $this->assertSame([[false, false], [false, true], [true, true]], array_map($may, [$gone, $spam, $fine]));

        $smtp = new FakeSmtp();
        try {
            $r = $queue->Run();
        } finally {
            $smtp->stop();
        }
        $this->assertSame([3, 1], [$r['sent'], $r['skipped']], 'already queued when the bounce came in');
        $this->assertSame(1, $this->fixture->count('mail_queue', "last_error = 'mail to this address bounces'"));
        $this->assertSame(1, $this->fixture->count('notification', "type = 'email_bounce' AND mundane_id = " . $gone));
        $this->assertSame(1, $this->fixture->count('notification', "type = 'email_bounce'"));
        $this->assertSame(0, $this->fixture->count('email_suppression', "address_hash LIKE '%@%'"));
    }

    public function test_trying_again(): void
    {
        $id = $this->player('back@example.test');
        $this->receive('Bounce', 'back@example.test', [], '-1 day');
        $this->receive('Bounce', 'back@example.test', [], '-1 day');
        $this->assertSame(1, $this->fixture->count('notification', "type = 'email_bounce'"), 'told once');
        $this->assertTrue($this->feedback->Lift($id));
        $this->assertNull($this->feedback->Problem($id));

        $this->receive('Bounce', 'back@example.test', [], '-1 hour');
        $this->assertNull($this->feedback->Problem($id), 'a message from before they asked proves nothing');

        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'email_suppression SET lifted_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        $this->receive('Bounce', 'back@example.test');
        $this->assertSame('bounce', $this->feedback->Problem($id));
        $this->assertSame(2, $this->fixture->count('notification', "type = 'email_bounce'"));

        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET email = 'new@example.test' WHERE mundane_id = " . $id);
        $this->assertNull($this->feedback->Problem($id), 'a new address starts clean');
        $this->assertSame([1, 0, 1], array_values(array_intersect_key((array) $this->feedback->Summary(), ['bounce' => 1, 'complaint' => 1, 'held' => 1])));
    }
}
