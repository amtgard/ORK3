<?php

/**
 * BattleGamePitch — CA-02: the author's own "in short" text and teaching tips for a game, and the automatic summary beside them.
 * All SQL of the addition lives here (table ork_battlegame_pitch, db-migrations/2026-12-15d). Cuttable with CA-02.
 * Envelope as README 5.3: Status 0 ok; 1 bad request or not found; 3 not allowed.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor, no I/O beyond `global $DB`.
 */
class BattleGamePitch
{
    /** Longest author text, characters. */
    public const MAX_CHARS = 5000;

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** Whether the author wrote a pitch or tips for the game (one cheap query; the page fetches the text only then). */
    public function exists(int $gameId): bool
    {
        return $this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . (int) $gameId) !== null;
    }

    /**
     * What the game page shows. Anyone who may see the game may read its pitch (it is on the page anyway); the stored text is
     * Markdown source plus its rendered, sanitised-on-the-client HTML.
     *
     * @return array Status, AutoSummary, AutoPitch, PitchMd, TeachMd, Html{pitch, teach}, CanEdit | Status 1 not found
     */
    public function get(int $gameId, int $uid, ?string $slug = null): array
    {
        $bg = new BattleGame();
        $r  = $bg->get($gameId, $uid, $slug);
        if ((int) ($r['Status'] ?? 1) !== 0) {
            return $this->fail('Battle game not found.');
        }
        $game = $r['Game'];
        $row  = $this->fetchRow('SELECT pitch_md, teach_md, updated_at FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . (int) $gameId);
        $pitch = (string) ($row['pitch_md'] ?? '');
        $teach = (string) ($row['teach_md'] ?? '');
        return $this->ok([
            'AutoSummary' => BattleGameNarrator::summary($game),
            'AutoPitch'   => BattleGameNarrator::pitch($game),
            'PitchMd'     => $pitch,
            'TeachMd'     => $teach,
            'Html'        => ['pitch' => $bg->renderMarkdown($pitch), 'teach' => $bg->renderMarkdown($teach)],
            'CanEdit'     => !empty($game['can_edit']),
            'Token'       => self::tokenOf($row),
        ]);
    }

    /**
     * The stale-edit token of a pitch row: a short hash of its text and time, or 'none' when the game has no pitch yet (so two people
     * who both start from nothing are caught too).
     */
    private static function tokenOf(?array $row): string
    {
        if ($row === null) {
            return 'none';
        }
        return substr(sha1((string) ($row['updated_at'] ?? '') . '|' . (string) ($row['pitch_md'] ?? '') . '|' . (string) ($row['teach_md'] ?? '')), 0, 16);
    }

    /**
     * Profanity in the author's text, keyed pitch.pitch_md / pitch.teach_md, as BattleGame::profanityErrors keys its own fields.
     *
     * @return array<string, string>
     */
    private static function profanity(string $pitchMd, string $teachMd): array
    {
        $out = [];
        foreach (['pitch_md' => $pitchMd, 'teach_md' => $teachMd] as $k => $text) {
            if ($text !== '' && BattleGame::profanityErrors(['core' => ['summary' => $text]])) {
                $out['pitch.' . $k] = ProfanityFilter::ERROR_MESSAGE;
            }
        }
        return $out;
    }

    /**
     * For BattleGame::shareRefusal: the stored pitch and teaching tips were not word-checked while the game was a private draft, so
     * they are checked when it is shared. Null when the text is clean or there is none.
     *
     * @return array|null The refusal envelope (Status 1, Error, Errors keyed pitch.pitch_md / pitch.teach_md), or null
     */
    public static function textsRefusal(int $gameId): ?array
    {
        // This addition's own switch: with it off there is nothing to check (and its table may not exist yet).
        if (class_exists('BattleGameFeatures') && !BattleGameFeatures::on('narrate')) {
            return null;
        }
        $row = (new self())->fetchRow('SELECT pitch_md, teach_md FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . (int) $gameId);
        if ($row === null) {
            return null;
        }
        $bad = self::profanity((string) ($row['pitch_md'] ?? ''), (string) ($row['teach_md'] ?? ''));
        return $bad ? ['Status' => 1, 'Error' => ProfanityFilter::ERROR_MESSAGE, 'Errors' => $bad] : null;
    }

    /**
     * Copy the pitch of one game to another (BattleGame::copy, inside its transaction). True when there was nothing to copy; false only
     * when the SQL fails.
     */
    public static function copyTo(int $fromId, int $toId): bool
    {
        $me = new self();
        if ($fromId <= 0 || $toId <= 0 || $me->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . $fromId) === null) {
            return true;
        }
        return $me->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_pitch (battlegame_id, pitch_md, teach_md, updated_by, updated_at) '
            . 'SELECT ' . $toId . ', pitch_md, teach_md, updated_by, updated_at FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . $fromId
            . ' ON DUPLICATE KEY UPDATE pitch_md = VALUES(pitch_md), teach_md = VALUES(teach_md), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
    }

    /**
     * Save (or with $reset delete) the author's text. Only someone who may edit the game; an empty text on both sides deletes the row.
     *
     * $token (from get) makes the save a compare-and-set: when the text was changed since, nothing is written and the answer is
     * Status 1 with Stale true.
     *
     * @return array Status 0 | 1 bad request or not found or stale | 3 not allowed
     */
    public function save(int $uid, int $gameId, string $pitchMd, string $teachMd, bool $reset = false, ?string $token = null): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to edit this game.');
        }
        $bg  = new BattleGame();
        $row = $bg->getRow($gameId);
        if ($row === null) {
            return $this->fail('Battle game not found.');
        }
        $viewer = $bg->viewer($uid);
        if (!BattleGame::canView($row, $viewer)) {
            return $this->fail('Battle game not found.');
        }
        if (!BattleGame::canEdit($row, $viewer)) {
            return $this->denied(BattleGame::ownerRef($row)[0] === 'player' ? 'Only the game\'s owner can change this.' : 'Only the game\'s keepers can change this.');
        }
        $pitchMd = trim($pitchMd);
        $teachMd = trim($teachMd);
        if (mb_strlen($pitchMd) > self::MAX_CHARS || mb_strlen($teachMd) > self::MAX_CHARS) {
            return $this->fail('Keep each text under ' . self::MAX_CHARS . ' characters.');
        }
        // The text sits at the top of the page everyone the game is shared with reads: same word check as the summary (review M1).
        if (($row['visibility'] ?? 'private') !== 'private' || !empty($row['share_slug'])) {
            $bad = self::profanity($pitchMd, $teachMd);
            if ($bad) {
                return $this->fail(ProfanityFilter::ERROR_MESSAGE) + ['Errors' => $bad];
            }
        }
        $g = (int) $gameId;
        $tx = $token !== null && $token !== '';
        if ($tx) {
            // Lock the game row, then compare: a second officer's save waits here and then sees the first one's text changed.
            if (!$this->exec('START TRANSACTION')) {
                return $this->fail('Could not save. Try again.');
            }
            $this->fetchRow('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $g . ' FOR UPDATE');
            $cur = $this->fetchRow('SELECT pitch_md, teach_md, updated_at FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . $g);
            if (!hash_equals(self::tokenOf($cur), (string) $token)) {
                $this->exec('ROLLBACK');
                return $this->fail('This text was changed somewhere else. Reload to see it.') + ['Stale' => true];
            }
        }
        if ($reset || ($pitchMd === '' && $teachMd === '')) {
            $ok = $this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . $g);
            return $tx ? $this->finish($ok, $g) : ($ok ? $this->saved($g) : $this->fail('Could not save. Try again.'));
        }
        $now = '\'' . date('Y-m-d H:i:s') . '\'';
        $ok  = $this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_pitch (battlegame_id, pitch_md, teach_md, updated_by, updated_at) VALUES ('
            . $g . ', ' . $this->val($pitchMd) . ', ' . $this->val($teachMd) . ', ' . (int) $uid . ', ' . $now . ') '
            . 'ON DUPLICATE KEY UPDATE pitch_md = VALUES(pitch_md), teach_md = VALUES(teach_md), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)');
        if ($tx) {
            return $this->finish($ok, $g);
        }
        return $ok ? $this->saved($g) : $this->fail('Could not save. Try again.');
    }

    /** The success envelope of a save, with the new token so the editor can save again without a reload. */
    private function saved(int $g): array
    {
        return $this->ok(['Token' => self::tokenOf($this->fetchRow('SELECT pitch_md, teach_md, updated_at FROM ' . DB_PREFIX . 'battlegame_pitch WHERE battlegame_id = ' . $g))]);
    }

    /** Commit the open transaction (and report failure when the commit itself fails) or roll it back. */
    private function finish(bool $ok, int $g): array
    {
        if (!$ok) {
            $this->exec('ROLLBACK');
            return $this->fail('Could not save. Try again.');
        }
        if (!$this->exec('COMMIT')) {
            $this->exec('ROLLBACK');
            return $this->fail('Could not save. Try again.');
        }
        return $this->saved($g);
    }

    // -----------------------------------------------------------------------

    private function val(string $s): string
    {
        return $s === '' ? 'NULL' : '\'' . str_replace(["'", '\\'], ["''", '\\\\'], $s) . '\'';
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
