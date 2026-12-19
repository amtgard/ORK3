<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

final class EventModeRosterTest extends TestCase
{
    private EventPlanningFixture $fixture;
    private EventMode $mode;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = EventPlanningFixture::create();
        $this->mode = new EventMode();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function d(int $off): string
    {
        return date('Y-m-d', strtotime(($off >= 0 ? '+' : '') . $off . ' days'));
    }

    public function testThreeDaysCollapseToOneRowWithLatestClass(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-roster');
        $uid = $this->fixture->createPlayer('evm-roster-p');
        $c1 = $this->fixture->firstClassId();
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $this->d(-2), $c1);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $this->d(-1), $c1);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $this->d(0), $c1);
        $rows = $this->mode->get_roster(['EventCalendarDetailId' => $ctx['detail_id']]);
        $this->assertCount(1, $rows);
        $this->assertSame($uid, $rows[0]['MundaneId']);
        $this->assertSame($this->d(0), $rows[0]['LastDate']);
        $this->assertNotSame('', $rows[0]['ClassName']);
        $this->assertFalse($rows[0]['Online']);
    }

    public function testOnlineOnlyWhenAllRowsOnline(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-online');
        $a = $this->fixture->createPlayer('evm-on-a');
        $b = $this->fixture->createPlayer('evm-on-b');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $a, $this->d(-1), 0, 1);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $a, $this->d(0), 0, 1);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $b, $this->d(-1), 0, 1);
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $b, $this->d(0), 0, 0);
        $byId = [];
        foreach ($this->mode->get_roster(['EventCalendarDetailId' => $ctx['detail_id']]) as $r) {
            $byId[$r['MundaneId']] = $r;
        }
        $this->assertTrue($byId[$a]['Online']);
        $this->assertFalse($byId[$b]['Online']);
    }

    public function testOrderedByPersonaAndExactKeySet(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-order');
        $a = $this->fixture->createPlayer('evm-ord-a');
        $b = $this->fixture->createPlayer('evm-ord-b');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $b, $this->d(0));
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $a, $this->d(0));
        $rows = $this->mode->get_roster(['EventCalendarDetailId' => $ctx['detail_id']]);
        $this->assertCount(2, $rows);
        $this->assertLessThanOrEqual(0, strcasecmp($rows[0]['Persona'], $rows[1]['Persona']));
        $keys = array_keys($rows[0]);
        sort($keys);
        $expect = ['MundaneId', 'Persona', 'ParkAbbr', 'ParkName', 'KingdomAbbr', 'ClassName', 'LastDate', 'Online'];
        sort($expect);
        $this->assertSame($expect, $keys);
    }

    public function testOtherOccurrenceExcluded(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-occ');
        $other = $this->fixture->createDetailOnEvent($ctx['event_id'], $this->d(30) . ' 09:00:00', $this->d(31) . ' 16:00:00');
        $this->fixture->trackDetail($other);
        $uid = $this->fixture->createPlayer('evm-occ-p');
        $this->fixture->insertEventAttendance($ctx['event_id'], $other, $uid, $this->d(0));
        $this->assertSame([], $this->mode->get_roster(['EventCalendarDetailId' => $ctx['detail_id']]));
        $this->assertCount(1, $this->mode->get_roster(['EventCalendarDetailId' => $other]));
    }

    private function setLegend(int $mundaneId): void
    {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1, active = 0 WHERE mundane_id = ?')->execute([$mundaneId]);
    }

    public function testSuspendedInactiveAndLegendPlayersAreLeftOut(): void
    {
        $ctx = $this->fixture->createPublishedEvent('evm-hide');
        $ok = $this->fixture->createPlayer('evm-hide-ok');
        $susp = $this->fixture->createPlayer('evm-hide-susp');
        $inactive = $this->fixture->createPlayer('evm-hide-inact');
        $legend = $this->fixture->createPlayer('evm-hide-legend');
        foreach ([$ok, $susp, $inactive, $legend] as $uid) {
            $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $uid, $this->d(0));
        }
        $this->fixture->setPlayerSuspended($susp, true);
        $this->fixture->setPlayerActive($inactive, false);
        $this->setLegend($legend);
        $this->assertSame([$ok], array_column($this->mode->get_roster(['EventCalendarDetailId' => $ctx['detail_id']]), 'MundaneId'));
    }

    public function testLegendStillActiveIsLeftOut(): void
    {
        // is_legend alone excludes, even if an officer re-activated the row.
        $ctx = $this->fixture->createPublishedEvent('evm-hide2');
        $legend = $this->fixture->createPlayer('evm-hide2-legend');
        $this->fixture->insertEventAttendance($ctx['event_id'], $ctx['detail_id'], $legend, $this->d(0));
        $this->setLegend($legend);
        $this->fixture->setPlayerActive($legend, true);
        $this->assertSame([], $this->mode->get_roster(['EventCalendarDetailId' => $ctx['detail_id']]));
    }
}
