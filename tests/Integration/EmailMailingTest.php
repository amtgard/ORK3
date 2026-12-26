<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/FakeSmtp.php';

/** Newsletters and announcements: who is chosen, and that each address gets one copy. */
final class EmailMailingTest extends TestCase
{
    private const TABLES = ['email_mailing', 'mail_queue', 'email_optout', 'email_unsubscribe', 'email_suppression', 'email_design', 'email_switch'];

    private LegendFixture $fixture;
    private EmailMailing $mailing;
    private int $park;
    private int $kingdom;
    private string $type;
    private int $n = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        putenv('AMAZON_SES_FEEDBACK_TOPIC=arn:test');
        $this->fixture = LegendFixture::create();
        foreach (self::TABLES as $table) {
            if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")->fetchColumn() === false) {
                $this->markTestSkipped('Apply the db-migrations/2026-12-24-*.sql files to the test database.');
            }
        }
        if (EmailMailing::Missing() !== []) {
            $this->markTestSkipped('This configuration defines the mailing settings as empty.');
        }
        $this->clear();
        $this->mailing = new EmailMailing();
        $this->fixture->turnOnEmail();
        $this->park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
        $design = Ork3::$Lib->emaildesign;
        $this->type = (string) $design->Create('December news', 'newsletter', 1);
        $draft = ['subject' => 'Hail, {{persona}}', 'blocks' => [['type' => 'text', 'text' => 'News for {{persona}}.']]] + $design->Load($this->type)['draft'];
        $this->assertSame(2, $design->Save($this->type, 1, $draft, 1));
    }

    protected function tearDown(): void
    {
        putenv('AMAZON_SES_FEEDBACK_TOPIC');
        if (isset($this->mailing)) {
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
        $this->sql("DELETE FROM {danger_audit} WHERE entity = 'EmailMailing'");
    }

    private function sql(string $sql): void
    {
        $this->fixture->pdo()->exec((string) preg_replace('/\{(\w+)\}/', DB_PREFIX . '$1', $sql));
    }

    /** @param int|null $months how long ago they signed in; null = never */
    private function player(string $email, ?int $months = 1, int $park = 0): int
    {
        $park = $park ?: $this->park;
        $id = $this->fixture->addPlayer($park, 'ml' . ++$this->n)['mundane_id'];
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET email = ?, active = 1 WHERE mundane_id = ?')->execute([$email, $id]);
        if ($months !== null) {
            $a = $this->fixture->addAttendance($park, $this->fixture->kingdomIdForPark($park), $id);
            $this->sql('UPDATE {attendance} SET date = CURDATE() - INTERVAL ' . $months . ' MONTH - INTERVAL 1 DAY WHERE attendance_id = ' . $a);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    private function to(array $audience = []): array
    {
        return EmailMailing::Clean($audience + ['parks' => [$this->park]]);
    }

    /** @return list<int> who was queued by one run, without sending */
    private function fill(int $room = 250): array
    {
        $this->mailing->Fill($room);

        return $this->queued();
    }

    /** @return list<int> */
    private function queued(): array
    {
        return array_map('intval', $this->fixture->pdo()->query('SELECT mundane_id FROM ' . DB_PREFIX . 'mail_queue ORDER BY mundane_id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<string, mixed> $audience */
    private function start(array $audience = [], bool $again = false): string
    {
        return $this->mailing->Start($this->type, 2, $this->to($audience), $again, 1);
    }

    /** @param array<string, mixed> $audience */
    private function reaches(array $audience): int
    {
        return $this->mailing->Count($this->type, EmailMailing::Clean($audience), false)['to'];
    }

    public function test_choosing_who(): void
    {
        $other = $this->fixture->parkOutsideKingdom($this->kingdom);
        $elsewhere = $this->fixture->kingdomIdForPark($other);
        $base = [];
        foreach (['here' => ['parks' => [$this->park]], 'kingdom' => ['kingdoms' => [$this->kingdom]], 'there' => ['parks' => [$other]], 'all' => ['everywhere' => true]] as $k => $a) {
            foreach ([[], ['within' => 6], ['within' => 24, 'away' => 6], ['away' => 24], ['role' => 'park'], ['role' => 'kingdom']] as $i => $rule) {
                $base["$k $i"] = [$a + $rule, $this->reaches($a + $rule)];
            }
        }
        $this->player('new@example.test', 1);
        $this->player('year@example.test', 12);
        $this->player('old@example.test', 40);
        $this->player('never@example.test', null);
        $away = $this->player('away@example.test', 1, $other);
        // Holds office here, plays there.
        $this->fixture->addSeat($this->kingdom, $this->park, 'Champion', $away);
        $king = $this->player('king@example.test', 1, $other);
        $this->fixture->addSeat($this->kingdom, 0, 'Champion', $king);

        $more = array_map(fn (array $b): int => $this->reaches($b[0]) - $b[1], $base);
        $this->assertSame([4, 1, 1, 2, 1, 0], [$more['here 0'], $more['here 1'], $more['here 2'], $more['here 3'], $more['here 4'], $more['here 5']]);
        $this->assertSame([4, 1, 1, 2, 1, 1], [$more['kingdom 0'], $more['kingdom 1'], $more['kingdom 2'], $more['kingdom 3'], $more['kingdom 4'], $more['kingdom 5']]);
        $this->assertSame([2, 2, 0, 0, 0, 0], [$more['there 0'], $more['there 1'], $more['there 2'], $more['there 3'], $more['there 4'], $more['there 5']]);
        $this->assertSame([6, 3, 1, 2, 1, 1], [$more['all 0'], $more['all 1'], $more['all 2'], $more['all 3'], $more['all 4'], $more['all 5']]);

        // Nothing chosen is nobody, never everybody.
        foreach ([[], ['everywhere' => 'true'], ['everywhere' => 1], ['kingdoms' => ['x'], 'parks' => [-1]]] as $none) {
            $this->assertNotSame('', EmailMailing::Problem(EmailMailing::Clean($none)));
            $this->assertSame(0, $this->reaches($none));
        }
        $this->assertNotSame('', EmailMailing::Problem($this->to(['within' => 6, 'away' => 12])));
        $this->assertStringStartsWith('Park officers in ', $this->mailing->Describe($this->to(['role' => 'park', 'within' => 12])));
    }

    public function test_who_is_left_out_and_one_copy_an_address(): void
    {
        $before = $this->mailing->Count($this->type, $this->to(), false);
        $first = $this->player('Family@example.test');
        $this->player('family@example.test ');
        $this->player('');
        $this->player('not an address');
        $off = $this->player('off@example.test');
        $this->player('off@example.test');
        $all = $this->player('all@example.test');
        $announcementsOff = $this->player('ann@example.test');
        $this->player('bounced@example.test');
        $lifted = $this->player('lifted@example.test');
        foreach (['suspended', 'penalty_box', 'is_legend'] as $flag) {
            $this->sql("UPDATE {mundane} SET $flag = 1 WHERE mundane_id = " . $this->player($flag . '@example.test'));
        }
        $this->sql('UPDATE {mundane} SET active = 0 WHERE mundane_id = ' . $this->player('inactive@example.test'));
        $this->sql("INSERT INTO {email_optout} (mundane_id, type, source, created_at) VALUES ($off, 'newsletter', 'unsubscribe', NOW()), ($all, '*', 'profile', NOW()), ($announcementsOff, 'announcement', 'profile', NOW())");
        $this->sql("INSERT INTO {email_suppression} (address_hash, reason, reported_at, lifted_at) VALUES (SHA2('bounced@example.test', 256), 'bounce', '2026-01-01', NULL), (SHA2('lifted@example.test', 256), 'bounce', '2026-01-01', '2026-02-01')");

        $after = $this->mailing->Count($this->type, $this->to(), false);
        $more = array_map(static fn (int $a, int $b): int => $a - $b, $after, $before);
        $this->assertSame(['players' => 10, 'to' => 3, 'none' => 2, 'kingdom' => 0, 'off' => 3, 'held' => 1, 'had' => 0, 'shared' => 1], array_combine(array_keys($after), $more));

        $this->assertSame('', $this->start());
        $queued = $this->fill();
        $this->assertCount($after['to'], $queued);
        $this->assertSame([$first, $announcementsOff, $lifted], array_values(array_filter($queued, static fn (int $id): bool => $id >= $first)));
        $row = $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . 'mail_queue WHERE mundane_id = ' . $first)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('newsletter', $row['type']);
        $this->assertStringContainsString('4907 W 63rd Ave, Arvada, CO 80003-6613', $row['html']);
        $this->assertStringContainsString('4907 W 63rd Ave, Arvada, CO 80003-6613', $row['body_text']);
        $this->assertStringContainsString('/newsletter', $row['unsubscribe_url']);
    }

    public function test_batches_totals_and_sending_it_wider_later(): void
    {
        foreach (range(1, 5) as $i) {
            $this->player("p$i@example.test");
        }
        $total = $this->reaches(['parks' => [$this->park]]);
        $this->assertSame('', $this->start());
        $this->assertStringContainsString('still being sent', $this->start());
        $this->assertCount(2, $this->fill(2));
        $this->assertCount(4, $this->fill(2));

        $smtp = new FakeSmtp();
        try {
            $r = (new MailQueue())->Run();
            $this->assertSame($total, $r['sent'], 'the rest is queued and sent in the same run');
            $this->assertSame('sending', $this->mailing->History($this->type)[0]['status']);
            (new MailQueue())->Run();
        } finally {
            $smtp->stop();
        }
        $done = $this->mailing->History($this->type)[0];
        $this->assertSame(['done', $total, $total, 0], [$done['status'], $done['expected'], $done['sent'], $done['failed']]);
        $this->assertSame(0, $this->fixture->count('mail_queue', "html <> '' OR body_text <> ''"), 'copies are not kept');
        $this->assertFalse(Ork3::$Lib->emaildesign->Delete($this->type), 'it has been sent');

        // Two more join. Sending again reaches only them, unless told otherwise.
        $this->player('late1@example.test');
        $this->player('late2@example.test');
        $count = $this->mailing->Count($this->type, $this->to(), false);
        $this->assertSame([2, $total], [$count['to'], $count['had']]);
        $this->assertSame($total + 2, $this->mailing->Count($this->type, $this->to(), true)['to']);
        $this->assertSame('', $this->start([], true));
        $this->assertCount(2 * $total + 2, $this->fill());

        // Everyone has had the first or second round, so a third without "again" is only for new people.
        $this->sql("UPDATE {email_mailing} SET status = 'done'");
        $this->sql("DELETE FROM {mail_queue} WHERE dedupe_key LIKE '%:2:%'");
        $this->player('late3@example.test');
        $count = $this->mailing->Count($this->type, $this->to(), false);
        $this->assertSame([3, $total], [$count['to'], $count['had']], 'the first round still counts');
        $this->assertSame('', $this->start());
        $this->assertCount($total + 3, $this->fill());
    }

    public function test_copies_that_never_arrived_can_be_sent_again(): void
    {
        $this->player('reject@example.test');
        $this->player('old@example.test');
        $this->start();
        $this->fill();
        $this->sql("UPDATE {mail_queue} q JOIN {mundane} m USING (mundane_id) SET q.created_at = NOW() - INTERVAL 4 DAY WHERE m.email = 'old@example.test'");
        $smtp = new FakeSmtp();
        try {
            (new MailQueue())->Run();
            (new MailQueue())->Run();
        } finally {
            $smtp->stop();
        }
        $done = $this->mailing->History($this->type)[0];
        $this->assertSame(['done', 1, 1], [$done['status'], $done['skipped'], $done['failed']]);
        $this->assertSame(2, $this->mailing->Count($this->type, $this->to(), false)['to']);
    }

    public function test_stopping(): void
    {
        foreach (range(1, 4) as $i) {
            $this->player("s$i@example.test");
        }
        $total = $this->reaches(['parks' => [$this->park]]);
        $this->start();
        $this->fill(2);
        $id = $this->mailing->History($this->type)[0]['id'];
        // Stopped between a run listing what is due and sending it.
        $this->sql("UPDATE {email_mailing} SET status = 'stopped'");
        $smtp = new FakeSmtp();
        try {
            $this->assertSame(0, (new MailQueue())->Run()['sent']);
        } finally {
            $smtp->stop();
        }
        $this->assertSame([], $this->queued());
        $this->sql("UPDATE {email_mailing} SET status = 'sending'");
        $this->fill(1);
        $this->assertTrue($this->mailing->Stop($id, 1));
        $this->assertFalse($this->mailing->Stop($id, 1));
        $this->assertSame([], $this->fill());
        $this->assertSame($total, $this->reaches(['parks' => [$this->park]]), 'nobody counts as having had it');
    }

    public function test_turning_the_kind_off_stops_it(): void
    {
        $this->player('o1@example.test');
        $this->player('o2@example.test');
        $this->start();
        $this->fill(1);
        Ork3::$Lib->emailswitch->Set(0, 'newsletter', false, 1);
        $smtp = new FakeSmtp();
        try {
            $this->assertSame(0, (new MailQueue())->Run()['sent']);
        } finally {
            $smtp->stop();
        }
        $this->assertSame([], $this->queued());
        $last = $this->mailing->Recent()[0];
        $this->assertSame(['stopped', 'This kind of email was turned off.'], [$last['status'], $last['note']]);
        $this->assertStringContainsString('turned off', $this->start());
        Ork3::$Lib->emailswitch->Set(0, 'newsletter', true, 1);
        $this->assertSame('', $this->start(), 'the rest can still be sent');
    }

    public function test_it_stops_itself(): void
    {
        foreach (range(1, 3) as $i) {
            $this->player("b$i@example.test");
        }
        $note = fn (): array => array_intersect_key($this->mailing->History($this->type)[0], ['status' => 1, 'note' => 1]);
        $bounces = function (int $n, string $when): void {
            foreach (range(1, $n) as $i) {
                $this->sql("INSERT INTO {email_suppression} (address_hash, reason, reported_at) VALUES (SHA2(RAND(), 256), 'bounce', $when)");
            }
        };
        $this->start();
        $bounces(30, 'UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $bounces(9, 'UTC_TIMESTAMP() + INTERVAL 1 SECOND');
        $this->fill(1);
        $this->assertSame('sending', $note()['status'], 'earlier bounces and a few new ones do not count');
        $bounces(1, 'UTC_TIMESTAMP() + INTERVAL 1 SECOND');
        $this->fill(1);
        $this->assertSame('stopped', $note()['status']);
        $this->assertStringContainsString('bounced (10)', $note()['note']);

        $this->sql('DELETE FROM {email_suppression}');
        $this->start();
        $this->sql("UPDATE {email_mailing} SET queued_at = NOW() - INTERVAL 4 DAY WHERE status = 'sending'");
        $this->fill();
        $this->assertStringContainsString('out of date', $note()['note']);
    }

    public function test_what_cannot_be_sent(): void
    {
        $this->player('x@example.test');
        $this->assertStringContainsString('changed', $this->mailing->Start($this->type, 1, $this->to(), false, 1));
        $this->assertStringContainsString('changed', $this->mailing->Start('welcome', 0, $this->to(), false, 1));
        $this->assertNotSame('', $this->mailing->Start($this->type, 2, [], false, 1));
        $lapsed = (string) Ork3::$Lib->emaildesign->Create('Come back', 'simple', 1);
        $this->assertStringContainsString('changed', $this->mailing->Start($lapsed, 1, $this->to(), false, 1));
        $this->assertNotSame([], Ork3::$Lib->emaildesign->Publish($this->type, 2, 1)['problems'], 'mailings are not published');
        putenv('AMAZON_SES_FEEDBACK_TOPIC');
        $this->assertStringContainsString('not ready', $this->start());
        $this->assertSame(0, $this->fixture->count('email_mailing', '1 = 1'));
    }

    public function test_it_does_not_start_when_it_cannot_tell_whether_it_is_being_sent(): void
    {
        $this->player('x@example.test');
        global $DB;
        $real = $DB;
        // Everything works but reading the history.
        $DB = new class ($real) {
            public function __construct(private object $real)
            {
            }

            public function __set(string $name, mixed $value): void
            {
                $this->real->$name = $value;
            }

            public function __call(string $method, array $args): mixed
            {
                return str_starts_with((string) ($args[0] ?? ''), 'SELECT c.n,') ? false : $this->real->$method(...$args);
            }
        };
        try {
            $mailing = new EmailMailing();
        } finally {
            $DB = $real;
        }
        $this->assertNull($mailing->History($this->type));
        $this->assertStringContainsString('could not check', $mailing->Start($this->type, 2, $this->to(), false, 1));
        $this->assertSame(0, $this->fixture->count('email_mailing', '1 = 1'));
        $this->assertSame('', $this->start());
    }

    public function test_the_real_ses_needs_a_real_topic(): void
    {
        try {
            foreach (['email-smtp.us-east-1.amazonaws.com' => false, 'ork3-php8-mail' => true] as $host => $ready) {
                Mail::useConfig(['host' => $host]);
                putenv('AMAZON_SES_FEEDBACK_TOPIC=dev');
                $this->assertSame($ready, EmailMailing::Missing() === [], $host);
                putenv('AMAZON_SES_FEEDBACK_TOPIC=arn:aws:sns:us-east-1:123456789012:ses');
                $this->assertSame([], EmailMailing::Missing(), $host);
            }
        } finally {
            Mail::useConfig(null);
        }
    }

    public function test_other_mail_goes_first(): void
    {
        $this->player('m1@example.test');
        $wait = $this->player('m2@example.test');
        $this->start();
        $this->fill();
        $this->assertTrue((new MailQueue())->Add($wait, 'rec_granted', 'First', 'x'));
        $smtp = new FakeSmtp();
        try {
            (new MailQueue())->Run(1);
        } finally {
            $smtp->stop();
        }
        $this->assertSame('rec_granted', $this->fixture->value('mail_queue', 'type', "status = 'sent'"));
    }
}
