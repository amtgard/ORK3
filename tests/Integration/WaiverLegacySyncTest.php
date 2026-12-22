<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';

/** Package 5: every legacy `waivered` writer in class.Player.php goes through the Waiver domain class. */
final class WaiverLegacySyncTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC';

    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
    private int $park2 = 0;
    /** @var array{mundane_id:int,token:string,park_id:int,kingdom_id:int} */
    private array $officer;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->kid = $this->fx->createKingdom('ls');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->park2 = $this->fx->createPark($this->kid, 'b');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires) VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR))')
            ->execute([$this->officer['mundane_id'], $this->officer['token']]);
        // MovePlayer / CreatePlayer / ResetWaivers want create-level authority.
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, 0, ?, 0, 0, \'create\')')
            ->execute([$this->officer['mundane_id'], $this->kid]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, 0, 0, 0, \'edit\')')
            ->execute([$this->officer['mundane_id'], $this->park]);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function setWaiver(int $mid, int $waivered, array $extra = []): array
    {
        return Ork3::$Lib->player->SetWaiver($extra + [
            'Token' => $this->officer['token'], 'MundaneId' => $mid, 'Waivered' => $waivered,
            'Waiver' => '', 'WaiverMimeType' => '', 'WaiverUrl' => '',
        ]);
    }

    private function cfg(string $mode, string $policy = 'keep'): void
    {
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, park_move_policy, created_at, updated_at) VALUES ({$this->kid}, '$mode', '$policy', NOW(), NOW())");
    }

    private function active(int $mid): int
    {
        return count(array_filter($this->fx->waiverRows($mid), fn ($r) => $r['status'] === 'active'));
    }

    public function testSetWaiverSameValueIsNoOp(): void
    {
        $p = $this->fx->createPlayer($this->park, 'a', 0);
        $r = $this->setWaiver($p['mundane_id'], 0);
        $this->assertSame(0, $r['Status']);
        $this->assertSame([], $this->fx->waiverRows($p['mundane_id']));
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
    }

    public function testSetWaiverCheckCreatesManualRow(): void
    {
        $p = $this->fx->createPlayer($this->park, 'b', 0);
        $this->setWaiver($p['mundane_id'], 1);
        $rows = $this->fx->waiverRows($p['mundane_id']);
        $this->assertCount(1, $rows);
        $this->assertSame('manual', $rows[0]['source']);
        $this->assertSame('active', $rows[0]['status']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
    }

    public function testSetWaiverUncheckRevokes(): void
    {
        $p = $this->fx->createPlayer($this->park, 'c', 0);
        $this->setWaiver($p['mundane_id'], 1);
        $this->setWaiver($p['mundane_id'], 0);
        $this->assertSame(0, $this->active($p['mundane_id']));
        $this->assertSame('revoked', $this->fx->waiverRows($p['mundane_id'])[0]['status']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
    }

    public function testSetWaiverUploadAlwaysCreatesUploadRow(): void
    {
        $p = $this->fx->createPlayer($this->park, 'd', 0);
        $up = ['Waiver' => self::PNG, 'WaiverMimeType' => 'image/png'];
        $this->setWaiver($p['mundane_id'], 1, $up);
        $this->setWaiver($p['mundane_id'], 1, $up);
        $rows = $this->fx->waiverRows($p['mundane_id']);
        $this->assertCount(2, $rows);
        $this->assertSame('upload', $rows[0]['confirm_method']);
        $this->assertSame('upload', $rows[1]['confirm_method']);
        $this->assertSame(1, $this->active($p['mundane_id']));
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        foreach (['png', 'jpg'] as $ext) {
            @unlink(DIR_WAIVERS . sprintf('%06d.%s', $p['mundane_id'], $ext));
        }
    }

    private function updatePlayer(int $mid, int $waivered): array
    {
        $keys = ['GivenName', 'Surname', 'OtherName', 'UserName', 'Persona', 'Email', 'Password', 'Restricted', 'Active',
            'HasImage', 'Image', 'ImageMimeType', 'Heraldry', 'HeraldryMimeType', 'PronounId', 'PronounCustom',
            'Waiver', 'WaiverMimeType', 'ReeveQualified', 'ReeveQualifiedUntil', 'CorporaQualified', 'CorporaQualifiedUntil',
            'Suspended', 'SuspendedAt', 'SuspendedUntil', 'Suspension', 'SuspendedById', 'ParkId', 'KingdomId'];
        $req = array_fill_keys($keys, null);
        $req['Token'] = $this->officer['token'];
        $req['MundaneId'] = $mid;
        $req['Waivered'] = $waivered;
        $req['Waiver'] = '';
        $req['WaiverMimeType'] = '';

        return Ork3::$Lib->player->UpdatePlayer($req);
    }

    public function testUpdatePlayerRepostOfFlagDoesNotMintWaiver(): void
    {
        $p = $this->fx->createPlayer($this->park, 'e', 0);
        $this->updatePlayer($p['mundane_id'], 1);
        $this->updatePlayer($p['mundane_id'], 1);
        $this->assertCount(1, $this->fx->waiverRows($p['mundane_id']));
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
    }

    public function testCreatePlayerWaiveredCreatesManualRow(): void
    {
        $r = Ork3::$Lib->player->CreatePlayer([
            'Token' => $this->officer['token'], 'ParkId' => $this->park, 'GivenName' => 'Wv', 'Surname' => 'Fx',
            'OtherName' => '', 'UserName' => 'wvfx_cp_' . bin2hex(random_bytes(3)), 'Persona' => 'WVFX cp ' . bin2hex(random_bytes(2)),
            'Email' => 'wvfx_cp@example.test', 'Password' => 'Passw0rd!x', 'Restricted' => 0, 'Waivered' => 1,
            'Waiver' => '', 'WaiverMimeType' => '', 'HasImage' => 0, 'Image' => '', 'ImageMimeType' => '',
            'Heraldry' => '', 'HeraldryMimeType' => '', 'IsActive' => 1, 'PronounId' => 0, 'PronounCustom' => '',
        ]);
        $this->assertSame(0, $r['Status']['Status'] ?? $r['Status'], print_r($r, true));
        $mid = (int) ($r['Detail'] ?? 0);
        $this->assertGreaterThan(0, $mid);
        $rows = $this->fx->waiverRows($mid);
        $this->assertCount(1, $rows);
        $this->assertSame('officer', $rows[0]['confirm_method']);
        $this->assertSame(1, $this->fx->flag($mid));
        foreach (['waiver', 'mundane_design', 'mundane'] as $t) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . $t . ' WHERE mundane_id = ' . $mid);
        }
        $this->pdo->exec("DELETE FROM " . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id = $mid");
    }

    private function move(int $mid, int $parkId): array
    {
        return Ork3::$Lib->player->MovePlayer(['Token' => $this->officer['token'], 'MundaneId' => $mid, 'ParkId' => $parkId, 'Waivered' => 0]);
    }

    public function testMovePlayerSameKingdomKeepsWithConfigRow(): void
    {
        $this->cfg('manual', 'keep');
        $p = $this->fx->createPlayer($this->park, 'f', 0);
        $this->setWaiver($p['mundane_id'], 1);
        $this->assertSame(0, $this->move($p['mundane_id'], $this->park2)['Status']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        $this->assertSame(1, $this->active($p['mundane_id']));
    }

    public function testMovePlayerSameKingdomKeepsWithoutConfigRow(): void
    {
        $p = $this->fx->createPlayer($this->park, 'g', 0);
        $this->setWaiver($p['mundane_id'], 1);
        $this->assertSame(0, $this->move($p['mundane_id'], $this->park2)['Status']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        $this->assertSame(1, $this->active($p['mundane_id']));
    }

    public function testMovePlayerSameKingdomClearsWhenPolicyIsClear(): void
    {
        $this->cfg('manual', 'clear');
        $p = $this->fx->createPlayer($this->park, 'g2', 0);
        $this->setWaiver($p['mundane_id'], 1);
        $this->assertSame(0, $this->move($p['mundane_id'], $this->park2)['Status']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $this->assertSame(0, $this->active($p['mundane_id']));
    }

    public function testMovePlayerCrossKingdomUnwaivers(): void
    {
        $kid2 = $this->fx->createKingdom('ls2');
        $other = $this->fx->createPark($kid2, 'x');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, 0, 0, 0, \'create\')')
            ->execute([$this->officer['mundane_id'], $other]);
        $this->cfg('manual', 'keep');
        $p = $this->fx->createPlayer($this->park, 'h', 0);
        $this->setWaiver($p['mundane_id'], 1);
        $this->assertSame(0, $this->move($p['mundane_id'], $other)['Status']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
        $rows = $this->fx->waiverRows($p['mundane_id']);
        $this->assertSame('active', $rows[0]['status']);
        $this->assertSame($this->kid, (int) $rows[0]['kingdom_id']);
    }

    public function testMovePlayerLegacyFlagWithoutRowsSelfHealsInOldKingdom(): void
    {
        $kid2 = $this->fx->createKingdom('ls3');
        $other = $this->fx->createPark($kid2, 'y');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, 0, 0, 0, \'create\')')
            ->execute([$this->officer['mundane_id'], $other]);
        $p = $this->fx->createPlayer($this->park, 'i', 1);
        $this->assertSame(0, $this->move($p['mundane_id'], $other)['Status']);
        $rows = $this->fx->waiverRows($p['mundane_id']);
        $this->assertCount(1, $rows);
        $this->assertSame('legacy', $rows[0]['source']);
        $this->assertSame($this->kid, (int) $rows[0]['kingdom_id']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
    }

    public function testResetWaiversExpiresRowsAndClearsFlagsExceptLegends(): void
    {
        $a = $this->fx->createPlayer($this->park, 'j', 0);
        $b = $this->fx->createPlayer($this->park, 'k', 0);
        $this->setWaiver($a['mundane_id'], 1);
        $this->setWaiver($b['mundane_id'], 1);
        $this->fx->setLegend($b['mundane_id']);
        $r = Ork3::$Lib->player->ResetWaivers(['Token' => $this->officer['token'], 'KingdomId' => $this->kid]);
        $this->assertSame(0, $r['Status']);
        $rows = $this->fx->waiverRows($a['mundane_id']);
        $this->assertSame('expired', $rows[0]['status']);
        $this->assertSame('bulk_expire', $rows[0]['status_reason']);
        $this->assertSame(0, $this->fx->flag($a['mundane_id']));
        $this->assertSame(1, $this->fx->flag($b['mundane_id']));
        $this->assertSame('active', $this->fx->waiverRows($b['mundane_id'])[0]['status']);
        $audit = $this->pdo->query("SELECT prior_state FROM " . DB_PREFIX . "danger_audit WHERE entity_id = {$this->kid} AND method_call LIKE '%ResetWaivers' ORDER BY danger_audit_id DESC LIMIT 1")->fetchColumn();
        $this->assertStringContainsString('expired_waiver_ids', (string) $audit);
        $this->pdo->exec("DELETE FROM " . DB_PREFIX . "danger_audit WHERE entity_id = {$this->kid} AND method_call LIKE '%ResetWaivers'");
    }

    public function testMergePlayerRepointsWaivers(): void
    {
        $from = $this->fx->createPlayer($this->park, 'l', 0);
        $to = $this->fx->createPlayer($this->park, 'm', 0);
        $this->setWaiver($from['mundane_id'], 1);
        $r = Ork3::$Lib->player->MergePlayer(['Token' => $this->officer['token'], 'FromMundaneId' => $from['mundane_id'], 'ToMundaneId' => $to['mundane_id']]);
        $this->assertSame(0, $r['Status'], print_r($r, true));
        $this->assertCount(1, $this->fx->waiverRows($to['mundane_id']));
        $this->assertSame(1, $this->fx->flag($to['mundane_id']));
        $this->assertSame([], $this->fx->waiverRows($from['mundane_id']));
    }

    public function testFlagAlwaysEqualsRecompute(): void
    {
        $p = $this->fx->createPlayer($this->park, 'n', 0);
        foreach ([1, 1, 0, 1, 0] as $v) {
            $this->setWaiver($p['mundane_id'], $v);
            $this->assertSame(Waiver::recompute($p['mundane_id']), $this->fx->flag($p['mundane_id']));
        }
    }

    // ---- Round 2: waiver_expires and the yapo hazards -------------------------------------------

    /** A player whose active row (and cached flag/date) lapsed the given number of days ago. */
    private function lapsedPlayer(string $name, int $daysAgo = 1): array
    {
        $p = $this->fx->createPlayer($this->park, $name, 1, date('Y-m-d', strtotime("-$daysAgo days")));
        $this->insertActiveRow($p['mundane_id'], date('Y-m-d', strtotime("-$daysAgo days")));
        return $p;
    }

    private function insertActiveRow(int $mid, ?string $expiresOn): void
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on, created_by, created_at, updated_at)'
            . ' VALUES (?, ?, ?, \'manual\', \'active\', \'officer\', ?, ?, 0, ?, ?)'
        )->execute([$mid, $this->kid, $this->park, $now, $expiresOn, $now, $now]);
    }

    /** @return array{0:int,1:?string} the stored pair */
    private function pair(int $mid): array
    {
        return [$this->fx->flag($mid), $this->fx->waiverExpires($mid)];
    }

    public function testOfficerRepostForLapsedPlayerMintsNewRowWithFreshDate(): void
    {
        $this->cfg('manual');  // mode 'none' never dates a row
        $p = $this->lapsedPlayer('lp1');
        $this->updatePlayer($p['mundane_id'], 1);
        $manual = array_filter($this->fx->waiverRows($p['mundane_id']), fn ($r) => $r['status'] === 'active' && $r['source'] === 'manual' && $r['expires_on'] === date('Y-m-d', strtotime('+365 days')));
        $this->assertCount(1, $manual);
        $this->assertSame([1, date('Y-m-d', strtotime('+365 days'))], $this->pair($p['mundane_id']));
    }

    public function testNeverExpireKingdomLeavesNullDateAfterYapoSave(): void
    {
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_config (kingdom_id, mode, expire_days, created_at, updated_at) VALUES ({$this->kid}, 'manual', NULL, NOW(), NOW())");
        $p = $this->lapsedPlayer('lp2', 5);
        $this->updatePlayer($p['mundane_id'], 1);
        $this->assertSame([1, null], $this->pair($p['mundane_id']));
    }

    public function testOfficerPostingZeroForLapsedPlayerRevokesNothing(): void
    {
        $p = $this->lapsedPlayer('lp3');
        $this->updatePlayer($p['mundane_id'], 0);
        foreach ($this->fx->waiverRows($p['mundane_id']) as $r) {
            $this->assertNotSame('revoked', $r['status']);
        }
        $this->assertSame([0, null], $this->pair($p['mundane_id']));
    }

    public function testMoveLeavesThePairEqualToRecompute(): void
    {
        $kid2 = $this->fx->createKingdom('ls4');
        $other = $this->fx->createPark($kid2, 'z');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, 0, 0, 0, \'create\')')
            ->execute([$this->officer['mundane_id'], $other]);
        $exp = date('Y-m-d', strtotime('+30 days'));
        $cases = ['keep' => $this->park2, 'clear' => $this->park2, 'cross' => $other];
        foreach ($cases as $policy => $dest) {
            $p = $this->fx->createPlayer($this->park, 'mv' . $policy, 1, $exp);
            $this->insertActiveRow($p['mundane_id'], $exp);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$this->kid}");
            $this->cfg('manual', $policy === 'clear' ? 'clear' : 'keep');
            $this->assertSame(0, $this->move($p['mundane_id'], $dest)['Status']);
            $stored = $this->pair($p['mundane_id']);
            Waiver::recompute($p['mundane_id']);
            $this->assertSame($stored, $this->pair($p['mundane_id']), "after move ($policy)");
        }
        $keepP = $this->fx->createPlayer($this->park, 'mvk2', 1, $exp);
        $this->insertActiveRow($keepP['mundane_id'], $exp);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$this->kid}");
        $this->cfg('manual', 'keep');
        $this->move($keepP['mundane_id'], $this->park2);
        $this->assertSame([1, $exp], $this->pair($keepP['mundane_id']));
    }

    public function testResetWaiversClearsBothColumns(): void
    {
        $p = $this->fx->createPlayer($this->park, 'rs', 1, date('Y-m-d', strtotime('+30 days')));
        $this->insertActiveRow($p['mundane_id'], date('Y-m-d', strtotime('+30 days')));
        $this->assertSame(0, Ork3::$Lib->player->ResetWaivers(['Token' => $this->officer['token'], 'KingdomId' => $this->kid])['Status']);
        $this->assertSame([0, null], $this->pair($p['mundane_id']));
        $this->pdo->exec("DELETE FROM " . DB_PREFIX . "danger_audit WHERE entity_id = {$this->kid} AND method_call LIKE '%ResetWaivers'");
    }

    public function testUnrelatedUpdatePlayerSaveKeepsTheDate(): void
    {
        $exp = date('Y-m-d', strtotime('+40 days'));
        $p = $this->fx->createPlayer($this->park, 'un', 1, $exp);
        $this->insertActiveRow($p['mundane_id'], $exp);
        $this->updatePlayer($p['mundane_id'], 1);
        $this->assertSame([1, $exp], $this->pair($p['mundane_id']));
        $this->assertCount(1, $this->fx->waiverRows($p['mundane_id']));
    }
}
