<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Account Helper: an officer who may edit a player issues a 15-minute recovery
 * code; describe() tells the recovery page whose account the code opens. Only
 * the code's SHA-256 is stored, and a new code kills the previous one.
 */
final class AccountRecoveryTest extends TestCase
{
    private AttendanceFixture $fixture;
    private PDO $pdo;
    private int $park = 0;
    private int $otherPark = 0;
    private int $officer = 0;
    private int $otherOfficer = 0;
    private int $player = 0;
    /** @var list<int> */
    private array $players = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        require_once DIR_UI . 'model/model.AccountRecovery.php';
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = AttendanceFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $this->park = $this->fixture->firstParkId();
        $this->otherPark = (int) $this->pdo->query(
            'SELECT park_id FROM ' . DB_PREFIX . "park WHERE active = 'Active' AND park_id <> " . $this->park
            . ' ORDER BY park_id ASC LIMIT 1'
        )->fetchColumn();
        $this->assertGreaterThan(0, $this->otherPark, 'needs a second active park');
        $this->officer = $this->fixture->createParkOfficer($this->park, 'arofficer')['mundane_id'];
        $this->otherOfficer = $this->fixture->createParkOfficer($this->otherPark, 'arother')['mundane_id'];
        $this->player = $this->fixture->createPlayer($this->park, 'arplayer')['mundane_id'];
        $this->players = [$this->officer, $this->otherOfficer, $this->player];
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $ids = implode(',', array_map('intval', $this->players ?: [0]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'account_recovery WHERE mundane_id IN (' . $ids . ') OR created_by IN (' . $ids . ')');
            Legend::clearMemo();
            $this->fixture->cleanup();
        }
    }

    public function testOfficerOfPlayersParkMayIssue(): void
    {
        $this->assertTrue(AccountRecovery::mayIssue($this->officer, $this->player));
        $this->assertTrue((new Model_AccountRecovery())->may_issue($this->officer, $this->player));
        $r = AccountRecovery::issue($this->officer, $this->player);
        $this->assertSame(0, $r['Status']);
    }

    public function testOfficerOfOtherParkMayNotIssue(): void
    {
        $this->assertFalse(AccountRecovery::mayIssue($this->otherOfficer, $this->player));
        $r = AccountRecovery::issue($this->otherOfficer, $this->player);
        $this->assertSame(3, $r['Status']);
        $this->assertNotEmpty($r['Error']);
        $this->assertSame(0, $this->rowCount($this->player));
    }

    public function testNobodyMayIssueForThemselves(): void
    {
        $this->assertFalse(AccountRecovery::mayIssue($this->officer, $this->officer));
        $this->assertSame(3, AccountRecovery::issue($this->officer, $this->officer)['Status']);
        $this->assertFalse(AccountRecovery::mayIssue(0, $this->player));
    }

    public function testIssueStoresHashNotToken(): void
    {
        $r = AccountRecovery::issue($this->officer, $this->player);
        $this->assertSame(0, $r['Status']);
        $token = $r['Token'];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $token);

        $stmt = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'account_recovery WHERE mundane_id = ?');
        $stmt->execute([$this->player]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame(hash('sha256', $token), $row['token_hash']);
        $this->assertSame($this->officer, (int) $row['created_by']);
        $this->assertNull($row['used_at']);
        foreach ($row as $column => $value) {
            $this->assertNotSame($token, (string) $value, "column $column holds the raw token");
        }
    }

    public function testExpiryIsFifteenMinutes(): void
    {
        $r = AccountRecovery::issue($this->officer, $this->player);
        $this->assertSame(900, AccountRecovery::TTL_SECONDS);
        $this->assertGreaterThanOrEqual(895, $r['SecondsRemaining']);
        $this->assertLessThanOrEqual(900, $r['SecondsRemaining']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $r['ExpiresAt']);

        $d = AccountRecovery::describe($r['Token']);
        $this->assertSame(0, $d['Status']);
        $this->assertGreaterThanOrEqual(895, $d['SecondsRemaining']);
        $this->assertLessThanOrEqual(900, $d['SecondsRemaining']);
    }

    public function testNewCodeInvalidatesOldCode(): void
    {
        $old = AccountRecovery::issue($this->officer, $this->player)['Token'];
        $new = AccountRecovery::issue($this->officer, $this->player)['Token'];
        $this->assertNotSame($old, $new);
        $this->assertSame(1, AccountRecovery::describe($old)['Status']);
        $this->assertSame(0, AccountRecovery::describe($new)['Status']);
        $this->assertSame(1, $this->rowCount($this->player));
    }

    public function testDescribeReturnsPersonaAndRealName(): void
    {
        $token = AccountRecovery::issue($this->officer, $this->player)['Token'];
        $d = (new Model_AccountRecovery())->describe($token);
        $this->assertSame(0, $d['Status']);
        $this->assertSame($this->player, $d['MundaneId']);
        $this->assertSame($this->fixture->fetchPersona($this->player), $d['Persona']);
        $this->assertSame('Test arplayer', $d['RealName']);
        $stmt = $this->pdo->prepare('SELECT username, email FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $stmt->execute([$this->player]);
        $m = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($m['username'], $d['UserName']);
        $this->assertSame($m['email'], $d['Email']);
    }

    public function testDescribeRejectsExpired(): void
    {
        $token = AccountRecovery::issue($this->officer, $this->player)['Token'];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'account_recovery SET expires_at = ? WHERE token_hash = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), hash('sha256', $token)]);
        $d = AccountRecovery::describe($token);
        $this->assertSame(1, $d['Status']);
        $this->assertNotEmpty($d['Error']);
        $this->assertArrayNotHasKey('Persona', $d);
    }

    public function testDescribeRejectsUsed(): void
    {
        $token = AccountRecovery::issue($this->officer, $this->player)['Token'];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'account_recovery SET used_at = ? WHERE token_hash = ?')
            ->execute([date('Y-m-d H:i:s'), hash('sha256', $token)]);
        $this->assertSame(1, AccountRecovery::describe($token)['Status']);
    }

    public function testDescribeRejectsWhenIssuerLostAuthority(): void
    {
        $token = AccountRecovery::issue($this->officer, $this->player)['Token'];
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ?')->execute([$this->officer]);
        $this->assertSame(1, AccountRecovery::describe($token)['Status']);
    }

    public function testDescribeRejectsGarbage(): void
    {
        $valid = AccountRecovery::issue($this->officer, $this->player)['Token'];
        foreach (['', substr($valid, 0, 47), str_repeat('z', 48), str_repeat('0', 48), strtoupper($valid) . 'x'] as $bad) {
            $d = AccountRecovery::describe($bad);
            $this->assertSame(1, $d['Status'], 'accepted: ' . var_export($bad, true));
            $this->assertNotEmpty($d['Error']);
        }
    }

    public function testLegendTargetRefused(): void
    {
        $token = AccountRecovery::issue($this->officer, $this->player)['Token'];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1, legend_year = 2020 WHERE mundane_id = ?')
            ->execute([$this->player]);
        Legend::clearMemo();
        $this->assertFalse(AccountRecovery::mayIssue($this->officer, $this->player));
        $this->assertSame(3, AccountRecovery::issue($this->officer, $this->player)['Status']);
        $this->assertSame(1, AccountRecovery::describe($token)['Status']);
    }

    private function rowCount(int $mundaneId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'account_recovery WHERE mundane_id = ?');
        $stmt->execute([$mundaneId]);

        return (int) $stmt->fetchColumn();
    }
}
