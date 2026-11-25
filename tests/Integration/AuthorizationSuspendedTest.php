<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IsAuthorized refuses an effectively suspended account (F-31, decision U8).
 *
 * Effective suspension, the token-check rule of API v2 overview 5.2:
 * penalty_box = 1, or suspended = 1 with suspended_until empty, zero, or
 * today or later. A past suspended_until is a lapsed suspension not yet
 * cleared: an existing token keeps working. active = 0 is not a restriction.
 *
 * The login rule is deliberately stricter and unchanged: any suspended = 1
 * refuses a login, including the token re-auth of Authorize(Token).
 *
 * Each scenario mints its own session (CreateSession) so the per-request
 * memo of an earlier scenario can never answer for a later one.
 */
final class AuthorizationSuspendedTest extends TestCase
{
    private InfrastructureFixture $fixture;
    private PDO $pdo;
    private Authorization $auth;
    private int $playerId = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = InfrastructureFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->auth = Ork3::$Lib->authorization;
        $player = $this->fixture->createPlayer($this->fixture->firstParkId(), 'f31-suspended');
        $this->playerId = $player['mundane_id'];
        $this->setState(['penalty_box' => 0, 'active' => 1, 'suspended' => 0, 'suspended_until' => null]);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** @param array<string, int|string|null> $state */
    private function setState(array $state): void
    {
        $sets = [];
        $values = [];
        foreach ($state as $column => $value) {
            $sets[] = $column . ' = ?';
            $values[] = $value;
        }
        $values[] = $this->playerId;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET ' . implode(', ', $sets) . ' WHERE mundane_id = ?')
            ->execute($values);
    }

    private function freshToken(): string
    {
        $token = $this->auth->CreateSession($this->playerId, 'AuthorizationSuspendedTest');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
        return $token;
    }

    private function suspendedUntil(?string $until): void
    {
        $this->setState(['suspended' => 1, 'suspended_until' => $until]);
    }

    public function testControlAnUnrestrictedPlayerIsAuthorized(): void
    {
        $this->assertSame($this->playerId, $this->auth->IsAuthorized($this->freshToken()));
    }

    public function testSuspendedWithNoEndDateIsRefused(): void
    {
        $this->suspendedUntil(null);
        $this->assertSame(0, $this->auth->IsAuthorized($this->freshToken()));
    }

    public function testSuspendedWithZeroEndDateIsRefused(): void
    {
        $this->suspendedUntil('0000-00-00');
        $this->assertSame(0, $this->auth->IsAuthorized($this->freshToken()));
    }

    public function testSuspendedUntilAFutureDateIsRefused(): void
    {
        $this->suspendedUntil(date('Y-m-d', strtotime('+30 days')));
        $this->assertSame(0, $this->auth->IsAuthorized($this->freshToken()));
    }

    public function testSuspendedUntilTodayIsRefused(): void
    {
        $this->suspendedUntil(date('Y-m-d'));
        $this->assertSame(0, $this->auth->IsAuthorized($this->freshToken()));
    }

    public function testLapsedSuspensionKeepsAnExistingTokenButCannotReAuthorize(): void
    {
        $this->suspendedUntil(date('Y-m-d', strtotime('-1 day')));
        $token = $this->freshToken();
        $this->assertSame($this->playerId, $this->auth->IsAuthorized($token), 'a past end date is not an effective suspension');

        // The login rule is unchanged: Authorize(Token) refuses any suspended = 1.
        $r = $this->auth->Authorize(['Token' => $token]);
        $this->assertSame(5, (int) $r['Status']['Status'], json_encode($r['Status']));
    }

    public function testInactivePlayerIsAuthorized(): void
    {
        $this->setState(['active' => 0]);
        $this->assertSame($this->playerId, $this->auth->IsAuthorized($this->freshToken()));
    }

    public function testPenaltyBoxIsStillRefused(): void
    {
        $this->setState(['penalty_box' => 1]);
        $this->assertSame(0, $this->auth->IsAuthorized($this->freshToken()));
    }

    public function testARefusalIsNotMemoized(): void
    {
        $this->suspendedUntil(null);
        $token = $this->freshToken();
        $this->assertSame(0, $this->auth->IsAuthorized($token));
        $this->setState(['suspended' => 0, 'suspended_until' => null]);
        $this->assertSame($this->playerId, $this->auth->IsAuthorized($token), 'lifting the suspension takes effect at once');
    }
}
