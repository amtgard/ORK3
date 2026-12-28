<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for Controller_Park profile reads (T-PRK-01 through T-PRK-05).
 */
final class ParkProfileTest extends TestCase
{
    private ParkProfileFixture $fixture;

    private Park $parkDomain;

    private ParkProfile $profileDomain;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        unset($_SESSION['is_authorized_mundane_id']);

        $this->fixture = ParkProfileFixture::create();
        $this->parkDomain = new Park();
        $this->profileDomain = new ParkProfile();
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);

        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testGetParkEventSummary(): void
    {
        $parkId = $this->fixture->firstParkId();
        $ctx = $this->fixture->createPublishedEvent($parkId, 'summary');

        $summary = $this->profileDomain->GetParkEventSummary([
            'ParkId' => $parkId,
            'KingdomId' => $this->fixture->kingdomIdForPark($parkId),
            'MundaneId' => 0,
            'IsAdmin' => false,
        ]);
        $this->assertContains($ctx['event_id'], array_column($summary, 'EventId'));
    }

    public function testParkEventSummaryIncludesEventsMoreThanAYearOut(): void
    {
        $parkId = $this->fixture->firstParkId();
        $ctx = $this->fixture->createPublishedEvent($parkId, 'far-future', 'published', '+18 months');

        $summary = $this->profileDomain->GetParkEventSummary([
            'ParkId' => $parkId,
            'KingdomId' => $this->fixture->kingdomIdForPark($parkId),
            'MundaneId' => 0,
            'IsAdmin' => false,
        ]);
        $this->assertContains($ctx['event_id'], array_column($summary, 'EventId'));
    }

    public function testParkEventSummaryBatchCoords(): void
    {
        $parkId = $this->fixture->firstParkId();
        $ctx = $this->fixture->createPublishedEvent($parkId, 'coords');
        $summary = $this->profileDomain->GetParkEventSummary([
            'ParkId' => $parkId,
            'KingdomId' => $this->fixture->kingdomIdForPark($parkId),
            'MundaneId' => 0,
            'IsAdmin' => false,
        ]);
        $detailIds = array_column(array_filter($summary, static fn ($row) => !empty($row['EventId'])), 'NextDetailId');

        $coordMap = $this->profileDomain->GetBatchDetailCoords($detailIds);
        $this->assertArrayHasKey($ctx['detail_id'], $coordMap);
        $this->assertArrayHasKey('event_loc', $coordMap[$ctx['detail_id']]);
    }

    public function testGetParkPlayersRoster(): void
    {
        $parkId = $this->fixture->firstParkId();
        $this->fixture->createPlayer($parkId, 'roster');

        $roster = $this->profileDomain->GetParkPlayersRoster($parkId);
        $this->assertNotEmpty($roster);
        $this->assertArrayHasKey('Persona', $roster[0]);
        $this->assertArrayHasKey('SigninCount', $roster[0]);
    }

    /**
     * Rosters used to emit every unrestricted player's full real name to anyone,
     * logged in or not. The rule now matches the profile page: nothing for
     * anonymous viewers, the opted-in parts for members, everything for officers.
     */
    public function testParkRosterRealNamesFollowViewerLevel(): void
    {
        $parkId = $this->fixture->firstParkId();
        $open     = $this->fixture->createPlayer($parkId, 'nv-open');      // opted in to both
        $firstOnly = $this->fixture->createPlayer($parkId, 'nv-first');   // first name only
        $quiet    = $this->fixture->createPlayer($parkId, 'nv-quiet');     // never opted in (the default)
        $hidden   = $this->fixture->createPlayer($parkId, 'nv-hidden');    // officer-set Restricted, opted in anyway
        $member   = $this->fixture->createPlayer($parkId, 'nv-member');
        $officer  = $this->fixture->createPlayer($parkId, 'nv-officer');

        $this->fixture->setNameVisibility($open['mundane_id'], 'Opal', 'Openly', false, true, true);
        $this->fixture->setNameVisibility($firstOnly['mundane_id'], 'Fern', 'Firstly', false, true, false);
        $this->fixture->setNameVisibility($quiet['mundane_id'], 'Quinn', 'Quietly', false, false, false);
        $this->fixture->setNameVisibility($hidden['mundane_id'], 'Hale', 'Hiddenly', true, true, true);
        $this->fixture->insertParkAuthorization($officer['mundane_id'], $parkId, AUTH_EDIT);
        (new Player())->bustRosterCachesForPlayer($open['mundane_id']);

        $byId = function (array $roster): array {
            $out = [];
            foreach ($roster as $row) {
                $out[(int) $row['MundaneId']] = $row;
            }
            return $out;
        };

        // Anonymous: no name column content at all, and no opt-in column leaks through.
        $anon = $byId($this->profileDomain->GetParkPlayersRosterFor($parkId, 0));
        foreach ([$open, $firstOnly, $quiet, $hidden] as $p) {
            $this->assertSame('', $anon[$p['mundane_id']]['MundaneName'], 'anonymous must never see a real name');
            $this->assertArrayNotHasKey('MundaneNameOptIn', $anon[$p['mundane_id']]);
        }

        // Logged-in member without authority: only what each player turned on.
        $seen = $byId($this->profileDomain->GetParkPlayersRosterFor($parkId, $member['mundane_id']));
        $this->assertSame('Opal Openly', $seen[$open['mundane_id']]['MundaneName']);
        $this->assertSame('Fern', $seen[$firstOnly['mundane_id']]['MundaneName']);
        $this->assertSame('', $seen[$quiet['mundane_id']]['MundaneName']);
        $this->assertSame('', $seen[$hidden['mundane_id']]['MundaneName'], 'Restricted overrides the opt-ins');
        $this->assertArrayNotHasKey('MundaneNameOptIn', $seen[$open['mundane_id']]);

        // Park officer with edit authority: full names, Restricted included.
        $off = $byId($this->profileDomain->GetParkPlayersRosterFor($parkId, $officer['mundane_id']));
        $this->assertSame('Opal Openly', $off[$open['mundane_id']]['MundaneName']);
        $this->assertSame('Fern Firstly', $off[$firstOnly['mundane_id']]['MundaneName']);
        $this->assertSame('Quinn Quietly', $off[$quiet['mundane_id']]['MundaneName']);
        $this->assertSame('Hale Hiddenly', $off[$hidden['mundane_id']]['MundaneName']);
    }

    public function testGetParkAttendanceAverages(): void
    {
        $parkId = $this->fixture->firstParkId();
        $averages = $this->profileDomain->GetParkAttendanceAverages($parkId);
        $this->assertArrayHasKey('MonthlyAvg', $averages);
        $this->assertArrayHasKey('WeeklyAvg', $averages);
        $this->assertGreaterThanOrEqual(0, $averages['MonthlyAvg']);
        $this->assertGreaterThanOrEqual(0, $averages['WeeklyAvg']);
    }

    public function testParkEventStaffSeesDraft(): void
    {
        $parkId = $this->fixture->firstParkId();
        $ctx = $this->fixture->createPublishedEvent($parkId, 'draft-staff', 'draft');
        $staff = $this->fixture->createPlayer($parkId, 'draft-sched');
        $this->fixture->insertStaff($ctx['detail_id'], $staff['mundane_id'], canSchedule: true);

        $summary = $this->profileDomain->GetParkEventSummary([
            'ParkId' => $parkId,
            'KingdomId' => $this->fixture->kingdomIdForPark($parkId),
            'MundaneId' => $staff['mundane_id'],
            'IsAdmin' => false,
        ]);
        $this->assertContains($ctx['event_id'], array_column($summary, 'EventId'));
    }

    public function testParkDomainGetParkDetails(): void
    {
        $parkId = $this->fixture->firstParkId();
        $response = $this->parkDomain->GetParkDetails(['ParkId' => $parkId]);
        $this->assertSame(0, $response['Status']['Status']);
        $this->assertSame($parkId, (int) $response['ParkId']);
        $this->assertNotEmpty($response['ParkName']);
    }
}
