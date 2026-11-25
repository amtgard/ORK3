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

    /** @return list<string> stored values of the player's rows that are not acting-key rows (byte-exact prefix), oldest first */
    private function deviceRows(): array
    {
        $rs = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $this->mundaneId
            . " AND user_agent NOT LIKE BINARY 'ApiKey/%' ORDER BY session_id");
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

    /**
     * Labels the case- and accent-insensitive column collation folds onto
     * 'ApiKey/' (so a plain LIKE would match them) but which are not the
     * actor prefix byte for byte, and which stripos() does not reserve.
     *
     * @return iterable<string, array{string}>
     */
    public static function lookAlikeLabels(): iterable
    {
        yield 'accented A' => ["\u{00C0}piKey/x"];
        yield 'dotless i' => ["Ap\u{0131}Key/x"];
        yield 'full-width' => ["\u{FF21}\u{FF50}\u{FF49}\u{FF2B}\u{FF45}\u{FF59}/x"];
    }

    private function storedLabel(string $token): string
    {
        $stmt = $this->pdo->prepare('SELECT user_agent FROM ' . DB_PREFIX . 'session WHERE token = ?');
        $stmt->execute([SessionTokenDigest::digest_token($token)]);
        return (string) $stmt->fetchColumn();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lookAlikeLabels')]
    public function testALookAlikeLabelIsCountedAndEvictedLikeAnyDevice(string $label): void
    {
        $lookAlikes = [];
        for ($i = 0; $i < 6; $i++) {
            $lookAlikes[] = $this->login($label);
        }
        $this->assertSame($label, $this->storedLabel($lookAlikes[0]), 'stored as given: it is not the actor prefix');
        $actor = $this->seedActorRow('DATE_SUB(NOW(), INTERVAL 1 HOUR)');

        $new = $this->login(self::BROWSER);

        $live = $this->deviceRows();
        $this->assertCount(6, $live, 'the look-alike sessions count toward the cap');
        $this->assertNotContains(SessionTokenDigest::digest_token($lookAlikes[0]), $live, 'and the oldest one is evicted');
        $this->assertContains(SessionTokenDigest::digest_token($new), $live);
        $this->assertTrue($this->actorRowExists($actor), 'the real acting-key row is still excluded and kept');
        $this->assertSame(7, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $this->mundaneId)->fetchColumn(), 'six devices plus the acting row, nothing hidden');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lookAlikeLabels')]
    public function testALookAlikeLabelIsListedAndTheRealActingRowIsNot(string $label): void
    {
        $token = $this->login($label);
        $this->seedActorRow('DATE_ADD(NOW(), INTERVAL 1 HOUR)');

        $list = $this->auth->ListSessionsForToken($token);
        $this->assertCount(1, $list, 'the look-alike session is listed; the acting row is not');
        $this->assertSame($label, $list[0]['user_agent']);
        $this->assertTrue($list[0]['current']);
    }

    /**
     * Control for the cases above: in the production collation
     * (utf8mb3_general_ci) and the sandbox one (utf8mb3_uca1400_ai_ci) a plain
     * LIKE folds some of these labels onto 'ApiKey/' (each label in at least
     * one of them), while the byte-exact predicate the cap uses excludes only
     * the real prefix.
     */
    public function testThePlainLikeFoldsLookAlikesButTheByteExactPredicateDoesNot(): void
    {
        $labels = array_map(static fn (array $row): string => $row[0], iterator_to_array(self::lookAlikeLabels()));
        $folded = array_fill_keys($labels, false);
        foreach (['utf8mb3_general_ci', 'utf8mb3_uca1400_ai_ci'] as $collation) {
            $this->pdo->exec('DROP TEMPORARY TABLE IF EXISTS f31_label_probe');
            $this->pdo->exec('CREATE TEMPORARY TABLE f31_label_probe (user_agent VARCHAR(255) NOT NULL) DEFAULT CHARSET=utf8mb3 COLLATE=' . $collation);
            $insert = $this->pdo->prepare('INSERT INTO f31_label_probe (user_agent) VALUES (?)');
            foreach (array_merge($labels, [self::ACTOR]) as $label) {
                $insert->execute([$label]);
            }
            $rows = $this->pdo->query("SELECT user_agent, user_agent LIKE 'ApiKey/%' AS plain, user_agent NOT LIKE BINARY 'ApiKey/%' AS device FROM f31_label_probe")
                ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if ($row['user_agent'] === self::ACTOR) {
                    $this->assertSame(0, (int) $row['device'], $collation . ': the real prefix is excluded');
                    continue;
                }
                $this->assertSame(1, (int) $row['device'], $collation . ': a look-alike is a device');
                $folded[$row['user_agent']] = $folded[$row['user_agent']] || (int) $row['plain'] === 1;
            }
            $this->pdo->exec('DROP TEMPORARY TABLE f31_label_probe');
        }
        foreach ($folded as $label => $isFolded) {
            $this->assertTrue($isFolded, $label . ' folds onto the prefix under at least one collation, so the case is meaningful');
        }
    }
}
