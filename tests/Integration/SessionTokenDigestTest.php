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
    private ?InfrastructureFixture $fixture = null;
    /** @var list<int> players created by SelfRegister */
    private array $selfRegistered = [];
    /** @var list<int> selfreg links created here */
    private array $selfRegLinks = [];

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
        foreach ($this->selfRegistered as $id) {
            foreach (['attendance', 'session', 'mundane'] as $table) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE mundane_id = ' . (int) $id);
            }
        }
        foreach ($this->selfRegLinks as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'selfreg_link WHERE selfreg_id = ' . (int) $id);
        }
        if ($this->fixture !== null) {
            $this->fixture->cleanup();
        }
    }

    private function fixture(): InfrastructureFixture
    {
        return $this->fixture ??= InfrastructureFixture::create();
    }

    /**
     * Runs a db-migrations file statement by statement, as the mariadb client
     * would. Returns the rows each statement changed.
     *
     * @return list<int>
     */
    private function runMigration(string $file): array
    {
        $path = dirname(__DIR__, 2) . '/db-migrations/' . $file;
        $this->assertFileExists($path);
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($path));
        $counts = [];
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $counts[] = (int) $this->pdo->exec($statement);
        }
        return $counts;
    }

    /** @return array<string, mixed> the token columns and their indexes, as the server reports them */
    private function tokenColumnShape(): array
    {
        $shape = [];
        foreach (['session', 'mundane'] as $table) {
            $stmt = $this->pdo->prepare(
                'SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_SET_NAME, COLLATION_NAME, ORDINAL_POSITION, COLUMN_COMMENT
                   FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute([DB_PREFIX . $table, 'token']);
            $shape[$table]['column'] = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt = $this->pdo->prepare(
                'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, SUB_PART
                   FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
                  ORDER BY INDEX_NAME'
            );
            $stmt->execute([DB_PREFIX . $table, 'token']);
            $shape[$table]['indexes'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return $shape;
    }

    /** A player whose session row and mirror were written the pre-F-31 way. @return array{0:int,1:string} */
    private function playerWithRawSessionAndMirror(): array
    {
        $player = $this->fixture()->createPlayer($this->fixture()->firstParkId(), 'f31-raw');
        $id = $player['mundane_id'];
        $raw = md5('f31-premigration-' . bin2hex(random_bytes(8)));
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $id);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)
             VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY))'
        )->execute([$id, $raw]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET token = ? WHERE mundane_id = ?')->execute([$raw, $id]);
        return [$id, $raw];
    }

    private function storedFor(string $table, int $mundaneId): string
    {
        return (string) $this->pdo->query('SELECT token FROM ' . DB_PREFIX . $table . ' WHERE mundane_id = ' . $mundaneId . ' LIMIT 1')->fetchColumn();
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

    // (c) after the digest migration every row is 64 characters and the old tokens still validate.
    public function testAfterTheDigestMigrationEveryRowIsADigestAndOldTokensStillValidate(): void
    {
        [$id, $raw] = $this->playerWithRawSessionAndMirror();
        $this->assertSame($raw, $this->storedFor('session', $id));

        $this->runMigration('2026-11-25-session-token-digest.sql');

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE CHAR_LENGTH(token) <> 64')->fetchColumn(), 'every ork_session row is a digest');
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane WHERE CHAR_LENGTH(token) = 32')->fetchColumn(), 'no 32-character value is left in the mirror');
        $digest = SessionTokenDigest::digest_token($raw);
        $this->assertSame($digest, $this->storedFor('session', $id), 'MariaDB SHA2(token, 256) equals digest_token');
        $this->assertSame($digest, $this->storedFor('mundane', $id));

        $this->assertSame($id, $this->auth->ValidateSessionByToken($raw), 'the old token still validates');
        $this->assertSame($id, $this->auth->IsAuthorized($raw));
        $this->assertTrue((new SessionToken())->ValidateSessionToken($id, $raw), 'and still matches the mirror');
    }

    // (h) both migrations are idempotent.
    public function testBothMigrationsAreIdempotent(): void
    {
        $before = $this->tokenColumnShape();
        $this->assertSame('varchar(64)', $before['session']['column']['COLUMN_TYPE'], 'apply 2026-11-24-session-token-widen.sql to the sandbox first');
        $this->assertSame('varchar(64)', $before['mundane']['column']['COLUMN_TYPE']);
        $this->runMigration('2026-11-24-session-token-widen.sql');
        $this->runMigration('2026-11-24-session-token-widen.sql');
        $this->assertSame($before, $this->tokenColumnShape(), 'a repeated widen changes nothing, indexes included');

        [$id, $raw] = $this->playerWithRawSessionAndMirror();
        $this->runMigration('2026-11-25-session-token-digest.sql');
        $digest = SessionTokenDigest::digest_token($raw);
        $this->assertSame($digest, $this->storedFor('session', $id));
        $this->assertSame([0, 0], $this->runMigration('2026-11-25-session-token-digest.sql'), 'a second run matches no rows');
        $this->assertSame($digest, $this->storedFor('session', $id), 'a digest is never re-hashed');
        $this->assertSame($digest, $this->storedFor('mundane', $id));
    }

    // (i) SelfRegister stores the digest in the mirror and returns a raw token IsAuthorized accepts.
    public function testSelfRegisterStoresTheDigestAndReturnsAWorkingRawToken(): void
    {
        $parkId = $this->fixture()->firstParkId();
        $linkToken = bin2hex(random_bytes(24));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'selfreg_link (token, park_id, created_by, created_at, expires_at)
             VALUES (?, ?, 0, NOW(), DATE_ADD(NOW(), INTERVAL 1 DAY))'
        )->execute([$linkToken, $parkId]);
        $this->selfRegLinks[] = (int) $this->pdo->lastInsertId();

        $suffix = bin2hex(random_bytes(4));
        $r = Ork3::$Lib->player->SelfRegister([
            'SelfRegToken' => $linkToken,
            'Persona'      => 'F31 SelfReg ' . $suffix,
            'GivenName'    => 'Test',
            'Surname'      => 'F31',
            'Email'        => 'f31-selfreg-' . $suffix . '@example.test',
            'UserName'     => 'f31selfreg' . $suffix,
            'Password'     => 'f31-selfreg-password',
        ]);
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $id = (int) $r['Detail']['mundane_id'];
        $this->selfRegistered[] = $id;
        $token = (string) $r['Detail']['token'];

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token, 'the response carries the raw session token');
        $digest = SessionTokenDigest::digest_token($token);
        $this->assertSame($digest, $this->storedFor('mundane', $id), 'the mirror holds the digest');
        $this->assertSame($digest, $this->storedFor('session', $id), 'the session row holds the digest');
        $this->assertSame($id, $this->auth->IsAuthorized($token));
    }

    // (j) ValidateSessionToken accepts the raw token against a digest mirror and refuses the digest.
    public function testValidateSessionTokenComparesTheDigestOfThePresentedToken(): void
    {
        $player = $this->fixture()->createPlayer($this->fixture()->firstParkId(), 'f31-mirror');
        $id = $player['mundane_id'];
        $raw = $player['token'];
        $digest = SessionTokenDigest::digest_token($raw);
        $this->assertSame($digest, $this->storedFor('mundane', $id), 'fixtures write the digest to the mirror');

        $domain = new SessionToken();
        $this->assertTrue($domain->ValidateSessionToken($id, $raw));
        $this->assertFalse($domain->ValidateSessionToken($id, $digest), 'the stored digest is not a token');
        $this->assertFalse($domain->ValidateSessionToken($id, strtoupper($raw)));
        $this->assertFalse($domain->ValidateSessionToken($id, ''));
    }
}
