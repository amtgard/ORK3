<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';

final class WaiverBulkExpireTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    /** @var list<int> */
    private array $parks = [];
    /** @var array{mundane_id:int} */
    private array $ko;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('bulk');
        foreach (['a', 'b', 'c'] as $s) {
            $this->parks[] = $this->fx->createPark($this->kid, 'bk' . $s);
        }
        $this->ko = $this->fx->createKingdomOfficer($this->kid);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
    }

    /** A player with one active waiver row. */
    private function player(int $parkIdx, string $name, ?string $signedAt = null, string $status = 'active', string $source = 'manual'): array
    {
        $p = $this->fx->createPlayer($this->parks[$parkIdx], $name, $status === 'active' ? 1 : 0);
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on, created_by, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, ?, \'officer\', ?, NULL, 0, ?, ?)'
        )->execute([$p['mundane_id'], $this->kid, $this->parks[$parkIdx], $source, $status, $signedAt, $now, $now]);
        return $p;
    }

    private function days(int $n): string
    {
        return date('Y-m-d', strtotime("-$n days"));
    }

    private function in(array $extra = []): array
    {
        return array_merge(['ParkIds' => $this->parks], $extra);
    }

    private function uid(): int
    {
        return $this->ko['mundane_id'];
    }

    private function doExpire(array $in, ?int $expected = null): array
    {
        return WaiverBulkExpire::execute($this->uid(), 'kingdom', $this->kid, $in, $expected);
    }

    private function previewCount(array $in): int
    {
        $r = WaiverBulkExpire::preview($this->uid(), 'kingdom', $this->kid, $in);
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        return $r['Count'];
    }

    public function testParkSelection(): void
    {
        $a = $this->player(0, 'pa');
        $b = $this->player(1, 'pb');
        $c = $this->player(2, 'pc');
        $r = $this->doExpire(['ParkIds' => [$this->parks[0], $this->parks[2]]]);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(2, $r['Count']);
        $this->assertSame(0, $this->fx->flag($a['mundane_id']));
        $this->assertSame(1, $this->fx->flag($b['mundane_id']));
        $this->assertSame(0, $this->fx->flag($c['mundane_id']));
        $this->assertSame('bulk_expire', $this->fx->waiverRows($a['mundane_id'])[0]['status_reason']);
    }

    public function testSigninBeforeExcludesRecentAttendees(): void
    {
        $old = $this->player(0, 'old');
        $recent = $this->player(0, 'recent');
        $this->fx->addAttendance($old['mundane_id'], $this->parks[0], $this->days(400));
        $this->fx->addAttendance($recent['mundane_id'], $this->parks[0], $this->days(400));
        $this->fx->addAttendance($recent['mundane_id'], $this->parks[1], $this->days(3));  // any park counts
        $in = $this->in(['SigninBefore' => $this->days(30), 'IncludeNeverSignedIn' => 0]);
        $this->assertSame(1, $this->previewCount($in));
        $this->assertSame(0, $this->doExpire($in, 1)['Status']);
        $this->assertSame(0, $this->fx->flag($old['mundane_id']));
        $this->assertSame(1, $this->fx->flag($recent['mundane_id']));
    }

    public function testNeverSignedInToggle(): void
    {
        $never = $this->player(0, 'never');
        $old = $this->player(0, 'oldy');
        $this->fx->addAttendance($old['mundane_id'], $this->parks[0], $this->days(400));
        $this->assertSame(2, $this->previewCount($this->in(['SigninBefore' => $this->days(30), 'IncludeNeverSignedIn' => 1])));
        $this->assertSame(1, $this->previewCount($this->in(['SigninBefore' => $this->days(30), 'IncludeNeverSignedIn' => 0])));
        // strictly before: attendance on the cutoff date itself does not match
        $edge = $this->player(1, 'edge');
        $this->fx->addAttendance($edge['mundane_id'], $this->parks[1], $this->days(30));
        $this->assertSame(1, $this->previewCount($this->in(['SigninBefore' => $this->days(30), 'IncludeNeverSignedIn' => 0])));
    }

    public function testSignedBeforeWithAndWithoutLegacy(): void
    {
        $this->player(0, 'oldsig', $this->days(500) . ' 10:00:00');
        $this->player(0, 'newsig', $this->days(5) . ' 10:00:00');
        $legacy = $this->player(0, 'legacy', null, 'active', 'legacy');
        $this->assertSame(2, $this->previewCount($this->in(['SignedBefore' => $this->days(30), 'IncludeLegacyUnsigned' => 1])));
        $this->assertSame(1, $this->previewCount($this->in(['SignedBefore' => $this->days(30), 'IncludeLegacyUnsigned' => 0])));
        $this->assertSame(1, $this->fx->flag($legacy['mundane_id']));
    }

    public function testFiltersCombineWithAnd(): void
    {
        $both = $this->player(0, 'both', $this->days(500) . ' 10:00:00');
        $onlySig = $this->player(0, 'onlysig', $this->days(500) . ' 10:00:00');
        $this->fx->addAttendance($both['mundane_id'], $this->parks[0], $this->days(400));
        $this->fx->addAttendance($onlySig['mundane_id'], $this->parks[0], $this->days(2));
        $in = $this->in(['SigninBefore' => $this->days(30), 'SignedBefore' => $this->days(30), 'ParkIds' => [$this->parks[0]]]);
        $this->assertSame(1, $this->previewCount($in));
        $this->doExpire($in, 1);
        $this->assertSame(0, $this->fx->flag($both['mundane_id']));
        $this->assertSame(1, $this->fx->flag($onlySig['mundane_id']));
    }

    public function testPreviewCountEqualsExecuteCount(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->player($i, 'cnt' . $i);
        }
        $pre = WaiverBulkExpire::preview($this->uid(), 'kingdom', $this->kid, $this->in());
        $this->assertSame(3, $pre['Count']);
        $this->assertCount(3, $pre['Sample']);
        $this->assertSame('manual', $pre['Sample'][0]['Source']);
        $this->assertSame(3, $this->doExpire($this->in(), $pre['Count'])['Count']);
    }

    public function testStaleExpectedCountRefused(): void
    {
        $p = $this->player(0, 'stale');
        $r = $this->doExpire($this->in(), 5);
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString('selection changed', $r['Error']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
    }

    public function testLegendsAndPendingUntouched(): void
    {
        $legend = $this->player(0, 'legend');
        $this->fx->setLegend($legend['mundane_id']);
        $pending = $this->player(0, 'pend', null, 'pending', 'link');
        $this->player(0, 'normal');
        $r = $this->doExpire($this->in(), 1);
        $this->assertSame(1, $r['Count']);
        $this->assertSame(1, $this->fx->flag($legend['mundane_id']));
        $this->assertSame('active', $this->fx->waiverRows($legend['mundane_id'])[0]['status']);
        $this->assertSame('pending', $this->fx->waiverRows($pending['mundane_id'])[0]['status']);
    }

    public function testFlagEqualsRecomputeAfterExecute(): void
    {
        $p = $this->player(0, 'flag');
        $this->doExpire($this->in());
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertSame(0, Waiver::recompute($p['mundane_id']));
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
    }

    public function testSingleAuditRowListsMundaneIds(): void
    {
        $a = $this->player(0, 'au1');
        $b = $this->player(1, 'au2');
        $this->doExpire($this->in());
        $s = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'WaiverBulkExpire::Execute' AND entity = 'Kingdom' AND entity_id = ?");
        $s->execute([$this->kid]);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $params = json_decode($rows[0]['parameters'], true);
        $this->assertSame(2, $params['Count']);
        $this->assertEqualsCanonicalizing([$a['mundane_id'], $b['mundane_id']], $params['MundaneIds']);
        $this->assertSame('kingdom', $params['Scope']);
        $this->assertCount(2, json_decode($rows[0]['prior_state'], true)['waiver_ids']);
    }

    public function testParkOfficerRefusedAtKingdomScope(): void
    {
        $po = $this->fx->createParkOfficer($this->parks[0]);
        $this->player(0, 'prot');
        $r = WaiverBulkExpire::execute($po['mundane_id'], 'kingdom', $this->kid, $this->in(), null);
        $this->assertSame(3, $r['Status']);
        $this->assertSame(3, WaiverBulkExpire::preview($po['mundane_id'], 'kingdom', $this->kid, $this->in())['Status']);
        $this->assertFalse(WaiverBulkExpire::canRun($po['mundane_id'], 'kingdom', $this->kid));
        $this->assertTrue(WaiverBulkExpire::canRun($po['mundane_id'], 'park', $this->parks[0]));
        $this->assertFalse(WaiverBulkExpire::canRun($po['mundane_id'], 'park', $this->parks[1]));
    }

    public function testParkScopeIgnoresParkIds(): void
    {
        $po = $this->fx->createParkOfficer($this->parks[0]);
        $a = $this->player(0, 'ps1');
        $b = $this->player(1, 'ps2');
        $r = WaiverBulkExpire::execute($po['mundane_id'], 'park', $this->parks[0], ['ParkIds' => [$this->parks[1]]], 1);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(0, $this->fx->flag($a['mundane_id']));
        $this->assertSame(1, $this->fx->flag($b['mundane_id']));
    }

    public function testLegacyFlagWithoutRowsSelfHealedAndExpired(): void
    {
        $p = $this->fx->createPlayer($this->parks[0], 'legacyflag', 1);  // waivered = 1, no ork_waiver row
        $this->assertSame([], $this->fx->waiverRows($p['mundane_id']));
        $this->assertSame(1, $this->previewCount($this->in()));
        $this->doExpire($this->in(), 1);
        $rows = $this->fx->waiverRows($p['mundane_id']);
        $this->assertSame('expired', $rows[0]['status']);
        $this->assertSame('bulk_expire', $rows[0]['status_reason']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
    }

    private function expiredBells(int $mid): int
    {
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = ? AND type = 'waiver_expired'");
        $s->execute([$mid]);
        return (int) $s->fetchColumn();
    }

    public function testNotifyToggleSendsOneBellNow(): void
    {
        $quiet = $this->player(0, 'quiet');
        $loud = $this->player(1, 'loud');
        $this->doExpire(['ParkIds' => [$this->parks[0]]]);
        $this->doExpire(['ParkIds' => [$this->parks[1]], 'Notify' => 1]);
        $this->assertSame(0, $this->expiredBells($quiet['mundane_id']));
        $this->assertSame(1, $this->expiredBells($loud['mundane_id']));
        foreach ([$quiet, $loud] as $p) {
            $this->assertSame(0, $this->fx->flag($p['mundane_id']));
            $this->assertNull($this->fx->waiverExpires($p['mundane_id']));
        }
    }

    public function testLapsedActiveRowIsNotACandidate(): void
    {
        $p = $this->player(0, 'lapsed');
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'waiver SET expires_on = ? WHERE mundane_id = ?')
            ->execute([date('Y-m-d', strtotime('-2 days')), $p['mundane_id']]);
        $live = $this->player(0, 'live');
        $this->assertSame(1, $this->previewCount($this->in(['ParkIds' => [$this->parks[0]]])));
    }

    public function testAllParksNoFiltersEqualsFullReset(): void
    {
        $ps = [$this->player(0, 'fr1'), $this->player(1, 'fr2'), $this->player(2, 'fr3')];
        $r = WaiverBulkExpire::execute($this->uid(), 'kingdom', $this->kid, ['AllParks' => 1], null);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(3, $r['Count']);
        foreach ($ps as $p) {
            $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        }
    }

    /** @return array{retired:array,none:array,elsewhere:array,active:array,otherPark:int} */
    private function awkwardPlayers(): array
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET active = 'Retired' WHERE park_id = {$this->parks[2]}");
        $otherKid = $this->fx->createKingdom('bulkx');
        $otherPark = $this->fx->createPark($otherKid, 'bkx');
        $active = $this->player(0, 'aw-act');
        $retired = $this->player(2, 'aw-ret');
        $none = $this->player(1, 'aw-none');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET park_id = 0 WHERE mundane_id = {$none['mundane_id']}");
        $elsewhere = $this->player(1, 'aw-else');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET park_id = $otherPark WHERE mundane_id = {$elsewhere['mundane_id']}");

        return ['retired' => $retired, 'none' => $none, 'elsewhere' => $elsewhere, 'active' => $active, 'otherPark' => $otherPark];
    }

    public function testAllParksReachesRetiredNoParkAndOutOfKingdomParkPlayers(): void
    {
        $w = $this->awkwardPlayers();
        $this->assertSame(4, $this->previewCount(['AllParks' => 1]));
        $r = WaiverBulkExpire::execute($this->uid(), 'kingdom', $this->kid, ['AllParks' => 1], null);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(4, $r['Count']);
        foreach (['retired', 'none', 'elsewhere', 'active'] as $k) {
            $this->assertSame(0, $this->fx->flag($w[$k]['mundane_id']), $k);
        }
    }

    public function testSelectiveCanPickARetiredParkAndNoParkOther(): void
    {
        $w = $this->awkwardPlayers();
        $this->assertSame(1, $this->previewCount(['ParkIds' => [$this->parks[2]]]), 'retired parks are selectable');
        $this->assertSame(2, $this->previewCount(['ParkIds' => [0]]), 'No park / other = park_id 0 or a park outside the kingdom');
        $this->assertSame(3, $this->previewCount(['ParkIds' => [$this->parks[0], 0]]));
        $this->doExpire(['ParkIds' => [0]]);
        $this->assertSame(0, $this->fx->flag($w['none']['mundane_id']));
        $this->assertSame(0, $this->fx->flag($w['elsewhere']['mundane_id']));
        $this->assertSame(1, $this->fx->flag($w['retired']['mundane_id']));
        $this->assertSame(1, $this->fx->flag($w['active']['mundane_id']));
    }

    public function testValidationErrorsSurface(): void
    {
        $r = WaiverBulkExpire::preview($this->uid(), 'kingdom', $this->kid, ['ParkIds' => []]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Select at least one park.', $r['Error']);
        $this->assertSame(1, WaiverBulkExpire::preview($this->uid(), 'kingdom', $this->kid, ['ParkIds' => [999999999]])['Status']);
    }
}
