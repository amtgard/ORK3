<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner's read-only roll-up of child scopes (spec PL-M12, Ruling R28;
 * planner-design §5.3 calendar and get access levels, §12.2 roll-up cases).
 *
 * Also private items (PL-S2), hand-over of a person's items (reassignAll,
 * PL-S12), my items across groups (mine, PL-S5) and item history (PL-S14).
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z; principality P (parent K,
 * IMP on) with park X; principality Q (parent K, IMP off) with park W. A K
 * officer, a Y officer, a member at K, two members at Y, a member at Z, an
 * ORK admin and an outsider.
 */
final class ImpPlanRollupTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $P = 0;
    private int $X = 0;
    private int $Q = 0;
    private int $W = 0;
    private int $kOfficer = 0;
    private int $yOfficer = 0;
    private int $memberY2 = 0;
    private int $memberK = 0;
    private int $memberY = 0;
    private int $memberZ = 0;
    private int $admin = 0;
    private int $outsider = 0;

    private int $kingdomItem = 0;
    private int $parkItem = 0;
    private int $zItem = 0;
    private int $pItem = 0;
    private int $xItem = 0;
    private int $qItem = 0;
    private int $wItem = 0;
    private int $privateItem = 0;
    private bool $amtgardEnabledHere = false;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('rolK');
        $this->Y = $this->park($this->K, 'rolY');
        $this->Z = $this->park($this->K, 'rolZ');
        $this->P = $this->kingdom('rolP', $this->K);
        $this->X = $this->park($this->P, 'rolX');
        $this->Q = $this->kingdom('rolQ', $this->K);
        $this->W = $this->park($this->Q, 'rolW');
        $this->impEnable($this->K);
        $this->impEnable($this->P);

        $this->kOfficer = $this->player('rolKOff', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K);
        $this->memberK = $this->player('rolKMem', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('rolYMem', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->memberZ = $this->player('rolZMem', $this->Z, $this->K);
        $this->impMember($this->K, $this->Z, $this->memberZ);
        $this->admin = $this->player('rolAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->outsider = $this->player('rolOut', $this->Z, $this->K);
        $this->yOfficer = $this->player('rolYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY2 = $this->player('rolYMem2', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY2);

        $at = ['plan_date' => '2026-12-10'];
        $this->kingdomItem = $this->planItem($this->K, 0, $this->memberK, ['title' => 'Kingdom post'] + $at);
        $this->parkItem = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Y post', 'notes' => 'Y team only'] + $at);
        $this->zItem = $this->planItem($this->K, $this->Z, $this->memberZ, ['title' => 'Z post'] + $at);
        $this->pItem = $this->planItem($this->P, 0, $this->memberK, ['title' => 'P post'] + $at);
        $this->xItem = $this->planItem($this->P, $this->X, $this->memberK, ['title' => 'X post'] + $at);
        $this->qItem = $this->planItem($this->Q, 0, $this->memberK, ['title' => 'Q post'] + $at);
        $this->wItem = $this->planItem($this->Q, $this->W, $this->memberK, ['title' => 'W post'] + $at);
        $this->privateItem = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Y secret', 'is_private' => 1] + $at);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->amtgardEnabledHere) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
            }
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    public function testKingdomRollupShowsParkItemsReadOnly(): void
    {
        $cal = $this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => true]);
        $this->assertSame(0, $cal['Status'], (string) $cal['Error']);
        $this->assertContains($this->parkItem, array_column($cal['Rollup'], 'ItemId'));
        $this->assertSame([$this->kingdomItem], array_column($cal['Items'], 'ItemId'));
        $chip = $this->chip($cal['Rollup'], $this->parkItem);
        $this->assertSame('p' . $this->Y, $chip['Token']);
        $this->assertStringContainsString('rolY', $chip['ScopeName']);

        $g = $this->itemAs($this->memberK)->get($this->parkItem);
        $this->assertSame(0, $g['Status']);
        $this->assertSame('read', $g['Access']);
        $this->assertSame('', $g['Item']['Notes']);                                      // notes stay with the team
        $this->assertFalse($g['CanDelete']);
        $this->assertSame(3, $this->itemAs($this->memberK)->update($this->parkItem, ['Title' => 'x'], 1)['Status']);
        $this->assertSame(3, $this->itemAs($this->memberK)->delete($this->parkItem)['Status']);
        $this->assertSame('Y post', $this->itemTitle($this->parkItem));

        $this->assertSame('edit', $this->itemAs($this->kOfficer)->get($this->parkItem)['Access']);   // climbing authority stands (Ruling R28)
        $this->assertSame('edit', $this->itemAs($this->memberY)->get($this->parkItem)['Access']);
        $this->assertSame('Y team only', $this->itemAs($this->memberY)->get($this->parkItem)['Item']['Notes']);
        $this->assertSame(3, $this->itemAs($this->outsider)->get($this->parkItem)['Status']);
        $this->assertSame(3, $this->itemAs($this->memberZ)->get($this->parkItem)['Status']);    // a sibling
        $this->assertSame('read', $this->itemAs($this->memberK)->accessFor($this->parkItem, $this->memberK));
    }

    public function testKingdomRollupReachesPrincipalitiesAndTheirParks(): void
    {
        $cal = $this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => true]);
        $ids = array_column($cal['Rollup'], 'ItemId');
        foreach ([$this->parkItem, $this->zItem, $this->pItem, $this->xItem] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->assertSame('k' . $this->P, $this->chip($cal['Rollup'], $this->pItem)['Token']);
        $this->assertSame('p' . $this->X, $this->chip($cal['Rollup'], $this->xItem)['Token']);
        $this->assertSame('read', $this->itemAs($this->memberK)->get($this->xItem)['Access']);

        $none = $this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31');
        $this->assertSame([], $none['Rollup']);                                          // roll-up is opt-in
        $this->assertSame([], $this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => 'none'])['Rollup']);
        $this->assertSame($ids, array_column($this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => 'children'])['Rollup'], 'ItemId'));
    }

    public function testParksIgnoreRollupAndSiblingsNeverSeeEachOther(): void
    {
        $cal = $this->itemAs($this->memberY)->calendar($this->K, $this->Y, '2026-12-01', '2026-12-31', ['rollup' => true]);
        $this->assertSame(0, $cal['Status']);
        $this->assertSame([], $cal['Rollup']);
        $this->assertNotContains($this->zItem, array_column($cal['Items'], 'ItemId'));

        $z = $this->itemAs($this->memberZ)->calendar($this->K, $this->Z, '2026-12-01', '2026-12-31', ['rollup' => 'all']);
        $this->assertSame([], $z['Rollup']);
        $this->assertSame([$this->zItem], array_column($z['Items'], 'ItemId'));
        $this->assertSame(3, $this->itemAs($this->memberZ)->get($this->parkItem)['Status']);
        $this->assertSame('', $this->itemAs($this->memberZ)->accessFor($this->parkItem, $this->memberZ));

        // A principality rolls up its own parks only, never its parent's.
        $pm = $this->player('rolPMem', $this->X, $this->P);
        $this->impMember($this->P, 0, $pm);
        $p = $this->itemAs($pm)->calendar($this->P, 0, '2026-12-01', '2026-12-31', ['rollup' => true]);
        $this->assertSame([$this->xItem], array_column($p['Rollup'], 'ItemId'));
        $this->assertSame(3, $this->itemAs($pm)->get($this->parkItem)['Status']);
        $this->assertSame(3, $this->itemAs($pm)->get($this->kingdomItem)['Status']);       // a parent's item is not rolled down
    }

    public function testADisabledChildIsExcluded(): void
    {
        $cal = $this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => true]);
        $ids = array_column($cal['Rollup'], 'ItemId');
        $this->assertNotContains($this->qItem, $ids);
        $this->assertNotContains($this->wItem, $ids);
        $this->assertSame(3, $this->itemAs($this->memberK)->get($this->wItem)['Status']);
        $this->assertSame(3, $this->itemAs($this->memberK)->get($this->qItem)['Status']);

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->P);
        $ids = array_column($this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => true])['Rollup'], 'ItemId');
        $this->assertNotContains($this->pItem, $ids);
        $this->assertNotContains($this->xItem, $ids);
        $this->assertContains($this->parkItem, $ids);
    }

    public function testAPrivateItemIsAReducedChipAndNeverReadThroughTheRollup(): void
    {
        $chipFor = function (int $uid): array {
            $cal = $this->itemAs($uid)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => true]);
            $this->assertSame(0, $cal['Status'], (string) $cal['Error']);
            foreach ($cal['Rollup'] as $c) {
                if (($c['ItemId'] ?? 0) === $this->privateItem) {
                    return $c;
                }
            }
            $reduced = array_values(array_filter($cal['Rollup'], static fn (array $c): bool => !isset($c['ItemId'])));
            $this->assertCount(1, $reduced);
            return $reduced[0];
        };
        $this->assertSame(['Private' => true, 'Date' => '2026-12-10', 'Token' => 'p' . $this->Y, 'ScopeName' => $this->chip(
            $this->itemAs($this->memberK)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => true])['Rollup'],
            $this->parkItem
        )['ScopeName']], $chipFor($this->memberK));
        $this->assertArrayNotHasKey('ItemId', $chipFor($this->kOfficer));                // climbed authority is not the exact team
        $this->assertSame('Y secret', $chipFor($this->admin)['Title']);

        $this->assertSame(3, $this->itemAs($this->memberK)->get($this->privateItem)['Status']);
        $this->assertSame(3, $this->itemAs($this->kOfficer)->get($this->privateItem)['Status']);
        $this->assertSame('edit', $this->itemAs($this->memberY)->get($this->privateItem)['Access']);
    }

    public function testAmtgardRollsUpKingdomsAndWithAllTheirParks(): void
    {
        if ($this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0')->fetchColumn() == 0) {
            $this->impEnable(0);
            $this->amtgardEnabledHere = true;
        }
        $children = $this->itemAs($this->admin)->calendar(0, 0, '2026-12-01', '2026-12-31', ['rollup' => true]);
        $this->assertSame(0, $children['Status'], (string) $children['Error']);
        $ids = array_column($children['Rollup'], 'ItemId');
        $this->assertContains($this->kingdomItem, $ids);
        $this->assertContains($this->pItem, $ids);
        $this->assertNotContains($this->parkItem, $ids);
        $this->assertNotContains($this->qItem, $ids);

        $all = array_column($this->itemAs($this->admin)->calendar(0, 0, '2026-12-01', '2026-12-31', ['rollup' => 'all'])['Rollup'], 'ItemId');
        $this->assertContains($this->parkItem, $all);
        $this->assertContains($this->xItem, $all);
        $this->assertNotContains($this->wItem, $all);
    }

    // -----------------------------------------------------------------------
    // Private items (PL-S2)
    // -----------------------------------------------------------------------

    public function testAPrivateItemIsAGreyChipToAClimbingOfficer(): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET caption = 'The secret caption' WHERE imp_plan_item_id = " . $this->privateItem);

        // The kingdom officer's roll-up: the reduced chip, nothing of the item.
        $cal = $this->itemAs($this->kOfficer)->calendar($this->K, 0, '2026-12-01', '2026-12-31', ['rollup' => true]);
        $reduced = array_values(array_filter($cal['Rollup'], static fn (array $c): bool => !isset($c['ItemId'])));
        $this->assertCount(1, $reduced);
        $this->assertSame(['Date', 'Private', 'ScopeName', 'Token'], $this->sortedKeys($reduced[0]));
        $this->assertTrue($reduced[0]['Private']);
        $this->assertStringNotContainsString('secret', strtolower(json_encode($cal)));

        // Climbing into the park's own calendar is still not the exact team.
        $own = $this->itemAs($this->kOfficer)->calendar($this->K, $this->Y, '2026-12-01', '2026-12-31');
        $this->assertContains($this->parkItem, array_column($own['Items'], 'ItemId'));
        $this->assertNotContains($this->privateItem, array_column($own['Items'], 'ItemId'));
        $this->assertCount(1, array_filter($own['Items'], static fn (array $c): bool => !isset($c['ItemId'])));
        $this->assertSame(3, $this->itemAs($this->kOfficer)->get($this->privateItem)['Status']);
        $this->assertSame('', $this->itemAs($this->kOfficer)->accessFor($this->privateItem, $this->kOfficer));

        // The exact team (the park's officer and members), the creator and ORK admins see it in full.
        foreach ([$this->yOfficer, $this->memberY, $this->memberY2, $this->admin] as $uid) {
            $cal = $this->itemAs($uid)->calendar($this->K, $this->Y, '2026-12-01', '2026-12-31');
            $this->assertSame('Y secret', $this->chip($cal['Items'], $this->privateItem)['Title'], 'uid ' . $uid);
            $g = $this->itemAs($uid)->get($this->privateItem);
            $this->assertSame('edit', $g['Access'], 'uid ' . $uid);
            $this->assertSame('The secret caption', $g['Item']['Caption']);
        }

        // The assignee sees it in full even when they only climb.
        $gift = $this->planItem($this->K, $this->Y, $this->memberY, [
            'title' => 'Y gift', 'is_private' => 1, 'assignee_id' => $this->kOfficer, 'plan_date' => '2026-12-12',
        ]);
        $cal = $this->itemAs($this->kOfficer)->calendar($this->K, $this->Y, '2026-12-01', '2026-12-31');
        $this->assertSame('Y gift', $this->chip($cal['Items'], $gift)['Title']);
        $this->assertSame('edit', $this->itemAs($this->kOfficer)->get($gift)['Access']);
        // Anyone else at the parent sees only the grey chip for it too.
        $this->assertSame(3, $this->itemAs($this->memberK)->get($gift)['Status']);
    }

    // -----------------------------------------------------------------------
    // Hand-over (PL-S12)
    // -----------------------------------------------------------------------

    public function testReassignAllDryRunCountsAndApplyMoves(): void
    {
        $at = ['plan_date' => '2026-12-15', 'assignee_id' => $this->memberY];
        $a1 = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Hand 1'] + $at);
        $a2 = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Hand 2', 'type' => 'print', 'status' => 'todo'] + $at);
        $a3 = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Hand posted', 'status' => 'posted'] + $at);
        $a4 = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Hand private', 'is_private' => 1] + $at);
        $other = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Not theirs', 'plan_date' => '2026-12-15', 'assignee_id' => $this->memberY2]);
        $z = $this->planItem($this->K, $this->Z, $this->memberZ, ['title' => 'Z item', 'plan_date' => '2026-12-15', 'assignee_id' => $this->memberY]);

        $this->assertSame(3, $this->itemAs($this->memberY)->reassignAll($this->K, $this->Y, $this->memberY, $this->memberY2)['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->reassignAll($this->K, $this->Y, $this->memberY, $this->memberY2)['Status']);

        $dry = $this->itemAs($this->yOfficer)->reassignAll($this->K, $this->Y, $this->memberY, $this->memberY2);
        $this->assertSame(0, $dry['Status'], (string) ($dry['Error'] ?? ''));
        $this->assertSame(3, $dry['Count']);
        $this->assertTrue($dry['DryRun']);
        $this->assertSame($this->memberY, $this->assigneeOf($a1));                          // a dry run moves nothing
        // A climbing officer can't hand over a private item they can't open.
        $this->assertSame(2, $this->itemAs($this->kOfficer)->reassignAll($this->K, $this->Y, $this->memberY, $this->memberY2)['Count']);

        $bad = $this->itemAs($this->yOfficer)->reassignAll($this->K, $this->Y, $this->memberY, $this->outsider, false);
        $this->assertSame(1, $bad['Status']);
        $this->assertStringContainsString("doesn't have Marketing access", $bad['Error']);
        $this->assertSame(1, $this->itemAs($this->yOfficer)->reassignAll($this->K, $this->Y, $this->memberY, $this->memberY, false)['Status']);
        $this->assertSame(1, $this->itemAs($this->yOfficer)->reassignAll($this->K, $this->Y, 0, $this->memberY2, false)['Status']);

        $v1 = $this->versionOf($a1);
        $apply = $this->itemAs($this->yOfficer)->reassignAll($this->K, $this->Y, $this->memberY, $this->memberY2, false);
        $this->assertSame(0, $apply['Status'], (string) ($apply['Error'] ?? ''));
        $this->assertSame([3, false], [$apply['Count'], $apply['DryRun']]);
        foreach ([$a1, $a2, $a4] as $id) {
            $this->assertSame($this->memberY2, $this->assigneeOf($id));
            $this->assertSame(1, $this->logCount($id, 'assign'));
        }
        $this->assertSame($v1 + 1, $this->versionOf($a1));
        $this->assertSame($this->memberY, $this->assigneeOf($a3));                          // closed work keeps its person
        $this->assertSame($this->memberY, $this->assigneeOf($z));                           // other groups untouched
        $this->assertSame($this->memberY2, $this->assigneeOf($other));

        $notes = $this->notesFor($this->memberY2);
        $this->assertCount(1, $notes);                                                      // one notice, not one per item
        $this->assertStringStartsWith("You're down for 3 items in ", $notes[0]['message']);
        $this->assertStringContainsString('ImpPlan/index/p' . $this->Y . '&view=list&mine=1', $notes[0]['link']);

        // Nobody: the items wait for an owner; no notice for nobody.
        $none = $this->itemAs($this->yOfficer)->reassignAll($this->K, $this->Y, $this->memberY2, 0, false);
        $this->assertSame(4, $none['Count']);                                               // $other was already theirs
        $this->assertSame(0, $this->assigneeOf($a1));
        $this->assertSame(0, $this->assigneeOf($other));
        $this->assertCount(1, $this->notesFor($this->memberY2));
    }

    // -----------------------------------------------------------------------
    // My items across groups (PL-S5)
    // -----------------------------------------------------------------------

    public function testMineGroupsAcrossScopes(): void
    {
        $me = $this->kOfficer;
        $m1 = $this->planItem($this->K, 0, $this->memberK, ['title' => 'Mine at K', 'plan_date' => '2026-12-09', 'assignee_id' => $me]);
        $m2 = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Mine at Y', 'plan_date' => '2026-12-14', 'assignee_id' => $me, 'status' => 'ready']);
        $m3 = $this->planItem($this->K, $this->Y, $this->memberY, [
            'title' => 'Posted lately', 'plan_date' => '2026-12-05', 'assignee_id' => $me, 'status' => 'posted', 'closed_at' => '2026-12-06 12:00:00',
        ]);
        $old = $this->planItem($this->K, $this->Y, $this->memberY, [
            'title' => 'Long done', 'plan_date' => '2026-11-27', 'assignee_id' => $me, 'status' => 'posted', 'closed_at' => '2026-11-28 12:00:00',
        ]);
        $off = $this->planItem($this->Q, $this->W, $this->memberK, ['title' => 'IMP off', 'plan_date' => '2026-12-10', 'assignee_id' => $me]);
        $notMine = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Theirs', 'plan_date' => '2026-12-10', 'assignee_id' => $this->memberY]);
        $priv = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Private but mine', 'plan_date' => '2026-12-16', 'assignee_id' => $me, 'is_private' => 1]);

        $r = $this->itemAs($me)->mine('2026-12-08 12:00:00');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame(['k' . $this->K, 'p' . $this->Y], array_column($r['Groups'], 'Token'));
        $this->assertStringContainsString('rolK', $r['Groups'][0]['ScopeName']);
        $this->assertSame([$m1], array_column($r['Groups'][0]['Items'], 'ItemId'));
        $this->assertSame([$m3, $m2, $priv], array_column($r['Groups'][1]['Items'], 'ItemId'));
        $this->assertSame('Private but mine', $r['Groups'][1]['Items'][2]['Title']);       // the assignee sees it
        $this->assertTrue($r['Groups'][1]['Items'][1]['Mine']);
        $all = array_merge(...array_map(static fn (array $g): array => array_column($g['Items'], 'ItemId'), $r['Groups']));
        foreach ([$old, $off, $notMine] as $id) {
            $this->assertNotContains($id, $all);
        }

        // Losing the role at a scope drops its group.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ' . $me);
        $this->assertSame([], $this->itemAs($me)->mine('2026-12-08 12:00:00')['Groups']);
        $this->assertSame([], $this->itemAs($this->outsider)->mine('2026-12-08 12:00:00')['Groups']);
        $this->assertSame(3, $this->itemAs(0)->mine()['Status']);
    }

    // -----------------------------------------------------------------------
    // Item history (PL-S14)
    // -----------------------------------------------------------------------

    public function testHistoryIsRefusedForAReader(): void
    {
        $y = $this->itemAs($this->memberY);
        $this->assertSame(0, $y->move($this->parkItem, '2026-12-11')['Status']);
        $this->assertSame(0, $y->assign($this->parkItem, $this->memberY2)['Status']);

        $h = $y->history($this->parkItem);
        $this->assertSame(0, $h['Status'], (string) ($h['Error'] ?? ''));
        $this->assertSame(['assign', 'move'], array_column($h['Entries'], 'Action'));         // newest first
        $e = $h['Entries'][0];
        $this->assertSame($this->memberY, $e['ActorId']);
        $this->assertStringContainsString('rolYMem', $e['ActorPersona']);
        $this->assertSame($this->memberY2, (int) $e['Detail']['to']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $e['At']);
        $this->assertSame(0, $this->itemAs($this->kOfficer)->history($this->parkItem)['Status']); // climbing authority edits

        $this->assertSame('read', $this->itemAs($this->memberK)->get($this->parkItem)['Access']);
        $this->assertSame(3, $this->itemAs($this->memberK)->history($this->parkItem)['Status']); // a roll-up reader
        $this->assertSame(3, $this->itemAs($this->outsider)->history($this->parkItem)['Status']);
        $this->assertSame(3, $this->itemAs($this->kOfficer)->history($this->privateItem)['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->history(0)['Status']);
    }

    // -----------------------------------------------------------------------
    // Ask parks to share (PL-S1)
    // -----------------------------------------------------------------------

    public function testAdoptCopiesCaptionEventAndImagesAndSkipsAnImageWhosePhotoThePartCannotUse(): void
    {
        [, $detail] = $this->planEvent($this->K, 0, 'Kingdom Coronation', '2026-12-20', '2026-12-20');
        $ask = $this->planItem($this->K, 0, $this->memberK, [
            'title' => 'Share our Coronation post', 'caption' => 'Come to Coronation!', 'notes' => 'kingdom eyes only',
            'ask_share' => 1, 'ask_share_note' => 'Please share this week', 'plan_date' => '2026-12-12',
            'has_time' => 1, 'plan_time' => '19:30:00', 'tz' => 'America/Chicago',
            'event_id' => (int) $this->pdo->query('SELECT event_id FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ' . $detail)->fetchColumn(),
            'event_calendardetail_id' => $detail, 'anchor_date' => '2026-12-20', 'anchor_offset_days' => -8, 'anchor_name' => 'Kingdom Coronation',
        ]);
        // One image from a kingdom photo (usable at Y), one that also names a photo placed at park Z (not usable at Y).
        $kPhoto = $this->planPhoto($this->K, 0, $this->memberK, true);
        $zPhoto = $this->planPhoto($this->K, $this->Z, $this->memberZ, false);
        $assets = new ImpPlanAsset();
        $assets->setActor($this->memberK);
        $good = $assets->attachFile($ask, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_square', 'PhotoIds' => [$kPhoto]]);
        $this->assertSame(0, $good['Status'], (string) $good['Error']);
        $bad = $assets->attachFile($ask, $this->planJpeg(), 'image/jpeg', ['Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'story']);
        $this->assertSame(0, $bad['Status'], (string) $bad['Error']);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES (?, ?)')
            ->execute([$bad['AssetId'], $zPhoto]);

        // The park sees the ask, and opens it as a suggestion.
        $asks = $this->itemAs($this->memberY)->asks($this->K, $this->Y, '2026-12-01', '2026-12-31');
        $this->assertSame(0, $asks['Status'], (string) $asks['Error']);
        $this->assertSame([$ask], array_column($asks['Asks'], 'SourceItemId'));
        $a = $asks['Asks'][0];
        $this->assertSame(['k' . $this->K, 'Share our Coronation post', '2026-12-12', 'Please share this week', true], [$a['FromToken'], $a['Title'], $a['Date'], $a['Note'], $a['HasImage']]);
        $this->assertStringContainsString('rolK', $a['FromName']);
        $g = $this->itemAs($this->memberY)->get($ask);
        $this->assertSame(0, $g['Status'], (string) $g['Error']);
        $this->assertSame('suggestion', $g['Access']);
        $this->assertSame('', $g['Item']['Notes']);
        $this->assertFalse($g['CanDelete']);
        $this->assertSame('suggestion', $this->itemAs($this->memberY)->accessFor($ask, $this->memberY));
        $this->assertSame(3, $this->itemAs($this->memberY)->history($ask)['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->get($ask)['Status']);
        $this->assertTrue((new ImpPlanAsset())->canServe($this->memberY, $good['AssetId']));    // the park can preview the image

        // Adopt.
        $r = $this->itemAs($this->memberY)->adopt($ask, $this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['SkippedAssets']);
        $row = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ' . (int) $r['ItemId'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(
            [$this->K, $this->Y, $ask, 'draft', 'Share our Coronation post', "Come to Coronation!\nPhoto: Plan Lens 1", '', '2026-12-12', 1, '19:30:00', 'America/Chicago', $detail, $this->memberY, 0, $this->memberY],
            [(int) $row['kingdom_id'], (int) $row['park_id'], (int) $row['source_item_id'], $row['status'], $row['title'], $row['caption'], $row['notes'],
             $row['plan_date'], (int) $row['has_time'], $row['plan_time'], $row['tz'], (int) $row['event_calendardetail_id'], (int) $row['assignee_id'], (int) $row['ask_share'], (int) $row['created_by']]
        );
        $copies = $this->pdo->query('SELECT imp_plan_asset_id, origin, size_key, file_key FROM ' . DB_PREFIX . 'imp_plan_asset WHERE imp_plan_item_id = ' . (int) $r['ItemId'])->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $copies);
        $this->assertSame(['cascade', 'ig_square'], [$copies[0]['origin'], $copies[0]['size_key']]);
        $this->assertNotSame('', $copies[0]['file_key']);
        $this->assertSame([$kPhoto], array_map('intval', $this->pdo->query('SELECT imp_photo_id FROM ' . DB_PREFIX . 'imp_plan_asset_photo WHERE imp_plan_asset_id = ' . (int) $copies[0]['imp_plan_asset_id'])->fetchAll(PDO::FETCH_COLUMN)));
        $this->assertSame(1, $this->logCount((int) $r['ItemId'], 'adopt'));
        $own = $this->itemAs($this->memberY)->get((int) $r['ItemId']);
        $this->assertSame('edit', $own['Access']);
        $this->assertSame($ask, $own['Item']['SourceItemId']);
        $this->assertStringContainsString('rolK', $own['Item']['SourceName']);
        $this->assertStringContainsString('Photo: Plan Lens', $own['Item']['Caption']);          // the credit follows the copied image

        // Adopted: no longer an ask for Y, and not twice.
        $this->assertSame([], $this->itemAs($this->memberY)->asks($this->K, $this->Y, '2026-12-01', '2026-12-31')['Asks']);
        $this->assertSame(1, $this->itemAs($this->memberY)->adopt($ask, $this->K, $this->Y)['Status']);
        $this->assertSame([$ask], array_column($this->itemAs($this->memberZ)->asks($this->K, $this->Z, '2026-12-01', '2026-12-31')['Asks'], 'SourceItemId'));

        // ShareStats counts the park once its copy is posted.
        $s = $this->itemAs($this->memberK)->get($ask)['Item']['ShareStats'];
        $this->assertSame(0, $s['Shared']);
        $this->assertSame(3, $s['Of']);                                                     // parks Y and Z, principality P (Q has IMP off)
        $this->assertCount(3, $s['Missing']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'posted' WHERE imp_plan_item_id = " . (int) $r['ItemId']);
        $s = $this->itemAs($this->memberK)->get($ask)['Item']['ShareStats'];
        $this->assertSame([1, 3], [$s['Shared'], $s['Of']]);
        $this->assertCount(2, $s['Missing']);
        foreach ($s['Missing'] as $name) {
            $this->assertStringNotContainsString('rolY', $name);
        }
        $this->assertNull($this->itemAs($this->memberY)->get($ask)['Item']['ShareStats']);      // a suggestion reader sees no stats
        $this->assertNull($this->itemAs($this->memberK)->get($this->kingdomItem)['Item']['ShareStats']);   // not an ask

        // A principality's park sees its grandparent's ask too.
        $memberX = $this->player('rolXMem', $this->X, $this->P);
        $this->impMember($this->P, $this->X, $memberX);
        $this->assertSame([$ask], array_column($this->itemAs($memberX)->asks($this->P, $this->X, '2026-12-01', '2026-12-31')['Asks'], 'SourceItemId'));
    }

    public function testDismissAskHidesItForThatParkOnly(): void
    {
        $ask = $this->planItem($this->K, 0, $this->memberK, ['title' => 'Kingdom ask', 'ask_share' => 1, 'plan_date' => '2026-12-14']);
        $this->planItem($this->K, 0, $this->memberK, ['title' => 'Private ask', 'ask_share' => 1, 'is_private' => 1, 'plan_date' => '2026-12-14']);
        $this->planItem($this->K, 0, $this->memberK, ['title' => 'Called off', 'ask_share' => 1, 'status' => 'skipped', 'plan_date' => '2026-12-14']);
        $this->planItem($this->K, 0, $this->memberK, ['title' => 'Out of range', 'ask_share' => 1, 'plan_date' => '2027-02-14']);
        $range = ['2026-12-01', '2026-12-31'];
        $this->assertSame([$ask], array_column($this->itemAs($this->memberY)->asks($this->K, $this->Y, ...$range)['Asks'], 'SourceItemId'));
        $this->assertSame([], $this->itemAs($this->memberK)->asks($this->K, 0, ...$range)['Asks']);      // never your own scope's
        $this->assertSame(3, $this->itemAs($this->outsider)->asks($this->K, $this->Y, ...$range)['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->dismissAsk($ask, $this->K, $this->Y)['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->dismissAsk($this->kingdomItem, $this->K, $this->Y)['Status']);   // not an ask
        $this->assertSame(1, $this->itemAs($this->memberY)->dismissAsk($this->parkItem, $this->K, $this->Y)['Status']);      // own scope's item

        $d = $this->itemAs($this->memberY)->dismissAsk($ask, $this->K, $this->Y);
        $this->assertSame(0, $d['Status'], (string) $d['Error']);
        $this->assertSame(0, $this->itemAs($this->memberY)->dismissAsk($ask, $this->K, $this->Y)['Status']);  // again is harmless
        $this->assertSame([], $this->itemAs($this->memberY)->asks($this->K, $this->Y, ...$range)['Asks']);
        $this->assertSame([$ask], array_column($this->itemAs($this->memberZ)->asks($this->K, $this->Z, ...$range)['Asks'], 'SourceItemId'));
        $this->assertSame([], $this->itemAs($this->yOfficer)->asks($this->K, $this->Y, ...$range)['Asks']);   // dismissed for the whole park

        // A private item is never a suggestion, and cannot be adopted.
        $priv = $this->planItem($this->K, 0, $this->memberK, ['title' => 'Private ask 2', 'ask_share' => 1, 'is_private' => 1, 'plan_date' => '2026-12-15']);
        $this->assertSame(3, $this->itemAs($this->memberY)->get($priv)['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->adopt($priv, $this->K, $this->Y)['Status']);
        // Deleting the ask clears its dismissals.
        $this->assertSame(0, $this->itemAs($this->memberK)->delete($ask)['Status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_dismissal WHERE source_item_id = ' . $ask)->fetchColumn());
    }

    public function testTwoPeopleAdoptingAtOnceMakeOneCopy(): void
    {
        $ask = $this->planItem($this->K, 0, $this->memberK, ['title' => 'Race ask', 'ask_share' => 1, 'plan_date' => '2026-12-15']);
        $px = DB_PREFIX;
        // The other person: holds the ask while adding their copy, and commits half a second later.
        $code = '$db = new PDO($argv[1], $argv[2], $argv[3], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
            . '$db->beginTransaction();'
            . "\$db->query('SELECT 1 FROM {$px}imp_plan_item WHERE imp_plan_item_id = {$ask} FOR UPDATE')->fetchAll();"
            . "\$db->exec(\"INSERT INTO {$px}imp_plan_item (kingdom_id, park_id, type, title, status, plan_date, due_utc, overdue_utc, caption, notes, details,"
            . " source_item_id, created_by, created_at, updated_by, updated_at) VALUES ({$this->K}, {$this->Y}, 'social', 'Race ask', 'draft', '2026-12-15',"
            . " '2026-12-15', '2026-12-15', '', '', '{}', {$ask}, 0, NOW(), 0, NOW())\");"
            . 'echo "held\n"; usleep(500000); $db->commit();';
        $proc = proc_open(
            [PHP_BINARY, '-r', $code, '--', 'mysql:host=' . DB_HOSTNAME . ';port=' . DB_PORT . ';dbname=' . DB_DATABASE, DB_USERNAME, DB_PASSWORD],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertSame("held\n", fgets($pipes[1]));
        $r = $this->itemAs($this->memberY)->adopt($ask, $this->K, $this->Y);
        proc_close($proc);
        $this->assertSame([1, 'This is already on your plan.'], [$r['Status'], $r['Error']]);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM {$px}imp_plan_item WHERE source_item_id = {$ask}")->fetchColumn());
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function itemAs(int $uid): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        return $i;
    }

    private function chip(array $chips, int $itemId): array
    {
        foreach ($chips as $c) {
            if (($c['ItemId'] ?? 0) === $itemId) {
                return $c;
            }
        }
        $this->fail('No chip for item ' . $itemId);
    }

    private function itemTitle(int $itemId): string
    {
        return (string) $this->pdo->query('SELECT title FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ' . $itemId)->fetchColumn();
    }

    /** @return list<string> */
    private function sortedKeys(array $a): array
    {
        $keys = array_keys($a);
        sort($keys);
        return $keys;
    }

    private function assigneeOf(int $itemId): int
    {
        return (int) $this->pdo->query('SELECT assignee_id FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ' . $itemId)->fetchColumn();
    }

    private function versionOf(int $itemId): int
    {
        return (int) $this->pdo->query('SELECT version FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ' . $itemId)->fetchColumn();
    }

    private function logCount(int $itemId, string $action): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = ? AND action = ?");
        $st->execute([$itemId, $action]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array{message:string, link:string}> */
    private function notesFor(int $uid): array
    {
        $st = $this->pdo->prepare('SELECT message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = ? AND type = 'imp_plan' ORDER BY notification_id");
        $st->execute([$uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
