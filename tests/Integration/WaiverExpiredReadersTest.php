<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';

/**
 * Round 2 §17.3: every reader of the waiver flag treats "waivered = 1 but waiver_expires in the
 * past" as not waivered, with no job having flipped the flag.
 */
final class WaiverExpiredReadersTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    /** @var array{mundane_id:int,token:string,park_id:int,kingdom_id:int} */
    private array $valid;
    private array $lapsed;
    private array $none;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('xr');
        $this->park = $this->fx->createPark($this->kid, 'xr');
        $this->valid = $this->fx->createPlayer($this->park, 'valid', 1, date('Y-m-d', strtotime('+1 day')));
        $this->lapsed = $this->fx->createPlayer($this->park, 'lapsed', 1, date('Y-m-d', strtotime('-1 day')));
        $this->none = $this->fx->createPlayer($this->park, 'none', 0);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    /** @return array<int,mixed> mundane_id => value */
    private function byId(array $rows, string $idKey, string $valKey, array $keep): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (in_array((int) $r[$idKey], $keep, true)) {
                $out[(int) $r[$idKey]] = $r[$valKey];
            }
        }
        return $out;
    }

    private function ids(): array
    {
        return [$this->valid['mundane_id'], $this->lapsed['mundane_id'], $this->none['mundane_id']];
    }

    private function roster(array $extra): array
    {
        $r = Ork3::$Lib->report->GetPlayerRoster($extra + [
            'Type' => AUTH_PARK, 'Id' => $this->park, 'Waivered' => false, 'UnWaivered' => false,
            'Active' => 0, 'InActive' => 0, 'Banned' => 0, 'Suspended' => 0, 'DuesPaid' => 0,
        ]);
        $this->assertSame(0, $r['Status']['Status'] ?? 0);
        $out = [];
        foreach ($r['Roster'] as $row) {
            if (in_array((int) $row['MundaneId'], $this->ids(), true)) {
                $out[(int) $row['MundaneId']] = (int) $row['Waivered'];
            }
        }
        ksort($out);
        return $out;
    }

    public function testRosterFiltersAndColumn(): void
    {
        $v = $this->valid['mundane_id'];
        $l = $this->lapsed['mundane_id'];
        $n = $this->none['mundane_id'];
        $this->assertSame([$v => 1, $l => 0, $n => 0], $this->roster([]));
        $this->assertSame([$v => 1], $this->roster(['Waivered' => true]));
        $this->assertSame([$l => 0, $n => 0], $this->roster(['UnWaivered' => true]));
    }

    public function testGetPlayerReportsLapsedAsNotWaivered(): void
    {
        $get = fn (array $p): string => (string) Ork3::$Lib->player->GetPlayer(['MundaneId' => $p['mundane_id']])['Player']['Waivered'];
        $this->assertSame('1', $get($this->valid));
        $this->assertSame('0', $get($this->lapsed));
        $this->assertSame('0', $get($this->none));
    }

    public function testSearchServiceWaiveredFilterAndColumn(): void
    {
        $rows = Ork3::$Lib->searchservice->Player('all', 'WVFX', 50, $this->kid, $this->park, 1);
        $found = $this->byId($rows, 'MundaneId', 'Waivered', $this->ids());
        $this->assertSame([$this->valid['mundane_id'] => 1], array_map('intval', $found));
        $all = Ork3::$Lib->searchservice->Player('all', 'WVFX', 50, $this->kid, $this->park, null);
        $found = array_map('intval', $this->byId($all, 'MundaneId', 'Waivered', $this->ids()));
        $this->assertSame(1, $found[$this->valid['mundane_id']] ?? null);
        $this->assertSame(0, $found[$this->lapsed['mundane_id']] ?? null);
    }

    public function testPopulationExplorerCriterionAndColumn(): void
    {
        $pe = new PopulationExplorer();
        $ids = implode(',', $this->ids());
        foreach (['yes' => [$this->valid['mundane_id']], 'no' => [$this->lapsed['mundane_id'], $this->none['mundane_id']]] as $is => $want) {
            $n = $pe->NormalizeTree(['op' => 'AND', 'children' => [['c' => 'waivered', 'o' => 'is', 'v' => $is]]], ['officer' => true]);
            $this->assertTrue($n['ok'], $n['error'] ?? '');
            $where = $pe->CompileTree($n['tree'], ['duesScope' => '1=1']);
            $got = $this->pdo->query('SELECT m.mundane_id FROM ' . DB_PREFIX . "mundane m WHERE m.mundane_id IN ($ids) AND $where")->fetchAll(PDO::FETCH_COLUMN);
            $got = array_map('intval', $got);
            sort($got);
            sort($want);
            $this->assertSame($want, $got, "waivered is $is");
        }
    }

    public function testGetActivePlayersFiltersAndColumn(): void
    {
        foreach ($this->ids() as $mid) {
            $this->fx->addAttendance($mid, $this->park, date('Y-m-d', strtotime('-3 days')));
        }
        $call = fn (array $extra) => Ork3::$Lib->report->GetActivePlayers($extra + [
            'Type' => AUTH_PARK, 'Id' => $this->park, 'PerWeeks' => '4', 'MinimumWeeklyAttendance' => '0',
            'MinimumDailyAttendance' => '1', 'MinimumCredits' => '0', 'MonthlyCreditMaximum' => '6',
        ]);
        $pick = function ($r): array {
            $out = [];
            foreach ($r['ActivePlayerSummary'] ?? [] as $row) {
                if (in_array((int) $row['MundaneId'], $this->ids(), true)) {
                    $out[(int) $row['MundaneId']] = (int) $row['Waivered'];
                }
            }
            ksort($out);
            return $out;
        };
        $v = $this->valid['mundane_id'];
        $l = $this->lapsed['mundane_id'];
        $n = $this->none['mundane_id'];
        $this->assertSame([$v => 1], $pick($call(['Waivered' => true])));
        $this->assertSame([$l => 0, $n => 0], $pick($call(['UnWaivered' => true])));
        $this->assertSame([$v => 1, $l => 0, $n => 0], $pick($call([])));
    }

    public function testVotingEligibleTreatsLapsedAsNotWaivered(): void
    {
        $r = Ork3::$Lib->report->GetVotingEligible(['KingdomId' => $this->kid, 'ParkId' => $this->park]);
        $got = $this->byId($r['Players'] ?? [], 'MundaneId', 'Waivered', $this->ids());
        $this->assertSame(1, $got[$this->valid['mundane_id']] ?? null);
        $this->assertSame(0, $got[$this->lapsed['mundane_id']] ?? null);
        $this->assertSame(0, $got[$this->none['mundane_id']] ?? null);
    }

    /** Readers that need heavy setup (RSVP, dues, park attendance): assert the predicate is in their SQL. */
    public function testRemainingReadersUseTheCentralPredicate(): void
    {
        $expr = "Waiver::activeExpr('m') . \" AS waivered";
        $report = (string) file_get_contents(__DIR__ . '/../../system/lib/ork3/class.Report.php');
        $this->assertSame(3, substr_count($report, $expr . ',') , 'dues list, park attendance, voting eligible');
        $event = (string) file_get_contents(__DIR__ . '/../../system/lib/ork3/class.Event.php');
        $this->assertStringContainsString($expr, $event, 'GetRsvpList');
    }
}
