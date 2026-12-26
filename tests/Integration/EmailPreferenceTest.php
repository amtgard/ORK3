<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/FakeSmtp.php';

/**
 * Email preferences and unsubscribe, registering without an email, and keeping
 * a username that is an email address private.
 */
final class EmailPreferenceTest extends TestCase
{
    private LegendFixture $fixture;
    private FakeSmtp $smtp;
    private MailQueue $queue;
    private EmailPreference $prefs;
    private int $player = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        foreach (['mail_queue' => 'mail-queue', 'email_optout' => 'email-preferences', 'email_switch' => 'email-console'] as $table => $file) {
            if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")->fetchColumn() === false) {
                $this->markTestSkipped('Apply db-migrations/2026-12-24-' . $file . '.sql to the test database.');
            }
        }
        $this->clear();
        $this->fixture->turnOnEmail();
        $this->smtp = new FakeSmtp();
        $this->queue = new MailQueue();
        $this->prefs = new EmailPreference();
        $this->player = $this->player('ep', 'ep@example.test');
    }

    protected function tearDown(): void
    {
        if (isset($this->smtp)) {
            $this->smtp->stop();
            $this->clear();
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
        unset($_SESSION['is_authorized_mundane_id']);
    }

    private function clear(): void
    {
        foreach (['mail_queue', 'email_optout', 'email_unsubscribe', 'email_switch'] as $table) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . $table);
        }
    }

    private function player(string $suffix, string $email): int
    {
        $id = $this->fixture->addPlayer($this->fixture->firstParkId(), $suffix)['mundane_id'];
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET email = ? WHERE mundane_id = ?')->execute([$email, $id]);

        return $id;
    }

    private function add(string $type = 'rec_granted'): bool
    {
        return $this->queue->Add($this->player, $type, 'Subject', '<p>Body</p>');
    }

    private function token(int $player): string
    {
        return (string) $this->fixture->pdo()->query(
            'SELECT token FROM ' . DB_PREFIX . 'email_unsubscribe WHERE mundane_id = ' . $player
        )->fetchColumn();
    }

    // ---- Preferences -------------------------------------------------------

    public function test_every_optional_type_starts_on_and_goes_off_on_its_own(): void
    {
        $this->assertSame(['All' => true, 'Types' => ['rec_granted' => true, 'second_granted' => true, 'newsletter' => true, 'announcement' => true, 'missed_you' => true]], $this->prefs->Get($this->player));

        $this->assertTrue($this->prefs->Save($this->player, true, ['second_granted']));

        $this->assertFalse($this->add('rec_granted'));
        $this->assertTrue($this->add('second_granted'));
    }

    public function test_all_off_keeps_each_choice_for_when_it_is_turned_back_on(): void
    {
        $this->prefs->Save($this->player, false, ['second_granted']);
        $this->assertFalse($this->add('second_granted'));

        $this->prefs->Save($this->player, true, ['second_granted']);
        $this->assertSame(['All' => true, 'Types' => ['rec_granted' => false, 'second_granted' => true, 'newsletter' => false, 'announcement' => false, 'missed_you' => false]], $this->prefs->Get($this->player));
    }

    public function test_saving_changes_only_what_was_shown(): void
    {
        $this->assertTrue($this->prefs->Save($this->player, true, ['second_granted'], ['rec_granted', 'second_granted', 'password_reset', 'nonsense']));

        $this->assertSame(['rec_granted' => false, 'second_granted' => true, 'newsletter' => true, 'announcement' => true, 'missed_you' => true], $this->prefs->Get($this->player)['Types']);
        $this->assertSame(1, $this->fixture->count('email_optout', '1 = 1'));
    }

    public function test_an_unsubscribe_link_still_offers_a_kind_that_is_turned_off(): void
    {
        $this->add();
        $token = $this->token($this->player);
        Ork3::$Lib->emailswitch->Set(0, 'rec_granted', false, 1);
        try {
            $link = $this->prefs->Describe($token, 'rec_granted');
        } finally {
            Ork3::$Lib->emailswitch->Set(0, 'rec_granted', true, 1);
        }
        $this->assertSame(['rec_granted', true], [$link['Type'], $link['On']]);
        $this->assertSame('', $this->prefs->Describe($token, 'password_reset')['Type']);
    }

    public function test_essential_mail_ignores_preferences_and_unknown_types_are_refused(): void
    {
        $this->prefs->Save($this->player, false, []);

        $this->assertTrue($this->prefs->Allows($this->player, 'password_reset'));
        $this->assertTrue($this->prefs->Allows($this->player, 'sign_in_code'));
        $this->assertFalse($this->add('no_such_type'));
        $this->assertSame(0, $this->fixture->count('mail_queue', '1 = 1'));
    }

    public function test_turned_off_after_queuing_is_not_sent(): void
    {
        $this->assertTrue($this->add());
        $this->prefs->Save($this->player, true, []);

        $r = $this->queue->Run();

        $this->assertSame([0, 1], [$r['sent'], $r['skipped']]);
    }

    public function test_mail_that_waited_for_days_is_dropped(): void
    {
        $this->add();
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mail_queue SET created_at = NOW() - INTERVAL 4 DAY');

        $this->assertSame(0, $this->queue->Run()['sent']);
        $this->assertSame(1, $this->fixture->count('mail_queue', "status = 'skipped'"));
    }

    public function test_a_granted_recommendation_emails_those_who_want_it(): void
    {
        $pdo = $this->fixture->pdo();
        $ka = $pdo->query('SELECT kingdomaward_id, award_id FROM ' . DB_PREFIX . 'kingdomaward LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (!$ka) {
            $this->markTestSkipped('No kingdomaward in the sandbox.');
        }
        $recipient = $this->player('eprecipient', 'recipient@example.test');
        $off = $this->player('epoff', 'off@example.test');
        $this->prefs->Save($off, true, ['rec_granted']);
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'recommendations (mundane_id, kingdomaward_id, award_id, rank, recommended_by_id, date_recommended, reason)'
            . ' VALUES (?, ?, ?, 1, ?, CURDATE(), ?)')->execute([$recipient, $ka['kingdomaward_id'], $ka['award_id'], $this->player, 'test']);
        $rec = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'recommendation_seconds (recommendations_id, supporter_mundane_id, notes) VALUES (?, ?, ?)')
            ->execute([$rec, $off, '']);
        try {
            (new Notification())->notifyRecommendationGranted($rec, 0);

            $this->assertSame(1, $this->fixture->count('mail_queue', "type = 'rec_granted' AND mundane_id = " . $this->player));
            $this->assertSame(1, $this->fixture->count('mail_queue', '1 = 1'), 'the seconder turned theirs off, the recipient gets none');
            $this->assertSame(1, $this->fixture->count('notification', 'mundane_id = ' . $off), 'but still gets the notice on the site');
        } finally {
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id IN (' . $this->player . ', ' . $off . ')');
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'recommendation_seconds WHERE recommendations_id = ' . $rec);
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'recommendations WHERE recommendations_id = ' . $rec);
        }
    }

    // ---- Unsubscribe -------------------------------------------------------

    public function test_message_carries_a_working_unsubscribe_link(): void
    {
        $this->add();
        $this->assertSame(1, $this->queue->Run()['sent']);

        // The header is folded over lines in transit.
        $sent = preg_replace("/\r?\n[ \t]+/", ' ', $this->smtp->received());
        $this->assertSame(1, preg_match('#List-Unsubscribe: <\S+Unsubscribe/index/([a-f0-9]{32})/rec_granted>#', $sent, $m), $sent);
        $this->assertStringContainsString('You received this because you recommended this award on the ORK.', $sent);
        $this->assertTrue($this->prefs->Unsubscribe($m[1], 'rec_granted'));
        $this->assertFalse($this->add('rec_granted'));
        $this->assertTrue($this->add('second_granted'));
        $this->assertSame($m[1], $this->token($this->player), 'the same link every time');

        $this->assertTrue($this->prefs->Unsubscribe($m[1], EmailPreference::ALL));
        $this->assertFalse($this->add('second_granted'));
    }

    public function test_unsubscribe_refuses_bad_links_and_essential_types(): void
    {
        $this->add();
        $token = $this->token($this->player);

        $this->assertFalse($this->prefs->Unsubscribe($token, 'password_reset'));
        $this->assertFalse($this->prefs->Unsubscribe($token, 'no_such_type'));
        $this->assertFalse($this->prefs->Unsubscribe(str_repeat('0', 32), 'rec_granted'));
        $this->assertFalse($this->prefs->Unsubscribe("' OR 1=1 -- ", 'rec_granted'));
        $this->assertNull($this->prefs->Describe('', 'rec_granted'));
        $this->assertSame('', $this->prefs->Describe($token, 'retired_type')['Type'] ?? null);
        $this->assertTrue($this->prefs->Allows($this->player, 'rec_granted'));
    }

    public function test_after_a_merge_off_wins_and_old_links_still_work(): void
    {
        $into = $this->player('epinto', 'into@example.test');
        $this->add();
        $token = $this->token($this->player);
        $this->prefs->Save($this->player, true, ['second_granted']);
        $this->prefs->Save($into, true, ['rec_granted', 'second_granted']);

        $this->prefs->Merge($this->player, $into);

        $this->assertFalse($this->prefs->Allows($into, 'rec_granted'));
        $this->assertTrue($this->prefs->Allows($into, 'second_granted'));
        $this->assertTrue($this->prefs->Unsubscribe($token, 'second_granted'));
        $this->assertFalse($this->prefs->Allows($into, 'second_granted'));
    }

    // ---- Registering -------------------------------------------------------

    public function test_registering_without_an_email_must_be_confirmed(): void
    {
        $this->assertSame('', Player::RegistrationEmailError('a@example.test', false));
        $this->assertNotSame('', Player::RegistrationEmailError('', false));
        $this->assertSame('', Player::RegistrationEmailError('', true));
        $this->assertNotSame('', Player::RegistrationEmailError('nonsense', true));
    }

    public function test_self_registration_with_and_without_an_email(): void
    {
        $noEmail = 'epnone' . bin2hex(random_bytes(4));
        $email = 'ep' . bin2hex(random_bytes(4)) . '@example.test';
        $request = ['SelfRegToken' => $this->link(), 'Persona' => 'EP', 'UserName' => $noEmail, 'Password' => 'long enough', 'Email' => ''];
        try {
            $this->assertNotSame(0, (int) (new Player())->SelfRegister($request)['Status']);
            $this->assertSame(0, $this->fixture->count('mundane', "username = '$noEmail'"));

            // Other players have no email either; that is not a duplicate.
            $this->player('epblank', '');
            $r = (new Player())->SelfRegister(['EmailDeclined' => true] + $request);
            $this->assertSame(0, (int) $r['Status'], print_r($r, true));

            $r = (new Player())->SelfRegister(['SelfRegToken' => $this->link(), 'Email' => $email, 'UserName' => $email] + $request);
            $this->assertSame(0, (int) $r['Status'], print_r($r, true));
            $login = (new Authorization())->Authorize_h(['UserName' => $email, 'Password' => 'long enough', 'Token' => null]);
            $this->assertSame(0, $login['Status']['Status'], 'the email works as the username');
        } finally {
            $pdo = $this->fixture->pdo();
            foreach ($pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . "mundane WHERE username IN ('$noEmail', '$email')")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                foreach (['attendance', 'session', 'mundane'] as $table) {
                    $pdo->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE mundane_id = ' . (int) $id);
                }
            }
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "selfreg_link WHERE token LIKE 'e9e9%'");
        }
    }

    private function link(): string
    {
        $token = 'e9e9' . bin2hex(random_bytes(22));
        $this->fixture->pdo()->prepare(
            'INSERT INTO ' . DB_PREFIX . 'selfreg_link (token, park_id, created_by, expires_at, created_at) VALUES (?, ?, 1, NOW() + INTERVAL 1 DAY, NOW())'
        )->execute([$token, $this->fixture->firstParkId()]);

        return $token;
    }

    // ---- Usernames that are an email address -------------------------------

    public function test_an_email_username_is_not_shown_or_searchable(): void
    {
        $tag = 'epq' . bin2hex(random_bytes(4));
        $set = $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET username = ?, persona = ? WHERE mundane_id = ?');
        $set->execute([$tag . '@example.test', 'Zorblax Quill', $this->player]);
        $search = new SearchService();
        $found = fn (?string $type, string $term): array => array_column($search->Player($type, $term), 'UserName', 'MundaneId');

        $this->assertSame('', (new Player())->GetPlayer(['MundaneId' => $this->player, 'Token' => ''])['Player']['UserName']);
        foreach ([null, 'USER'] as $type) {
            $this->assertSame([], $found($type, $tag), 'by the start of the address');
            $this->assertSame([], $found($type, $tag . '@example.test'));
        }
        $this->assertSame([$this->player => ''], $found(null, 'Zorblax'), 'still found by persona');

        $set->execute([$tag, 'Zorblax Quill', $this->player]);
        $this->assertSame([$this->player => $tag], $found('USER', $tag), 'an ordinary username is as before');
        $this->assertSame([$this->player => $tag], $found(null, $tag));
    }
}
