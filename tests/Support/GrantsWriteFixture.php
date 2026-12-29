<?php

declare(strict_types=1);

/**
 * W-08 (authorization grants) fixture: two kingdoms, parks in them, an event and a unit, and one player per authority
 * level the grant policies distinguish. Everything is created through ApiFactsFixture and removed by cleanup(), together
 * with every grant, roster row, seat and danger_audit row the API wrote for these players and orgs (scoped to fixture
 * ids: parallel worktrees share the sandbox database).
 *
 *   kA, parkA, parkA2   kingdom A and two of its parks      kB, parkB   kingdom B and its park
 *   event               an event of kingdom A at parkA       unit        a household with no roster
 *   kingdomCreate       kingdom A, create                    kingdomEdit kingdom A, edit
 *   parkCreate          park A, create                       parkEdit    park A, edit
 *   foreign             kingdom B, create                    eventOwner  owns `event`, no grant
 *   unitCreate          unit, create                         grantee     homed at parkA, no grant
 *   grantee2            homed at parkB, no grant             legend      a Legend homed at parkA
 *   admin               the global-admin grant only
 */
final class GrantsWriteFixture
{
    public ApiFactsFixture $fx;
    public int $kA;
    public int $kB;
    public int $parkA;
    public int $parkA2;
    public int $parkB;
    public int $event;
    public int $unit;
    public int $kingdomCreate;
    public int $kingdomEdit;
    public int $parkCreate;
    public int $parkEdit;
    public int $foreign;
    public int $eventOwner;
    public int $unitCreate;
    public int $grantee;
    public int $grantee2;
    public int $legend;
    public int $admin;
    /** @var list<int> */
    private array $players = [];
    /** @var list<int> */
    private array $events = [];
    /** @var list<int> */
    private array $units = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $tag = bin2hex(random_bytes(3));
        $this->kA = $this->fx->insert('kingdom', ['name' => "W08-A$tag", 'abbreviation' => 'GA', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->kB = $this->fx->insert('kingdom', ['name' => "W08-B$tag", 'abbreviation' => 'GB', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->parkA = $this->fx->insert('park', ['kingdom_id' => $this->kA, 'name' => "W08parkA$tag", 'abbreviation' => 'PA', 'active' => 'Active']);
        $this->parkA2 = $this->fx->insert('park', ['kingdom_id' => $this->kA, 'name' => "W08parkA2$tag", 'abbreviation' => 'P2', 'active' => 'Active']);
        $this->parkB = $this->fx->insert('park', ['kingdom_id' => $this->kB, 'name' => "W08parkB$tag", 'abbreviation' => 'PB', 'active' => 'Active']);

        $this->kingdomCreate = $this->player($this->kA, $this->parkA, "W08 kingdom create $tag");
        $this->kingdomEdit = $this->player($this->kA, $this->parkA, "W08 kingdom edit $tag");
        $this->parkCreate = $this->player($this->kA, $this->parkA, "W08 park create $tag");
        $this->parkEdit = $this->player($this->kA, $this->parkA, "W08 park edit $tag");
        $this->foreign = $this->player($this->kB, $this->parkB, "W08 foreign $tag");
        $this->eventOwner = $this->player($this->kA, $this->parkA, "W08 event owner $tag");
        $this->unitCreate = $this->player($this->kA, $this->parkA, "W08 unit create $tag");
        $this->grantee = $this->player($this->kA, $this->parkA, "W08 grantee $tag");
        $this->grantee2 = $this->player($this->kB, $this->parkB, "W08 grantee two $tag");
        $this->legend = $this->player($this->kA, $this->parkA, "W08 legend $tag", ['is_legend' => 1]);
        $this->admin = $this->player($this->kB, $this->parkB, "W08 admin $tag");

        $this->event = $this->event(['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'mundane_id' => $this->eventOwner, 'unit_id' => 0, 'name' => "W08 event $tag", 'status' => 'published']);
        $this->unit = $this->unit("W08 unit $tag");

        $this->grant($this->kingdomCreate, ['kingdom_id' => $this->kA], 'create');
        $this->grant($this->kingdomEdit, ['kingdom_id' => $this->kA], 'edit');
        $this->grant($this->parkCreate, ['park_id' => $this->parkA], 'create');
        $this->grant($this->parkEdit, ['park_id' => $this->parkA], 'edit');
        $this->grant($this->foreign, ['kingdom_id' => $this->kB], 'create');
        $this->grant($this->unitCreate, ['unit_id' => $this->unit], 'create');
        $this->grant($this->admin, [], 'admin');
    }

    /** A fixture player (not a Legend unless overridden), with a findable persona. */
    public function player(int $kingdomId, int $parkId, string $persona, array $overrides = []): int
    {
        $id = $this->fx->player($overrides + ['kingdom_id' => $kingdomId, 'park_id' => $parkId, 'is_legend' => 0, 'persona' => $persona]);
        $this->players[] = $id;
        return $id;
    }

    /** An event row; removed with its grants in cleanup(). */
    public function event(array $values): int
    {
        $id = $this->fx->insert('event', $values);
        $this->events[] = $id;
        return $id;
    }

    /** A household with no roster; removed with its roster rows in cleanup(). */
    public function unit(string $name): int
    {
        $id = $this->fx->insert('unit', ['type' => 'Household', 'name' => $name, 'active' => 'Active']);
        $this->units[] = $id;
        return $id;
    }

    /** A grant row; `$scope` names the scope columns (none for the global-admin grant). */
    public function grant(int $who, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', array_merge(
            ['mundane_id' => $who, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role],
            $scope
        ));
    }

    /** An officer seat pointing at a grant (the seat is what makes a grant officer-backed). */
    public function seat(int $who, int $kingdomId, int $parkId, string $role, int $authorizationId): int
    {
        return $this->fx->insert('officer', ['kingdom_id' => $kingdomId, 'park_id' => $parkId, 'mundane_id' => $who, 'role' => $role, 'system' => 0, 'authorization_id' => $authorizationId]);
    }

    /** Grant rows of one player whose scope columns match `$scope` exactly (the others zero). @return list<array> */
    public function grantsOf(int $who, array $scope): array
    {
        $cols = array_merge(['park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0], $scope);
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ? AND park_id = ? AND kingdom_id = ? AND event_id = ? AND unit_id = ? ORDER BY authorization_id');
        $st->execute([$who, $cols['park_id'], $cols['kingdom_id'], $cols['event_id'], $cols['unit_id']]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Every grant row of one player. */
    public function grantCount(int $who): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ?');
        $st->execute([$who]);
        return (int) $st->fetchColumn();
    }

    public function grantExists(int $authorizationId): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'authorization WHERE authorization_id = ?');
        $st->execute([$authorizationId]);
        return (int) $st->fetchColumn() === 1;
    }

    /** Roster rows of one player in one unit. @return list<array> */
    public function membership(int $unitId, int $who): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'unit_mundane WHERE unit_id = ? AND mundane_id = ?');
        $st->execute([$unitId, $who]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** danger_audit rows for one player and call, newest first. @return list<array> */
    public function dangerAudit(int $playerId, string $call): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id = ? AND method_call = ? ORDER BY danger_audit_id DESC");
        $st->execute([$playerId, $call]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function cleanup(): void
    {
        $p = DB_PREFIX;
        foreach ($this->players as $id) {
            $this->pdo->prepare("DELETE FROM {$p}danger_audit WHERE entity = 'Player' AND entity_id = ?")->execute([$id]);
            $this->pdo->prepare("DELETE FROM {$p}authorization WHERE mundane_id = ?")->execute([$id]);
            $this->pdo->prepare("DELETE FROM {$p}officer WHERE mundane_id = ?")->execute([$id]);
        }
        foreach ($this->units as $id) {
            $this->pdo->prepare("DELETE FROM {$p}unit_mundane WHERE unit_id = ?")->execute([$id]);
        }
        $this->fx->cleanup();
    }
}
