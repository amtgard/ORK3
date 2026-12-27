<?php

/**
 * Bound-parameter queries and write wrappers for the attendance write routes of API v2
 * (orkservice/Api/src/V2/Resources/AttendanceWriteResource.php, AttendanceLinksWriteResource.php). W-05 owns this class (P3-50).
 *
 *  - database_today and occurrence_date feed the "not in the future" rules: the database clock is the one the domain
 *    compares with (CURDATE()/NOW()), PHP runs in another zone;
 *  - attendance_row reads one attendance row back in the key shape of Report::AttendanceForDate, so the write routes
 *    present exactly what GET /parks/{id}/attendance presents (P3-14, Support/AttendanceMapping::entry);
 *  - update_attendance is the PATCH merge over Attendance::SetAttendance, which overwrites the player, class, date and
 *    credits (P3-11): it reads the row, overlays only the sent keys, calls the domain once and returns its flat status.
 *
 * Every id is bound; no caller text reaches the SQL string. No auth logic lives here: the route's policy and the
 * domain method decide. Public methods have an underscore in their name (the JSON service exposes every other one).
 */
class ApiDataAttendance extends Ork3
{
    /** Seconds a link sign-in waits for the same player's other sign-in (H-13 F-5). */
    public const SIGNIN_LOCK_WAIT = 3;

    public function __construct()
    {
        parent::__construct();
    }

    /** The named lock that serialises one player's link sign-ins. */
    public static function signin_lock_name(int $player_id): string
    {
        return ApiNamedLock::lock_name('attsignin:' . $player_id);
    }

    /**
     * Runs $work under the player's sign-in lock (H-13 F-5): `Attendance::UseAttendanceLink` checks for an earlier sign-in
     * and then inserts, with no lock, and the unique key includes class_id, so two simultaneous sign-ins with different
     * classes both passed. The API has no PHP session to queue one player's requests, as the website's has.
     *
     * @param callable(): mixed $work
     * @return array{busy: bool, result: mixed} busy when the lock was not granted in time ($work did not run)
     */
    public function under_signin_lock(int $player_id, callable $work): array
    {
        $name = self::signin_lock_name($player_id);
        $locks = new ApiNamedLock();
        if (!$locks->acquire_lock($name, self::SIGNIN_LOCK_WAIT)) {
            return ['busy' => true, 'result' => null];
        }
        try {
            return ['busy' => false, 'result' => $work()];
        } finally {
            $locks->release_all([$name]);
        }
    }

    /** The database's calendar date, `Y-m-d`. */
    public function database_today(): string
    {
        $rows = $this->rows('SELECT CURDATE() AS today', 'database_today', []);
        return (string)($rows[0]['today'] ?? '');
    }

    /** When an occurrence starts and ends, as stored; null for an unknown occurrence. @return array{start:?string,end:?string}|null */
    public function occurrence_span(int $occurrence_id): ?array
    {
        $rows = $this->rows(
            'SELECT event_start, event_end FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = :id',
            'occurrence_span',
            ['id' => $occurrence_id]
        );
        return $rows === [] ? null : ['start' => $rows[0]['event_start'], 'end' => $rows[0]['event_end']];
    }

    /**
     * Whether this exact sign-in is already recorded (the row's unique key), which `Attendance::AddAttendance` reports no
     * differently from any other refusal. $scope is `occurrence_id`, `park_id` or `kingdom_id`.
     */
    public function sign_in_exists(string $scope, int $scope_id, int $player_id, int $class_id, string $date, string $persona = '', string $note = ''): bool
    {
        $occurrence = $scope === 'occurrence_id' ? $scope_id : 0;
        $park = $scope === 'park_id' ? $scope_id : 0;
        return $this->rows(
            'SELECT attendance_id FROM ' . DB_PREFIX . 'attendance WHERE mundane_id = :mid AND class_id = :cid AND date = :day'
            . ' AND persona = :persona AND note = :note AND event_calendardetail_id = :occ'
            . ' AND (:is_occ > 0 OR (park_id = :pid AND (:is_park > 0 OR kingdom_id = :kid))) LIMIT 1',
            'sign_in_exists',
            ['mid' => $player_id, 'cid' => $class_id, 'day' => $date, 'persona' => $persona, 'note' => $note,
                'occ' => $occurrence, 'is_occ' => $occurrence, 'pid' => $park, 'is_park' => $park, 'kid' => $scope_id]
        ) !== [];
    }

    /**
     * One attendance row with its names, in the key shape of Report::AttendanceForDate (the row Support/AttendanceMapping::entry
     * maps): AttendanceId, MundaneId, ClassId, Date, ParkId, KingdomId, FromParkId, FromKingdomId, EventId, EventCalendarDetailId,
     * EventName, Credits, KingdomName, ParkName, FromKingdomName, FromParkName, EnteredBy, EnteredById, Persona, ClassName,
     * Note, Flavor (the class-6 label only), Online. Null for an unknown row.
     *
     * @return array<string,mixed>|null
     */
    public function attendance_row(int $attendance_id): ?array
    {
        $p = DB_PREFIX;
        $rows = $this->rows(
            'SELECT a.attendance_id, a.mundane_id, a.class_id, a.date, a.park_id, a.kingdom_id, a.credits, a.note, a.online,'
            . ' CASE WHEN a.class_id = 6 THEN a.flavor ELSE \'\' END AS flavor,'
            . ' m.persona, c.name AS class_name, k.name AS kingdom_name, p.name AS park_name,'
            . ' mk.kingdom_id AS from_kingdom_id, mk.name AS from_kingdom_name, mp.park_id AS from_park_id, mp.name AS from_park_name,'
            . ' e.event_id, e.name AS event_name, d.event_calendardetail_id, bwm.mundane_id AS by_whom_id, bwm.persona AS by_whom_persona'
            . " FROM {$p}attendance a"
            . " LEFT JOIN {$p}mundane m ON a.mundane_id = m.mundane_id"
            . " LEFT JOIN {$p}mundane bwm ON a.by_whom_id = bwm.mundane_id"
            . " LEFT JOIN {$p}kingdom mk ON m.kingdom_id = mk.kingdom_id"
            . " LEFT JOIN {$p}park mp ON m.park_id = mp.park_id"
            . " LEFT JOIN {$p}kingdom k ON a.kingdom_id = k.kingdom_id"
            . " LEFT JOIN {$p}park p ON a.park_id = p.park_id"
            . " LEFT JOIN {$p}class c ON a.class_id = c.class_id"
            . " LEFT JOIN {$p}event e ON a.event_id = e.event_id"
            . " LEFT JOIN {$p}event_calendardetail d ON a.event_calendardetail_id = d.event_calendardetail_id"
            . ' WHERE a.attendance_id = :id',
            'attendance_row',
            ['id' => $attendance_id]
        );
        if ($rows === []) {
            return null;
        }
        $r = $rows[0];
        return [
            'AttendanceId' => (int)$r['attendance_id'],
            'MundaneId' => $r['mundane_id'],
            'ClassId' => $r['class_id'],
            'Date' => $r['date'],
            'ParkId' => $r['park_id'],
            'KingdomId' => $r['kingdom_id'],
            'FromParkId' => $r['from_park_id'],
            'FromKingdomId' => $r['from_kingdom_id'],
            'EventId' => $r['event_id'],
            'EventCalendarDetailId' => $r['event_calendardetail_id'],
            'EventName' => $r['event_name'],
            'Credits' => $r['credits'],
            'KingdomName' => $r['kingdom_name'],
            'ParkName' => $r['park_name'],
            'FromKingdomName' => $r['from_kingdom_name'],
            'FromParkName' => $r['from_park_name'],
            'EnteredBy' => $r['by_whom_persona'],
            'EnteredById' => $r['by_whom_id'],
            'Persona' => $r['persona'],
            'ClassName' => $r['class_name'],
            'Note' => $r['note'],
            'Flavor' => $r['flavor'],
            'Online' => (int)$r['online'],
        ];
    }

    /**
     * PATCH over Attendance::SetAttendance (P3-11). SetAttendance overwrites the player, class, date and credits with
     * whatever it is given, so this reads the row, overlays only the keys in $changes (`class_id`, `credits`, `date`; the
     * player is never reassigned) and calls the domain once with the actor's token. Returns the domain's flat status
     * ([Status, Error, Detail]); an unknown row is Status -1 (404). Without If-Match the read-merge-write race is accepted.
     *
     * @param array{class_id?:int,credits?:float|int,date?:string} $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_attendance(string $token, int $attendance_id, array $changes): array
    {
        $rows = $this->rows(
            'SELECT mundane_id, class_id, date, credits FROM ' . DB_PREFIX . 'attendance WHERE attendance_id = :id',
            'update_attendance',
            ['id' => $attendance_id]
        );
        if ($rows === []) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $row = $rows[0];
        $r = (new Attendance())->SetAttendance([
            'Token' => $token,
            'AttendanceId' => $attendance_id,
            'MundaneId' => (int)$row['mundane_id'],
            'ClassId' => array_key_exists('class_id', $changes) ? (int)$changes['class_id'] : (int)$row['class_id'],
            'Date' => array_key_exists('date', $changes) ? (string)$changes['date'] : (string)$row['date'],
            'Credits' => array_key_exists('credits', $changes) ? $changes['credits'] : $row['credits'],
            'ParkId' => 0,
            'KingdomId' => 0,
            'EventId' => 0,
            'EventCalendarDetailId' => 0,
        ]);
        return [
            'Status' => (int)($r['Status'] ?? 1),
            'Error' => (string)($r['Error'] ?? ''),
            'Detail' => $r['Detail'] ?? null,
        ];
    }

    /**
     * One attendance link, in the key shape of Attendance::GetAttendanceLinks (LinkId, Token, Credits, ExpiresAt, ParkId, ParkName,
     * Online) plus KingdomId, EventId, EventCalendarDetailId and RevokedAt (null while active). Null for an unknown link. The row
     * carries the link's secret: the caller presents it only where its route admits the reader, and never logs it.
     *
     * @return array<string,mixed>|null
     */
    public function link_row(int $link_id): ?array
    {
        $p = DB_PREFIX;
        $rows = $this->rows(
            'SELECT al.link_id, al.token, al.credits, al.expires_at, al.park_id, al.kingdom_id, al.event_id, al.event_calendardetail_id,'
            . ' al.online, al.revoked_at, COALESCE(p.name, \'\') AS park_name'
            . " FROM {$p}attendance_link al LEFT JOIN {$p}park p ON p.park_id = al.park_id AND al.park_id > 0"
            . ' WHERE al.link_id = :id',
            'link_row',
            ['id' => $link_id]
        );
        if ($rows === []) {
            return null;
        }
        $r = $rows[0];
        return [
            'LinkId' => (int)$r['link_id'],
            'Token' => $r['token'],
            'Credits' => $r['credits'],
            'ExpiresAt' => $r['expires_at'],
            'ParkId' => (int)$r['park_id'],
            'ParkName' => (string)$r['park_name'],
            'Online' => (int)$r['online'],
            'KingdomId' => (int)$r['kingdom_id'],
            'EventId' => (int)$r['event_id'],
            'EventCalendarDetailId' => (int)$r['event_calendardetail_id'],
            'RevokedAt' => $r['revoked_at'],
        ];
    }

    /**
     * @param array<string,mixed> $params named binds
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, string $what, array $params): array
    {
        $this->db->Clear();
        foreach ($params as $name => $value) {
            $this->db->{(string)$name} = $value;
        }
        $rs = $this->db->DataSet($sql);
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataAttendance::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}
