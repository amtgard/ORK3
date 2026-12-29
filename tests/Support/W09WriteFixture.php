<?php

declare(strict_types=1);

/**
 * W-09 fixture (units write): a kingdom with a park, the people who stand in front of a unit, and the cleanup of every
 * unit a test created through the API. Counts and deletes are scoped to the ids it owns (the sandbox database is shared
 * with parallel agents).
 *
 *   $unit        a household owned by $manager, with $manager (lord, grant) and $member (member) on the roster
 *   $company     a company of $manager's park-mate, no manager grant (claimable)
 *   $manager     holds the unit `create` grant on $unit
 *   $member      plain active member of $unit
 *   $officer     park `edit` officer of the park both $manager and $member live in (a unit officer over $unit)
 *   $far         an officer of another kingdom, and $stranger a player with no grants
 *   $admin       a global ORK admin
 *   $legend      a Legend of the park
 */
final class W09WriteFixture
{
    public ApiFactsFixture $fx;
    public string $tag;
    public int $kingdom;
    public int $park;
    public int $farKingdom;
    public int $farPark;
    public int $manager;
    public int $member;
    public int $officer;
    public int $far;
    public int $stranger;
    public int $admin;
    public int $legend;
    public int $unit;
    public int $unitManagerMember;
    public int $unitMemberMember;
    /** @var list<int> units seeded or created by the test */
    private array $units = [];
    /** @var list<int> */
    private array $players = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = 'UW' . strtoupper(bin2hex(random_bytes(3)));
        $t = $this->tag;
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "{$t}K", 'abbreviation' => 'UW', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$t}P", 'abbreviation' => 'UP', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "{$t}F", 'abbreviation' => 'UF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "{$t}G", 'abbreviation' => 'UG', 'active' => 'Active']);

        $this->manager = $this->person('Mgr');
        $this->member = $this->person('Mem');
        $this->officer = $this->person('Off');
        $this->legend = $this->person('Leg', ['is_legend' => 1]);
        $this->far = $this->person('Far', ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        $this->stranger = $this->person('Str', ['kingdom_id' => 0, 'park_id' => 0]);
        $this->admin = $this->person('Adm', ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        $this->grantPark($this->officer, $this->park, 'edit');
        $this->grantPark($this->far, $this->farPark, 'create');
        $this->fx->insert('authorization', ['mundane_id' => $this->admin, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);

        $this->unit = $this->unit("$t House", 'Household');
        $this->grantUnit($this->manager, $this->unit);
        $this->unitManagerMember = $this->addMember($this->unit, $this->manager, 'lord', 'Head of House');
        $this->unitMemberMember = $this->addMember($this->unit, $this->member, 'member', 'Squire');
    }

    /** A player of the fixture park with a unique persona; overrides win. */
    public function person(string $label, array $over = []): int
    {
        return $this->players[] = $this->fx->player($over + [
            'persona' => "{$this->tag}-$label", 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'company_id' => 0,
            'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null,
        ]);
    }

    public function grantPark(int $player, int $park, string $role): int
    {
        return $this->fx->insert('authorization', ['mundane_id' => $player, 'park_id' => $park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    public function grantUnit(int $player, int $unit, string $role = 'create'): int
    {
        return $this->fx->insert('authorization', ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => $unit, 'role' => $role]);
    }

    public function unit(string $name, string $type = 'Household', string $active = 'Active'): int
    {
        $id = $this->fx->insert('unit', ['name' => $name, 'type' => $type, 'active' => $active, 'description' => '', 'history' => '', 'url' => '', 'has_heraldry' => 0]);
        $this->units[] = $id;
        return $id;
    }

    public function addMember(int $unit, int $player, string $role = 'member', string $title = '', string $active = 'Active'): int
    {
        return $this->fx->insert('unit_mundane', ['unit_id' => $unit, 'mundane_id' => $player, 'role' => $role, 'title' => $title, 'active' => $active]);
    }

    /** A unit the API created: removed with the rest. */
    public function track(int $unitId): int
    {
        $this->units[] = $unitId;
        return $unitId;
    }

    /** @return array<string,mixed> */
    public function row(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return (array) ($st->fetch(PDO::FETCH_ASSOC) ?: []);
    }

    public function count(string $table, string $where, array $params): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . $table . ' WHERE ' . $where);
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    /** The unit row. @return array<string,mixed> */
    public function unitRow(int $unit): array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'unit WHERE unit_id = ?', [$unit]);
    }

    /** The newest danger_audit row for a domain call on an entity. @return array<string,mixed> */
    public function audit(string $call, string $entity, int $entityId): array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'danger_audit WHERE method_call = ? AND entity = ? AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1', [$call, $entity, $entityId]);
    }

    public function cleanup(): void
    {
        $p = DB_PREFIX;
        $players = implode(',', array_map('intval', $this->playerIds()));
        if ($this->units !== []) {
            $in = implode(',', array_map('intval', $this->units));
            $this->pdo->exec("DELETE FROM {$p}unit_mundane WHERE unit_id IN ($in)");
            $this->pdo->exec("DELETE FROM {$p}authorization WHERE unit_id IN ($in)");
            $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE entity = 'Unit' AND entity_id IN ($in)");
            $this->pdo->exec("DELETE FROM {$p}unit WHERE unit_id IN ($in)");
        }
        $this->pdo->exec("DELETE FROM {$p}danger_audit WHERE entity = 'Player' AND entity_id IN ($players)");
        $this->pdo->exec("DELETE FROM {$p}authorization WHERE mundane_id IN ($players)");
        $this->fx->cleanup();
    }

    /** @return list<int> */
    private function playerIds(): array
    {
        return $this->players === [] ? [0] : $this->players;
    }
}
