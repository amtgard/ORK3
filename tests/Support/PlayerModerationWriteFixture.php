<?php

declare(strict_types=1);

/**
 * W-02 (player moderation writes) fixture: two kingdoms of one park each (A has a second park), players homed in
 * them and the officers the moderation policies distinguish. Everything is created through ApiFactsFixture and
 * removed by cleanup(), together with the danger_audit rows the domain writes for these players and orgs (scoped to
 * fixture ids: parallel worktrees share the sandbox database).
 *
 *   kA, parkA, parkA2  kingdom A and two of its parks; kB, parkB kingdom B and its park
 *   target             homed at parkA (the player the writes act on)
 *   parkEdit           park A, edit             parkCreate   park A, create
 *   park2Create        park A2, create          kingdomEdit  kingdom A, edit
 *   foreign            kingdom B, create        stranger     homed at parkA, no grant
 *   admin              the global-admin grant only (no scoped grant)
 */
final class PlayerModerationWriteFixture
{
    public ApiFactsFixture $fx;
    public int $kA;
    public int $kB;
    public int $parkA;
    public int $parkA2;
    public int $parkB;
    public int $target;
    public int $parkEdit;
    public int $parkCreate;
    public int $park2Create;
    public int $kingdomEdit;
    public int $foreign;
    public int $stranger;
    public int $admin;
    /** @var list<int> */
    private array $players = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $tag = bin2hex(random_bytes(3));
        $this->kA = $this->fx->insert('kingdom', ['name' => "W02-A$tag", 'abbreviation' => 'WA', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->kB = $this->fx->insert('kingdom', ['name' => "W02-B$tag", 'abbreviation' => 'WB', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->parkA = $this->fx->insert('park', ['kingdom_id' => $this->kA, 'name' => "W02parkA$tag", 'abbreviation' => 'PA', 'active' => 'Active']);
        $this->parkA2 = $this->fx->insert('park', ['kingdom_id' => $this->kA, 'name' => "W02parkA2$tag", 'abbreviation' => 'P2', 'active' => 'Active']);
        $this->parkB = $this->fx->insert('park', ['kingdom_id' => $this->kB, 'name' => "W02parkB$tag", 'abbreviation' => 'PB', 'active' => 'Active']);

        $this->target = $this->player($this->kA, $this->parkA);
        $this->parkEdit = $this->player($this->kA, $this->parkA);
        $this->parkCreate = $this->player($this->kA, $this->parkA);
        $this->park2Create = $this->player($this->kA, $this->parkA2);
        $this->kingdomEdit = $this->player($this->kA, $this->parkA);
        $this->foreign = $this->player($this->kB, $this->parkB);
        $this->stranger = $this->player($this->kA, $this->parkA);
        $this->admin = $this->player($this->kB, $this->parkB);

        $this->grant($this->parkEdit, ['park_id' => $this->parkA], 'edit');
        $this->grant($this->parkCreate, ['park_id' => $this->parkA], 'create');
        $this->grant($this->park2Create, ['park_id' => $this->parkA2], 'create');
        $this->grant($this->kingdomEdit, ['kingdom_id' => $this->kA], 'edit');
        $this->grant($this->foreign, ['kingdom_id' => $this->kB], 'create');
        $this->grant($this->admin, [], 'admin');
    }

    /** A fixture player (not a Legend, no waiver, active, unsuspended unless overridden). */
    public function player(int $kingdomId, int $parkId, array $overrides = []): int
    {
        $id = $this->fx->player($overrides + ['kingdom_id' => $kingdomId, 'park_id' => $parkId, 'is_legend' => 0, 'waivered' => 0]);
        $this->players[] = $id;
        return $id;
    }

    /** A grant row; `$scope` names the one scope column (none for the global-admin grant). */
    public function grant(int $who, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', array_merge(
            ['mundane_id' => $who, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role],
            $scope
        ));
    }

    /** One column of a player row, read fresh. */
    public function column(int $playerId, string $column): mixed
    {
        if (preg_match('/^[a-z_]+$/', $column) !== 1) {
            throw new InvalidArgumentException($column);
        }
        $st = $this->pdo->prepare('SELECT `' . $column . '` FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $st->execute([$playerId]);
        return $st->fetchColumn();
    }

    /** danger_audit rows for one player, newest first. @return list<array> */
    public function dangerAudit(string $entity, int $entityId, string $call): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'danger_audit WHERE entity = ? AND entity_id = ? AND method_call = ? ORDER BY danger_audit_id DESC');
        $st->execute([$entity, $entityId, $call]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function cleanup(): void
    {
        foreach ($this->players as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id = ?")->execute([$id]);
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'class_reconciliation WHERE mundane_id = ?')->execute([$id]);
        }
        foreach ([['Kingdom', $this->kA], ['Kingdom', $this->kB], ['Park', $this->parkA], ['Park', $this->parkA2], ['Park', $this->parkB]] as [$entity, $id]) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'danger_audit WHERE entity = ? AND entity_id = ?')->execute([$entity, $id]);
        }
        $this->fx->cleanup();
    }
}
