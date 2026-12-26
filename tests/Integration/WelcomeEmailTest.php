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
        foreach (['mail_queue' => 'mail-queue', 'email_once' => 'new-player-email', 'email_design' => 'email-design', 'email_switch' => 'email-console'] as $table => $file) {
            if ($this->fixture->pdo()->query("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")->fetchColumn() === false) {
                $this->markTestSkipped('Apply db-migrations/2026-12-24-' . $file . '.sql to the test database.');
            }
        }
        $this->park = $this->fixture->firstParkId();
        $this->parkRow = $this->fixture->pdo()->query('SELECT * FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->park)->fetch(PDO::FETCH_ASSOC);
        $this->clear();
        $this->fixture->turnOnEmail();
    }

    private function clear(): void
    {
        foreach (['mail_queue', 'new_player_email', 'email_once', 'email_design', 'email_switch'] as $table) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . $table);
        }
    }

    protected function tearDown(): void
    {
        if ($this->parkRow !== []) {
            $pdo = $this->fixture->pdo();
            $pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ?, directions = ?, map_url = ? WHERE park_id = ?')
                ->execute([$this->parkRow['url'], $this->parkRow['directions'], $this->parkRow['map_url'], $this->park]);
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "parkday WHERE description = 'welcome-test'");
            $this->clear();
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

        (new PlayerEmails())->Registered($id, true);
        (new PlayerEmails())->Registered($id, true);
        $this->assertSame(1, $this->fixture->count('mail_queue', '1 = 1'));

        $mail = $this->queued();
        $this->assertSame('welcome', $mail['type']);
        $today = ParkEmail::shortDate(date('Y-m-d'));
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
        (new PlayerEmails())->Registered($this->player('welcome@example.test'), false);
        $this->assertStringContainsString('Login/forgotpassword', $this->queued()['html']);
        $this->assertStringNotContainsString('already have your first credit', $this->queued()['html']);
    }

    public function test_no_address_means_no_email(): void
    {
        (new PlayerEmails())->Registered($this->player(''), true);
        $this->assertSame([], $this->queued());
    }

    public function test_park_days_read_naturally(): void
    {
        $day = ['ParkDayId' => 7, 'Recurrence' => 'weekly', 'WeekDay' => 'Sunday', 'WeekOfMonth' => 3, 'MonthDay' => 22, 'StartDate' => '2026-01-04',
            'WeekInterval' => 2, 'Time' => '18:30:00', 'Purpose' => 'fighter-practice', 'Description' => '', 'Address' => '',
            'City' => '', 'Province' => '', 'PostalCode' => '', 'Location' => '', 'MapUrl' => '', 'Online' => 0];
        $park = ['name' => 'Oakhold', 'url' => 'https://ork.test/park', 'address' => '9 Oak Ave', 'map' => 'https://park.test/map'];
        $when = static fn (string $r): string => ParkEmail::Day(['Recurrence' => $r] + $day, $park, '2026-01-01')['when'];

        $this->assertSame('Every Sunday at 6:30 PM', $when('weekly'));
        $this->assertSame('Every 3rd Sunday at 6:30 PM', $when('week-of-month'));
        $this->assertSame('Every other Sunday at 6:30 PM', $when('every-x-weeks'));
        $this->assertSame('Monthly on the 22nd at 6:30 PM', $when('monthly'));

        $inPerson = ParkEmail::Day($day, $park, '2026-01-01');
        $this->assertSame(['2026-01-04', '2026-01-11'], $inPerson['next']);
        $this->assertSame(['9 Oak Ave', 'https://park.test/map'], [$inPerson['where'], $inPerson['map']]);
        $this->assertSame('', ParkEmail::Day(['Online' => 1] + $day, $park)['map']);
    }

    public function test_add_to_calendar_repeats_the_way_the_park_day_does(): void
    {
        $day = ['ParkDayId' => 7, 'Recurrence' => 'weekly', 'WeekDay' => 'Sunday', 'WeekOfMonth' => 3, 'MonthDay' => 22,
            'StartDate' => '2026-01-04', 'WeekInterval' => 2, 'Time' => '22:30:00'];
        $query = static function (array $day): array {
            $links = ParkDayCalendar::Links($day, 'Oakhold Park Day', '9 Oak Ave', 'https://ork.test/park', '2026-01-05');
            parse_str((string) parse_url($links['google'], PHP_URL_QUERY), $q);

            return [$q['dates'], $q['recur']];
        };

        $this->assertSame(['20260111T223000/20260112T013000', 'RRULE:FREQ=WEEKLY;BYDAY=SU'], $query($day));
        $this->assertSame(['20260118T223000/20260119T013000', 'RRULE:FREQ=MONTHLY;BYDAY=3SU'], $query(['Recurrence' => 'week-of-month'] + $day));
        $this->assertSame(['20260118T223000/20260119T013000', 'RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=SU'], $query(['Recurrence' => 'every-x-weeks'] + $day));
        $this->assertSame(['20260122T223000/20260123T013000', 'RRULE:FREQ=MONTHLY;BYMONTHDAY=22'], $query(['Recurrence' => 'monthly'] + $day));
        $this->assertNull(ParkDayCalendar::Links(['WeekDay' => 'None'] + $day, 'x', '', ''), 'nothing coming up, nothing to add');
    }

    public function test_the_calendar_file_matches_the_park_day(): void
    {
        $pdo = $this->fixture->pdo();
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'parkday (park_id, recurrence, week_of_month, week_day, month_day, time, purpose, description,'
            . ' address, city, province, postal_code, google_geocode, location, map_url, location_url)'
            . " VALUES (?, 'weekly', 0, 'Saturday', 0, '13:00:00', 'park-day', 'welcome-test', '1 Elm St; rear', 'Springfield', 'IL', '', '', '', '', '')")
            ->execute([$this->park]);
        $ics = (string) (new ParkDayCalendar())->Ics((int) $pdo->lastInsertId(), '2026-01-01');

        $this->assertStringContainsString("DTSTART:20260103T130000\r\nDTEND:20260103T160000\r\nRRULE:FREQ=WEEKLY;BYDAY=SA\r\n", $ics);
        $this->assertStringContainsString('LOCATION:1 Elm St\; rear\, Springfield\, IL', $ics);
        $this->assertStringEndsWith("END:VEVENT\r\nEND:VCALENDAR\r\n", $ics);
        $this->assertNull((new ParkDayCalendar())->Ics(999999999));
    }
}
