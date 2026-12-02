<?php

/**
 * Taking a qualification test through API v2 (Phase 3 W-21, ruling P3-44; orkservice/Api/src/V2/Resources/QualTakeResource.php).
 *
 * An OPEN attempt (`ork_qual_open_attempt`, its own id space, never a `qual_attempt_id`) binds the questions served to a player
 * (and each question's answer options and mode as served) until the player submits. One per (player, kingdom, test type):
 * opening a new one replaces the old. `QualTest` checks no authority and returns raw values, so this class holds every rule
 * the website's controller holds, and the ones it lacks:
 *
 *   - the kingdom's `QualTest*Enabled` switch, the attempt limit and a Legend's record are checked at open (and again at
 *     submit);
 *   - submit grades exactly the served questions and all of them (the website grades any non-empty subset);
 *   - the attempt is consumed by one conditional upsert whose affected-row count decides (`QualTest::tryConsumeRetake`
 *     answers true unconditionally);
 *   - the player's qualification flag (`ork_mundane.*_qualified`) is synced only when their home kingdom is in the test
 *     kingdom's family (`ApiDataQualTests::kingdom_family`; the website sets it from any kingdom's test).
 *
 * Every write method returns the standard FLAT shape `['Status' => int, 'Error' => string, 'Detail' => mixed]`: 0 success,
 * -1 not found (404), 3 state conflict (409), 4 invalid input (422; `Detail` names the field), 5 refused (403), 1 internal.
 *
 * New SQL lives here: bound parameters or (int) casts only (gate 5). Public methods have an underscore in their name (the
 * JSON service exposes every public method of a whitelisted class); the constructor does no I/O. A player's test actions
 * are serialised by one named lock (`ApiNamedLock`, `qual-take:<player>`), released in `finally`.
 */
class ApiDataQualAttempts extends Ork3
{
    /** Hours an open attempt stays answerable. */
    public const TTL_HOURS = 6;
    /** Seconds to wait for the player's lock. */
    public const LOCK_WAIT = 5;

    public const RETAKES_SPENT = 'You have used every attempt this test allows. Please reach out to your local monarchy for further instructions.';

    public function __construct()
    {
        parent::__construct();
    }

    // ---------------------------------------------------------------- opening

    /**
     * Opens an attempt at a kingdom's test for a player: checks the test is switched on, the player is not a Legend and has
     * attempts left, draws the live version's questions through `QualTest::getQuestionsForTest` (answer options shuffled, no
     * key), and binds them in a new open attempt that replaces any earlier one of the same player, kingdom and test. Nothing
     * is consumed. `Detail` is the attempt as `served()` returns it.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function start_attempt(int $player_id, int $kingdom_id, string $type): array
    {
        if ($type !== 'reeve' && $type !== 'corpora') {
            return self::fail(-1, 'Not found');
        }
        $refusal = $this->taker_refusal($player_id, $kingdom_id, $type);
        if ($refusal !== null) {
            return $refusal;
        }
        $locks = new ApiNamedLock();
        $lock = ApiNamedLock::lock_name('qual-take:' . $player_id);
        if (!$locks->acquire_lock($lock, self::LOCK_WAIT)) {
            return self::fail(3, 'Another request for your test is still running; try again.');
        }
        try {
            $qt = new QualTest();
            $cfg = $qt->getConfig($kingdom_id, $type);
            if (!$this->has_attempts_left($qt, $player_id, $kingdom_id, $type, (int)$cfg['MaxRetakes'])) {
                return self::fail(3, self::RETAKES_SPENT);
            }
            $questions = $qt->getQuestionsForTest($kingdom_id, $type, (int)$cfg['QuestionCount']);
            if (!is_array($questions) || $questions === []) {
                return self::fail(3, 'This test does not have enough questions to draw right now; please try again later.');
            }
            $served = [];
            foreach ($questions as $q) {
                $served[] = [
                    'qual_question_id' => (int)$q['QualQuestionId'],
                    'answer_mode' => $q['AnswerMode'] === 'multi' ? 'multi' : 'single',
                    'answer_ids' => array_map(static fn (array $a): int => (int)$a['QualAnswerId'], $q['Answers']),
                ];
            }
            $id = $this->open_attempt($player_id, $kingdom_id, $type, $served);
            $row = $id > 0 ? $this->load_open_attempt($id) : null;
            if ($row === null) {
                return self::fail(1, 'The attempt could not be opened.');
            }
            return self::ok([
                'qual_open_attempt_id' => $id,
                'kingdom_id' => $kingdom_id,
                'test_type' => $type,
                'question_count' => count($questions),
                'pass_percent' => (int)$cfg['PassPercent'],
                'instructions' => $cfg['Instructions'] ?? null,
                'expires_at' => $row['expires_at'],
                'checks_remaining' => $this->checks_remaining($row, $cfg),
                'questions' => $questions,
            ]);
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /**
     * Stores a new open attempt for the served questions, replacing the player's earlier one at this kingdom's test, and returns
     * its id (read back by the unique player, kingdom and type, never `LAST_INSERT_ID`), 0 when it could not be written.
     * `$served` is a list of `['qual_question_id' => int, 'answer_mode' => 'single'|'multi', 'answer_ids' => list<int>]` in the
     * order served. Callers hold the player's lock.
     *
     * @param list<array{qual_question_id:int,answer_mode:string,answer_ids:list<int>}> $served
     */
    public function open_attempt(int $player_id, int $kingdom_id, string $type, array $served): int
    {
        $ids = [];
        $answers = [];
        foreach ($served as $s) {
            $qid = (int)$s['qual_question_id'];
            $ids[] = $qid;
            $answers[(string)$qid] = ['mode' => $s['answer_mode'] === 'multi' ? 'multi' : 'single', 'answer_ids' => array_values(array_map('intval', $s['answer_ids']))];
        }
        $key = ['pid' => $player_id, 'kid' => $kingdom_id, 'tt' => $type];
        $this->run('DELETE FROM ' . DB_PREFIX . 'qual_open_attempt WHERE player_id = :pid AND kingdom_id = :kid AND test_type = :tt', $key, 'open_attempt');
        $this->run(
            'INSERT INTO ' . DB_PREFIX . 'qual_open_attempt (player_id, kingdom_id, test_type, question_ids, served_answers, checks_used, created_at, expires_at)'
            . ' VALUES (:pid, :kid, :tt, :qids, :served, 0, NOW(), NOW() + INTERVAL ' . (int)self::TTL_HOURS . ' HOUR)',
            $key + ['qids' => json_encode($ids), 'served' => json_encode($answers)],
            'open_attempt'
        );
        $rows = $this->fetch_rows(
            'SELECT qual_open_attempt_id FROM ' . DB_PREFIX . 'qual_open_attempt WHERE player_id = :pid AND kingdom_id = :kid AND test_type = :tt',
            $key,
            'open_attempt'
        );
        return (int)($rows[0]['qual_open_attempt_id'] ?? 0);
    }

    /**
     * An open attempt: `qual_open_attempt_id`, `player_id`, `kingdom_id`, `test_type`, `question_ids` (list<int>, served order),
     * `served` (qual_question_id => ['mode', 'answer_ids']), `checks_used`, `expires_at` (UTC, `Y-m-d\TH:i:s\Z`, from the seconds left on the database
     * clock, so the two clocks' zones never meet) and `expired` (judged by the database clock); null for an unknown id.
     *
     * @return array<string,mixed>|null
     */
    public function load_open_attempt(int $qual_open_attempt_id): ?array
    {
        $rows = $this->fetch_rows(
            'SELECT qual_open_attempt_id, player_id, kingdom_id, test_type, question_ids, served_answers, checks_used,'
            . ' TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS seconds_left'
            . ' FROM ' . DB_PREFIX . 'qual_open_attempt WHERE qual_open_attempt_id = :id',
            ['id' => $qual_open_attempt_id],
            'load_open_attempt'
        );
        if ($rows === []) {
            return null;
        }
        $r = $rows[0];
        $served = [];
        foreach ((array)json_decode((string)$r['served_answers'], true) as $qid => $s) {
            $served[(int)$qid] = ['mode' => ($s['mode'] ?? '') === 'multi' ? 'multi' : 'single', 'answer_ids' => array_values(array_map('intval', (array)($s['answer_ids'] ?? [])))];
        }
        return [
            'qual_open_attempt_id' => (int)$r['qual_open_attempt_id'],
            'player_id' => (int)$r['player_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
            'test_type' => (string)$r['test_type'],
            'question_ids' => array_values(array_map('intval', (array)json_decode((string)$r['question_ids'], true))),
            'served' => $served,
            'checks_used' => (int)$r['checks_used'],
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() + (int)$r['seconds_left']),
            'expired' => (int)$r['seconds_left'] <= 0,
        ];
    }

    // ---------------------------------------------------------------- shared checks

    /**
     * Why this player may not take this kingdom's test now, or null: a Legend's record (5), or a test the kingdom has not
     * switched on for players (3; the `QualTestReeveEnabled`/`QualTestCorporaEnabled` kingdom configuration, as the website's
     * `requireTestEnabled`).
     *
     * @return array{Status:int,Error:string,Detail:mixed}|null
     */
    private function taker_refusal(int $player_id, int $kingdom_id, string $type): ?array
    {
        if (Legend::isLegend($player_id)) {
            return self::fail(5, 'Tests cannot be taken on a Legend\'s record.');
        }
        $flag = $type === 'corpora' ? 'QualTestCorporaEnabled' : 'QualTestReeveEnabled';
        $configs = Common::get_configs($kingdom_id, CFG_KINGDOM);
        if (!isset($configs[$flag]) || (int)$configs[$flag]['Value'] !== 1) {
            return self::fail(3, 'This kingdom does not offer this test.');
        }
        return null;
    }

    /** True while the player is under the kingdom's attempt limit (no limit when it is 0). */
    private function has_attempts_left(QualTest $qt, int $player_id, int $kingdom_id, string $type, int $max): bool
    {
        return $max <= 0 || $qt->getRetakeCount($player_id, $kingdom_id, $type) < $max;
    }

    /**
     * Answer checks left on an open attempt: one per served question, and none unless the kingdom's settings show the correct
     * answers on a missed question (`show_correct_on_incorrect`).
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $cfg
     */
    private function checks_remaining(array $row, array $cfg): int
    {
        if (empty($cfg['ShowCorrectOnIncorrect'])) {
            return 0;
        }
        return max(0, count($row['question_ids']) - (int)$row['checks_used']);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * One bound read. Clears the handle and binds `$params` itself, so a caller cannot inherit stray bindings.
     *
     * @param array<string,int|string> $params
     * @return list<array<string,mixed>>
     */
    private function fetch_rows(string $sql, array $params, string $what): array
    {
        $this->db->Clear();
        foreach ($params as $k => $v) {
            $this->db->{$k} = $v;
        }
        $rs = $this->db->DataSet($sql);
        $this->check($rs, $what);
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /**
     * One bound write; returns the affected-row count (changed rows: the connection does not set CLIENT_FOUND_ROWS, so an
     * upsert or UPDATE that leaves a row as it was counts 0).
     *
     * @param array<string,int|string> $params
     */
    private function run(string $sql, array $params, string $what): int
    {
        $this->db->Clear();
        foreach ($params as $k => $v) {
            $this->db->{$k} = $v;
        }
        $rs = $this->db->DataSet($sql);
        $this->check($rs, $what);
        return $rs ? (int)$rs->Size() : 0;
    }

    private function check(mixed $rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataQualAttempts::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }

    /** @return array{Status:int,Error:string,Detail:mixed} */
    private static function ok(mixed $detail): array
    {
        return ['Status' => 0, 'Error' => '', 'Detail' => $detail];
    }

    /** @return array{Status:int,Error:string,Detail:mixed} */
    private static function fail(int $status, string $error): array
    {
        return ['Status' => $status, 'Error' => $error, 'Detail' => null];
    }
}
