<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Phase 2, Task 3: BattleGame::visibleWhere() (SQL) and BattleGame::canView() (PHP) must agree
 * for every viewer and row. The SQL is run against real rows; the PHP side reads the same rows.
 */
final class BattleGameVisibilityAgreementTest extends TestCase
{
    use BattleGameFixture;

    private const SLUG = 'abcdefghij012345';

    /** @var array<string, int> */
    private array $o;
    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $this->o = $this->shareOrg();
        $o = $this->o;
        $mk = function (int $owner, string $vis, int $park, int $kingdom, string $status = 'active', ?string $slug = null): void {
            $this->ids[] = $this->game($owner, [], [
                'visibility' => $vis, 'scope_park_id' => $park, 'scope_kingdom_id' => $kingdom, 'status' => $status, 'share_slug' => $slug,
            ]);
        };
        $mk($o['owner'], 'private', 0, 0);
        $mk($o['owner'], 'park', $o['A'], $o['K']);
        $mk($o['pMember'], 'park', $o['B'], $o['P']);
        $mk($o['owner'], 'park', $o['A'], $o['K'], 'deleted');
        $mk($o['owner'], 'park', $o['A'], $o['K'], 'removed');
        $mk($o['owner'], 'kingdom', 0, $o['K']);
        $mk($o['pMember'], 'kingdom', 0, $o['P']);
        $mk($o['aMate'], 'kingdom', $o['A'], $o['K']);
        $mk($o['owner'], 'kingdom', 0, $o['K'], 'deleted');
        $mk($o['owner'], 'public', 0, 0);
        $mk($o['kMate'], 'public', $o['A2'], $o['K'], 'removed');
        $mk($o['owner'], 'public', 0, 0, 'deleted');
        $mk($o['owner'], 'private', 0, 0, 'active', self::SLUG);
        $mk($o['owner'], 'park', $o['A'], $o['K'], 'active', 'zyxwvutsrq543210');
        $mk($o['outsider'], 'private', 0, 0, 'deleted', 'qqqqwwwweeeerrrr');
        // Phase 11: games kept by a park / kingdom, authored by the plain `owner` (who does not manage them).
        $this->ids[] = $this->orgGame('park', $o['A'], $o['owner'], [], ['visibility' => 'private']);
        $this->ids[] = $this->orgGame('park', $o['A'], $o['owner'], [], ['visibility' => 'park', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $this->ids[] = $this->orgGame('kingdom', $o['K'], $o['owner'], [], ['visibility' => 'kingdom', 'scope_kingdom_id' => $o['K']]);
        $this->ids[] = $this->orgGame('kingdom', $o['K'], $o['owner'], [], ['visibility' => 'private']);
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    /** @return array<string, array> label => viewer */
    private function viewers(): array
    {
        $bg  = new BattleGame();
        $out = ['signed out' => $bg->viewer(0)];
        foreach (['owner', 'aMate', 'kMate', 'pMember', 'outsider', 'parkOfficer', 'kingOfficer', 'admin', 'homeless'] as $who) {
            $out[$who] = $bg->viewer($this->o[$who]);
        }
        foreach ([self::SLUG, 'zyxwvutsrq543210', 'qqqqwwwweeeerrrr', 'ffffffffffffffff'] as $slug) {
            foreach (['signed out' => 0, 'outsider' => $this->o['outsider'], 'owner' => $this->o['owner'], 'admin' => $this->o['admin']] as $label => $uid) {
                $out[$label . ' + ' . $slug] = $bg->viewer($uid, $slug);
            }
        }
        return $out;
    }

    private function sqlIds(array $viewer, bool $includeInactive): array
    {
        $bg  = new BattleGame();
        $in  = implode(',', $this->ids);
        $sql = 'SELECT g.battlegame_id FROM ork_battlegame g WHERE g.battlegame_id IN (' . $in . ') AND ' . $bg->visibleWhere($viewer, 'g', $includeInactive);
        $ids = array_map('intval', $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
        sort($ids);
        return $ids;
    }

    private function phpIds(array $viewer, bool $activeOnly): array
    {
        $bg  = new BattleGame();
        $ids = [];
        foreach ($this->ids as $id) {
            $row = $bg->getRow($id);
            if ($activeOnly && $row['status'] !== 'active') {
                continue;
            }
            if (BattleGame::canView($row, $viewer)) {
                $ids[] = $id;
            }
        }
        sort($ids);
        return $ids;
    }

    public function testSqlAndPhpAgreeIncludingInactive(): void
    {
        $seenNonEmpty = 0;
        foreach ($this->viewers() as $label => $viewer) {
            $this->assertSame($this->phpIds($viewer, false), $this->sqlIds($viewer, true), 'includeInactive: ' . $label);
            $seenNonEmpty += count($this->sqlIds($viewer, true)) > 0 ? 1 : 0;
        }
        $this->assertGreaterThan(5, $seenNonEmpty, 'the fixture must make some rows visible');
    }

    public function testSqlAndPhpAgreeForActiveRowsOnly(): void
    {
        foreach ($this->viewers() as $label => $viewer) {
            $this->assertSame($this->phpIds($viewer, true), $this->sqlIds($viewer, false), 'active only: ' . $label);
        }
    }

    public function testTheFixtureDistinguishesViewers(): void
    {
        $v = $this->viewers();
        $sets = [];
        foreach (['signed out', 'owner', 'aMate', 'kMate', 'pMember', 'parkOfficer', 'kingOfficer'] as $who) {
            $sets[$who] = $this->sqlIds($v[$who], false);
        }
        $this->assertCount(count($sets), array_unique(array_map('json_encode', $sets)), 'every role sees a different set, so agreement is a real check');
    }

    public function testInactiveRowsNeverShowInLibraryMode(): void
    {
        foreach ($this->viewers() as $label => $viewer) {
            $rows = $this->sqlIds($viewer, false);
            foreach ($rows as $id) {
                $this->assertSame('active', $this->gameRow($id)['status'], $label);
            }
        }
    }

    public function testAdminSeesInactiveOnlyWhenAsked(): void
    {
        $admin = $this->viewers()['admin'];
        $this->assertGreaterThan(count($this->sqlIds($admin, false)), count($this->sqlIds($admin, true)));
        $plain = $this->viewers()['outsider'];
        $this->assertSame($this->sqlIds($plain, false), array_values(array_intersect($this->sqlIds($plain, true), $this->sqlIds($plain, false))));
    }

    public function testEmptyListsProduceValidSql(): void
    {
        // A viewer with no park, no kingdom and no officer roles: every IN() list is empty.
        $v = BattleGame::emptyViewer();
        $v['uid'] = $this->o['homeless'];
        $this->assertSame($this->phpIds($v, true), $this->sqlIds($v, false));
    }

    public function testAliasGuard(): void
    {
        $bg = new BattleGame();
        $v  = BattleGame::emptyViewer();
        foreach (['g; DROP', '', '1g', 'g g', "g'", 'Gg', str_repeat('a', 17)] as $bad) {
            try {
                $bg->visibleWhere($v, $bad);
                $this->fail('alias accepted: ' . $bad);
            } catch (InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertIsString($bg->visibleWhere($v, 'bg_1'));
    }

    public function testCustomOwnerSql(): void
    {
        $bg = new BattleGame();
        $v  = BattleGame::emptyViewer();
        $v['uid'] = 5;
        $this->assertStringContainsString('g.field_owner = 5', $bg->visibleWhere($v, 'g', false, 'g.field_owner = 5'));
        $this->assertStringContainsString('g.owner_mundane_id = 5', $bg->visibleWhere($v));
    }

    public function testSignedOutSqlHasNoOwnerBranch(): void
    {
        $sql = (new BattleGame())->visibleWhere(BattleGame::emptyViewer());
        $this->assertStringNotContainsString('owner_mundane_id', $sql);
        $this->assertStringContainsString("visibility = 'public'", $sql);
    }
}
