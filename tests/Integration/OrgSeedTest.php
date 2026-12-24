<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once ORK3_ROOT . '/db-migrations/2026-12-06-org-structure-seed.php';

/**
 * The org-structure seed skeleton, run into the fixture's private scope.
 */
final class OrgSeedTest extends TestCase
{
    private OrgFixture $fixture;

    private int $admin;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = OrgFixture::create();
        $this->admin = $this->fixture->createAdmin('seed');
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** @return array<string, array<string, mixed>> seats keyed by title */
    private function seatsByTitle(): array
    {
        $out = [];
        // A title can repeat under different parents (the Board and the Executive
        // Committee each have a Secretary): keep the first-created seat.
        foreach ((new OrgStore())->_ListSeats($this->fixture->scope()) as $s) {
            if (!isset($out[$s['title']]) || $s['seat_id'] < $out[$s['title']]['seat_id']) {
                $out[$s['title']] = $s;
            }
        }

        return $out;
    }

    public function testSeedBuildsTheSkeleton(): void
    {
        $scope = $this->fixture->scope();
        $res = org_seed_run($this->admin, $scope);
        $store = new OrgStore();

        $bodies = [];
        foreach ($store->_ListBodies($scope) as $b) {
            $bodies[$b['slug']] = $b;
        }
        $this->assertSame(
            ['aicom', 'board-of-directors', 'executive-committee', 'executive-director-staff'],
            (function (array $k) {
                sort($k);

                return $k;
            })(array_keys($bodies))
        );
        $this->assertSame('Amtgard International Circle of Monarchs', $bodies['aicom']['name']);

        $seats = $this->seatsByTitle();
        $aicom = $seats['Circle of Monarchs'];
        $board = $seats['Board of Directors'];
        $ed = $seats['Executive Director'];
        $this->assertNull($aicom['parent_seat_id']);
        $this->assertSame($bodies['aicom']['body_id'], $aicom['body_id']);
        $this->assertNull($board['parent_seat_id']);
        $excom = $seats['Executive Committee'];
        $this->assertSame($aicom['seat_id'], $excom['parent_seat_id']);
        $this->assertSame($bodies['executive-committee']['body_id'], $excom['body_id']);
        $this->assertArrayNotHasKey('Representatives', $seats);
        foreach (['Chair', 'Secretary', 'Burning Lands Representative', 'Rules Revision Committee', 'Awards Evaluation Committee'] as $t) {
            $this->assertSame($excom['seat_id'], $seats[$t]['parent_seat_id'], $t);
        }
        $this->assertSame($board['seat_id'], $ed['parent_seat_id']);
        $this->assertSame($board['seat_id'], $seats['Legal Team']['parent_seat_id']);
        $boardKids = [];
        foreach ($store->_ListSeats($scope) as $s) {
            if ($s['parent_seat_id'] === $board['seat_id']) {
                $boardKids[$s['title']] = $s;
            }
        }
        $officers = ['President', 'Vice President', 'Secretary', 'Member At Large'];
        foreach ($officers as $n => $t) {
            $this->assertArrayHasKey($t, $boardKids, $t);
            $this->assertSame($bodies['board-of-directors']['body_id'], $boardKids[$t]['body_id'], $t);
            $this->assertSame(1, $boardKids[$t]['public_office'], $t);
            $this->assertSame($n + 1, $boardKids[$t]['sort'], $t);
        }
        $this->assertSame(5, $boardKids['Legal Team']['sort']);
        $this->assertSame(6, $boardKids['Executive Director']['sort']);
        $this->assertSame($ed['seat_id'], $seats['Ombudsman']['parent_seat_id']);

        $areas = [
            'Volunteer Engagement' => [], 'Data Strategy' => [], 'Process Strategy' => [],
            'Member Services' => ['Contracts', 'Rulebook Management'],
            'Technical Resources' => ['ORK', 'Website', 'Wiki'],
            'Outreach' => ['Fundraising', 'Marketing', 'Social Media Manager', 'Amtgard Leadership University'],
            'Engagement' => ['Muster', 'Food Fight'],
        ];
        foreach ($areas as $role => $kids) {
            $ad = $seats["Assistant Director \u{2014} $role"];
            $this->assertSame($ed['seat_id'], $ad['parent_seat_id']);
            $this->assertSame($bodies['executive-director-staff']['body_id'], $ad['body_id']);
            $this->assertSame(1, $ad['public_office']);
            foreach ($kids as $k) {
                $this->assertSame($ad['seat_id'], $seats[$k]['parent_seat_id'], $k);
                $this->assertSame(0, $seats[$k]['public_office'], $k);
            }
        }
        $this->assertSame('technicalad@amtgard.com', $seats["Assistant Director \u{2014} Technical Resources"]['contact_email']);
        $this->assertNull($seats["Assistant Director \u{2014} Data Strategy"]['contact_email']);

        // Flags.
        $this->assertSame(1, $board['public_office']);
        $this->assertSame(1, $ed['public_office']);
        foreach ($seats as $title => $s) {
            $this->assertSame($title === 'Executive Director' ? 1 : 0, $s['can_edit_subtree'], $title);
        }

        // No people.
        $ids = array_map(static fn ($s) => $s['seat_id'], array_values($seats));
        $this->assertSame([], $store->_ListHolders($ids, false));

        // SyncKingdomSeats ran: every kingdom Monarch seat hangs under the AICOM root.
        $monarchSeats = array_filter($seats, static fn ($s) => $s['holder_mode'] === 'officer');
        $this->assertCount(count($res['sync']['created']), $monarchSeats);
        foreach ($monarchSeats as $s) {
            $this->assertSame($aicom['seat_id'], $s['parent_seat_id']);
        }
    }

    public function testSecondRunChangesNothing(): void
    {
        $scope = $this->fixture->scope();
        $first = org_seed_run($this->admin, $scope);
        $this->assertGreaterThan(0, $first['created']);
        $before = $this->seatsByTitle();

        $second = org_seed_run($this->admin, $scope);
        $this->assertSame(0, $second['created']);
        $this->assertSame(0, $second['updated']);
        $this->assertSame([], $second['sync']['created']);
        $this->assertSame($before, $this->seatsByTitle());
    }

    public function testExistingAicomRootIsReusedAndNeverDuplicated(): void
    {
        $scope = $this->fixture->scope();
        $manage = new OrgManage();
        $b = $manage->SaveBody($this->admin, ['scope_type' => $scope['type'], 'scope_id' => $scope['id'], 'name' => 'AICOM', 'slug' => 'aicom']);
        $root = $manage->SaveSeat($this->admin, ['body_id' => $b['id'], 'title' => 'Hand-made root']);
        $this->assertTrue($root['ok']);

        org_seed_run($this->admin, $scope);
        $seats = $this->seatsByTitle();
        $this->assertArrayNotHasKey('Circle of Monarchs', $seats);
        $this->assertSame($root['id'], $seats['Executive Committee']['parent_seat_id']);
    }

    public function testActorIdComesFromTheCliArgDefaultingToOne(): void
    {
        $this->assertSame(1, org_seed_actor_from_argv(['seed.php']));
        $this->assertSame(4242, org_seed_actor_from_argv(['seed.php', '4242']));
        foreach (['0', '-3', 'abc', '12x', ''] as $bad) {
            try {
                org_seed_actor_from_argv(['seed.php', $bad]);
                $this->fail('accepted actor id ' . var_export($bad, true));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('actor', $e->getMessage());
            }
        }
        $src = (string) file_get_contents(ORK3_ROOT . '/db-migrations/2026-12-06-org-structure-seed.php');
        $this->assertStringContainsStringIgnoringCase('run-once', $src, 'header documents the retitle caveat');
    }
}
