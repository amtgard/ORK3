<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The event page's Admin Tasks links: linked courts, and only those the viewer may manage. */
final class CourtEventLinksTest extends TestCase
{
    // Far above any real occurrence id; the lookup reads only ork_court.
    private const DETAIL_ID = 4000000001;

    private CourtFixture $fx;
    private Court $court;
    private int $k;
    private int $p;
    private int $kingdomCourt;
    private int $parkCourt;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = CourtFixture::create();
        $this->court = new Court();
        $this->k = $this->fx->otherKingdomId($this->fx->firstKingdomId());
        $this->p = $this->fx->firstParkId($this->k);

        $this->kingdomCourt = $this->linkedCourt(0, '2026-12-05', self::DETAIL_ID);
        $this->parkCourt    = $this->linkedCourt($this->p, '2026-12-04', self::DETAIL_ID);
        $this->linkedCourt(0, '2026-12-04', self::DETAIL_ID + 1);
        $this->linkedCourt(0, '2026-12-04', null);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
    }

    private function linkedCourt(int $parkId, string $date, ?int $detailId): int
    {
        $id = $this->fx->createCourt(['kingdom_id' => $this->k, 'park_id' => $parkId, 'court_date' => $date]);
        $this->fx->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court SET event_calendardetail_id = ? WHERE court_id = ?')
            ->execute([$detailId, $id]);

        return $id;
    }

    /** @return list<int> */
    private function courtIdsFor(int $uid, int $detailId = self::DETAIL_ID): array
    {
        return array_column($this->court->getManageableCourtsForEvent($detailId, $uid), 'CourtId');
    }

    public function test_a_kingdom_officer_sees_every_linked_court_in_date_order(): void
    {
        $uid = $this->fx->createPlayer('evlink-kingdom', $this->k)['mundane_id'];
        $this->fx->insertOfficer($uid, $this->k, 0, 'Monarch');
        $this->assertSame([$this->parkCourt, $this->kingdomCourt], $this->courtIdsFor($uid));
    }

    public function test_a_park_officer_sees_only_the_parks_court(): void
    {
        $uid = $this->fx->createPlayer('evlink-park', $this->k, $this->p)['mundane_id'];
        $this->fx->insertOfficer($uid, $this->k, $this->p, 'Monarch');
        $this->assertSame([$this->parkCourt], $this->courtIdsFor($uid));
    }

    public function test_players_visitors_and_unlinked_events_get_none(): void
    {
        $player = $this->fx->createPlayer('evlink-player', $this->k, $this->p)['mundane_id'];
        $this->assertSame([], $this->courtIdsFor($player));
        $this->assertSame([], $this->courtIdsFor(0));

        // Occurrence 0 must not match courts with no event.
        $officer = $this->fx->createPlayer('evlink-officer', $this->k)['mundane_id'];
        $this->fx->insertOfficer($officer, $this->k, 0, 'Monarch');
        $this->assertSame([], $this->courtIdsFor($officer, 0));
    }
}
