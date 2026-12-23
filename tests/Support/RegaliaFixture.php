<?php

declare(strict_types=1);

/**
 * Ephemeral DB fixtures for the Regalia Preferences tests. Wraps LegendFixture,
 * which creates and cleans up players, officers and courts; this remembers the
 * players and court lines it handed out and removes their rows from the
 * regalia tables, their court items and their notifications.
 */
final class RegaliaFixture
{
    /** @var list<int> */
    private array $mundaneIds = [];

    /** @var list<int> */
    private array $courtIds = [];

    /** @var list<int> */
    private array $courtAwardIds = [];

    public function __construct(private readonly LegendFixture $base)
    {
    }

    public static function create(): self
    {
        return new self(LegendFixture::create());
    }

    public function pdo(): PDO
    {
        return $this->base->pdo();
    }

    public function firstParkId(): int
    {
        return $this->base->firstParkId();
    }

    public function kingdomIdForPark(int $parkId): int
    {
        return $this->base->kingdomIdForPark($parkId);
    }

    public function parkOutsideKingdom(int $kingdomId): int
    {
        return $this->base->parkOutsideKingdom($kingdomId);
    }

    /** @return array{mundane_id: int, park_id: int, kingdom_id: int} */
    public function addPlayer(int $parkId, string $suffix = 'player', int $legendYear = 0): array
    {
        $player = $this->base->addPlayer($parkId, $suffix, $legendYear);
        $this->mundaneIds[] = $player['mundane_id'];

        return $player;
    }

    public function setLegend(int $mundaneId, int $year, bool $isLegend = true): void
    {
        $this->base->setLegend($mundaneId, $year, $isLegend);
    }

    public function addKingdomOfficer(int $kingdomId, int $homeParkId, string $suffix = 'kofficer', string $role = AUTH_EDIT): int
    {
        return $this->mundaneIds[] = $this->base->addKingdomOfficer($kingdomId, $homeParkId, $suffix, $role);
    }

    public function addParkOfficer(int $parkId, string $suffix = 'pofficer'): int
    {
        return $this->mundaneIds[] = $this->base->addParkOfficer($parkId, $suffix);
    }

    public function addOrkAdmin(int $homeParkId, string $suffix = 'admin'): int
    {
        return $this->mundaneIds[] = $this->base->addOrkAdmin($homeParkId, $suffix);
    }

    /** @param array<string, int> $scope any of park_id, kingdom_id, event_id, unit_id */
    public function addAuthorization(int $mundaneId, array $scope, string $role = AUTH_EDIT): int
    {
        return $this->base->addAuthorization($mundaneId, $scope, $role);
    }

    /** A live login row. Returns the token. */
    public function addSession(int $mundaneId): string
    {
        return $this->base->addSession($mundaneId);
    }

    public function addCourt(int $kingdomId, int $parkId, string $status = 'draft', int $recorderId = 0): int
    {
        return $this->courtIds[] = $this->base->addCourt($kingdomId, $parkId, $status, $recorderId);
    }

    public function addCourtLine(int $courtId, int $recipientId, int $givenById = 0, string $status = 'planned'): int
    {
        return $this->courtAwardIds[] = $this->base->addCourtLine($courtId, $recipientId, $givenById, $status);
    }

    /**
     * An item written as it stands, with the line's columns left alone.
     *
     * @param array<string, int|string> $overrides columns of court_regalia_item
     */
    public function addItem(int $caid, string $piece, array $overrides = []): int
    {
        $row = $overrides + ['court_award_id' => $caid, 'piece' => $piece, 'sort_order' => 1 + $this->count('court_regalia_item', "court_award_id = {$caid}")];
        $this->pdo()->prepare(
            'INSERT INTO ' . DB_PREFIX . 'court_regalia_item (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));

        return (int) $this->pdo()->lastInsertId();
    }

    /** Rows in an un-prefixed table matching a trusted WHERE clause. */
    public function count(string $table, string $where): int
    {
        return $this->base->count($table, $where);
    }

    /** One column of one row, by a trusted WHERE clause. */
    public function value(string $table, string $column, string $where): mixed
    {
        return $this->base->value($table, $column, $where);
    }

    public function cleanup(): void
    {
        $players = implode(',', array_map('intval', $this->mundaneIds) ?: [0]);
        // Lines the code under test added to this fixture's courts count too.
        $courts = implode(',', array_map('intval', $this->courtIds) ?: [0]);
        $lines = $this->pdo()
            ->query('SELECT court_award_id FROM ' . DB_PREFIX . "court_award WHERE court_id IN ({$courts})")
            ->fetchAll(PDO::FETCH_COLUMN);
        // 0 means "no court award" on an assignment, so it must never match here.
        $lines = implode(',', array_map('intval', array_merge($this->courtAwardIds, $lines)) ?: [-1]);

        foreach ([
            'regalia_profile' => "mundane_id IN ({$players})",
            'regalia_value' => "mundane_id IN ({$players})",
            'regalia_maker' => "mundane_id IN ({$players}) OR maker_id IN ({$players})",
            'regalia_coordinator' => "mundane_id IN ({$players}) OR appointed_by IN ({$players})",
            'regalia_assignment' => "mundane_id IN ({$players}) OR maker_id IN ({$players}) OR court_award_id IN ({$lines})",
            'court_regalia_item' => "court_award_id IN ({$lines})",
            // Every fixture player is ephemeral, so all of their notices go.
            'notification' => "mundane_id IN ({$players})",
        ] as $table => $where) {
            $this->pdo()->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE ' . $where);
        }

        $this->base->cleanup();
        $this->mundaneIds = $this->courtIds = $this->courtAwardIds = [];
    }
}
