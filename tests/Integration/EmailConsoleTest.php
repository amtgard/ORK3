<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/FakeSmtp.php';

/** The Email Console: turning emails on and off, and what it says is wrong. */
final class EmailConsoleTest extends TestCase
{
    private const TABLES = ['email_switch', 'email_job', 'mail_queue', 'email_optout', 'email_unsubscribe', 'email_design', 'email_suppression'];

    private LegendFixture $fixture;
    private EmailSwitch $switch;
    private int $player;
    private int $kingdom;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        foreach (self::TABLES as $table) {
            if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")->fetchColumn() === false) {
                $this->markTestSkipped('Apply the db-migrations/2026-12-24-*.sql files to the test database.');
            }
        }
        $this->clear();
        $this->switch = new EmailSwitch();
        $park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($park);
        $this->player = $this->fixture->addPlayer($park, 'ec')['mundane_id'];
        $this->sql("UPDATE {mundane} SET email = 'ec@example.test' WHERE mundane_id = " . $this->player);
    }

    protected function tearDown(): void
    {
        if (isset($this->switch)) {
            $this->clear();
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function clear(): void
    {
        foreach (self::TABLES as $table) {
            $this->sql('DELETE FROM {' . $table . '}');
        }
        $this->sql("DELETE FROM {danger_audit} WHERE entity = 'EmailSwitch'");
    }

    private function sql(string $sql): void
    {
        $this->fixture->pdo()->exec((string) preg_replace('/\{(\w+)\}/', DB_PREFIX . '$1', $sql));
    }

    /** @return list<bool> whether each of these is on: two optional, the welcome, and two for getting into an account */
    private function on(int $kingdomId = 0): array
    {
        return array_map(fn (string $t): bool => $this->switch->On($t, $kingdomId), ['rec_granted', 'newsletter', 'welcome', 'password_reset', 'sign_in_code']);
    }

    public function test_each_email_and_all_of_them(): void
    {
        $this->assertSame([true, true, true, true, true], $this->on());
        foreach (array_keys(EmailPreference::Every()) as $type) {
            $this->assertTrue($this->switch->Set(0, $type, false, 1));
            $this->assertSame([$type], $this->switch->Off());
            $this->assertFalse($this->switch->On($type));
            $this->assertFalse((new EmailPreference())->Allows($this->player, $type));
            $this->assertTrue($this->switch->Set(0, $type, true, 1));
        }
        $this->switch->Set(0, 'rec_granted', false, 1);
        $this->switch->Set(0, EmailSwitch::ALL, false, 1);
        $this->assertSame([false, false, false, true, true], $this->on());
        $this->assertSame([], EmailPreference::Listed(false));
        $this->switch->Set(0, EmailSwitch::ALL, true, 1);
        $this->assertSame([false, true, true, true, true], $this->on(), 'each keeps its own setting');
        $this->assertFalse($this->switch->Set(0, 'nonsense', false, 1));
        $this->assertGreaterThan(5, $this->fixture->count('danger_audit', "entity = 'EmailSwitch'"));
    }

    public function test_a_kingdom_turns_email_on_for_its_own_players_only(): void
    {
        $k = $this->kingdom;
        $elsewhere = $this->fixture->addPlayer($this->fixture->parkOutsideKingdom($k), 'ec2')['mundane_id'];
        $prefs = new EmailPreference();
        $this->assertSame([false, false, false, true, true], $this->on($k), 'everything but account mail starts off');
        $this->assertSame([true, true, true, true, true], $this->on(), 'in no kingdom');
        $this->assertSame('their kingdom has not turned this email on', $prefs->WhyNot($this->player, 'welcome'));
        $this->assertFalse((new MailQueue())->Add($this->player, 'welcome', 'S', 'x'));

        $this->assertTrue($this->switch->Set($k, 'rec_granted', true, 1));
        $this->assertSame([true, false, false, true, true], $this->on($k));
        $this->assertTrue($prefs->Allows($this->player, 'rec_granted'));
        $this->assertFalse($prefs->Allows($elsewhere, 'rec_granted'));
        foreach (['password_reset', EmailSwitch::ALL, 'nonsense'] as $type) {
            $this->assertFalse($this->switch->Set($k, $type, false, 1));
        }

        // Their yes does not undo the ORK's no.
        $this->switch->Set($k, 'newsletter', true, 1);
        $this->switch->Set(0, 'newsletter', false, 1);
        $this->assertFalse($this->switch->On('newsletter', $k));
        $this->switch->Set(0, 'newsletter', true, 1);

        // The recipient picker counts them.
        $type = (string) Ork3::$Lib->emaildesign->Create('News', 'newsletter', 1);
        $count = fn (): array => (new EmailMailing())->Count($type, EmailMailing::Clean(['kingdoms' => [$k]]), false);
        $before = $count();
        $this->switch->Set($k, 'newsletter', false, 1);
        $this->assertGreaterThan(0, $before['to']);
        $this->assertSame([0, 0], [$count()['to'], $before['kingdom']]);
        $this->assertGreaterThanOrEqual($before['to'], $count()['kingdom']);
        $this->sql("DELETE FROM {email_switch} WHERE kingdom_id = $k AND type = 'newsletter'");
        $this->assertSame(0, $count()['to'], 'not reviewed is off too');
    }

    public function test_what_a_kingdom_has_not_reviewed(): void
    {
        $k = $this->kingdom;
        $all = array_values(array_diff(array_map('strval', array_keys(EmailPreference::Every())), EmailSwitch::ACCOUNT));
        $this->assertSame($all, $this->switch->Unreviewed($k));
        $this->assertSame([], $this->switch->Unreviewed(0));

        $this->switch->Set(0, 'newsletter', false, 1);
        $this->assertNotContains('newsletter', $this->switch->Unreviewed($k), 'nothing to choose while the ORK has it off');
        $this->switch->Set($k, 'welcome', true, 1);
        $this->assertTrue($this->switch->SetAll($k, false, 1, true));
        $this->assertSame([], $this->switch->Unreviewed($k));
        $this->assertTrue($this->switch->On('welcome', $k), 'what they chose is kept');
        $this->switch->Set(0, 'newsletter', true, 1);
        $this->assertSame(['newsletter'], $this->switch->Unreviewed($k));

        $this->assertTrue($this->switch->SetAll($k, true, 1));
        $this->assertSame([true, true, true, true, true], $this->on($k));
        $this->assertTrue($this->switch->SetAll($k, false, 1));
        $this->assertSame([false, false, false, true, true], $this->on($k));
        $this->assertFalse($this->switch->SetAll(0, false, 1), 'the ORK has a switch of its own');
        $this->switch->Set(0, EmailSwitch::ALL, false, 1);
        $this->sql('DELETE FROM {email_switch} WHERE kingdom_id > 0');
        $this->assertSame([], $this->switch->Unreviewed($k));
    }

    public function test_what_a_kingdom_sees_and_what_its_players_see(): void
    {
        $k = $this->kingdom;
        $elsewhere = $this->fixture->addPlayer($this->fixture->parkOutsideKingdom($k), 'ec3')['mundane_id'];
        foreach ([$this->player, $elsewhere, $elsewhere] as $id) {
            $this->sql('INSERT INTO {mail_queue} (mundane_id, type, subject, html, body_text, status, next_attempt_at, created_at, finished_at)'
                . " VALUES ($id, 'newsletter', 'S', '', '', 'sent', NOW(), NOW(), NOW())");
        }
        $this->fixture->turnOnEmail('newsletter', 'announcement', 'second_granted', 'missed_you');
        $this->switch->Set($k, 'rec_granted', false, $this->player);
        $this->switch->Set(0, 'second_granted', false, 1);
        $status = new EmailStatus();
        $emails = array_column($status->Emails($k), null, 'type');

        $this->assertArrayNotHasKey('password_reset', $emails);
        $this->assertArrayNotHasKey('sign_in_code', $emails);
        $see = static fn (string $t): array => [$emails[$t]['on'], $emails[$t]['ork_off'], $emails[$t]['new']];
        $this->assertSame([false, false, false], $see('rec_granted'));
        $this->assertSame([true, true, false], $see('second_granted'));
        $this->assertSame([false, false, true], $see('welcome'));
        $this->assertSame(1, $emails['newsletter']['sent'], 'only its own players count');
        $this->assertSame(3, array_column($status->Emails(), 'sent', 'type')['newsletter']);
        $this->assertArrayHasKey('rec_granted', $this->switch->Changes($k));
        $row = array_column($status->Kingdoms(), null, 'id')[$k];
        $this->assertStringContainsString('Newsletters', $row['on']);
        $this->assertStringNotContainsString('Your recommendation', $row['on']);
        $this->assertSame(count($this->switch->Unreviewed($k)), $row['new']);

        $prefs = new EmailPreference();
        $this->assertArrayNotHasKey('rec_granted', $prefs->Get($this->player)['Types']);
        $this->assertArrayHasKey('newsletter', $prefs->Get($this->player)['Types']);
        $this->assertSame(['Your recommendation was granted'], $prefs->KingdomOff($this->player), 'not what the ORK has off');
        $this->assertSame(['password_reset', 'sign_in_code'], array_keys($prefs->ListedFor($this->player, true)));
    }

    public function test_copies_already_waiting_are_dropped(): void
    {
        $this->fixture->turnOnEmail();
        $queue = new MailQueue();
        $this->assertTrue($queue->Add($this->player, 'welcome', 'S', 'x'));
        $this->switch->Set(0, 'welcome', false, 1);
        $smtp = new FakeSmtp();
        try {
            $this->assertSame(1, $queue->Run()['skipped']);
        } finally {
            $smtp->stop();
        }
        $this->assertSame('this email is turned off', $this->fixture->value('mail_queue', 'last_error', '1 = 1'));
    }

    public function test_password_reset_says_so_and_changes_nothing(): void
    {
        $name = (string) $this->fixture->value('mundane', 'username', 'mundane_id = ' . $this->player);
        $expires = $this->fixture->value('mundane', 'password_expires', 'mundane_id = ' . $this->player);
        $reset = static fn (string $u): array => Ork3::$Lib->authorization->ResetPassword(['UserName' => $u, 'Email' => 'ec@example.test']);
        $status = fn (): string => array_column((new EmailStatus())->Health(), 'detail', 'name')['Password resets'];
        $this->switch->Set(0, 'password_reset', false, 1);
        $answer = $reset($name);
        $this->assertStringContainsString('officer', (string) $answer['Error']);
        $this->assertSame($answer, $reset('nobody-' . $name), 'it does not tell who has an account');
        $this->assertSame($expires, $this->fixture->value('mundane', 'password_expires', 'mundane_id = ' . $this->player));

        $this->switch->Set(0, 'password_reset', true, 1);
        $smtp = new FakeSmtp();
        try {
            $this->assertSame(0, (int) $reset($name)['Status']);
            $this->assertStringStartsWith('Last sent', $status());
            $this->assertNotSame($expires, $this->fixture->value('mundane', 'password_expires', 'mundane_id = ' . $this->player), 'the new password is stored');
        } finally {
            $smtp->stop();
        }
        Mail::useConfig(['host' => '127.0.0.1', 'port' => '1', 'username' => 'u', 'password' => 'p', 'encryption' => 'none']);
        try {
            $this->assertNotSame(0, (int) $reset($name)['Status']);
        } finally {
            Mail::useConfig(null);
        }
        $this->assertStringStartsWith('The last one failed just now: ', $status());
        $this->assertStringNotContainsString('@', $status());
    }

    public function test_health_notices_a_job_that_stopped(): void
    {
        $status = new EmailStatus();
        $queue = static fn (): array => array_column($status->Health(), null, 'name')['Sending the queue'];
        $this->assertSame('bad', $queue()['state']);
        $this->assertStringContainsString('never run', $queue()['detail']);
        (new MailQueue())->Run();
        $this->assertSame(['ok', 'Last ran just now.'], [$queue()['state'], $queue()['detail']]);
        $this->sql('UPDATE {email_job} SET ok_at = NOW() - INTERVAL 3 HOUR');
        $this->assertSame('bad', $queue()['state']);
        $this->assertStringContainsString('3 hours ago', $queue()['detail']);
        $status->Note('queue', 'the mail server is down');
        $this->assertStringContainsString('the mail server is down', $queue()['detail']);
        $status->Note('queue');
        $this->assertSame('bad', $queue()['state'], 'in the same second, the failure is what is shown');
        $this->sql('UPDATE {email_job} SET failed_at = NOW() - INTERVAL 1 MINUTE');
        $this->assertSame('ok', $queue()['state']);
        Ork3::$Lib->playeremails->Run();
        $this->assertSame('ok', array_column($status->Health(), 'state', 'name')['Finding who is due an email']);
    }

    public function test_a_player(): void
    {
        $this->fixture->turnOnEmail();
        $status = new EmailStatus();
        $why = fn (): array => array_filter(array_column($status->Player($this->player)['would'], 'why', 'name'));
        $this->assertSame([], $why());
        (new MailQueue())->Add($this->player, 'rec_granted', 'Granted', 'x');
        $this->sql("UPDATE {mail_queue} SET status = 'failed', last_error = 'mailbox full', finished_at = NOW()");
        $this->switch->Set(0, 'welcome', false, 1);
        (new EmailPreference())->Save($this->player, true, ['rec_granted', 'second_granted', 'newsletter']);
        $this->sql("INSERT INTO {email_suppression} (address_hash, reason, reported_at) VALUES (SHA2('ec@example.test', 256), 'complaint', NOW())");
        $got = $why();
        $this->assertSame('this email is turned off', $got['Welcome email']);
        $this->assertSame('the player has turned this email off', $got['Announcements and promotions']);
        $this->assertSame('mail to this address was marked as spam', $got['Newsletters']);
        $this->assertArrayNotHasKey('Password resets', $got);
        $had = $status->Player($this->player)['had'];
        $this->assertSame(['Granted', 'failed', 'mailbox full'], [$had[0]['subject'], $had[0]['state'], $had[0]['why']]);
        $this->assertSame([$this->player, 'mailbox full'], [$status->Failures()[0]['id'], $status->Failures()[0]['error']]);
        $this->assertSame(1, array_column($status->Emails(), 'failed', 'type')['rec_granted']);
        $this->sql("UPDATE {mundane} SET email = '' WHERE mundane_id = " . $this->player);
        $this->assertStringContainsString('no email address', $status->Player($this->player)['problem']);
        $this->assertNull($status->Player(0));
    }
}
