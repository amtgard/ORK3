<?php

/**
 * BattleGameFeedback — CA-07: structured after-game feedback on a logged play (ork_battlegame_play_feedback, db-migrations/2026-12-15g).
 * READS ork_battlegame_play, never alters it; when a play is taken back (the library's play_undo) the `play_undone` hook
 * (BattleGameFeatures::fire) deletes its entry here, and any older orphan row is ignored by every read (they join on the play). Cuttable with CA-07. Envelope as README 5.3: Status 0 ok; 1 bad request or not found; 3 not allowed.
 *
 * Privacy: only the person who logged a play writes or reads its entry (`mine`, note included). Everyone who may see the game gets
 * aggregates only (`summary`), and only from 3 different people with feedback up (each one's latest entry); a note never leaves `mine`.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor, no I/O beyond `global $DB`.
 */
class BattleGameFeedback
{
    public const MIN_PLAYS    = 3;
    public const MAX_MINUTES  = 600;
    public const MAX_NOTE     = 200;
    public const VERDICTS     = ['worked' => 'Worked well', 'fine' => 'Fine', 'not_again' => 'Not again'];
    public const BALANCED     = ['yes' => 'Balanced', 'one_sided' => 'One-sided'];

    private $db;
    private ?BattleGame $game = null;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    private function game(): BattleGame
    {
        return $this->game ??= new BattleGame();
    }

    /**
     * Hook `play_undone` (BattleGameFeatures::hooks): the play is gone, so its entry goes too and a reused play id can never pick it up.
     * Runs whether or not the addition is switched on; a database without the CA-07 table just fails the statement quietly.
     */
    public static function onPlayUndone(array $ctx): void
    {
        $playId = (int) ($ctx['play_id'] ?? 0);
        if ($playId > 0) {
            (new self())->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_play_feedback WHERE play_id = ' . $playId);
        }
    }

    // -----------------------------------------------------------------------
    // Pure
    // -----------------------------------------------------------------------

    /** Nearest-rank percentile ($p 1..100) of a sorted list of ints. */
    public static function percentile(array $sorted, int $p): ?int
    {
        $n = count($sorted);
        if ($n === 0) {
            return null;
        }
        $rank = max(1, (int) ceil($p / 100 * $n));
        return (int) $sorted[min($n, $rank) - 1];
    }

    /**
     * Aggregates from rows {verdict, balanced, minutes, player_count}. `best_min` / `best_max` are the 25th and 75th percentile (nearest
     * rank) of player_count over "worked" plays that have a count, from at least 3 such plays (else null); `typical_minutes` is the median
     * of minutes from at least 3 values (else null; an even count averages the two middle values, rounded).
     *
     * @return array{plays: int, worked: int, fine: int, not_again: int, balanced_yes: int, one_sided: int, best_min: ?int, best_max: ?int, best_from: int, typical_minutes: ?int}
     */
    public static function aggregate(array $rows): array
    {
        $a = ['plays' => count($rows), 'worked' => 0, 'fine' => 0, 'not_again' => 0, 'balanced_yes' => 0, 'one_sided' => 0,
            'best_min' => null, 'best_max' => null, 'best_from' => 0, 'typical_minutes' => null];
        $counts = [];
        $mins   = [];
        foreach ($rows as $r) {
            $v = $r['verdict'] ?? null;
            if (isset(self::VERDICTS[$v])) {
                $a[$v]++;
            }
            $b = $r['balanced'] ?? null;
            if ($b === 'yes') {
                $a['balanced_yes']++;
            } elseif ($b === 'one_sided') {
                $a['one_sided']++;
            }
            if ($v === 'worked' && isset($r['player_count']) && (int) $r['player_count'] > 0) {
                $counts[] = (int) $r['player_count'];
            }
            if (isset($r['minutes']) && (int) $r['minutes'] > 0) {
                $mins[] = (int) $r['minutes'];
            }
        }
        if (count($counts) >= self::MIN_PLAYS) {
            sort($counts);
            $a['best_min']  = self::percentile($counts, 25);
            $a['best_max']  = self::percentile($counts, 75);
            $a['best_from'] = count($counts);
        }
        if (count($mins) >= self::MIN_PLAYS) {
            sort($mins);
            $n = count($mins);
            $a['typical_minutes'] = $n % 2 === 1 ? $mins[intdiv($n, 2)] : (int) round(($mins[$n / 2 - 1] + $mins[$n / 2]) / 2);
        }
        return $a;
    }

    /**
     * One entry per person: of the rows {logged_by, play_id, updated_at, ...} only each logger's latest (by updated_at, then play id) is kept,
     * so one person logging the same game on several days counts once (gatekeeper-12). Rows without a logger are dropped.
     *
     * @return list<array<string, mixed>>
     */
    public static function latestPerLogger(array $rows): array
    {
        $best = [];
        foreach ($rows as $r) {
            $by = (int) ($r['logged_by'] ?? 0);
            if ($by <= 0) {
                continue;
            }
            $key = (string) ($r['updated_at'] ?? '') . '|' . str_pad((string) (int) ($r['play_id'] ?? 0), 12, '0', STR_PAD_LEFT);
            if (!isset($best[$by]) || strcmp($key, $best[$by][0]) > 0) {
                $best[$by] = [$key, $r];
            }
        }
        return array_values(array_map(static fn (array $b): array => $b[1], $best));
    }

    /** The one line the game page shows, from aggregate() output ('' when it has too few plays). Plain text; the caller escapes. */
    public static function line(array $a): string
    {
        if ((int) ($a['plays'] ?? 0) < self::MIN_PLAYS) {
            return '';
        }
        $bits = ['Feedback from ' . (int) $a['plays'] . ' people'];
        if ((int) $a['worked'] > 0) {
            $bits[] = 'worked well ' . (int) $a['worked'];
        }
        if ((int) $a['not_again'] > 0) {
            $bits[] = 'not again ' . (int) $a['not_again'];
        }
        if ($a['best_min'] !== null) {
            $bits[] = 'best with ' . ($a['best_min'] === $a['best_max'] ? $a['best_min'] : $a['best_min'] . ' to ' . $a['best_max']) . ' players (from ' . (int) $a['best_from'] . ' people)';
        }
        if ((int) $a['one_sided'] > (int) $a['balanced_yes']) {
            $bits[] = 'often one-sided';
        } elseif ((int) $a['balanced_yes'] > 0) {
            $bits[] = 'usually balanced';
        }
        if ($a['typical_minutes'] !== null) {
            $bits[] = 'usually ' . (int) $a['typical_minutes'] . ' min';
        }
        return implode(' · ', $bits);
    }

    // -----------------------------------------------------------------------
    // Writes and reads
    // -----------------------------------------------------------------------

    /**
     * Store (replace) the logger's entry. $f: verdict, balanced, minutes, note (each optional; '' or null clears it). An entry with
     * nothing in it is deleted. Only the person who logged the play.
     *
     * @return array Status
     */
    public function save(int $uid, int $playId, array $f): array
    {
        $play = $this->playOf($uid, $playId);
        if (isset($play['Status'])) {
            return $play;
        }
        $verdict = $f['verdict'] ?? null;
        $verdict = ($verdict === null || $verdict === '') ? null : $verdict;
        if ($verdict !== null && !isset(self::VERDICTS[$verdict])) {
            return $this->fail('Pick one of the answers.');
        }
        $bal = $f['balanced'] ?? null;
        $bal = ($bal === null || $bal === '') ? null : $bal;
        if ($bal !== null && !isset(self::BALANCED[$bal])) {
            return $this->fail('Pick one of the answers.');
        }
        $min = $f['minutes'] ?? null;
        if ($min === null || $min === '') {
            $min = null;
        } elseif (!(is_int($min) || (is_string($min) && ctype_digit($min))) || (int) $min < 1 || (int) $min > self::MAX_MINUTES) {
            return $this->fail('Minutes must be between 1 and ' . self::MAX_MINUTES . '.');
        } else {
            $min = (int) $min;
        }
        $note = is_string($f['note'] ?? null) ? trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $f['note'])) : '';
        if (mb_strlen($note) > self::MAX_NOTE) {
            return $this->fail('Keep the note under ' . self::MAX_NOTE . ' characters.');
        }
        if ($verdict === null && $bal === null && $min === null && $note === '') {
            $this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_play_feedback WHERE play_id = ' . (int) $playId);
            return $this->ok();
        }
        $now = '\'' . date('Y-m-d H:i:s') . '\'';
        $ok = $this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_play_feedback (play_id, verdict, balanced, minutes, note, created_at, updated_at) VALUES ('
            . (int) $playId . ', ' . ($verdict === null ? 'NULL' : '\'' . $verdict . '\'') . ', ' . ($bal === null ? 'NULL' : '\'' . $bal . '\'') . ', ' . ($min === null ? 'NULL' : (int) $min) . ', '
            . $this->val($note) . ', ' . $now . ', ' . $now . ') ON DUPLICATE KEY UPDATE verdict = VALUES(verdict), balanced = VALUES(balanced), minutes = VALUES(minutes), note = VALUES(note), updated_at = VALUES(updated_at)');
        return $ok ? $this->ok() : $this->fail('Could not save. Try again.');
    }

    /**
     * The logger's own entry (note included). A play that is not theirs, or is gone, reads as not found.
     *
     * @return array Status, Feedback {verdict, balanced, minutes, note}|null
     */
    public function mine(int $uid, int $playId): array
    {
        $play = $this->playOf($uid, $playId);
        if (isset($play['Status'])) {
            return $play;
        }
        $r = $this->fetchRow('SELECT verdict, balanced, minutes, note FROM ' . DB_PREFIX . 'battlegame_play_feedback WHERE play_id = ' . (int) $playId);
        return $this->ok(['Feedback' => $r === null ? null : [
            'verdict' => $r['verdict'] === null ? null : (string) $r['verdict'], 'balanced' => $r['balanced'] === null ? null : (string) $r['balanced'],
            'minutes' => $r['minutes'] === null ? null : (int) $r['minutes'], 'note' => (string) $r['note'],
        ]]);
    }

    /**
     * Aggregates for a game, no notes, [] below 3 different people with feedback (each person's latest entry counts once). Plays that were taken back are ignored (the join).
     * The caller has already checked canView (summaryFor does it).
     *
     * @return array aggregate() output plus Line, or [] when there is too little
     */
    public function summary(int $gameId): array
    {
        $rows = $this->fetchAll('SELECT f.verdict, f.balanced, f.minutes, f.updated_at, p.play_id, p.logged_by, p.player_count FROM ' . DB_PREFIX . 'battlegame_play_feedback f JOIN ' . DB_PREFIX
            . 'battlegame_play p ON p.play_id = f.play_id WHERE p.battlegame_id = ' . (int) $gameId
            // An entry with only a note says nothing about the game and is not counted toward the threshold (review M4).
            . ' AND (f.verdict IS NOT NULL OR f.balanced IS NOT NULL OR f.minutes IS NOT NULL)');
        // One entry per person (their latest for this game), and at least MIN_PLAYS different people (gatekeeper-12).
        $rows = self::latestPerLogger($rows);
        if (count($rows) < self::MIN_PLAYS) {
            return [];
        }
        $a = self::aggregate($rows);
        return $a + ['line' => self::line($a)];
    }

    /** summary() for a viewer: a game they cannot see is not found. @return array Status, Summary */
    public function summaryFor(int $gameId, int $uid, ?string $slug = null): array
    {
        $row = $this->game()->getRow($gameId);
        if ($row === null || !BattleGame::canView($row, $this->game()->viewer($uid, $slug))) {
            return $this->fail('Battle game not found.');
        }
        return $this->ok(['Summary' => $this->summary($gameId)]);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** The play row when $uid logged it, else an error envelope (not found for anyone else's). */
    private function playOf(int $uid, int $playId): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in first.');
        }
        if (!empty($this->game()->viewer($uid)['read_only'])) {
            return $this->denied('Your account cannot change games right now.');
        }
        $r = $playId > 0 ? $this->fetchRow('SELECT play_id, battlegame_id, logged_by FROM ' . DB_PREFIX . 'battlegame_play WHERE play_id = ' . (int) $playId) : null;
        if ($r === null || (int) $r['logged_by'] !== $uid) {
            return $this->fail('That play is not in your log.');
        }
        // The logger may write on any play of theirs whose game is still active, however they reached it (a share link included, gatekeeper-09):
        // only they ever read the entry. A removed or deleted game is gone for them too (review N2).
        $game = $this->game()->getRow((int) $r['battlegame_id']);
        if ($game === null || ($game['status'] ?? 'active') !== 'active') {
            return $this->fail('That play is not in your log.');
        }
        return $r;
    }

    private function val($s): string
    {
        return $s === null ? 'NULL' : '\'' . str_replace(["'", '\\'], ["''", '\\\\'], (string) $s) . '\'';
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
