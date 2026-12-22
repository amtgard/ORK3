<?php

require_once __DIR__ . '/BattleGameDb.php';

/**
 * BattleGamePlay: the play log ("We played this", spec 14.4, phase 8). All play-log SQL lives here.
 *
 * A play is one row in ork_battlegame_play: a game, a park, a day (several plays of a game on one day are several rows). It is tied to attendance by (park_id, played_on) only and
 * never reads or writes ork_attendance, and it grants no credit. Logging needs the bar `CanAddAttendance` uses for the park
 * (HasAuthority AUTH_PARK AUTH_EDIT) and a game the logger may view. Envelope as README 5.3: Status 0 ok; 1 bad request and
 * not found; 3 not allowed.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor,
 * no I/O beyond `global $DB`.
 */
class BattleGamePlay
{
    use BattleGameDb;

    private $db;
    private ?BattleGame $game = null;

    /** A play can be logged for today or up to this many days back. */
    public const BACKDATE_DAYS = 30;
    /** Rows the officer list returns. */
    public const LIST_MAX = 200;
    /** The same log by the same person this soon after is a double tap or a retry, not another play. */
    public const REPEAT_SECONDS = 10;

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
     * Log that $gameId was played at $parkId on $playedOn. Each call logs another play (a game can be played several times a
     * day); the same call again within REPEAT_SECONDS answers that play's id with Existing true and changes nothing.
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
        // A park may play the same game several times in a day (review head-reeve-10), so every log is a new play. Only a
        // repeat of the same log by the same person within REPEAT_SECONDS (a double tap, a retried request) answers that play.
        $same = 'logged_by = ' . (int) $uid . ' AND battlegame_id = ' . (int) $gameId . ' AND park_id = ' . (int) $parkId . ' AND played_on = \'' . $date . '\'';
        $have = $this->fetchRow('SELECT play_id FROM ' . DB_PREFIX . 'battlegame_play WHERE ' . $same . ' AND created_at >= \''
            . date('Y-m-d H:i:s', time() - self::REPEAT_SECONDS) . '\' ORDER BY play_id DESC LIMIT 1');
        if ($have !== null) {
            return $this->ok(['PlayId' => (int) $have['play_id'], 'Existing' => true]);
        }
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_play (battlegame_id, park_id, played_on, event_calendardetail_id, player_count, layout_id, logged_by, created_at) VALUES ('
            . (int) $gameId . ', ' . (int) $parkId . ', \'' . $date . '\', 0, ' . ($playerCount === null ? 'NULL' : (int) $playerCount) . ', '
            . ($layoutId === null ? 'NULL' : (int) $layoutId) . ', ' . (int) $uid . ', ' . self::nowSql() . ')'
        );
        $id = $ok ? $this->lastInsertId() : 0;
        if ($ok && $id <= 0) {
            // lastInsertId() can read 0 on the shared handle: the newest row of this exact log is ours.
            $row = $this->fetchRow('SELECT play_id FROM ' . DB_PREFIX . 'battlegame_play WHERE ' . $same . ' ORDER BY play_id DESC LIMIT 1');
            $id  = $row === null ? 0 : (int) $row['play_id'];
        }
        if (!$ok || $id <= 0) {
            return $this->fail('Could not log this game.');
        }
        return $this->ok(['PlayId' => $id, 'Existing' => false]);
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
        $out    = [];
        // One query for every distinct game (only the columns canView reads, no Markdown text), not one SELECT * per game.
        $ids = array_values(array_unique(array_map(static fn ($r) => (int) $r['battlegame_id'], $rows)));
        $titles = [];
        if ($ids) {
            foreach ($this->fetchAll(
                'SELECT battlegame_id, title, status, visibility, scope_park_id, scope_kingdom_id, share_slug, owner_type, owner_id, owner_mundane_id FROM '
                . DB_PREFIX . 'battlegame WHERE battlegame_id IN (' . implode(',', $ids) . ')'
            ) as $g) {
                $titles[(int) $g['battlegame_id']] = BattleGame::canView($g, $viewer) ? (string) $g['title'] : null;
            }
        }
        foreach ($rows as $r) {
            $gid = (int) $r['battlegame_id'];
            $titles[$gid] = $titles[$gid] ?? null;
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
        $ids  = array_values(array_unique(array_filter(array_map('intval', $gameIds), static fn ($i) => $i > 0)));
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
        usort($out, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    // -----------------------------------------------------------------------
    // Plumbing (the shared BattleGameDb trait, plus the clock)
    // -----------------------------------------------------------------------

    private static function nowSql(): string
    {
        return '\'' . date('Y-m-d H:i:s') . '\'';
    }
}
