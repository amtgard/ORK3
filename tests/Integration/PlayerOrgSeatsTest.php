<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Profile org-seat pills + delegate "Manage org structure" entry link
 * (org structure T10). Controller_Player::org_profile_data() holds the
 * branching (ONE seats_for_player call; link only on the viewer's own
 * profile and only with tool access); _pn_org_seats.tpl renders it.
 */
final class PlayerOrgSeatsTest extends TestCase
{
    private OrgFixture $fixture;

    private OrgStore $store;

    private Model_OrgStructure $org;

    private int $body;

    public static function setUpBeforeClass(): void
    {
        require_once DIR_UI . 'model/model.OrgStructure.php';
        require_once DIR_UI . 'controller/controller.Player.php';
    }

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = OrgFixture::create();
        $this->store = new OrgStore();
        $this->org = new Model_OrgStructure();
        $scope = $this->fixture->scope();
        $this->body = $this->store->_SaveBody([
            'scope_type' => $scope['type'], 'scope_id' => $scope['id'], 'name' => 'Pill Body', 'slug' => 'pill-body',
        ]);
        $this->assertGreaterThan(0, $this->body);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function seat(string $title, array $extra = [], ?int $body = null): int
    {
        $id = $this->store->_InsertSeat(array_merge(['body_id' => $body ?? $this->body, 'parent_seat_id' => null, 'title' => $title], $extra));
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function hold(int $seat, int $pid, string $start = '2020-01-01', ?string $end = null): void
    {
        $row = ['seat_id' => $seat, 'mundane_id' => $pid, 'start_date' => $start];
        if ($end !== null) {
            $row['end_date'] = $end;
        }
        $this->assertGreaterThan(0, $this->store->_InsertHolder($row));
    }

    private function data(int $uid, int $profile): array
    {
        return Controller_Player::org_profile_data($this->org, $uid, $profile);
    }

    private function render(array $d): string
    {
        $OrgSeats = $d['OrgSeats'];
        $OrgToolLink = $d['OrgToolLink'];
        ob_start();
        include DIR_TEMPLATE . 'revised-frontend/_pn_org_seats.tpl';

        return (string) ob_get_clean();
    }

    public function testHolderGetsBodyAndSeatPairs(): void
    {
        $p = $this->fixture->createPlayer('holder');
        $this->hold($this->seat('Treasurer'), $p);
        $d = $this->data($p + 0, $p);
        $this->assertSame([['body' => 'Pill Body', 'title' => 'Treasurer']], $d['OrgSeats']);
        $this->assertFalse($d['OrgToolLink'], 'plain holder has no tool access');
        $html = $this->render($d);
        $this->assertStringContainsString('Pill Body &middot; Treasurer', $html);
    }

    public function testEmptyForNonHolderRestrictedEndedFutureAndDerived(): void
    {
        $none = $this->fixture->createPlayer('none');
        $restricted = $this->fixture->createPlayer('restr', 1);
        $ended = $this->fixture->createPlayer('ended');
        $future = $this->fixture->createPlayer('future');
        $derived = $this->fixture->createPlayer('derived');
        $this->hold($this->seat('S1'), $restricted);
        $this->hold($this->seat('S2'), $ended, '2019-01-01', '2020-01-01');
        $this->hold($this->seat('S3'), $future, '2999-01-01');
        $kid = $this->fixture->createKingdom('derivedk');
        $this->fixture->makeMonarch($kid, $derived);
        $this->seat('Kingdom Monarch', ['holder_mode' => 'officer', 'officer_role' => 'Monarch', 'officer_kingdom_id' => $kid]);
        foreach ([$none, $restricted, $ended, $future, $derived] as $pid) {
            $d = $this->data(0, $pid);
            $this->assertSame([], $d['OrgSeats'], "player $pid");
            $this->assertSame('', $this->render($d), "renders nothing for $pid");
        }
    }

    public function testManageLinkOnlyOnOwnProfileOfDelegateOrAdmin(): void
    {
        $delegate = $this->fixture->createPlayer('deleg');
        $other = $this->fixture->createPlayer('othr');
        $admin = $this->fixture->createAdmin('adm');
        $this->hold($this->seat('Editor', ['can_edit_subtree' => 1]), $delegate);

        $own = $this->data($delegate, $delegate);
        $this->assertTrue($own['OrgToolLink']);
        $this->assertStringContainsString('Admin/orgstructure', $this->render($own));
        $this->assertStringContainsString('data-tip=', $this->render($own));

        $this->assertFalse($this->data($other, $delegate)['OrgToolLink'], 'viewer is not the profile owner');
        $this->assertFalse($this->data($delegate, $other)['OrgToolLink'], 'delegate on another profile');
        $this->assertFalse($this->data($other, $other)['OrgToolLink'], 'non-delegate');
        $this->assertFalse($this->data(0, $delegate)['OrgToolLink'], 'anonymous');
        $this->assertTrue($this->data($admin, $admin)['OrgToolLink'], 'ORK admin has tool access');
    }

    public function testOneSeatQueryAndNoToolCheckOffOwnProfile(): void
    {
        $spy = new class () {
            public int $seats = 0;

            public int $tool = 0;

            public function seats_for_player($m): array
            {
                $this->seats++;

                return [['body' => 'B', 'title' => 'T']];
            }

            public function has_tool_access($m): bool
            {
                $this->tool++;

                return true;
            }
        };
        Controller_Player::org_profile_data($spy, 5, 9);
        $this->assertSame(1, $spy->seats);
        $this->assertSame(0, $spy->tool, 'not asked for someone else profile');
        Controller_Player::org_profile_data($spy, 9, 9);
        $this->assertSame(2, $spy->seats);
        $this->assertSame(1, $spy->tool);
    }

    /**
     * Code deployed before the org migration (or any org failure) must not
     * break player profiles: no pills, no link, no consent form, silently.
     */
    public function testProfileSurvivesAnOrgFailure(): void
    {
        $broken = new class () {
            public function seats_for_player($m): array
            {
                throw new RuntimeException("Table 'ork.ork_org_holder' doesn't exist");
            }

            public function has_tool_access($m): bool
            {
                throw new Error('org lib unavailable');
            }

            public function own_consent($m): array
            {
                throw new RuntimeException("Table 'ork.ork_org_consent' doesn't exist");
            }
        };
        $this->assertSame(['OrgSeats' => [], 'OrgToolLink' => false], Controller_Player::org_profile_data($broken, 9, 9));
        $this->assertSame(['OrgSeats' => [], 'OrgToolLink' => false], Controller_Player::org_profile_data($broken, 5, 9));
        $this->assertSame(
            ['OrgConsent' => null, 'OrgConsentCsrf' => ''],
            Controller_Player::org_consent_page_data($broken, 9, 9, 'tok')
        );
    }

    public function testHostileValuesEscapedAndNoTitleAttribute(): void
    {
        $html = $this->render([
            'OrgSeats' => [['body' => '<script>alert(1)</script>"\'', 'title' => '<img src=x onerror=1>']],
            'OrgToolLink' => true,
        ]);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString(' title="', $html);
    }

    public function testProfileTemplateIncludesThePartialInTheBadgeRow(): void
    {
        $src = (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/Playernew_index.tpl');
        $this->assertStringContainsString('_pn_org_seats.tpl', $src);
        $ctl = (string) file_get_contents(DIR_UI . 'controller/controller.Player.php');
        $this->assertStringContainsString('org_profile_data(', $ctl);
    }
}
