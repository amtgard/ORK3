<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/FakeSmtp.php';

/**
 * MailQueue, and the password reset that sends directly, against a fake mail server.
 */
final class MailQueueTest extends TestCase
{
    private LegendFixture $fixture;
    private FakeSmtp $smtp;
    private MailQueue $queue;
    /** @var list<int> */
    private array $players = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . "mail_queue'")->fetchColumn() === false) {
            $this->markTestSkipped('Apply db-migrations/2026-12-24-mail-queue.sql to the test database.');
        }
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'mail_queue');
        $this->fixture->turnOnEmail();
        $this->smtp = new FakeSmtp();
        $this->queue = new MailQueue();
    }

    protected function tearDown(): void
    {
        if (isset($this->smtp)) {
            $this->smtp->stop();
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'mail_queue');
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function player(string $email): int
    {
        $id = $this->fixture->addPlayer($this->fixture->firstParkId(), 'mq' . count($this->players))['mundane_id'];
        $this->players[] = $id;
        $this->update($id, ['email' => $email]);

        return $id;
    }

    /** @param array<string, mixed> $values */
    private function update(int $id, array $values): void
    {
        foreach ($values as $column => $value) {
            $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . "mundane SET $column = ? WHERE mundane_id = ?")->execute([$value, $id]);
        }
    }

    /** @return array<string, mixed> */
    private function row(int $mundaneId): array
    {
        return $this->fixture->pdo()->query(
            'SELECT *, TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) AS wait FROM ' . DB_PREFIX . 'mail_queue WHERE mundane_id = ' . $mundaneId
        )->fetch(PDO::FETCH_ASSOC);
    }

    private function sql(string $sql): void
    {
        $this->fixture->pdo()->exec(str_replace('{q}', DB_PREFIX . 'mail_queue', $sql));
    }

    public function test_sends_once_and_uses_the_current_address(): void
    {
        $id = $this->player('old@example.test');
        $this->assertTrue($this->queue->Add($id, 'rec_granted', "It's Ünïcode", '<p>"quotes" \\ and 🐉</p>'));
        $this->update($id, ['email' => 'new@example.test']);

        $r = $this->queue->Run();

        $this->assertSame(['sent' => 1, 'skipped' => 0, 'retry' => 0, 'failed' => 0, 'error' => ''], $r);
        $this->assertStringContainsString('RCPT TO:<new@example.test>', $this->smtp->received());
        $this->assertStringNotContainsString('old@example.test', $this->smtp->received());
        $row = $this->row($id);
        $this->assertSame('sent', $row['status']);
        $this->assertSame("It's Ünïcode", $row['subject']);
        $this->assertStringContainsString('<p>"quotes" \\ and 🐉</p>', $this->smtp->received());
        $this->assertSame(0, $this->queue->Run()['sent'], 'a second run sends nothing');
    }

    public function test_same_key_is_queued_once(): void
    {
        $id = $this->player('a@example.test');
        $this->assertTrue($this->queue->Add($id, 'rec_granted', 'S', 'x', '', 'k:1'));
        $this->assertTrue($this->queue->Add($id, 'rec_granted', 'S', 'x', '', 'k:1'));
        $this->assertTrue($this->queue->Add($id, 'rec_granted', 'S', 'x'));
        $this->assertTrue($this->queue->Add($id, 'rec_granted', 'S', 'x'));

        $this->assertSame(3, $this->fixture->count('mail_queue', 'mundane_id = ' . $id));
    }

    public function test_players_who_get_no_mail(): void
    {
        $this->assertFalse($this->queue->Add($this->player(''), 'rec_granted', 'S', 'x'));
        $this->assertFalse($this->queue->Add($this->player('nonsense'), 'rec_granted', 'S', 'x'));
        $this->assertFalse($this->queue->Add(0, 'rec_granted', 'S', 'x'));

        foreach (['suspended', 'penalty_box', 'is_legend'] as $flag) {
            $id = $this->player($flag . '@example.test');
            $this->assertTrue($this->queue->Add($id, 'rec_granted', 'S', 'x'), 'control');
            $this->update($id, [$flag => 1]);
            $this->assertFalse($this->queue->Add($id, 'rec_granted', 'S', 'x'), $flag);
        }
        $this->assertSame(3, $this->queue->Run()['skipped'], 'and those already queued are not sent');
        $this->assertStringNotContainsString('RCPT', $this->smtp->received());
    }

    public function test_temporary_refusal_is_retried_then_given_up(): void
    {
        $id = $this->player('busy@example.test');
        $this->queue->Add($id, 'rec_granted', 'S', 'x');

        foreach ([300, 1800, 7200] as $wait) {
            $this->assertSame(1, $this->queue->Run()['retry']);
            $this->assertEqualsWithDelta($wait, (int) $this->row($id)['wait'], 5);
            $this->assertSame(0, $this->queue->Run()['retry'], 'not before it is due');
            $this->sql('UPDATE {q} SET next_attempt_at = NOW()');
        }
        $this->assertSame(1, $this->queue->Run()['failed']);
        $this->assertSame('failed', $this->row($id)['status']);
        $this->assertStringNotContainsString('busy@', (string) $this->row($id)['last_error']);
    }

    public function test_permanent_refusal_fails_at_once_and_the_rest_still_go(): void
    {
        $bad = $this->player('reject@example.test');
        $good = $this->player('good@example.test');
        $this->queue->Add($bad, 'rec_granted', 'S', 'x');
        $this->queue->Add($good, 'rec_granted', 'S', 'x');

        $r = $this->queue->Run();

        $this->assertSame([1, 1], [$r['failed'], $r['sent']]);
        $this->assertSame('failed', $this->row($bad)['status']);
        $this->assertSame('sent', $this->row($good)['status']);
    }

    public function test_service_failures_stop_the_run_and_cost_no_attempts(): void
    {
        $first = $this->player('quota@example.test');
        $second = $this->player('good@example.test');
        $this->queue->Add($first, 'rec_granted', 'S', 'x');
        $this->queue->Add($second, 'rec_granted', 'S', 'x');

        $this->assertStringContainsString('quota exceeded', $this->queue->Run()['error']);
        $this->smtp->use(['password' => 'wrong']);
        $this->assertNotSame('', $this->queue->Run()['error']);

        foreach ([$first, $second] as $id) {
            $this->assertSame(['queued', 0], [$this->row($id)['status'], (int) $this->row($id)['attempts']]);
        }
    }

    public function test_interrupted_message_is_not_sent_again_and_old_ones_are_pruned(): void
    {
        $id = $this->player('a@example.test');
        $old = $this->player('b@example.test');
        $this->queue->Add($id, 'rec_granted', 'S', 'x');
        $this->queue->Add($old, 'rec_granted', 'S', 'x');
        $this->sql("UPDATE {q} SET status = 'sending' WHERE mundane_id = $id");
        $this->sql("UPDATE {q} SET status = 'sent', finished_at = NOW() - INTERVAL 91 DAY WHERE mundane_id = $old");

        $this->assertSame(0, $this->queue->Run()['sent']);

        $this->assertSame('failed', $this->row($id)['status']);
        $this->assertSame(0, $this->fixture->count('mail_queue', 'mundane_id = ' . $old));
    }

    public function test_a_crash_is_noted_as_a_failure(): void
    {
        $this->queue->Add($this->player('a@example.test'), 'rec_granted', 'S', 'x');
        $real = Ork3::$Lib->emailfeedback;
        Ork3::$Lib->emailfeedback = new class () extends EmailFeedback {
            public function Blocks(string $address, bool $essential): string
            {
                throw new RuntimeException('broken');
            }
        };
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "email_job WHERE job = 'queue'");
        try {
            $this->queue->Run();
            $this->fail('the error is passed on');
        } catch (RuntimeException $e) {
            $this->assertSame('broken', $e->getMessage());
        } finally {
            Ork3::$Lib->emailfeedback = $real;
        }
        $this->assertSame(1, $this->fixture->count('email_job', "job = 'queue' AND ok_at IS NULL AND error = 'crashed: broken'"));
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "email_job WHERE job = 'queue'");
    }

    public function test_two_runs_do_not_overlap(): void
    {
        $id = $this->player('a@example.test');
        $this->queue->Add($id, 'rec_granted', 'S', 'x');
        $pdo = $this->fixture->pdo();
        $this->assertSame(1, (int) $pdo->query("SELECT GET_LOCK('ork_mail_queue', 0)")->fetchColumn());

        $this->assertSame('another run is still working', $this->queue->Run()['error']);
        $pdo->query("SELECT RELEASE_LOCK('ork_mail_queue')")->fetchColumn();
        $this->assertSame(1, $this->queue->Run()['sent']);
    }

    // ---- Password reset ----------------------------------------------------

    public function test_reset_password_sends_a_password_that_works(): void
    {
        [$id, $request] = $this->resettable('good@example.test');

        $this->assertSame(0, (new Authorization())->ResetPassword($request)['Status']);

        $body = $this->smtp->received();
        $this->assertSame(1, preg_match('/temporary password: ([0-9a-f]{11})/', $body, $m), $body);
        $link = 'username=' . rawurlencode($request['UserName']);
        $this->assertStringContainsString($link . '&amp;password=' . $m[1], $body, 'in the HTML part');
        $this->assertStringContainsString($link . '&password=' . $m[1], $body, 'in the plain-text part');
        $login = (new Authorization())->Authorize_h(['UserName' => $request['UserName'], 'Password' => $m[1], 'Token' => null]);
        $this->assertSame(0, $login['Status']['Status']);
        $this->assertSame($id, (int) $login['UserId']);
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $id);
    }

    public function test_reset_password_changes_nothing_when_the_mail_is_refused(): void
    {
        [$id, $request] = $this->resettable('reject@example.test');
        $state = fn (): array => [
            $this->fixture->value('mundane', 'password_expires', 'mundane_id = ' . $id),
            $this->fixture->count('credential', '1'),
        ];
        $before = $state();
        $quiet = ini_set('error_log', '/dev/null');

        $r = (new Authorization())->ResetPassword($request);

        ini_set('error_log', (string) $quiet);
        $this->assertNotSame(0, $r['Status']);
        $this->assertStringContainsString('has not been changed', $r['Error']);
        $this->assertSame($before, $state());
    }

    /** @return array{int, array{UserName: string, Email: string}} */
    private function resettable(string $email): array
    {
        $id = $this->player($email);
        $name = "Sir O'Test & Co " . $id;
        $this->update($id, ['username' => $name, 'password_salt' => md5((string) $id)]);

        return [$id, ['UserName' => $name, 'Email' => $email]];
    }
}
