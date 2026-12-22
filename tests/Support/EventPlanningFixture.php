<?php

declare(strict_types=1);

/**
 * Ephemeral DB fixtures for EventAjax / event planning characterization tests (T-04).
 */
final class EventPlanningFixture
{
    private const MARKER = 'T04EVPL';

    /** @var list<int> */
    private array $mundaneIds = [];

    /** @var list<int> */
    private array $authIds = [];

    /** @var list<int> */
    private array $eventIds = [];

    /** @var list<int> */
    private array $detailIds = [];

    /** @var list<int> */
    private array $staffIds = [];

    /** @var list<int> */
    private array $scheduleIds = [];

    /** @var list<int> */
    private array $leadIds = [];

    /** @var list<int> */
    private array $rsvpIds = [];

    /** @var list<int> */
    private array $attendanceIds = [];

    /** @var list<int> */
    private array $feeIds = [];

    /** @var list<int> */
    private array $linkIds = [];

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public static function create(): self
    {
        $pdo = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8',
                DB_HOSTNAME,
                DB_PORT,
                DB_DATABASE,
            ),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        return new self($pdo);
    }

    public function firstKingdomId(): int
    {
        return (int) $this->pdo->query(
            'SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom ORDER BY kingdom_id ASC LIMIT 1'
        )->fetchColumn();
    }

    public function firstParkId(): int
    {
        return (int) $this->pdo->query(
            'SELECT park_id FROM ' . DB_PREFIX . 'park ORDER BY park_id ASC LIMIT 1'
        )->fetchColumn();
    }

    public function firstClassId(): int
    {
        return (int) $this->pdo->query(
            'SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id ASC LIMIT 1'
        )->fetchColumn();
    }

    /**
     * @return array{mundane_id: int, token: string}
     */
    public function createGrantorWithAuth(string $type, int $scopeId, string $role, string $suffix = 'grantor'): array
    {
        $token = md5(self::MARKER . $suffix . bin2hex(random_bytes(8)));
        $mundaneId = $this->insertMundane($suffix, token: $token);
        $this->insertAuthorization($mundaneId, $type, $scopeId, $role);

        return ['mundane_id' => $mundaneId, 'token' => $token];
    }

    /**
     * @return array{mundane_id: int, token: string}
     */
    public function createGrantorWithoutAuth(string $suffix = 'noauth'): array
    {
        $token = md5(self::MARKER . $suffix . bin2hex(random_bytes(8)));
        $mundaneId = $this->insertMundane($suffix, token: $token);

        return ['mundane_id' => $mundaneId, 'token' => $token];
    }

    /**
     * @return array{event_id: int, detail_id: int, kingdom_id: int, park_id: int, mundane_id: int}
     */
    public function createPublishedEvent(string $suffix = 'pub', string $status = 'published'): array
    {
        $kingdomId = $this->firstKingdomId();
        $parkId = $this->firstParkId();
        $ownerId = $this->insertMundane($suffix . '-owner', $parkId, $kingdomId);
        $eventId = $this->insertEvent($kingdomId, $parkId, $ownerId, $suffix, $status);
        $detailId = $this->insertDetail(
            $eventId,
            date('Y-m-d H:i:s', strtotime('+7 days')),
            date('Y-m-d H:i:s', strtotime('+7 days +6 hours')),
        );

        return [
            'event_id' => $eventId,
            'detail_id' => $detailId,
            'kingdom_id' => $kingdomId,
            'park_id' => $parkId,
            'mundane_id' => $ownerId,
        ];
    }

    /**
     * A published event at the first park whose occurrence runs from 09:00 on
     * $startDate (Y-m-d) to 16:00 two days later.
     *
     * @return array{event_id: int, detail_id: int, kingdom_id: int, park_id: int, mundane_id: int}
     */
    public function createPublishedEventOn(string $suffix, string $startDate, string $status = 'published'): array
    {
        $kingdomId = $this->firstKingdomId();
        $parkId = $this->firstParkId();
        $ownerId = $this->insertMundane($suffix . '-owner', $parkId, $kingdomId);
        $eventId = $this->insertEvent($kingdomId, $parkId, $ownerId, $suffix, $status);
        $endDate = (new \DateTimeImmutable($startDate))->modify('+2 days')->format('Y-m-d');
        $detailId = $this->insertDetail($eventId, $startDate . ' 09:00:00', $endDate . ' 16:00:00');

        return [
            'event_id' => $eventId,
            'detail_id' => $detailId,
            'kingdom_id' => $kingdomId,
            'park_id' => $parkId,
            'mundane_id' => $ownerId,
        ];
    }

    /**
     * @return array{event_id: int, detail_id: int}
     */
    public function createPastPublishedEventAtPark(int $parkId, int $kingdomId, string $suffix = 'past'): array
    {
        $ownerId = $this->insertMundane($suffix . '-owner', $parkId, $kingdomId);
        $eventId = $this->insertEvent($kingdomId, $parkId, $ownerId, $suffix, 'published');
        $detailId = $this->insertDetail(
            $eventId,
            date('Y-m-d H:i:s', strtotime('-60 days')),
            date('Y-m-d H:i:s', strtotime('-60 days +6 hours')),
        );

        return ['event_id' => $eventId, 'detail_id' => $detailId];
    }

    public function insertStaff(
        int $detailId,
        int $mundaneId,
        string $roleName = 'Staff',
        bool $canManage = false,
        bool $canAttendance = false,
        bool $canSchedule = false,
        bool $canFeast = false,
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_staff
             (event_calendardetail_id, mundane_id, role_name, can_manage, can_attendance, can_schedule, can_feast)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $detailId,
            $mundaneId,
            $roleName,
            $canManage ? 1 : 0,
            $canAttendance ? 1 : 0,
            $canSchedule ? 1 : 0,
            $canFeast ? 1 : 0,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->staffIds[] = $id;

        return $id;
    }

    public function updateStaff(int $staffId, string $roleName, bool $canManage): void
    {
        $this->pdo->prepare(
            'UPDATE ' . DB_PREFIX . 'event_staff SET role_name = ?, can_manage = ? WHERE event_staff_id = ?'
        )->execute([$roleName, $canManage ? 1 : 0, $staffId]);
    }

    public function insertSchedule(int $detailId, string $title, string $category = 'Tournament'): int
    {
        $start = date('Y-m-d H:i:s', strtotime('+7 days 10:00'));
        $end = date('Y-m-d H:i:s', strtotime('+7 days 11:00'));
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_schedule
             (event_calendardetail_id, title, start_time, end_time, location, description, category)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$detailId, $title, $start, $end, 'Main', self::MARKER, $category]);
        $id = (int) $this->pdo->lastInsertId();
        $this->scheduleIds[] = $id;

        return $id;
    }

    /** A schedule item at explicit naive 'Y-m-d H:i:s' times. */
    public function insertScheduleAt(int $detailId, string $title, string $category, string $start, string $end): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_schedule
             (event_calendardetail_id, title, start_time, end_time, location, description, category)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$detailId, $title, $start, $end, 'Main', self::MARKER, $category]);
        $id = (int) $this->pdo->lastInsertId();
        $this->scheduleIds[] = $id;

        return $id;
    }

    public function setScheduleMeal(int $scheduleId, string $menu, float $cost): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_schedule SET menu = ?, cost = ? WHERE event_schedule_id = ?')
            ->execute([$menu, $cost, $scheduleId]);
    }

    public function insertScheduleLead(int $scheduleId, int $mundaneId, bool $isAuto = false): void
    {
        $this->pdo->prepare(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'event_schedule_lead (event_schedule_id, mundane_id, is_auto)
             VALUES (?, ?, ?)'
        )->execute([$scheduleId, $mundaneId, $isAuto ? 1 : 0]);
    }

    /** @return list<string> the staff row's lead categories, sorted by name */
    public function fetchStaffCategories(int $staffId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT category FROM ' . DB_PREFIX . 'event_staff_category WHERE event_staff_id = ? ORDER BY category'
        );
        $stmt->execute([$staffId]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array{mundane_id: int, is_auto: int}> ordered by mundane id */
    public function fetchScheduleLeads(int $scheduleId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT mundane_id, is_auto FROM ' . DB_PREFIX . 'event_schedule_lead
             WHERE event_schedule_id = ? ORDER BY mundane_id'
        );
        $stmt->execute([$scheduleId]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = ['mundane_id' => (int) $row['mundane_id'], 'is_auto' => (int) $row['is_auto']];
        }

        return $rows;
    }

    /** The item's `modified` as 'Y-m-d H:i:s' (the Modified the schedule rows carry). */
    public function fetchScheduleModified(int $scheduleId): string
    {
        $stmt = $this->pdo->prepare(
            "SELECT DATE_FORMAT(modified, '%Y-%m-%d %H:%i:%s') FROM " . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ?'
        );
        $stmt->execute([$scheduleId]);

        return (string) $stmt->fetchColumn();
    }

    /** Deletes a schedule item behind the domain's back (another organiser's removal). */
    public function deleteSchedule(int $scheduleId): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'event_schedule_lead WHERE event_schedule_id = ?')->execute([$scheduleId]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ?')->execute([$scheduleId]);
    }

    /** Event attendance row for a player on an occurrence ($date 'Y-m-d'); cleaned up with the fixture. */
    public function insertEventAttendance(int $eventId, int $detailId, int $mundaneId, string $date,
                                          int $classId = 0, int $online = 0): int
    {
        $ts = strtotime($date . ' 12:00:00');
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'attendance
             (park_id, kingdom_id, mundane_id, persona, class_id, date, credits, note, flavor, by_whom_id, entered_at,
              entry_method, event_id, event_calendardetail_id, date_year, date_month, date_week3, date_week6, online)
             VALUES (0, 0, ?, ?, ?, ?, 1, \'\', \'\', ?, NOW(), \'manual\', ?, ?, ?, ?, ?, 0, ?)'
        );
        $stmt->execute([
            $mundaneId, self::MARKER . ' att', $classId, $date . ' 12:00:00', $mundaneId,
            $eventId, $detailId, (int) date('Y', $ts), (int) date('n', $ts), (int) date('W', $ts), $online,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->trackAttendance($id);

        return $id;
    }

    public function setPlayerWaivered(int $mundaneId, bool $waivered): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET waivered = ? WHERE mundane_id = ?')
            ->execute([$waivered ? 1 : 0, $mundaneId]);
    }

    /** Sets an occurrence's raw event_start ('Y-m-d H:i:s'). */
    public function setDetailStart(int $detailId, string $start): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_start = ? WHERE event_calendardetail_id = ?')
            ->execute([$start, $detailId]);
    }

    /** Sets an occurrence's raw event_end (old occurrences carry zero dates and ends before their starts). */
    public function setDetailEnd(int $detailId, string $end): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_end = ? WHERE event_calendardetail_id = ?')
            ->execute([$end, $detailId]);
    }

    /**
     * Another organiser's save, made on a second connection while the domain works.
     * Runs $statements in an open transaction, so their row locks are held, then
     * (without blocking this process) commits as soon as another connection of this
     * user is running a locking read (FOR UPDATE) of the schedule, that is, waiting
     * for those locks. No timing is involved: the commit follows the observed wait.
     * It gives up waiting after 10 seconds and commits anyway, so code that never
     * waits fails its assertions instead of hanging. Finish with endConcurrentWrite().
     *
     * $waitingFor is the LIKE pattern of the other connection's statement to wait for
     * (by default a locking read of the schedule); $afterWait runs once that statement
     * is seen, before the commit, so this connection can go on to lock more rows the
     * way a real save would.
     *
     * @param list<string> $statements
     * @param list<string> $afterWait
     */
    public function beginConcurrentWrite(array $statements, ?string $waitingFor = null, array $afterWait = []): \mysqli
    {
        $other = new \mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
        $other->query('START TRANSACTION');
        foreach ($statements as $sql) {
            $other->query($sql);
        }
        $pattern = $other->real_escape_string($waitingFor ?? '%' . DB_PREFIX . 'event_schedule%FOR UPDATE%');
        $then = implode('', array_map(static fn (string $sql): string => $sql . ";\n", $afterWait));
        $other->query(
            "BEGIN NOT ATOMIC
               DECLARE waiting INT DEFAULT 0;
               DECLARE give_up DATETIME(6) DEFAULT SYSDATE(6) + INTERVAL 10 SECOND;
               WHILE waiting = 0 AND SYSDATE(6) < give_up DO
                 SELECT COUNT(*) INTO waiting FROM information_schema.PROCESSLIST
                  WHERE ID <> CONNECTION_ID() AND DB = DATABASE() AND INFO LIKE '" . $pattern . "';
               END WHILE;
               " . $then . "COMMIT;
             END",
            MYSQLI_ASYNC
        );

        return $other;
    }

    /**
     * Waits for beginConcurrentWrite()'s commit to finish and closes its connection.
     * Returns that connection's error (a deadlock, say), or null when it committed.
     */
    public function endConcurrentWrite(\mysqli $other): ?string
    {
        try {
            $ok = $other->reap_async_query();
            $error = ($ok === false || $other->errno !== 0) ? $other->errno . ' ' . $other->error : null;
        } catch (\mysqli_sql_exception $e) {
            $error = $e->getCode() . ' ' . $e->getMessage();
        }
        $other->close();

        return $error;
    }

    /**
     * A second connection that holds row locks: $statements run in an open
     * transaction that stays open until releaseRowLocks().
     *
     * @param list<string> $statements
     */
    public function holdRowLocks(array $statements): \mysqli
    {
        $other = new \mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, DB_PORT);
        $other->query('START TRANSACTION');
        foreach ($statements as $sql) {
            $other->query($sql);
        }

        return $other;
    }

    /** Rolls back holdRowLocks()'s transaction and closes its connection. */
    public function releaseRowLocks(\mysqli $other): void
    {
        $other->query('ROLLBACK');
        $other->close();
    }

    public function setPlayerActive(int $mundaneId, bool $active): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET active = ? WHERE mundane_id = ?')
            ->execute([$active ? 1 : 0, $mundaneId]);
    }

    /** Suspends a player with no end date, or lifts the suspension. */
    public function setPlayerSuspended(int $mundaneId, bool $suspended): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET suspended = ?, suspended_until = NULL WHERE mundane_id = ?')
            ->execute([$suspended ? 1 : 0, $mundaneId]);
    }

    /** Stored request tokens of the occurrence (ork_event_schedule_batch rows). */
    public function countScheduleRequestTokens(int $detailId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_schedule_batch WHERE event_calendardetail_id = ?'
        );
        $stmt->execute([$detailId]);

        return (int) $stmt->fetchColumn();
    }

    public function insertRsvp(int $detailId, int $mundaneId, string $status): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_rsvp (event_calendardetail_id, mundane_id, status)
             VALUES (?, ?, ?)'
        )->execute([$detailId, $mundaneId, $status]);
    }

    /** Feast preferences row for a player; cleaned up with the player. */
    public function insertDietary(int $mundaneId, array $columns): void
    {
        $columns = ['mundane_id' => $mundaneId] + $columns;
        $names = array_keys($columns);
        foreach ($names as $n) {
            if (!preg_match('/^[a-z_]+$/', $n)) {
                throw new \InvalidArgumentException('Bad dietary column: ' . $n);
            }
        }
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane_dietary (`' . implode('`, `', $names) . '`)
             VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')'
        )->execute(array_values($columns));
    }

    public function insertFee(int $detailId, string $admissionType, float $cost, int $sortOrder = 0): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_fees (event_calendardetail_id, admission_type, cost, sort_order)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$detailId, $admissionType, $cost, $sortOrder]);
        $id = (int) $this->pdo->lastInsertId();
        $this->feeIds[] = $id;

        return $id;
    }

    public function insertLink(int $detailId, string $title, string $url, string $icon, int $sortOrder = 0): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_links (event_calendardetail_id, title, url, icon, sort_order)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$detailId, $title, $url, $icon, $sortOrder]);
        $id = (int) $this->pdo->lastInsertId();
        $this->linkIds[] = $id;

        return $id;
    }

    /**
     * @return list<array{AdmissionType: string, Cost: float, SortOrder: int}>
     */
    public function fetchFees(int $detailId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT admission_type, cost, sort_order FROM ' . DB_PREFIX . 'event_fees
             WHERE event_calendardetail_id = ? ORDER BY sort_order, event_fees_id'
        );
        $stmt->execute([$detailId]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'AdmissionType' => (string) $row['admission_type'],
                'Cost' => (float) $row['cost'],
                'SortOrder' => (int) $row['sort_order'],
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{Title: string, Url: string, Icon: string}>
     */
    public function fetchLinks(int $detailId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT title, url, icon FROM ' . DB_PREFIX . 'event_links
             WHERE event_calendardetail_id = ? ORDER BY sort_order, event_links_id'
        );
        $stmt->execute([$detailId]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = [
                'Title' => (string) $row['title'],
                'Url' => (string) $row['url'],
                'Icon' => (string) $row['icon'],
            ];
        }

        return $rows;
    }

    public function countAttendanceOnDetail(int $detailId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE event_calendardetail_id = ?'
        );
        $stmt->execute([$detailId]);

        return (int) $stmt->fetchColumn();
    }

    public function trackAttendance(int $attendanceId): void
    {
        if (!in_array($attendanceId, $this->attendanceIds, true)) {
            $this->attendanceIds[] = $attendanceId;
        }
    }

    public function fetchEventStatus(int $eventId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT status FROM ' . DB_PREFIX . 'event WHERE event_id = ?');
        $stmt->execute([$eventId]);
        $val = $stmt->fetchColumn();

        return $val === false ? null : (string) $val;
    }

    public function fetchStaffRow(int $staffId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT role_name, can_manage FROM ' . DB_PREFIX . 'event_staff WHERE event_staff_id = ?'
        );
        $stmt->execute([$staffId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public function staffExists(int $staffId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM ' . DB_PREFIX . 'event_staff WHERE event_staff_id = ?'
        );
        $stmt->execute([$staffId]);

        return (bool) $stmt->fetchColumn();
    }

    public function scheduleExists(int $scheduleId, int $detailId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ? AND event_calendardetail_id = ?'
        );
        $stmt->execute([$scheduleId, $detailId]);

        return (bool) $stmt->fetchColumn();
    }

    public function fetchScheduleRow(int $scheduleId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT title, start_time, end_time, location, description, category, secondary_category,
                    menu, cost, dietary, allergens, event_calendardetail_id
             FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ?'
        );
        $stmt->execute([$scheduleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public function countSchedule(int $detailId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_schedule WHERE event_calendardetail_id = ?'
        );
        $stmt->execute([$detailId]);

        return (int) $stmt->fetchColumn();
    }

    public function countScheduleLeads(int $scheduleId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_schedule_lead WHERE event_schedule_id = ?'
        );
        $stmt->execute([$scheduleId]);

        return (int) $stmt->fetchColumn();
    }

    public function setEventHeraldry(int $eventId, int $hasHeraldry = 1): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event SET has_heraldry = ? WHERE event_id = ?')
            ->execute([$hasHeraldry, $eventId]);
    }

    public function fetchEventHeraldry(int $eventId): int
    {
        $stmt = $this->pdo->prepare('SELECT has_heraldry FROM ' . DB_PREFIX . 'event WHERE event_id = ?');
        $stmt->execute([$eventId]);

        return (int) $stmt->fetchColumn();
    }

    public function createPlayer(string $suffix = 'player'): int
    {
        return $this->insertMundane($suffix);
    }

    public function trackEvent(int $eventId): void
    {
        if (!in_array($eventId, $this->eventIds, true)) {
            $this->eventIds[] = $eventId;
        }
    }

    public function trackDetail(int $detailId): void
    {
        if (!in_array($detailId, $this->detailIds, true)) {
            $this->detailIds[] = $detailId;
        }
    }

    public function fetchDetailAtParkId(int $detailId): int
    {
        return (int) $this->pdo->query(
            'SELECT at_park_id FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ' . (int) $detailId
        )->fetchColumn();
    }

    public function createDetailOnEvent(int $eventId, string $start, string $end): int
    {
        return $this->insertDetail($eventId, $start, $end);
    }

    public function cleanup(): void
    {
        foreach ($this->attendanceIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'attendance WHERE attendance_id = ' . (int) $id);
        }

        foreach ($this->rsvpIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_rsvp WHERE event_rsvp_id = ' . (int) $id);
        }

        foreach ($this->scheduleIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_schedule_lead WHERE event_schedule_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_schedule WHERE event_schedule_id = ' . (int) $id);
        }

        foreach ($this->staffIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_staff WHERE event_staff_id = ' . (int) $id);
        }

        foreach ($this->detailIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'attendance WHERE event_calendardetail_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_fees WHERE event_calendardetail_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_links WHERE event_calendardetail_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_rsvp WHERE event_calendardetail_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_staff WHERE event_calendardetail_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_schedule WHERE event_calendardetail_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_schedule_batch WHERE event_calendardetail_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ' . (int) $id);
        }

        foreach ($this->feeIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_fees WHERE event_fees_id = ' . (int) $id);
        }

        foreach ($this->linkIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event_links WHERE event_links_id = ' . (int) $id);
        }

        foreach ($this->eventIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE event_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
        }

        foreach ($this->authIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE authorization_id = ' . (int) $id);
        }

        foreach ($this->mundaneIds as $id) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'mundane_dietary WHERE mundane_id = ' . (int) $id);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $id);
        }
    }

    private function insertEvent(int $kingdomId, int $parkId, int $mundaneId, string $suffix, string $status): int
    {
        $name = self::MARKER . ' Event ' . $suffix;
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event
             (kingdom_id, park_id, mundane_id, unit_id, name, status)
             VALUES (?, ?, ?, 0, ?, ?)'
        );
        $stmt->execute([$kingdomId, $parkId, $mundaneId, $name, $status]);
        $id = (int) $this->pdo->lastInsertId();
        $this->eventIds[] = $id;

        return $id;
    }

    private function insertDetail(int $eventId, string $start, string $end): int
    {
        $templateId = (int) $this->pdo->query(
            'SELECT event_calendardetail_id FROM ' . DB_PREFIX . 'event_calendardetail ORDER BY event_calendardetail_id ASC LIMIT 1'
        )->fetchColumn();

        $clone = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'event_calendardetail
             (event_id, at_park_id, current, price, event_start, event_end, description, url, url_name,
              address, province, postal_code, city, country, map_url, map_url_name, google_geocode, location,
              latitude, longitude, event_type)
             SELECT ?, at_park_id, current, price, ?, ?, ?, url, url_name,
                    address, province, postal_code, city, country, map_url, map_url_name, google_geocode, location,
                    latitude, longitude, event_type
             FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ?'
        );
        $clone->execute([$eventId, $start, $end, self::MARKER . ' detail', $templateId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->detailIds[] = $id;

        return $id;
    }

    private function insertAuthorization(int $mundaneId, string $type, int $scopeId, string $role): void
    {
        $kingdomId = 0;
        $parkId = 0;
        $eventId = 0;
        $unitId = 0;

        match ($type) {
            AUTH_KINGDOM => $kingdomId = $scopeId,
            AUTH_PARK => $parkId = $scopeId,
            AUTH_EVENT => $eventId = $scopeId,
            default => null,
        };

        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'authorization
             (mundane_id, park_id, kingdom_id, event_id, unit_id, role)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$mundaneId, $parkId, $kingdomId, $eventId, $unitId, $role]);
        $this->authIds[] = (int) $this->pdo->lastInsertId();
    }

    private function insertMundane(
        string $suffix,
        int $parkId = 0,
        int $kingdomId = 0,
        ?string $token = null,
    ): int {
        $token ??= md5(self::MARKER . $suffix . bin2hex(random_bytes(8)));
        $username = strtolower(self::MARKER . '_' . $suffix . '_' . substr($token, 0, 8));
        $persona = self::MARKER . ' ' . $suffix;

        $templateId = (int) $this->pdo->query(
            'SELECT mundane_id FROM ' . DB_PREFIX . 'mundane ORDER BY mundane_id ASC LIMIT 1'
        )->fetchColumn();

        if ($parkId <= 0 || $kingdomId <= 0) {
            $scope = $this->pdo->query(
                'SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'park ORDER BY park_id ASC LIMIT 1'
            )->fetch(PDO::FETCH_ASSOC);
            $parkId = $parkId > 0 ? $parkId : (int) $scope['park_id'];
            $kingdomId = $kingdomId > 0 ? $kingdomId : (int) $scope['kingdom_id'];
        }

        $clone = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane
             (given_name, surname, other_name, pronoun_id, pronoun_custom, username, persona, email,
              park_id, kingdom_id, token, restricted, waivered, waiver_ext, has_heraldry, has_banner,
              banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, has_image, company_id,
              token_expires, password_expires, password_salt, xtoken, penalty_box, active, suspended,
              suspended_by_id, suspended_at, suspended_until, suspension, suspension_propagates,
              reeve_qualified, reeve_qualified_until, corpora_qualified, corpora_qualified_until,
              park_member_since, milestone_config, basic_fonts, dyslexia_fonts)
             SELECT ?, ?, other_name, pronoun_id, pronoun_custom, ?, ?, ?,
                    ?, ?, ?, restricted, waivered, waiver_ext, has_heraldry, has_banner,
                    banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y, has_image, company_id,
                    token_expires, password_expires, password_salt, xtoken, penalty_box, active, suspended,
                    suspended_by_id, suspended_at, suspended_until, suspension, suspension_propagates,
                    reeve_qualified, reeve_qualified_until, corpora_qualified, corpora_qualified_until,
                    park_member_since, milestone_config, basic_fonts, dyslexia_fonts
             FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?'
        );
        $clone->execute([
            'Test',
            $suffix,
            $username,
            $persona,
            $username . '@example.test',
            $parkId,
            $kingdomId,
            $token,
            $templateId,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $this->mundaneIds[] = $id;
        $this->seedSession($id, $token);

        return $id;
    }

    /**
     * Multi-device sessions (ork_session) are the authoritative token store;
     * seed a session row for fixture tokens (mirrors the migration backfill).
     */
    private function seedSession(int $mundaneId, string $token): void
    {
        if ($token === '') {
            return;
        }
        $this->pdo->prepare(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)
             VALUES (?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR))'
        )->execute([$mundaneId, $token]);
    }
}
