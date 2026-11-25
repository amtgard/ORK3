<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * API v2 acting keys open a short-lived ork_session row per request for the
 * key's owner, labelled 'ApiKey/<prefix>' (ApiActorSession, which inserts the
 * row directly). Those rows are not devices: the per-player cap
 * (Authorization::MAX_SESSIONS_PER_USER) neither counts nor evicts them, and
 * ListSessionsForToken does not show them, so an owner who signs in while an
 * acting request is in flight loses exactly one device, never two
 * (API v2 overview 5.2).
 *
 * Runs through the real Authorize() path as the sandbox test player
 * (megiddo, as SessionCapTest does), with that player's sessions cleared
 * before and after.
 */
final class SessionCapActorSessionTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) SessionCapActorSessionTest';
    private const APP     = 'SessionCapActorSessionTestApp/1.0';
    private const ACTOR   = 'ApiKey/ork_test_f31cap';

    private Authorization $auth;
    private PDO $pdo;
    private int $mundaneId = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->auth = Ork3::$Lib->authorization;
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->mundaneId = (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . "mundane WHERE username = 'megiddo' LIMIT 1")->fetchColumn();
        $this->assertGreaterThan(0, $this->mundaneId, 'sandbox test player megiddo is missing');
        $this->assertSame(6, Authorization::MAX_SESSIONS_PER_USER);
        $this->wipe();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->mundaneId > 0) {
            $this->wipe();
        }
    }

    private function wipe(): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $this->mundaneId);
    }

    private function login(string $label): string
    {
        $r = $this->auth->Authorize([
            'UserName' => 'megiddo',
            'Password' => 'test-db-player',
            'Token'    => null,
            'Client'   => $label,
        ]);
        $this->assertSame(0, (int) $r['Status']['Status'], 'login failed: ' . json_encode($r['Status']));
        return (string) $r['Token'];
    }

    /** An acting-key row as ApiActorSession writes it; $lastSeen is a SQL expression. Returns its stored value. */
    private function seedActorRow(string $lastSeen): string
    {
        $stored = SessionTokenDigest::digest_token(md5('f31-actor-' . bin2hex(random_bytes(8))));
        $this->pdo->exec(
            'INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires, user_agent, ip) VALUES ('
            . $this->mundaneId . ", '" . $stored . "', NOW(), " . $lastSeen . ', DATE_ADD(NOW(), INTERVAL 5 MINUTE), '
            . "'" . self::ACTOR . "', '127.0.0.1')"
        );
        return $stored;
    }

    /** @return list<string> stored values of the player's rows that are not acting-key rows, oldest first */
    private function deviceRows(): array
    {
        $rs = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $this->mundaneId
            . " AND user_agent NOT LIKE 'ApiKey/%' ORDER BY session_id");
        return array_map('strval', $rs->fetchAll(PDO::FETCH_COLUMN));
    }

    private function actorRowExists(string $stored): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE token = ?');
        $stmt->execute([$stored]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /** Six device sessions, then the acting row; returns the device tokens oldest first. @return list<string> */
    private function sixDevices(): array
    {
        $tokens = [];
        for ($i = 0; $i < 6; $i++) {
            $tokens[] = $this->login(self::BROWSER);
        }
        return $tokens;
    }

    /** @return iterable<string, array{string}> */
    public static function actorRowAges(): iterable
    {
        // Oldest: plain LRU over all rows would evict it plus one device.
        yield 'acting row least recently seen' => ['DATE_SUB(NOW(), INTERVAL 1 HOUR)'];
        // Newest: LRU over all rows would keep it and evict two devices.
        yield 'acting row most recently seen' => ['DATE_ADD(NOW(), INTERVAL 1 HOUR)'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('actorRowAges')]
    public function testANewLoginEvictsExactlyOneDeviceAndLeavesTheActingRowAlone(string $lastSeen): void
    {
        $devices = $this->sixDevices();
        $actor = $this->seedActorRow($lastSeen);

        $new = $this->login(self::BROWSER);

        $live = $this->deviceRows();
        $this->assertCount(6, $live, 'the cap of six devices holds');
        $this->assertNotContains(SessionTokenDigest::digest_token($devices[0]), $live, 'exactly the oldest device is evicted');
        foreach (array_slice($devices, 1) as $token) {
            $this->assertContains(SessionTokenDigest::digest_token($token), $live, 'no second device is lost');
        }
        $this->assertContains(SessionTokenDigest::digest_token($new), $live);
        $this->assertTrue($this->actorRowExists($actor), 'the acting-key row is neither counted nor evicted');
    }

    public function testTheActingRowDoesNotPushAnAppOverTheCap(): void
    {
        $app1 = $this->login(self::APP);
        for ($i = 0; $i < 4; $i++) {
            $this->login(self::BROWSER);
        }
        $actor = $this->seedActorRow('NOW()');

        // Six devices with this login: at the cap, not over it, so the app's
        // earlier session must not be replaced because of the acting row.
        $app2 = $this->login(self::APP);
        $live = $this->deviceRows();
        $this->assertCount(6, $live);
        $this->assertContains(SessionTokenDigest::digest_token($app1), $live);
        $this->assertContains(SessionTokenDigest::digest_token($app2), $live);
        $this->assertTrue($this->actorRowExists($actor));
    }

    public function testTheActingRowIsNotListed(): void
    {
        $token = $this->login(self::BROWSER);
        $this->seedActorRow('DATE_ADD(NOW(), INTERVAL 1 HOUR)');

        $list = $this->auth->ListSessionsForToken($token);
        $this->assertCount(1, $list, 'only the device session is listed');
        $this->assertSame(self::BROWSER, $list[0]['user_agent']);
        $this->assertTrue($list[0]['current']);
        foreach ($list as $row) {
            $this->assertStringStartsNotWith('ApiKey/', $row['user_agent']);
        }
    }

    public function testALoginCannotLabelItselfAsAnActingRowToEscapeTheCap(): void
    {
        $devices = $this->sixDevices();
        $claimed = $this->login('apikey/not-really');

        $live = $this->deviceRows();
        $this->assertCount(6, $live, 'the claimed label is still a device and still counted');
        $this->assertContains(SessionTokenDigest::digest_token($claimed), $live);
        $this->assertNotContains(SessionTokenDigest::digest_token($devices[0]), $live);
        $stmt = $this->pdo->prepare('SELECT user_agent FROM ' . DB_PREFIX . 'session WHERE token = ?');
        $stmt->execute([SessionTokenDigest::digest_token($claimed)]);
        $this->assertSame('Client: apikey/not-really', (string) $stmt->fetchColumn());
    }
}
