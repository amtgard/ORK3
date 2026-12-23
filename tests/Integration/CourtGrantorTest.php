<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A court's grantor: its Monarch by default, or whoever an officer designates for the
 * court or for one award. What is pinned: which officers are offered, who wins when
 * several levels name someone, and that the planned grantor is who reaches the
 * recipient's permanent record.
 */
final class CourtGrantorTest extends TestCase
{
    private CourtFixture $fx;
    private Court $court;
    private int $k;
    private int $p;
    private int $recipient;
    private int $ka;
    /** @var array<string, int> seat ("kingdom:Monarch") -> mundane_id */
    private array $seat = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx    = CourtFixture::create();
        $this->court = new Court();
        $this->k     = $this->fx->firstKingdomId();
        $this->p     = $this->fx->firstParkId($this->k);
        foreach (['kingdom' => 0, 'park' => $this->p] as $scope => $park) {
            foreach (['Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR'] as $role) {
                $id = $this->fx->createPlayer('gr-' . $scope . $role, $this->k, $this->p)['mundane_id'];
                $this->fx->insertOfficer($id, $this->k, $park, $role);
                $this->seat[$scope . ':' . $role] = $id;
            }
        }
        $this->recipient = $this->fx->createPlayer('gr-recipient', $this->k, $this->p)['mundane_id'];
        $this->ka        = (int) $this->fx->pdo()->query(
            'SELECT ka.kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward ka JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
              WHERE ka.kingdom_id = ' . $this->k . ' AND a.is_ladder = 0 AND a.is_title = 0 LIMIT 1'
        )->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . (int) ($this->recipient ?? 0));
            $this->fx->cleanup();
        }
    }

    /** @param 'kingdom'|'park'|'visiting' $kind */
    private function makeCourt(string $kind, ?string $date = null): int
    {
        $id = $this->fx->createCourt([
            'kingdom_id' => $this->k,
            'park_id'    => $kind === 'kingdom' ? 0 : $this->p,
            'court_date' => $date ?? date('Y-m-d'),
        ]);
        if ($kind === 'visiting') {
            $this->assertTrue($this->court->updateCourt($id, ['IssuedBy' => 'kingdom']));
        }

        return $id;
    }

    private function line(int $courtId): int
    {
        return $this->fx->createAward($courtId, $this->recipient, ['kingdomaward_id' => $this->ka]);
    }

    private function choice(string $seat): string
    {
        [$scope, $title] = explode(':', $seat);

        return $scope . ':' . $this->seat[$seat] . ':' . $title;
    }

    /** @return list<string> */
    private function roles(int $courtId): array
    {
        return array_column($this->court->getCourtGiverOptions($courtId)['officers'], 'role');
    }

    private function giverOf(int $courtId, int $lineId): ?array
    {
        $line = array_column($this->court->getCourtAwards($courtId), null, 'CourtAwardId')[$lineId];

        return Court::lineGrantor($line, $this->court->getCourtGiverOptions($courtId));
    }

    public function test_the_officers_offered_follow_where_the_court_is_and_whose_it_is(): void
    {
        $all = static fn (string $scope): array => array_map(
            static fn (string $r): string => $scope . ' ' . $r,
            ['Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR']
        );

        $this->assertSame($all('Kingdom'), $this->roles($this->makeCourt('kingdom')));
        $this->assertSame(array_merge($all('Kingdom'), $all('Park')), $this->roles($this->makeCourt('visiting')));
        $this->assertSame(
            array_merge($all('Park'), ['Kingdom Monarch', 'Kingdom Regent']),
            $this->roles($this->makeCourt('park'))
        );
    }

    public function test_the_default_is_the_issuing_bodys_monarch(): void
    {
        foreach (['kingdom' => 'kingdom', 'visiting' => 'kingdom', 'park' => 'park'] as $kind => $scope) {
            $o = $this->court->getCourtGiverOptions($this->makeCourt($kind));
            $this->assertSame($this->seat[$scope . ':Monarch'], $o['default']['mundane_id'], $kind);
            $this->assertSame([$scope, 'Monarch'], [$o['default']['scope'], $o['default']['title']], $kind);
            $this->assertFalse($o['designated'], $kind);
        }
    }

    public function test_the_court_grantor_can_be_any_officer_offered_and_can_be_cleared(): void
    {
        $id = $this->makeCourt('visiting');

        $this->assertTrue($this->court->updateCourt($id, ['Grantor' => $this->choice('park:Champion')]));
        $o = $this->court->getCourtGiverOptions($id);
        $this->assertTrue($o['designated']);
        $this->assertSame($this->seat['park:Champion'], $o['default']['mundane_id']);
        $this->assertSame('Park Champion', $o['default']['role']);
        $this->assertNotContains('Park Champion', array_column($o['pills'], 'role'));
        $this->assertContains('Kingdom Monarch', array_column($o['pills'], 'role'));

        $this->assertTrue($this->court->updateCourt($id, ['Grantor' => '']));
        $this->assertSame($this->seat['kingdom:Monarch'], $this->court->getCourtGiverOptions($id)['default']['mundane_id']);
    }

    public function test_other_takes_any_player(): void
    {
        $id    = $this->makeCourt('park');
        $other = $this->fx->createPlayer('gr-other', $this->k);

        $this->assertTrue($this->court->updateCourt($id, ['Grantor' => 'other:' . $other['mundane_id']]));

        $d = $this->court->getCourtGiverOptions($id)['default'];
        $this->assertSame([$other['mundane_id'], $other['persona'], 'other'], [$d['mundane_id'], $d['persona'], $d['scope']]);
    }

    public function test_a_choice_the_court_does_not_offer_is_refused(): void
    {
        $id   = $this->makeCourt('kingdom');
        $line = $this->line($id);
        $bad  = [
            $this->choice('park:Regent'),                                   // not this court's officer
            'kingdom:' . $this->seat['kingdom:Regent'] . ':Champion',       // the seat's holder is someone else
            'other:999999999', 'other:0', 'kingdom:Regent', 'nonsense', "other:1' OR 1=1",
        ];
        foreach ($bad as $choice) {
            $this->assertFalse($this->court->updateCourt($id, ['Grantor' => $choice]), $choice);
            $this->assertFalse($this->court->updateAward($line, ['Grantor' => $choice]), $choice);
        }
        $this->assertFalse($this->court->getCourtGiverOptions($id)['designated']);
    }

    public function test_an_award_names_its_own_grantor_over_the_courts(): void
    {
        $id    = $this->makeCourt('kingdom');
        $own   = $this->line($id);
        $plain = $this->line($id);
        $this->court->updateCourt($id, ['Grantor' => $this->choice('kingdom:Regent')]);

        $this->assertTrue($this->court->updateAward($own, ['Grantor' => $this->choice('kingdom:Champion')], 0));

        $this->assertSame('Kingdom Champion', $this->giverOf($id, $own)['role']);
        $this->assertSame('Kingdom Regent', $this->giverOf($id, $plain)['role']);

        $this->assertTrue($this->court->updateAward($own, ['Grantor' => '']));
        $this->assertSame('Kingdom Regent', $this->giverOf($id, $own)['role']);
    }

    public function test_bulk_recording_captures_each_lines_grantor_and_undo_keeps_the_plan(): void
    {
        $id    = $this->makeCourt('kingdom');
        $own   = $this->line($id);
        $plain = $this->line($id);
        $this->court->updateCourt($id, ['Grantor' => $this->choice('kingdom:Regent')]);
        $this->court->updateAward($own, ['Grantor' => $this->choice('kingdom:Champion')]);

        $default = $this->court->getCourtGiverOptions($id)['default']['mundane_id'];
        $this->assertSame(2, $this->court->bulkStagePlanned($id, $default));

        $this->assertSame($this->seat['kingdom:Champion'], (int) $this->fx->fetchAward($own)['given_by_mundane_id']);
        $this->assertSame($this->seat['kingdom:Regent'], (int) $this->fx->fetchAward($plain)['given_by_mundane_id']);
        // A granted line says who gave it; it no longer takes a plan.
        $this->assertFalse($this->court->updateAward($own, ['Grantor' => '']));

        $this->assertTrue($this->court->unstageAward($own));
        $this->assertSame('Kingdom Champion', $this->giverOf($id, $own)['role']);
    }

    public function test_the_giver_captured_at_the_grant_beats_the_plan(): void
    {
        $id   = $this->makeCourt('kingdom');
        $line = $this->line($id);
        $this->court->updateAward($line, ['Grantor' => $this->choice('kingdom:Champion')]);

        $this->assertTrue($this->court->stageAward($line, $this->seat['kingdom:GMR'], '', 0));

        $this->assertSame('Kingdom GMR', $this->giverOf($id, $line)['role']);
    }

    public function test_the_permanent_record_credits_the_planned_grantor(): void
    {
        $id   = $this->makeCourt('visiting');
        $line = $this->line($id);
        $this->court->updateCourt($id, ['Grantor' => $this->choice('park:Regent')]);
        $this->court->bulkStagePlanned($id, $this->court->getCourtGiverOptions($id)['default']['mundane_id']);

        $admin = $this->fx->createPlayerWithToken('gr-admin', $this->k, $this->p);
        $this->fx->insertGlobalAdmin($admin['mundane_id']);
        $res = $this->court->commitStagedAward($line, ['Token' => $admin['token']]);

        $this->assertSame('ok', $res['status'], (string) json_encode($res));
        $givenBy = $this->fx->pdo()->query('SELECT given_by_id FROM ' . DB_PREFIX . 'awards WHERE awards_id = ' . (int) $res['award_id'])->fetchColumn();
        $this->assertSame($this->seat['park:Regent'], (int) $givenBy);
    }

    public function test_moving_an_award_to_another_issuer_drops_its_seat_grantor(): void
    {
        $from = $this->makeCourt('park');
        $to   = $this->makeCourt('kingdom');
        $line = $this->line($from);
        $this->assertTrue($this->court->updateAward($line, ['Grantor' => $this->choice('park:Champion')], 0));

        $this->assertTrue($this->court->moveAward($line, $to)['ok']);

        $this->assertSame('Kingdom Monarch', $this->giverOf($to, $line)['role']);
    }

    public function test_moving_an_award_between_courts_of_one_issuer_keeps_its_grantor(): void
    {
        $from = $this->makeCourt('kingdom');
        $to   = $this->makeCourt('kingdom');
        $line = $this->line($from);
        $this->assertTrue($this->court->updateAward($line, ['Grantor' => $this->choice('kingdom:Champion')], 0));

        $this->assertTrue($this->court->moveAward($line, $to)['ok']);

        $this->assertSame('Kingdom Champion', $this->giverOf($to, $line)['role']);
    }

    public function test_changing_who_the_court_belongs_to_drops_its_grantor(): void
    {
        $id = $this->makeCourt('visiting');
        $this->court->updateCourt($id, ['Grantor' => $this->choice('kingdom:Champion')]);

        // Saving the same type again changes nothing.
        $this->assertTrue($this->court->updateCourt($id, ['IssuedBy' => 'kingdom']));
        $this->assertTrue($this->court->getCourtGiverOptions($id)['designated']);

        $this->assertTrue($this->court->updateCourt($id, ['IssuedBy' => 'local']));
        $o = $this->court->getCourtGiverOptions($id);
        $this->assertFalse($o['designated']);
        $this->assertSame('Park Monarch', $o['default']['role']);
    }

    public function test_other_planners_see_a_grantor_change(): void
    {
        $id     = $this->makeCourt('kingdom');
        $line   = $this->line($id);
        $before = $this->court->getCourtState($id)['version'];
        $this->court->updateCourt($id, ['Grantor' => $this->choice('kingdom:Regent')]);
        $after = $this->court->getCourtState($id)['version'];
        $this->assertNotSame($before, $after);

        $this->court->updateAward($line, ['Grantor' => $this->choice('kingdom:Champion')]);
        $this->assertNotSame($after, $this->court->getCourtState($id)['version']);
    }

    /** A past court keeps the officers it had, and still takes a designated grantor. */
    public function test_a_past_court_offers_the_officers_it_had(): void
    {
        $id = $this->makeCourt('kingdom', date('Y-m-d', strtotime('-7 days')));
        $this->assertTrue($this->court->snapshotCourtGivers($id));
        $new = $this->fx->createPlayer('gr-newcrown', $this->k)['mundane_id'];
        $this->fx->insertOfficer($new, $this->k, 0, 'Monarch');

        $o = $this->court->getCourtGiverOptions($id);
        $this->assertTrue($o['snapshot']);
        $this->assertSame($this->seat['kingdom:Monarch'], $o['default']['mundane_id']);
        $this->assertSame($new, $o['live_default']['mundane_id']);
        $this->assertCount(5, $o['officers']);

        $this->assertTrue($this->court->updateCourt($id, ['Grantor' => $this->choice('kingdom:GMR')]));
        $this->assertSame('Kingdom GMR', $this->court->getCourtGiverOptions($id)['default']['role']);
    }

    /** Rosters stored before this feature carry only 'default', 'pills' and a role label. */
    public function test_an_older_stored_roster_still_reads(): void
    {
        $id = $this->makeCourt('park', date('Y-m-d', strtotime('-7 days')));
        $this->fx->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court SET giver_snapshot = ? WHERE court_id = ?')->execute([
            json_encode([
                'default' => ['mundane_id' => 5, 'persona' => 'Old Crown', 'role' => 'Park Monarch'],
                'pills'   => [['mundane_id' => 6, 'persona' => 'Old Regent', 'role' => 'Kingdom Regent']],
            ]),
            $id,
        ]);

        $o = $this->court->getCourtGiverOptions($id);
        $this->assertSame([5, 'park', 'Monarch'], [$o['default']['mundane_id'], $o['default']['scope'], $o['default']['title']]);
        $this->assertSame(['Kingdom Regent'], array_column($o['pills'], 'role'));
        $this->assertSame('kingdom', $o['pills'][0]['scope']);
    }

    public function test_a_legend_can_be_the_grantor_only_of_a_court_already_held(): void
    {
        $legend = $this->fx->createPlayer('gr-legend', $this->k)['mundane_id'];
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1 WHERE mundane_id = ' . $legend);
        $choice = 'other:' . $legend;

        $this->assertFalse($this->court->updateCourt($this->makeCourt('kingdom'), ['Grantor' => $choice]));
        $past = $this->makeCourt('kingdom', date('Y-m-d', strtotime('-7 days')));
        $this->assertTrue($this->court->updateCourt($past, ['Grantor' => $choice]));
        $line = $this->line($past);
        $this->assertTrue($this->court->updateAward($line, ['Grantor' => $choice]));

        // The court is then moved to a day still to come: the line is left to a person.
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . 'court SET court_date = CURDATE() WHERE court_id = ' . $past);
        $this->assertSame(0, $this->court->bulkStagePlanned($past, $this->seat['kingdom:Monarch']));
    }

    public function test_putting_a_skipped_recommendation_back_starts_without_a_grantor(): void
    {
        $id  = $this->makeCourt('kingdom');
        $rec = $this->fx->createRecommendation($this->recipient, $this->ka, 1);
        $add = fn () => $this->court->addAward($id, $this->k, $this->recipient, $this->ka, 0, $rec, 0, '', '', false, 0);
        $first = $add();
        $line  = (int) $first['CourtAwardId'];
        $this->assertTrue($this->court->updateAward($line, ['Grantor' => $this->choice('kingdom:Regent')]));
        $this->fx->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET status = 'cancelled' WHERE court_award_id = " . $line);

        $add();

        $row = $this->fx->fetchAward($line);
        $this->assertSame('planned', $row['status']);
        $this->assertNull($row['grantor_mundane_id']);
    }
}
