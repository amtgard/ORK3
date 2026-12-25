<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpBrand::draftAbout() (S1): the starter About for a park, with and
 * without park days; parks only; managers only.
 *
 * Org tree: kingdom K (IMP on) with park Y.
 */
final class ImpBrandDraftTest extends TestCase
{
    use ImpBrandFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $memberY = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('brDrK');
        $this->Y = $this->park($this->K, 'brDrY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('brDrYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('brDrM', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$this->K, $this->Y, $this->memberY]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'parkday WHERE park_id = ?')->execute([$this->Y]);
        }
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    private function brandAs(int $uid): ImpBrand
    {
        $b = new ImpBrand();
        $b->setActor($uid);
        return $b;
    }

    private function fullName(int $k, int $p): string
    {
        $w = Ork3::$Lib->impaccess->wordmark($k, $p);
        return trim($w['Rank'] . ' ' . $w['Name']);
    }

    private function parkDay(string $day, string $time, int $online = 0, string $purpose = 'park-day'): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "parkday
             (park_id, recurrence, week_of_month, week_day, month_day, time, purpose, description, online,
              address, city, province, postal_code, google_geocode, latitude, longitude, location, map_url, location_url)
             VALUES (?, 'weekly', 0, ?, 0, ?, ?, '', ?, '', '', '', '', '', 0, 0, '', '', '')"
        )->execute([$this->Y, $day, $time, $purpose, $online]);
    }

    private function base(): string
    {
        return $this->fullName($this->K, $this->Y) . ' is a chapter of the ' . $this->fullName($this->K, 0)
            . ' of Amtgard, a live-action combat and fantasy game.';
    }

    public function testDraftAboutWordingWithoutParkDays(): void
    {
        $r = $this->brandAs($this->yOfficer)->draftAbout($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame($this->base() . ' Newcomers are welcome.', $r['Base']);
        $this->assertSame(' Loaner gear is available.', $r['Loaner']);
    }

    public function testDraftAboutWordingWithParkDaysAndPlace(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "park SET city = 'Austin', province = 'TX' WHERE park_id = ?")->execute([$this->Y]);
        $this->parkDay('Saturday', '13:00:00');
        $this->parkDay('Wednesday', '18:30:00', 0, 'fighter-practice');
        $this->parkDay('Sunday', '12:00:00', 1);          // online: left out
        $this->parkDay('None', '12:00:00', 0, 'other');   // no week day: left out
        $r = $this->brandAs($this->yOfficer)->draftAbout($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(
            $this->base() . ' We meet Wednesdays at 6:30 PM and Saturdays at 1:00 PM at Austin, TX. Newcomers are welcome.',
            $r['Base']
        );
    }

    public function testThreeDaysJoinWithCommasAndNoPlaceDropsTheAt(): void
    {
        $this->parkDay('Monday', '19:00:00');
        $this->parkDay('Saturday', '10:00:00');
        $this->parkDay('Thursday', '19:00:00', 0, 'arts-day');
        $r = $this->brandAs($this->yOfficer)->draftAbout($this->K, $this->Y);
        $this->assertSame(
            $this->base() . ' We meet Mondays at 7:00 PM, Thursdays at 7:00 PM and Saturdays at 10:00 AM. Newcomers are welcome.',
            $r['Base']
        );
    }

    public function testDraftAboutIsForParksAndManagersOnly(): void
    {
        $this->assertSame(1, $this->brandAs($this->yOfficer)->draftAbout($this->K, 0)['Status']);
        $this->assertSame(1, $this->brandAs($this->yOfficer)->draftAbout(0, 0)['Status']);
        $this->assertSame(3, $this->brandAs($this->memberY)->draftAbout($this->K, $this->Y)['Status']);
        $this->assertSame(1, $this->brandAs($this->yOfficer)->draftAbout($this->K + 1000000, $this->Y)['Status']);
    }
}
