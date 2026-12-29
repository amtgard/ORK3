<?php

declare(strict_types=1);

/**
 * Digest-aware session seeding for API tests (rule 7). Returns the raw token;
 * the row stores SessionTokenDigest::digest_token($token). cleanup() removes
 * the rows this instance created.
 */
final class ApiSessionFixture
{
    /** @var list<int> */
    private array $ids = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function create(): self
    {
        return new self(new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        ));
    }

    public function seedSession(int $playerId): string
    {
        $token = bin2hex(random_bytes(16));
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires, user_agent, ip) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$playerId, SessionTokenDigest::digest_token($token), $now, $now, date('Y-m-d H:i:s', time() + 72 * 3600), 'ApiSessionFixture', '127.0.0.1']);
        $this->ids[] = (int)$this->pdo->lastInsertId();
        return $token;
    }

    public function cleanup(): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'session WHERE session_id = ?');
        foreach ($this->ids as $id) {
            $stmt->execute([$id]);
        }
        $this->ids = [];
    }
}
