<?php

declare(strict_types=1);

/**
 * W-25 fixture: two players (the caller and another) with seeded notifications. cleanup() removes every notification of
 * the two players and the fixture rows. Counts are scoped to these ids.
 */
final class W25WriteFixture
{
    public ApiFactsFixture $fx;
    public int $me;
    public int $other;
    /** @var list<int> */
    public array $mine = [];
    /** @var list<int> */
    public array $theirs = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $plain = ['kingdom_id' => 0, 'park_id' => 0, 'is_legend' => 0, 'legend_year' => 0, 'suspended_at' => null, 'suspension' => ''];
        $this->me = $this->fx->player($plain);
        $this->other = $this->fx->player($plain);
        for ($i = 1; $i <= 3; $i++) {
            $this->mine[] = $this->notify($this->me, "mine $i");
            $this->theirs[] = $this->notify($this->other, "theirs $i");
        }
    }

    public function notify(int $player, string $message): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "notification (mundane_id, type, message, link, created_at) VALUES (?, 'test', ?, NULL, NOW())")
            ->execute([$player, $message]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array{read:int, dismissed:int, total:int} counts of one player's notifications */
    public function counts(int $player): array
    {
        $st = $this->pdo->prepare('SELECT COUNT(*), COALESCE(SUM(read_at IS NOT NULL), 0), COALESCE(SUM(dismissed_at IS NOT NULL), 0) FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ?');
        $st->execute([$player]);
        [$total, $read, $dismissed] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
        return ['read' => $read, 'dismissed' => $dismissed, 'total' => $total];
    }

    public function state(int $notification): array
    {
        $st = $this->pdo->prepare('SELECT read_at IS NOT NULL AS r, dismissed_at IS NOT NULL AS d FROM ' . DB_PREFIX . 'notification WHERE notification_id = ?');
        $st->execute([$notification]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? [] : ['read' => (bool) $row['r'], 'dismissed' => (bool) $row['d']];
    }

    public function cleanup(): void
    {
        foreach ([$this->me, $this->other] as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ?')->execute([$id]);
        }
        $this->fx->cleanup();
    }
}
