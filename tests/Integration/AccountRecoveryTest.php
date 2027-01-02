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
    /** @var list<string> credential keys this test created */
    private array $credentialKeys = [];
    /** @var list<int> authorization rows this test inserted */
    private array $authIds = [];

    private const OLD_PASSWORD = 'OldPassw0rd!';
    private const NEW_PASSWORD = 'NewPassw0rd!';
    private const NEW_EMAIL = 'recovered@example.test';
    private const EMAIL_ERROR = 'To complete account recovery, you are required to provide a valid email address.';
    private const RESTRICTED_NOTICE = "Your access to the ORK has been restricted. If you believe this is a mistake, contact your kingdom's officers.";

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
        $this->setPassword($this->player, self::OLD_PASSWORD);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->pdo->exec('DROP TRIGGER IF EXISTS ar_test_block_credential');
            $ids = implode(',', array_map('intval', $this->players ?: [0]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'account_recovery WHERE mundane_id IN (' . $ids . ') OR created_by IN (' . $ids . ')');
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'AccountRecovery::Redeem' AND entity_id IN (" . $ids . ')');
            foreach ($this->authIds as $authId) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE authorization_id = ' . (int) $authId);
            }
            $del = $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?');
            foreach ($this->credentialKeys as $key) {
                $del->execute([$key]);
            }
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

    public function testTheUtilizationReportCountsANewCodeAsOpen(): void
    {
        $counts = function (): array {
            foreach ((new Report())->ReleaseFeatureUtilization()['releases'] as $release) {
                foreach ($release['features'] as $feature) {
                    foreach ($feature['kpis'] as $kpi) {
                        if ($kpi['label'] === 'Codes that expired unscanned') {
                            preg_match('/([\d,]+) open right now/', json_encode($kpi), $open);
                            return [(int) $kpi['value'], (int) str_replace(',', '', $open[1])];
                        }
                    }
                }
            }
            $this->fail('Account recovery counts missing.');
        };
        [$expired, $open] = $counts();
        $this->assertSame(0, AccountRecovery::issue($this->officer, $this->player)['Status']);
        $this->assertSame([$expired, $open + 1], $counts());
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

    public function testDescribeAcceptsOnlyNewestOpenCode(): void
    {
        $older = AccountRecovery::issue($this->officer, $this->player)['Token'];
        // A concurrent issue that slipped past the other's DELETE: two open rows.
        $newer = $this->insertCode($this->player, $this->officer);
        $this->assertSame(1, AccountRecovery::describe($older)['Status']);
        $this->assertSame(0, AccountRecovery::describe($newer)['Status']);

        $r = AccountRecovery::redeem($this->request($older));
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Token', $r['Field']);
        $this->assertTrue($this->credentialsWork($this->player, self::OLD_PASSWORD));

        $this->assertSame(0, AccountRecovery::redeem($this->request($newer))['Status']);
        $this->trackCredential($this->player, self::NEW_PASSWORD);
    }

    public function testOnlyOrkAdminMayIssueForOrkAdmin(): void
    {
        $this->grantOrkAdmin($this->player);
        $this->assertFalse(AccountRecovery::mayIssue($this->officer, $this->player));
        $this->assertSame(3, AccountRecovery::issue($this->officer, $this->player)['Status']);

        $this->grantOrkAdmin($this->otherOfficer);
        $this->assertTrue(AccountRecovery::mayIssue($this->otherOfficer, $this->player));
        $this->assertSame(0, AccountRecovery::issue($this->otherOfficer, $this->player)['Status']);
    }

    public function testRedeemSetsPasswordUsernameEmail(): void
    {
        $token = $this->issue();
        $newUser = 'arrecovered' . substr(bin2hex(random_bytes(4)), 0, 6);
        $r = (new Model_AccountRecovery())->redeem($this->request($token, ['UserName' => '  ' . $newUser . ' ']));
        $this->trackCredential($this->player, self::NEW_PASSWORD);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame($this->player, $r['MundaneId']);
        $this->assertSame($newUser, $r['UserName']);

        $m = $this->mundane($this->player);
        $this->assertSame($newUser, $m['username']);
        $this->assertSame(self::NEW_EMAIL, $m['email']);
        $this->assertTrue(Authorization::KeyExists($m['password_salt'], strtoupper($newUser) . self::NEW_PASSWORD));
        $this->assertFalse($this->credentialsWork($this->player, self::OLD_PASSWORD));
        $this->assertGreaterThan(time() + 86400 * 700, strtotime($m['password_expires']));
        $this->assertNotNull($this->codeRow($token)['used_at']);
    }

    public function testRedeemRollsBackWhenPasswordCannotBeSaved(): void
    {
        $token = $this->issue();
        $username = $this->mundane($this->player)['username'];
        // Make every credential insert fail, as a broken SaltPassword would.
        $this->pdo->exec('DROP TRIGGER IF EXISTS ar_test_block_credential');
        $this->pdo->exec('CREATE TRIGGER ar_test_block_credential BEFORE INSERT ON ' . DB_PREFIX . 'credential'
            . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked by AccountRecoveryTest'");
        try {
            $r = AccountRecovery::redeem($this->request($token, ['UserName' => $username . 'x']));
        } finally {
            $this->pdo->exec('DROP TRIGGER IF EXISTS ar_test_block_credential');
        }
        $this->assertSame(2, $r['Status'], json_encode($r));
        $this->assertSame(AccountRecovery::SAVE_FAILED, $r['Error']);
        $this->assertSame($username, $this->mundane($this->player)['username']);
        $this->assertTrue($this->credentialsWork($this->player, self::OLD_PASSWORD));
        $this->assertNull($this->codeRow($token)['used_at']);

        // The code still works once the database does.
        $r = AccountRecovery::redeem($this->request($token));
        $this->trackCredential($this->player, self::NEW_PASSWORD);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertTrue($this->credentialsWork($this->player, self::NEW_PASSWORD));
    }

    public function testRedeemRejectsShortPassword(): void
    {
        $token = $this->issue();
        $r = AccountRecovery::redeem($this->request($token, ['Password' => 'Short7!', 'PasswordAgain' => 'Short7!']));
        $this->assertRefusedUntouched($r, 'Password', $token);
        $r = AccountRecovery::redeem($this->request($token, ['Password' => '          ', 'PasswordAgain' => '          ']));
        $this->assertRefusedUntouched($r, 'Password', $token);
    }

    public function testRedeemRejectsMismatchedPasswords(): void
    {
        $token = $this->issue();
        $r = AccountRecovery::redeem($this->request($token, ['PasswordAgain' => self::NEW_PASSWORD . 'x']));
        $this->assertRefusedUntouched($r, 'Password', $token);
    }

    public function testRedeemRejectsMissingEmail(): void
    {
        $token = $this->issue();
        $r = AccountRecovery::redeem($this->request($token, ['Email' => '']));
        $this->assertRefusedUntouched($r, 'Email', $token);
        $this->assertSame(self::EMAIL_ERROR, $r['Error']);
        $request = $this->request($token);
        unset($request['Email']);
        $this->assertSame(self::EMAIL_ERROR, AccountRecovery::redeem($request)['Error']);
    }

    public function testRedeemRejectsMalformedEmail(): void
    {
        $token = $this->issue();
        foreach (['not-an-email', 'a@', '@example.test', 'a b@example.test'] as $bad) {
            $r = AccountRecovery::redeem($this->request($token, ['Email' => $bad]));
            $this->assertRefusedUntouched($r, 'Email', $token);
            $this->assertSame(self::EMAIL_ERROR, $r['Error'], $bad);
        }
    }

    public function testRedeemRejectsWhitespaceEmail(): void
    {
        $token = $this->issue();
        $r = AccountRecovery::redeem($this->request($token, ['Email' => "   \t "]));
        $this->assertRefusedUntouched($r, 'Email', $token);
        $this->assertSame(self::EMAIL_ERROR, $r['Error']);
    }

    public function testValidationReportsFirstFailureInOrder(): void
    {
        $token = $this->issue();
        $officerName = $this->mundane($this->officer)['username'];
        $r = AccountRecovery::redeem($this->request($token, ['Password' => 'x', 'PasswordAgain' => 'x', 'UserName' => $officerName, 'Email' => '']));
        $this->assertSame('Password', $r['Field']);
        $r = AccountRecovery::redeem($this->request($token, ['UserName' => $officerName, 'Email' => '']));
        $this->assertSame('UserName', $r['Field']);
        $r = AccountRecovery::redeem($this->request($token, ['Email' => '']));
        $this->assertSame('Email', $r['Field']);
        $this->assertNull($this->codeRow($token)['used_at']);
    }

    public function testRedeemKeepsOwnUsernameWhenUnchangedOrCaseChanged(): void
    {
        $own = $this->mundane($this->player)['username'];
        $variant = '  ' . strtoupper($own) . "\t";

        $token = $this->issue();
        $check = (new Model_AccountRecovery())->check_username($token, $variant);
        $this->assertSame(0, $check['status']);
        $this->assertTrue($check['available']);

        $r = AccountRecovery::redeem($this->request($token, ['UserName' => $variant]));
        $this->trackCredential($this->player, self::NEW_PASSWORD);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame($own, $r['UserName']);
        $this->assertSame($own, $this->mundane($this->player)['username']);
        $this->assertTrue($this->credentialsWork($this->player, self::NEW_PASSWORD));

        // Unchanged, but stored with stray whitespace: kept, and stored trimmed.
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET username = ? WHERE mundane_id = ?')
            ->execute([' ' . $own . ' ', $this->player]);
        $token = $this->issue();
        $r = AccountRecovery::redeem($this->request($token, ['UserName' => $own, 'Password' => 'Another1!', 'PasswordAgain' => 'Another1!']));
        $this->trackCredential($this->player, 'Another1!');
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame($own, $this->mundane($this->player)['username']);
        $this->assertTrue($this->credentialsWork($this->player, 'Another1!'));
    }

    public function testRedeemRejectsUsernameInUse(): void
    {
        $officerName = $this->mundane($this->officer)['username'];
        $token = $this->issue();
        $check = AccountRecovery::checkUsername($token, strtoupper($officerName));
        $this->assertSame(0, $check['status']);
        $this->assertFalse($check['available']);

        $r = AccountRecovery::redeem($this->request($token, ['UserName' => ' ' . strtoupper($officerName)]));
        $this->assertRefusedUntouched($r, 'UserName', $token);
        $this->assertNotEmpty($r['Error']);
    }

    public function testRedeemRejectsShortChangedUsername(): void
    {
        $token = $this->issue();
        $check = AccountRecovery::checkUsername($token, ' abc ');
        $this->assertFalse($check['available']);
        $this->assertSame('too-short', $check['reason']);

        $r = AccountRecovery::redeem($this->request($token, ['UserName' => 'abc']));
        $this->assertRefusedUntouched($r, 'UserName', $token);
        $r = AccountRecovery::redeem($this->request($token, ['UserName' => '   ']));
        $this->assertRefusedUntouched($r, 'UserName', $token);
    }

    public function testCheckUsernameRefusesDeadToken(): void
    {
        $check = AccountRecovery::checkUsername(str_repeat('a', 48), 'freshname');
        $this->assertNotSame(0, $check['status']);
        $this->assertFalse($check['available']);
    }

    public function testSecondRedeemRefused(): void
    {
        $token = $this->issue();
        $this->assertSame(0, AccountRecovery::redeem($this->request($token))['Status']);
        $this->trackCredential($this->player, self::NEW_PASSWORD);

        $r = AccountRecovery::redeem($this->request($token, ['Password' => 'Second22!', 'PasswordAgain' => 'Second22!', 'Email' => 'second@example.test']));
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Token', $r['Field']);
        $this->assertTrue($this->credentialsWork($this->player, self::NEW_PASSWORD));
        $this->assertFalse($this->credentialsWork($this->player, 'Second22!'));
        $this->assertSame(self::NEW_EMAIL, $this->mundane($this->player)['email']);
    }

    public function testRedeemRefusedWhenIssuerLostAuthority(): void
    {
        $token = $this->issue();
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ?')->execute([$this->officer]);
        $r = AccountRecovery::redeem($this->request($token));
        $this->assertRefusedUntouched($r, 'Token', $token);
    }

    public function testRedeemRefusedWhenExpired(): void
    {
        $token = $this->issue();
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'account_recovery SET expires_at = ? WHERE token_hash = ?')
            ->execute([date('Y-m-d H:i:s', time() - 1), hash('sha256', $token)]);
        $r = AccountRecovery::redeem($this->request($token));
        $this->assertRefusedUntouched($r, 'Token', $token);
    }

    public function testRedeemRefusedForGarbageToken(): void
    {
        $r = AccountRecovery::redeem($this->request('nope'));
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Token', $r['Field']);
    }

    public function testRedeemPurgesOtherSessions(): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)'
            . ' VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR))')
            ->execute([$this->player, md5('arsession' . random_bytes(8))]);
        $this->assertGreaterThanOrEqual(2, $this->sessionCount($this->player));

        $r = AccountRecovery::redeem($this->request($this->issue()));
        $this->trackCredential($this->player, self::NEW_PASSWORD);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame(1, $this->sessionCount($this->player));
        $stmt = $this->pdo->prepare('SELECT token FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?');
        $stmt->execute([$this->player]);
        $this->assertSame($r['SessionToken'], $stmt->fetchColumn());
    }

    public function testSessionUidResolvesOnlyLiveSessionTokens(): void
    {
        $model = new Model_AccountRecovery();
        $this->assertSame(0, $model->session_uid(''));
        $this->assertSame(0, $model->session_uid('not-a-token'));
        $this->assertSame(0, $model->session_uid(md5('arnosuchsession' . random_bytes(8))));

        $insert = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)'
            . ' VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR))');
        $live = md5('arlive' . random_bytes(8));
        $insert->execute([$this->officer, $live]);
        $this->assertSame($this->officer, $model->session_uid($live));

        // A revoked session (row gone) no longer resolves.
        $revoked = md5('arrevoked' . random_bytes(8));
        $insert->execute([$this->officer, $revoked]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'session WHERE token = ?')->execute([$revoked]);
        $this->assertSame(0, $model->session_uid($revoked));

        // An expired session no longer resolves.
        $expired = md5('arexpired' . random_bytes(8));
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)'
            . ' VALUES (?, ?, NOW(), NOW(), DATE_SUB(NOW(), INTERVAL 1 HOUR))')->execute([$this->officer, $expired]);
        $this->assertSame(0, $model->session_uid($expired));
    }

    public function testRedeemReturnsSessionForNormalPlayer(): void
    {
        $r = AccountRecovery::redeem($this->request($this->issue()));
        $this->trackCredential($this->player, self::NEW_PASSWORD);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertTrue($r['LoggedIn']);
        $this->assertNotSame('', $r['SessionToken']);
        $this->assertSame('', $r['Notice']);
        $this->assertSame($r['SessionToken'], $this->mundane($this->player)['token']);
        $this->assertSame($this->park, $r['ParkId']);
        $this->assertNotSame('', $r['ParkName']);
        $this->assertSame($this->fixture->kingdomIdForPark($this->park), $r['KingdomId']);
        $this->assertNotSame('', $r['KingdomName']);
    }

    public function testRedeemWithholdsSessionForSuspendedPlayer(): void
    {
        $this->assertSessionWithheld('suspended');
    }

    public function testRedeemWithholdsSessionForPenaltyBoxPlayer(): void
    {
        $this->assertSessionWithheld('penalty_box');
    }

    public function testRedeemWritesAuditWithoutPassword(): void
    {
        $newUser = 'araudit' . substr(bin2hex(random_bytes(4)), 0, 6);
        $r = AccountRecovery::redeem($this->request($this->issue(), ['UserName' => $newUser]));
        $this->trackCredential($this->player, self::NEW_PASSWORD);
        $this->assertSame(0, $r['Status'], json_encode($r));

        $stmt = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'AccountRecovery::Redeem'"
            . " AND entity = 'Player' AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1");
        $stmt->execute([$this->player]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row, 'no audit row');
        $this->assertSame($this->officer, (int) $row['by_whom_id']);
        $blob = json_encode($row);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, $blob);
        $this->assertStringNotContainsString(self::OLD_PASSWORD, $blob);
        $params = json_decode($row['parameters'], true);
        $this->assertSame(1, $params['PasswordChanged']);
        $this->assertSame(1, $params['UsernameChanged']);
        $this->assertSame(1, $params['EmailChanged']);
        $this->assertArrayHasKey('RemoteAddr', $params);
    }

    // ------------------------------------------------------------------

    private function assertSessionWithheld(string $column): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET ' . $column . ' = 1 WHERE mundane_id = ?')
            ->execute([$this->player]);
        $r = AccountRecovery::redeem($this->request($this->issue()));
        $this->trackCredential($this->player, self::NEW_PASSWORD);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertFalse($r['LoggedIn']);
        $this->assertSame('', $r['SessionToken']);
        $this->assertSame(self::RESTRICTED_NOTICE, $r['Notice']);
        $this->assertTrue($this->credentialsWork($this->player, self::NEW_PASSWORD));
        $this->assertSame(self::NEW_EMAIL, $this->mundane($this->player)['email']);
        $this->assertSame(0, $this->sessionCount($this->player));
    }

    /** A refusal that changed nothing: same credentials, username, email; code still open. */
    private function assertRefusedUntouched(array $r, string $field, string $token): void
    {
        $this->assertSame(1, $r['Status'], json_encode($r));
        $this->assertSame($field, $r['Field'], json_encode($r));
        $this->assertNotEmpty($r['Error']);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, json_encode($r));
        $m = $this->mundane($this->player);
        $this->assertStringEndsWith('@example.test', $m['email']);
        $this->assertNotSame(self::NEW_EMAIL, $m['email']);
        $this->assertTrue($this->credentialsWork($this->player, self::OLD_PASSWORD));
        $this->assertFalse($this->credentialsWork($this->player, self::NEW_PASSWORD));
        $row = $this->codeRow($token);
        if ($row !== null) {
            $this->assertNull($row['used_at']);
        }
    }

    public function testIssueClearsThisPlayersCodesThatDiedMoreThanADayAgo(): void
    {
        $old = $this->insertCode($this->player, $this->officer);
        $recent = $this->insertCode($this->player, $this->officer);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'account_recovery SET created_at = ?, expires_at = ?, used_at = ? WHERE token_hash = ?')
            ->execute([date('Y-m-d H:i:s', time() - 3 * 86400), date('Y-m-d H:i:s', time() - 3 * 86400 + 900), date('Y-m-d H:i:s', time() - 3 * 86400 + 60), hash('sha256', $old)]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'account_recovery SET created_at = ?, expires_at = ?, used_at = ? WHERE token_hash = ?')
            ->execute([date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() - 3600 + 900), date('Y-m-d H:i:s', time() - 3000), hash('sha256', $recent)]);

        $this->issue();

        $this->assertNull($this->codeRow($old), 'a spent code from days ago is cleared');
        $this->assertNotNull($this->codeRow($recent), 'a spent code from the last day stays as a record');
    }

    private function issue(): string
    {
        $r = AccountRecovery::issue($this->officer, $this->player);
        $this->assertSame(0, $r['Status']);

        return $r['Token'];
    }

    /** @return array<string, string> */
    private function request(string $token, array $overrides = []): array
    {
        return array_merge([
            'Token'         => $token,
            'Password'      => self::NEW_PASSWORD,
            'PasswordAgain' => self::NEW_PASSWORD,
            'UserName'      => $this->mundane($this->player)['username'],
            'Email'         => self::NEW_EMAIL,
        ], $overrides);
    }

    private function insertCode(int $mundaneId, int $createdBy): string
    {
        $token = bin2hex(random_bytes(24));
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'account_recovery'
            . ' (mundane_id, token_hash, created_by, created_at, expires_at, used_at) VALUES (?, ?, ?, ?, ?, NULL)')
            ->execute([$mundaneId, hash('sha256', $token), $createdBy, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() + 900)]);

        return $token;
    }

    private function grantOrkAdmin(int $mundaneId): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role)'
            . ' VALUES (?, 0, 0, 0, 0, ?)')->execute([$mundaneId, AUTH_ADMIN]);
        $this->authIds[] = (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, string>|null */
    private function codeRow(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'account_recovery WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string, string> */
    private function mundane(int $mundaneId): array
    {
        $stmt = $this->pdo->prepare('SELECT username, email, password_salt, password_expires, token FROM '
            . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $stmt->execute([$mundaneId]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function sessionCount(int $mundaneId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?');
        $stmt->execute([$mundaneId]);

        return (int) $stmt->fetchColumn();
    }

    /** Give the player a password the way UpdatePlayer does, on their current salt. */
    private function setPassword(int $mundaneId, string $password): void
    {
        $m = $this->mundane($mundaneId);
        Authorization::SaltPassword($m['password_salt'], strtoupper(trim($m['username'])) . $password, time() + 86400 * 730);
        $this->trackCredential($mundaneId, $password);
    }

    private function credentialsWork(int $mundaneId, string $password): bool
    {
        $m = $this->mundane($mundaneId);

        return Authorization::KeyExists($m['password_salt'], strtoupper(trim($m['username'])) . $password);
    }

    /** Remember the credential key for the player's current salt and username, for tearDown. */
    private function trackCredential(int $mundaneId, string $password): void
    {
        $m = $this->mundane($mundaneId);
        $this->credentialKeys[] = Authorization::CryptStrip512(
            trim($m['password_salt']) . strtoupper(trim($m['username'])) . $password,
            $m['password_salt']
        );
    }

    private function rowCount(int $mundaneId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'account_recovery WHERE mundane_id = ?');
        $stmt->execute([$mundaneId]);

        return (int) $stmt->fetchColumn();
    }
}
