<?php

declare(strict_types=1);

/**
 * W-06 fixture (kingdoms write): one realm with its five officer seats, the people who stand in front of it, and the
 * cleanup of every kingdom a test created through the API. Counts and deletes are scoped to the ids it owns; the
 * sandbox database is shared with parallel agents.
 *
 *   $kingdom        the realm under test, with a park and the seats a real kingdom has (Common::create_officers)
 *   $edit / $create officers holding the kingdom's `edit` / `create` grant
 *   $far            an officer of another kingdom (create grant there)
 *   $stranger       a player with no grants
 *   $admin          a global ORK admin
 *   $member         a plain member of the realm (a seat candidate)
 */
final class KingdomsWriteFixture
{
    public ApiFactsFixture $fx;
    public string $tag;
    public int $kingdom;
    public int $other;
    public int $park;
    public int $edit;
    public int $create;
    public int $far;
    public int $stranger;
    public int $admin;
    public int $member;
    /** @var list<int> kingdoms the test created (through the API or seedKingdom) */
    private array $kingdoms = [];
    /** @var list<int> */
    private array $players = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = 'KW' . bin2hex(random_bytes(3));
        $this->kingdom = $this->seedKingdom("{$this->tag} Realm");
        $this->other = $this->seedKingdom("{$this->tag} Other");
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$this->tag} Park", 'abbreviation' => 'KWP', 'active' => 'Active']);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->member = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->edit = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->create = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->far = $this->fx->player(['kingdom_id' => $this->other, 'park_id' => 0] + $plain);
        $this->admin = $this->fx->player(['kingdom_id' => $this->other, 'park_id' => 0] + $plain);
        $this->grant($this->edit, $this->kingdom, 'edit');
        $this->grant($this->create, $this->kingdom, 'create');
        $this->grant($this->far, $this->other, 'create');
        $this->fx->insert('authorization', ['mundane_id' => $this->admin, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);
    }

    public function grant(int $player, int $kingdom, string $role): int
    {
        return $this->fx->insert('authorization', ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => $kingdom, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** A kingdom row with the five seats and nothing else. */
    public function seedKingdom(string $name, int $parent = 0): int
    {
        $id = $this->fx->insert('kingdom', ['name' => $name, 'abbreviation' => $this->freeAbbreviation(), 'parent_kingdom_id' => $parent, 'active' => 'Active']);
        (new Common())->create_officers($id, 0);
        $this->kingdoms[] = $id;
        return $id;
    }

    /** A player of the given kingdom, removed in cleanup. */
    public function player(int $kingdom, array $extra = []): int
    {
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        return $this->fx->player(['kingdom_id' => $kingdom, 'park_id' => 0] + $extra + $plain);
    }

    /** An abbreviation no kingdom has (one to three of A-Z0-9). */
    public function freeAbbreviation(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        for ($i = 0; $i < 200; $i++) {
            $abbr = $alphabet[random_int(0, 35)] . $alphabet[random_int(0, 35)] . $alphabet[random_int(0, 35)];
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'kingdom WHERE abbreviation = ?');
            $st->execute([$abbr]);
            if ((int) $st->fetchColumn() === 0) {
                return $abbr;
            }
        }
        throw new RuntimeException('no free abbreviation');
    }

    /** Remembers a kingdom created through the API so cleanup() removes it with everything CreateKingdom set up. */
    public function track(int $kingdomId): void
    {
        $this->kingdoms[] = $kingdomId;
    }

    /** The id of a kingdom by its exact name, 0 when there is none. */
    public function kingdomByName(string $name): int
    {
        $st = $this->pdo->prepare('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE name = ?');
        $st->execute([$name]);
        return (int) $st->fetchColumn();
    }

    public function count(string $table, string $where, array $params): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . $table . ' WHERE ' . $where);
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    public function row(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return (array) ($st->fetch(PDO::FETCH_ASSOC) ?: []);
    }

    /** The configuration rows of a kingdom, key => decoded stored text. */
    public function configuration(int $kingdom): array
    {
        $st = $this->pdo->prepare('SELECT `key`, `value` FROM ' . DB_PREFIX . "configuration WHERE type = 'Kingdom' AND id = ?");
        $st->execute([$kingdom]);
        return array_column($st->fetchAll(PDO::FETCH_NUM), 1, 0);
    }

    public function cleanup(): void
    {
        $this->fx->cleanup();
        // anything created under this test's tag, even when the test died before it could track the id
        $st = $this->pdo->prepare('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE name LIKE ?');
        $st->execute([$this->tag . ' %']);
        $ids = array_values(array_unique([...$this->kingdoms, ...array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))]));
        if ($ids === []) {
            return;
        }
        $tables = $this->pdo->query(
            "SELECT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'kingdom_id' ORDER BY table_name"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            foreach ($tables as $table) {
                if ($table === DB_PREFIX . 'kingdom') {
                    continue;
                }
                $this->pdo->prepare('DELETE FROM `' . $table . '` WHERE kingdom_id = ?')->execute([$id]);
            }
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "configuration WHERE type = 'Kingdom' AND id = ?")->execute([$id]);
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Kingdom' AND entity_id = ?")->execute([$id]);
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ?')->execute([$id]);
        }
        $this->kingdoms = [];
    }
}
