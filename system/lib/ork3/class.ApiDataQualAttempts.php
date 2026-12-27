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
    public const CHANGED = 'A question in this attempt was changed by the test\'s managers after it was served; start a new attempt (this one spent nothing).';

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
        return $this->with_lock($player_id, function () use ($player_id, $kingdom_id, $type): array {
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
        });
    }

    /**
     * Stores a new open attempt for the served questions, replacing the player's earlier one at this kingdom's test, and returns
     * its id (read back by the unique player, kingdom and type, never `LAST_INSERT_ID`), 0 when it could not be written.
     * `$served` is a list of `['qual_question_id' => int, 'answer_mode' => 'single'|'multi', 'answer_ids' => list<int>]` in the
     * order served. Callers hold the player's lock. Answers locked in by a check on the replaced attempt carry over.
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
        // A check locks an answer in until the player submits (fix round C-1): the replaced attempt's locks carry over whole, so
        // starting again never frees a question whose key a check revealed.
        $locks = [];
        foreach ($this->fetch_rows('SELECT checked_answers FROM ' . DB_PREFIX . 'qual_open_attempt WHERE player_id = :pid AND kingdom_id = :kid AND test_type = :tt', $key, 'open_attempt') as $old) {
            $locks = self::decode_checked((string)$old['checked_answers']);
        }
        // A carried lock whose pick names options that no longer exist, or no longer fits the question's mode, can never be
        // submitted: drop it (fix round 2, I-1). It frees nothing: the key a check revealed named options that are gone.
        $locks = self::prune_locks($locks, $this->current_options(array_keys($locks), $kingdom_id, $type), true);
        $used = count(array_intersect($ids, array_keys($locks)));
        $this->run('DELETE FROM ' . DB_PREFIX . 'qual_open_attempt WHERE player_id = :pid AND kingdom_id = :kid AND test_type = :tt', $key, 'open_attempt');
        $this->run(
            'INSERT INTO ' . DB_PREFIX . 'qual_open_attempt (player_id, kingdom_id, test_type, question_ids, served_answers, checked_answers, checks_used, created_at, expires_at)'
            . ' VALUES (:pid, :kid, :tt, :qids, :served, :checked, :used, NOW(), NOW() + INTERVAL ' . (int)self::TTL_HOURS . ' HOUR)',
            $key + ['qids' => json_encode($ids), 'served' => json_encode($answers), 'checked' => self::encode_checked($locks), 'used' => $used],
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
     * `served` (qual_question_id => ['mode', 'answer_ids']), `checked` (qual_question_id => sorted list<int>: answers locked in by a
     * check; may name questions of a replaced attempt), `checks_used`, `expires_at` (UTC, `Y-m-d\TH:i:s\Z`, from the seconds left on the database
     * clock, so the two clocks' zones never meet) and `expired` (judged by the database clock); null for an unknown id.
     *
     * @return array<string,mixed>|null
     */
    public function load_open_attempt(int $qual_open_attempt_id): ?array
    {
        $rows = $this->fetch_rows(
            'SELECT qual_open_attempt_id, player_id, kingdom_id, test_type, question_ids, served_answers, checked_answers, checks_used, created_at, expires_at,'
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
            'checked' => self::decode_checked((string)$r['checked_answers']),
            'checked_raw' => (string)$r['checked_answers'],
            // The stored row as it is, so a failed submission can put it back exactly (restore_attempt).
            'raw' => [
                'question_ids' => (string)$r['question_ids'], 'served_answers' => (string)$r['served_answers'], 'checked_answers' => (string)$r['checked_answers'],
                'checks_used' => (int)$r['checks_used'], 'created_at' => (string)$r['created_at'], 'expires_at' => (string)$r['expires_at'],
            ],
            'checks_used' => (int)$r['checks_used'],
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', time() + (int)$r['seconds_left']),
            'expired' => (int)$r['seconds_left'] <= 0,
        ];
    }

    /**
     * Closes an open attempt: deletes it when it is this player's. True only for the call that removed the row (affected rows
     * decide), so two submissions of one attempt can never both proceed.
     */
    public function close_attempt(int $qual_open_attempt_id, int $player_id): bool
    {
        return $this->run(
            'DELETE FROM ' . DB_PREFIX . 'qual_open_attempt WHERE qual_open_attempt_id = :id AND player_id = :pid',
            ['id' => $qual_open_attempt_id, 'pid' => $player_id],
            'close_attempt'
        ) === 1;
    }

    // ---------------------------------------------------------------- submitting

    /**
     * Submits the player's answers to their open attempt and records it, as the website's `submittest` does, with the rules
     * the website lacks. `$answers` is a list of `['qual_question_id' => int, 'qual_answer_ids' => list<int>]`. In order:
     *
     *   1. the attempt is the player's (-1 otherwise, also once it is closed), not expired (3), the test is still switched on (3)
     *      and the player is not a Legend (5);
     *   2. the answers cover exactly the served questions, each once, picking only that question's served options (one for
     *      `single`, one or more for `multi`), and a question whose answer a check locked in carries exactly that pick:
     *      otherwise 4 on `body.answers`, and nothing changes;
     *   3. every served question still has the options and mode it was served with (a manager's edit that replaced its options
     *      or changed its mode voids the attempt: 3, nothing spent; a text-only edit keeps the ids and grades as served);
     *   4. the open attempt is closed: its atomic DELETE picks the one caller that proceeds (-1 for any other);
     *   5. one attempt is consumed by a conditional upsert, refused (3) once the limit is reached, even when spent elsewhere
     *      after this attempt opened (the open attempt is then put back as it was, locks included); then the domain scores it (`scoreTest`), counts the per-question
     *      statistics, records the attempt with its snapshot (`recordAttempt`) and, on a pass, the kingdom's result
     *      (`recordResult`). If the record fails (0) the attempt spent is refunded, the open
     *      attempt is put back as it was, and the answer is 1;
     *   6. the qualification flag is synced (`syncMundaneQual`) only when the player's home kingdom is in the test kingdom's
     *      family.
     *
     * `Detail`: `qual_attempt_id`, `kingdom_id`, `test_type`, `passed`, `score_percent`, `correct`, `total`, `pass_percent`,
     * `qualification_updated`, `qualified_until` (`Y-m-d` or null). It never carries the key.
     *
     * @param list<array<string,mixed>> $answers
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function submit_attempt(int $player_id, int $qual_open_attempt_id, array $answers): array
    {
        return $this->with_lock($player_id, function () use ($player_id, $qual_open_attempt_id, $answers): array {
            $row = $this->load_open_attempt($qual_open_attempt_id);
            $refusal = $this->attempt_refusal($row, $player_id);
            if ($refusal !== null) {
                return $refusal;
            }
            $kingdom_id = (int)$row['kingdom_id'];
            $type = (string)$row['test_type'];
            $row['checked'] = self::prune_locks($row['checked'], $row['served'], false);
            $given = [];
            foreach ($answers as $a) {
                $qid = (int)($a['qual_question_id'] ?? 0);
                if (isset($given[$qid])) {
                    return self::invalid('body.answers', 'Answer each question once.');
                }
                $problem = $this->picked_problem($row, $qid, (array)($a['qual_answer_ids'] ?? []), 'body.answers');
                if ($problem !== null) {
                    return $problem;
                }
                $given[$qid] = array_values(array_unique(array_map('intval', (array)$a['qual_answer_ids'])));
                if (isset($row['checked'][$qid])) {
                    $pick = $given[$qid];
                    sort($pick);
                    if ($pick !== $row['checked'][$qid]) {
                        return self::invalid('body.answers', 'An answer you checked is locked in: submit the option you checked for that question.');
                    }
                }
            }
            if (count($given) !== count($row['question_ids'])) {
                return self::invalid('body.answers', 'Answer every question this attempt served.');
            }
            $qt = new QualTest();
            $key = $this->current_key($row, $qt);
            if ($key === null) {
                return self::fail(3, self::CHANGED);
            }
            $cfg = $qt->getConfig($kingdom_id, $type);
            // Close first: the atomic DELETE picks the one submission that proceeds; only the winner spends an attempt.
            if (!$this->close_attempt($qual_open_attempt_id, $player_id)) {
                return self::fail(-1, 'Attempt not found');
            }
            if (!$this->consume_attempt($player_id, $kingdom_id, $type, (int)$cfg['MaxRetakes'])) {
                $this->restore_attempt($row);
                return self::fail(3, self::RETAKES_SPENT);
            }
            // In the order served: the snapshot keeps the presentation order. Scalar for single, list for multi (scoreTest's shape).
            $submitted = [];
            foreach ($row['question_ids'] as $qid) {
                $submitted[$qid] = $row['served'][$qid]['mode'] === 'multi' ? $given[$qid] : $given[$qid][0];
            }
            $score = $qt->scoreTest($key, $submitted);
            $qt->recordQuestionStats($key, $submitted);
            $passed = $score['score_percent'] >= (int)$cfg['PassPercent'];
            $attempt_id = $this->record_attempt($qt, $player_id, $kingdom_id, $type, (int)$score['score_percent'], (int)$cfg['PassPercent'], $passed, $submitted, (string)($cfg['RulesVersion'] ?? ''));
            if ($attempt_id <= 0) {
                $this->refund_attempt($player_id, $kingdom_id, $type);
                $this->restore_attempt($row);
                return self::fail(1, 'The attempt could not be recorded.');
            }
            $synced = false;
            $until = null;
            if ($passed) {
                $expires = $qt->recordResult($player_id, $kingdom_id, $type, $score['score_percent'], (int)$cfg['ValidDays'], $cfg['ValidUntil'] ?? null, (string)($cfg['RulesVersion'] ?? ''));
                if ($expires !== null && $this->home_in_family($player_id, $kingdom_id)) {
                    $qt->syncMundaneQual($player_id, $type, $expires);
                    $synced = true;
                    $until = date('Y-m-d', strtotime((string)$expires));
                }
            }
            return self::ok([
                'qual_attempt_id' => $attempt_id,
                'kingdom_id' => $kingdom_id,
                'test_type' => $type,
                'passed' => $passed,
                'score_percent' => (int)$score['score_percent'],
                'correct' => (int)$score['correct'],
                'total' => (int)$score['total'],
                'pass_percent' => (int)$cfg['PassPercent'],
                'qualification_updated' => $synced,
                'qualified_until' => $until,
            ]);
        });
    }

    // ---------------------------------------------------------------- checking one answer

    /**
     * Checks one answer inside the player's open attempt (the website's `checkanswer`, which is an open oracle there). Only for a
     * kingdom that shows the correct answers on a missed question (3 otherwise), only for a served question and its served
     * options (4), only while the attempt is open and unchanged (-1 / 3), and once per question (3 for a second check). A check
     * IS the answer, as on the website ("Answer locked in"): the pick is stored on the attempt (a compare-and-set whose
     * affected-row count decides), submit must carry exactly that pick for the question, and starting the test again keeps the
     * lock until the player submits. A check never closes the attempt or counts toward the question statistics. `Detail`: `qual_question_id`, `correct`, `correct_answer_ids`, `checks_remaining`.
     *
     * @param list<int> $answer_ids
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function check_answer(int $player_id, int $qual_open_attempt_id, int $question_id, array $answer_ids): array
    {
        return $this->with_lock($player_id, function () use ($player_id, $qual_open_attempt_id, $question_id, $answer_ids): array {
            $row = $this->load_open_attempt($qual_open_attempt_id);
            $refusal = $this->attempt_refusal($row, $player_id);
            if ($refusal !== null) {
                return $refusal;
            }
            $row['checked'] = self::prune_locks($row['checked'], $row['served'], false);
            $qt = new QualTest();
            $cfg = $qt->getConfig((int)$row['kingdom_id'], (string)$row['test_type']);
            if (empty($cfg['ShowCorrectOnIncorrect'])) {
                return self::fail(3, 'This test does not offer answer checks.');
            }
            if (!isset($row['served'][$question_id])) {
                return self::invalid('body.qual_question_id', 'That question is not part of this attempt.');
            }
            if (isset($row['checked'][$question_id])) {
                return self::fail(3, 'You already checked this question; that answer is locked in.');
            }
            $problem = $this->picked_problem($row, $question_id, $answer_ids, 'body.qual_answer_ids');
            if ($problem !== null) {
                return $problem;
            }
            $key = $this->current_key(['question_ids' => [$question_id]] + $row, $qt);
            if ($key === null) {
                return self::fail(3, self::CHANGED);
            }
            $given = array_values(array_unique(array_map('intval', $answer_ids)));
            sort($given);
            $locks = $row['checked'];
            $locks[$question_id] = $given;
            // Compare-and-set on the stored locks: the one check that changes them proceeds (affected rows decide).
            $stored = $this->run(
                'UPDATE ' . DB_PREFIX . 'qual_open_attempt SET checks_used = checks_used + 1, checked_answers = :new'
                . ' WHERE qual_open_attempt_id = :id AND checked_answers = :old',
                ['id' => $qual_open_attempt_id, 'new' => self::encode_checked($locks), 'old' => $row['checked_raw']],
                'check_answer'
            );
            if ($stored !== 1) {
                return ['Busy' => true] + self::fail(3, 'Another check of this attempt was running.');
            }
            $score = $qt->scoreTest($key, [$question_id => $row['served'][$question_id]['mode'] === 'multi' ? $given : $given[0]]);
            $correct = $key[$question_id]['AnswerIds'];
            sort($correct);
            return self::ok([
                'qual_question_id' => $question_id,
                'correct' => (int)$score['correct'] === 1,
                'correct_answer_ids' => array_values(array_map('intval', $correct)),
                'checks_remaining' => count(array_diff($row['question_ids'], array_keys($locks))),
            ]);
        });
    }

    // ---------------------------------------------------------------- reporting a question

    /**
     * Files a player's report against a question through `QualTest::reportQuestion` (the reporter is the player, never an
     * input). Only a question the player was served (in an open attempt, or in an attempt they submitted) may be reported, as
     * the website's take and review pages are the only places a report starts; any other id, existing or not, is -1. A blank
     * `comment` with reason `other` is 4. One report per question each time it is served: a repeat since the latest serving (the
     * open attempt's start, or the latest submitted attempt that held it) answers 0 and files nothing. The domain trims the comment, folds line breaks and cuts it to 500 characters.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function report_question(int $player_id, int $question_id, string $reason, string $comment): array
    {
        if ($reason === 'other' && trim($comment) === '') {
            if ($this->served_at($player_id, $question_id) === null) {
                return self::fail(-1, 'Question not found');
            }
            return self::invalid('body.comment', 'Say what is wrong with the question.');
        }
        return $this->with_lock($player_id, function () use ($player_id, $question_id, $reason, $comment): array {
            $since = $this->served_at($player_id, $question_id);
            if ($since === null) {
                return self::fail(-1, 'Question not found');
            }
            // One report per question each time it is served (fix round M-4): a repeat files nothing and answers as a success.
            $repeat = $this->fetch_rows(
                'SELECT 1 AS seen FROM ' . DB_PREFIX . 'qual_report WHERE qual_question_id = :qid AND player_id = :pid AND created_at >= :since LIMIT 1',
                ['qid' => $question_id, 'pid' => $player_id, 'since' => $since],
                'report_repeat'
            );
            if ($repeat !== []) {
                return self::ok(null);
            }
            if (!(new QualTest())->reportQuestion($question_id, $player_id, $reason, $comment)) {
                return self::fail(1, 'The report could not be filed.');
            }
            return self::ok(null);
        });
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

    /**
     * Why the player may not act on this open attempt now, or null: unknown or someone else's (-1, the same answer, so an id is
     * no oracle; the route policy already answers 404 for another player's), expired (3), or the player or the test refused by
     * `taker_refusal`.
     *
     * @param array<string,mixed>|null $row
     * @return array{Status:int,Error:string,Detail:mixed}|null
     */
    private function attempt_refusal(?array $row, int $player_id): ?array
    {
        if ($row === null || (int)$row['player_id'] !== $player_id) {
            return self::fail(-1, 'Attempt not found');
        }
        if ($row['expired']) {
            return self::fail(3, 'This attempt has expired; start a new one.');
        }
        return $this->taker_refusal($player_id, (int)$row['kingdom_id'], (string)$row['test_type']);
    }

    /**
     * Why the options picked for one question are not acceptable, or null: the question must be served in this attempt, the
     * options must be among its served options, distinct, and exactly one for `single` (at least one for `multi`).
     *
     * @param array<string,mixed> $row
     * @param array<mixed> $picked
     * @return array{Status:int,Error:string,Detail:mixed}|null
     */
    private function picked_problem(array $row, int $question_id, array $picked, string $field): ?array
    {
        if (!isset($row['served'][$question_id])) {
            return self::invalid($field, 'Answer only the questions this attempt served.');
        }
        $served = $row['served'][$question_id];
        $ids = array_values(array_unique(array_map('intval', $picked)));
        if ($ids === [] || count($ids) !== count($picked)) {
            return self::invalid($field, 'Pick each option once, and at least one.');
        }
        if ($served['mode'] === 'single' && count($ids) !== 1) {
            return self::invalid($field, 'Pick exactly one option for a single-answer question.');
        }
        foreach ($ids as $id) {
            if (!in_array($id, $served['answer_ids'], true)) {
                return self::invalid($field, 'Pick only the options served with that question.');
            }
        }
        return null;
    }

    /**
     * The answer key of the attempt's questions (`QualTest::getCorrectAnswers` shape: qid => ['Mode', 'AnswerIds']), or null when
     * any of them no longer has exactly the options and mode it was served with, or no correct option (the attempt is void).
     *
     * @param array<string,mixed> $row
     * @return array<int,array{Mode:string,AnswerIds:list<int>}>|null
     */
    private function current_key(array $row, QualTest $qt): ?array
    {
        $list = [];
        foreach ($row['question_ids'] as $qid) {
            $list[] = (int)$qid;
        }
        if ($list === []) {
            return null;
        }
        $rows = $this->fetch_rows(
            'SELECT q.qual_question_id, q.answer_mode, a.qual_answer_id FROM ' . DB_PREFIX . 'qual_question q JOIN ' . DB_PREFIX
            . 'qual_answer a ON a.qual_question_id = q.qual_question_id WHERE q.kingdom_id = :kid AND q.test_type = :tt AND q.qual_question_id IN ('
            . implode(',', $list) . ')',
            ['kid' => (int)$row['kingdom_id'], 'tt' => (string)$row['test_type']],
            'current_key'
        );
        $now = [];
        foreach ($rows as $r) {
            $qid = (int)$r['qual_question_id'];
            $now[$qid]['mode'] = $r['answer_mode'] === 'multi' ? 'multi' : 'single';
            $now[$qid]['ids'][] = (int)$r['qual_answer_id'];
        }
        $key = $qt->getCorrectAnswers(array_map('intval', $row['question_ids']), (int)$row['kingdom_id'], (string)$row['test_type']);
        foreach ($list as $qid) {
            $served = $row['served'][$qid] ?? null;
            if ($served === null || !isset($now[$qid], $key[$qid])) {
                return null;
            }
            $was = $served['answer_ids'];
            $is = $now[$qid]['ids'];
            sort($was);
            sort($is);
            if ($was !== $is || $served['mode'] !== $now[$qid]['mode']) {
                return null;
            }
        }
        return $key;
    }

    /**
     * Consumes one attempt with ONE conditional upsert whose affected-row count decides (P3-44; `QualTest::tryConsumeRetake`
     * returns true unconditionally): 1 (a first row) or 2 (a raised count) is consumed; 0 means the count was already at the
     * limit and stayed there. With no limit (0) the count simply rises.
     */
    private function consume_attempt(int $player_id, int $kingdom_id, string $type, int $max): bool
    {
        $insert = 'INSERT INTO ' . DB_PREFIX . 'qual_retake (player_id, kingdom_id, test_type, retake_count) VALUES (:pid, :kid, :tt, 1) ON DUPLICATE KEY UPDATE ';
        $key = ['pid' => $player_id, 'kid' => $kingdom_id, 'tt' => $type];
        if ($max <= 0) {
            return $this->run($insert . 'retake_count = retake_count + 1', $key, 'consume_attempt') > 0;
        }
        return $this->run($insert . 'retake_count = IF(retake_count < :max, retake_count + 1, retake_count)', $key + ['max' => $max], 'consume_attempt') > 0;
    }

    /** True when the player's home kingdom is in the family of the test's kingdom (`ApiDataQualTests::kingdom_family`). */
    private function home_in_family(int $player_id, int $kingdom_id): bool
    {
        $home = $this->fetch_rows('SELECT kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :pid', ['pid' => $player_id], 'player_home');
        return $home !== [] && in_array((int)$home[0]['kingdom_id'], (new ApiDataQualTests())->kingdom_family($kingdom_id), true);
    }

    /**
     * When the question was last served to the player (database clock, `Y-m-d H:i:s`): the start of an open attempt that holds
     * it, or the latest attempt they submitted that held it; null when it never was.
     */
    private function served_at(int $player_id, int $question_id): ?string
    {
        $latest = null;
        foreach ($this->fetch_rows('SELECT question_ids, created_at FROM ' . DB_PREFIX . 'qual_open_attempt WHERE player_id = :pid', ['pid' => $player_id], 'served_at') as $r) {
            if (in_array($question_id, array_map('intval', (array)json_decode((string)$r['question_ids'], true)), true)) {
                $latest = max((string)$latest, (string)$r['created_at']);
            }
        }
        $done = $this->fetch_rows(
            'SELECT MAX(a.taken_at) AS taken FROM ' . DB_PREFIX . 'qual_attempt_answer aa JOIN ' . DB_PREFIX . 'qual_attempt a ON a.qual_attempt_id = aa.qual_attempt_id'
            . ' WHERE aa.qual_question_id = :qid AND a.player_id = :pid',
            ['qid' => $question_id, 'pid' => $player_id],
            'served_at'
        );
        $taken = (string)($done[0]['taken'] ?? '');
        if ($taken !== '') {
            $latest = max((string)$latest, $taken);
        }
        return $latest;
    }

    /**
     * Runs `$fn` holding the player's lock (`qual-take:<player>`), so one player's opens, checks and submissions never interleave.
     * Not granted within `lock_wait()` seconds: `Busy`.
     *
     * @param callable(): array{Status:int,Error:string,Detail:mixed} $fn
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    private function with_lock(int $player_id, callable $fn): array
    {
        $locks = new ApiNamedLock();
        $lock = ApiNamedLock::lock_name('qual-take:' . $player_id);
        if (!$locks->acquire_lock($lock, $this->lock_wait())) {
            return ['Busy' => true] + self::fail(3, 'Another request for your test is still running.');
        }
        try {
            return $fn();
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /** Seconds to wait for the player's lock (a seam: a test overrides it to 0). */
    protected function lock_wait(): int
    {
        return self::LOCK_WAIT;
    }

    /**
     * Records the completed attempt through `QualTest::recordAttempt` (its id, or 0 when it failed). A seam: a test overrides it to
     * show the refund.
     *
     * @param array<int,int|list<int>> $submitted
     */
    protected function record_attempt(QualTest $qt, int $player_id, int $kingdom_id, string $type, int $score, int $pass, bool $passed, array $submitted, string $rules): int
    {
        return (int)$qt->recordAttempt($player_id, $kingdom_id, $type, $score, $pass, $passed, $submitted, $rules);
    }

    /**
     * Puts a closed open attempt back exactly as it was (same id, served questions, locks, checks, times) after a submission
     * that closed it then failed (retake refused, record failed), so the checked-answer locks survive. Callers hold the
     * player's lock, so nothing can have taken its place.
     *
     * @param array<string,mixed> $row a `load_open_attempt` row
     */
    private function restore_attempt(array $row): void
    {
        $raw = $row['raw'];
        $this->run(
            'INSERT INTO ' . DB_PREFIX . 'qual_open_attempt (qual_open_attempt_id, player_id, kingdom_id, test_type, question_ids, served_answers, checked_answers, checks_used, created_at, expires_at)'
            . ' VALUES (:id, :pid, :kid, :tt, :qids, :served, :checked, :used, :created, :expires)',
            [
                'id' => (int)$row['qual_open_attempt_id'], 'pid' => (int)$row['player_id'], 'kid' => (int)$row['kingdom_id'], 'tt' => (string)$row['test_type'],
                'qids' => $raw['question_ids'], 'served' => $raw['served_answers'], 'checked' => $raw['checked_answers'], 'used' => $raw['checks_used'],
                'created' => $raw['created_at'], 'expires' => $raw['expires_at'],
            ],
            'restore_attempt'
        );
    }

    /**
     * The current mode and option ids of questions of this kingdom's test (qid => ['mode', 'answer_ids']); a question that no
     * longer has options, or is not this test's, is absent.
     *
     * @param list<int> $qids
     * @return array<int,array{mode:string,answer_ids:list<int>}>
     */
    private function current_options(array $qids, int $kingdom_id, string $type): array
    {
        $list = [];
        foreach ($qids as $qid) {
            $list[] = (int)$qid;
        }
        if ($list === []) {
            return [];
        }
        $out = [];
        foreach ($this->fetch_rows(
            'SELECT q.qual_question_id, q.answer_mode, a.qual_answer_id FROM ' . DB_PREFIX . 'qual_question q JOIN ' . DB_PREFIX
            . 'qual_answer a ON a.qual_question_id = q.qual_question_id WHERE q.kingdom_id = :kid AND q.test_type = :tt AND q.qual_question_id IN ('
            . implode(',', $list) . ')',
            ['kid' => $kingdom_id, 'tt' => $type],
            'current_options'
        ) as $r) {
            $qid = (int)$r['qual_question_id'];
            $out[$qid]['mode'] = $r['answer_mode'] === 'multi' ? 'multi' : 'single';
            $out[$qid]['answer_ids'][] = (int)$r['qual_answer_id'];
        }
        return $out;
    }

    /**
     * Drops the locks that can never be submitted (fix round 2, I-1): a pick that names an option the question does not have, or
     * more than one option on a single-answer question. `$options` is qid => ['mode', 'answer_ids']. A lock on a question absent
     * from `$options` is dropped when `$drop_unknown` (the options are the question's current ones, so it is gone), and kept
     * otherwise (the options are only the served questions; the lock belongs to a question this draw left out).
     *
     * @param array<int,list<int>> $locks
     * @param array<int,array{mode:string,answer_ids:list<int>}> $options
     * @return array<int,list<int>>
     */
    private static function prune_locks(array $locks, array $options, bool $drop_unknown): array
    {
        $out = [];
        foreach ($locks as $qid => $pick) {
            $o = $options[$qid] ?? null;
            if ($o === null) {
                if (!$drop_unknown) {
                    $out[$qid] = $pick;
                }
                continue;
            }
            if (array_diff($pick, $o['answer_ids']) !== [] || ($o['mode'] === 'single' && count($pick) !== 1)) {
                continue;
            }
            $out[$qid] = $pick;
        }
        return $out;
    }

    /** Gives back the attempt `consume_attempt` spent when the record then failed (conditional: never below zero). */
    private function refund_attempt(int $player_id, int $kingdom_id, string $type): void
    {
        $this->run(
            'UPDATE ' . DB_PREFIX . 'qual_retake SET retake_count = retake_count - 1 WHERE player_id = :pid AND kingdom_id = :kid AND test_type = :tt AND retake_count > 0',
            ['pid' => $player_id, 'kid' => $kingdom_id, 'tt' => $type],
            'refund_attempt'
        );
    }

    /** @return array<int,list<int>> qual_question_id => sorted answer ids, from the stored JSON ('' or junk is none) */
    private static function decode_checked(string $json): array
    {
        $out = [];
        foreach ((array)json_decode($json, true) as $qid => $ids) {
            $list = array_values(array_unique(array_map('intval', (array)$ids)));
            sort($list);
            if ((int)$qid > 0 && $list !== []) {
                $out[(int)$qid] = $list;
            }
        }
        ksort($out);
        return $out;
    }

    /** @param array<int,list<int>> $locks */
    private static function encode_checked(array $locks): string
    {
        ksort($locks);
        $out = [];
        foreach ($locks as $qid => $ids) {
            $out[(string)$qid] = array_values($ids);
        }
        return $out === [] ? '{}' : (string)json_encode($out);
    }

    /** True while the player is under the kingdom's attempt limit (no limit when it is 0). */
    private function has_attempts_left(QualTest $qt, int $player_id, int $kingdom_id, string $type, int $max): bool
    {
        return $max <= 0 || $qt->getRetakeCount($player_id, $kingdom_id, $type) < $max;
    }

    /**
     * Answer checks left on an open attempt: one per served question not yet locked in by a check, and none unless the kingdom's settings show the correct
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
        return count(array_diff($row['question_ids'], array_keys($row['checked'])));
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

    /** A 4 that names the input it is about. @return array{Status:int,Error:string,Detail:mixed} */
    private static function invalid(string $field, string $message): array
    {
        return ['Status' => 4, 'Error' => $message, 'Detail' => ['field' => $field, 'message' => $message]];
    }
}
