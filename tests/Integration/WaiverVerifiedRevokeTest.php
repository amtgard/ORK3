<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';

/**
 * A provider-verified waiver is never revoked by an implicit Waivered=0 (a form with no file
 * to upload); only an explicit officer un-check (WaiverExplicit) revokes it.
 */
final class WaiverVerifiedRevokeTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private int $kid = 0;
    private int $park = 0;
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
        $this->kid = $this->fx->createKingdom('vr');
        $this->park = $this->fx->createPark($this->kid, 'a');
        $this->officer = $this->fx->createKingdomOfficer($this->kid, 'ko');
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires) VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR))')
            ->execute([$this->officer['mundane_id'], $this->officer['token']]);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fx)) {
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function providerWaiver(int $mid): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, provider_waiver_id, signed_at, expires_on, created_at, updated_at)'
            . " VALUES (?, ?, ?, 'smartwaiver', 'active', 'provider', ?, NOW(), NULL, NOW(), NOW())")
            ->execute([$mid, $this->kid, $this->park, 'WVFX-vr-' . $mid]);
        Waiver::recompute($mid);
    }

    private function setWaiver(int $mid, int $waivered, array $extra = []): array
    {
        return Ork3::$Lib->player->SetWaiver($extra + [
            'Token' => $this->officer['token'], 'MundaneId' => $mid, 'Waivered' => $waivered,
            'Waiver' => '', 'WaiverMimeType' => '', 'WaiverUrl' => '',
        ]);
    }

    public function testImplicitZeroKeepsTheProviderVerifiedWaiver(): void
    {
        $p = $this->fx->createPlayer($this->park, 'a', 0);
        $this->providerWaiver($p['mundane_id']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
        $this->setWaiver($p['mundane_id'], 0);
        $this->assertSame('active', $this->fx->waiverRows($p['mundane_id'])[0]['status']);
        $this->assertSame(1, $this->fx->flag($p['mundane_id']));
    }

    public function testImplicitZeroStillRetiresManualRowsButNotTheProviderOne(): void
    {
        $p = $this->fx->createPlayer($this->park, 'b', 0);
        Waiver::recordManual($this->officer['mundane_id'], $p['mundane_id'], 'officer');
        $this->providerWaiver($p['mundane_id']);
        $this->setWaiver($p['mundane_id'], 0);
        $by = [];
        foreach ($this->fx->waiverRows($p['mundane_id']) as $r) {
            $by[$r['source']] = $r['status'];
        }
        $this->assertSame('active', $by['smartwaiver']);
        $this->assertSame('revoked', $by['manual']);
    }

    public function testExplicitUncheckRevokesTheProviderVerifiedWaiver(): void
    {
        $p = $this->fx->createPlayer($this->park, 'c', 0);
        $this->providerWaiver($p['mundane_id']);
        $this->setWaiver($p['mundane_id'], 0, ['WaiverExplicit' => true]);
        $this->assertSame('revoked', $this->fx->waiverRows($p['mundane_id'])[0]['status']);
        $this->assertSame(0, $this->fx->flag($p['mundane_id']));
    }

    public function testLegacyPlayerIndexFormSendsNullWaiveredWithoutAFile(): void
    {
        $src = (string) file_get_contents(DIR_UI . 'controller/controller.Player.php');
        $this->assertStringContainsString("'Waivered' => strlen(\$w_imdata) > 0 ? 1 : null,", $src);
        $this->assertStringNotContainsString("'Waivered' => strlen(\$w_imdata),", $src);
    }

    public function testExplicitCallersDeclareIt(): void
    {
        $ajax = (string) file_get_contents(DIR_UI . 'controller/controller.PlayerAjax.php');
        $this->assertStringContainsString("'WaiverExplicit'   => isset(\$_POST['Waivered'])", $ajax);
        $admin = (string) file_get_contents(DIR_UI . 'controller/controller.Admin.php');
        $this->assertStringContainsString("'WaiverExplicit' => true", $admin);
    }
}
