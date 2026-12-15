<?php

/**
 * BattleGamePlay: the play log ("We played this", spec 14.4, phase 8). All play-log SQL lives here.
 *
 * A play is one row in ork_battlegame_play: a game, a park, a day. It is tied to attendance by (park_id, played_on) only and
 * never reads or writes ork_attendance, and it grants no credit. Logging needs the bar `CanAddAttendance` uses for the park
 * (HasAuthority AUTH_PARK AUTH_EDIT) and a game the logger may view. Envelope as README 5.3: Status 0 ok; 1 bad request and
 * not found; 3 not allowed.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor,
 * no I/O beyond `global $DB`.
 */
class BattleGamePlay
{
    private $db;
    private ?BattleGame $game = null;

    /** A play can be logged for today or up to this many days back. */
    public const BACKDATE_DAYS = 30;
    /** Rows the officer list returns. */
    public const LIST_MAX = 200;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    private function game(): BattleGame
    {
        return $this->game ??= new BattleGame();
    }

    // -----------------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------------

    /** 'Y-m-d' when $s is a real calendar date written exactly that way, else null. */
    public static function validDate($s): ?string
    {
        if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return null;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $s);
        return $d !== false && $d->format('Y-m-d') === $s ? $s : null;
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /**
     * Log that $gameId was played at $parkId on $playedOn. Idempotent per (game, park, day, logger): a second call answers the
     * first row's id and changes nothing.
     *
     * @return array Status, PlayId, Existing | Status 1 bad request or not found | Status 3 not allowed
     */
    public function log(int $uid, int $gameId, int $parkId, string $playedOn, ?int $playerCount, ?int $layoutId, ?string $slug): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to log a game.');
        }
        $viewer = $this->game()->viewer($uid, $slug);
        if (!empty($viewer['read_only'])) {
            return $this->denied("Your account can't change games right now.");
        }
        if ($this->game()->parkName($parkId) === null) {
            return $this->fail('Park not found.');
        }
        if (!$this->mayLogAt($uid, $parkId)) {
            return $this->denied('Only people who can sign players in at this park can log a game.');
        }
        $g = $this->game()->getRow($gameId);
        if ($g === null || !BattleGame::canView($g, $viewer)) {
            return $this->fail('Battle game not found.');
        }
        $date = self::validDate($playedOn);
        if ($date === null) {
            return $this->fail('Pick a valid date.');
        }
        $today = date('Y-m-d');
        if ($date > $today) {
            return $this->fail("A game can't be logged for a day that has not happened yet.");
        }
        if ($date < date('Y-m-d', strtotime($today . ' -' . self::BACKDATE_DAYS . ' days'))) {
            return $this->fail('A game can be logged for the last ' . self::BACKDATE_DAYS . ' days.');
        }
        if ($playerCount !== null && ($playerCount < 1 || $playerCount > (int) BattleGameCatalog::LIMITS['players_max'])) {
            return $this->fail('Players must be between 1 and ' . (int) BattleGameCatalog::LIMITS['players_max'] . '.');
        }
        if ($layoutId !== null && $layoutId > 0) {
            // A layout of THIS game: never a layout of some other game (it would name another game's map in this log).
            $l = $this->fetchRow('SELECT layout_id FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id = ' . (int) $layoutId . ' AND battlegame_id = ' . (int) $gameId);
            if ($l === null) {
                return $this->fail('That map is not part of this game.');
            }
        } else {
            $layoutId = null;
        }
        $once = 'battlegame_id = ' . (int) $gameId . ' AND park_id = ' . (int) $parkId . ' AND played_on = \'' . $date . '\' AND logged_by = ' . (int) $uid;
        $have = $this->fetchRow('SELECT play_id FROM ' . DB_PREFIX . 'battlegame_play WHERE ' . $once);
        if ($have !== null) {
            return $this->ok(['PlayId' => (int) $have['play_id'], 'Existing' => true]);
        }
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_play (battlegame_id, park_id, played_on, event_calendardetail_id, player_count, layout_id, logged_by, created_at) VALUES ('
            . (int) $gameId . ', ' . (int) $parkId . ', \'' . $date . '\', 0, ' . ($playerCount === null ? 'NULL' : (int) $playerCount) . ', '
            . ($layoutId === null ? 'NULL' : (int) $layoutId) . ', ' . (int) $uid . ', ' . self::nowSql() . ')'
        );
        $row = $this->fetchRow('SELECT play_id FROM ' . DB_PREFIX . 'battlegame_play WHERE ' . $once);
        if ($row === null && !$ok) {
            // The unique key refused our insert and the winner's row was undone before we read it: try once more (review phase 8 N8).
            $ok  = $this->exec(
                'INSERT INTO ' . DB_PREFIX . 'battlegame_play (battlegame_id, park_id, played_on, event_calendardetail_id, player_count, layout_id, logged_by, created_at) VALUES ('
                . (int) $gameId . ', ' . (int) $parkId . ', \'' . $date . '\', 0, ' . ($playerCount === null ? 'NULL' : (int) $playerCount) . ', '
                . ($layoutId === null ? 'NULL' : (int) $layoutId) . ', ' . (int) $uid . ', ' . self::nowSql() . ')'
            );
            $row = $this->fetchRow('SELECT play_id FROM ' . DB_PREFIX . 'battlegame_play WHERE ' . $once);
        }
        if ($row === null) {
            return $this->fail('Could not log this game.');
        }
        // A concurrent identical call may have won the insert: the answer is the same row either way.
        return $this->ok(['PlayId' => (int) $row['play_id'], 'Existing' => !$ok]);
    }

    /**
     * Take a play back: only the person who logged it, and only on the day they logged it.
     *
     * @return array Status | Status 1 not found | Status 3 not allowed
     */
    public function undo(int $uid, int $playId): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to change the log.');
        }
        if (!empty($this->game()->viewer($uid)['read_only'])) {
            return $this->denied("Your account can't change games right now.");
        }
        $r = $this->fetchRow('SELECT play_id, logged_by, created_at FROM ' . DB_PREFIX . 'battlegame_play WHERE play_id = ' . (int) $playId);
        if ($r === null) {
            return $this->fail('That play is not in the log.');
        }
        if ((int) $r['logged_by'] !== $uid || substr((string) $r['created_at'], 0, 10) !== date('Y-m-d')) {
            return $this->denied('Only the person who logged a play can take it back, on the day they logged it.');
        }
        if (!$this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_play WHERE play_id = ' . (int) $playId . ' AND logged_by = ' . (int) $uid)) {
            return $this->fail('Could not take that back.');
        }
        class_exists('BattleGameFeatures', false) && BattleGameFeatures::fire('play_undone', ['play_id' => (int) $playId]);   // the one seam to the additions (hook)
        return $this->ok();
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /**
     * Who may log at, and list the log of, a park: the bar the sign-in page uses (HasAuthority AUTH_PARK AUTH_EDIT, which a park
     * or kingdom officer and a global admin meet).
     */
    public function mayLogAt(int $uid, int $parkId): bool
    {
        if ($uid <= 0 || $parkId <= 0) {
            return false;
        }
        $viewer = $this->game()->viewer($uid);
        if (!empty($viewer['read_only'])) {
            return false;
        }
        $ok = (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK, $parkId, AUTH_EDIT);
        $this->db->Clear();   // HasAuthority leaves ORM state on the shared handle
        return $ok;
    }

    /**
     * The plays logged at a park, newest first, for officers of that park. A game's title is shown only when the caller may view
     * it; otherwise "A game you cannot see".
     *
     * @return array Status, Plays [{play_id, game: {id, title}, played_on, player_count, mine}] | Status 3
     */
    public function listForPark(int $uid, int $parkId, ?string $from, ?string $to): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to see the log.');
        }
        if ($this->game()->parkName($parkId) === null) {
            return $this->fail('Park not found.');
        }
        if (!$this->mayLogAt($uid, $parkId)) {
            return $this->denied('Only people who can sign players in at this park can see its game log.');
        }
        $where = ['p.park_id = ' . (int) $parkId];
        if ($from !== null && self::validDate($from) !== null) {
            $where[] = 'p.played_on >= \'' . $from . '\'';
        }
        if ($to !== null && self::validDate($to) !== null) {
            $where[] = 'p.played_on <= \'' . $to . '\'';
        }
        $rows = $this->fetchAll(
            'SELECT p.play_id, p.battlegame_id, p.played_on, p.player_count, p.logged_by FROM ' . DB_PREFIX . 'battlegame_play p
             WHERE ' . implode(' AND ', $where) . ' ORDER BY p.played_on DESC, p.play_id DESC LIMIT ' . self::LIST_MAX
        );
        $viewer = $this->game()->viewer($uid);
        $titles = [];
        $out    = [];
        foreach ($rows as $r) {
            $gid = (int) $r['battlegame_id'];
            if (!array_key_exists($gid, $titles)) {
                $g = $this->game()->getRow($gid);
                $titles[$gid] = $g !== null && BattleGame::canView($g, $viewer) ? (string) $g['title'] : null;
            }
            $out[] = [
                'play_id'      => (int) $r['play_id'],
                'game'         => $titles[$gid] === null ? ['id' => null, 'title' => 'A game you cannot see'] : ['id' => $gid, 'title' => $titles[$gid]],
                'played_on'    => (string) $r['played_on'],
                'player_count' => $r['player_count'] === null ? null : (int) $r['player_count'],
                'mine'         => (int) $r['logged_by'] === $uid,
            ];
        }
        return $this->ok(['Plays' => $out]);
    }

    /**
     * Days since the latest play of each game at this park, as of $onDate, for the games that have one.
     *
     * @param list<int> $gameIds
     * @return array<int, int> game id => days (0 = played that day)
     */
    public function lastPlayedDays(int $parkId, array $gameIds, string $onDate): array
    {
        $ids  = array_values(array_unique(array_filter(array_map('intval', $gameIds), static fn($i) => $i > 0)));
        $date = self::validDate($onDate);
        if (!$ids || $date === null || $parkId <= 0) {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT battlegame_id, DATEDIFF(\'' . $date . '\', MAX(played_on)) AS d FROM ' . DB_PREFIX . 'battlegame_play
             WHERE park_id = ' . (int) $parkId . ' AND played_on <= \'' . $date . '\' AND battlegame_id IN (' . implode(',', $ids) . ')
             GROUP BY battlegame_id'
        ) as $r) {
            $out[(int) $r['battlegame_id']] = (int) $r['d'];
        }
        return $out;
    }

    /** How many times the game has been logged anywhere: the bare count the game page shows to everyone who can view it. */
    public function countForGame(int $gameId): int
    {
        $r = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_play WHERE battlegame_id = ' . (int) $gameId);
        return (int) ($r['n'] ?? 0);
    }

    /**
     * The parks the caller may log a game for in the game page's picker: the home park and the parks of the caller's own
     * authorization rows, each confirmed with the same check `log` makes. (A kingdom officer may log at any park of the kingdom
     * from that park's sign-in page; the list does not enumerate the kingdom.)
     *
     * @return list<array{id: int, name: string}>
     */
    public function parksFor(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }
        $ids  = [];
        $home = $this->fetchRow('SELECT park_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $uid);
        if ($home !== null && (int) $home['park_id'] > 0) {
            $ids[(int) $home['park_id']] = true;
        }
        foreach ($this->fetchAll('SELECT DISTINCT park_id FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ' . (int) $uid . ' AND park_id > 0') as $r) {
            $ids[(int) $r['park_id']] = true;
        }
        $out = [];
        foreach (array_keys($ids) as $pid) {
            $name = $this->game()->parkName($pid);
            if ($name !== null && $this->mayLogAt($uid, $pid)) {
                $out[] = ['id' => $pid, 'name' => $name];
            }
        }
        usort($out, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    // -----------------------------------------------------------------------
    // Plumbing (copied per class, README 5.3)
    // -----------------------------------------------------------------------

    private static function nowSql(): string
    {
        return '\'' . date('Y-m-d H:i:s') . '\'';
    }

    /** @return list<array<string, mixed>> */
    private function fetchAll(string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function fetchRow(string $sql): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs && $rs->Next()) {
            return $rs->CurrentFieldSet();
        }
        return null;
    }

    private function exec(string $sql): bool
    {
        $this->db->Clear();
        if (method_exists($this->db, 'ExecuteChecked')) {
            return (bool) $this->db->ExecuteChecked($sql);
        }
        $this->db->Execute($sql);
        return true;
    }

    /** @param array<string, mixed> $payload */
    private function ok(array $payload = []): array
    {
        return ['Status' => 0, 'Error' => ''] + $payload;
    }

    private function fail(string $error): array
    {
        return ['Status' => 1, 'Error' => $error];
    }

    private function denied(string $error): array
    {
        return ['Status' => 3, 'Error' => $error];
    }
}
