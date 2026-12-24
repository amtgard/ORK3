<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The welcome email: who gets it, and what it says about their park. */
final class WelcomeEmailTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;

    /** @var array<string, mixed> */
    private array $parkRow = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . "mail_queue'")->fetchColumn() === false) {
            $this->markTestSkipped('Apply db-migrations/2026-12-24-mail-queue.sql to the test database.');
        }
        $this->park = $this->fixture->firstParkId();
        $this->parkRow = $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->park)->fetch(PDO::FETCH_ASSOC);
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'mail_queue');
    }

    protected function tearDown(): void
    {
        if ($this->parkRow !== []) {
            $pdo = $this->fixture->pdo();
            $pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ?, directions = ?, map_url = ? WHERE park_id = ?')
                ->execute([$this->parkRow['url'], $this->parkRow['directions'], $this->parkRow['map_url'], $this->park]);
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "parkday WHERE description = 'welcome-test'");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'mail_queue');
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function player(string $email): int
    {
        $id = $this->fixture->addPlayer($this->park, 'welcome')['mundane_id'];
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET email = ?, persona = ?, waivered = 0 WHERE mundane_id = ?')
            ->execute([$email, 'Sir <b>Bold</b> & Co', $id]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function queued(): array
    {
        return $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . 'mail_queue')->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    public function test_it_is_built_from_the_players_own_park_and_sent_once(): void
    {
        $pdo = $this->fixture->pdo();
        $pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ?, directions = ? WHERE park_id = ?')
            ->execute(['javascript:alert(1)', "Meet by the **big oak**, see [map](http://x.test)\n<script>x</script>", $this->park]);
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'parkday (park_id, recurrence, week_of_month, week_day, month_day, time, purpose, description,'
            . ' address, city, province, postal_code, google_geocode, location, map_url, location_url)'
            . " VALUES (?, 'weekly', 0, '" . date('l') . "', 0, '13:00:00', 'park-day', 'welcome-test', '1 Elm St', 'Springfield', 'IL', '', '', '', '', '')")
            ->execute([$this->park]);
        $id = $this->player('welcome@example.test');

        $this->assertTrue((new WelcomeEmail())->Queue($id, true));
        $this->assertTrue((new WelcomeEmail())->Queue($id, true));
        $this->assertSame(1, $this->fixture->count('mail_queue', '1 = 1'));

        $mail = $this->queued();
        $this->assertSame('welcome', $mail['type']);
        $today = WelcomeEmail::shortDate(date('Y-m-d'));
        foreach (['html', 'body_text'] as $part) {
            $this->assertStringNotContainsString($today, $mail[$part], 'they are probably at that one');
            $this->assertStringContainsString('Every ' . date('l') . ' at 1:00 PM', $mail[$part]);
            $this->assertStringContainsString('1 Elm St, Springfield, IL', $mail[$part]);
            $this->assertStringContainsString('Meet by the big oak, see map', $mail[$part]);
            $this->assertStringContainsString('one-time essential message', $mail[$part]);
            $this->assertStringContainsString('Keep borrowing gear.', $mail[$part]);
            $this->assertStringNotContainsString('javascript:', $mail[$part]);
        }
        $this->assertStringContainsString('Sir &lt;b&gt;Bold&lt;/b&gt; &amp; Co', $mail['html']);
        $this->assertStringNotContainsString('<script', $mail['html']);
        $this->assertStringNotContainsString(MailQueue::FOOTER, $mail['html']);
        $this->assertStringEndsWith('</html>', trim($mail['html']));
        $this->assertStringNotContainsString('forgotpassword', $mail['html']);
        $this->assertLessThan(100000, strlen($mail['html']), 'Gmail cuts off longer messages');
    }

    public function test_a_player_an_officer_registered_is_told_how_to_get_a_password(): void
    {
        $this->assertTrue((new WelcomeEmail())->Queue($this->player('welcome@example.test'), false));
        $this->assertStringContainsString('Login/forgotpassword', $this->queued()['html']);
        $this->assertStringNotContainsString('already have your first credit', $this->queued()['html']);
    }

    public function test_no_address_means_no_email(): void
    {
        $this->assertFalse((new WelcomeEmail())->Queue($this->player(''), true));
        $this->assertSame([], $this->queued());
    }

    public function test_park_days_read_naturally(): void
    {
        $day = ['Recurrence' => 'weekly', 'WeekDay' => 'Sunday', 'WeekOfMonth' => 3, 'MonthDay' => 22, 'StartDate' => '2026-01-04',
            'WeekInterval' => 2, 'Time' => '18:30:00', 'Purpose' => 'fighter-practice', 'Description' => '', 'Address' => '',
            'City' => '', 'Province' => '', 'PostalCode' => '', 'Location' => '', 'MapUrl' => '', 'Online' => 0];
        $park = ['address' => '9 Oak Ave', 'map' => 'https://park.test/map'];
        $when = static fn (string $r): string => WelcomeEmail::Day(['Recurrence' => $r] + $day, $park, '2026-01-01')['when'];

        $this->assertSame('Every Sunday at 6:30 PM', $when('weekly'));
        $this->assertSame('Every 3rd Sunday at 6:30 PM', $when('week-of-month'));
        $this->assertSame('Every other Sunday at 6:30 PM', $when('every-x-weeks'));
        $this->assertSame('Monthly on the 22nd at 6:30 PM', $when('monthly'));

        $inPerson = WelcomeEmail::Day($day, $park, '2026-01-01');
        $this->assertSame(['2026-01-04', '2026-01-11'], $inPerson['next']);
        $this->assertSame(['9 Oak Ave', 'https://park.test/map'], [$inPerson['where'], $inPerson['map']]);
        $this->assertSame('', WelcomeEmail::Day(['Online' => 1] + $day, $park)['map']);
    }
}
