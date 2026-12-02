<?php

declare(strict_types=1);

/**
 * W-01 (Players write I) fixture: a kingdom and park with a target player, a home-park officer, a far officer, a
 * stranger and three ORK admins (one with no grant, one homed in the park as a protected target, one holding a real
 * park grant). Everything it seeds or tracks (players created through the API, their design rows, DangerAudit and
 * idempotency rows, milestones) is removed by cleanup(). Counts are always scoped to these ids or unique names.
 */
final class W01WriteFixture
{
    public ApiFactsFixture $fx;
    public int $kingdom;
    public int $park;
    public int $farKingdom;
    public int $farPark;
    public int $target;
    public int $stranger;
    public int $officer;
    /** Holds a park `create` grant (the role CreatePlayer needs; `edit` does not imply it). */
    public int $creator;
    public int $farOfficer;
    public int $admin;
    public int $adminTarget;
    public int $adminWithPark;
    /** @var list<int> */
    private array $players = [];
    /** @var list<string> */
    private array $idempotency = [];
    /** @var list<string> ork_credential keys this test caused (the table has no owner column, so each is tracked by value) */
    private array $credentials = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $tag = bin2hex(random_bytes(2));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "W01K$tag", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "W01P$tag", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "W01F$tag", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "W01FP$tag", 'abbreviation' => 'WF', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark];
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '',
            'given_name' => 'Given', 'surname' => 'Sur', 'email' => 'w01@example.org', 'other_name' => '', 'reeve_qualified' => 0];
        $this->target = $this->player(['persona' => 'Target Persona'] + $home + $plain);
        $this->stranger = $this->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->officer = $this->player($home + $plain);
        $this->creator = $this->player($home + $plain);
        $this->farOfficer = $this->player($far + $plain);
        $this->admin = $this->player($far + $plain);
        $this->adminTarget = $this->player(['given_name' => 'AdminGiven'] + $home + $plain);
        $this->adminWithPark = $this->player($far + $plain);
        $this->grant($this->officer, ['park_id' => $this->park], 'edit');
        $this->grant($this->creator, ['park_id' => $this->park], 'create');
        $this->grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');
        $this->grant($this->admin, [], 'admin');
        $this->grant($this->adminTarget, [], 'admin');
        $this->grant($this->adminWithPark, [], 'admin');
        $this->grant($this->adminWithPark, ['park_id' => $this->park], 'edit');
    }

    /** A seeded player with a paired design row (removed in cleanup). */
    public function player(array $values): int
    {
        $id = $this->fx->player($values);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_design (mundane_id) VALUES (?)')->execute([$id]);
        $this->players[] = $id;
        return $id;
    }

    public function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', $scope + ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** A player created through the API: removed in cleanup with its design row. */
    public function trackPlayer(int $id): void
    {
        if ($id > 0) {
            $this->players[] = $id;
        }
    }

    public function trackIdempotency(string $key): void
    {
        $this->idempotency[] = $key;
    }

    public function column(int $player, string $column): ?string
    {
        $st = $this->pdo->prepare('SELECT `' . $column . '` FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $st->execute([$player]);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? null : (string) $v;
    }

    public function design(int $player, string $column): ?string
    {
        $st = $this->pdo->prepare('SELECT `' . $column . '` FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?');
        $st->execute([$player]);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? null : (string) $v;
    }

    public function set(int $player, array $values): void
    {
        $this->fx->updatePlayer($player, $values);
    }

    /** Players whose username is $name or $name plus a collision suffix. */
    public function countUsernamesLike(string $name): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane WHERE username = ? OR username LIKE ?');
        $st->execute([$name, $name . '-%']);
        return (int) $st->fetchColumn();
    }

    /** Leak canary: DangerAudit rows of the fixture's players and recent API audit rows that contain $secret. @return list<string> */
    public function canaryRows(string $secret): array
    {
        $hits = [];
        $ids = $this->players;
        if ($ids !== []) {
            $in = implode(',', array_map('intval', $ids));
            $st = $this->pdo->prepare('SELECT danger_audit_id FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id IN ($in) "
                . 'AND (parameters LIKE ? OR prior_state LIKE ? OR post_state LIKE ?)');
            $like = '%' . $secret . '%';
            $st->execute([$like, $like, $like]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $hits[] = 'danger_audit:' . $id;
            }
        }
        foreach ($this->idempotency as $key) {
            // I-1 canary: neither the stored request hash nor the stored response may hold the plaintext.
            $st = $this->pdo->prepare('SELECT api_idempotency_id FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ? AND (request_hash LIKE ? OR response_body LIKE ? OR response_headers LIKE ?)');
            $like = '%' . $secret . '%';
            $st->execute([hash('sha256', $key), $like, $like, $like]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $hits[] = 'api_idempotency:' . $id;
            }
        }
        $st = $this->pdo->prepare('SELECT api_audit_id FROM ' . DB_PREFIX . 'api_audit WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR AND detail LIKE ?');
        $st->execute(['%' . $secret . '%']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $hits[] = 'api_audit:' . $id;
        }
        return $hits;
    }

    /** by_whom_id of the DangerAudit rows of one method on one player. @return list<int> */
    public function dangerAuditActors(int $player, string $method): array
    {
        $st = $this->pdo->prepare('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id = ? AND method_call = ? ORDER BY danger_audit_id");
        $st->execute([$player, $method]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Gives a player a known password in the current (username-prefixed) form; returns their username. */
    public function setPassword(int $player, string $password): string
    {
        $user = (string) $this->column($player, 'username');
        $salt = bin2hex(random_bytes(8));
        $this->set($player, ['password_salt' => $salt]);
        Authorization::SaltPassword($salt, strtoupper($user) . $password, date('Y-m-d H:i:s', time() + 86400));
        $this->trackCredential($player, $password);
        return $user;
    }

    /**
     * Records the ork_credential row of $player's current salt and username with $password, so cleanup() removes it. Call
     * it after every successful API write that stores a password (create, credentials change, a rename that re-salts).
     */
    public function trackCredential(int $player, string $password): void
    {
        $salt = (string) $this->column($player, 'password_salt');
        $user = (string) $this->column($player, 'username');
        $this->credentials[] = Authorization::CryptStrip512(trim($salt) . trim(strtoupper(trim($user)) . trim($password)), $salt);
    }

    /** The dietary row of a player, or null. */
    public function dietary(int $player): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'mundane_dietary WHERE mundane_id = ?');
        $st->execute([$player]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<string> the ork_credential keys tracked so far (M-8 self-check) */
    public function credentialKeys(): array
    {
        return $this->credentials;
    }

    /** A player homed in the fixture park holding a grant (kingdom/park scope) — e.g. a Monarch homed in the park. */
    public function officerHomedInPark(array $scope, string $role = 'edit', array $extra = []): int
    {
        $id = $this->player($extra + ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0,
            'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '', 'email' => 'officer@example.org', 'given_name' => 'Given']);
        if ($scope !== []) {
            $this->grant($id, $scope, $role);
        }
        return $id;
    }

    /** Sessions of a player (credentials tests). */
    public function sessionCount(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    public function cleanup(): void
    {
        foreach ($this->idempotency as $key) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $key)]);
        }
        foreach (array_unique($this->credentials) as $key) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?')->execute([$key]);
        }
        foreach (array_unique($this->players) as $id) {
            foreach (['mundane_design', 'player_milestones', 'mundane_dietary', 'session'] as $table) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . $table . ' WHERE mundane_id = ?')->execute([$id]);
            }
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id = ?")->execute([$id]);
        }
        $this->fx->cleanup();
        foreach (array_unique($this->players) as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?')->execute([$id]);
        }
        $this->players = [];
        $this->idempotency = [];
        $this->credentials = [];
    }
}
