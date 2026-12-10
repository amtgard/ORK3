<?php

declare(strict_types=1);

/**
 * Ephemeral rows for ApiFacts tests. insert() fills every NOT NULL column that
 * has no default (these legacy tables have dozens) from the column metadata, so
 * a test names only the columns it cares about. Everything inserted is removed
 * by cleanup(), newest first. Rows are tagged with a unique marker in text
 * columns where the table has a free one; ids are what tests assert on.
 */
final class ApiFactsFixture
{
    /** @var list<array{string,string,int}> table, pk column, id */
    private array $created = [];
    /** @var array<string,array{cols:array<string,array>,pk:?string}> */
    private array $meta = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function create(): self
    {
        return new self(new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        ));
    }

    /** Insert one row into ork_<table>; returns its auto-increment id. */
    public function insert(string $table, array $values = []): int
    {
        $m = $this->meta($table);
        $row = $values;
        foreach ($m['cols'] as $name => $c) {
            if (array_key_exists($name, $row) || $c['auto'] || $c['nullable'] || $c['default'] !== null) {
                continue;
            }
            $row[$name] = $this->zero($c['type']);
        }
        $cols = array_keys($row);
        $sql = 'INSERT INTO ' . DB_PREFIX . $table . ' (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
        $this->pdo->prepare($sql)->execute(array_values($row));
        $id = (int)$this->pdo->lastInsertId();
        if ($m['pk'] !== null) {
            $this->created[] = [$table, $m['pk'], $id];
        }
        return $id;
    }

    /** A player cloned from the first mundane row, with a unique username. */
    public function player(array $overrides = []): int
    {
        $template = (int)$this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane ORDER BY mundane_id ASC LIMIT 1')->fetchColumn();
        $tag = 'APIFACTS-' . bin2hex(random_bytes(4));
        $all = $this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . 'mundane')->fetchAll(PDO::FETCH_COLUMN, 0);
        $cols = array_values(array_diff($all, ['mundane_id', 'username', 'persona']));
        $list = '`' . implode('`,`', $cols) . '`';
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane (`username`,`persona`,' . $list . ') SELECT ?, ?, ' . $list
            . ' FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?'
        )->execute([$tag, $tag, $template]);
        $id = (int)$this->pdo->lastInsertId();
        $this->created[] = ['mundane', 'mundane_id', $id];
        $base = ['active' => 1, 'suspended' => 0, 'suspended_until' => null, 'penalty_box' => 0, 'restricted' => 0];
        $this->updatePlayer($id, $overrides + $base);
        return $id;
    }

    public function updatePlayer(int $id, array $set): void
    {
        $parts = [];
        foreach (array_keys($set) as $c) {
            $parts[] = '`' . $c . '` = ?';
        }
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET ' . implode(',', $parts) . ' WHERE mundane_id = ?')
            ->execute([...array_values($set), $id]);
    }

    /** Store a session row under the digest (or the raw token when $raw). */
    public function session(int $playerId, string $token, bool $raw = false): int
    {
        return $this->insert('session', [
            'mundane_id' => $playerId,
            'token' => $raw ? $token : SessionTokenDigest::digest_token($token),
            'created' => '2026-01-02 03:04:05',
            'last_seen' => '2026-01-02 03:04:05',
            'expires' => '2036-01-01 00:00:00',
            'user_agent' => 'ApiFactsTest/1.0',
        ]);
    }

    public function firstKingdomId(): int
    {
        return (int)$this->pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . "kingdom WHERE active = 'Active' ORDER BY kingdom_id LIMIT 1")->fetchColumn();
    }

    public function firstParkId(int $kingdomId): int
    {
        return (int)$this->pdo->query('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id = ' . $kingdomId . ' ORDER BY park_id LIMIT 1')->fetchColumn();
    }

    public function cleanup(): void
    {
        foreach (array_reverse($this->created) as [$table, $pk, $id]) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . $table . ' WHERE `' . $pk . '` = ?')->execute([$id]);
        }
        $this->created = [];
    }

    private function meta(string $table): array
    {
        if (isset($this->meta[$table])) {
            return $this->meta[$table];
        }
        $st = $this->pdo->prepare(
            'SELECT column_name, data_type, is_nullable, column_default, extra, column_key, column_type FROM information_schema.columns '
            . 'WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position'
        );
        $st->execute([DB_PREFIX . $table]);
        $cols = [];
        $pk = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $auto = str_contains((string)$r['extra'], 'auto_increment');
            if ($auto) {
                $pk = $r['column_name'];
            }
            $type = $r['data_type'] === 'enum' ? $r['column_type'] : $r['data_type'];
            $cols[$r['column_name']] = ['type' => $type, 'nullable' => $r['is_nullable'] === 'YES', 'default' => $r['column_default'], 'auto' => $auto];
        }
        if ($cols === []) {
            throw new RuntimeException('No such table ' . $table);
        }
        return $this->meta[$table] = ['cols' => $cols, 'pk' => $pk];
    }

    private function zero(string $type): mixed
    {
        if (str_starts_with($type, "enum('")) {
            preg_match("/enum\('([^']*)'/", $type, $m);
            return $m[1];
        }
        return match (true) {
            in_array($type, ['varchar', 'char', 'text', 'mediumtext', 'longtext', 'tinytext'], true) => '',
            $type === 'date' => '2000-01-01',
            in_array($type, ['datetime', 'timestamp'], true) => '2000-01-01 00:00:00',
            $type === 'time' => '00:00:00',
            default => 0,
        };
    }
}
