<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * OrgManage: the only write path for org structure. Every mutator is gated in
 * the lib (admin, or a current holder of a can_edit_subtree seat acting
 * strictly below it), audited, and busts the org render cache.
 *
 * Tree used by most tests (all in the fixture's private scope):
 *
 *   Board (root, body board)
 *     ├─ Treasurer              (sibling of ED)
 *     └─ ED  [can_edit_subtree] (body ed-staff)
 *          └─ AD
 *               └─ Team
 *   AICOM (root, body aicom)
 *     └─ ExCom [can_edit_subtree]
 *          └─ ExCom Member
 */
final class OrgManageTest extends TestCase
{
    private OrgFixture $fixture;

    private OrgStore $store;

    private OrgManage $manage;

    private int $admin;

    private int $delegate;

    private int $outsider;

    /** @var array<string, int> */
    private array $body = [];

    /** @var array<string, int> */
    private array $seat = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        $this->fixture = OrgFixture::create();
        $this->store = new OrgStore();
        $this->manage = new OrgManage();

        $this->admin = $this->fixture->createAdmin('admin');
        $this->delegate = $this->fixture->createPlayer('delegate');
        $this->outsider = $this->fixture->createPlayer('outsider');

        $this->body['board'] = $this->makeBody('board', 'Board of Directors');
        $this->body['ed'] = $this->makeBody('ed-staff', 'Executive Director Staff');
        $this->body['aicom'] = $this->makeBody('aicom', 'AICOM');

        $this->seat['board'] = $this->makeSeat($this->body['board'], 'Board');
        $this->seat['treasurer'] = $this->makeSeat($this->body['board'], 'Treasurer', $this->seat['board']);
        $this->seat['ed'] = $this->makeSeat($this->body['ed'], 'Executive Director', $this->seat['board'], ['can_edit_subtree' => 1]);
        $this->seat['ad'] = $this->makeSeat($this->body['ed'], 'Associate Director', $this->seat['ed']);
        $this->seat['team'] = $this->makeSeat($this->body['ed'], 'Team', $this->seat['ad']);
        $this->seat['aicom'] = $this->makeSeat($this->body['aicom'], 'AICOM');
        $this->seat['excom'] = $this->makeSeat($this->body['aicom'], 'Executive Committee', $this->seat['aicom'], ['can_edit_subtree' => 1]);
        $this->seat['excom_member'] = $this->makeSeat($this->body['aicom'], 'ExCom Member', $this->seat['excom']);

        $this->hold($this->seat['ed'], $this->delegate);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /* ---------------------------------------------------------------- helpers */

    private function makeBody(string $slug, string $name): int
    {
        $scope = $this->fixture->scope();
        $id = $this->store->_SaveBody([
            'scope_type' => $scope['type'],
            'scope_id' => $scope['id'],
            'name' => $name,
            'slug' => $slug,
        ]);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function makeSeat(int $bodyId, string $title, ?int $parentId = null, array $extra = []): int
    {
        $id = $this->store->_InsertSeat(array_merge([
            'body_id' => $bodyId,
            'parent_seat_id' => $parentId,
            'title' => $title,
        ], $extra));
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function hold(int $seatId, int $mundaneId, string $start = '2020-01-01', ?string $end = null): int
    {
        $row = ['seat_id' => $seatId, 'mundane_id' => $mundaneId, 'start_date' => $start];
        if ($end !== null) {
            $row['end_date'] = $end;
        }
        $id = $this->store->_InsertHolder($row);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function title(int $seatId): string
    {
        $seat = $this->store->_GetSeat($seatId);
        $this->assertNotNull($seat);

        return $seat['title'];
    }

    private function assertDenied(array $result, string $why = ''): void
    {
        $this->assertFalse($result['ok'], 'expected denial ' . $why . ': ' . json_encode($result));
        $this->assertNotSame('', (string) ($result['error'] ?? ''), 'denial must carry a message ' . $why);
    }

    private function assertOk(array $result, string $why = ''): void
    {
        $this->assertTrue($result['ok'], 'expected success ' . $why . ': ' . json_encode($result));
    }

    /** @return list<int> */
    private function flatIds(array $forest): array
    {
        $out = [];
        foreach ($forest as $node) {
            $out[] = (int) $node['seat_id'];
            $out = array_merge($out, $this->flatIds($node['children']));
        }
        sort($out);

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function flatNodes(array $forest): array
    {
        $out = [];
        foreach ($forest as $node) {
            $out[(int) $node['seat_id']] = $node;
            $out += $this->flatNodes($node['children']);
        }

        return $out;
    }

    /* ------------------------------------------------------------------ admin */

    public function testRegisteredOnTheLibContainer(): void
    {
        $this->assertInstanceOf(OrgManage::class, Ork3::$Lib->orgmanage);
    }

    public function testAdminMayDoEverything(): void
    {
        $this->assertTrue($this->manage->CanAdmin($this->admin));
        $this->assertFalse($this->manage->CanAdmin($this->delegate));
        $this->assertFalse($this->manage->CanAdmin(0));

        $editable = $this->manage->EditableSeatIds($this->admin);
        foreach ($this->seat as $id) {
            $this->assertContains($id, $editable);
        }

        $scope = $this->fixture->scope();
        $body = $this->manage->SaveBody($this->admin, [
            'scope_type' => $scope['type'], 'scope_id' => $scope['id'], 'name' => 'Teams', 'slug' => 'teams',
        ]);
        $this->assertOk($body);
        $this->assertGreaterThan(0, $body['id']);

        $root = $this->manage->SaveSeat($this->admin, ['body_id' => $body['id'], 'title' => 'New Root']);
        $this->assertOk($root, 'admin creates a root');
        $this->assertNull($this->store->_GetSeat($root['id'])['parent_seat_id']);

        $flagged = $this->manage->SaveSeat($this->admin, [
            'seat_id' => $this->seat['treasurer'], 'can_edit_subtree' => 1, 'public_office' => 1, 'title' => 'Treasurer!',
        ]);
        $this->assertOk($flagged, 'admin sets flags');
        $t = $this->store->_GetSeat($this->seat['treasurer']);
        $this->assertSame(1, $t['can_edit_subtree']);
        $this->assertSame(1, $t['public_office']);
        $this->assertSame('Treasurer!', $t['title']);

        $holder = $this->manage->AssignHolder($this->admin, $this->seat['ed'], $this->outsider, '2024-01-01', ['contact_mode' => 'seat']);
        $this->assertOk($holder, 'admin assigns on any seat');

        $this->assertOk($this->manage->MoveSeat($this->admin, $this->seat['team'], $this->seat['board']));
        $this->assertSame($this->seat['board'], $this->store->_GetSeat($this->seat['team'])['parent_seat_id']);

        $this->assertOk($this->manage->DeleteSeat($this->admin, $root['id']));
        $this->assertNull($this->store->_GetSeat($root['id']));
    }

    /* --------------------------------------------------------------- delegate */

    public function testDelegateEditsDescendantsIncludingGrandchild(): void
    {
        $editable = $this->manage->EditableSeatIds($this->delegate);
        sort($editable);
        $expected = [$this->seat['ad'], $this->seat['team']];
        sort($expected);
        $this->assertSame($expected, $editable);

        $this->assertOk($this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['team'], 'title' => 'Tech Team', 'sort' => 3]));
        $this->assertSame('Tech Team', $this->title($this->seat['team']));
        $this->assertOk($this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['ad'], 'title' => 'AD Tech']));

        $h = $this->manage->AssignHolder($this->delegate, $this->seat['team'], $this->outsider, '2024-05-01', ['bio' => 'Hi']);
        $this->assertOk($h, 'assign on grandchild');
        $this->assertOk($this->manage->UpdateHolder($this->delegate, $h['id'], ['contact_mode' => 'seat', 'bio' => 'Hello']));
        $this->assertOk($this->manage->VacateHolder($this->delegate, $h['id'], '2024-06-01'));

        // Adding directly beneath the flagged seat is "adding a descendant".
        $created = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['ed'], 'title' => 'AD Ops']);
        $this->assertOk($created, 'delegate adds beneath own flagged seat');
        $row = $this->store->_GetSeat($created['id']);
        $this->assertSame($this->body['ed'], $row['body_id'], 'delegate-created seat inherits the parent body');
        $this->assertSame('manual', $row['holder_mode']);
        $this->assertSame(0, $row['can_edit_subtree']);

        $deep = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['team'], 'title' => 'Volunteer']);
        $this->assertOk($deep);

        // Move within the subtree, then delete inside it.
        $this->assertOk($this->manage->MoveSeat($this->delegate, $this->seat['team'], $this->seat['ed']));
        $this->assertOk($this->manage->DeleteSeat($this->delegate, $deep['id']));
    }

    public function testAdminDeletesAnOccupiedSeatWithEverythingBeneathIt(): void
    {
        $extra = $this->manage->SaveSeat($this->admin, ['parent_seat_id' => $this->seat['team'], 'title' => 'Volunteer']);
        $this->assertOk($extra);
        $this->hold($this->seat['ad'], $this->outsider);                         // current
        $this->hold($extra['id'], $this->outsider);                              // same person again
        $other = $this->fixture->createPlayer('unseated');
        $this->hold($this->seat['team'], $other);                                // current
        $this->hold($this->seat['team'], $other, '2019-01-01', '2019-12-31');    // past

        $r = $this->manage->DeleteSeat($this->admin, $this->seat['ad']);
        $this->assertOk($r, 'admin deletes an occupied seat with seats beneath it');
        $this->assertSame(3, $r['seats_deleted']);
        $this->assertSame(2, $r['people_unseated']);
        foreach ([$this->seat['ad'], $this->seat['team'], $extra['id']] as $gone) {
            $this->assertNull($this->store->_GetSeat($gone));
        }
        $this->assertSame([], $this->store->_ListHolders([$this->seat['ad'], $this->seat['team'], $extra['id']], false));
        $this->assertNotNull($this->store->_GetSeat($this->seat['ed']), 'the parent stays');
    }

    public function testDelegateDeletesAnEmptySubtreeButNotOneWithHolders(): void
    {
        $a = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['team'], 'title' => 'Lead']);
        $b = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $a['id'], 'title' => 'Helper']);
        $this->assertOk($b);
        $r = $this->manage->DeleteSeat($this->delegate, $a['id']);
        $this->assertOk($r, 'empty subtree');
        $this->assertSame(2, $r['seats_deleted']);
        $this->assertNull($this->store->_GetSeat($b['id']));

        $c = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['team'], 'title' => 'Lead 2']);
        $d = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $c['id'], 'title' => 'Helper 2']);
        $this->hold($d['id'], $this->outsider);
        $r = $this->manage->DeleteSeat($this->delegate, $c['id']);
        $this->assertDenied($r, 'a holder beneath');
        $this->assertStringContainsString('administrator', $r['error']);
        $this->assertNotNull($this->store->_GetSeat($c['id']));
        $this->assertNotNull($this->store->_GetSeat($d['id']));
    }

    public function testDelegateCannotTouchOwnSeatParentOrSibling(): void
    {
        foreach (['ed', 'board', 'treasurer', 'aicom', 'excom', 'excom_member'] as $key) {
            $this->assertDenied(
                $this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat[$key], 'title' => 'Hacked']),
                "rename $key"
            );
            $this->assertNotSame('Hacked', $this->title($this->seat[$key]));
            $this->assertDenied($this->manage->DeleteSeat($this->delegate, $this->seat[$key]), "delete $key");
            $this->assertDenied(
                $this->manage->AssignHolder($this->delegate, $this->seat[$key], $this->outsider, '2024-01-01', []),
                "assign on $key"
            );
        }

        // Create a sibling of their own seat, or a new root.
        $this->assertDenied($this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['board'], 'title' => 'X']));
        $this->assertDenied($this->manage->SaveSeat($this->delegate, ['body_id' => $this->body['ed'], 'title' => 'Root']));

        // Moving their own seat, or moving a subtree seat outside the subtree.
        $this->assertDenied($this->manage->MoveSeat($this->delegate, $this->seat['ed'], $this->seat['treasurer']));
        $this->assertDenied($this->manage->MoveSeat($this->delegate, $this->seat['ad'], $this->seat['board']));
        $this->assertDenied($this->manage->MoveSeat($this->delegate, $this->seat['ad'], 0));
        $this->assertDenied($this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['ad'], 'parent_seat_id' => $this->seat['board']]));
        $this->assertSame($this->seat['ed'], $this->store->_GetSeat($this->seat['ad'])['parent_seat_id']);

        // Their own holder row is on their own seat: not theirs to vacate.
        $own = $this->store->_ListHolders([$this->seat['ed']], true);
        $this->assertDenied($this->manage->VacateHolder($this->delegate, $own[0]['holder_id'], '2024-01-01'));

        // Bodies are admin-only.
        $this->assertDenied($this->manage->SaveBody($this->delegate, ['body_id' => $this->body['ed'], 'name' => 'Mine', 'slug' => 'ed-staff']));
    }

    public function testDelegateCannotSendAdminOnlyFields(): void
    {
        $forbidden = [
            'can_edit_subtree' => 1,
            'holder_mode' => 'officer',
            'public_office' => 1,
            'body_id' => $this->body['board'],
            'officer_role' => 'Monarch',
            'officer_kingdom_id' => 1,
            'scope_type' => 'global',
        ];
        foreach ($forbidden as $field => $value) {
            $r = $this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['ad'], 'title' => 'Changed', $field => $value]);
            $this->assertDenied($r, "field $field");
            $this->assertStringContainsString($field, $r['error']);

            $c = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['ad'], 'title' => 'New', $field => $value]);
            $this->assertDenied($c, "create with $field");
        }
        $ad = $this->store->_GetSeat($this->seat['ad']);
        $this->assertSame('Associate Director', $ad['title'], 'a rejected save writes nothing');
        $this->assertSame(0, $ad['can_edit_subtree']);
        $this->assertSame('manual', $ad['holder_mode']);
        $this->assertCount(count($this->seat), $this->store->_ListSeats($this->fixture->scope()), 'no rejected create landed');
    }

    public function testDelegateHoldingTwoFlaggedSeatsGetsTheUnion(): void
    {
        $this->hold($this->seat['excom'], $this->delegate);

        $editable = $this->manage->EditableSeatIds($this->delegate);
        sort($editable);
        $expected = [$this->seat['ad'], $this->seat['team'], $this->seat['excom_member']];
        sort($expected);
        $this->assertSame($expected, $editable);

        $this->assertOk($this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['excom_member'], 'title' => 'Member']));
        $this->assertDenied($this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['aicom'], 'title' => 'Nope']));
    }

    public function testRightsFollowOnlyCurrentHolders(): void
    {
        $former = $this->fixture->createPlayer('former');
        $this->hold($this->seat['ed'], $former, '2019-01-01', date('Y-m-d', strtotime('-1 day')));
        $this->assertSame([], $this->manage->EditableSeatIds($former));
        $this->assertDenied($this->manage->SaveSeat($former, ['seat_id' => $this->seat['team'], 'title' => 'Former']));

        $outgoing = $this->fixture->createPlayer('outgoing');
        $this->hold($this->seat['ed'], $outgoing, '2019-01-01', OrgStore::Today());
        $this->assertContains($this->seat['team'], $this->manage->EditableSeatIds($outgoing), 'end_date today is still current');

        // Holding an unflagged seat grants nothing.
        $plain = $this->fixture->createPlayer('plain');
        $this->hold($this->seat['ad'], $plain);
        $this->assertSame([], $this->manage->EditableSeatIds($plain));
    }

    public function testFutureStartHolderIsNotCurrentButIsHistory(): void
    {
        $incoming = $this->fixture->createPlayer('incoming');
        $this->hold($this->seat['ed'], $incoming, date('Y-m-d', strtotime('+7 days')));
        $this->assertSame([], $this->manage->EditableSeatIds($incoming), 'scheduled holder has no rights yet');
        $this->assertDenied($this->manage->SaveSeat($incoming, ['seat_id' => $this->seat['team'], 'title' => 'Early']));
        $this->assertSame('Team', $this->title($this->seat['team']));

        $today = $this->fixture->createPlayer('today');
        $this->hold($this->seat['ed'], $today, OrgStore::Today());
        $this->assertContains($this->seat['team'], $this->manage->EditableSeatIds($today), 'start_date today is current');

        // A seat whose only holder is scheduled: not "current", but its holder row
        // is history a delegate may not erase.
        $scheduled = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['team'], 'title' => 'Scheduled']);
        $this->assertOk($scheduled);
        $this->hold($scheduled['id'], $this->outsider, date('Y-m-d', strtotime('+7 days')));
        $this->assertSame([], $this->store->_ListHolders([$scheduled['id']], true));
        $r = $this->manage->DeleteSeat($this->delegate, $scheduled['id']);
        $this->assertDenied($r, 'scheduled holder row');
        $this->assertStringContainsString('administrator', $r['error']);
        $this->assertNotNull($this->store->_GetSeat($scheduled['id']));
    }

    public function testOutsiderIsDeniedEverything(): void
    {
        $o = $this->outsider;
        $scope = $this->fixture->scope();
        $holder = $this->hold($this->seat['team'], $this->delegate);

        $this->assertSame([], $this->manage->EditableSeatIds($o));
        $this->assertDenied($this->manage->SaveBody($o, ['scope_type' => $scope['type'], 'scope_id' => $scope['id'], 'name' => 'X', 'slug' => 'x']));
        $this->assertDenied($this->manage->SaveSeat($o, ['seat_id' => $this->seat['team'], 'title' => 'X']));
        $this->assertDenied($this->manage->SaveSeat($o, ['parent_seat_id' => $this->seat['team'], 'title' => 'X']));
        $this->assertDenied($this->manage->MoveSeat($o, $this->seat['team'], $this->seat['ed']));
        $this->assertDenied($this->manage->DeleteSeat($o, $this->seat['team']));
        $this->assertDenied($this->manage->AssignHolder($o, $this->seat['team'], $o, '2024-01-01', []));
        $this->assertDenied($this->manage->UpdateHolder($o, $holder, ['bio' => 'x']));
        $this->assertDenied($this->manage->VacateHolder($o, $holder, '2024-01-01'));
        $this->assertDenied($this->manage->SyncKingdomSeats($o, $scope));
        $this->assertDenied($this->manage->SaveSeat(0, ['seat_id' => $this->seat['team'], 'title' => 'X']));
        $this->assertSame([], $this->manage->Forest($o, $scope));
        $this->assertSame('Team', $this->title($this->seat['team']));
        $this->assertSame([], $this->fixture->auditRows(), 'denials write no audit rows');
    }

    /* ------------------------------------------------------------ tree rules */

    public function testReparentUnderDescendantOrSelfIsRejected(): void
    {
        $this->assertDenied($this->manage->MoveSeat($this->admin, $this->seat['ed'], $this->seat['team']));
        $this->assertDenied($this->manage->MoveSeat($this->admin, $this->seat['ed'], $this->seat['ed']));
        $this->assertDenied($this->manage->SaveSeat($this->admin, ['seat_id' => $this->seat['ed'], 'parent_seat_id' => $this->seat['ad']]));
        $this->assertDenied($this->manage->MoveSeat($this->admin, $this->seat['ed'], 999999999), 'missing parent');
        $this->assertSame($this->seat['board'], $this->store->_GetSeat($this->seat['ed'])['parent_seat_id']);
        $this->assertSame($this->seat['ed'], $this->store->_GetSeat($this->seat['ad'])['parent_seat_id']);

        // Delegate: moving a seat under its own descendant is equally refused.
        $this->assertDenied($this->manage->MoveSeat($this->delegate, $this->seat['ad'], $this->seat['team']));
    }

    public function testDelegateDeleteKeepsHolderHistory(): void
    {
        // Current holder: a delegate may not erase it (an admin may; see the admin test).
        $this->hold($this->seat['team'], $this->outsider);
        $r = $this->manage->DeleteSeat($this->delegate, $this->seat['team']);
        $this->assertDenied($r, 'current holder, delegate');
        $this->assertNotNull($this->store->_GetSeat($this->seat['team']));

        // Only past holders: a delegate may NOT erase that history (the delete cascades).
        $this->store->_EndHolder($this->store->_ListHolders([$this->seat['team']], true)[0]['holder_id'], '2021-01-01');
        $r = $this->manage->DeleteSeat($this->delegate, $this->seat['team']);
        $this->assertDenied($r, 'past holders, delegate');
        $this->assertStringContainsString('administrator', $r['error']);
        $this->assertNotNull($this->store->_GetSeat($this->seat['team']));
        $this->assertCount(1, $this->store->_ListHolders([$this->seat['team']], false), 'history intact');
        $this->assertSame([], $this->fixture->auditRows('OrgManage::DeleteSeat'));

        // A seat that never had holders is still deletable by a delegate.
        $empty = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['team'], 'title' => 'Empty']);
        $this->assertOk($empty);
        $this->assertOk($this->manage->DeleteSeat($this->delegate, $empty['id']));

        $this->assertDenied($this->manage->DeleteSeat($this->admin, 999999999), 'missing seat');
    }

    public function testOfficerSeatsCannotCarryTheFlagOrManualHolders(): void
    {
        $k = $this->fixture->createKingdom('flagk');
        $base = ['parent_seat_id' => $this->seat['aicom'], 'body_id' => $this->body['aicom'], 'title' => 'K Monarch',
            'holder_mode' => 'officer', 'officer_role' => 'Monarch', 'officer_kingdom_id' => $k];

        $this->assertDenied($this->manage->SaveSeat($this->admin, $base + ['can_edit_subtree' => 1]), 'flag on officer seat');
        $officer = $this->manage->SaveSeat($this->admin, $base);
        $this->assertOk($officer);
        $this->assertDenied($this->manage->SaveSeat($this->admin, ['seat_id' => $officer['id'], 'can_edit_subtree' => 1]));
        $this->assertDenied($this->manage->SaveSeat($this->admin, ['seat_id' => $this->seat['ed'], 'holder_mode' => 'officer',
            'officer_role' => 'Monarch', 'officer_kingdom_id' => $k]), 'flagged seat cannot become officer');
        $this->assertDenied($this->manage->AssignHolder($this->admin, $officer['id'], $this->outsider, '2024-01-01', []));
        $this->assertDenied($this->manage->SaveSeat($this->admin, ['parent_seat_id' => $this->seat['aicom'], 'title' => 'Bad',
            'holder_mode' => 'officer']), 'officer seat needs role and kingdom');
    }

    public function testMonarchSeatsCannotBeDeletedOrUnseated(): void
    {
        $k = $this->fixture->createKingdom('monk');
        $k2 = $this->fixture->createKingdom('monk2');
        $mon = $this->manage->SaveSeat($this->admin, ['parent_seat_id' => $this->seat['team'], 'body_id' => $this->body['aicom'],
            'title' => 'K Monarch', 'holder_mode' => 'officer', 'officer_role' => 'Monarch', 'officer_kingdom_id' => $k]);
        $this->assertOk($mon);

        $r = $this->manage->DeleteSeat($this->admin, $mon['id']);
        $this->assertDenied($r, 'admin deletes a Monarch seat');
        $this->assertStringContainsString('Monarch', $r['error']);
        $r = $this->manage->DeleteSeat($this->admin, $this->seat['ad']);
        $this->assertDenied($r, 'admin deletes a subtree holding a Monarch seat');
        $this->assertStringContainsString('Monarch', $r['error']);
        foreach ([$mon['id'], $this->seat['ad'], $this->seat['team']] as $kept) {
            $this->assertNotNull($this->store->_GetSeat($kept));
        }

        foreach ([['holder_mode' => 'manual'], ['officer_role' => 'Regent'], ['officer_kingdom_id' => $k2]] as $change) {
            $this->assertDenied($this->manage->SaveSeat($this->admin, ['seat_id' => $mon['id']] + $change), 'unseat via ' . key($change));
        }
        $row = $this->store->_GetSeat($mon['id']);
        $this->assertSame('officer', $row['holder_mode']);
        $this->assertSame('Monarch', $row['officer_role']);
        $this->assertSame($k, $row['officer_kingdom_id']);

        $this->assertDenied($this->manage->MoveSeat($this->admin, $mon['id'], $this->seat['ed']), 'move a Monarch seat');
        $this->assertDenied($this->manage->SaveSeat($this->admin, ['seat_id' => $mon['id'], 'parent_seat_id' => $this->seat['ed']]), 'move via save');
        $this->assertSame($this->seat['team'], $this->store->_GetSeat($mon['id'])['parent_seat_id']);
        $this->assertOk($this->manage->SaveSeat($this->admin, ['seat_id' => $mon['id'], 'title' => 'Renamed Monarch']), 'renaming is fine');
        $this->assertOk($this->manage->SaveSeat($this->admin, ['seat_id' => $mon['id'], 'parent_seat_id' => $this->seat['team'], 'title' => 'X']), 'unchanged parent is fine');
        $this->assertOk($this->manage->SaveSeat($this->admin, ['seat_id' => $mon['id'], 'holder_mode' => 'officer',
            'officer_role' => 'Monarch', 'officer_kingdom_id' => $k, 'title' => 'Same']), 'resending the same values is fine');
    }

    public function testFreeholdsGetNoMonarchSeatAndOrphanedMonarchSeatsCanBeCleared(): void
    {
        $scope = $this->fixture->scope();
        $free = $this->fixture->createKingdom('Freeholds');
        $gone = $this->fixture->createKingdom('gone');
        $this->assertArrayNotHasKey($free, $this->store->_ActiveKingdoms());
        $this->assertNotContains($free, array_column($this->manage->OfficerKingdoms($this->admin), 'kingdom_id'));

        $this->assertOk($this->manage->SyncKingdomSeats($this->admin, $scope));
        $byKingdom = [];
        foreach ($this->store->_ListSeats($scope) as $s) {
            if ($s['holder_mode'] === 'officer') {
                $byKingdom[$s['officer_kingdom_id']] = $s['seat_id'];
            }
        }
        $this->assertArrayNotHasKey($free, $byKingdom, 'the Freeholds have no Monarch');
        $this->assertArrayHasKey($gone, $byKingdom);

        $this->assertDenied($this->manage->DeleteSeat($this->admin, $byKingdom[$gone]), 'a live Monarch seat stays');
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . "kingdom SET active = 'Retired' WHERE kingdom_id = ?")->execute([$gone]);
        $this->assertDenied($this->manage->DeleteSeat($this->delegate, $byKingdom[$gone]), 'only an admin clears an orphan');
        $this->assertOk($this->manage->DeleteSeat($this->admin, $byKingdom[$gone]), 'an orphaned Monarch seat can be cleared');
        $this->assertNull($this->store->_GetSeat($byKingdom[$gone]));
    }

    public function testAdminDeleteOfSeatWithPastHoldersAuditsTheHistory(): void
    {
        $past = $this->hold($this->seat['team'], $this->outsider, '2019-01-01', '2020-12-31');
        $this->store->_UpdateHolder($past, ['bio' => 'secret bio', 'contact_mode' => 'seat']);

        $this->assertOk($this->manage->DeleteSeat($this->admin, $this->seat['team']));
        $this->assertNull($this->store->_GetSeat($this->seat['team']));

        $rows = $this->fixture->auditRows('OrgManage::DeleteSeat', $this->seat['team']);
        $this->assertCount(1, $rows);
        $prior = json_decode((string) $rows[0]['prior_state'], true);
        $this->assertSame('Team', $prior['title']);
        $this->assertCount(1, $prior['holders']);
        $h = $prior['holders'][0];
        $this->assertSame($this->outsider, $h['mundane_id']);
        $this->assertSame('2019-01-01', $h['start_date']);
        $this->assertSame('2020-12-31', $h['end_date']);
        $this->assertSame('seat', $h['contact_mode']);
        $this->assertArrayNotHasKey('bio', $h);
        $this->assertArrayNotHasKey('email', $h);
        $this->assertStringNotContainsString('secret bio', (string) $rows[0]['prior_state']);
        $this->assertStringNotContainsString('@', (string) $rows[0]['prior_state']);
    }

    public function testDelegateCannotTouchHoldersOutsideTheirSubtree(): void
    {
        $sibling = $this->hold($this->seat['treasurer'], $this->outsider, '2020-01-01');
        $aicomSide = $this->hold($this->seat['excom_member'], $this->outsider, '2020-01-01');

        foreach ([$sibling, $aicomSide] as $holderId) {
            $before = $this->store->_GetHolder($holderId);
            $this->assertDenied($this->manage->UpdateHolder($this->delegate, $holderId, ['bio' => 'hijack', 'end_date' => '2024-01-01']));
            $this->assertDenied($this->manage->VacateHolder($this->delegate, $holderId, '2024-01-01'));
            $this->assertSame($before, $this->store->_GetHolder($holderId), 'nothing written');
        }
        $this->assertSame([], $this->fixture->auditRows());
    }

    public function testAliasedFlagKeysAreNotApplied(): void
    {
        foreach (['Can_Edit_Subtree', 'CAN_EDIT_SUBTREE', 'can-edit-subtree', 'canEditSubtree', 'Holder_Mode'] as $alias) {
            $value = $alias === 'Holder_Mode' ? 'officer' : 1;
            $this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['ad'], 'title' => 'AD ' . $alias, $alias => $value]);
            $created = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['ad'], 'title' => 'New ' . $alias, $alias => $value]);

            $ad = $this->store->_GetSeat($this->seat['ad']);
            $this->assertSame(0, $ad['can_edit_subtree'], "$alias on update");
            $this->assertSame('manual', $ad['holder_mode'], "$alias on update");
            if ($created['ok']) {
                $row = $this->store->_GetSeat($created['id']);
                $this->assertSame(0, $row['can_edit_subtree'], "$alias on create");
                $this->assertSame('manual', $row['holder_mode'], "$alias on create");
            }
        }
        // No alias handed the delegate rights over AD's children's parent.
        $this->assertNotContains($this->seat['ed'], $this->manage->EditableSeatIds($this->delegate));
    }

    public function testSuccessfulWritesBumpTheOrgCacheStamp(): void
    {
        $saved = Ork3::$Lib->ghettocache ?? null;
        Ork3::$Lib->ghettocache = new class () {
            /** @var array<string, mixed> */
            public array $store = [];

            public function get($call, $key, $lifetime)
            {
                return $this->store["$call.$key"] ?? false;
            }

            public function cache($call, $key, $content)
            {
                $this->store["$call.$key"] = $content;

                return $content;
            }

            public function bust($call, $key)
            {
                unset($this->store["$call.$key"]);
            }
        };
        try {
            $scope = $this->fixture->scope();
            $v0 = CmsRenderCache::OrgVersion($scope['type'], $scope['id']);
            $this->assertNotNull($v0);

            $this->assertDenied($this->manage->SaveSeat($this->outsider, ['seat_id' => $this->seat['team'], 'title' => 'X']));
            $this->assertSame($v0, CmsRenderCache::OrgVersion($scope['type'], $scope['id']), 'a denial does not bust');

            usleep(1000);
            $this->assertOk($this->manage->SaveSeat($this->delegate, ['seat_id' => $this->seat['team'], 'title' => 'Team 2']));
            $v1 = CmsRenderCache::OrgVersion($scope['type'], $scope['id']);
            $this->assertNotSame($v0, $v1, 'SaveSeat busts the stamp');

            $this->assertOk($this->manage->AssignHolder($this->delegate, $this->seat['team'], $this->outsider, '2024-01-01', []));
            $v2 = CmsRenderCache::OrgVersion($scope['type'], $scope['id']);
            $this->assertNotSame($v1, $v2, 'AssignHolder busts the stamp');
        } finally {
            Ork3::$Lib->ghettocache = $saved;
        }
    }

    /* ---------------------------------------------------------------- consent */

    public function testSetOwnConsentTargetsOnlyTheCaller(): void
    {
        $other = $this->fixture->createPlayer('other');
        $this->assertOk($this->manage->SetOwnConsent($this->delegate, 1, 0));
        $this->assertSame(['name_consent' => 1, 'email_consent' => 0], array_map('intval', $this->fixture->rawConsent($this->delegate)));
        $this->assertNull($this->fixture->rawConsent($other));

        $this->assertOk($this->manage->SetOwnConsent($this->delegate, null, null));
        $this->assertDenied($this->manage->SetOwnConsent($this->delegate, 2, null));
        $this->assertDenied($this->manage->SetOwnConsent(0, 1, 1));

        // There is no actor/target split to abuse: the session user IS the target.
        $params = (new ReflectionMethod(OrgManage::class, 'SetOwnConsent'))->getParameters();
        $this->assertCount(3, $params);
        $this->assertSame('mundaneId', $params[0]->getName());
    }

    /* ------------------------------------------------------------------ audit */

    public function testEveryWriteIsAuditedWithoutEmailsOrTokens(): void
    {
        $scope = $this->fixture->scope();
        $body = $this->manage->SaveBody($this->admin, ['scope_type' => $scope['type'], 'scope_id' => $scope['id'], 'name' => 'B', 'slug' => 'b']);
        $seat = $this->manage->SaveSeat($this->delegate, ['parent_seat_id' => $this->seat['ad'], 'title' => 'S',
            'contact_email' => 'role@example.test', 'junk_key' => 'junk-value', 'Token' => 'abc']);
        $this->assertOk($this->manage->SaveSeat($this->delegate, ['seat_id' => $seat['id'], 'title' => 'S2', 'contact_email' => 'role2@example.test']));
        $this->assertOk($this->manage->MoveSeat($this->delegate, $seat['id'], $this->seat['team']));
        $h = $this->manage->AssignHolder(
            $this->delegate,
            $seat['id'],
            $this->outsider,
            '2024-01-01',
            ['contact_mode' => 'personal', 'bio' => 'mail me at me@example.test', 'photo_url' => 'https://x.test/@me.jpg']
        );
        $this->assertOk($h);
        $this->assertOk($this->manage->UpdateHolder($this->delegate, $h['id'], ['bio' => 'still me@example.test']));
        $this->assertOk($this->manage->VacateHolder($this->delegate, $h['id'], '2024-02-01'));
        $this->assertOk($this->manage->DeleteSeat($this->admin, $seat['id']), 'past holders: admin only');
        $this->assertOk($this->manage->SetOwnConsent($this->delegate, 1, 1));

        $expect = [
            ['OrgManage::SaveBody', $body['id']],
            ['OrgManage::SaveSeat', $seat['id']],
            ['OrgManage::MoveSeat', $seat['id']],
            ['OrgManage::AssignHolder', $h['id']],
            ['OrgManage::UpdateHolder', $h['id']],
            ['OrgManage::VacateHolder', $h['id']],
            ['OrgManage::DeleteSeat', $seat['id']],
            ['OrgManage::SetOwnConsent', $this->delegate],
        ];
        foreach ($expect as [$method, $id]) {
            $this->assertNotEmpty($this->fixture->auditRows($method, $id), "audit row for $method #$id");
        }
        $this->assertCount(2, $this->fixture->auditRows('OrgManage::SaveSeat', $seat['id']), 'create + update');

        foreach ($this->fixture->auditRows() as $row) {
            $blob = $row['parameters'] . $row['prior_state'] . $row['post_state'];
            $this->assertStringNotContainsString('@', $blob, 'no email in audit ' . $row['method_call']);
            $this->assertStringNotContainsStringIgnoringCase('token', $blob);
            $this->assertStringNotContainsString('junk', $blob, 'only applied fields are audited');
            $this->assertStringNotContainsString('mail me', $blob, 'free text is never audited verbatim');
            $params = json_decode((string) $row['parameters'], true);
            $this->assertArrayHasKey('ActorId', $params, $row['method_call']);
        }
    }

    /* ------------------------------------------------------------------- sync */

    public function testSyncKingdomSeatsWithoutAicomRootFails(): void
    {
        $r = $this->manage->SyncKingdomSeats($this->admin, $this->fixture->otherScope());
        $this->assertDenied($r);
        $this->assertStringContainsStringIgnoringCase('aicom', $r['error']);
    }

    public function testSyncKingdomSeatsIsIdempotentAndReportsOrphans(): void
    {
        $scope = $this->fixture->scope();
        $active = $this->fixture->createKingdom('active');
        $principality = $this->fixture->createKingdom('principality', $active);
        $retiring = $this->fixture->createKingdom('retiring');
        $retired = $this->fixture->createKingdom('retired', 0, 'Retired');

        $first = $this->manage->SyncKingdomSeats($this->admin, $scope);
        $this->assertOk($first);
        $this->assertNotEmpty($first['created']);

        $byKingdom = [];
        foreach ($this->store->_ListSeats($scope) as $s) {
            if ($s['holder_mode'] === 'officer') {
                $byKingdom[$s['officer_kingdom_id']][] = $s;
            }
        }
        $this->assertCount(1, $byKingdom[$active] ?? []);
        $this->assertCount(1, $byKingdom[$retiring] ?? []);
        $this->assertArrayNotHasKey($principality, $byKingdom);
        $this->assertArrayNotHasKey($retired, $byKingdom);
        $seat = $byKingdom[$active][0];
        $this->assertSame('Monarch', $seat['officer_role']);
        $this->assertSame($this->seat['aicom'], $seat['parent_seat_id']);
        $this->assertSame($this->body['aicom'], $seat['body_id']);
        $this->assertStringEndsWith('Monarch', $seat['title']);
        $this->assertSame(0, $seat['can_edit_subtree']);
        $this->assertNotEmpty($this->fixture->auditRows('OrgManage::SyncKingdomSeats'));

        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . "kingdom SET active = 'Retired' WHERE kingdom_id = ?")->execute([$retiring]);
        $second = $this->manage->SyncKingdomSeats($this->admin, $scope);
        $this->assertOk($second);
        $this->assertSame([], $second['created'], 'idempotent');
        $orphanKingdoms = array_column($second['orphaned'], 'officer_kingdom_id');
        $this->assertContains($retiring, $orphanKingdoms);
        $this->assertNotNull($this->store->_GetSeat($byKingdom[$retiring][0]['seat_id']), 'orphans are never deleted');
    }

    /* ----------------------------------------------------------------- forest */

    public function testForestIsFilteredByActor(): void
    {
        $scope = $this->fixture->scope();
        $this->hold($this->seat['team'], $this->outsider);

        $adminForest = $this->manage->Forest($this->admin, $scope);
        $ids = $this->seat;
        sort($ids);
        $this->assertSame(array_values($ids), $this->flatIds($adminForest));
        $adminNodes = $this->flatNodes($adminForest);
        foreach ($adminNodes as $node) {
            $this->assertTrue($node['editable']);
        }
        $this->assertSame($this->outsider, $adminNodes[$this->seat['team']]['holders'][0]['mundane_id']);
        foreach (['email', 'given_name', 'surname'] as $k) {
            $this->assertArrayNotHasKey($k, $adminNodes[$this->seat['team']]['holders'][0], 'Forest never returns ' . $k);
        }
        $this->assertStringNotContainsString('@', json_encode($adminForest));
        $this->assertStringNotContainsString('Givenoutsider', json_encode($adminForest));

        $delegateForest = $this->manage->Forest($this->delegate, $scope);
        $expected = [$this->seat['ed'], $this->seat['ad'], $this->seat['team']];
        sort($expected);
        $this->assertSame($expected, $this->flatIds($delegateForest));
        $this->assertCount(1, $delegateForest, 'their flagged seat is the root of their view');
        $nodes = $this->flatNodes($delegateForest);
        $this->assertFalse($nodes[$this->seat['ed']]['editable'], 'own seat is context, not editable');
        $this->assertTrue($nodes[$this->seat['ed']]['can_add_children']);
        $this->assertTrue($nodes[$this->seat['ad']]['editable']);
        $this->assertTrue($nodes[$this->seat['team']]['editable']);
        $teamHolder = $nodes[$this->seat['team']]['holders'][0];
        $this->assertSame($this->outsider, $teamHolder['mundane_id']);
        $this->assertArrayNotHasKey('email', $teamHolder);
        $this->assertStringNotContainsString('@', json_encode($delegateForest));

        $this->assertSame([], $this->manage->Forest($this->outsider, $scope));
    }

    public function testForestResolvesDerivedSeatsReadOnly(): void
    {
        $scope = $this->fixture->scope();
        $k = $this->fixture->createKingdom('forestk');
        $monarch = $this->fixture->createPlayer('monarch');
        $this->fixture->makeMonarch($k, $monarch);
        $officer = $this->manage->SaveSeat($this->admin, ['parent_seat_id' => $this->seat['aicom'], 'body_id' => $this->body['aicom'],
            'title' => 'K Monarch', 'holder_mode' => 'officer', 'officer_role' => 'Monarch', 'officer_kingdom_id' => $k]);
        $this->assertOk($officer);

        $nodes = $this->flatNodes($this->manage->Forest($this->admin, $scope));
        $node = $nodes[$officer['id']];
        $this->assertSame([], $node['holders']);
        $this->assertSame($monarch, $node['monarch']['mundane_id']);
        $this->assertSame('T3ORG monarch', $node['monarch']['persona']);
    }

    public function testForestShowsScheduledHoldersAndRecentHistory(): void
    {
        $scope = $this->fixture->scope();
        $current = $this->fixture->createPlayer('fcurrent');
        $incoming = $this->fixture->createPlayer('fincoming');
        $past = $this->fixture->createPlayer('fpast');
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        $curId = $this->hold($this->seat['team'], $current, '2020-01-01');
        $incId = $this->hold($this->seat['team'], $incoming, $tomorrow);
        // 52 ended terms: only the 50 most recent come back, newest first,
        // and the seat says its history was truncated.
        $ended = [];
        for ($i = 1; $i <= 51; $i++) {
            $y = 1950 + $i;
            $ended[$y] = $this->hold($this->seat['team'], $past, $y . '-01-01', $y . '-06-30');
        }
        $lastEnded = $this->hold($this->seat['team'], $this->outsider, '2024-01-01', $yesterday);

        $nodes = $this->flatNodes($this->manage->Forest($this->admin, $scope));
        $team = $nodes[$this->seat['team']];
        $byId = [];
        foreach ($team['holders'] as $h) {
            $byId[$h['holder_id']] = $h;
        }
        $this->assertSame([$curId, $incId], array_keys($byId), 'current then scheduled, no ended rows');
        $this->assertFalse($byId[$curId]['scheduled']);
        $this->assertTrue($byId[$incId]['scheduled']);

        $history = array_column($team['history'], 'holder_id');
        $this->assertCount(50, $history, 'history is capped per seat');
        $this->assertTrue($team['history_truncated'], 'the cap is reported, not silent');
        $this->assertSame($lastEnded, $history[0], 'most recently ended first');
        $this->assertSame($ended[2001], $history[1]);
        $this->assertNotContains($ended[1951], $history);
        $this->assertNotContains($ended[1952], $history);
        $this->assertContains($ended[1953], $history);
        $this->assertSame([], $nodes[$this->seat['ad']]['history']);
        $this->assertFalse($nodes[$this->seat['ad']]['history_truncated']);
        foreach (['email', 'given_name', 'surname'] as $k) {
            $this->assertArrayNotHasKey($k, $team['history'][0], 'not even admins get ' . $k);
            $this->assertArrayNotHasKey($k, $team['holders'][0], 'not even admins get ' . $k);
        }

        // Delegate view: same shape, no emails or real names anywhere.
        $dNodes = $this->flatNodes($this->manage->Forest($this->delegate, $scope));
        $dTeam = $dNodes[$this->seat['team']];
        $this->assertCount(2, $dTeam['holders']);
        $this->assertCount(50, $dTeam['history']);
        $this->assertTrue($dTeam['history_truncated']);
        $this->assertArrayNotHasKey('email', $dTeam['history'][0]);
        $this->assertArrayNotHasKey('given_name', $dTeam['history'][0]);
        $this->assertArrayNotHasKey('surname', $dTeam['holders'][1]);
        $this->assertStringNotContainsString('@', json_encode($dNodes));
    }

    public function testAssignHolderRejectsDuplicateCurrentOrUpcomingAssignment(): void
    {
        $p = $this->fixture->createPlayer('dup');
        $today = OrgStore::Today();
        $future = date('Y-m-d', strtotime('+30 days'));

        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['team'], $p, $today, []));
        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['team'], $p, $today, []), 'same seat, current');
        $this->assertDenied($this->manage->AssignHolder($this->delegate, $this->seat['team'], $p, $future, []), 'open-ended current row overlaps');

        // Upcoming (scheduled) row blocks a second assignment too.
        $q = $this->fixture->createPlayer('dupnext');
        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['ad'], $q, $future, []));
        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['ad'], $q, $today, []), 'upcoming row');
        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['ad'], $q, date('Y-m-d', strtotime('+60 days')), []));

        // An ended earlier term does not block re-assignment.
        $r = $this->fixture->createPlayer('dupback');
        $this->hold($this->seat['team'], $r, '2019-01-01', '2019-12-31');
        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['team'], $r, $today, []), 'earlier term ended');

        // A current term with a set end date may be followed by a new term after it.
        $s = $this->fixture->createPlayer('dupnextterm');
        $this->hold($this->seat['team'], $s, '2020-01-01', $future);
        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['team'], $s, $today, []), 'overlaps the running term');
        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['team'], $s, date('Y-m-d', strtotime('+31 days')), []));

        // The same player on a DIFFERENT seat is fine.
        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['treasurer'], $p, $today, []));

        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['team'], $this->outsider, 'not-a-date', []));
    }

    public function testUpdateHolderRejectsReopeningAnOverlappingTerm(): void
    {
        // An old ended term and the player's newer current term on the same seat.
        $p = $this->fixture->createPlayer('reopen');
        $old = $this->hold($this->seat['team'], $p, '2019-01-01', '2019-12-31');
        $cur = $this->hold($this->seat['team'], $p, '2020-01-01');

        // "Clear end date" on the old term would make two open rows: rejected.
        $r = $this->manage->UpdateHolder($this->admin, $old, ['end_date' => '']);
        $this->assertDenied($r, 'reopen overlaps the current term');
        $this->assertStringContainsString('overlap', $r['error']);
        $this->assertSame('2019-12-31', $this->store->_GetHolder($old)['end_date']);

        // Stretching the old term into the current one is rejected too.
        $this->assertDenied($this->manage->UpdateHolder($this->admin, $old, ['end_date' => '2020-06-30']));
        $this->assertDenied($this->manage->UpdateHolder($this->delegate, $old, ['start_date' => '2019-01-01', 'end_date' => '']));

        // A row never overlaps itself: editing the current term's dates is fine.
        $this->assertOk($this->manage->UpdateHolder($this->admin, $cur, ['start_date' => '2020-02-01']));
        // Bio-only edits are unaffected.
        $this->assertOk($this->manage->UpdateHolder($this->admin, $old, ['bio' => 'Old term notes']));
        $this->assertOk($this->manage->UpdateHolder($this->admin, $old, ['end_date' => '2020-01-31']), 'ends before the edited current term starts');

        // Reopening with no other term for THAT player is allowed (the other
        // player's current term on the same seat is not an overlap).
        $q = $this->fixture->createPlayer('reopenok');
        $lone = $this->hold($this->seat['team'], $q, '2019-01-01', '2019-12-31');
        $this->assertOk($this->manage->UpdateHolder($this->admin, $lone, ['end_date' => '']));
        $this->assertNull($this->store->_GetHolder($lone)['end_date']);
        $this->assertContains($lone, array_column($this->store->_ListHolders([$this->seat['team']], true), 'holder_id'));
    }

    public function testAssignHolderAcceptsAnEndDate(): void
    {
        $p = $this->fixture->createPlayer('assignend');
        $today = OrgStore::Today();
        $r = $this->manage->AssignHolder($this->admin, $this->seat['team'], $p, '2018-01-01', ['end_date' => '2018-12-31', 'contact_mode' => 'seat']);
        $this->assertOk($r);
        $row = $this->store->_GetHolder($r['id']);
        $this->assertSame('2018-12-31', $row['end_date'], 'one request stores the end date');
        $this->assertSame('seat', $row['contact_mode']);

        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['team'], $p, '2017-01-01', ['end_date' => '2016-12-31']), 'end before start');
        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['team'], $p, '2017-01-01', ['end_date' => 'soon']), 'invalid end');
        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['team'], $p, '2018-06-01', ['end_date' => '2019-06-30']), 'overlaps the 2018 term');

        // A bounded term may sit before a scheduled one; one running into it may not.
        $future = date('Y-m-d', strtotime('+30 days'));
        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['ad'], $p, $future, []));
        $this->assertDenied($this->manage->AssignHolder($this->admin, $this->seat['ad'], $p, $today, ['end_date' => date('Y-m-d', strtotime('+40 days'))]));
        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['ad'], $p, $today, ['end_date' => date('Y-m-d', strtotime('+10 days'))]));
        // An empty end_date means open-ended, as before.
        $this->assertOk($this->manage->AssignHolder($this->admin, $this->seat['treasurer'], $p, $today, ['end_date' => '']));
        $this->assertCount(1, $this->store->_ListHolders([$this->seat['treasurer']], true));
    }

    public function testOwnConsentReadsOnlyTheCaller(): void
    {
        $this->assertSame(['name' => null, 'email' => null], $this->manage->OwnConsent($this->delegate));
        $this->assertOk($this->manage->SetOwnConsent($this->delegate, 1, 0));
        $this->assertSame(['name' => 1, 'email' => 0], $this->manage->OwnConsent($this->delegate));
        $this->assertSame(['name' => null, 'email' => null], $this->manage->OwnConsent($this->outsider));
        $this->assertSame(['name' => null, 'email' => null], $this->manage->OwnConsent(0));

        $params = (new ReflectionMethod(OrgManage::class, 'OwnConsent'))->getParameters();
        $this->assertCount(1, $params, 'self only: no target parameter');
    }

    public function testToolAccessAdmitsAdminsAndDelegatesOnly(): void
    {
        $this->assertTrue($this->manage->HasToolAccess($this->admin));
        $this->assertTrue($this->manage->HasToolAccess($this->delegate));
        $this->assertFalse($this->manage->HasToolAccess($this->outsider));
        $this->assertFalse($this->manage->HasToolAccess(0));

        // A freshly flagged seat with no descendants yet: its holder must still
        // reach the tool to add the first seat beneath it.
        $leafHolder = $this->fixture->createPlayer('leafholder');
        $leaf = $this->manage->SaveSeat($this->admin, ['parent_seat_id' => $this->seat['board'], 'title' => 'Leaf', 'can_edit_subtree' => 1]);
        $this->assertOk($leaf);
        $this->hold($leaf['id'], $leafHolder);
        $this->assertSame([], $this->manage->EditableSeatIds($leafHolder));
        $this->assertTrue($this->manage->HasToolAccess($leafHolder));

        // An ended or plain holder gets nothing.
        $former = $this->fixture->createPlayer('formertool');
        $this->hold($this->seat['ed'], $former, '2019-01-01', '2019-12-31');
        $this->assertFalse($this->manage->HasToolAccess($former));
        $plain = $this->fixture->createPlayer('plaintool');
        $this->hold($this->seat['ad'], $plain);
        $this->assertFalse($this->manage->HasToolAccess($plain));
    }

    /* ---------------------------------------------------------- json exposure */

    public function testOrgLibsAreNotWhitelistedInTheJsonService(): void
    {
        $src = (string) file_get_contents(ORK3_ROOT . '/orkservice/Json/index.php');
        $this->assertSame(1, preg_match('/new JsonServer\(array\((.*?)\)\);/s', $src, $m), 'whitelist literal found');
        preg_match_all("/'([A-Za-z]+)'/", $m[1], $names);
        $this->assertNotEmpty($names[1]);
        foreach (['OrgManage', 'OrgStore', 'OrgTree', 'OrgDisclosure', 'OrgPublic'] as $class) {
            $this->assertNotContains($class, $names[1]);
            $this->assertNotContains(strtolower($class), array_map('strtolower', $names[1]));
        }
    }
}
