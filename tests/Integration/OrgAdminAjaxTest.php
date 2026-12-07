<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Org Structure admin backend: Model_OrgStructure pass-throughs, the
 * Admin/orgstructure page gate, the Admin/ajax org_* dispatcher and
 * PlayerAjax/setorgconsent.
 *
 * Controller actions echo JSON (or send a Location header) and exit(), so
 * they cannot run inside PHPUnit. Each one is a thin wrapper around a public
 * static method that takes the session user id, the POST array, and the
 * request method / CSRF verdict, and returns the payload (or page data).
 * These tests drive those static methods with a real Model_OrgStructure on
 * the test DB. What they do NOT exercise: the header()/echo/exit lines and
 * the reading of $_SERVER / $this->session in the wrappers.
 *
 * Tree (fixture's private scope):
 *
 *   Board (root)
 *     ├─ Treasurer              (sibling of ED)
 *     └─ ED  [can_edit_subtree] — held by $delegate
 *          └─ AD
 *               └─ Team
 */
final class OrgAdminAjaxTest extends TestCase
{
    private OrgFixture $fixture;

    private OrgStore $store;

    private Model_OrgStructure $org;

    private int $admin;

    private int $delegate;

    private int $outsider;

    private int $body;

    /** @var array<string, int> */
    private array $seat = [];

    public static function setUpBeforeClass(): void
    {
        require_once DIR_UI . 'model/model.OrgStructure.php';
        require_once DIR_UI . 'controller/controller.Admin.php';
    }

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        $this->fixture = OrgFixture::create();
        $this->store = new OrgStore();
        $this->org = new Model_OrgStructure();

        $this->admin = $this->fixture->createAdmin('ajadmin');
        $this->delegate = $this->fixture->createPlayer('ajdelegate');
        $this->outsider = $this->fixture->createPlayer('ajoutsider');

        $scope = $this->fixture->scope();
        $this->body = $this->store->_SaveBody([
            'scope_type' => $scope['type'], 'scope_id' => $scope['id'], 'name' => 'Board', 'slug' => 'board',
        ]);
        $this->assertGreaterThan(0, $this->body);
        $this->seat['board'] = $this->seat('Board');
        $this->seat['treasurer'] = $this->seat('Treasurer', $this->seat['board']);
        $this->seat['ed'] = $this->seat('Executive Director', $this->seat['board'], ['can_edit_subtree' => 1]);
        $this->seat['ad'] = $this->seat('Associate Director', $this->seat['ed']);
        $this->seat['team'] = $this->seat('Team', $this->seat['ad']);

        $this->assertGreaterThan(0, $this->store->_InsertHolder([
            'seat_id' => $this->seat['ed'], 'mundane_id' => $this->delegate, 'start_date' => '2020-01-01',
        ]));
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function seat(string $title, ?int $parent = null, array $extra = []): int
    {
        $id = $this->store->_InsertSeat(array_merge(
            ['body_id' => $this->body, 'parent_seat_id' => $parent, 'title' => $title],
            $extra
        ));
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    /** POST an org_* action as $uid with a valid CSRF token. */
    private function ajax(int $uid, string $action, array $post = []): array
    {
        return Controller_Admin::org_ajax_payload($this->org, $uid, $action, $post, true, true);
    }

    private function scopePost(array $post = []): array
    {
        $scope = $this->fixture->scope();

        return array_merge(['scope_type' => $scope['type'], 'scope_id' => (string) $scope['id']], $post);
    }

    private function title(int $seatId): string
    {
        return (string) $this->store->_GetSeat($seatId)['title'];
    }

    /* ------------------------------------------------------------ model */

    public function testModelForwardsEveryOperation(): void
    {
        foreach ([
            'can_admin', 'editable_seat_ids', 'has_tool_access', 'forest', 'save_body', 'save_seat', 'move_seat',
            'delete_seat', 'assign_holder', 'update_holder', 'vacate_holder', 'sync_kingdom_seats',
            'set_own_consent', 'own_consent', 'today', 'public_roster', 'public_chart', 'seats_for_player', 'org_version',
        ] as $m) {
            $this->assertTrue(method_exists(Model_OrgStructure::class, $m), "Model_OrgStructure::$m");
        }

        $scope = $this->fixture->scope();
        $this->assertTrue($this->org->can_admin($this->admin));
        $this->assertFalse($this->org->can_admin($this->delegate));
        $this->assertSame([$this->seat['ad'], $this->seat['team']], $this->org->editable_seat_ids($this->delegate));
        $this->assertTrue($this->org->has_tool_access($this->delegate));
        $this->assertCount(1, $this->org->forest($this->delegate, $scope));
        $this->assertSame(['name' => null, 'email' => null], $this->org->own_consent($this->outsider));
        $this->assertTrue($this->org->set_own_consent($this->outsider, 1, null)['ok']);
        $this->assertSame(['name' => 1, 'email' => null], $this->org->own_consent($this->outsider));
        $this->assertIsArray($this->org->public_roster($scope['type'], $scope['id'], ['show_vacant' => true]));
        $this->assertIsArray($this->org->public_chart($scope['type'], $scope['id'], []));
        $this->assertSame([], $this->org->seats_for_player($this->outsider));
        $v = $this->org->org_version($scope['type'], $scope['id']);
        $this->assertTrue($v === null || is_string($v));
        $this->assertFalse($this->org->sync_kingdom_seats($this->delegate, $scope)['ok']);
    }

    public function testModelHasNoLogicOfItsOwn(): void
    {
        $src = (string) file_get_contents(DIR_UI . 'model/model.OrgStructure.php');
        $this->assertStringNotContainsString('if (', $src, 'pure pass-throughs');
        $this->assertStringNotContainsString('foreach', $src);
        $this->assertDoesNotMatchRegularExpression('/\bSELECT\b|\bUPDATE\b|\bINSERT\b|->db\b/', $src, 'no SQL');
    }

    /* ------------------------------------------------------------- page */

    public function testPageGateAdmitsAdminsAndDelegatesOnly(): void
    {
        $this->assertNull(Controller_Admin::org_page_data($this->org, $this->outsider), 'outsider is redirected');
        $this->assertNull(Controller_Admin::org_page_data($this->org, 0), 'anonymous is redirected');

        $former = $this->fixture->createPlayer('ajformer');
        $this->store->_InsertHolder(['seat_id' => $this->seat['ed'], 'mundane_id' => $former, 'start_date' => '2019-01-01', 'end_date' => '2019-12-31']);
        $this->assertNull(Controller_Admin::org_page_data($this->org, $former), 'ended delegate is redirected');

        $d = Controller_Admin::org_page_data($this->org, $this->delegate);
        $this->assertIsArray($d);
        $this->assertFalse($d['OrgIsAdmin']);
        $this->assertSame('Org Structure', $d['page_title']);
        $this->assertSame(['type' => 'global', 'id' => 0], $d['OrgScope']);
        $this->assertIsArray($d['OrgForest']);

        $a = Controller_Admin::org_page_data($this->org, $this->admin);
        $this->assertIsArray($a);
        $this->assertTrue($a['OrgIsAdmin']);
    }

    /**
     * Neither the org_forest JSON nor the page data ever carries a holder's
     * email, given name or surname, even for an ORK admin.
     */
    public function testForestPayloadsNeverCarryEmailsOrRealNames(): void
    {
        $p = $this->fixture->createPlayer('ajprivate');
        $this->fixture->updatePlayer($p, [
            'email' => 'zz.private.holder.4417@example.org',
            'given_name' => 'Quillonia',
            'surname' => 'Farthingworth',
        ]);
        $this->assertGreaterThan(0, $this->store->_InsertHolder(['seat_id' => $this->seat['team'], 'mundane_id' => $p, 'start_date' => '2020-01-01']));
        $this->assertGreaterThan(0, $this->store->_InsertHolder(['seat_id' => $this->seat['ad'], 'mundane_id' => $p, 'start_date' => '2018-01-01', 'end_date' => '2018-12-31']));

        // org_page_data reads the GLOBAL scope: put the same player in a global seat.
        $gBody = $this->store->_SaveBody(['scope_type' => 'global', 'scope_id' => 0, 'name' => 'T3ORG private body', 'slug' => 't3org-private-' . bin2hex(random_bytes(4))]);
        $this->assertGreaterThan(0, $gBody);
        $this->fixture->trackBody($gBody);
        $gSeat = $this->store->_InsertSeat(['body_id' => $gBody, 'title' => 'T3ORG private seat']);
        $this->assertGreaterThan(0, $gSeat);
        $this->assertGreaterThan(0, $this->store->_InsertHolder(['seat_id' => $gSeat, 'mundane_id' => $p, 'start_date' => '2020-01-01']));

        $forest = $this->ajax($this->admin, 'org_forest', $this->scopePost());
        $page = Controller_Admin::org_page_data($this->org, $this->admin);
        $this->assertIsArray($page);
        $delegateForest = $this->ajax($this->delegate, 'org_forest', $this->scopePost());
        foreach (['org_forest' => $forest, 'org_page_data' => $page, 'delegate org_forest' => $delegateForest] as $label => $payload) {
            $json = (string) json_encode($payload);
            $this->assertStringContainsString('T3ORG ajprivate', $json, $label . ' shows the persona');
            foreach (['zz.private.holder.4417@example.org', 'Quillonia', 'Farthingworth'] as $secret) {
                $this->assertStringNotContainsString($secret, $json, $label . ' leaks ' . $secret);
            }
            $this->assertStringNotContainsString('"email"', $json, $label);
            $this->assertStringNotContainsString('"given_name"', $json, $label);
            $this->assertStringNotContainsString('"surname"', $json, $label);
        }
    }

    public function testPageDataCarriesTheServerToday(): void
    {
        $page = Controller_Admin::org_page_data($this->org, $this->admin);
        $this->assertSame(OrgStore::Today(), $page['OrgToday']);
    }

    public function testAssignForwardsAnEndDateInOneRequest(): void
    {
        $r = $this->ajax($this->admin, 'org_assign', [
            'seat_id' => (string) $this->seat['team'], 'mundane_id' => (string) $this->outsider,
            'start_date' => '2018-01-01', 'end_date' => '2018-12-31', 'contact_mode' => 'none',
        ]);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('2018-12-31', $this->store->_GetHolder($r['id'])['end_date']);
    }

    public function testPageActionExistsAndRedirectsToAdmin(): void
    {
        $this->assertTrue(method_exists(Controller_Admin::class, 'orgstructure'));
        $m = new ReflectionMethod(Controller_Admin::class, 'orgstructure');
        $this->assertSame(0, $m->getNumberOfRequiredParameters(), 'bare route must not 500');
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.Admin.php');
        $this->assertMatchesRegularExpression(
            "/function orgstructure\\(.*?org_page_data\\(.*?header\\('Location: ' \\. UIR \\. 'Admin'\\)/s",
            $src,
            'denied actors are redirected to Admin'
        );
    }

    public function testBodiesAndKingdomsFollowTheActor(): void
    {
        $scope = $this->fixture->scope();
        $ids = static fn (array $bodies): array => array_column($bodies, 'body_id');

        $this->assertContains($this->body, $ids($this->org->bodies($this->admin, $scope)), 'admin sees every body');
        $this->assertSame([$this->body], $ids($this->org->bodies($this->delegate, $scope)), 'delegate sees their seats\' bodies');
        $this->assertSame([], $this->org->bodies($this->outsider, $scope));
        $this->assertSame([], $this->org->officer_kingdoms($this->delegate), 'kingdom picker is admin-only');
        $this->assertIsArray($this->org->officer_kingdoms($this->admin));

        $forest = $this->ajax($this->delegate, 'org_forest', $this->scopePost());
        $this->assertSame([$this->body], $ids($forest['bodies']));
    }

    /* ------------------------------------------------------------- ajax */

    public function testOutsiderIsDeniedEveryAction(): void
    {
        foreach ([
            'org_forest' => $this->scopePost(),
            'org_saveseat' => ['seat_id' => (string) $this->seat['team'], 'title' => 'Hacked'],
            'org_assign' => ['seat_id' => (string) $this->seat['team'], 'mundane_id' => (string) $this->outsider, 'start_date' => OrgStore::Today()],
            'org_deleteseat' => ['seat_id' => (string) $this->seat['team']],
        ] as $action => $post) {
            $r = $this->ajax($this->outsider, $action, $post);
            $this->assertFalse($r['ok'], $action);
            $this->assertNotSame('', $r['error'] ?? '');
        }
        $this->assertSame('Team', $this->title($this->seat['team']));
        $this->assertFalse($this->ajax(0, 'org_forest', $this->scopePost())['ok'], 'anonymous');
    }

    public function testDelegateEditsWithinSubtreeButNotSibling(): void
    {
        $r = $this->ajax($this->delegate, 'org_saveseat', ['seat_id' => (string) $this->seat['team'], 'title' => 'Volunteers']);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('Volunteers', $this->title($this->seat['team']));

        $sib = $this->ajax($this->delegate, 'org_saveseat', ['seat_id' => (string) $this->seat['treasurer'], 'title' => 'Mine now']);
        $this->assertFalse($sib['ok']);
        $this->assertSame('Treasurer', $this->title($this->seat['treasurer']));

        $own = $this->ajax($this->delegate, 'org_saveseat', ['seat_id' => (string) $this->seat['ed'], 'title' => 'Boss']);
        $this->assertFalse($own['ok'], 'own seat');

        $flag = $this->ajax($this->delegate, 'org_saveseat', ['seat_id' => (string) $this->seat['team'], 'can_edit_subtree' => '1']);
        $this->assertFalse($flag['ok'], 'admin-only field');

        $add = $this->ajax($this->delegate, 'org_saveseat', ['parent_seat_id' => (string) $this->seat['ed'], 'title' => 'New AD']);
        $this->assertTrue($add['ok'], json_encode($add));
        $this->assertGreaterThan(0, $add['id']);

        $assign = $this->ajax($this->delegate, 'org_assign', [
            'seat_id' => (string) $this->seat['team'], 'mundane_id' => (string) $this->outsider,
            'start_date' => OrgStore::Today(), 'contact_mode' => 'seat',
        ]);
        $this->assertTrue($assign['ok'], json_encode($assign));
        $sibAssign = $this->ajax($this->delegate, 'org_assign', [
            'seat_id' => (string) $this->seat['treasurer'], 'mundane_id' => (string) $this->outsider, 'start_date' => OrgStore::Today(),
        ]);
        $this->assertFalse($sibAssign['ok']);

        $upd = $this->ajax($this->delegate, 'org_updateholder', ['holder_id' => (string) $assign['id'], 'bio' => 'Hi']);
        $this->assertTrue($upd['ok'], json_encode($upd));
        $vac = $this->ajax($this->delegate, 'org_vacate', ['holder_id' => (string) $assign['id'], 'end_date' => OrgStore::Today()]);
        $this->assertTrue($vac['ok'], json_encode($vac));

        $move = $this->ajax($this->delegate, 'org_moveseat', ['seat_id' => (string) $this->seat['team'], 'parent_seat_id' => (string) $add['id']]);
        $this->assertTrue($move['ok'], json_encode($move));
        $moveOut = $this->ajax($this->delegate, 'org_moveseat', ['seat_id' => (string) $this->seat['team'], 'parent_seat_id' => (string) $this->seat['treasurer']]);
        $this->assertFalse($moveOut['ok']);

        $this->assertFalse($this->ajax($this->delegate, 'org_deleteseat', ['seat_id' => (string) $this->seat['treasurer']])['ok']);
        $this->assertFalse($this->ajax($this->delegate, 'org_savebody', $this->scopePost(['name' => 'X', 'slug' => 'x']))['ok']);
        $this->assertFalse($this->ajax($this->delegate, 'org_sync', $this->scopePost())['ok']);

        $forest = $this->ajax($this->delegate, 'org_forest', $this->scopePost());
        $this->assertTrue($forest['ok']);
        $this->assertFalse($forest['admin']);
        $this->assertCount(1, $forest['forest']);
        $this->assertSame($this->seat['ed'], $forest['forest'][0]['seat_id']);
        $this->assertStringNotContainsString('@', json_encode($forest));
    }

    public function testAdminSuccessPaths(): void
    {
        $body = $this->ajax($this->admin, 'org_savebody', $this->scopePost(['name' => 'Teams', 'slug' => 'teams', 'sort' => '3']));
        $this->assertTrue($body['ok'], json_encode($body));

        $seat = $this->ajax($this->admin, 'org_saveseat', [
            'body_id' => (string) $body['id'], 'title' => 'Root two', 'parent_seat_id' => '',
            'public_office' => '1', 'contact_email' => 'role@example.test',
        ]);
        $this->assertTrue($seat['ok'], json_encode($seat));
        $row = $this->store->_GetSeat($seat['id']);
        $this->assertNull($row['parent_seat_id']);
        $this->assertSame(1, $row['public_office']);

        $flag = $this->ajax($this->admin, 'org_saveseat', ['seat_id' => (string) $this->seat['treasurer'], 'can_edit_subtree' => '1']);
        $this->assertTrue($flag['ok'], json_encode($flag));
        $this->assertSame(1, $this->store->_GetSeat($this->seat['treasurer'])['can_edit_subtree']);

        $assign = $this->ajax($this->admin, 'org_assign', [
            'seat_id' => (string) $this->seat['treasurer'], 'mundane_id' => (string) $this->outsider, 'start_date' => OrgStore::Today(),
        ]);
        $this->assertTrue($assign['ok'], json_encode($assign));
        $dup = $this->ajax($this->admin, 'org_assign', [
            'seat_id' => (string) $this->seat['treasurer'], 'mundane_id' => (string) $this->outsider, 'start_date' => OrgStore::Today(),
        ]);
        $this->assertFalse($dup['ok'], 'duplicate assignment');

        $end = $this->ajax($this->admin, 'org_updateholder', ['holder_id' => (string) $assign['id'], 'end_date' => '']);
        $this->assertTrue($end['ok'], json_encode($end));
        $this->assertTrue($this->ajax($this->admin, 'org_vacate', ['holder_id' => (string) $assign['id'], 'end_date' => OrgStore::Today()])['ok']);

        $this->assertTrue($this->ajax($this->admin, 'org_moveseat', ['seat_id' => (string) $this->seat['team'], 'parent_seat_id' => '0'])['ok'], 'admin makes a root');
        $this->assertNull($this->store->_GetSeat($this->seat['team'])['parent_seat_id']);
        $this->assertTrue($this->ajax($this->admin, 'org_deleteseat', ['seat_id' => (string) $seat['id']])['ok']);

        $sync = $this->ajax($this->admin, 'org_sync', $this->scopePost());
        $this->assertFalse($sync['ok'], 'no aicom body in this scope');
        $this->assertStringContainsString('AICOM', $sync['error']);

        $forest = $this->ajax($this->admin, 'org_forest', $this->scopePost());
        $this->assertTrue($forest['ok']);
        $this->assertTrue($forest['admin']);
        $this->assertNotEmpty($forest['forest']);

        $this->assertFalse($this->ajax($this->admin, 'org_nope')['ok'], 'unknown action');
    }

    public function testMutationsNeedPostAndCsrf(): void
    {
        $post = ['seat_id' => (string) $this->seat['team'], 'title' => 'Forged'];
        $noCsrf = Controller_Admin::org_ajax_payload($this->org, $this->admin, 'org_saveseat', $post, true, false);
        $this->assertFalse($noCsrf['ok']);
        $get = Controller_Admin::org_ajax_payload($this->org, $this->admin, 'org_saveseat', $post, false, false);
        $this->assertFalse($get['ok']);
        $this->assertSame('Team', $this->title($this->seat['team']));

        // The read is allowed over GET without a token.
        $read = Controller_Admin::org_ajax_payload($this->org, $this->admin, 'org_forest', $this->scopePost(), false, false);
        $this->assertTrue($read['ok']);
    }

    public function testActorIdComesFromTheSessionNotTheRequest(): void
    {
        $spoof = ['seat_id' => (string) $this->seat['treasurer'], 'title' => 'Spoofed',
            'user_id' => (string) $this->admin, 'actor_id' => (string) $this->admin, 'mundane_id' => (string) $this->admin,
            'UserId' => (string) $this->admin, 'ActorId' => (string) $this->admin];
        $r = $this->ajax($this->outsider, 'org_saveseat', $spoof);
        $this->assertFalse($r['ok']);
        $this->assertSame('Treasurer', $this->title($this->seat['treasurer']));

        $r = $this->ajax($this->delegate, 'org_saveseat', $spoof);
        $this->assertFalse($r['ok']);
        $this->assertSame('Treasurer', $this->title($this->seat['treasurer']));
    }

    /* ---------------------------------------------------------- consent */

    public function testConsentEndpointChangesOnlyTheCaller(): void
    {
        $other = $this->fixture->createPlayer('ajother');

        $r = Controller_PlayerAjax::org_consent_payload(
            $this->org,
            $this->outsider,
            ['name' => '1', 'email' => '0', 'mundane_id' => (string) $other, 'user_id' => (string) $other],
            true,
            true
        );
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(['name' => 1, 'email' => 0], $r['consent']);
        $this->assertSame(['name_consent' => 1, 'email_consent' => 0], array_map('intval', $this->fixture->rawConsent($this->outsider)));
        $this->assertNull($this->fixture->rawConsent($other), 'the named target is ignored');

        // 'default' resets to NULL (unset); a missing key keeps its value.
        $r = Controller_PlayerAjax::org_consent_payload($this->org, $this->outsider, ['name' => 'default'], true, true);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(['name' => null, 'email' => 0], $r['consent']);
        $raw = $this->fixture->rawConsent($this->outsider);
        $this->assertNull($raw['name_consent']);
        $this->assertSame(0, (int) $raw['email_consent']);

        $r = Controller_PlayerAjax::org_consent_payload($this->org, $this->outsider, ['email' => ''], true, true);
        $this->assertTrue($r['ok']);
        $this->assertSame(['name' => null, 'email' => null], $r['consent']);

        $this->assertFalse(Controller_PlayerAjax::org_consent_payload($this->org, $this->outsider, ['name' => '2'], true, true)['ok']);
        $this->assertFalse(Controller_PlayerAjax::org_consent_payload($this->org, $this->outsider, ['name' => 'yes'], true, true)['ok']);
        $this->assertFalse(Controller_PlayerAjax::org_consent_payload($this->org, 0, ['name' => '1'], true, true)['ok']);
        $this->assertFalse(Controller_PlayerAjax::org_consent_payload($this->org, $this->outsider, ['name' => '1'], true, false)['ok'], 'csrf');
        $this->assertFalse(Controller_PlayerAjax::org_consent_payload($this->org, $this->outsider, ['name' => '1'], false, true)['ok'], 'GET');
        $this->assertSame(['name' => null, 'email' => null], $this->org->own_consent($this->outsider));
    }
}
