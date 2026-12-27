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
        // CL-P3C round 2: a raised draw may not pass the live version's active questions (the same guard and lock as archiving).
        return $this->keeping_live_draw($kingdom_id, $type, [], fn (): array => $this->write_config($kingdom_id, $type, $f), (int)$f['question_count']);
    }

    /** @param array<string,mixed> $f @return array{Status:int,Error:string,Detail:mixed} */
    private function write_config(int $kingdom_id, string $type, array $f): array
    {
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
        if (!$this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'qual_question SET question_text = :qt, answer_mode = :am WHERE qual_question_id = :qid')) {
            throw new RuntimeException('ApiDataQualTests::update_question failed');
        }
        return self::ok(null);
    }

    /**
     * Clones a question inside its own kingdom through `QualTest::duplicateQuestion`, which drops the answer mode and the
     * author: a bound follow-up sets both (the mode of the source, the actor as author). The clone is active and in no
     * version, as on the website. The new id is in `Detail`. Unknown question -1; a question with fewer than two stored
     * answers cannot be cloned (3).
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function duplicate_question(int $actor, int $question_id): array
    {
        $q = $this->question_row($question_id);
        if ($q === null) {
            return self::fail(-1, 'Question not found');
        }
        $new = (new QualTest())->duplicateQuestion($question_id, (int)$q['kingdom_id']);
        if ($new <= 0) {
            return self::fail(3, 'This question cannot be duplicated: it has fewer than two answers.');
        }
        $this->stamp_question($new, (string)$q['answer_mode'], $actor);
        return self::ok($new);
    }

    /**
     * Archives or reactivates a set of questions in one call through `QualTest::setQuestionStatusBatch`. The domain checks only
     * the kingdom; every id must also be a question of THIS test type, or the call changes nothing and answers 4 on
     * `body.qual_question_ids` (one answer for a missing question and another kingdom's, so an id is no oracle). `Detail`
     * is the list of ids changed.
     *
     * @param list<int> $ids
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function set_question_statuses(int $kingdom_id, string $type, array $ids, string $status): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === [] || count($ids) > self::MAX_STATUS_IDS) {
            return self::invalid('body.qual_question_ids', 'Give between 1 and ' . self::MAX_STATUS_IDS . ' questions.');
        }
        $list = [];
        foreach ($ids as $id) {
            $list[] = (int)$id;
        }
        $found = $this->fetch_rows(
            'SELECT qual_question_id FROM ' . DB_PREFIX . 'qual_question WHERE kingdom_id = :k AND test_type = :t AND qual_question_id IN (' . implode(',', $list) . ')',
            ['k' => $kingdom_id, 't' => $type],
            'question_ids'
        );
        if (count($found) !== count($ids)) {
            return self::invalid('body.qual_question_ids', 'Every question must belong to this kingdom\'s question bank for this test.');
        }
        return $this->keeping_live_draw($kingdom_id, $type, $status === 'archived' ? $ids : [], function () use ($kingdom_id, $ids, $status): array {
            $done = (new QualTest())->setQuestionStatusBatch($kingdom_id, $ids, $status);
            if ($done === false) {
                return self::invalid('body.qual_question_ids', 'Every question must belong to this kingdom\'s question bank for this test.');
            }
            return self::ok($ids);
        });
    }

    /**
     * Imports up to 200 questions through `QualTest::saveQuestionBatch`. Each element is checked first by the same rules as a single
     * question (so the reason is exact, and a malformed element can never reach the domain, where a non-string answer text raises
     * a TypeError); an invalid element is rejected by its position and the rest are imported. `qual_set_id` is checked as for a
     * single question. `Detail` is `['imported' => int, 'rejected' => list<['index' => int, 'message' => string]>]`.
     *
     * @param list<array<string,mixed>> $questions
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function import_questions(int $actor, int $kingdom_id, string $type, array $questions, int $set_id): array
    {
        if ($questions === [] || count($questions) > self::MAX_IMPORT) {
            return self::invalid('body.questions', 'Give between 1 and ' . self::MAX_IMPORT . ' questions.');
        }
        $set = $this->target_set($set_id, $kingdom_id, $type);
        if ($set !== null) {
            return $set;
        }
        $send = [];
        $origin = [];
        $rejected = [];
        foreach (array_values($questions) as $i => $q) {
            if (!is_array($q) || !is_string($q['question_text'] ?? null) || !is_array($q['answers'] ?? null)) {
                $rejected[] = ['index' => $i, 'message' => 'The question needs text and a list of answers.'];
                continue;
            }
            $mode = (string)($q['answer_mode'] ?? 'single');
            $problem = $this->question_problem((string)$q['question_text'], $mode, array_values((array)$q['answers']));
            if ($problem !== null) {
                $rejected[] = ['index' => $i, 'message' => $problem['message']];
                continue;
            }
            $origin[] = $i;
            $send[] = [
                'QuestionText' => trim((string)$q['question_text']),
                'AnswerMode' => $mode,
                'Answers' => self::domain_answers((array)$q['answers']),
            ];
        }
        $imported = 0;
        if ($send !== []) {
            $r = (new QualTest())->saveQuestionBatch($kingdom_id, $type, $send, $actor, $set_id);
            $imported = (int)($r['imported'] ?? 0);
            foreach ((array)($r['errors'] ?? []) as $e) {
                $rejected[] = ['index' => $origin[(int)$e['index']] ?? (int)$e['index'], 'message' => 'The question could not be saved.'];
            }
        }
        usort($rejected, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);
        return self::ok(['imported' => $imported, 'rejected' => $rejected]);
    }

    /**
     * Clears the success-rate counters of one question through `QualTest::resetQuestionStats`. Unknown question -1.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function reset_question_stats(int $question_id): array
    {
        if ($this->question_row($question_id) === null) {
            return self::fail(-1, 'Question not found');
        }
        (new QualTest())->resetQuestionStats($question_id);
        return self::ok(null);
    }

    /**
     * Copies a question from the Global Question Library into the kingdom through `QualTest::copyQuestionToKingdom`.
     *
     * The website copies any question id it is given; the library only OFFERS live, active Reeve questions of kingdoms that
     * share, so those are the only ones copied here: the source must be a `reeve` question, active, of ANOTHER kingdom whose
     * Reeve settings share questions, and a member of that kingdom's PUBLISHED version. Anything else, and an unknown id, is
     * -1 with one message, so a private or draft-only question of another kingdom cannot be told from no question. The
     * destination must itself share (403, as the library listing requires), must not already hold the question (same source
     * or same text among its active questions: 3, as the listing hides them) and an own question cannot be copied (3).
     * `qual_set_id` is checked as for a new question. The copy drops the answer mode; a bound follow-up restores it.
     * The new id is in `Detail`.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function copy_from_library(int $actor, int $kingdom_id, int $source_question_id, int $set_id): array
    {
        $qt = new QualTest();
        if (empty($qt->getConfig($kingdom_id, 'reeve')['ShareQuestions'])) {
            return self::fail(5, 'This kingdom has not opted in to the Global Question Library; turn on question sharing in the test settings first.');
        }
        $src = $this->question_row($source_question_id);
        $offered = $src !== null && $src['test_type'] === 'reeve' && $src['status'] === 'active'
            && (int)$src['kingdom_id'] !== $kingdom_id
            && !empty($qt->getConfig((int)$src['kingdom_id'], 'reeve')['ShareQuestions'])
            && $this->in_published_set($source_question_id, (int)$src['kingdom_id']);
        if (!$offered) {
            if ($src !== null && (int)$src['kingdom_id'] === $kingdom_id) {
                return self::fail(3, 'That question already belongs to this kingdom.');
            }
            return self::fail(-1, 'Question not found');
        }
        $held = $this->fetch_rows(
            'SELECT qual_question_id FROM ' . DB_PREFIX . 'qual_question WHERE kingdom_id = :k AND test_type = \'reeve\' AND status = \'active\''
            . ' AND (source_question_id = :src OR question_text = :txt) LIMIT 1',
            ['k' => $kingdom_id, 'src' => $source_question_id, 'txt' => (string)$src['question_text']],
            'copy_held'
        );
        if ($held !== []) {
            return self::fail(3, 'This kingdom already has that question.');
        }
        $set = $this->target_set($set_id, $kingdom_id, 'reeve');
        if ($set !== null) {
            return $set;
        }
        $new = $qt->copyQuestionToKingdom($source_question_id, $kingdom_id, $actor, $set_id);
        if ($new <= 0) {
            return self::fail(3, 'That question could not be copied.');
        }
        $this->stamp_question($new, (string)$src['answer_mode'], $actor);
        return self::ok($new);
    }

    /** True when the question belongs to its kingdom's published (live) Reeve version. */
    private function in_published_set(int $question_id, int $kingdom_id): bool
    {
        return $this->fetch_rows(
            'SELECT sq.qual_question_id FROM ' . DB_PREFIX . 'qual_set_question sq JOIN ' . DB_PREFIX . 'qual_question_set s ON s.qual_question_set_id = sq.qual_question_set_id'
            . ' WHERE sq.qual_question_id = :qid AND s.kingdom_id = :k AND s.test_type = \'reeve\' AND s.status = \'published\' LIMIT 1',
            ['qid' => $question_id, 'k' => $kingdom_id],
            'in_published_set'
        ) !== [];
    }

    /** The copy and clone methods of the domain drop the answer mode and the author: set both on the new question. */
    private function stamp_question(int $question_id, string $mode, int $actor): void
    {
        $this->db->Clear();
        $this->db->am = $mode === 'multi' ? 'multi' : 'single';
        $this->db->cb = $actor;
        $this->db->qid = $question_id;
        if (!$this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'qual_question SET answer_mode = :am, created_by = :cb WHERE qual_question_id = :qid')) {
            throw new RuntimeException('ApiDataQualTests::stamp_question failed');
        }
    }

    /**
     * The counters of a question (`times_answered`, `times_correct`), zero when it has no counter row.
     *
     * @return array{times_answered:int,times_correct:int}
     */
    public function question_stats(int $question_id): array
    {
        $r = $this->fetch_rows(
            'SELECT times_answered, times_correct FROM ' . DB_PREFIX . 'qual_question_stat WHERE qual_question_id = :qid',
            ['qid' => $question_id],
            'question_stats'
        );
        return ['times_answered' => (int)($r[0]['times_answered'] ?? 0), 'times_correct' => (int)($r[0]['times_correct'] ?? 0)];
    }

    // ---------------------------------------------------------------- reports and retakes

    /**
     * Clears every player report on a question through `QualTest::clearReports` (the website's "clear flags" after a fix). Unknown
     * question -1. The route's policy resolves the question's own kingdom, so the confused-deputy gap of the website's `clearreports`
     * (which authorizes on a kingdom id the caller supplies) does not exist here.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function clear_reports(int $question_id): array
    {
        if ($this->question_row($question_id) === null) {
            return self::fail(-1, 'Question not found');
        }
        (new QualTest())->clearReports($question_id);
        return self::ok(null);
    }

    /**
     * Resets every player's retake counter for the kingdom's test through `QualTest::resetAllRetakes`. The caller has confirmed.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function reset_all_retakes(int $kingdom_id, string $type): array
    {
        if ($type !== 'reeve' && $type !== 'corpora') {
            return self::fail(-1, 'Not found');
        }
        (new QualTest())->resetAllRetakes($kingdom_id, $type);
        return self::ok(null);
    }

    /**
     * Resets one player's retake counter through `QualTest::resetPlayerRetakes`. The player's HOME kingdom must be in the test
     * kingdom's family (the kingdom, its parent when it is a principality, and every principality of the top kingdom, as
     * `kingdom_family` reads it); the website demands the exact kingdom. A player who is outside it, or unknown, is -1 with one message.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function reset_player_retakes(int $kingdom_id, string $type, int $player_id): array
    {
        if ($type !== 'reeve' && $type !== 'corpora') {
            return self::fail(-1, 'Not found');
        }
        $home = $this->fetch_rows('SELECT kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :pid', ['pid' => $player_id], 'player_home');
        if ($home === [] || !in_array((int)$home[0]['kingdom_id'], $this->kingdom_family($kingdom_id), true)) {
            return self::fail(-1, 'Player not found');
        }
        (new QualTest())->resetPlayerRetakes($player_id, $kingdom_id, $type);
        return self::ok(null);
    }

    /**
     * A kingdom's family: its top kingdom (itself, or its parent when it is a principality) and every principality of that top.
     * The rule a qualification test uses to decide whose home kingdom it may act on (retake resets here; W-21's qualification sync
     * calls this too, so the two cannot drift). Empty for an unknown kingdom.
     *
     * @return list<int>
     */
    public function kingdom_family(int $kingdom_id): array
    {
        $own = $this->fetch_rows('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :kid', ['kid' => $kingdom_id], 'kingdom_family');
        if ($own === []) {
            return [];
        }
        $parent = (int)$own[0]['parent_kingdom_id'];
        $top = $parent > 0 ? $parent : $kingdom_id;
        $rows = $this->fetch_rows(
            'SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :top OR parent_kingdom_id = :top2',
            ['top' => $top, 'top2' => $top],
            'kingdom_family'
        );
        return array_map(static fn (array $r): int => (int)$r['kingdom_id'], $rows);
    }

    // ---------------------------------------------------------------- versions (sets)

    /** Longest version name and rules edition; matches qual_question_set.name and rules_version. */
    public const MAX_SET_TEXT = 100;

    /**
     * Starts the next version (the draft) through `QualTest::createDraft`, which clones the live version's questions. A kingdom with
     * no live version cannot start one (3; its first questions create the first draft by themselves), and neither can one that already has
     * a draft (3: the domain returns a bare 0). A blank name is numbered by the domain ("Version 3"). `$f` holds `name` and `rules_version`
     * (both optional strings). The new id is in `Detail`.
     *
     * @param array<string,mixed> $f
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function create_draft(int $actor, int $kingdom_id, string $type, array $f): array
    {
        $qt = new QualTest();
        if ($qt->getPublishedSet($kingdom_id, $type) === null) {
            return self::fail(3, 'This test has no live version yet. Add your first question, which creates it, then start the next version.');
        }
        if ($qt->getDraftSet($kingdom_id, $type) !== null) {
            return self::fail(3, 'A draft version already exists for this test.');
        }
        $id = $qt->createDraft($kingdom_id, $type, (string)($f['name'] ?? ''), (string)($f['rules_version'] ?? ''), $actor);
        return $id > 0 ? self::ok($id) : self::fail(3, 'A draft version already exists for this test.');
    }

    /**
     * PATCH over `QualTest::updateSet` (P3-11), which writes both columns: reads the version, overlays the sent `name` and
     * `rules_version`, writes. Unknown version -1; a retired one 3. The rules edition of a PUBLISHED version cannot be blanked:
     * publishing demands it, and a PATCH must not undo that guard (4). The status never changes here (publish and discard own it).
     *
     * @param array<string,mixed> $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_set(int $set_id, array $changes): array
    {
        $qt = new QualTest();
        $set = $qt->getSetById($set_id);
        if ($set === null) {
            return self::fail(-1, 'Version not found');
        }
        if ($set['Status'] === 'retired') {
            return self::fail(3, 'Previous versions cannot be edited.');
        }
        $name = array_key_exists('name', $changes) ? trim((string)$changes['name']) : (string)$set['Name'];
        $rules = array_key_exists('rules_version', $changes) ? trim((string)$changes['rules_version']) : trim((string)$set['RulesVersion']);
        if ($name === '') {
            return self::invalid('body.name', 'A version needs a name.');
        }
        if ($rules === '' && $set['Status'] === 'published') {
            return self::invalid('body.rules_version', 'The live version needs a rules edition; it cannot be blank.');
        }
        $qt->updateSet($set_id, $name, $rules);
        return self::ok(null);
    }

    /**
     * Throws a draft away through `QualTest::discardDraft` (its questions stay in the bank). Unknown version -1; anything but a draft 3.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function discard_draft(int $set_id): array
    {
        $qt = new QualTest();
        $set = $qt->getSetById($set_id);
        if ($set === null) {
            return self::fail(-1, 'Version not found');
        }
        if ($set['Status'] !== 'draft') {
            return self::fail(3, 'Only a draft can be discarded.');
        }
        return $qt->discardDraft($set_id) ? self::ok(null) : self::fail(3, 'Only a draft can be discarded.');
    }

    /**
     * Adds a question to a version through `QualTest::addQuestionToSet` (a repeat is a no-op). The website checks only that the
     * question belongs to the version's kingdom; this also requires the same test type (a corpora question in a reeve version would be
     * drawn into the wrong test). A question of another kingdom or test, and an unknown one, is -1 with one message. A retired
     * version is 3.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function add_set_question(int $set_id, int $question_id): array
    {
        $r = $this->member_checks($set_id, $question_id);
        if ($r !== null) {
            return $r;
        }
        (new QualTest())->addQuestionToSet($set_id, $question_id);
        return self::ok(null);
    }

    /**
     * Takes a question out of a version through `QualTest::removeQuestionFromSet` (the question stays in the bank and in other versions).
     * The same checks as adding; a question that is not in the version is -1.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function remove_set_question(int $set_id, int $question_id): array
    {
        $r = $this->member_checks($set_id, $question_id);
        if ($r !== null) {
            return $r;
        }
        $set = (new QualTest())->getSetById($set_id);
        if ($set === null) {
            return self::fail(-1, 'Version not found');
        }
        // The early read only names the lock (a version's kingdom and test never change). The membership and the version's
        // status, which decide whether the live draw shrinks, are read again under it (CL-P3D; wave 3C lesson).
        return $this->under_live_lock((int)$set['KingdomId'], (string)$set['TestType'], function () use ($set_id, $question_id): array {
            $now = (new QualTest())->getSetById($set_id);
            if ($now === null) {
                return self::fail(-1, 'Version not found');
            }
            if (!in_array($question_id, $this->set_member_ids($set_id), true)) {
                return self::fail(-1, 'Question not found');
            }
            if ($now['Status'] === 'published') {
                $short = $this->live_draw_problem((int)$now['KingdomId'], (string)$now['TestType'], [$question_id], null);
                if ($short !== null) {
                    return $short;
                }
            }
            (new QualTest())->removeQuestionFromSet($set_id, $question_id);
            return self::ok(null);
        });
    }

    /**
     * Runs $write unless it would leave the live (published) version of the kingdom's test with fewer active questions than the test
     * draws (`QualTest::getConfig` QuestionCount, what `start_attempt` draws), or ($new_draw, a settings save, CL-P3C round 2) raise
     * the number drawn above the live version's active questions while a version is live: 3 (409) then, and nothing is written
     * (CL-P3C). The website allows both, and players then get no test at all. $leaving: the question ids the write takes out of the
     * draw (archived, or removed from the live version). Only shrinking the pool and raising the draw are checked, so bringing
     * questions back, lowering the draw, or re-saving a count the test already has is never refused, even when the live test is
     * already short. The check and the write run under one named lock per kingdom and test, so two managers cannot each pass the
     * check on the same count; its counts are read under the lock.
     *
     * @param list<int> $leaving
     * @param callable(): array $write
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    private function keeping_live_draw(int $kingdom_id, string $type, array $leaving, callable $write, ?int $new_draw = null): array
    {
        if ($leaving === [] && $new_draw === null) {
            return $write();
        }
        return $this->under_live_lock($kingdom_id, $type, function () use ($kingdom_id, $type, $leaving, $write, $new_draw): array {
            return $this->live_draw_problem($kingdom_id, $type, $leaving, $new_draw) ?? $write();
        });
    }

    /**
     * Runs $fn under the kingdom test's `qual-live` named lock (every write that changes the live draw: archiving, removing a
     * live member, a settings save that raises the draw, and publishing, CL-P3D), or answers `Busy` when another holds it.
     *
     * @param callable(): array $fn
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    private function under_live_lock(int $kingdom_id, string $type, callable $fn): array
    {
        $locks = new ApiNamedLock();
        $lock = ApiNamedLock::lock_name('qual-live:' . $kingdom_id . ':' . $type);
        if (!$locks->acquire_lock($lock, 5)) {
            return ['Busy' => true] + self::fail(3, 'Another change to this test is in progress.');
        }
        try {
            return $fn();
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /**
     * The 409 keeping_live_draw answers, or null when the change keeps the live test drawable. Read under the caller's
     * `qual-live` lock. Counts only the live version's active questions the draw can serve: the draw drops one with fewer
     * than two answers or no correct answer (`QualTest::getQuestionsForTest`), so such a legacy question never makes up the
     * count (CL-P3D).
     *
     * @param list<int> $leaving
     * @return array{Status:int,Error:string,Detail:mixed}|null
     */
    private function live_draw_problem(int $kingdom_id, string $type, array $leaving, ?int $new_draw): ?array
    {
        $live = array_map(
            static fn (array $r): int => (int)$r['qual_question_id'],
            $this->fetch_rows(
                'SELECT sq.qual_question_id FROM ' . DB_PREFIX . 'qual_question_set s'
                . ' JOIN ' . DB_PREFIX . 'qual_set_question sq ON sq.qual_question_set_id = s.qual_question_set_id'
                . ' JOIN ' . DB_PREFIX . 'qual_question q ON q.qual_question_id = sq.qual_question_id'
                . ' JOIN ' . DB_PREFIX . 'qual_answer a ON a.qual_question_id = q.qual_question_id'
                . " WHERE s.kingdom_id = :k AND s.test_type = :t AND s.status = 'published' AND q.status = 'active'"
                . ' GROUP BY sq.qual_question_id HAVING COUNT(*) >= 2 AND MAX(a.is_correct) = 1',
                ['k' => $kingdom_id, 't' => $type],
                'live_draw'
            )
        );
        $taken = count(array_intersect($live, $leaving));
        $current = (int)((new QualTest())->getConfig($kingdom_id, $type)['QuestionCount'] ?? 0);
        if ($taken > 0) {
            $left = count($live) - $taken;
            if ($left < $current) {
                return self::fail(3, 'The live test draws ' . $current . ' question' . ($current === 1 ? '' : 's') . ' and this would leave it '
                    . $left . ' active. Add questions to the live version, or lower the number drawn, first.');
            }
        }
        // A raised draw (CL-P3C round 2), only when a version is live: a test with none yet may be set up freely.
        if ($new_draw !== null && $new_draw > $current && $new_draw > count($live) && $this->has_live_version($kingdom_id, $type)) {
            return self::fail(3, 'The live test has ' . count($live) . ' active questions, so it cannot draw ' . $new_draw
                . '. Add questions to the live version first, or draw fewer.');
        }
        return null;
    }

    /** Whether the kingdom's test has a published (live) version. */
    private function has_live_version(int $kingdom_id, string $type): bool
    {
        return $this->fetch_rows(
            "SELECT qual_question_set_id FROM " . DB_PREFIX . "qual_question_set WHERE kingdom_id = :k AND test_type = :t AND status = 'published' LIMIT 1",
            ['k' => $kingdom_id, 't' => $type],
            'has_live_version'
        ) !== [];
    }

    /**
     * Publishes a draft through `QualTest::publishSet`, which retires the live version in the same transaction. A version that is not a
     * draft is 3, a blank rules edition 4, and the domain's own refusals (too few active questions, a question missing answers) 3 with its
     * message. Unknown version -1.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function publish_set(int $set_id): array
    {
        $qt = new QualTest();
        $set = $qt->getSetById($set_id);
        if ($set === null) {
            return self::fail(-1, 'Version not found');
        }
        // Under the kingdom test's `qual-live` lock (CL-P3D), with the version read again under it: publishing swaps the live
        // version, so an archive or removal counting the old one cannot interleave with it.
        return $this->under_live_lock((int)$set['KingdomId'], (string)$set['TestType'], function () use ($qt, $set_id): array {
            $set = $qt->getSetById($set_id);
            if ($set === null) {
                return self::fail(-1, 'Version not found');
            }
            if ($set['Status'] !== 'draft') {
                return self::fail(3, 'That is not a draft version.');
            }
            if (trim((string)$set['RulesVersion']) === '') {
                return self::invalid('rules_version', 'Set a rules edition on the version before publishing it.');
            }
            $r = $qt->publishSet($set_id);
            return !empty($r['ok']) ? self::ok(null) : self::fail(3, (string)($r['error'] ?? 'The version could not be published.'));
        });
    }

    /**
     * One version in the shape of `QualTest::getSets` (with its member counts), or null.
     *
     * @return array<string,mixed>|null
     */
    public function set_summary(int $set_id): ?array
    {
        $qt = new QualTest();
        $set = $qt->getSetById($set_id);
        if ($set === null) {
            return null;
        }
        foreach ($qt->getSets((int)$set['KingdomId'], (string)$set['TestType']) as $row) {
            if ((int)$row['SetId'] === $set_id) {
                return $row;
            }
        }
        return null;
    }

    /** The version must exist and be editable, and the question must belong to its kingdom AND test type. */
    private function member_checks(int $set_id, int $question_id): ?array
    {
        $set = (new QualTest())->getSetById($set_id);
        if ($set === null) {
            return self::fail(-1, 'Version not found');
        }
        $q = $this->question_row($question_id);
        if ($q === null || (int)$q['kingdom_id'] !== (int)$set['KingdomId'] || $q['test_type'] !== $set['TestType']) {
            return self::fail(-1, 'Question not found');
        }
        if ($set['Status'] === 'retired') {
            return self::fail(3, 'Previous versions cannot be edited.');
        }
        return null;
    }

    /** @return list<int> */
    private function set_member_ids(int $set_id): array
    {
        return array_map(
            static fn (array $r): int => (int)$r['qual_question_id'],
            $this->fetch_rows('SELECT qual_question_id FROM ' . DB_PREFIX . 'qual_set_question WHERE qual_question_set_id = :sid', ['sid' => $set_id], 'set_members')
        );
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
