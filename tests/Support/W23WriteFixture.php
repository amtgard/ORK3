<?php

declare(strict_types=1);

/**
 * W-23 (account flows) fixture: a kingdom with an active park and a retired park, a far kingdom and park, a park
 * officer holding `create` (the role CreateSelfRegLink needs), one holding only `edit`, a far park officer, a plain
 * player and an ORK admin with no other grant. Everything it seeds or tracks is removed by cleanup(): players registered
 * through the API (with their sessions, attendance, design rows, credentials and DangerAudit rows), the fixture parks'
 * self-registration links (and the SelfRegister DangerAudit rows that name their tokens), and idempotency rows by key.
 * Counts are always scoped to these ids.
 *
 * Every email address the fixture or its tests use is under example.invalid (RFC 2606): nothing is ever mailed.
 */
final class W23WriteFixture
{
    public ApiFactsFixture $fx;
    public string $tag;
    public int $kingdom;
    public int $park;
    public int $retiredPark;
    public int $farKingdom;
    public int $farPark;
    /** Park `create` grant on $park. */
    public int $creator;
    /** Park `edit` grant on $park only (not enough for a link). */
    public int $editor;
    /** Park `create` grant on $farPark. */
    public int $farCreator;
    /** Park `create` grant on $retiredPark. */
    public int $retiredCreator;
    public int $stranger;
    /** Global admin grant only. */
    public int $admin;
    /** @var list<int> every player to remove: seeded and registered */
    private array $players = [];
    /** @var list<int> the players the fixture seeded */
    private array $seeded = [];
    /** @var list<string> */
    private array $idempotency = [];
    /** @var list<string> */
    private array $credentials = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "W23K$t", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "W23P$t", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->retiredPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "W23R$t", 'abbreviation' => 'WR', 'active' => 'Retired']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "W23F$t", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "W23FP$t", 'abbreviation' => 'WF', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark];
        $this->creator = $this->player($home);
        $this->editor = $this->player($home);
        $this->farCreator = $this->player($far);
        $this->retiredCreator = $this->player($home);
        $this->stranger = $this->player($far);
        $this->admin = $this->player($far);
        $this->grant($this->creator, ['park_id' => $this->park], 'create');
        $this->grant($this->editor, ['park_id' => $this->park], 'edit');
        $this->grant($this->farCreator, ['park_id' => $this->farPark], 'create');
        $this->grant($this->retiredCreator, ['park_id' => $this->retiredPark], 'create');
        $this->grant($this->admin, [], 'admin');
    }

    public function player(array $values): int
    {
        $id = $this->fx->player($values + ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0,
            'suspended_at' => null, 'suspension' => '', 'given_name' => 'Given', 'surname' => 'Sur', 'email' => 'w23-' . $this->tag . '@example.invalid',
            'other_name' => '', 'reeve_qualified' => 0]);
        $this->players[] = $id;
        $this->seeded[] = $id;
        return $id;
    }

    public function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', $scope + ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** A player created through the API: removed in cleanup with everything hanging off it. */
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

    /** Records the ork_credential row the registration wrote (the table has no owner column), so cleanup removes it. */
    public function trackCredential(int $player, string $password): void
    {
        $salt = (string) $this->column($player, 'password_salt');
        $user = (string) $this->column($player, 'username');
        $this->credentials[] = Authorization::CryptStrip512(trim($salt) . trim(strtoupper(trim($user)) . trim($password)), $salt);
    }

    public function column(int $player, string $column): ?string
    {
        $st = $this->pdo->prepare('SELECT `' . $column . '` FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $st->execute([$player]);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? null : (string) $v;
    }

    /** Inserts a self-registration link row directly (for expired, used and other-park cases). Returns its token. */
    public function link(int $park, int $by, string $expiresAt, ?int $usedBy = null): string
    {
        $token = bin2hex(random_bytes(24));
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'selfreg_link (token, park_id, created_by, created_at, expires_at, used_by) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$token, $park, $by, date('Y-m-d H:i:s'), $expiresAt, $usedBy]);
        return $token;
    }

    /** The link row of a token, or null. */
    public function linkRow(string $token): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'selfreg_link WHERE token = ?');
        $st->execute([$token]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Link rows of the fixture's parks. */
    public function linkCount(): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'selfreg_link WHERE park_id IN (?, ?, ?)');
        $st->execute([$this->park, $this->retiredPark, $this->farPark]);
        return (int) $st->fetchColumn();
    }

    /** Players homed in the fixture's parks (registrations land there). */
    public function homedCount(): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane WHERE park_id IN (?, ?, ?)');
        $st->execute([$this->park, $this->retiredPark, $this->farPark]);
        return (int) $st->fetchColumn();
    }

    /** Ids of players registered into the fixture's parks that the fixture did not seed. @return list<int> */
    public function registeredIds(): array
    {
        $st = $this->pdo->prepare('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE park_id IN (?, ?, ?) ORDER BY mundane_id');
        $st->execute([$this->park, $this->retiredPark, $this->farPark]);
        return array_values(array_diff(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), $this->seeded));
    }

    public function sessionCount(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public function rows(string $table, string $column, int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . $table . ' WHERE `' . $column . '` = ?');
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Leak canary: rows of the audit, idempotency and DangerAudit tables written in the last hour that hold $secret. @return list<string> */
    public function canaryRows(string $secret, bool $withDangerAudit = true): array
    {
        $like = '%' . $secret . '%';
        $hits = [];
        $st = $this->pdo->prepare('SELECT api_audit_id FROM ' . DB_PREFIX . 'api_audit WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR AND (detail LIKE ? OR target LIKE ? OR operation LIKE ?)');
        $st->execute([$like, $like, $like]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $hits[] = 'api_audit:' . $id;
        }
        foreach ($this->idempotency as $key) {
            $st = $this->pdo->prepare('SELECT api_idempotency_id FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ? AND (request_hash LIKE ? OR response_body LIKE ? OR response_headers LIKE ?)');
            $st->execute([hash('sha256', $key), $like, $like, $like]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $hits[] = 'api_idempotency:' . $id;
            }
        }
        if ($withDangerAudit) {
            $st = $this->pdo->prepare('SELECT danger_audit_id FROM ' . DB_PREFIX . 'danger_audit WHERE modified_at >= NOW() - INTERVAL 1 DAY AND (parameters LIKE ? OR prior_state LIKE ? OR post_state LIKE ?)');
            $st->execute([$like, $like, $like]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $hits[] = 'danger_audit:' . $id;
            }
        }
        return $hits;
    }

    public function cleanup(): void
    {
        foreach ($this->idempotency as $key) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $key)]);
        }
        foreach (array_unique($this->credentials) as $key) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?')->execute([$key]);
        }
        // Registrations: every player homed in a fixture park that the fixture did not seed.
        foreach ($this->registeredIds() as $id) {
            $this->players[] = $id;
        }
        $parks = [$this->park, $this->retiredPark, $this->farPark];
        $st = $this->pdo->prepare('SELECT token FROM ' . DB_PREFIX . 'selfreg_link WHERE park_id IN (?, ?, ?)');
        $st->execute($parks);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $token) {
            // The domain's own SelfRegister DangerAudit rows name the token (failures carry entity id 0).
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Player::SelfRegister' AND parameters LIKE ?")->execute(['%' . $token . '%']);
        }
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'selfreg_link WHERE park_id IN (?, ?, ?)')->execute($parks);
        foreach (array_unique($this->players) as $id) {
            foreach (['mundane_design', 'session', 'attendance'] as $table) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . $table . ' WHERE mundane_id = ?')->execute([$id]);
            }
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id = ?")->execute([$id]);
        }
        $this->fx->cleanup();
        foreach (array_unique($this->players) as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?')->execute([$id]);
        }
        $this->players = [];
        $this->seeded = [];
        $this->idempotency = [];
        $this->credentials = [];
    }
}

/** A limiter store whose keys under the given prefixes are unreachable; every other key goes to the inner store. */
final class W23DownForBucketsStore implements \Ork\Api\RateLimit\Store
{
    /** @param list<string> $prefixes */
    public function __construct(private readonly \Ork\Api\RateLimit\Store $inner, private readonly array $prefixes)
    {
    }

    private function down(string $key): void
    {
        foreach ($this->prefixes as $p) {
            if (str_starts_with($key, $p)) {
                throw new \RuntimeException('store unreachable');
            }
        }
    }

    public function increment(string $key, int $by, int $ttl): int
    {
        $this->down($key);
        return $this->inner->increment($key, $by, $ttl);
    }

    public function decrement(string $key, int $by): void
    {
        $this->down($key);
        $this->inner->decrement($key, $by);
    }

    public function add(string $key, int|string $value, int $ttl): bool
    {
        $this->down($key);
        return $this->inner->add($key, $value, $ttl);
    }

    public function set(string $key, int|string $value, int $ttl): void
    {
        $this->down($key);
        $this->inner->set($key, $value, $ttl);
    }

    public function get(string $key): int|string|null
    {
        $this->down($key);
        return $this->inner->get($key);
    }

    public function delete(string $key): void
    {
        $this->down($key);
        $this->inner->delete($key);
    }
}
