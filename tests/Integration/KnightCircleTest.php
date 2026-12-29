<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** In-memory ghettocache, so the roster cache and its bust are observable without memcached. */
final class KnightCircleInMemoryGhettocache extends Ghettocache
{
    /** @var array<string, mixed> */
    private array $store = [];

    public function get($call, $key, $lifetime)
    {
        return $this->store[$this->prefix . '.' . $call . '.' . $key] ?? false;
    }

    public function cache($call, $key, $content)
    {
        $this->store[$this->prefix . '.' . $call . '.' . $key] = $content;
        return $content;
    }

    public function bust($call, $key): void
    {
        unset($this->store[$this->prefix . '.' . $call . '.' . $key]);
    }
}

/**
 * Circle of Knights Manager, roster half (KnightCircle): the authority matrix,
 * the settings, the GMoK and deputy appointments, and the roster with its
 * eligibility facts. Needs the knight-circle migration applied to the test DB;
 * skips otherwise.
 */
final class KnightCircleTest extends TestCase
{
    private ReportsFixture $fixture;
    private KnightCircle $circle;
    private Ghettocache $originalCache;
    private PDO $pdo;
    private int $kingdom = 0;
    private int $park = 0;
    private bool $hadConfigRow = false;
    /** @var int[] */
    private array $mundaneIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = ReportsFixture::create();
        $this->pdo     = $this->fixture->pdo();
        $exists = $this->pdo->query("SHOW TABLES LIKE '" . DB_PREFIX . "knight_circle_config'")->fetchColumn();
        if (!$exists) {
            $this->markTestSkipped('db-migrations/2026-11-28-knight-circle.sql is not applied to the test database.');
        }
        $this->originalCache = Ork3::$Lib->ghettocache;
        Ork3::$Lib->ghettocache = new KnightCircleInMemoryGhettocache();
        $this->circle = new KnightCircle();

        $this->kingdom = $this->fixture->firstKingdomId();
        $this->park    = $this->fixture->parkIdInKingdom($this->kingdom);
        $this->assertGreaterThan(0, $this->park, 'the sandbox needs a park in its first kingdom');
        $this->hadConfigRow = (bool) $this->pdo->query(
            'SELECT 1 FROM ' . DB_PREFIX . 'knight_circle_config WHERE kingdom_id = ' . $this->kingdom
        )->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo, $this->fixture)) {
            if ($this->mundaneIds) {
                $in = implode(',', $this->mundaneIds);
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'knight_circle_admin WHERE mundane_id IN (' . $in . ')');
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE (method_call LIKE 'KnightCircle::%' OR method_call LIKE 'Player::%') AND by_whom_id IN (" . $in . ')');
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE mundane_id IN (' . $in . ') OR stripped_from IN (' . $in . ')');
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id IN (' . $in . ')');
            }
            if (!$this->hadConfigRow && $this->kingdom > 0) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'knight_circle_config WHERE kingdom_id = ' . $this->kingdom);
            }
            $this->fixture->cleanup();
        }
        if (isset($this->originalCache)) {
            Ork3::$Lib->ghettocache = $this->originalCache;
        }
    }

    // ---- helpers ----------------------------------------------------------

    private function player(string $suffix, ?int $parkId = null): int
    {
        $p = $this->fixture->createPlayer($parkId ?? $this->park, $suffix);
        $this->fixture->makeVotingReady($p['mundane_id']);
        $this->mundaneIds[] = $p['mundane_id'];
        return $p['mundane_id'];
    }

    /** Make $mid a Knight of the given order (default Flame) via a real ork_awards row. */
    private function knight(int $mid, int $orderId = 17, int $revoked = 0, string $date = '2020-01-01'): int
    {
        $key = 'knight ' . $orderId;
        if (!isset($this->kingdomAwards[$key])) {
            // ork_kingdomaward is unique on (kingdom, award, name): one row per order per test.
            $this->kingdomAwards[$key] = $this->fixture->insertKingdomAward($this->kingdom, $orderId, 'KC test knight ' . $orderId);
        }
        return $this->fixture->insertAwardOn($mid, $this->park, $this->kingdom, $this->kingdomAwards[$key], $orderId, 0, $date, $revoked);
    }

    /** @var array<string,int> */
    private array $kingdomAwards = [];

    private function signIns(int $mid, int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $this->fixture->insertAttendance($mid, $this->park, $this->kingdom, date('Y-m-d', strtotime("-{$i} days")));
        }
    }

    private function kingdomCreate(): int
    {
        $mid = $this->player('creator');
        $this->fixture->insertScopedAuth($mid, 0, $this->kingdom, AUTH_CREATE);
        return $mid;
    }

    private function orkAdmin(): int
    {
        $mid = $this->player('orkadmin');
        $this->fixture->insertGlobalAdmin($mid);
        return $mid;
    }

    /** @return array<int,array<string,mixed>> roster rows keyed by MundaneId */
    private function rosterById(int $uid): array
    {
        $r = $this->circle->roster($uid, $this->kingdom);
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        $by = [];
        foreach ($r['Knights'] as $k) {
            $by[$k['MundaneId']] = $k;
        }
        return $by;
    }

    // ---- config -----------------------------------------------------------

    public function testConfigFallsBackToDefaultsWhenThereIsNoRow(): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'knight_circle_config WHERE kingdom_id = ' . $this->kingdom);
        $this->hadConfigRow = false;
        $this->assertSame(KnightCircle::DEFAULTS, $this->circle->config($this->kingdom));
    }

    public function testOnlyACircleAdminSavesConfigAndItRoundTrips(): void
    {
        $stranger = $this->player('stranger');
        $denied = $this->circle->saveConfig($stranger, $this->kingdom, ['min_signins' => 3]);
        $this->assertSame(3, $denied['Status']);

        $officer = $this->player('gmok');
        $this->knight($officer);
        $this->assertSame(0, $this->circle->setGmok($this->kingdomCreate(), $this->kingdom, $officer)['Status']);

        $bad = $this->circle->saveConfig($officer, $this->kingdom, ['min_signins' => 99]);
        $this->assertSame(1, $bad['Status']);

        $ok = $this->circle->saveConfig($officer, $this->kingdom, [
            'min_signins' => 3, 'signin_mode' => 'weeks', 'require_waiver' => 1, 'caveat' => "It's 'quoted' \\ text",
        ]);
        $this->assertSame(0, $ok['Status'], $ok['Error'] ?? '');
        $cfg = $this->circle->config($this->kingdom);
        $this->assertSame(3, $cfg['min_signins']);
        $this->assertSame('weeks', $cfg['signin_mode']);
        $this->assertSame(1, $cfg['require_waiver']);
        $this->assertSame("It's 'quoted' \\ text", $cfg['caveat']);
        $this->assertSame(6, $cfg['window_months'], 'keys not sent keep their value');
    }

    // ---- officers ---------------------------------------------------------

    public function testGmokAppointmentRules(): void
    {
        $creator = $this->kingdomCreate();
        $knight  = $this->player('knight');
        $this->knight($knight);
        $plain   = $this->player('plain');
        $stranger = $this->player('stranger');

        $this->assertSame(3, $this->circle->setGmok($stranger, $this->kingdom, $knight)['Status'], 'no authority');
        $this->assertSame(1, $this->circle->setGmok($creator, $this->kingdom, $plain)['Status'], 'target must be a knight');
        $this->assertSame(1, $this->circle->setGmok($creator, $this->kingdom, 0)['Status'], 'target required');

        $ok = $this->circle->setGmok($creator, $this->kingdom, $knight);
        $this->assertSame(0, $ok['Status'], $ok['Error'] ?? '');
        $this->assertSame('gmok', $ok['Admins'][0]['Role']);
        $this->assertSame($knight, $ok['Admins'][0]['MundaneId']);
        $this->assertTrue($this->circle->isCircleAdmin($knight, $this->kingdom));
        $this->assertFalse($this->circle->isCircleAdmin($plain, $this->kingdom));

        // An ORK admin may name a non-knight, and the new GMoK replaces the old.
        $admin = $this->orkAdmin();
        $replace = $this->circle->setGmok($admin, $this->kingdom, $plain);
        $this->assertSame(0, $replace['Status'], $replace['Error'] ?? '');
        $gmoks = array_values(array_filter($replace['Admins'], fn ($a) => $a['Role'] === 'gmok'));
        $this->assertCount(1, $gmoks);
        $this->assertSame($plain, $gmoks[0]['MundaneId']);
        $this->assertFalse($this->circle->isCircleAdmin($knight, $this->kingdom), 'the old GMoK lost the role');
    }

    public function testKingdomCreateAddsAndRemovesDeputiesAndDeputiesCannot(): void
    {
        $creator = $this->kingdomCreate();
        $deputy  = $this->player('deputy');
        $stranger = $this->player('stranger');

        $this->assertSame(3, $this->circle->addDeputy($stranger, $this->kingdom, $deputy)['Status']);
        $added = $this->circle->addDeputy($creator, $this->kingdom, $deputy);
        $this->assertSame(0, $added['Status'], $added['Error'] ?? '');
        $this->assertTrue($this->circle->isCircleAdmin($deputy, $this->kingdom));
        $again = $this->circle->addDeputy($creator, $this->kingdom, $deputy);
        $this->assertCount(count($added['Admins']), $again['Admins'], 'adding twice is a no-op');

        $rowId = 0;
        foreach ($added['Admins'] as $a) {
            if ($a['MundaneId'] === $deputy) {
                $rowId = $a['CircleAdminId'];
            }
        }
        $this->assertGreaterThan(0, $rowId);
        $this->assertSame(3, $this->circle->removeAdmin($deputy, $this->kingdom, $rowId)['Status'], 'a deputy cannot remove');
        $this->assertSame(0, $this->circle->removeAdmin($creator, $this->kingdom, $rowId)['Status']);
        $this->assertFalse($this->circle->isCircleAdmin($deputy, $this->kingdom));
        $this->assertSame(0, $this->circle->removeAdmin($creator, $this->kingdom, $rowId)['Status'], 'idempotent');
    }

    /** Name $mid GMoK of $kingdomId through an ORK admin; returns the gmok row id. */
    private function makeGmok(int $mid, ?int $kingdomId = null): int
    {
        $kingdomId ??= $this->kingdom;
        $r = $this->circle->setGmok($this->orkAdmin(), $kingdomId, $mid);
        $this->assertSame(0, $r['Status'], $r['Error'] ?? '');
        foreach ($r['Admins'] as $a) {
            if ($a['Role'] === 'gmok') {
                return $a['CircleAdminId'];
            }
        }
        $this->fail('no gmok row');
    }

    private function rowIdFor(array $admins, int $mid): int
    {
        foreach ($admins as $a) {
            if ($a['MundaneId'] === $mid) {
                return $a['CircleAdminId'];
            }
        }
        return 0;
    }

    private function auditCount(string $method, int $byWhom): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'KnightCircle::" . $method . "' AND by_whom_id = " . $byWhom
        )->fetchColumn();
    }

    public function testGmokAddsAndRemovesDeputiesAndIsAudited(): void
    {
        $gmok = $this->player('gmok');
        $this->knight($gmok);
        $gmokRow = $this->makeGmok($gmok);
        $deputy = $this->player('deputy');

        $a = $this->circle->access($gmok, $this->kingdom);
        $this->assertTrue($a['CanDeputize']);
        $this->assertFalse($a['CanAppoint'], 'CanAppoint keeps its meaning: Kingdom CREATE or ORK admin');

        $added = $this->circle->addDeputy($gmok, $this->kingdom, $deputy);
        $this->assertSame(0, $added['Status'], $added['Error'] ?? '');
        $this->assertTrue($this->circle->isCircleAdmin($deputy, $this->kingdom));
        $this->assertSame(1, $this->auditCount('addDeputy', $gmok));
        $rowId = $this->rowIdFor($added['Admins'], $deputy);
        $this->assertGreaterThan(0, $rowId);
        $this->assertSame($gmok, $added['Admins'][array_search($rowId, array_column($added['Admins'], 'CircleAdminId'), true)]['AddedBy']);

        $removed = $this->circle->removeAdmin($gmok, $this->kingdom, $rowId);
        $this->assertSame(0, $removed['Status'], $removed['Error'] ?? '');
        $this->assertFalse($this->circle->isCircleAdmin($deputy, $this->kingdom));
        $this->assertSame(1, $this->auditCount('removeAdmin', $gmok));
        $this->assertSame(0, $this->circle->removeAdmin($gmok, $this->kingdom, $rowId)['Status'], 'idempotent');
        $this->assertTrue($this->circle->isCircleAdmin($gmok, $this->kingdom), 'the GMoK is untouched');
        $this->assertGreaterThan(0, $gmokRow);
    }

    public function testGmokKeepsTheGuards(): void
    {
        $gmok = $this->player('gmok');
        $this->knight($gmok);
        $this->makeGmok($gmok);

        $legend = $this->player('legend');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1 WHERE mundane_id = ' . $legend);
        $r = $this->circle->addDeputy($gmok, $this->kingdom, $legend);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 0 WHERE mundane_id = ' . $legend);
        $this->assertSame(3, $r['Status']);
        $this->assertSame(Legend::REFUSED, $r['Error']);

        $inactive = $this->player('inactive');
        $this->fixture->setPlayerState($inactive, 0, 0);
        $this->assertSame(1, $this->circle->addDeputy($gmok, $this->kingdom, $inactive)['Status'], 'inactive players are refused');
        $this->assertSame(1, $this->circle->addDeputy($gmok, $this->kingdom, 0)['Status'], 'target required');
    }

    public function testGmokCannotNameReplaceOrRemoveAGmok(): void
    {
        $gmok = $this->player('gmok');
        $this->knight($gmok);
        $gmokRow = $this->makeGmok($gmok);
        $other = $this->player('other');
        $this->knight($other);

        $this->assertSame(3, $this->circle->setGmok($gmok, $this->kingdom, $other)['Status'], 'cannot replace the GMoK');
        $this->assertSame(3, $this->circle->setGmok($gmok, $this->kingdom, $gmok)['Status'], 'cannot re-name themselves either');
        $this->assertSame(3, $this->circle->removeAdmin($gmok, $this->kingdom, $gmokRow)['Status'], 'cannot remove the gmok row, even their own');
        $this->assertTrue($this->circle->isCircleAdmin($gmok, $this->kingdom));
        $this->assertFalse($this->circle->isCircleAdmin($other, $this->kingdom));
        $this->assertSame(0, $this->auditCount('removeAdmin', $gmok));
    }

    public function testDeputiesStrangersAndOtherKingdomsGmoksCannotDeputize(): void
    {
        $gmok = $this->player('gmok');
        $this->knight($gmok);
        $this->makeGmok($gmok);
        $deputy = $this->player('deputy');
        $added = $this->circle->addDeputy($gmok, $this->kingdom, $deputy);
        $this->assertSame(0, $added['Status'], $added['Error'] ?? '');
        $deputyRow = $this->rowIdFor($added['Admins'], $deputy);
        $target = $this->player('target');

        // A deputy runs the Circle but appoints no one.
        $a = $this->circle->access($deputy, $this->kingdom);
        $this->assertTrue($a['CanManage']);
        $this->assertFalse($a['CanDeputize']);
        $this->assertSame(3, $this->circle->addDeputy($deputy, $this->kingdom, $target)['Status']);
        $this->assertSame(3, $this->circle->removeAdmin($deputy, $this->kingdom, $deputyRow)['Status'], 'not even themselves');

        // A stranger.
        $stranger = $this->player('stranger');
        $this->assertFalse($this->circle->access($stranger, $this->kingdom)['CanDeputize']);
        $this->assertSame(3, $this->circle->addDeputy($stranger, $this->kingdom, $target)['Status']);
        $this->assertSame(3, $this->circle->removeAdmin($stranger, $this->kingdom, $deputyRow)['Status']);

        // The GMoK of another kingdom.
        $otherKingdom = (int) $this->pdo->query(
            'SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id <> ' . $this->kingdom . ' ORDER BY kingdom_id LIMIT 1'
        )->fetchColumn();
        if ($otherKingdom <= 0) {
            $this->markTestSkipped('The sandbox needs a second kingdom.');
        }
        $foreign = $this->player('foreigngmok');
        $this->knight($foreign);
        $this->moveHome($foreign, $otherKingdom);
        $this->makeGmok($foreign, $otherKingdom);
        $this->assertTrue($this->circle->access($foreign, $otherKingdom)['CanDeputize']);
        $this->assertFalse($this->circle->access($foreign, $this->kingdom)['CanDeputize']);
        $this->assertSame(3, $this->circle->addDeputy($foreign, $this->kingdom, $target)['Status']);
        $this->assertSame(3, $this->circle->removeAdmin($foreign, $this->kingdom, $deputyRow)['Status']);

        $this->assertTrue($this->circle->isCircleAdmin($deputy, $this->kingdom), 'the deputy survived every refused removal');
        $this->assertFalse($this->circle->isCircleAdmin($target, $this->kingdom));
    }

    private function moveHome(int $mid, int $kingdomId): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'mundane SET kingdom_id = ' . $kingdomId . ' WHERE mundane_id = ' . $mid);
    }

    public function testTheFirstOfficeCheckOfARequestSucceeds(): void
    {
        $gmok = $this->player('gmok');
        $this->knight($gmok);
        $this->makeGmok($gmok);
        // As on a fresh request: nothing has cached the kingdom's principalities yet.
        $kingdom = Ork3::$Lib->kingdom;
        Ork3::$Lib->kingdom = new Kingdom();
        try {
            $this->assertTrue($this->circle->access($gmok, $this->kingdom)['CanManage']);
        } finally {
            Ork3::$Lib->kingdom = $kingdom;
        }
    }

    public function testKingdomMonarchAndPrimeMinisterAreAskedToNameAGmok(): void
    {
        $p   = DB_PREFIX;
        $led = fn (int $mid): array => array_column($this->circle->kingdomsWithoutGmok($mid), 'KingdomId');
        $kid = (int) $this->pdo->query(
            "SELECT k.kingdom_id FROM {$p}kingdom k WHERE k.active = 'Active' AND k.parent_kingdom_id = 0
               AND NOT EXISTS (SELECT 1 FROM {$p}knight_circle_admin a WHERE a.kingdom_id = k.kingdom_id)
               AND (SELECT COUNT(*) FROM {$p}officer o WHERE o.kingdom_id = k.kingdom_id AND o.park_id = 0) >= 5
             ORDER BY k.kingdom_id LIMIT 1"
        )->fetchColumn();
        if ($kid === 0) {
            $this->markTestSkipped('needs an active kingdom with officers and no Circle officers');
        }
        $mid = $this->player('leader');
        $rows = $this->pdo->query("SELECT o.officer_id, o.role, o.mundane_id, o.authorization_id, z.mundane_id AS auth_mid FROM {$p}officer o
             JOIN {$p}authorization z ON z.authorization_id = o.authorization_id WHERE o.kingdom_id = $kid AND o.park_id = 0")->fetchAll(PDO::FETCH_ASSOC);
        $rows = array_column($rows, null, 'role');
        $hold = function (array $row, ?int $who = null): void {
            $this->pdo->exec('UPDATE ' . DB_PREFIX . 'officer SET mundane_id = ' . ($who ?? (int) $row['mundane_id']) . ' WHERE officer_id = ' . $row['officer_id']);
            $this->pdo->exec('UPDATE ' . DB_PREFIX . 'authorization SET mundane_id = ' . ($who ?? (int) $row['auth_mid']) . ' WHERE authorization_id = ' . $row['authorization_id']);
        };
        try {
            $this->assertSame([], $led($mid));
            foreach (['Monarch' => [$kid], 'Prime Minister' => [$kid], 'Regent' => []] as $role => $want) {
                $hold($rows[$role], $mid);
                $this->assertSame($want, $led($mid), $role);
                $hold($rows[$role]);
            }
            $hold($rows['Monarch'], $mid);
            $gmok = $this->player('gmok');
            $this->moveHome($gmok, $kid);
            $this->knight($gmok);
            $row = $this->makeGmok($gmok, $kid);
            $this->assertSame([], $led($mid), 'a GMoK is named');
            $this->assertSame(0, $this->circle->removeAdmin($mid, $kid, $row)['Status']);
            $this->assertSame([$kid], $led($mid), 'the to-do comes back when the office empties');
        } finally {
            foreach ($rows as $r) {
                $hold($r);
            }
        }
    }

    public function testNewYearsWeekCountsOnceAndOnlineNamedEventsAreExcluded(): void
    {
        $cfg   = array_merge(KnightCircle::DEFAULTS, ['window_months' => 24, 'signin_mode' => 'weeks']);
        $count = fn (int $mid, array $over = []): int => $this->circle->playerFacts($this->kingdom, $mid, array_merge($cfg, $over))['SignIns'];

        $weeks = $this->player('weeks');
        $year  = (int) date('Y');
        foreach (range(1, 9) as $back) { // the last New Year that falls midweek, so both days share an ISO week
            $eve = ($year - $back) . '-12-31';
            if ((int) date('N', strtotime($eve)) < 7) {
                break;
            }
        }
        $this->fixture->insertAttendance($weeks, $this->park, $this->kingdom, $eve);
        $this->fixture->insertAttendance($weeks, $this->park, $this->kingdom, date('Y-m-d', strtotime($eve . ' +1 day')));
        $this->assertSame(1, $count($weeks));

        $online = $this->player('online');
        $this->signIns($online, 2);
        $this->assertSame(2, $count($online, ['signin_mode' => 'count', 'online_mode' => 'exclude']));
        $name = $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->park)->fetchColumn();
        $set  = $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET name = ? WHERE park_id = ' . $this->park);
        try {
            $set->execute(['KC Online Park']);
            $this->assertSame(0, $count($online, ['signin_mode' => 'count', 'online_mode' => 'exclude']));
            $this->assertSame(2, $count($online, ['signin_mode' => 'count', 'online_mode' => 'include']));
        } finally {
            $set->execute([$name]);
        }
    }

    public function testAFailedAppointmentKeepsTheCurrentGmok(): void
    {
        $admin = $this->orkAdmin();
        $gmok  = $this->player('gmok');
        $next  = $this->player('next');
        $this->makeGmok($gmok);
        $this->pdo->exec('CREATE TRIGGER kc_test_fail BEFORE INSERT ON ' . DB_PREFIX . "knight_circle_admin FOR EACH ROW
            BEGIN IF NEW.mundane_id = $next THEN SIGNAL SQLSTATE '45000'; END IF; END");
        try {
            $this->assertSame(1, @$this->circle->setGmok($admin, $this->kingdom, $next)['Status']);
        } finally {
            $this->pdo->exec('DROP TRIGGER kc_test_fail');
        }
        $this->assertTrue($this->circle->isGmok($gmok, $this->kingdom));
        $this->assertSame(0, $this->circle->setGmok($admin, $this->kingdom, $next)['Status']);
        $this->assertFalse($this->circle->isGmok($gmok, $this->kingdom));
    }

    private function lapsed(int $viewer, int $mid): string
    {
        return array_column($this->circle->admins($viewer, $this->kingdom)['Admins'], 'Lapsed', 'MundaneId')[$mid];
    }

    public function testCircleOfficeLapsesWhileItsHolderIsNotInGoodStanding(): void
    {
        $elsewhere = (int) $this->pdo->query(
            'SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id <> ' . $this->kingdom . ' AND parent_kingdom_id <> ' . $this->kingdom . ' LIMIT 1'
        )->fetchColumn();
        $admin  = $this->orkAdmin();
        $gmok   = $this->player('gmok');
        $this->knight($gmok);
        $this->makeGmok($gmok);
        $deputy = $this->player('deputy');
        $this->assertSame(0, $this->circle->addDeputy($gmok, $this->kingdom, $deputy)['Status']);

        foreach ([$gmok, $deputy] as $mid) {
            $this->assertTrue($this->circle->isCircleAdmin($mid, $this->kingdom));
            $this->assertSame('', $this->lapsed($admin, $mid));

            $this->fixture->setPlayerState($mid, 1, 1);
            $this->assertFalse($this->circle->access($mid, $this->kingdom)['CanManage'], 'suspended');
            $this->assertSame('suspended or banned', $this->lapsed($admin, $mid));
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET suspended_until = CURDATE() - INTERVAL 1 DAY WHERE mundane_id = $mid");
            $this->assertTrue($this->circle->isCircleAdmin($mid, $this->kingdom), 'the suspension has run out');

            $this->fixture->setPlayerState($mid, 0, 0);
            $this->assertFalse($this->circle->isCircleAdmin($mid, $this->kingdom), 'inactive');
            $this->fixture->setPlayerState($mid, 1, 0);

            $this->moveHome($mid, $elsewhere);
            $this->assertFalse($this->circle->isCircleAdmin($mid, $this->kingdom), 'moved away');
            $this->assertSame('lives in another kingdom', $this->lapsed($admin, $mid));
            $this->assertSame(1, $this->circle->addDeputy($admin, $this->kingdom, $mid)['Status'], 'and cannot be appointed from there');
            $this->moveHome($mid, $this->kingdom);
            $this->assertTrue($this->circle->isCircleAdmin($mid, $this->kingdom), 'back in force');
        }
    }

    public function testPrincipalitiesFollowTheCirclesOwnSetting(): void
    {
        $row = $this->pdo->query(
            'SELECT parent_kingdom_id, kingdom_id FROM ' . DB_PREFIX . "kingdom WHERE parent_kingdom_id > 0 AND active = 'Active' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $this->markTestSkipped('The sandbox needs an active principality.');
        }
        $this->assertContains((int) $row['kingdom_id'], $this->circle->kingdomFamily((int) $row['parent_kingdom_id'], true));
        $this->assertSame([(int) $row['parent_kingdom_id']], $this->circle->kingdomFamily((int) $row['parent_kingdom_id'], false));
        $knight = $this->player('princess');
        $this->knight($knight);
        $this->moveHome($knight, (int) $row['kingdom_id']);
        $this->assertTrue($this->circle->isResidentKnight($knight, (int) $row['parent_kingdom_id']), 'no config row: principalities are included');
    }

    // ---- access -----------------------------------------------------------

    public function testAccessMatrix(): void
    {
        $knight   = $this->player('knight');
        $this->knight($knight);
        $officer  = $this->player('officer');
        $this->fixture->insertScopedAuth($officer, 0, $this->kingdom, AUTH_EDIT);
        $creator  = $this->kingdomCreate();
        $stranger = $this->player('stranger');
        $admin    = $this->orkAdmin();

        $a = $this->circle->access($knight, $this->kingdom);
        $this->assertTrue($a['CanView']);
        $this->assertFalse($a['CanManage']);
        $this->assertFalse($a['CanAppoint']);
        $this->assertTrue($a['IsKnight']);
        $this->assertFalse($a['CanDeputize']);

        $a = $this->circle->access($officer, $this->kingdom);
        $this->assertTrue($a['CanView']);
        $this->assertFalse($a['CanManage']);
        $this->assertFalse($a['CanAppoint']);
        $this->assertFalse($a['CanDeputize']);
        $this->assertTrue($a['IsOfficer']);

        $a = $this->circle->access($creator, $this->kingdom);
        $this->assertTrue($a['CanView']);
        $this->assertTrue($a['CanAppoint']);
        $this->assertTrue($a['CanDeputize'], 'whoever appoints may also deputize');
        $this->assertFalse($a['CanManage'], 'kingdom CREATE appoints but does not run the pipeline');

        $a = $this->circle->access($admin, $this->kingdom);
        $this->assertTrue($a['CanView'] && $a['CanManage'] && $a['CanAppoint'] && $a['CanDeputize'] && $a['IsOrkAdmin']);

        $a = $this->circle->access($stranger, $this->kingdom);
        $this->assertFalse($a['CanView']);
        $this->assertFalse($a['CanDeputize']);
        $this->assertArrayHasKey('CanDeputize', $this->circle->access(0, $this->kingdom));
        $this->assertFalse($this->circle->access(0, $this->kingdom)['CanView']);
        $this->assertFalse($this->circle->access($admin, 0)['CanView']);
    }

    // ---- roster -----------------------------------------------------------

    public function testRosterIsClosedToStrangers(): void
    {
        $stranger = $this->player('stranger');
        $this->assertSame(3, $this->circle->roster($stranger, $this->kingdom)['Status']);
        $this->assertSame(3, $this->circle->admins($stranger, $this->kingdom)['Status']);
        $this->assertSame(1, $this->circle->roster($this->orkAdmin(), 0)['Status']);
    }

    public function testRosterListsLiveKnightsWithEligibilityFacts(): void
    {
        $admin = $this->orkAdmin();

        $active = $this->player('active');
        $this->knight($active, 17);
        $this->signIns($active, 6);
        $this->fixture->insertDues($active, $this->park, $this->kingdom);

        $lapsed = $this->player('lapsed');
        $this->knight($lapsed, 19);
        $this->signIns($lapsed, 2);

        $revoked = $this->player('revoked');
        $this->knight($revoked, 17, 1);
        $this->signIns($revoked, 6);

        $notKnight = $this->player('notknight');
        $this->signIns($notKnight, 6);

        $suspended = $this->player('suspended');
        $this->knight($suspended, 20);
        $this->signIns($suspended, 6);
        $this->fixture->insertDues($suspended, $this->park, $this->kingdom);
        $this->fixture->setPlayerState($suspended, 1, 1);

        $by = $this->rosterById($admin);

        $this->assertArrayHasKey($active, $by);
        $this->assertTrue($by[$active]['Resident']);
        $this->assertSame(6, $by[$active]['SignIns']);
        $this->assertTrue($by[$active]['DuesPaid']);
        $this->assertNotNull($by[$active]['DuesUntil']);
        $this->assertTrue($by[$active]['Eligible'], implode(' ', $by[$active]['Reasons']));
        $this->assertSame([17], array_column($by[$active]['Orders'], 'AwardId'));
        $this->assertSame('Knight of the Flame', $by[$active]['Orders'][0]['Name']);
        $this->assertGreaterThan(0, $by[$active]['KnightMonths']);

        $this->assertArrayHasKey($lapsed, $by);
        $this->assertFalse($by[$lapsed]['Eligible']);
        $this->assertGreaterThanOrEqual(2, count($by[$lapsed]['Reasons']), 'too few sign-ins and no dues');

        $this->assertArrayNotHasKey($revoked, $by, 'a revoked knighthood is not a knighthood');
        $this->assertArrayNotHasKey($notKnight, $by);

        $this->assertArrayNotHasKey($suspended, $by, 'suspended players are suppressed');
    }

    public function testRosterSummaryCountsEachOrder(): void
    {
        $admin = $this->orkAdmin();
        $flame = $this->player('flame');
        $this->knight($flame, 17);
        $serpent = $this->player('serpent');
        $this->knight($serpent, 19);

        $all = $this->circle->roster($admin, $this->kingdom);
        $this->assertSame(0, $all['Status']);
        $this->assertSame(array_keys(KnightCircle::ORDERS), array_keys($all['Summary']['ByOrder']));
        foreach ([17, 19] as $order) {
            $holders = array_filter($all['Knights'], fn ($k) => in_array($order, array_column($k['Orders'], 'AwardId'), true));
            $this->assertSame(count($holders), $all['Summary']['ByOrder'][$order]['Count']);
        }
        $this->assertGreaterThanOrEqual(1, $all['Summary']['ByOrder'][19]['Count']);
        $this->assertArrayHasKey('WindowStart', $all);
        $this->assertSame($this->circle->config($this->kingdom), $all['Config']);
    }

    public function testNonResidentKnightAppearsOnlyWithInScopeSignIns(): void
    {
        $otherPark = (int) $this->pdo->query(
            'SELECT park_id FROM ' . DB_PREFIX . "park WHERE active = 'Active' AND kingdom_id <> " . $this->kingdom . ' AND kingdom_id > 0 ORDER BY park_id LIMIT 1'
        )->fetchColumn();
        if ($otherPark <= 0) {
            $this->markTestSkipped('The sandbox needs a park in a second kingdom.');
        }
        $otherKingdom = (int) $this->pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $otherPark)->fetchColumn();
        $admin = $this->orkAdmin();

        $visitor = $this->player('visitor', $otherPark);
        $ka = $this->fixture->insertKingdomAward($otherKingdom, 17, 'KC test visitor knight');
        $this->fixture->insertAwardOn($visitor, $otherPark, $otherKingdom, $ka, 17, 0, '2020-01-01');

        $this->assertArrayNotHasKey($visitor, $this->rosterById($admin), 'no sign-ins here, not listed');

        $this->circle->bustRoster($this->kingdom);
        $this->fixture->insertAttendance($visitor, $this->park, $this->kingdom, date('Y-m-d', strtotime('-1 day')));
        $by = $this->rosterById($admin);
        $this->assertArrayHasKey($visitor, $by);
        $this->assertFalse($by[$visitor]['Resident']);
        $this->assertFalse($by[$visitor]['Eligible'], 'residence is required by default');
    }

    public function testSavingConfigBustsTheCachedRoster(): void
    {
        $admin = $this->orkAdmin();
        $mid = $this->player('cached');
        $this->knight($mid);
        $this->signIns($mid, 3);
        $this->fixture->insertDues($mid, $this->park, $this->kingdom);

        $this->assertSame(0, $this->circle->saveConfig($admin, $this->kingdom, ['min_signins' => 6])['Status']);
        $this->assertFalse($this->rosterById($admin)[$mid]['Eligible']);

        $this->assertSame(0, $this->circle->saveConfig($admin, $this->kingdom, ['min_signins' => 3])['Status']);
        $this->assertTrue($this->rosterById($admin)[$mid]['Eligible']);
    }

    public function testSignInModeCountsDistinctDaysNotRows(): void
    {
        $admin = $this->orkAdmin();
        $mid = $this->player('days');
        $this->knight($mid);
        $day = date('Y-m-d', strtotime('-2 days'));
        $this->fixture->insertAttendance($mid, $this->park, $this->kingdom, $day);
        $this->fixture->insertAttendance($mid, $this->park, $this->kingdom, $day, 900000001); // same day, second row (an event sign-in)
        $this->assertSame(0, $this->circle->saveConfig($admin, $this->kingdom, ['signin_mode' => 'days'])['Status']);
        $this->assertSame(1, $this->rosterById($admin)[$mid]['SignIns']);
    }

    /** The roster is cached: every way an award changes has to drop it, wherever the player is listed. */
    public function testAwardChangesReachTheCachedRosterAtOnce(): void
    {
        $admin = $this->orkAdmin();
        $token = $this->session($admin);
        $mid   = $this->player('stripped');
        $awardsId = $this->knight($mid);
        $player = Ork3::$Lib->player;
        $flame  = $this->kingdomAwards['knight 17'];
        $rose   = $this->fixture->insertKingdomAward($this->kingdom, 21, 'KC test rose');
        $on     = fn () => isset($this->rosterById($admin)[$mid]);
        $edit   = ['Token' => $token, 'AwardsId' => $awardsId, 'Rank' => 0, 'Date' => '2020-01-01', 'GivenById' => $admin,
                   'Note' => 'KC test', 'ParkId' => $this->park, 'KingdomId' => 0, 'EventId' => 0];

        $this->assertTrue($on());
        $player->RevokeAward(['Token' => $token, 'AwardsId' => $awardsId, 'Revocation' => 'test']);
        $this->assertFalse($on(), 'RevokeAward');
        $player->ReactivateAward(['Token' => $token, 'AwardsId' => $awardsId]);
        $this->assertTrue($on(), 'ReactivateAward');
        $player->ReconcileAward(['KingdomAwardId' => $rose] + $edit);
        $this->assertFalse($on(), 'ReconcileAward to another award');
        $player->ReconcileAward(['KingdomAwardId' => $flame] + $edit);
        $this->assertTrue($on(), 'ReconcileAward back to the knighthood');
        $player->UpdateAward(['Date' => date('Y-m-d')] + $edit);
        $this->assertSame(0, $this->rosterById($admin)[$mid]['KnightMonths'], 'UpdateAward');
        $player->RevokeAllAwards(['Token' => $token, 'MundaneId' => $mid, 'Revocation' => 'test']);
        $this->assertFalse($on(), 'RevokeAllAwards');
        $player->ReactivateAward(['Token' => $token, 'AwardsId' => $awardsId]);
        $this->assertTrue($on());
        $player->RemoveAward(['Token' => $token, 'AwardsId' => $awardsId]);
        $this->assertFalse($on(), 'RemoveAward');
    }

    public function testANewKnightReachesTheParentKingdomsAndVisitedKingdomsCachedRosters(): void
    {
        $row = $this->pdo->query(
            'SELECT parent_kingdom_id, kingdom_id FROM ' . DB_PREFIX . "kingdom WHERE parent_kingdom_id > 0 AND active = 'Active' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $this->markTestSkipped('The sandbox needs an active principality.');
        }
        $parent = (int) $row['parent_kingdom_id'];
        $admin  = $this->orkAdmin();
        $mid    = $this->player('princess');
        $this->moveHome($mid, (int) $row['kingdom_id']);
        $this->signIns($mid, 1); // at home in the principality, a visitor in $this->kingdom
        $listed = fn (int $kid) => in_array($mid, array_column($this->circle->roster($admin, $kid)['Knights'], 'MundaneId'), true);

        $this->assertFalse($listed($parent));
        $this->assertFalse($listed($this->kingdom));
        Ork3::$Lib->knightcandidate->onAwardGranted($mid, 17, $this->knight($mid));
        $this->assertTrue($listed($parent), 'the parent kingdom');
        $this->assertTrue($listed($this->kingdom), 'a kingdom they visit');
    }

    private function session(int $mid): string
    {
        $token = md5('kctest' . bin2hex(random_bytes(8)));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires) VALUES (?, ?, NOW(), NOW(), NOW() + INTERVAL 1 DAY)'
        )->execute([$mid, $token]);
        return $token;
    }
}
