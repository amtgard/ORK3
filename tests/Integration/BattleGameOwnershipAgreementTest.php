<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Phase 11, Task 3: manages() (PHP) and ownerSql() (SQL) agree, canView() and visibleWhere() agree for org-kept rows,
 * for every viewer and row, plus 300 seeded random rows. The author of an org game who is not (or no longer) an
 * officer is a stranger to it.
 */
final class BattleGameOwnershipAgreementTest extends TestCase
{
    use BattleGameFixture;

    private const SLUG = 'abcdefghij012345';

    /** @var array<string, int> */
    private array $o = [];
    /** @var list<int> */
    private array $ids = [];
    /** @var array<int, string> id => description (for failure messages) */
    private array $desc = [];

    protected function setUp(): void
    {
        $this->setUpBattleGameFixture();
        $o = &$this->o;
        $o['K']  = $this->kingdom('K');
        $o['P']  = $this->kingdom('P', $o['K']);
        $o['X']  = $this->kingdom('X');
        $o['A']  = $this->park($o['K'], 'A');
        $o['A2'] = $this->park($o['K'], 'A2');
        $o['B']  = $this->park($o['P'], 'B');
        $o['R']  = $this->park($o['K'], 'R');
        $o['XP'] = $this->park($o['X'], 'XP');
        $this->pdo->exec("UPDATE ork_park SET active = 'Retired' WHERE park_id = " . (int) $o['R']);
        $o['Au']  = $this->player('au', $o['A'], $o['K']);
        $o['Mem'] = $this->player('mem', $o['A'], $o['K']);
        $o['OA']  = $this->player('oa', $o['A'], $o['K']);
        $this->officer($o['OA'], 'park', $o['A']);
        $o['OK']  = $this->player('ok', $o['XP'], $o['X']);
        $this->officer($o['OK'], 'kingdom', $o['K']);
        $o['OP']  = $this->player('op', $o['XP'], $o['X']);
        $this->officer($o['OP'], 'kingdom', $o['P']);
        $o['OB']  = $this->player('ob', $o['XP'], $o['X']);
        $this->officer($o['OB'], 'park', $o['B']);
        $o['OX']  = $this->player('ox', $o['XP'], $o['X']);
        $this->officer($o['OX'], 'kingdom', $o['X']);
        $o['RO']  = $this->player('ro', $o['A'], $o['K'], ['suspended' => 1]);
        $this->officer($o['RO'], 'park', $o['A']);
        $o['PB']  = $this->player('pb', $o['A'], $o['K'], ['penalty_box' => 1]);
        $this->officer($o['PB'], 'park', $o['A']);
        $o['Adm'] = $this->player('adm', $o['XP'], $o['X']);
        $this->officer($o['Adm'], 'admin', 0);
        $o['AdmOA'] = $this->player('admoa', $o['A'], $o['K']);
        $this->officer($o['AdmOA'], 'admin', 0);
        $this->officer($o['AdmOA'], 'park', $o['A']);
        $o['Fx'] = $this->player('fx', $o['XP'], $o['X']);   // author of the 'legacy' rows only (never an officer)

        $homeKingdom = [$o['A'] => $o['K'], $o['A2'] => $o['K'], $o['B'] => $o['P'], $o['R'] => $o['K']];
        $statuses = ['active', 'deleted'];
        $owners = [
            ['player', $o['Au']], ['legacy', $o['Au']], ['park', $o['A']], ['park', $o['B']], ['park', $o['R']], ['kingdom', $o['K']], ['kingdom', $o['P']],
        ];
        foreach ($owners as [$type, $id]) {
            foreach (['private', 'park', 'kingdom', 'public'] as $vis) {
                if ($type === 'kingdom' && $vis === 'park') {
                    continue;
                }
                foreach ($statuses as $st) {
                    if ($st === 'deleted' && $vis !== 'private' && $vis !== 'public') {
                        continue;
                    }
                    $realType = $type === 'legacy' ? 'player' : $type;
                    [$sp, $sk] = BattleGameField::scopeFor(
                        $realType,
                        $id,
                        $realType === 'player' ? $o['A'] : 0,
                        $realType === 'park' ? $homeKingdom[$id] : ($realType === 'player' ? $o['K'] : 0),
                        $vis
                    );
                    $sqlSet = ['owner_type' => $realType, 'owner_id' => $type === 'legacy' ? 0 : $id, 'visibility' => $vis,
                               'scope_park_id' => $sp, 'scope_kingdom_id' => $sk, 'status' => $st];
                    $gid = $this->game($o['Au'], [], $sqlSet);
                    $this->ids[] = $gid;
                    $this->desc[$gid] = "$type#$id $vis $st";
                }
            }
        }
        // Linked rows (slug), one private park game and one player game; and a game whose author is not its owner.
        $gid = $this->orgGame('park', $o['A'], $o['Au'], [], ['share_slug' => self::SLUG]);
        $this->ids[] = $gid;
        $this->desc[$gid] = 'park A private + link';
        $gid = $this->orgGame('kingdom', $o['K'], $o['Fx'], [], ['share_slug' => 'zyxwvutsrq543210', 'visibility' => 'kingdom', 'scope_kingdom_id' => $o['K']]);
        $this->ids[] = $gid;
        $this->desc[$gid] = 'kingdom K kingdom + link';
        $gid = $this->game($o['Fx'], [], ['owner_id' => $o['Mem']]);   // kept by Mem, written by Fx
        $this->ids[] = $gid;
        $this->desc[$gid] = 'player Mem, authored by Fx';
        $gid = $this->orgGame('park', 0, $o['Au']);                      // an org row with no id belongs to nobody
        $this->ids[] = $gid;
        $this->desc[$gid] = 'park 0';
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFixture();
    }

    /** @return array<string, array> */
    private function viewers(): array
    {
        $bg  = new BattleGame();
        $out = ['signed out' => $bg->viewer(0)];
        foreach (['Au', 'Mem', 'OA', 'OK', 'OP', 'OB', 'OX', 'RO', 'PB', 'Adm', 'AdmOA', 'Fx'] as $who) {
            $out[$who] = $bg->viewer($this->o[$who]);
        }
        foreach ([self::SLUG, 'zyxwvutsrq543210'] as $slug) {
            foreach (['signed out' => 0, 'Mem' => $this->o['Mem'], 'Au' => $this->o['Au'], 'OA' => $this->o['OA']] as $label => $uid) {
                $out[$label . ' + ' . $slug] = $bg->viewer($uid, $slug);
            }
        }
        return $out;
    }

    private function sqlIds(string $where, array $ids): array
    {
        $in = implode(',', $ids);
        $out = array_map('intval', $this->pdo->query('SELECT g.battlegame_id FROM ork_battlegame g WHERE g.battlegame_id IN (' . $in . ') AND ' . $where)->fetchAll(PDO::FETCH_COLUMN));
        sort($out);
        return $out;
    }

    private function names(array $ids): string
    {
        return implode('; ', array_map(fn($i) => ($this->desc[$i] ?? (string) $i), $ids));
    }

    private function checkAgreement(array $ids, string $note): void
    {
        $bg = new BattleGame();
        $rows = [];
        foreach ($ids as $id) {
            $rows[$id] = $bg->getRow($id);
        }
        foreach ($this->viewers() as $label => $viewer) {
            $canView = $canViewActive = $manages = $canEdit = [];
            foreach ($rows as $id => $row) {
                if (BattleGame::canView($row, $viewer)) {
                    $canView[] = $id;
                    if ($row['status'] === 'active') {
                        $canViewActive[] = $id;
                    }
                }
                if (BattleGame::manages($row, $viewer)) {
                    $manages[] = $id;
                }
                if (BattleGame::canEdit($row, $viewer)) {
                    $canEdit[] = $id;
                }
                $this->assertSame(
                    BattleGame::manages($row, $viewer) && $row['status'] === 'active' && !$viewer['read_only'],
                    BattleGame::canEdit($row, $viewer),
                    "canEdit $note $label " . ($this->desc[$id] ?? $id)
                );
            }
            sort($canView);
            sort($canViewActive);
            sort($manages);
            $this->assertSame($canView, $this->sqlIds($bg->visibleWhere($viewer, 'g', true), $ids), "visibleWhere(includeInactive) $note $label");
            $this->assertSame($canViewActive, $this->sqlIds($bg->visibleWhere($viewer, 'g', false), $ids), "visibleWhere $note $label");
            $this->assertSame($manages, $this->sqlIds($bg->ownerSql($viewer, 'g'), $ids), "ownerSql $note $label: " . $this->names(array_diff($manages, $this->sqlIds($bg->ownerSql($viewer, 'g'), $ids))));
            $personal = [];
            foreach ($rows as $id => $row) {
                if (BattleGame::isPersonalOwner($row, $viewer)) {
                    $personal[] = $id;
                }
            }
            sort($personal);
            $this->assertSame($personal, $this->sqlIds($bg->personalOwnerSql((int) $viewer['uid'], 'g'), $ids), "personalOwnerSql $note $label");
            $org = $bg->orgOwnerSql($viewer, 'g');
            $orgExpect = array_values(array_diff($manages, $personal));
            $this->assertSame($orgExpect, $org === null ? [] : $this->sqlIds($org, $ids), "orgOwnerSql $note $label");
        }
    }

    public function testFixtureMatrixAgrees(): void
    {
        $this->checkAgreement($this->ids, 'matrix');
        $this->assertGreaterThan(30, count($this->ids));
    }

    /** The library's "ours" scope is exactly the active rows the viewer manages without being their personal owner. */
    public function testOursScopeAgreesWithTheRules(): void
    {
        $bg = new BattleGame();
        $rows = [];
        foreach ($this->ids as $id) {
            $rows[$id] = $bg->getRow($id);
        }
        foreach ($this->viewers() as $label => $viewer) {
            $expect = [];
            foreach ($rows as $id => $row) {
                if ($row['status'] === 'active' && BattleGame::manages($row, $viewer) && !BattleGame::isPersonalOwner($row, $viewer)) {
                    $expect[] = $id;
                }
            }
            sort($expect);
            $got = [];
            for ($page = 1; $page <= 5; $page++) {
                $r = $bg->search($viewer, ['scope' => 'ours', 'page' => $page, 'per_page' => 100]);
                $this->assertSame(0, $r['Status'], $label);
                foreach ($r['Rows'] as $c) {
                    $got[] = (int) $c['id'];
                }
                if (count($r['Rows']) < 100) {
                    break;
                }
            }
            $got = array_values(array_intersect($got, $this->ids));
            sort($got);
            $this->assertSame($expect, $got, "ours scope $label");
        }
    }

    public function testTheMatrixIsNotVacuous(): void
    {
        $bg = new BattleGame();
        $v = $this->viewers();
        $mine = fn(string $who) => $this->sqlIds($bg->ownerSql($v[$who], 'g'), $this->ids);
        $this->assertNotEmpty($mine('OA'));
        $this->assertNotEmpty($mine('OK'));
        $this->assertNotEmpty($mine('Au'));
        $this->assertNotSame($mine('Au'), $mine('OA'), 'the author of the org rows manages the player rows only');
        $this->assertNotSame($mine('OA'), $mine('OK'));
        $this->assertNotSame($mine('OK'), $mine('OP'));
        $this->assertSame([], $mine('PB'), 'a penalty-boxed officer manages nothing');
        $this->assertSame([], $mine('Adm'), 'an admin without officer rows manages nothing');
        $this->assertSame([], $mine('signed out'));
        $this->assertSame([], $mine('OX'), 'an officer of another kingdom manages none of these');
    }

    public function testTheAuthorOfAnOrgGameIsAStrangerToIt(): void
    {
        $bg = new BattleGame();
        $row = $bg->getRow($this->orgGame('park', $this->o['A'], $this->o['Fx']));
        $this->assertFalse(BattleGame::manages($row, $bg->viewer($this->o['Fx'])));
        $this->assertFalse(BattleGame::canView($row, $bg->viewer($this->o['Fx'])));
        $this->assertTrue(BattleGame::manages($row, $bg->viewer($this->o['OA'])));
        $this->assertTrue(BattleGame::manages($row, $bg->viewer($this->o['RO'])), 'a suspended officer still manages (reads)');
        $this->assertFalse(BattleGame::canEdit($row, $bg->viewer($this->o['RO'])));
    }

    public function testSeededRandomRowsAgree(): void
    {
        mt_srand(1218);
        $o = $this->o;
        $orgIds = [$o['A'], $o['A2'], $o['B'], $o['R'], 987654321, 987654322];
        $kIds   = [$o['K'], $o['P'], $o['X'], 987654323];
        $people = [$o['Au'], $o['Mem'], $o['OA'], $o['OK'], $o['Fx']];
        $scopeP = [0, $o['A'], $o['A2'], $o['B'], $o['XP'], 987654324];
        $scopeK = [0, $o['K'], $o['P'], $o['X'], 987654325];
        $pick = static fn(array $l) => $l[mt_rand(0, count($l) - 1)];
        $ids = [];
        for ($i = 0; $i < 300; $i++) {
            $type = $pick(['player', 'player', 'park', 'park', 'kingdom']);
            $id = $type === 'player' ? $pick(array_merge($people, [0])) : ($type === 'park' ? $pick($orgIds) : $pick($kIds));
            // A share slug is unique: three random rows carry one each, the rest none.
            $slug = [7 => self::SLUG . '', 99 => 'zyxwvutsrq543210', 250 => 'abababababababab'][$i] ?? null;
            if ($slug === self::SLUG || $slug === 'zyxwvutsrq543210') {
                $slug = strrev($slug);   // distinct from the matrix rows' slugs
            }
            $gid = $this->game($pick($people), [], [
                'owner_type' => $type, 'owner_id' => $id, 'visibility' => $pick(['private', 'park', 'kingdom', 'public']),
                'scope_park_id' => $pick($scopeP), 'scope_kingdom_id' => $pick($scopeK),
                'status' => $pick(['active', 'active', 'deleted', 'removed']), 'share_slug' => $slug,
            ]);
            $ids[] = $gid;
            $this->desc[$gid] = 'random ' . $i;
        }
        $this->checkAgreement($ids, 'random');
    }

    public function testHiddenEqualsMissing(): void
    {
        $o = $this->o;
        $gid = $this->orgGame('park', $o['A'], $o['Au'], ['title' => 'BGLTEST secret']);
        foreach (['Mem', 'Au', 'OB', 'Adm', 'OX'] as $who) {
            $bg = new BattleGame();
            $this->assertSame($bg->get(999999999, $o[$who]), $bg->get($gid, $o[$who]), $who);
        }
        $bg = new BattleGame();
        $this->assertSame($bg->get(999999999, 0), $bg->get($gid, 0), 'signed out');
        $this->assertSame(0, $bg->get($gid, $o['OA'])['Status']);
        $this->assertSame(0, $bg->get($gid, $o['OK'])['Status']);
        $this->assertSame(1, $bg->get($gid, $o['OP'])['Status'], 'an officer of the principality P does not manage a game of park A in K');
    }

    public function testBadAliasRefused(): void
    {
        $bg = new BattleGame();
        foreach (['ownerSql', 'personalOwnerSql', 'orgOwnerSql'] as $m) {
            try {
                $m === 'personalOwnerSql' ? $bg->$m(5, 'g; DROP') : $bg->$m(BattleGame::emptyViewer(), 'g; DROP');
                $this->fail("$m accepted a bad alias");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Bad table alias.', $e->getMessage());
            }
        }
    }
}
