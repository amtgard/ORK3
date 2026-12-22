<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/WaiverFixture.php';
require_once __DIR__ . '/../Support/FakeWaiverProvider.php';

/**
 * Up to 23 kingdoms each run their own SmartWaiver / WaiverForever account. Nothing one kingdom's account,
 * key, webhook, budget or waiver ids do may touch another kingdom.
 */
final class WaiverMultiKingdomTest extends TestCase
{
    private WaiverFixture $fx;
    private PDO $pdo;
    private FakeWaiverProvider $sw;
    private FakeWaiverForeverProvider $wf;
    /** @var array<string,array{kid:int,park:int,officer:array,player:array,mode:string,tpl:string,key:string}> */
    private array $k = [];
    private int $seq = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        WaiverProviders::reset();
        $this->sw = new FakeWaiverProvider();
        $this->wf = new FakeWaiverForeverProvider();
        WaiverProviders::override('smartwaiver', $this->sw);
        WaiverProviders::override('waiverforever', $this->wf);
        Waiver::$pollThrottleSeconds = 0;
        $this->fx = WaiverFixture::create();
        $this->pdo = $this->fx->pdo();
        $this->addKingdom('A1', 'smartwaiver', 'tplA1', 'key-A1-AAAAAA1111');
        $this->addKingdom('A2', 'smartwaiver', 'tplA2', 'key-A2-BBBBBB2222');
        $this->addKingdom('B1', 'waiverforever', 'tplB1', 'key-B1-CCCCCC3333');
        $this->addKingdom('B2', 'waiverforever', 'tplB2', 'key-B2-DDDDDD4444');
    }

    protected function tearDown(): void
    {
        WaiverProviders::reset();
        Waiver::$pollThrottleSeconds = 25;
        if (isset($this->fx)) {
            foreach ($this->k as $e) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "waiver_rate WHERE scope_key LIKE 'k:{$e['kid']}:%'");
            }
            Legend::clearMemo();
            $this->fx->cleanup();
        }
    }

    private function addKingdom(string $name, string $mode, string $tpl, string $key): void
    {
        $kid = $this->fx->createKingdom($name);
        $park = $this->fx->createPark($kid, 'a');
        $officer = $this->fx->createKingdomOfficer($kid, 'ko');
        $player = $this->fx->createPlayer($park, 'pl');
        $r = Waiver::saveConfig($officer['mundane_id'], $kid, [
            'Mode' => $mode, 'ExpireDays' => 365, 'ParkMovePolicy' => 'keep',
            'Settings' => ['api_key' => $key, 'template_id' => $tpl],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->k[$name] = ['kid' => $kid, 'park' => $park, 'officer' => $officer, 'player' => $player, 'mode' => $mode, 'tpl' => $tpl, 'key' => $key];
    }

    private function fake(string $mode): FakeWaiverProvider|FakeWaiverForeverProvider
    {
        return $mode === 'smartwaiver' ? $this->sw : $this->wf;
    }

    /** Begin signing for a player and return the reference handed to the provider. */
    private function reference(string $name, ?int $mid = null): string
    {
        $e = $this->k[$name];
        $r = Waiver::beginSigning($mid ?? $e['player']['mundane_id'], 'profile');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $calls = array_values(array_filter($this->fake($e['mode'])->calls, static fn ($c) => $c[0] === 'beginSigning'));

        return (string) end($calls)[1][3]['Reference'];
    }

    private function sw(string $name, ?string $ref, string $id, array $o = []): SignedWaiver
    {
        return new SignedWaiver(
            providerWaiverId: $id,
            templateId: $o['tpl'] ?? $this->k[$name]['tpl'],
            reference: $ref,
            signedAt: date('Y-m-d H:i:s'),
            state: $o['state'] ?? SignedWaiver::ACCEPTED,
            signerName: 'Signer',
        );
    }

    private function row(int $mid): ?array
    {
        $rows = $this->fx->waiverRows($mid);

        return $rows[0] ?? null;
    }

    public function testSameProviderWaiverIdCreatesSeparateRowsPerKingdom(): void
    {
        $refA = $this->reference('A1');
        $refB = $this->reference('A2');
        $a = Waiver::ingest($this->k['A1']['kid'], $this->sw('A1', $refA, 'DUP1'), 'webhook');
        $b = Waiver::ingest($this->k['A2']['kid'], $this->sw('A2', $refB, 'DUP1'), 'webhook');
        $this->assertSame('created', $a['Result']);
        $this->assertSame('created', $b['Result']);
        $this->assertNotSame($a['WaiverId'], $b['WaiverId']);
        $rowA = $this->row($this->k['A1']['player']['mundane_id']);
        $rowB = $this->row($this->k['A2']['player']['mundane_id']);
        $this->assertSame($a['WaiverId'], (int) $rowA['waiver_id']);
        $this->assertSame($b['WaiverId'], (int) $rowB['waiver_id']);
        $this->assertSame($this->k['A1']['kid'], (int) $rowA['kingdom_id']);
        $this->assertSame($this->k['A2']['kid'], (int) $rowB['kingdom_id']);
        $this->assertSame('active', $rowA['status']);
        $this->assertSame(1, $this->fx->flag($this->k['A1']['player']['mundane_id']));
        $this->assertSame(1, $this->fx->flag($this->k['A2']['player']['mundane_id']));

        // Replaying either kingdom's webhook is a per-kingdom duplicate that finds that kingdom's row.
        $again = Waiver::ingest($this->k['A1']['kid'], $this->sw('A1', $refA, 'DUP1'), 'sweep');
        $this->assertSame('duplicate', $again['Result']);
        $this->assertSame($a['WaiverId'], $again['WaiverId']);

        // The same holds across the two WaiverForever kingdoms.
        $rb1 = $this->reference('B1');
        $rb2 = $this->reference('B2');
        $x = Waiver::ingest($this->k['B1']['kid'], $this->sw('B1', $rb1, 'DUPW'), 'webhook');
        $y = Waiver::ingest($this->k['B2']['kid'], $this->sw('B2', $rb2, 'DUPW'), 'webhook');
        $this->assertSame('created', $x['Result']);
        $this->assertSame('created', $y['Result']);
        $this->assertNotSame($x['WaiverId'], $y['WaiverId']);

        // A kingdom's intent reference is never honoured by another kingdom's account.
        $cross = Waiver::ingest($this->k['A2']['kid'], $this->sw('A2', $refA, 'XK1'), 'webhook');
        $this->assertSame('rejected', $cross['Result']);
        $this->assertSame('kingdom', $cross['Reason']);
    }

    public function testRevokedStateInOneKingdomNeverTouchesTheOther(): void
    {
        $a = Waiver::ingest($this->k['A1']['kid'], $this->sw('A1', $this->reference('A1'), 'DUP2'), 'webhook');
        $b = Waiver::ingest($this->k['A2']['kid'], $this->sw('A2', $this->reference('A2'), 'DUP2'), 'webhook');
        $this->assertSame('created', $a['Result']);
        $this->assertSame('created', $b['Result']);

        $r = Waiver::ingest($this->k['A2']['kid'], $this->sw('A2', null, 'DUP2', ['state' => SignedWaiver::REVOKED]), 'sweep');
        $this->assertSame('revoked', $r['Result']);
        $this->assertSame($b['WaiverId'], $r['WaiverId']);
        $this->assertSame('revoked', $this->row($this->k['A2']['player']['mundane_id'])['status']);
        $rowA = $this->row($this->k['A1']['player']['mundane_id']);
        $this->assertSame('active', $rowA['status']);
        $this->assertSame('accepted', $rowA['provider_status']);
        $this->assertSame(1, $this->fx->flag($this->k['A1']['player']['mundane_id']));
        $this->assertSame(0, $this->fx->flag($this->k['A2']['player']['mundane_id']));
    }

    public function testWebhookTokenIsBoundToItsKingdom(): void
    {
        $a = $this->k['A1'];
        $b = $this->k['A2'];
        $rowA = $this->pdo->query('SELECT webhook_nonce FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$a['kid']}")->fetch(PDO::FETCH_ASSOC);
        $tokenA = Waiver::webhookToken('smartwaiver', $a['kid'], (int) $rowA['webhook_nonce']);
        $this->sw->webhookResult = ['Id' => 'HOOK1', 'Verified' => true, 'Waiver' => null];
        $this->sw->fetchResult = null;

        $this->sw->calls = [];
        $r = Waiver::handleWebhook('smartwaiver', $b['kid'], $tokenA, '{}', []);
        $this->assertSame('ignored', $r['Result']);
        $this->assertSame([], array_filter($this->sw->calls, static fn ($c) => $c[0] === 'parseWebhook'), 'a foreign token must be rejected before the body is parsed');
        // A's token on a WaiverForever kingdom's URL, and A's token with the wrong mode, are ignored too.
        $this->assertSame('ignored', Waiver::handleWebhook('smartwaiver', $this->k['B1']['kid'], $tokenA, '{}', [])['Result']);
        $this->assertSame('ignored', Waiver::handleWebhook('waiverforever', $a['kid'], $tokenA, '{}', [])['Result']);
        // Its own URL is accepted (parsed, then fetched with A's key).
        $this->sw->calls = [];
        Waiver::handleWebhook('smartwaiver', $a['kid'], $tokenA, '{}', []);
        $this->assertNotEmpty(array_filter($this->sw->calls, static fn ($c) => $c[0] === 'parseWebhook'));
    }

    public function testSecretsAreBoundToTheirKingdomContext(): void
    {
        $a = $this->k['A1'];
        $b = $this->k['A2'];
        $encA = (string) $this->pdo->query('SELECT secrets_enc FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$a['kid']}")->fetchColumn();
        $this->assertNotSame('', $encA);
        $this->assertStringNotContainsString($a['key'], $encA);
        $plain = SecretBox::decrypt($encA, 'kingdom:' . $a['kid']);
        $this->assertNotNull($plain);
        $this->assertStringContainsString($a['key'], $plain);
        $this->assertNull(SecretBox::decrypt($encA, 'kingdom:' . $b['kid']));
        $encB = (string) $this->pdo->query('SELECT secrets_enc FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$b['kid']}")->fetchColumn();
        $this->assertNull(SecretBox::decrypt($encB, 'kingdom:' . $a['kid']));
        $this->assertStringContainsString($b['key'], (string) SecretBox::decrypt($encB, 'kingdom:' . $b['kid']));
        // A row copied between kingdoms yields no usable secrets (so the provider is not Ready), not the other's.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "waiver_config SET secrets_enc = " . $this->pdo->quote($encA) . " WHERE kingdom_id = {$b['kid']}");
        $this->assertFalse(Waiver::getConfig($b['kid'])['Ready']);
    }

    public function testPollBudgetIsPerKingdomKey(): void
    {
        $a = $this->k['A1'];
        $b = $this->k['A2'];
        $refA = $this->reference('A1');
        $refB = $this->reference('A2');
        $ws = intdiv(time(), 60) * 60;
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "waiver_rate (scope_key, window_start, hits) VALUES ('k:{$a['kid']}:smartwaiver', $ws, 100000)"
            . ' ON DUPLICATE KEY UPDATE hits = 100000, window_start = ' . $ws);
        $this->sw->calls = [];
        Waiver::checkPending($a['player']['mundane_id']);
        $this->assertSame([], array_filter($this->sw->calls, static fn ($c) => $c[0] === 'findByReference'), 'A is out of budget');
        Waiver::checkPending($b['player']['mundane_id']);
        $found = array_values(array_filter($this->sw->calls, static fn ($c) => $c[0] === 'findByReference'));
        $this->assertCount(1, $found, 'B still has its own budget');
        $this->assertSame($refB, $found[0][1][0]);
        $this->assertNotSame($refA, $refB);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "waiver_rate WHERE scope_key = 'k:{$b['kid']}:smartwaiver'")->fetchColumn());
    }

    public function testReconcileAllCoversEveryKingdomAndSurvivesOneFailing(): void
    {
        $this->sw->throwOnList = new RuntimeException('HTTP 500 from provider key ' . $this->k['A1']['key']);
        $report = Waiver::reconcileAll(time());
        $by = [];
        foreach ($report as $r) {
            $by[$r['KingdomId']] = $r;
        }
        foreach ($this->k as $name => $e) {
            $this->assertArrayHasKey($e['kid'], $by, "$name was reconciled");
            $this->assertSame($e['mode'], $by[$e['kid']]['Mode']);
        }
        // Both SmartWaiver kingdoms hit the throwing provider; they are reported, not fatal, and the key is scrubbed.
        foreach (['A1', 'A2'] as $n) {
            $this->assertNotNull($by[$this->k[$n]['kid']]['Error']);
        }
        $this->assertStringNotContainsString($this->k['A1']['key'], (string) $by[$this->k['A1']['kid']]['Error']);
        // The WaiverForever kingdoms ran clean after them.
        foreach (['B1', 'B2'] as $n) {
            $this->assertNull($by[$this->k[$n]['kid']]['Error']);
        }
        $this->assertNotNull(Waiver::getConfig($this->k['A1']['kid'])['LastError']);
        $this->assertNull(Waiver::getConfig($this->k['B1']['kid'])['LastError']);
        $this->assertNotNull($this->pdo->query('SELECT last_sync_at FROM ' . DB_PREFIX . "waiver_config WHERE kingdom_id = {$this->k['B2']['kid']}")->fetchColumn());
    }

    public function testPrincipalityInheritsParentOrUsesItsOwnConfig(): void
    {
        $parent = $this->k['A1'];
        $pk = $this->fx->createKingdom('prin', $parent['kid']);
        $pPark = $this->fx->createPark($pk, 'a');
        $pPlayer = $this->fx->createPlayer($pPark, 'pp');
        $pOfficer = $this->fx->createKingdomOfficer($pk, 'ko');

        $cfg = Waiver::getConfig($pk);
        $this->assertSame($parent['kid'], $cfg['OwnerKingdomId']);
        $this->assertTrue($cfg['Inherited']);
        $this->assertSame('tplA1', $cfg['Settings']['template_id']);
        $ref = $this->reference('A1', $pPlayer['mundane_id']);
        $call = array_values(array_filter($this->sw->calls, static fn ($c) => $c[0] === 'beginSigning'));
        $this->assertSame($parent['key'], end($call)[1][1]['api_key']);
        $this->assertSame('tplA1', end($call)[1][0]['template_id']);
        // Its waivers are ingested by the parent's account and stay on the principality's own row.
        $r = Waiver::ingest($parent['kid'], $this->sw('A1', $ref, 'PRIN1'), 'webhook');
        $this->assertSame('created', $r['Result']);
        $this->assertSame($pk, (int) $this->row($pPlayer['mundane_id'])['kingdom_id']);
        // The parent's own dedupe sees it, a sibling kingdom's does not.
        $this->assertSame('duplicate', Waiver::ingest($parent['kid'], $this->sw('A1', null, 'PRIN1'), 'sweep')['Result']);

        // Once the principality has its own config it uses its own account and template.
        $own = Waiver::saveConfig($pOfficer['mundane_id'], $pk, [
            'Mode' => 'smartwaiver', 'ExpireDays' => 365, 'ParkMovePolicy' => 'keep',
            'Settings' => ['api_key' => 'key-PRIN-EEEEEE5555', 'template_id' => 'tplPrin'],
        ]);
        $this->assertSame(0, $own['Status'], (string) ($own['Error'] ?? ''));
        $cfg = Waiver::getConfig($pk);
        $this->assertSame($pk, $cfg['OwnerKingdomId']);
        $this->assertFalse($cfg['Inherited']);
        $pPlayer2 = $this->fx->createPlayer($pPark, 'pp2');
        $ref2 = $this->reference('A1', $pPlayer2['mundane_id']);
        $call = array_values(array_filter($this->sw->calls, static fn ($c) => $c[0] === 'beginSigning'));
        $this->assertSame('key-PRIN-EEEEEE5555', end($call)[1][1]['api_key']);
        $this->assertSame('tplPrin', end($call)[1][0]['template_id']);
        // It is its own account now: the parent's same provider id is a separate waiver, not a duplicate.
        $r2 = Waiver::ingest($pk, $this->sw('A1', $ref2, 'PRIN2', ['tpl' => 'tplPrin']), 'webhook');
        $this->assertSame('created', $r2['Result']);
        $parentRef = $this->reference('A1');
        $r3 = Waiver::ingest($parent['kid'], $this->sw('A1', $parentRef, 'PRIN2'), 'webhook');
        $this->assertSame('created', $r3['Result']);
        $this->assertNotSame($r2['WaiverId'], $r3['WaiverId']);
        $this->assertSame('active', $this->row($pPlayer['mundane_id'])['status']);
    }
}
