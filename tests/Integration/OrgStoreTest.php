<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * OrgStore: the SQL layer for org-structure bodies, seats, holders, consent
 * and the active-kingdom monarch map.
 */
final class OrgStoreTest extends TestCase
{
    private OrgFixture $fixture;

    private OrgStore $store;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        $this->fixture = OrgFixture::create();
        $this->store = new OrgStore();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function makeBody(string $slug = 'board', string $name = 'Board of Directors'): int
    {
        $scope = $this->fixture->scope();

        return $this->store->_SaveBody([
            'scope_type' => $scope['type'],
            'scope_id' => $scope['id'],
            'name' => $name,
            'slug' => $slug,
            'sort' => 2,
        ]);
    }

    private function makeSeat(int $bodyId, string $title, ?int $parentId = null, array $extra = []): int
    {
        $scope = $this->fixture->scope();

        return $this->store->_InsertSeat(array_merge([
            'body_id' => $bodyId,
            'parent_seat_id' => $parentId,
            'scope_type' => $scope['type'],
            'scope_id' => $scope['id'],
            'title' => $title,
        ], $extra));
    }

    public function testRegisteredOnTheLibContainer(): void
    {
        $this->assertInstanceOf(OrgStore::class, Ork3::$Lib->orgstore);
    }

    public function testBodyRoundTripInsertAndUpdate(): void
    {
        $bodyId = $this->makeBody();
        $this->assertGreaterThan(0, $bodyId);

        $bodies = $this->store->_ListBodies($this->fixture->scope());
        $this->assertCount(1, $bodies);
        $this->assertSame($bodyId, $bodies[0]['body_id']);
        $this->assertSame('Board of Directors', $bodies[0]['name']);
        $this->assertSame('board', $bodies[0]['slug']);
        $this->assertSame(2, $bodies[0]['sort']);
        $this->assertSame('park', $bodies[0]['scope_type']);

        $scope = $this->fixture->scope();
        $same = $this->store->_SaveBody([
            'body_id' => $bodyId,
            'scope_type' => $scope['type'],
            'scope_id' => $scope['id'],
            'name' => 'The Board',
            'slug' => 'board',
            'sort' => 5,
        ]);
        $this->assertSame($bodyId, $same);
        $bodies = $this->store->_ListBodies($scope);
        $this->assertCount(1, $bodies);
        $this->assertSame('The Board', $bodies[0]['name']);
        $this->assertSame(5, $bodies[0]['sort']);

        // Other scopes do not see it.
        $this->assertSame([], $this->store->_ListBodies(['type' => 'park', 'id' => $scope['id'] + 1]));
    }

    public function testDuplicateBodySlugInScopeIsRejected(): void
    {
        $this->assertGreaterThan(0, $this->makeBody('dup'));
        $this->assertSame(0, $this->makeBody('dup', 'Another'));
    }

    public function testSeatRoundTripTreeAndUpdateToNull(): void
    {
        $bodyId = $this->makeBody();
        $root = $this->makeSeat($bodyId, 'Board Root', null, ['sort' => 1, 'public_office' => 1]);
        $child = $this->makeSeat($bodyId, 'Executive Director', $root, [
            'sort' => 2,
            'can_edit_subtree' => 1,
            'contact_email' => 'ed@example.test',
            'officer_role' => 'Monarch',
            'officer_kingdom_id' => 42,
        ]);
        $this->assertGreaterThan(0, $root);
        $this->assertGreaterThan(0, $child);

        $seat = $this->store->_GetSeat($child);
        $this->assertNotNull($seat);
        $this->assertSame($child, $seat['seat_id']);
        $this->assertSame($bodyId, $seat['body_id']);
        $this->assertSame($root, $seat['parent_seat_id']);
        $this->assertSame('Executive Director', $seat['title']);
        $this->assertSame(1, $seat['can_edit_subtree']);
        $this->assertSame(0, $seat['public_office']);
        $this->assertSame('manual', $seat['holder_mode']);
        $this->assertSame('ed@example.test', $seat['contact_email']);
        $this->assertSame('Monarch', $seat['officer_role']);
        $this->assertSame(42, $seat['officer_kingdom_id']);

        $rootRow = $this->store->_GetSeat($root);
        $this->assertNull($rootRow['parent_seat_id']);
        $this->assertSame(1, $rootRow['public_office']);

        $seats = $this->store->_ListSeats($this->fixture->scope());
        $this->assertSame([$root, $child], array_column($seats, 'seat_id'));

        $this->assertTrue($this->store->_SeatHasChildren($root));
        $this->assertFalse($this->store->_SeatHasChildren($child));

        // NULLable columns can be set back to NULL.
        $this->assertTrue($this->store->_UpdateSeat($child, [
            'title' => 'ED',
            'contact_email' => null,
            'officer_role' => null,
            'officer_kingdom_id' => null,
            'parent_seat_id' => null,
        ]));
        $seat = $this->store->_GetSeat($child);
        $this->assertSame('ED', $seat['title']);
        $this->assertNull($seat['contact_email']);
        $this->assertNull($seat['officer_role']);
        $this->assertNull($seat['officer_kingdom_id']);
        $this->assertNull($seat['parent_seat_id']);
        $this->assertFalse($this->store->_SeatHasChildren($root));

        $this->assertNull($this->store->_GetSeat(0));
        $this->assertFalse($this->store->_UpdateSeat(0, ['title' => 'x']));
    }

    public function testDeleteSeat(): void
    {
        $bodyId = $this->makeBody();
        $root = $this->makeSeat($bodyId, 'Root');
        $child = $this->makeSeat($bodyId, 'Child', $root);

        // Parent with a child is refused by the FK (RESTRICT).
        $this->assertFalse($this->store->_DeleteSeat($root));
        $this->assertNotNull($this->store->_GetSeat($root));

        $this->assertTrue($this->store->_DeleteSeat($child));
        $this->assertNull($this->store->_GetSeat($child));
        $this->assertFalse($this->store->_DeleteSeat($child));
        $this->assertTrue($this->store->_DeleteSeat($root));
    }

    public function testHolderRoundTripAndTwoCurrentHoldersOnOneSeat(): void
    {
        $bodyId = $this->makeBody();
        $seat = $this->makeSeat($bodyId, 'Board Member');
        $a = $this->fixture->createPlayer('alpha');
        $b = $this->fixture->createPlayer('beta', 1);

        $ha = $this->store->_InsertHolder([
            'seat_id' => $seat,
            'mundane_id' => $a,
            'start_date' => '2026-01-01',
            'contact_mode' => 'seat',
            'photo_url' => 'https://example.test/a.png',
            'bio' => 'Hello',
        ]);
        $hb = $this->store->_InsertHolder([
            'seat_id' => $seat,
            'mundane_id' => $b,
            'start_date' => '2026-02-01',
        ]);
        $this->assertGreaterThan(0, $ha);
        $this->assertGreaterThan(0, $hb);
        $this->assertNotSame($ha, $hb);

        $holders = $this->store->_ListHolders([$seat], true);
        $this->assertCount(2, $holders);
        $byId = array_column($holders, null, 'holder_id');
        $this->assertSame($seat, $byId[$ha]['seat_id']);
        $this->assertSame($a, $byId[$ha]['mundane_id']);
        $this->assertSame('2026-01-01', $byId[$ha]['start_date']);
        $this->assertNull($byId[$ha]['end_date']);
        $this->assertSame('seat', $byId[$ha]['contact_mode']);
        $this->assertSame('https://example.test/a.png', $byId[$ha]['photo_url']);
        $this->assertSame('Hello', $byId[$ha]['bio']);
        $this->assertSame('T3ORG alpha', $byId[$ha]['persona']);
        $this->assertSame('Givenalpha', $byId[$ha]['given_name']);
        $this->assertSame('Suralpha', $byId[$ha]['surname']);
        $this->assertSame(0, $byId[$ha]['restricted']);
        $this->assertStringEndsWith('@example.test', $byId[$ha]['email']);
        $this->assertSame(1, $byId[$hb]['restricted']);
        $this->assertSame('none', $byId[$hb]['contact_mode']);

        $this->assertTrue($this->store->_UpdateHolder($hb, ['contact_mode' => 'personal', 'bio' => null]));
        $rows = array_column($this->store->_ListHolders([$seat], false), null, 'holder_id');
        $this->assertSame('personal', $rows[$hb]['contact_mode']);
        $this->assertNull($rows[$hb]['bio']);

        $this->assertSame([$seat], $this->store->_CurrentSeatIdsForPlayer($a));
        $this->assertSame([], $this->store->_ListHolders([], true));
    }

    /**
     * One source of "today": the app date (PHP, app timezone). CURDATE() runs
     * in the DB's timezone (UTC) and made tomorrow's holders current after
     * 18:00 Chicago, so no org lib may use it in code.
     */
    public function testOrgLibsUseTheAppDateNotDbCurdate(): void
    {
        $this->assertSame(date('Y-m-d'), OrgStore::Today());
        foreach (['OrgStore', 'OrgManage', 'OrgPublic'] as $class) {
            $code = '';
            foreach (token_get_all((string) file_get_contents(ORK3_ROOT . '/system/lib/ork3/class.' . $class . '.php')) as $t) {
                if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($t) ? $t[1] : $t;
            }
            $this->assertStringNotContainsStringIgnoringCase('CURDATE', $code, $class);
            $this->assertStringNotContainsStringIgnoringCase('CURRENT_DATE', $code, $class);
        }
    }

    public function testEndedHolderExcludedFromCurrentOnly(): void
    {
        $bodyId = $this->makeBody();
        $seat = $this->makeSeat($bodyId, 'Treasurer');
        $old = $this->fixture->createPlayer('old');
        $new = $this->fixture->createPlayer('new');
        $today = $this->fixture->createPlayer('today');

        $hOld = $this->store->_InsertHolder(['seat_id' => $seat, 'mundane_id' => $old, 'start_date' => '2024-01-01']);
        $hNew = $this->store->_InsertHolder(['seat_id' => $seat, 'mundane_id' => $new, 'start_date' => '2025-01-01']);
        $hToday = $this->store->_InsertHolder(['seat_id' => $seat, 'mundane_id' => $today, 'start_date' => '2025-01-01']);

        $this->assertTrue($this->store->_EndHolder($hOld, '2024-12-31'));
        // Ending today still counts as current (end_date >= OrgStore::Today()).
        $this->assertTrue($this->store->_EndHolder($hToday, OrgStore::Today()));
        $this->assertFalse($this->store->_EndHolder($hNew, 'not-a-date'));

        $current = array_column($this->store->_ListHolders([$seat], true), 'holder_id');
        sort($current);
        $expected = [$hNew, $hToday];
        sort($expected);
        $this->assertSame($expected, $current);

        $all = $this->store->_ListHolders([$seat], false);
        $this->assertCount(3, $all);
        $ended = array_column($all, null, 'holder_id')[$hOld];
        $this->assertSame('2024-12-31', $ended['end_date']);

        $this->assertSame([], $this->store->_CurrentSeatIdsForPlayer($old));
        $this->assertSame([$seat], $this->store->_CurrentSeatIdsForPlayer($new));

        // Reopen via update to NULL end_date.
        $this->assertTrue($this->store->_UpdateHolder($hOld, ['end_date' => null]));
        $this->assertSame([$seat], $this->store->_CurrentSeatIdsForPlayer($old));
    }

    public function testConsentNullPersistsAndReadsBackNull(): void
    {
        $p = $this->fixture->createPlayer('consent');
        $other = $this->fixture->createPlayer('noconsent');

        $this->assertTrue($this->store->_SetConsent($p, null, 1));
        $raw = $this->fixture->rawConsent($p);
        $this->assertNotNull($raw);
        $this->assertNull($raw['name_consent']);
        $this->assertSame(1, (int) $raw['email_consent']);

        $got = $this->store->_GetConsent([$p, $other]);
        $this->assertSame(['name' => null, 'email' => 1], $got[$p]);
        // No row => both unset.
        $this->assertSame(['name' => null, 'email' => null], $got[$other]);

        // Overwrite, including back to NULL from a value.
        $this->assertTrue($this->store->_SetConsent($p, 0, null));
        $this->assertSame(['name' => 0, 'email' => null], $this->store->_GetConsent([$p])[$p]);

        $this->assertFalse($this->store->_SetConsent($p, 2, null));
        $this->assertSame([], $this->store->_GetConsent([]));
    }

    public function testActiveKingdomMonarchs(): void
    {
        $withMonarch = $this->fixture->createKingdom('crowned');
        $vacant = $this->fixture->createKingdom('vacant');
        $principality = $this->fixture->createKingdom('principality', $withMonarch);
        $retired = $this->fixture->createKingdom('retired', 0, 'Retired');

        $king = $this->fixture->createPlayer('king', 1);
        $prince = $this->fixture->createPlayer('prince');
        $old = $this->fixture->createPlayer('oldking');
        $this->fixture->makeMonarch($withMonarch, $king);
        $this->fixture->makeMonarch($principality, $prince);
        $this->fixture->makeMonarch($retired, $old);

        $map = $this->store->_ActiveKingdomMonarchs();

        $this->assertArrayHasKey($withMonarch, $map);
        $this->assertArrayHasKey($vacant, $map);
        $this->assertNull($map[$vacant]);
        $this->assertArrayNotHasKey($principality, $map);
        $this->assertArrayNotHasKey($retired, $map);

        $row = $map[$withMonarch];
        $this->assertSame($king, $row['mundane_id']);
        $this->assertSame('T3ORG king', $row['persona']);
        $this->assertSame('Givenking', $row['given_name']);
        $this->assertSame('Surking', $row['surname']);
        $this->assertSame(1, $row['restricted']);
        $this->assertSame($withMonarch, $row['kingdom_id']);
        $this->assertStringStartsWith('T3ORG crowned', $row['kingdom_name']);
    }

    private function makeBodyIn(array $scope, string $slug): int
    {
        return $this->store->_SaveBody([
            'scope_type' => $scope['type'],
            'scope_id' => $scope['id'],
            'name' => 'Body ' . $slug,
            'slug' => $slug,
        ]);
    }

    public function testSeatScopeIsDerivedFromItsBody(): void
    {
        $scope = $this->fixture->scope();
        $bodyId = $this->makeBody();

        // Omitted scope: taken from the body, not the column default global/0.
        $seat = $this->store->_InsertSeat(['body_id' => $bodyId, 'title' => 'No scope given']);
        $this->assertGreaterThan(0, $seat);
        $row = $this->store->_GetSeat($seat);
        $this->assertSame($scope['type'], $row['scope_type']);
        $this->assertSame($scope['id'], $row['scope_id']);

        // Explicit mismatch is rejected.
        $other = $this->fixture->otherScope();
        $this->assertSame(0, $this->store->_InsertSeat([
            'body_id' => $bodyId, 'title' => 'Wrong id', 'scope_type' => 'park', 'scope_id' => $other['id'],
        ]));
        $this->assertSame(0, $this->store->_InsertSeat([
            'body_id' => $bodyId, 'title' => 'Wrong type', 'scope_type' => 'global',
        ]));
        // An update cannot move a seat's scope away from its body either.
        $this->assertFalse($this->store->_UpdateSeat($seat, ['scope_type' => 'park', 'scope_id' => $other['id']]));
        $this->assertSame($scope['id'], $this->store->_GetSeat($seat)['scope_id']);
    }

    public function testParentSeatMustShareScopeButMayBeInAnotherBody(): void
    {
        $bodyA = $this->makeBody('aicom', 'AICOM');
        $bodyB = $this->makeBody('exec', 'Executive Committee');
        $bodyFar = $this->makeBodyIn($this->fixture->otherScope(), 'far');
        $this->assertGreaterThan(0, $bodyFar);

        $root = $this->makeSeat($bodyA, 'Circle of Monarchs');
        $farRoot = $this->store->_InsertSeat(['body_id' => $bodyFar, 'title' => 'Far root']);
        $this->assertGreaterThan(0, $farRoot);

        // Same scope, different body: allowed (Executive Committee under the AICOM root).
        $exec = $this->store->_InsertSeat(['body_id' => $bodyB, 'parent_seat_id' => $root, 'title' => 'Executive Committee']);
        $this->assertGreaterThan(0, $exec);

        // Parent in another scope: refused on insert and on reparent.
        $this->assertSame(0, $this->store->_InsertSeat(['body_id' => $bodyB, 'parent_seat_id' => $farRoot, 'title' => 'Cross']));
        $this->assertFalse($this->store->_UpdateSeat($exec, ['parent_seat_id' => $farRoot]));
        $this->assertSame($root, $this->store->_GetSeat($exec)['parent_seat_id']);
        // Self-parent refused.
        $this->assertFalse($this->store->_UpdateSeat($exec, ['parent_seat_id' => $exec]));
    }

    public function testBodyOrScopeMoveRefusedForSeatWithChildren(): void
    {
        $scope = $this->fixture->scope();
        $other = $this->fixture->otherScope();
        $bodyA = $this->makeBody('a', 'A');
        $bodyB = $this->makeBody('b', 'B');
        $bodyFar = $this->makeBodyIn($other, 'far');

        $root = $this->makeSeat($bodyA, 'Root');
        $child = $this->makeSeat($bodyA, 'Child', $root, ['sort' => 1]);
        $lone = $this->makeSeat($bodyA, 'Lone', null, ['sort' => 2]);

        $this->assertFalse($this->store->_UpdateSeat($root, ['body_id' => $bodyB]));
        $this->assertFalse($this->store->_UpdateSeat($root, ['body_id' => $bodyFar]));
        $this->assertSame($bodyA, $this->store->_GetSeat($root)['body_id']);

        // A leaf may change body within its scope.
        $this->assertTrue($this->store->_UpdateSeat($child, ['body_id' => $bodyB]));
        $this->assertSame($bodyB, $this->store->_GetSeat($child)['body_id']);
        // But not to another scope while its parent stays behind.
        $this->assertFalse($this->store->_UpdateSeat($child, ['body_id' => $bodyFar]));

        // A parentless leaf moving body follows the new body's scope.
        $this->assertTrue($this->store->_UpdateSeat($lone, ['body_id' => $bodyFar]));
        $this->assertSame($other['id'], $this->store->_GetSeat($lone)['scope_id']);
        $this->assertSame([$root, $child], array_column($this->store->_ListSeats($scope), 'seat_id'));
    }

    public function testBodyScopeChangeRefusedWhenItHasSeats(): void
    {
        $scope = $this->fixture->scope();
        $other = $this->fixture->otherScope();
        $withSeats = $this->makeBody('busy', 'Busy');
        $this->makeSeat($withSeats, 'Seat');
        $empty = $this->makeBody('empty', 'Empty');

        $this->assertSame(0, $this->store->_SaveBody([
            'body_id' => $withSeats, 'scope_type' => $other['type'], 'scope_id' => $other['id'],
            'name' => 'Busy', 'slug' => 'busy',
        ]));
        $this->assertCount(2, $this->store->_ListBodies($scope));

        // Same-scope edits still work; an empty body may move.
        $this->assertSame($withSeats, $this->store->_SaveBody([
            'body_id' => $withSeats, 'scope_type' => $scope['type'], 'scope_id' => $scope['id'],
            'name' => 'Busier', 'slug' => 'busy',
        ]));
        $this->assertSame($empty, $this->store->_SaveBody([
            'body_id' => $empty, 'scope_type' => $other['type'], 'scope_id' => $other['id'],
            'name' => 'Empty', 'slug' => 'empty',
        ]));
    }

    public function testGlobalScopeForcesScopeIdZero(): void
    {
        $slug = 't3org-global-' . bin2hex(random_bytes(4));
        $bodyId = $this->store->_SaveBody(['scope_type' => 'global', 'scope_id' => 7, 'name' => 'G', 'slug' => $slug]);
        $this->assertGreaterThan(0, $bodyId);
        $this->fixture->trackBody($bodyId);

        $seat = $this->store->_InsertSeat([
            'body_id' => $bodyId, 'title' => 'Global seat', 'scope_type' => 'global', 'scope_id' => 7,
        ]);
        $this->assertGreaterThan(0, $seat);
        $row = $this->store->_GetSeat($seat);
        $this->assertSame('global', $row['scope_type']);
        $this->assertSame(0, $row['scope_id']);
        $this->assertTrue($this->store->_UpdateSeat($seat, ['scope_type' => 'global', 'scope_id' => 9]));
        $this->assertSame(0, $this->store->_GetSeat($seat)['scope_id']);
    }

    /**
     * A Monarch office recorded with mundane_id 0 is vacant. (A newest-row
     * tie-break cannot be exercised: ork_officer's UNIQUE (kingdom_id,
     * park_id, role) allows one kingdom-level Monarch row per kingdom.)
     */
    public function testZeroMundaneMonarchIsVacant(): void
    {
        $vacated = $this->fixture->createKingdom('vacated');
        $crowned = $this->fixture->createKingdom('crowned2');
        $king = $this->fixture->createPlayer('king2');
        $this->fixture->makeMonarch($vacated, 0);
        $this->fixture->makeMonarch($crowned, $king);

        $map = $this->store->_ActiveKingdomMonarchs();

        $this->assertArrayHasKey($vacated, $map);
        $this->assertNull($map[$vacated]);
        $this->assertSame($king, $map[$crowned]['mundane_id']);
    }

    public function testOfficerTableAllowsOneKingdomMonarchRow(): void
    {
        $kid = $this->fixture->createKingdom('onlyone');
        $this->fixture->makeMonarch($kid, $this->fixture->createPlayer('first'));
        $this->expectException(PDOException::class);
        $this->fixture->makeMonarch($kid, $this->fixture->createPlayer('second'));
    }
}
