<?php

declare(strict_types=1);

/**
 * Ephemeral, self-contained DB fixtures for the digital-waiver integration
 * tests. The local ork_test has no seed rows, so this inserts its own
 * kingdoms, parks, players and authorizations, and removes everything it (and
 * the code under test) wrote for them in cleanup().
 *
 * Every test's setUp must also `unset($_SESSION['is_authorized_mundane_id'])`
 * and call `Legend::clearMemo()`, as AccountRecoveryTest does.
 */
final class WaiverFixture
{
    private const MARKER = 'WVFX';

    /** @var list<int> */
    private array $kingdomIds = [];
    /** @var list<int> */
    private array $parkIds = [];
    /** @var list<int> */
    private array $mundaneIds = [];
    /** @var list<int> */
    private array $attendanceIds = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function create(): self
    {
        // Provider-poll throttling is exercised by WaiverPollThrottleTest; other tests poll back to back.
        Waiver::$pollThrottleSeconds = 0;
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function createKingdom(string $suffix = 'k', int $parentKingdomId = 0): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'kingdom (name, abbreviation, parent_kingdom_id) VALUES (?, ?, ?)'
        )->execute([self::MARKER . ' ' . $suffix . ' ' . bin2hex(random_bytes(3)), substr(strtoupper(bin2hex(random_bytes(2))), 0, 3), $parentKingdomId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->kingdomIds[] = $id;

        return $id;
    }

    public function createPark(int $kingdomId, string $suffix = 'p'): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'park (kingdom_id, name, abbreviation, url, address, city, province, postal_code,
                google_geocode, latitude, longitude, location, map_url, description, directions)
             VALUES (?, ?, ?, \'\', \'\', \'\', \'\', \'\', \'\', 0, 0, \'\', \'\', \'\', \'\')'
        )->execute([$kingdomId, self::MARKER . ' ' . $suffix . ' ' . bin2hex(random_bytes(3)), substr(strtoupper(bin2hex(random_bytes(2))), 0, 3)]);
        $id = (int) $this->pdo->lastInsertId();
        $this->parkIds[] = $id;

        return $id;
    }

    /**
     * @return array{mundane_id: int, token: string, park_id: int, kingdom_id: int}
     */
    public function createPlayer(int $parkId, string $suffix = 'pl', int $waivered = 0, ?string $waiverExpires = null): array
    {
        $kingdomId = $this->kingdomIdForPark($parkId);
        $token = md5(self::MARKER . $suffix . bin2hex(random_bytes(8)));
        $mundaneId = $this->insertMundane($suffix, $parkId, $kingdomId, $token, $waivered, $waiverExpires);

        return ['mundane_id' => $mundaneId, 'token' => $token, 'park_id' => $parkId, 'kingdom_id' => $kingdomId];
    }

    /**
     * @return array{mundane_id: int, token: string, park_id: int, kingdom_id: int}
     */
    public function createParkOfficer(int $parkId, string $suffix = 'po'): array
    {
        $p = $this->createPlayer($parkId, $suffix);
        $this->insertAuthorization($p['mundane_id'], 0, $parkId, 'edit');

        return $p;
    }

    /**
     * @return array{mundane_id: int, token: string, park_id: int, kingdom_id: int}
     */
    public function createKingdomOfficer(int $kingdomId, string $suffix = 'ko'): array
    {
        $parkId = $this->createPark($kingdomId, 'kopark');
        $p = $this->createPlayer($parkId, $suffix);
        $this->insertAuthorization($p['mundane_id'], $kingdomId, 0, 'edit');

        return $p;
    }

    public function setLegend(int $mundaneId): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET is_legend = 1, legend_year = 2026 WHERE mundane_id = ?')->execute([$mundaneId]);
    }

    /** Move a player to another park (and that park's kingdom), as MovePlayer would. */
    public function movePlayer(int $mundaneId, int $parkId): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET park_id = ?, kingdom_id = ? WHERE mundane_id = ?')
            ->execute([$parkId, $this->kingdomIdForPark($parkId), $mundaneId]);
    }

    public function addAttendance(int $mid, int $parkId, string $date): void
    {
        $ts = strtotime($date);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'attendance (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6,
                park_id, kingdom_id, event_id, event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at)
             VALUES (?, 0, ?, ?, ?, 0, 0, ?, ?, 0, 0, 1, \'\', \'\', \'\', 0, ?)'
        )->execute([$mid, $date, (int) date('Y', $ts), (int) date('n', $ts), $parkId, $this->kingdomIdForPark($parkId), $date . ' 12:00:00']);
        $this->attendanceIds[] = (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public function waiverRows(int $mid): array
    {
        $s = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'waiver WHERE mundane_id = ? ORDER BY waiver_id ASC');
        $s->execute([$mid]);

        return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    public function waiverExpires(int $mid): ?string
    {
        $s = $this->pdo->prepare('SELECT waiver_expires FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $s->execute([$mid]);
        $v = $s->fetchColumn();

        return $v === false || $v === null ? null : (string) $v;
    }

    public function flag(int $mid): int
    {
        $s = $this->pdo->prepare('SELECT waivered FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $s->execute([$mid]);

        return (int) $s->fetchColumn();
    }

    public function kingdomIdForPark(int $parkId): int
    {
        $s = $this->pdo->prepare('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ?');
        $s->execute([$parkId]);

        return (int) $s->fetchColumn();
    }

    public function cleanup(): void
    {
        $mids = $this->ids($this->mundaneIds);
        $kids = $this->ids($this->kingdomIds);
        $pids = $this->ids($this->parkIds);
        $p = DB_PREFIX;
        foreach ([
            "DELETE FROM {$p}waiver WHERE mundane_id IN ($mids) OR kingdom_id IN ($kids)",
            "DELETE FROM {$p}waiver_intent WHERE mundane_id IN ($mids) OR kingdom_id IN ($kids)",
            "DELETE FROM {$p}waiver_config WHERE kingdom_id IN ($kids)",
            "DELETE FROM {$p}notification WHERE mundane_id IN ($mids)",
            "DELETE FROM {$p}attendance WHERE mundane_id IN ($mids)",
            "DELETE FROM {$p}authorization WHERE mundane_id IN ($mids) OR kingdom_id IN ($kids) OR park_id IN ($pids)",
            "DELETE FROM {$p}danger_audit WHERE (entity = 'Kingdom' AND entity_id IN ($kids)) OR (entity = 'Park' AND entity_id IN ($pids))"
                . " OR entity_id IN ($mids) AND method_call LIKE 'Waiver%'",
            "DELETE FROM {$p}session WHERE mundane_id IN ($mids)",
            "DELETE FROM {$p}mundane WHERE mundane_id IN ($mids)",
            "DELETE FROM {$p}park WHERE park_id IN ($pids)",
            "DELETE FROM {$p}kingdom WHERE kingdom_id IN ($kids)",
        ] as $sql) {
            $this->pdo->exec($sql);
        }
        $this->mundaneIds = $this->kingdomIds = $this->parkIds = $this->attendanceIds = [];
    }

    /** @param list<int> $ids */
    private function ids(array $ids): string
    {
        return $ids ? implode(',', array_map('intval', $ids)) : '0';
    }

    private function insertAuthorization(int $mundaneId, int $kingdomId, int $parkId, string $role): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (?, ?, ?, 0, 0, ?)'
        )->execute([$mundaneId, $parkId, $kingdomId, $role]);
    }

    private function insertMundane(string $suffix, int $parkId, int $kingdomId, string $token, int $waivered, ?string $waiverExpires = null): int
    {
        $username = strtolower(self::MARKER . '_' . $suffix . '_' . substr($token, 0, 8));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane (given_name, surname, other_name, username, persona, email, park_id, kingdom_id,
                token, waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, waivered, waiver_expires, active, modified)
             VALUES (?, ?, \'\', ?, ?, ?, ?, ?, ?, \'\', \'2099-01-01 00:00:00\', \'\', \'\', \'2000-01-01\', ?, ?, 1, NOW())'
        )->execute(['Test', ucfirst($suffix), $username, self::MARKER . ' ' . $suffix . ' ' . substr($token, 0, 4), $username . '@example.test',
            $parkId, $kingdomId, $token, $waivered, $waiverExpires]);
        $id = (int) $this->pdo->lastInsertId();
        $this->mundaneIds[] = $id;

        return $id;
    }
}
