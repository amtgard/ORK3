<?php

/**
 * Qualification test management writes for API v2 (Phase 3 W-20; orkservice/Api/src/V2/Resources/QualTests*WriteResource.php
 * and QualQuestionsWriteResource.php). `QualTest` checks no authority at all, so the route policy (`qualtest.manage`, with
 * the kingdom of a question or version taken from its own row) is the whole authorization; every method here assumes the
 * caller already passed it and only guards what the domain does not: that a child row belongs to the kingdom AND the test
 * type of its parent, that a question is valid before the domain sees it, and that a raw domain return is mapped to the
 * one status vocabulary.
 *
 * Every write method returns the standard FLAT shape `['Status' => int, 'Error' => string, 'Detail' => mixed]`:
 * 0 success, -1 not found (404), 3 state conflict (409), 4 invalid input (422; `Detail` may be
 * `['field' => 'body.x', 'message' => '...']`), 5 refused (403), 1 internal.
 *
 * New SQL lives here: bound parameters or (int) casts only (gate 5), public methods have an underscore in their name (the
 * JSON service exposes every public method of a whitelisted class), the constructor does no I/O.
 */
class ApiDataQualTests extends Ork3
{
    public const MAX_QUESTION_TEXT = 2000;
    public const MAX_ANSWER_TEXT = 500;
    public const MAX_ANSWERS = 10;
    /** The domain's own cap on one import (`QualTest::saveQuestionBatch`). */
    public const MAX_IMPORT = 200;
    /** Most question ids one bulk status change takes. */
    public const MAX_STATUS_IDS = 200;

    public function __construct()
    {
        parent::__construct();
    }

    // ---------------------------------------------------------------- settings and managers

    /**
     * Replaces the kingdom's settings for one test through `QualTest::saveConfig`. `$f` holds `question_count`, `pass_percent`,
     * `valid_days`, `valid_until` (`Y-m-d` or null), `max_retakes`, `share_questions`, `instructions` (string or null) and
     * `show_correct_on_incorrect`. The rules edition is kept as stored (it belongs to the version; publishing writes it).
     * Sharing is a Reeve setting: true for `corpora` is 4 (the domain would silently store 0).
     *
     * @param array<string,mixed> $f
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function save_config(int $kingdom_id, string $type, array $f): array
    {
        if ($type !== 'reeve' && $type !== 'corpora') {
            return self::fail(-1, 'Not found');
        }
        if (($f['share_questions'] ?? false) === true && $type !== 'reeve') {
            return self::invalid('body.share_questions', 'Question sharing exists for the reeve test only.');
        }
        $qt = new QualTest();
        $existing = $qt->getConfig($kingdom_id, $type);
        $qt->saveConfig(
            $kingdom_id,
            $type,
            (int)$f['question_count'],
            (int)$f['pass_percent'],
            (int)$f['valid_days'],
            isset($f['valid_until']) && $f['valid_until'] !== '' ? (string)$f['valid_until'] : null,
            (int)($f['max_retakes'] ?? 0),
            ($f['share_questions'] ?? false) === true ? 1 : 0,
            isset($f['instructions']) ? (string)$f['instructions'] : null,
            (string)($existing['RulesVersion'] ?? ''),
            ($f['show_correct_on_incorrect'] ?? false) === true ? 1 : 0
        );
        return self::ok(null);
    }

    /**
     * Names a player as a manager of the kingdom's tests through `QualTest::addManager` (kingdom-wide; an existing manager is
     * a no-op). The player must exist (-1) and must not be a Legend (4: the domain refuses with a bare `false`).
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function add_manager(int $kingdom_id, int $player_id): array
    {
        $qt = new QualTest();
        if ($qt->getMundaneDisplay($player_id) === null) {
            return self::fail(-1, 'Player not found');
        }
        if (Legend::isLegend($player_id)) {
            return self::invalid('player_id', 'A Legend cannot be named as a test manager.');
        }
        if (!$qt->addManager($kingdom_id, $player_id)) {
            return self::invalid('player_id', 'That player cannot be named as a test manager.');
        }
        return self::ok(null);
    }

    /**
     * Removes a manager through `QualTest::removeManager`. A player who is not on the kingdom's list is -1: the domain's
     * DELETE succeeds either way, and a second DELETE of the same manager is a 404 like every other removed row.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function remove_manager(int $kingdom_id, int $player_id): array
    {
        if ($this->manager_row($kingdom_id, $player_id) === null) {
            return self::fail(-1, 'Manager not found');
        }
        (new QualTest())->removeManager($kingdom_id, $player_id);
        return self::ok(null);
    }

    /**
     * The manager row of a player in `QualTest::getManagers` shape, or null.
     *
     * @return array<string,mixed>|null
     */
    public function manager_row(int $kingdom_id, int $player_id): ?array
    {
        foreach ((new QualTest())->getManagers($kingdom_id) as $m) {
            if ((int)$m['MundaneId'] === $player_id) {
                return $m;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- questions

    /**
     * The row of a question as the checks need it (kingdom, test type, status, mode, text, source), read through a bound
     * query; null for an unknown question.
     *
     * @return array<string,mixed>|null
     */
    public function question_row(int $question_id): ?array
    {
        $rows = $this->fetch_rows(
            'SELECT qual_question_id, kingdom_id, test_type, question_text, answer_mode, status, source_question_id FROM '
            . DB_PREFIX . 'qual_question WHERE qual_question_id = :qid',
            ['qid' => $question_id],
            'question_row'
        );
        return $rows[0] ?? null;
    }

    /**
     * Why a question cannot be saved, or null when it can: `['field' => 'body.answers', 'message' => ...]`. $answers is a list of
     * `['answer_text' => string, 'is_correct' => bool]`. The domain returns a bare 0 for every one of these.
     *
     * @param list<array<string,mixed>> $answers
     * @return array{field:string,message:string}|null
     */
    public function question_problem(string $text, string $mode, array $answers, string $prefix = 'body'): ?array
    {
        if (trim($text) === '') {
            return ['field' => $prefix . '.question_text', 'message' => 'The question needs text.'];
        }
        $texts = [];
        $correct = 0;
        foreach ($answers as $a) {
            $t = $a['answer_text'] ?? null;
            if (!is_string($t) || trim($t) === '') {
                return ['field' => $prefix . '.answers', 'message' => 'Every answer needs text.'];
            }
            $key = mb_strtolower(trim($t));
            if (isset($texts[$key])) {
                return ['field' => $prefix . '.answers', 'message' => 'Two answers have the same text.'];
            }
            $texts[$key] = true;
            if (($a['is_correct'] ?? false) === true) {
                $correct++;
            }
        }
        if (count($texts) < 2) {
            return ['field' => $prefix . '.answers', 'message' => 'Give at least two answers.'];
        }
        if ($correct < 1) {
            return ['field' => $prefix . '.answers', 'message' => 'Mark at least one answer correct.'];
        }
        if ($mode === 'single' && $correct > 1) {
            return ['field' => $prefix . '.answers', 'message' => 'A single-answer question has exactly one correct answer; mark one, or set answer_mode to multi.'];
        }
        return null;
    }

    /**
     * Creates a question for the kingdom's test through `QualTest::saveQuestion` (id 0); `CreatedBy` is the actor. `$f` holds
     * `question_text`, `answer_mode`, `answers` and `qual_set_id` (0 for the working version). The question joins that version,
     * or the working one (the draft, else the published one, created as a draft when the kingdom has none). A version that
     * is not this kingdom's, this test's, or that is retired is refused here: the domain would quietly use the working one.
     * The new id is in `Detail`.
     *
     * @param array<string,mixed> $f
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function create_question(int $actor, int $kingdom_id, string $type, array $f): array
    {
        $mode = (string)($f['answer_mode'] ?? 'single');
        $problem = $this->question_problem((string)$f['question_text'], $mode, (array)$f['answers']);
        if ($problem !== null) {
            return self::invalid($problem['field'], $problem['message']);
        }
        $set = $this->target_set((int)($f['qual_set_id'] ?? 0), $kingdom_id, $type);
        if ($set !== null) {
            return $set;
        }
        $id = (new QualTest())->saveQuestion(0, [
            'KingdomId' => $kingdom_id,
            'TestType' => $type,
            'QuestionText' => trim((string)$f['question_text']),
            'AnswerMode' => $mode,
            'Answers' => self::domain_answers((array)$f['answers']),
            'CreatedBy' => $actor,
            'SetId' => (int)($f['qual_set_id'] ?? 0),
        ]);
        return $id > 0 ? self::ok($id) : self::invalid('body', 'The question could not be saved.');
    }

    /**
     * PATCH over `QualTest::saveQuestion` (P3-11): reads the question, overlays the sent keys (`question_text`, `answer_mode`,
     * `answers`), checks the merged question, then saves. Sending `answers` replaces the whole option list through the domain
     * (new answer rows); sending only the text or the mode updates the question row alone and keeps its answer rows, so an
     * attempt in progress keeps the ids it was served. The kingdom, test type, status and version membership never change
     * here. Unknown question: -1.
     *
     * @param array<string,mixed> $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_question(int $question_id, array $changes): array
    {
        $qt = new QualTest();
        $q = $qt->getQuestion($question_id);
        if ($q === null) {
            return self::fail(-1, 'Question not found');
        }
        $text = array_key_exists('question_text', $changes) ? (string)$changes['question_text'] : (string)$q['QuestionText'];
        $mode = array_key_exists('answer_mode', $changes) ? (string)$changes['answer_mode'] : (string)$q['AnswerMode'];
        $answersSent = array_key_exists('answers', $changes);
        $answers = $answersSent ? (array)$changes['answers'] : array_map(static fn (array $a): array => [
            'answer_text' => (string)$a['AnswerText'],
            'is_correct' => !empty($a['IsCorrect']),
        ], (array)$q['Answers']);
        $problem = $this->question_problem($text, $mode, $answers);
        if ($problem !== null) {
            return self::invalid($problem['field'], $problem['message']);
        }
        if ($answersSent) {
            $saved = $qt->saveQuestion($question_id, [
                'KingdomId' => (int)$q['KingdomId'],
                'TestType' => (string)$q['TestType'],
                'QuestionText' => trim($text),
                'AnswerMode' => $mode,
                'Answers' => self::domain_answers($answers),
            ]);
            return $saved > 0 ? self::ok(null) : self::invalid('body', 'The question could not be saved.');
        }
        $this->db->Clear();
        $this->db->qt = trim($text);
        $this->db->am = $mode;
        $this->db->qid = $question_id;
        $this->db->Execute('UPDATE ' . DB_PREFIX . 'qual_question SET question_text = :qt, answer_mode = :am WHERE qual_question_id = :qid');
        return self::ok(null);
    }

    // ---------------------------------------------------------------- versions (checks shared by the question writes)

    /**
     * Checks a version a new question is to join. 0 means "the working version" and is always fine. Any other id must be
     * a version of this kingdom and test, not retired: otherwise 4 on `body.qual_set_id` (one answer for a missing version and
     * for another kingdom's, so the id is no oracle) or 3 for a retired one.
     *
     * @return array{Status:int,Error:string,Detail:mixed}|null null when the version is acceptable
     */
    private function target_set(int $set_id, int $kingdom_id, string $type): ?array
    {
        if ($set_id <= 0) {
            return null;
        }
        $set = (new QualTest())->getSetById($set_id);
        if ($set === null || (int)$set['KingdomId'] !== $kingdom_id || $set['TestType'] !== $type) {
            return self::invalid('body.qual_set_id', 'That version does not belong to this kingdom\'s test.');
        }
        if ($set['Status'] === 'retired') {
            return self::fail(3, 'Previous versions cannot be edited.');
        }
        return null;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<array<string,mixed>> $answers
     * @return list<array{AnswerText:string,IsCorrect:int}>
     */
    private static function domain_answers(array $answers): array
    {
        return array_map(static fn (array $a): array => [
            'AnswerText' => trim((string)$a['answer_text']),
            'IsCorrect' => ($a['is_correct'] ?? false) === true ? 1 : 0,
        ], array_values($answers));
    }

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
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataQualTests::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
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
