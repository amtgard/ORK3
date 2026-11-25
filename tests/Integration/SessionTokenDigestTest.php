<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Session tokens hashed at rest (F-31, decision U8 / D23).
 *
 * ork_session.token and the ork_mundane.token mirror store
 * SessionTokenDigest::digest_token($token); clients still receive and send
 * the same opaque 32-character token. Until the digest migration runs, a row
 * still holding the raw 32-character token is accepted and rewritten to its
 * digest on use (the transitional dual read, in the auth class only).
 *
 * Runs against the sandbox DB through the real Authorize() path as the test
 * player (megiddo, as SessionCapTest does), with that player's sessions
 * cleared before and after so counts are deterministic.
 */
final class SessionTokenDigestTest extends TestCase
{
    private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) SessionTokenDigestTest';
    private const APP     = 'SessionTokenDigestTestApp/1.0';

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
        $stmt = $this->pdo->prepare('SELECT mundane_id FROM ' . DB_PREFIX . "mundane WHERE username = 'megiddo' LIMIT 1");
        $stmt->execute();
        $this->mundaneId = (int) $stmt->fetchColumn();
        $this->assertGreaterThan(0, $this->mundaneId, 'sandbox test player megiddo is missing');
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

    private function login(string $label = self::BROWSER): string
    {
        $r = $this->auth->Authorize(array(
            'UserName' => 'megiddo',
            'Password' => 'test-db-player',
            'Token'    => null,
            'Client'   => $label,
        ));
        $this->assertSame(0, (int) $r['Status']['Status'], 'login failed: ' . json_encode($r['Status']));
        return (string) $r['Token'];
    }

    /** @return list<string> stored token values for the test player, oldest first */
    private function storedValues(): array
    {
        $rs = $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $this->mundaneId . ' ORDER BY session_id');
        return array_map('strval', $rs->fetchAll(PDO::FETCH_COLUMN));
    }

    private function sessionCount(string $stored): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE BINARY token = ?');
        $stmt->execute([$stored]);
        return (int) $stmt->fetchColumn();
    }

    private function mirror(): string
    {
        return (string) $this->pdo->query('SELECT token FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->mundaneId)->fetchColumn();
    }

    /** A session row written the pre-F-31 way: the raw token itself. */
    private function seedRawSession(): string
    {
        $raw = md5('f31-raw-' . bin2hex(random_bytes(8)));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires, user_agent, ip)
             VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY), ?, ?)'
        )->execute([$this->mundaneId, $raw, self::BROWSER, '']);
        return $raw;
    }

    public function testDigestIsLowerCaseHexSha256(): void
    {
        $this->assertSame(hash('sha256', 'abc'), SessionTokenDigest::digest_token('abc'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', SessionTokenDigest::digest_token(md5('x')));
        $method = new ReflectionMethod(SessionTokenDigest::class, 'digest_token');
        $this->assertTrue($method->isStatic());
        $this->assertSame('string', (string) $method->getReturnType());
    }

    // (a) after login the stored value is the digest and the returned token works.
    public function testLoginStoresTheDigestAndReturnsAWorkingToken(): void
    {
        $token = $this->login();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token, 'clients still get the same opaque 32-hex token');

        $digest = SessionTokenDigest::digest_token($token);
        $this->assertSame([$digest], $this->storedValues(), 'ork_session stores only the digest');
        $this->assertSame(0, $this->sessionCount($token), 'the raw token is stored nowhere in ork_session');
        $this->assertSame($digest, $this->mirror(), 'the ork_mundane.token mirror holds the digest');

        $this->assertSame($this->mundaneId, $this->auth->IsAuthorized($token));
        $this->assertSame($this->mundaneId, $this->auth->ValidateSessionByToken($token));
        $who = $this->auth->WhoAmI(array('Token' => $token));
        $this->assertSame(0, (int) $who['Status']['Status']);
        $this->assertSame(self::BROWSER, $who['Client'], 'WhoAmI finds the row by digest');
    }

    // (b) a pre-migration row works during the transition and is rewritten on use.
    public function testRawFormRowIsAcceptedAndRewrittenToItsDigestOnUse(): void
    {
        $raw = $this->seedRawSession();
        $this->assertSame(1, $this->sessionCount($raw));

        // The column collation is case-insensitive; the token is not.
        $this->assertSame(0, $this->auth->ValidateSessionByToken(strtoupper($raw)), 'only the exact bytes match');
        $this->assertSame(1, $this->sessionCount($raw), 'a refused near-match rewrites nothing');

        $this->assertSame($this->mundaneId, $this->auth->IsAuthorized($raw));
        $this->assertSame(0, $this->sessionCount($raw), 'the raw form is gone after the hit');
        $this->assertSame(1, $this->sessionCount(SessionTokenDigest::digest_token($raw)), 'rewritten to its digest');
        $this->assertSame($this->mundaneId, $this->auth->ValidateSessionByToken($raw), 'and still validates by digest');
    }

    public function testRawFormRowCanBeRotatedAndLoggedOutDuringTheTransition(): void
    {
        $raw = $this->seedRawSession();
        $r = $this->auth->Authorize(array('Token' => $raw));
        $this->assertSame(0, (int) $r['Status']['Status'], json_encode($r['Status']));
        $new = (string) $r['Token'];
        $this->assertSame([SessionTokenDigest::digest_token($new)], $this->storedValues());
        $this->assertSame(0, $this->auth->ValidateSessionByToken($raw));

        // Logout of a row never validated in this request (the Login controller
        // skips the per-request check) must still delete it, or the digest
        // migration would bring it back.
        $raw2 = $this->seedRawSession();
        $this->auth->DestroySession(array('Token' => $raw2));
        $this->assertSame(0, $this->sessionCount($raw2));
        $this->assertSame(0, $this->sessionCount(SessionTokenDigest::digest_token($raw2)));
    }

    // (d) presenting a stored digest as a token is refused everywhere.
    public function testPresentingTheStoredDigestIsRefused(): void
    {
        $token = $this->login();
        $digest = SessionTokenDigest::digest_token($token);

        foreach ([$digest, substr($digest, 0, 32), strtoupper($token)] as $presented) {
            $this->assertSame(0, $this->auth->IsAuthorized($presented));
            $this->assertSame(0, $this->auth->ValidateSessionByToken($presented));
            $this->assertNotSame(0, (int) $this->auth->WhoAmI(array('Token' => $presented))['Status']['Status']);
            $this->assertNotSame(0, (int) $this->auth->Authorize(array('Token' => $presented))['Status']['Status']);
            $this->assertSame('', $this->auth->RotateSession($presented));
            $this->assertSame(array(), $this->auth->ListSessionsForToken($presented));
            $this->assertNotSame(0, (int) $this->auth->DestroySessionsForUser(array('Token' => $presented))['Status']);
            $this->auth->DestroySession(array('Token' => $presented));
        }
        $this->assertSame([$digest], $this->storedValues(), 'nothing presented as the digest touched the session');
        $this->assertSame($this->mundaneId, $this->auth->IsAuthorized($token));
    }

    // (e) RotateSession, DestroySession, DestroySessionsForUser, ListSessionsForToken.
    public function testRotateListAndDestroyWorkWithDigests(): void
    {
        $a = $this->login();
        $b = $this->login();

        // Authorize(Token) rotates: a new raw token out, its digest stored.
        $r = $this->auth->Authorize(array('Token' => $a));
        $this->assertSame(0, (int) $r['Status']['Status'], json_encode($r['Status']));
        $a2 = (string) $r['Token'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $a2);
        $this->assertSame(0, $this->auth->IsAuthorized($a), 'the rotated-away token is dead');
        $this->assertSame($this->mundaneId, $this->auth->IsAuthorized($a2));
        $this->assertSame(SessionTokenDigest::digest_token($a2), $this->mirror(), 'the mirror follows the rotation as a digest');

        $direct = $this->auth->RotateSession($b);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $direct);
        $this->assertSame(0, $this->auth->ValidateSessionByToken($b));
        $this->assertEqualsCanonicalizing(
            [SessionTokenDigest::digest_token($a2), SessionTokenDigest::digest_token($direct)],
            $this->storedValues()
        );

        $list = $this->auth->ListSessionsForToken($a2);
        $this->assertCount(2, $list);
        $current = array_values(array_filter($list, static fn ($s) => $s['current']));
        $this->assertCount(1, $current, 'exactly one row is current');
        foreach ($list as $row) {
            $this->assertArrayNotHasKey('token', $row, 'the stored value is never returned');
        }
        $this->assertSame(
            (int) $this->pdo->query('SELECT session_id FROM ' . DB_PREFIX . "session WHERE token = '" . SessionTokenDigest::digest_token($a2) . "'")->fetchColumn(),
            $current[0]['session_id']
        );

        $c = $this->login();
        $keep = $this->auth->DestroySessionsForUser(array('Token' => $c, 'KeepCurrent' => true));
        $this->assertSame(0, (int) $keep['Status']);
        $this->assertSame([SessionTokenDigest::digest_token($c)], $this->storedValues(), 'only the current session survives');

        $this->auth->DestroySession(array('Token' => $c));
        $this->assertSame([], $this->storedValues());
        $this->assertSame('', $this->mirror(), 'logout clears the mirror matched by digest');
        $this->assertSame(0, $this->auth->IsAuthorized($c));

        $d = $this->login();
        $this->login();
        $all = $this->auth->DestroySessionsForUser(array('Token' => $d));
        $this->assertSame(0, (int) $all['Status']);
        $this->assertSame([], $this->storedValues());
        $this->assertSame(0, $this->auth->IsAuthorized($d));
    }

    // (f) eviction at the cap still invalidates the per-request memo.
    public function testEvictionAtTheCapInvalidatesTheMemo(): void
    {
        $cap = Authorization::MAX_SESSIONS_PER_USER;
        $this->assertSame(6, $cap);
        $oldest = $this->login();
        $this->assertSame($this->mundaneId, $this->auth->IsAuthorized($oldest), 'memoized');
        for ($i = 0; $i < $cap; $i++) {
            $this->login();
        }
        $this->assertCount($cap, $this->storedValues());
        $this->assertNotContains(SessionTokenDigest::digest_token($oldest), $this->storedValues());
        $this->assertSame(0, $this->auth->IsAuthorized($oldest), 'an evicted session is not served from the memo');
    }

    public function testSameAppReplacementOverTheCapInvalidatesTheMemo(): void
    {
        $cap = Authorization::MAX_SESSIONS_PER_USER;
        $app1 = $this->login(self::APP);
        $this->assertSame($this->mundaneId, $this->auth->IsAuthorized($app1), 'memoized');
        for ($i = 0; $i < $cap - 1; $i++) {
            $this->login(self::BROWSER);
        }
        $app2 = $this->login(self::APP);
        $this->assertNotContains(SessionTokenDigest::digest_token($app1), $this->storedValues());
        $this->assertContains(SessionTokenDigest::digest_token($app2), $this->storedValues());
        $this->assertSame(0, $this->auth->IsAuthorized($app1), 'a replaced app session is not served from the memo');
    }

    // (k) after the widen migration the columns fit a digest and still hold a
    // 32-character token byte for byte, so the old code path keeps working
    // between the widen migration and the code deploy.
    public function testWidenedColumnsHoldADigestAndStillRoundTripARawToken(): void
    {
        foreach (['session', 'mundane'] as $table) {
            $stmt = $this->pdo->prepare(
                'SELECT CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute([DB_PREFIX . $table, 'token']);
            $col = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->assertSame(64, (int) $col['CHARACTER_MAXIMUM_LENGTH'], DB_PREFIX . $table . '.token is widened');
            $this->assertSame('NO', $col['IS_NULLABLE']);
        }

        // What the pre-F-31 code writes and reads: the raw token, by equality.
        $raw = $this->seedRawSession();
        $stmt = $this->pdo->prepare('SELECT token FROM ' . DB_PREFIX . 'session WHERE token = ? AND expires > NOW()');
        $stmt->execute([$raw]);
        $this->assertSame($raw, (string) $stmt->fetchColumn(), 'a 32-character token is stored unpadded and found by equality');
        $this->assertSame($this->mundaneId, $this->auth->ValidateSessionByToken($raw));
    }
}
