<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner's read-only roll-up of child scopes (spec PL-M12, Ruling R28;
 * planner-design §5.3 calendar and get access levels, §12.2 roll-up cases).
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z; principality P (parent K,
 * IMP on) with park X; principality Q (parent K, IMP off) with park W. A K
 * officer, a member at K, members at Y and Z, an ORK admin, a member at
 * Amtgard and an outsider.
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
        $this->member($this->K, 0, $this->memberK);
        $this->memberY = $this->player('rolYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->memberZ = $this->player('rolZMem', $this->Z, $this->K);
        $this->member($this->K, $this->Z, $this->memberZ);
        $this->admin = $this->player('rolAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->outsider = $this->player('rolOut', $this->Z, $this->K);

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
        $this->member($this->P, 0, $pm);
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
    // Helpers
    // -----------------------------------------------------------------------

    private function itemAs(int $uid): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        return $i;
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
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
}
