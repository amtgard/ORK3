<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/FakeSmtp.php';

final class MailTest extends TestCase
{
    private FakeSmtp $smtp;
    private Mail $mail;

    protected function setUp(): void
    {
        $this->smtp = new FakeSmtp();
        $this->mail = new Mail();
    }

    protected function tearDown(): void
    {
        $this->mail->close();
        $this->smtp->stop();
    }

    public function test_html_message_carries_a_plain_text_part_and_headers(): void
    {
        $ok = $this->mail->send('a@example.test', 'Héllo', '<p>Hi <b>there</b></p>', '', ['List-Unsubscribe' => '<https://example.test/u>']);

        $this->assertTrue($ok, $this->mail->error());
        $sent = $this->smtp->received();
        $this->assertStringContainsString('MAIL FROM:<ork3@amtgard.com>', $sent);
        $this->assertStringContainsString('multipart/alternative', $sent);
        $this->assertStringContainsString('text/plain', $sent);
        $this->assertStringContainsString("\nHi there\n", $sent);
        $this->assertStringContainsString('<p>Hi <b>there</b></p>', $sent);
        $this->assertStringContainsString('List-Unsubscribe: <https://example.test/u>', $sent);
        $this->assertStringContainsString('Subject: =?utf-8?', $sent);
        $this->assertStringContainsString("\nDate: ", $sent);
        $this->assertStringContainsString('@amtgard.com>', $sent, 'Message-ID uses our domain');
    }

    public function test_plain_text_part_keeps_lines_and_links(): void
    {
        $this->mail->send('a@example.test', 'S', '<h2>Hail &amp; well met</h2><p>See <a class="x" href="https://example.test/?a=1&amp;b=2">the page</a> now.</p>');

        $this->assertStringContainsString(
            "\nHail & well met\nSee the page: https://example.test/?a=1&b=2  now.\n",
            $this->smtp->received()
        );
    }

    public function test_text_only_message(): void
    {
        $this->assertTrue($this->mail->send('a@example.test', 'S', '', "Code ABC\n.starts with a dot"));

        $sent = $this->smtp->received();
        $this->assertStringContainsString('Content-Type: text/plain', $sent);
        $this->assertStringNotContainsString('text/html', $sent);
        $this->assertStringContainsString("\n..starts with a dot", $sent);
    }

    public function test_messages_share_a_connection_but_nothing_else(): void
    {
        $this->mail->send('a@example.test', 'One', '<p>1</p>', '', ['X-Only-First' => '1']);
        $before = strlen($this->smtp->received());
        $this->mail->send('b@example.test', 'Two', '<p>2</p>');

        $second = substr($this->smtp->received(), $before);
        $this->assertSame(1, substr_count($this->smtp->received(), '<connect>'));
        $this->assertStringContainsString('b@example.test', $second);
        $this->assertStringNotContainsString('a@example.test', $second);
        $this->assertStringNotContainsString('X-Only-First', $second);
    }

    /** @return array<string, array{string, string}> */
    public static function refusals(): array
    {
        return [
            'no such mailbox' => ['reject@example.test', Mail::FAIL_PERMANENT],
            'busy' => ['busy@example.test', Mail::FAIL_TEMPORARY],
            'over the quota' => ['quota@example.test', Mail::FAIL_SERVICE],
            'account paused' => ['paused@example.test', Mail::FAIL_SERVICE],
            'not an address' => ['nonsense', Mail::FAIL_PERMANENT],
            'an injected header' => ["a@example.test\r\nBcc: b@example.test", Mail::FAIL_PERMANENT],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_refusals_are_reported_quietly_and_classified(string $to, string $failure): void
    {
        $this->expectOutputString('');

        $this->assertFalse($this->mail->send($to, 'S', '<p>x</p>'));
        $this->assertSame($failure, $this->mail->failure(), $this->mail->error());
        $this->assertNotSame('', $this->mail->error());
        $this->assertStringNotContainsString($to, $this->mail->error(), 'the address stays out of the log');

        $this->assertTrue($this->mail->send('ok@example.test', 'S', '<p>x</p>'), 'the next message still goes');
        $this->assertSame('', $this->mail->failure());
    }

    public function test_a_refused_sender_is_a_service_failure(): void
    {
        $this->smtp->use(['from' => 'unverified@example.test']);

        $this->assertFalse($this->mail->send('a@example.test', 'S', '<p>x</p>'));
        $this->assertSame(Mail::FAIL_SERVICE, $this->mail->failure(), $this->mail->error());
    }

    public function test_login_is_never_sent_without_tls(): void
    {
        $this->smtp->use(['encryption' => 'tls']);

        $this->assertFalse($this->mail->send('a@example.test', 'S', '<p>x</p>'));
        $this->assertSame(Mail::FAIL_SERVICE, $this->mail->failure());
        $this->assertStringNotContainsString('AUTH', $this->smtp->received());
    }

    public function test_bad_login_and_missing_settings_are_service_failures(): void
    {
        $this->smtp->use(['password' => 'wrong']);
        $this->assertFalse($this->mail->send('a@example.test', 'S', '<p>x</p>'));
        $this->assertSame(Mail::FAIL_SERVICE, $this->mail->failure());

        $this->smtp->use(['password' => '']);
        $this->assertFalse(Mail::configured());
        $this->assertFalse($this->mail->send('a@example.test', 'S', '<p>x</p>'));
        $this->assertSame(Mail::FAIL_SERVICE, $this->mail->failure());
    }

    public function test_missing_constants_do_not_crash(): void
    {
        // config.test.php defines none of them, like an older production config.
        Mail::useConfig(null);
        $this->assertFalse(Mail::configured());
    }
}
