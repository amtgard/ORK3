<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Email from the designer to new players: who is due, and never twice. */
final class PlayerEmailsTest extends TestCase
{
    private LegendFixture $fixture;
    private PlayerEmails $email;
    private int $park = 0;
    private int $regular = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        foreach (['mail_queue' => 'mail-queue', 'email_optout' => 'email-preferences', 'email_once' => 'new-player-email', 'email_design' => 'email-design', 'email_switch' => 'email-console'] as $table => $file) {
            if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")->fetchColumn() === false) {
                $this->markTestSkipped('Apply db-migrations/2026-12-24-' . $file . '.sql to the test database.');
            }
        }
        $this->clear();
        $this->email = new PlayerEmails();
        $this->fixture->turnOnEmail();
        $this->park = $this->fixture->firstParkId();
        // Someone still plays here, so the park's sign-ins are being entered.
        $this->regular = $this->fixture->addPlayer($this->park, 'regular')['mundane_id'];
        $this->signIn($this->regular, 2);
    }

    protected function tearDown(): void
    {
        if (isset($this->email)) {
            $this->clear();
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function clear(): void
    {
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE note = 'missed-test'");
        foreach (['mail_queue', 'email_optout', 'email_unsubscribe', 'new_player_email', 'email_once', 'email_design', 'email_switch'] as $table) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . $table);
        }
    }

    private function newPlayer(int $registeredDaysAgo, string $email = 'new@example.test'): int
    {
        $id = $this->fixture->addPlayer($this->park, 'missed')['mundane_id'];
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET email = ?, active = 1 WHERE mundane_id = ?')->execute([$email, $id]);
        $this->email->Registered($id, false);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'new_player_email SET registered_at = NOW() - INTERVAL ' . $registeredDaysAgo
            . ' DAY WHERE mundane_id = ' . $id);

        return $id;
    }

    private function signIn(int $player, int $daysAgo): void
    {
        $this->fixture->pdo()->exec('INSERT INTO ' . DB_PREFIX . 'attendance (mundane_id, class_id, date, park_id, kingdom_id, event_id,'
            . ' event_calendardetail_id, credits, persona, flavor, note) VALUES (' . $player . ', 6, CURDATE() - INTERVAL ' . $daysAgo . ' DAY, '
            . $this->park . ", 0, 0, 0, 1, '', '', 'missed-test')");
    }

    public function test_sent_from_three_weeks_after_the_last_sign_in(): void
    {
        $this->newPlayer(20);
        $this->newPlayer(28);
        $back = $this->newPlayer(60);
        $this->signIn($back, 5);
        $this->assertSame(0, $this->email->Run(), 'too soon, too late, and still playing');

        $neverSignedIn = $this->newPlayer(21);
        $lapsed = $this->newPlayer(60);
        $this->signIn($lapsed, 40);
        $this->signIn($lapsed, 22);
        $this->assertSame(2, $this->email->Run());
        $this->assertSame(2, $this->fixture->count('mail_queue', "type = 'missed_you' AND mundane_id IN (" . $neverSignedIn . ', ' . $lapsed . ')'));
    }

    public function test_once_ever_even_after_the_queue_has_forgotten_it(): void
    {
        $id = $this->newPlayer(200);
        $this->signIn($id, 22);
        $this->assertSame(1, $this->email->Run());
        $this->assertSame(0, $this->email->Run());

        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'mail_queue');
        $this->email->Registered($id, false);
        $this->assertSame(0, $this->email->Run());
    }

    public function test_skipped_unsent_does_not_count_as_had(): void
    {
        $id = $this->newPlayer(200);
        $this->signIn($id, 22);
        $this->assertSame(1, $this->email->Run());
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "mail_queue WHERE type <> 'missed_you'");
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mail_queue SET created_at = NOW() - INTERVAL 4 DAY');

        (new MailQueue())->Run();

        $this->assertSame(0, $this->fixture->count('email_once', "type = 'missed_you' AND mundane_id = " . $id));
        $this->assertSame(1, $this->email->Run(), 'they can still get it');
    }

    public function test_one_bad_player_does_not_stop_the_rest(): void
    {
        $bad = $this->newPlayer(21, 'bad@example.test');
        $this->newPlayer(21, 'good@example.test');
        $real = Ork3::$Lib->mailqueue;
        $broken = new class ($bad) extends MailQueue {
            public function __construct(private int $bad)
            {
                parent::__construct();
            }

            public function Add(int $mundaneId, string $type, string $subject, string $html, string $text = '', ?string $dedupeKey = null, ?int $mailingId = null): bool
            {
                return $mundaneId === $this->bad ? throw new RuntimeException('bad data') : parent::Add($mundaneId, $type, $subject, $html, $text, $dedupeKey, $mailingId);
            }
        };
        $log = ini_set('error_log', '/dev/null');
        Ork3::$Lib->mailqueue = $broken;
        try {
            $this->assertSame(1, $this->email->Run());
        } finally {
            Ork3::$Lib->mailqueue = $real;
            ini_set('error_log', (string) $log);
        }
        $this->assertStringContainsString('bad data', (string) $this->fixture->value('email_job', 'error', "job = 'daily'"));
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "email_job WHERE job = 'daily'");
    }

    public function test_long_time_players_are_never_sent_it(): void
    {
        $veteran = $this->fixture->addPlayer($this->park, 'veteran')['mundane_id'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET email = 'vet@example.test', active = 1 WHERE mundane_id = " . $veteran);
        $this->signIn($veteran, 22);
        $this->assertSame(0, $this->email->Run());
    }

    public function test_not_sent_while_the_park_has_no_sign_ins(): void
    {
        $this->newPlayer(22);
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE note = 'missed-test'");
        if ($this->fixture->count('attendance', 'park_id = ' . $this->park . ' AND date > CURDATE() - INTERVAL 21 DAY') > 0) {
            $this->markTestSkipped('The sandbox park has recent sign-ins.');
        }
        $this->assertSame(0, $this->email->Run());
    }

    public function test_turned_off_means_not_sent_and_not_used_up(): void
    {
        $id = $this->newPlayer(22);
        $prefs = new EmailPreference();
        $prefs->Save($id, true, ['rec_granted']);
        $this->assertSame(0, $this->email->Run());

        $prefs->Save($id, true, ['rec_granted', 'missed_you']);
        $this->assertSame(1, $this->email->Run());
        $mail = $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . "mail_queue WHERE type = 'missed_you'")->fetch(PDO::FETCH_ASSOC);
        $this->assertStringContainsString('/missed_you', $mail['unsubscribe_url']);
        $this->assertStringContainsString('We missed you', $mail['html']);
        $this->assertStringContainsString('Unsubscribe', $mail['html']);
        $this->assertStringEndsWith('</html>', trim($mail['html']));
    }

    public function test_a_merge_does_not_earn_a_second_one(): void
    {
        $sent = $this->newPlayer(22);
        $this->assertSame(1, $this->email->Run());
        $kept = $this->newPlayer(22);
        $this->email->Merge($sent, $kept);
        $this->assertSame(0, $this->email->Run());

        $this->email->Merge($kept, $this->regular);
        $this->assertSame(0, $this->fixture->count('new_player_email', '1 = 1'), 'an older record stays unwatched');
    }

    public function test_a_custom_email_goes_out_once_published_and_stops_when_stopped(): void
    {
        $designs = new EmailDesign();
        $type = (string) $designs->Create('Ten weeks in', 'simple', $this->regular);
        $design = ['days' => 70, 'subject' => 'Still here, {{persona}}?', 'blocks' => [['type' => 'text', 'text' => 'Hello from {{park}}.']]]
            + $designs->Load($type)['draft'];
        $this->assertSame(2, $designs->Save($type, 1, $design, $this->regular));
        $prefs = new EmailPreference();
        $id = $this->newPlayer(72);
        $this->assertSame(0, $this->email->Run(), 'a draft is not sent');
        $this->assertArrayNotHasKey($type, $prefs->Get($id)['Types']);

        $this->assertSame(3, $designs->Publish($type, 2, $this->regular)['revision']);
        $this->assertSame(0, $this->email->Run(), 'their kingdom has not turned it on');
        $this->assertArrayNotHasKey($type, $prefs->Get($id)['Types']);
        $this->fixture->turnOnEmail($type);
        $this->assertTrue($prefs->Get($id)['Types'][$type], 'on until they turn it off');
        $this->assertSame(1, $this->email->Run());
        $this->assertSame(0, $this->email->Run());
        $mail = $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . "mail_queue WHERE type = '" . $type . "'")->fetch(PDO::FETCH_ASSOC);
        $this->assertStringStartsWith('Still here, ', $mail['subject']);
        $this->assertStringContainsString('at a park for 10 weeks.', $mail['body_text']);
        $token = explode('/', $mail['unsubscribe_url']);

        $this->assertTrue(Ork3::$Lib->emailswitch->Set(0, $type, false, $this->regular));
        $this->assertFalse($prefs->Allows($id, $type), 'copies already queued are not sent');
        $this->assertArrayNotHasKey($type, $prefs->Get($id)['Types']);
        $this->assertTrue($prefs->Unsubscribe($token[count($token) - 2], $type), 'a link already sent still works');
        $this->assertSame(1, $this->fixture->count('email_optout', "type = '" . $type . "'"));
    }

    public function test_some_days_after_registering_whether_or_not_they_still_play(): void
    {
        $designs = Ork3::$Lib->emaildesign;
        $type = (string) $designs->Create('Two weeks in', 'simple', 1);
        $designs->Save($type, 1, ['trigger' => 'after', 'days' => 14, 'subject' => 'Two weeks!', 'blocks' => [['type' => 'text', 'text' => 'Hi']]]
            + $designs->Load($type)['draft'], 1);
        $this->assertSame([], $designs->Publish($type, 2, 1)['problems']);
        $this->fixture->turnOnEmail($type);

        $this->newPlayer(13);
        $this->newPlayer(21 + 7);
        $id = $this->newPlayer(15);
        $this->signIn($id, 1);
        $this->assertSame(1, $this->email->Run());
        $this->assertSame(1, $this->fixture->count('mail_queue', "type = '" . $type . "' AND mundane_id = " . $id));
        $this->assertSame(0, $this->email->Run());
    }

    public function test_news_about_an_award_is_told_once_to_those_who_want_it(): void
    {
        $id = $this->newPlayer(1);
        $tags = ['recipient' => 'Mira <3', 'award' => 'Order of the Rose', 'recipient_link' => 'https://ork.test/p'];
        $this->assertTrue($this->email->Notify('rec_granted', $id, $tags, '77'));
        $this->email->Notify('rec_granted', $id, $tags, '77');
        $this->assertSame(1, $this->fixture->count('mail_queue', "type = 'rec_granted'"));
        $this->email->Notify('rec_granted', $id, $tags, '78');
        $this->assertSame(2, $this->fixture->count('mail_queue', "type = 'rec_granted'"));
        $html = (string) $this->fixture->pdo()->query('SELECT html FROM ' . DB_PREFIX . "mail_queue WHERE type = 'rec_granted' LIMIT 1")->fetchColumn();
        $this->assertStringContainsString('Mira &lt;3', $html);
        $this->assertStringContainsString('https://ork.test/p', $html);

        (new EmailPreference())->Save($id, true, ['second_granted']);
        $this->assertFalse($this->email->Notify('rec_granted', $id, $tags, '79'));
        $this->assertTrue($this->email->Notify('second_granted', $id, $tags, '79'));
        $this->assertFalse($this->email->Notify('nothing', $id, $tags, '79'));
    }
}
