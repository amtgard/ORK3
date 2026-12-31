<?php

declare(strict_types=1);

require_once __DIR__ . '/LegendFixture.php';

/**
 * Ephemeral fixtures for the Beltline self-service tests. Wraps LegendFixture
 * (which clones plain players and cleans up its own rows) and adds award rows,
 * request/notification lookups and the cleanup of everything Beltline writes.
 */
final class BeltlineFixture
{
    public LegendFixture $legend;
    public int $park = 0;
    public int $kingdom = 0;

    /** @var list<int> */
    private array $people = [];

    /** @var list<int> */
    private array $awardIds = [];

    public static function create(): self
    {
        $f = new self();
        $f->legend  = LegendFixture::create();
        $f->park    = $f->legend->firstParkId();
        $f->kingdom = $f->legend->kingdomIdForPark($f->park);

        return $f;
    }

    public function pdo(): PDO
    {
        return $this->legend->pdo();
    }

    public function player(string $suffix, int $legendYear = 0): int
    {
        $id = $this->legend->addPlayer($this->park, $suffix, $legendYear)['mundane_id'];
        $this->people[] = $id;

        return $id;
    }

    /** kingdomaward_id in this fixture's kingdom for a base award (is_title = 1 when $titleOnly); 0 if none. */
    public function ka(int $awardId, bool $titleOnly = true): int
    {
        $sql = 'SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdom_id = ' . (int) $this->kingdom
            . ' AND award_id = ' . (int) $awardId . ($titleOnly ? ' AND is_title = 1' : '') . ' ORDER BY kingdomaward_id LIMIT 1';

        return (int) $this->pdo()->query($sql)->fetchColumn();
    }

    public function awardIdFor(string $peerage): int
    {
        $stmt = $this->pdo()->prepare('SELECT MIN(award_id) FROM ' . DB_PREFIX . 'award WHERE peerage = ?');
        $stmt->execute([$peerage]);

        return (int) $stmt->fetchColumn();
    }

    /** Insert an active ork_awards row (holder = $mundaneId). Returns awards_id. */
    public function grant(int $mundaneId, int $awardId, int $givenById = 0, string $date = '2015-06-01', int $kaId = -1): int
    {
        $ka = $kaId >= 0 ? $kaId : $this->ka($awardId, false);
        $this->pdo()->prepare(
            'INSERT INTO ' . DB_PREFIX . 'awards (kingdomaward_id, mundane_id, award_id, given_by_id, `date`, note, at_park_id, at_kingdom_id,
                at_event_id, custom_name, by_whom_id, entered_at, park_id, kingdom_id)
             VALUES (?, ?, ?, ?, ?, \'\', ?, ?, 0, \'\', 0, NOW(), ?, ?)'
        )->execute([$ka, $mundaneId, $awardId, $givenById, $date, $this->park, $this->kingdom, $this->park, $this->kingdom]);
        $id = (int) $this->pdo()->lastInsertId();
        $this->awardIds[] = $id;

        return $id;
    }

    public function revoke(int $awardsId): void
    {
        $this->pdo()->exec(
            'UPDATE ' . DB_PREFIX . 'awards SET revoked = 1, stripped_from = mundane_id, mundane_id = 0, revocation = \'Test revoke\' WHERE awards_id = ' . (int) $awardsId
        );
    }

    public function setFlag(int $mundaneId, string $col, int $v): void
    {
        if (!in_array($col, ['suspended', 'penalty_box', 'is_legend', 'active'], true)) {
            throw new InvalidArgumentException('bad flag');
        }
        $this->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET `' . $col . '` = ' . (int) $v . ' WHERE mundane_id = ' . (int) $mundaneId);
        Legend::clearMemo();
    }

    /** @return array<string, mixed> */
    public function awardRow(int $awardsId): array
    {
        return $this->pdo()->query('SELECT * FROM ' . DB_PREFIX . 'awards WHERE awards_id = ' . (int) $awardsId)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, mixed> */
    public function requestRow(int $requestId): array
    {
        return $this->pdo()->query('SELECT * FROM ' . DB_PREFIX . 'beltline_request WHERE beltline_request_id = ' . (int) $requestId)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> */
    public function notices(int $mundaneId, string $type): array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ? AND type = ? ORDER BY notification_id');
        $stmt->execute([$mundaneId, $type]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Count of ork_awards rows (any state) given to or stripped from $mundaneId. */
    public function awardCount(int $mundaneId): int
    {
        return (int) $this->pdo()->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . (int) $mundaneId . ' OR stripped_from = ' . (int) $mundaneId
        )->fetchColumn();
    }

    public function cleanup(): void
    {
        $pdo = $this->pdo();
        if ($this->people) {
            $in = implode(',', array_map('intval', $this->people));
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "beltline_request WHERE sponsor_id IN ($in) OR associate_id IN ($in)");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE mundane_id IN ($in)");
            $pdo->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($in) OR stripped_from IN ($in) OR given_by_id IN ($in)");
        }
        if ($this->awardIds) {
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE awards_id IN (' . implode(',', array_map('intval', $this->awardIds)) . ')');
        }
        $pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Beltline::%'");
        $this->legend->cleanup();
        $this->people = $this->awardIds = [];
    }
}
