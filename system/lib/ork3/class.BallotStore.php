<?php

/** A refusal the person can act on; the message is shown to them as written. */
class BallotRefusal extends RuntimeException
{
    // ballot.js hands these to the scripts as err.code, so the numbers are repeated there.
    public const NOT_ALLOWED  = 3;
    public const NEEDS_REASON = 8;
    public const CONFLICT     = 9; // someone else saved first

    public static function notAllowed(string $message): self
    {
        return new self($message, self::NOT_ALLOWED);
    }

    /** A row could not be held because someone else kept it too long. */
    public static function busy(): self
    {
        return new self('Someone else is changing this right now. Try again in a moment.');
    }
}

/**
 * Bound-parameter SQL helpers and org lookups shared by Ballot and Corpora.
 * Not a domain of its own.
 */
class BallotStore extends Ork3
{
    // -- SQL -------------------------------------------------------------------

    private static bool $wide = false;

    /**
     * Runs $work with the connection speaking utf8mb4, as this module's tables do. The
     * site's own connection is three-byte utf8, which turns an emoji into question
     * marks, and it is put back afterwards so nothing else on it changes.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function wide(callable $work)
    {
        static $names = null;
        if (self::$wide) {
            return $work();
        }
        $this->db->Clear();
        if ($names === null) {
            $rs    = $this->db->DataSet('SELECT @@character_set_client AS cs, @@collation_connection AS co');
            $prior = $rs && $rs->Next() ? $rs->CurrentFieldSet() : [];
            $names = preg_match('/^\w+$/', (string) ($prior['cs'] ?? '')) && preg_match('/^\w+$/', (string) ($prior['co'] ?? '')) ? $prior['cs'] . ' COLLATE ' . $prior['co'] : '';
        }
        if ($names === '') {
            return $work();
        }
        $this->db->Execute('SET NAMES utf8mb4');
        self::$wide = true;
        try {
            return $work();
        } finally {
            self::$wide = false;
            $this->db->Clear();
            $this->db->Execute('SET NAMES ' . $names);
            $this->db->Clear();
        }
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $sql, array $params = []): array
    {
        $read = function () use ($sql, $params) {
            $this->db->Clear();
            $this->bind($params);
            $rs  = $this->db->DataSet($sql);
            $out = [];
            while ($rs && $rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
            $this->db->Clear();
            return $out;
        };
        // Only these tables hold four-byte characters.
        return preg_match('/' . DB_PREFIX . '(ballot|corpora_)/', $sql) ? $this->wide($read) : $read();
    }

    protected function row(string $sql, array $params = []): ?array
    {
        return $this->rows($sql, $params)[0] ?? null;
    }

    /**
     * Reads rows and holds them for the rest of the transaction. The database layer
     * reports a lock it could not get as no rows, so none is checked for that:
     * carrying on would change things on the strength of a lock nobody has.
     *
     * @return list<array<string, mixed>>
     */
    protected function locked(string $sql, array $params, string $how = 'FOR UPDATE'): array
    {
        $rows = $this->rows($sql . ' ' . $how, $params);
        if (!$rows && $this->rows($sql, $params)) {
            throw BallotRefusal::busy();
        }
        return $rows;
    }

    /** Runs a write; a failed one throws, so a transaction around it rolls back. */
    protected function run(string $sql, array $params = []): void
    {
        $ok = $this->wide(function () use ($sql, $params) {
            $this->db->Clear();
            $this->bind($params);
            $ok = $this->db->ExecuteChecked($sql);
            $this->db->Clear();
            return $ok;
        });
        if (!$ok) {
            throw new RuntimeException('A ballot write failed.');
        }
    }

    /** @param array<string, mixed> $values column => value */
    protected function insert(string $table, array $values): int
    {
        $cols = array_keys($values);
        // The id has to be read before anything else runs on the connection.
        return $this->wide(function () use ($table, $cols, $values) {
            $this->run('INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')', $values);
            return (int) $this->db->GetLastInsertId();
        });
    }

    /** @param array<string, mixed> $values column => value */
    protected function patch(string $table, string $key, int $id, array $values): void
    {
        if (!$values) {
            return;
        }
        $set = implode(', ', array_map(fn ($c) => $c . ' = :' . $c, array_keys($values)));
        $this->run('UPDATE ' . DB_PREFIX . $table . ' SET ' . $set . ' WHERE ' . $key . ' = ' . $id, $values);
    }

    /**
     * Runs $work in one transaction, or inside the caller's if there is one.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    protected function atomically(callable $work)
    {
        if ($this->db->InTrans()) {
            return $work();
        }
        $this->db->BeginTrans();
        try {
            $result = $work();
            $this->db->CommitTrans();
            return $result;
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            throw $e;
        }
    }

    /**
     * Runs $work in a transaction that holds a row from the start, so what $work reads
     * and checks stays true until it is done. Do every check inside $work.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    protected function holding(string $table, string $key, int $id, callable $work)
    {
        return $this->atomically(function () use ($table, $key, $id, $work) {
            $this->locked('SELECT ' . $key . ' FROM ' . DB_PREFIX . $table . ' WHERE ' . $key . ' = :id', ['id' => $id]);
            return $work();
        });
    }

    protected static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function bind(array $params): void
    {
        if ($params) {
            $data = [];
            foreach ($params as $k => $v) {
                $data[':' . $k] = is_bool($v) ? (int) $v : $v;
            }
            $this->db->SetData($data);
        }
    }

    /** PHP's clock, not the database server's, which may keep another zone. */
    protected static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    // -- input -------------------------------------------------------------------

    protected static function clip($value, int $max): string
    {
        return mb_substr(trim((string) $value), 0, $max);
    }

    protected static function orNull($value, int $max): ?string
    {
        $v = self::clip($value, $max);
        return $v === '' ? null : $v;
    }

    /** 'Y-m-d H:i:s' from a datetime-local field, or null when blank. */
    protected static function moment($value): ?string
    {
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        $t = strtotime($v);
        if ($t === false || $t < strtotime('2000-01-01') || $t > strtotime('+10 years')) {
            throw new BallotRefusal('That date was not understood.');
        }
        return date('Y-m-d H:i:s', $t);
    }

    protected static function url($value): ?string
    {
        $v = self::clip($value, 300);
        if ($v === '') {
            return null;
        }
        if (!preg_match('~^https?://~i', $v) || filter_var($v, FILTER_VALIDATE_URL) === false) {
            throw new BallotRefusal('Links must start with https://');
        }
        return $v;
    }

    // -- people and places -----------------------------------------------------

    public function kingdomOf(string $scopeType, int $scopeId): int
    {
        if ($scopeType === 'kingdom') {
            return $scopeId;
        }
        $r = $this->row('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = :id', ['id' => $scopeId]);
        return (int) ($r['kingdom_id'] ?? 0);
    }

    public function scopeName(string $scopeType, int $scopeId): string
    {
        $t = $scopeType === 'park' ? 'park' : 'kingdom';
        $r = $this->row('SELECT name FROM ' . DB_PREFIX . $t . ' WHERE ' . $t . '_id = :id', ['id' => $scopeId]);
        return (string) ($r['name'] ?? '');
    }

    /** @return array<string, int> role => player, seated officers only */
    public function officers(string $scopeType, int $scopeId): array
    {
        $where = $scopeType === 'park' ? 'park_id = :id' : 'kingdom_id = :id AND park_id = 0';
        $out   = [];
        foreach ($this->rows('SELECT role, mundane_id FROM ' . DB_PREFIX . 'officer WHERE ' . $where . ' AND mundane_id > 0', ['id' => $scopeId]) as $r) {
            $out[$r['role']] = (int) $r['mundane_id'];
        }
        return $out;
    }

    /** @return array{mundane_id: int, persona: string, park_id: int, kingdom_id: int, park: string, suspended: bool, active: bool}|null */
    public function player(int $id): ?array
    {
        return $this->players([$id])[$id] ?? null;
    }

    /** @return array<int, array<string, mixed>> keyed by player */
    public function players(array $ids): array
    {
        $ids = array_filter(array_unique(array_map('intval', $ids)));
        $out = [];
        if ($ids) {
            $rows = $this->rows('SELECT m.mundane_id, m.persona, m.username, m.park_id, m.kingdom_id, m.suspended, m.active, p.name AS park
                                 FROM ' . DB_PREFIX . 'mundane m LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
                                 WHERE m.mundane_id IN (' . implode(',', $ids) . ')');
            foreach ($rows as $r) {
                $id       = (int) $r['mundane_id'];
                $persona  = trim((string) $r['persona']);
                $out[$id] = [
                    'mundane_id' => $id, 'persona' => $persona !== '' ? $persona : 'Player ' . $id, 'park_id' => (int) $r['park_id'],
                    'kingdom_id' => (int) $r['kingdom_id'], 'park' => (string) $r['park'], 'suspended' => (bool) $r['suspended'], 'active' => (bool) $r['active'],
                ];
            }
        }
        return $out;
    }

    /** @param array<int, array<string, mixed>> $players from players() */
    protected static function personaIn(array $players, $id): string
    {
        return $players[(int) $id]['persona'] ?? 'Former player';
    }

    public function persona(int $id): string
    {
        return $id > 0 ? self::personaIn($this->players([$id]), $id) : '';
    }

    /** Officer or administrator with edit authority over the org. */
    public function hasAuthority(int $uid, string $scopeType, int $scopeId): bool
    {
        return $uid > 0 && $scopeId > 0 && (bool) Ork3::$Lib->authorization->HasAuthority($uid, $scopeType === 'park' ? AUTH_PARK : AUTH_KINGDOM, $scopeId, AUTH_EDIT);
    }

    /** A notification linking to a Route; stored links need the site prefix. */
    protected function notify(int $mundaneId, string $type, string $message, string $route): void
    {
        Ork3::$Lib->notification->Add($mundaneId, $type, $message, (defined('UIR') ? UIR : '') . $route);
    }

    // -- text --------------------------------------------------------------------

    /** Markdown to HTML with raw HTML escaped and no images (an image would report who looked). */
    public static function markdown(?string $md): string
    {
        $md = trim((string) $md);
        if ($md === '') {
            return '';
        }
        require_once DIR_SYSTEM . 'lib/Parsedown.php';
        $pd = new class () extends Parsedown {
            protected function inlineImage($Excerpt)
            {
                return null;
            }
        };
        $pd->setSafeMode(true);
        $pd->setBreaksEnabled(true);
        return $pd->text($md);
    }
}
