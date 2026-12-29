<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ApiDataAccountTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiFactsFixture $fx;
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = ApiFactsFixture::create();
        $this->pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "credential WHERE `key` LIKE 'F15%'");
        }
    }

    /** @return array{0:int,1:string} player id, username */
    private function player(string $password, bool $legacy): array
    {
        $id = $this->fx->player();
        $user = (string)$this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $id)->fetchColumn();
        $salt = bin2hex(random_bytes(8));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET password_salt = ? WHERE mundane_id = ?')->execute([$salt, $id]);
        $plain = $legacy ? $password : strtoupper($user) . $password;
        Authorization::SaltPassword($salt, $plain, date('Y-m-d H:i:s', time() + 86400));
        return [$id, $user];
    }

    private function snapshot(int $id): array
    {
        return [
            $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $id)->fetch(PDO::FETCH_ASSOC),
            (int)$this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . $id)->fetchColumn(),
            (int)$this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'credential')->fetchColumn(),
        ];
    }

    public function testCurrentFormAccepted(): void
    {
        [$id] = $this->player('Correct horse 1', false);
        $before = $this->snapshot($id);
        $this->assertTrue((new ApiDataAccount())->verify_password($id, 'Correct horse 1'));
        $this->assertTrue((new ApiDataAccount())->verify_password($id, '  Correct horse 1 '));
        $this->assertSame($before, $this->snapshot($id));
    }

    public function testLegacyFormAcceptedWithoutReSalting(): void
    {
        [$id] = $this->player('Legacy pass 2', true);
        $before = $this->snapshot($id);
        $this->assertTrue((new ApiDataAccount())->verify_password($id, 'Legacy pass 2'));
        $this->assertSame($before, $this->snapshot($id));
    }

    public function testWrongPasswordAndUnknownPlayerRejected(): void
    {
        [$id] = $this->player('Right pass 3', false);
        $before = $this->snapshot($id);
        $this->assertFalse((new ApiDataAccount())->verify_password($id, 'Wrong pass'));
        $this->assertFalse((new ApiDataAccount())->verify_password($id, ''));
        $this->assertFalse((new ApiDataAccount())->verify_password(2147000000, 'Right pass 3'));
        $this->assertSame($before, $this->snapshot($id));
    }
}
