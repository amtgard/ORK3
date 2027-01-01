<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Saving a plan: what it writes, and what it must leave alone. */
final class TimezoneBackfillTest extends TestCase
{
    private PDO $pdo;
    /** @var list<int> */
    private array $parks = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        // Strict mode off: the table has many NOT NULL columns with no default.
        $this->pdo->exec("SET SESSION sql_mode = ''");
    }

    protected function tearDown(): void
    {
        foreach ($this->parks as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "park WHERE park_id = $id");
        }
    }

    private function park(?string $source = null, ?string $zone = null): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "park
            (kingdom_id, name, province, latitude, longitude, timezone, timezone_source, modified)
            VALUES (0, 'TZ Backfill Test', 'Colorado', 39.7392, -104.9903, ?, ?, '2020-02-03 04:05:06')")
            ->execute([$zone, $source]);
        return $this->parks[] = (int)$this->pdo->lastInsertId();
    }

    private function saved(int $id): array
    {
        return $this->pdo->query('SELECT timezone, timezone_source, modified FROM ' . DB_PREFIX . "park WHERE park_id = $id")
            ->fetch(PDO::FETCH_NUM);
    }

    /** read() and plan(), cut down to this test's parks. */
    private function planFor(TimezoneBackfill $backfill, bool $refresh = false): array
    {
        $parks = array_intersect_key($backfill->read()[1], array_flip($this->parks));
        return $backfill->plan([], $parks, [], [], $refresh);
    }

    public function testSavesAndASecondRunChangesNothing(): void
    {
        $id = $this->park();
        $backfill = new TimezoneBackfill();
        $backfill->write($this->planFor($backfill));
        $this->assertSame(['America/Denver', 'site', '2020-02-03 04:05:06'], $this->saved($id), 'modified must not move');
        $this->assertSame([], $this->planFor($backfill)['changes']['park']);
    }

    public function testNeverOverwritesAChoiceMadeAfterPlanning(): void
    {
        $id = $this->park();
        $backfill = new TimezoneBackfill();
        $plan = $this->planFor($backfill);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET timezone = 'America/Phoenix', timezone_source = 'manual' WHERE park_id = $id");
        $backfill->write($plan);
        $this->assertSame('America/Phoenix', $this->saved($id)[0]);
    }
}
