<?php

/**
 * Survey queries for API v2 (orkservice/Api/src/V2/Resources/Surveys*Resource.php, task R-17). New SQL for the
 * Surveys family lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods
 * have an underscore in their name, the constructor does no I/O. Every method is a pure read, and none selects a
 * response's edit link (`edit_key`, `edit_answers_json`, ruling P2-25).
 *
 * Why these exist (P2-25): the respondent definition must not run SurveyResponse::definitionForRespondent, which
 * inserts the start marker, so the API composes it from these readers; and nothing read the activity log before.
 */
class ApiDataSurveys extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One page of a survey's activity log, newest first, keyset-paginated on (created_at DESC, activity_id DESC),
     * with the actor's persona. Served by idx_survey_created (survey_id, created_at); the tie-break on the primary key
     * stays inside that index's rows.
     *
     * The cursor holds only the last returned row's id (plan 1.2a, cursor rule): its created_at is re-read here,
     * from this survey only, so a cursor naming another survey's row is a miss.
     *
     * @param array{id:int}|null $after the last row of the previous page
     * @return array{items: list<array<string,mixed>>, next: array{id:int}|null}
     * @throws InvalidArgumentException when $after names no row of this survey
     */
    public function activity_page(int $survey_id, int $limit, ?array $after): array
    {
        $limit = max(1, min(200, $limit));
        $where = 'a.survey_id = :sid';
        $anchor = null;
        if ($after !== null) {
            $this->db->Clear();
            $this->db->sid = $survey_id;
            $this->db->aid = (int)($after['id'] ?? 0);
            $rs = $this->db->DataSet('SELECT created_at FROM ' . DB_PREFIX . 'survey_activity WHERE activity_id = :aid AND survey_id = :sid');
            $this->throwOnError($rs, 'activity_page');
            if (!$rs || !$rs->Next()) {
                throw new InvalidArgumentException('activity_page: unknown position');
            }
            $anchor = ['created_at' => (string)$rs->created_at, 'id' => (int)$after['id']];
            $where .= ' AND (a.created_at < :ac1 OR (a.created_at = :ac2 AND a.activity_id < :aid))';
        }

        $this->db->Clear();
        $this->db->sid = $survey_id;
        if ($anchor !== null) {
            $this->db->ac1 = $anchor['created_at'];
            $this->db->ac2 = $anchor['created_at'];
            $this->db->aid = $anchor['id'];
        }
        $rs = $this->db->DataSet(
            'SELECT a.activity_id, a.mundane_id, a.action, a.detail, a.created_at, m.persona'
            . ' FROM ' . DB_PREFIX . 'survey_activity a'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = a.mundane_id'
            . ' WHERE ' . $where
            . ' ORDER BY a.created_at DESC, a.activity_id DESC'
            . ' LIMIT ' . (int)($limit + 1)
        );
        $this->throwOnError($rs, 'activity_page');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = ['id' => (int)$rows[$limit - 1]['activity_id']];
        }
        return ['items' => $rows, 'next' => $next];
    }

    /**
     * A survey's pages in survey order (SurveyResponse::loadStructure's order). Served by idx_survey (survey_id, sort_order).
     *
     * @return list<array<string,mixed>>
     */
    public function survey_pages(int $survey_id): array
    {
        return $this->rows(
            'SELECT page_id, sort_order, title, description_md, show_if_question_id, show_if_option_id'
            . ' FROM ' . DB_PREFIX . 'survey_page WHERE survey_id = :sid ORDER BY sort_order ASC, page_id ASC',
            $survey_id,
            'survey_pages'
        );
    }

    /**
     * A survey's questions, page by page in order, `settings` as stored (JSON text). Served by idx_survey (survey_id).
     *
     * @return list<array<string,mixed>>
     */
    public function survey_questions(int $survey_id): array
    {
        return $this->rows(
            'SELECT question_id, page_id, sort_order, type, prompt, help_md, image_id, required, settings, show_if_question_id, show_if_option_id'
            . ' FROM ' . DB_PREFIX . 'survey_question WHERE survey_id = :sid ORDER BY page_id ASC, sort_order ASC, question_id ASC',
            $survey_id,
            'survey_questions'
        );
    }

    /**
     * Every option of a survey's questions, grouped by question then role and order (as loadStructure orders them).
     *
     * @return list<array<string,mixed>>
     */
    public function survey_options(int $survey_id): array
    {
        return $this->rows(
            'SELECT o.option_id, o.question_id, o.role, o.sort_order, o.label, o.value_num, o.is_other, o.is_exclusive'
            . ' FROM ' . DB_PREFIX . 'survey_option o'
            . ' JOIN ' . DB_PREFIX . 'survey_question q ON q.question_id = o.question_id'
            . ' WHERE q.survey_id = :sid ORDER BY o.question_id ASC, o.role ASC, o.sort_order ASC, o.option_id ASC',
            $survey_id,
            'survey_options'
        );
    }

    /**
     * A survey's images (at most Survey::MAX_IMAGES_PER_SURVEY), with the columns Survey::imagePayload needs.
     *
     * @return list<array<string,mixed>>
     */
    public function survey_images(int $survey_id): array
    {
        return $this->rows(
            'SELECT image_id, ext, token, width, height FROM ' . DB_PREFIX . 'survey_image WHERE survey_id = :sid ORDER BY image_id ASC',
            $survey_id,
            'survey_images'
        );
    }

    /**
     * The caller's saved draft of one survey (primary key lookup), or null. $player_id is always the Principal's actor.
     *
     * @return array{answers_json:string,page_index:int,started_at:string}|null
     */
    public function survey_draft(int $survey_id, int $player_id): ?array
    {
        $this->db->Clear();
        $this->db->sid = $survey_id;
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT answers_json, page_index, started_at FROM ' . DB_PREFIX . 'survey_draft WHERE survey_id = :sid AND mundane_id = :pid'
        );
        $this->throwOnError($rs, 'survey_draft');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return ['answers_json' => (string)$rs->answers_json, 'page_index' => (int)$rs->page_index, 'started_at' => (string)$rs->started_at];
    }

    // ==================================================================================================================
    // Write side (W-18, Phase 3): definition and structure of a survey.
    //
    // Every wrapper takes the acting player's id (the domain's actor argument, P3-10), builds a Survey domain object with
    // `setActor` (activity rows need it, CO-8) and returns the STANDARD flat shape (P3-06): Status 0 ok, -1 not found,
    // 3 state conflict (409), 4 validation (422), 5 not authorized (403), 1 anything else (500); `Error`/`Detail` carry the
    // domain's message, `Field` a body field for a 422, `Errors` the per-question problems of an opening. The domain's own
    // vocabulary is 1 = bad request and 3 = NOT authorized, so a caller must never feed these through a plain orThrow().
    // The Survey structure writers check no authority (P3-41a): the route's survey.manage policy is the whole gate.
    // ==================================================================================================================

    /** The domain's messages that mean "the survey is in the wrong state" (409) rather than "your input is wrong" (422). */
    private const CONFLICT_PREFIXES = [
        Survey::LOCKED_ERROR,
        Survey::EDIT_UNAVAILABLE,
        'Scope is fixed once a survey has opened',
        'Only a draft survey can be deleted',
        'This survey has responses and cannot be deleted',
        'This survey is already ',
        'A survey that is ',
        'This survey has been opened, so it cannot go back',
        'The closing date has passed',
        'This survey has a bonus credit set up',
        'This survey gives bonus credits',
        'A survey needs at least one page',
        'This survey already has ',
        'This survey\'s images already use ',
    ];

    /** A fresh domain object acting as $actor. A seam: the tests override it to make a domain call fail. */
    protected function survey_domain(int $actor): Survey
    {
        $survey = new Survey();
        $survey->setActor($actor);
        return $survey;
    }

    /**
     * The domain's result in the standard flat vocabulary. A 1 whose text is a known state message is a 3 (409), a "not
     * found" is -1, any other 1 is a 4 (422); the domain's 3 (denied) is a 5 (403).
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private function std(array $r): array
    {
        if (!isset($r['Status']) || is_array($r['Status'])) {
            return ['Status' => 1, 'Error' => ''];
        }
        $status = (int)$r['Status'];
        $error = (string)($r['Error'] ?? '');
        unset($r['Status'], $r['Error']);
        if ($status === 0) {
            return ['Status' => 0, 'Error' => ''] + $r;
        }
        if ($status === 3) {
            return ['Status' => 5, 'Error' => $error, 'Detail' => $error];
        }
        if ($status !== 1) {
            return ['Status' => 1, 'Error' => $error];
        }
        if (str_starts_with($error, 'Could not ')) {
            // The domain's "Could not ..." texts are database or file faults, not the caller's input: a 500, logged.
            error_log('ApiDataSurveys: the Survey domain failed: ' . substr($error, 0, 200));
            return ['Status' => 1, 'Error' => $error];
        }
        $code = 4;
        if (preg_match('/ not found\.$/', $error) === 1) {
            $code = -1;
        } else {
            foreach (self::CONFLICT_PREFIXES as $prefix) {
                if (str_starts_with($error, $prefix)) {
                    $code = 3;
                    break;
                }
            }
        }
        $out = ['Status' => $code, 'Error' => $error, 'Detail' => $error];
        if (isset($r['Errors']) && is_array($r['Errors'])) {
            $out['Errors'] = $r['Errors'];
        }
        return $out;
    }

    /** A 422 on one body field, before any domain call. @return array<string,mixed> */
    private function refuse_field(string $field, string $message): array
    {
        return ['Status' => 4, 'Error' => $message, 'Detail' => $message, 'Field' => $field];
    }

    /** The survey row (any column the domain reads), or null. @return array<string,mixed>|null */
    public function survey_row(int $survey_id): ?array
    {
        return $this->one('SELECT * FROM ' . DB_PREFIX . 'survey WHERE survey_id = :id', ['id' => $survey_id], 'survey_row');
    }

    /**
     * Survey::create. Success carries `SurveyId`.
     *
     * @return array<string,mixed>
     */
    public function create_survey(int $actor, string $scope_type, int $scope_id, string $title): array
    {
        return $this->std($this->survey_domain($actor)->create($actor, $scope_type, $scope_id, $title));
    }

    /**
     * Survey::update with only the keys sent (the domain leaves an absent key alone, so no read-merge is needed). $f uses the
     * domain's keys (`Title`, `Description`, ..., `ScopeType`/`ScopeId`). An image that is not the survey's own is a 422 on
     * the field before the call. Status and the credit category are never keys here: they have their own routes.
     *
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    public function update_survey(int $actor, int $survey_id, array $f): array
    {
        $fields = ['WelcomeImageId' => 'body.welcome_image_id', 'ThanksImageId' => 'body.thanks_image_id'];
        foreach ($fields as $key => $field) {
            if ((int)($f[$key] ?? 0) > 0 && !$this->image_in_survey((int)$f[$key], $survey_id)) {
                return $this->refuse_field($field, 'That image does not belong to this survey.');
            }
        }
        return $this->std($this->survey_domain($actor)->update($survey_id, $f));
    }

    /**
     * Survey::setStatus. The status the survey already has is a 0 with nothing written or logged (CL-P3C: a retried PUT is
     * safe); a move the transition table refuses is a 3 (409) before any write; an opening the definition check refuses is a
     * 4 with `Errors` (survey_question_id or `page_<id>` => message). The whole check and write run under the survey's named
     * lock (CL-P3D), with the row read under it, so two moves (an open racing a close, two opens) never both pass the transition
     * check on one early read; a lock not granted in time is `Busy` (503 `busy` with Retry-After BUSY_RETRY_AFTER, Phase 3 gate
     * F-3). The website's own status changes take no lock.
     *
     * @return array<string,mixed>
     */
    public function set_status(int $actor, int $survey_id, string $status): array
    {
        $locks = new ApiNamedLock();
        $name = self::status_lock_name($survey_id);
        if (!$locks->acquire_lock($name, self::RESPOND_LOCK_WAIT)) {
            return self::busy(self::STATUS_BUSY);
        }
        try {
            $row = $this->survey_row($survey_id);
            if ($row === null) {
                return ['Status' => -1, 'Error' => 'Survey not found.'];
            }
            if ((string)($row['status'] ?? '') === $status) {
                return ['Status' => 0, 'Error' => '', 'Detail' => null];
            }
            $refused = Survey::statusTransitionError($row, $status);
            if ($refused !== null) {
                return ['Status' => 3, 'Error' => $refused, 'Detail' => $refused];
            }
            return $this->std($this->survey_domain($actor)->setStatus($survey_id, $status));
        } finally {
            $locks->release_all([$name]);
        }
    }

    /** Answered while another status change of the survey holds its lock. */
    public const STATUS_BUSY = 'Another change to this survey\'s status is in progress.';

    /** Seconds a caller should wait after a `Busy` answer (a survey's status or respond lock was not granted in time). */
    public const BUSY_RETRY_AFTER = 2;

    /**
     * A lock wait that ran out: the handler answers 503 `busy` with Retry-After BUSY_RETRY_AFTER, the API's one answer to lock
     * contention (Phase 3 gate F-3). Never a 409: a 409 on an idempotency-required route is stored and replayed for its key,
     * while a 503 is never stored, so the same request retried with the same key runs again.
     *
     * @return array{Status:int,Error:string,Detail:string,Busy:bool}
     */
    private static function busy(string $text): array
    {
        return ['Status' => 1, 'Error' => $text, 'Detail' => $text, 'Busy' => true];
    }

    /** The named lock a survey's status changes run under (CL-P3D). */
    public static function status_lock_name(int $survey_id): string
    {
        return ApiNamedLock::lock_name('survey-status:' . $survey_id);
    }

    /** Survey::cloneSurvey into a new draft owned by the actor. Success carries `SurveyId`. @return array<string,mixed> */
    public function clone_survey(int $actor, int $survey_id): array
    {
        return $this->std($this->survey_domain($actor)->cloneSurvey($survey_id, $actor));
    }

    /** Survey::delete (a draft with no real responses). @return array<string,mixed> */
    public function delete_survey(int $actor, int $survey_id): array
    {
        return $this->std($this->survey_domain($actor)->delete($survey_id));
    }

    /**
     * Survey::clearResults. The count of responses to delete (dry run) or deleted. The respondent is never read: the domain
     * counts and deletes rows without returning any of them.
     *
     * @return array<string,mixed> Success carries `Count` (dry run) or `Cleared`
     */
    public function clear_results(int $actor, int $survey_id, bool $dry_run): array
    {
        return $this->std($this->survey_domain($actor)->clearResults($survey_id, $actor, $dry_run));
    }

    // -- ownership checks and row readers for the structure routes (bound queries) -----------------------------------

    public function image_in_survey(int $image_id, int $survey_id): bool
    {
        return $this->one('SELECT image_id FROM ' . DB_PREFIX . 'survey_image WHERE image_id = :id AND survey_id = :sid', ['id' => $image_id, 'sid' => $survey_id], 'image_in_survey') !== null;
    }

    /** A page row (page_id, survey_id, sort_order, title, description_md, show_if_*), or null. @return array<string,mixed>|null */
    public function page_row(int $page_id): ?array
    {
        return $this->one(
            'SELECT page_id, survey_id, sort_order, title, description_md, show_if_question_id, show_if_option_id FROM ' . DB_PREFIX . 'survey_page WHERE page_id = :id',
            ['id' => $page_id],
            'page_row'
        );
    }

    /** A question row (question_id, survey_id, page_id, sort_order, type, ...), or null. @return array<string,mixed>|null */
    public function question_row(int $question_id): ?array
    {
        return $this->one(
            'SELECT question_id, survey_id, page_id, sort_order, type, prompt, help_md, image_id, required, settings, show_if_question_id, show_if_option_id'
            . ' FROM ' . DB_PREFIX . 'survey_question WHERE question_id = :id',
            ['id' => $question_id],
            'question_row'
        );
    }

    /** An image row (image_id, survey_id, ext, token, width, height), or null. @return array<string,mixed>|null */
    public function image_row(int $image_id): ?array
    {
        return $this->one(
            'SELECT image_id, survey_id, ext, token, width, height FROM ' . DB_PREFIX . 'survey_image WHERE image_id = :id',
            ['id' => $image_id],
            'image_row'
        );
    }

    /** A survey's page ids in order. @return list<int> */
    public function page_ids(int $survey_id): array
    {
        return array_map(static fn (array $r): int => (int)$r['page_id'], $this->survey_pages($survey_id));
    }

    /** A page's question ids in order. @return list<int> */
    public function question_ids(int $page_id): array
    {
        $this->db->Clear();
        $this->db->pid = $page_id;
        $rs = $this->db->DataSet('SELECT question_id FROM ' . DB_PREFIX . 'survey_question WHERE page_id = :pid ORDER BY sort_order ASC, question_id ASC');
        $this->throwOnError($rs, 'question_ids');
        $ids = [];
        while ($rs && $rs->Next()) {
            $ids[] = (int)$rs->question_id;
        }
        return $ids;
    }

    /** True when the option is a `choice` option of the question. */
    public function choice_of_question(int $option_id, int $question_id): bool
    {
        return $this->one(
            'SELECT option_id FROM ' . DB_PREFIX . 'survey_option WHERE option_id = :oid AND question_id = :qid AND role = \'choice\'',
            ['oid' => $option_id, 'qid' => $question_id],
            'choice_of_question'
        ) !== null;
    }

    /**
     * A show-if reference (source question and its option) that must belong to the survey, as a 422 on the body field, or null
     * when it is acceptable to hand to the domain. Zeroes (both) mean "clear" and are always acceptable. The domain then
     * checks the rest (the source is a choice question that comes earlier and is not itself conditional).
     *
     * @return array<string,mixed>|null a refusal in the standard shape
     */
    private function show_if_refusal(int $survey_id, int $source_question_id, int $option_id): ?array
    {
        if ($source_question_id <= 0 && $option_id <= 0) {
            return null;
        }
        $source = $source_question_id > 0 ? $this->question_row($source_question_id) : null;
        if ($source === null || (int)$source['survey_id'] !== $survey_id) {
            return $this->refuse_field('body.show_if_question_id', 'That question does not belong to this survey.');
        }
        if (!$this->choice_of_question($option_id, $source_question_id)) {
            return $this->refuse_field('body.show_if_option_id', 'That option is not a choice of the question the condition depends on.');
        }
        return null;
    }

    /** Survey::pageAdd. Success carries `Page` (the new row). @return array<string,mixed> */
    public function add_page(int $actor, int $survey_id): array
    {
        return $this->std($this->survey_domain($actor)->pageAdd($survey_id));
    }

    /**
     * Survey::pageUpdate with the keys sent (`Title`, `DescriptionMd`, and `ShowIfQuestionId` with `ShowIfOptionId`, which the
     * caller sends together: 0 and 0 clear the condition). A condition naming a question or option of another survey is a 422 on
     * the field before the call.
     *
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    public function update_page(int $actor, int $page_id, array $f): array
    {
        $page = $this->page_row($page_id);
        if ($page === null) {
            return ['Status' => -1, 'Error' => 'Page not found.'];
        }
        if (array_key_exists('ShowIfQuestionId', $f) || array_key_exists('ShowIfOptionId', $f)) {
            $refusal = $this->show_if_refusal((int)$page['survey_id'], (int)($f['ShowIfQuestionId'] ?? 0), (int)($f['ShowIfOptionId'] ?? 0));
            if ($refusal !== null) {
                return $refusal;
            }
        }
        return $this->std($this->survey_domain($actor)->pageUpdate($page_id, $f));
    }

    /** Survey::pageDelete (its questions move to the neighbouring page; never the last page). @return array<string,mixed> */
    public function delete_page(int $actor, int $page_id): array
    {
        return $this->std($this->survey_domain($actor)->pageDelete($page_id));
    }

    /**
     * Survey::pageReorder. The domain skips an id it does not know and leaves a page it was not given where it was, which would
     * leave two pages with one position, so the list must be exactly the survey's pages, each once (422 on the field otherwise).
     *
     * @param list<int> $page_ids
     * @return array<string,mixed>
     */
    public function order_pages(int $actor, int $survey_id, array $page_ids): array
    {
        $have = $this->page_ids($survey_id);
        $want = $page_ids;
        sort($have);
        sort($want);
        if ($have !== $want) {
            return $this->refuse_field('body.survey_page_ids', 'List every page of this survey exactly once.');
        }
        return $this->std($this->survey_domain($actor)->pageReorder($survey_id, $page_ids));
    }

    /**
     * The survey's questions in the domain's own survey order (page order, then question order): id, type and the question its
     * show-if depends on.
     *
     * @return list<array{question_id:int,type:string,show_if_question_id:int}>
     */
    private function question_sequence(int $survey_id): array
    {
        $rows = $this->rows(
            'SELECT q.question_id, q.type, q.show_if_question_id FROM ' . DB_PREFIX . 'survey_question q'
            . ' JOIN ' . DB_PREFIX . 'survey_page p ON p.page_id = q.page_id WHERE q.survey_id = :sid'
            . ' ORDER BY p.sort_order ASC, p.page_id ASC, q.sort_order ASC, q.question_id ASC',
            $survey_id,
            'question_sequence'
        );
        return array_map(static fn (array $r): array => [
            'question_id' => (int)$r['question_id'], 'type' => (string)$r['type'], 'show_if_question_id' => (int)($r['show_if_question_id'] ?? 0),
        ], $rows);
    }

    /**
     * The domain's show-if rules for a QUESTION, read before a retype (Survey::questionUpdate retypes first and commits, then
     * validates the show-if, so a refusal after it would leave the type changed: P3-41h). Same rules as Survey::showIfProblem; null
     * when the condition is acceptable. The option is checked by show_if_refusal.
     */
    private function question_show_if_problem(int $survey_id, int $question_id, int $source_question_id): ?string
    {
        if ($source_question_id === $question_id) {
            return 'A question cannot depend on itself.';
        }
        $position = [];
        $source = null;
        foreach ($this->question_sequence($survey_id) as $i => $q) {
            $position[$q['question_id']] = $i;
            if ($q['question_id'] === $source_question_id) {
                $source = $q;
            }
        }
        if ($source === null) {
            return 'The question this one depends on is no longer in this survey.';
        }
        if (!in_array($source['type'], SurveyTypes::SHOW_IF_SOURCES, true)) {
            return 'Show-if conditions can only depend on a choice question.';
        }
        if (!isset($position[$question_id]) || $position[$source_question_id] >= $position[$question_id]) {
            return 'The question this one depends on must come earlier in the survey.';
        }
        if ($source['show_if_question_id'] > 0) {
            return 'The question this one depends on is itself conditional; only one level is supported.';
        }
        return null;
    }

    /**
     * Survey::questionAdd. `$after_question_id` (0 for the end of the page) must be a question of the page, because the domain
     * would otherwise append silently. Success carries `Question` (the new row).
     *
     * @return array<string,mixed>
     */
    public function add_question(int $actor, int $page_id, string $type, int $after_question_id): array
    {
        $page = $this->page_row($page_id);
        if ($page === null) {
            return ['Status' => -1, 'Error' => 'Page not found.'];
        }
        if (!SurveyTypes::isType($type)) {
            return $this->refuse_field('body.type', 'That is not a question type.');
        }
        if ($after_question_id > 0) {
            $after = $this->question_row($after_question_id);
            if ($after === null || (int)$after['page_id'] !== $page_id) {
                return $this->refuse_field('body.after_survey_question_id', 'That question is not on this page.');
            }
        }
        return $this->std($this->survey_domain($actor)->questionAdd((int)$page['survey_id'], $page_id, $type, $after_question_id > 0 ? $after_question_id : null));
    }

    /**
     * Survey::questionUpdate with the keys sent: `Type`, `Prompt`, `HelpMd`, `ImageId` (0 clears), `Required`, `Settings` (the
     * FINAL settings array for the resulting type, validator keys) and `ShowIfQuestionId` with `ShowIfOptionId` (0 and 0 clear).
     * The domain retypes first and commits before it validates the rest (P3-41h), so every field is validated here before the
     * call: a refusal leaves the question exactly as it was.
     *
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    public function update_question(int $actor, int $question_id, array $f): array
    {
        $q = $this->question_row($question_id);
        if ($q === null) {
            return ['Status' => -1, 'Error' => 'Question not found.'];
        }
        $survey_id = (int)$q['survey_id'];
        $type = (string)$q['type'];
        $retype = false;
        if (array_key_exists('Type', $f) && (string)$f['Type'] !== $type) {
            if (!SurveyTypes::isType((string)$f['Type'])) {
                return $this->refuse_field('body.type', 'That is not a question type.');
            }
            $type = (string)$f['Type'];
            $retype = true;
        }
        if (array_key_exists('Prompt', $f) && trim((string)$f['Prompt']) === '') {
            return $this->refuse_field('body.prompt', 'A question needs a prompt.');
        }
        if ((int)($f['ImageId'] ?? 0) > 0 && !$this->image_in_survey((int)$f['ImageId'], $survey_id)) {
            return $this->refuse_field('body.survey_image_id', 'That image does not belong to this survey.');
        }
        if (array_key_exists('Settings', $f)) {
            $valid = SurveyTypes::validateSettings($type, $f['Settings']);
            if (empty($valid['ok'])) {
                return $this->refuse_field('body.settings', (string)($valid['error'] ?? 'Those question settings are not valid.'));
            }
        }
        if (array_key_exists('ShowIfQuestionId', $f) || array_key_exists('ShowIfOptionId', $f)) {
            $src = (int)($f['ShowIfQuestionId'] ?? 0);
            $opt = (int)($f['ShowIfOptionId'] ?? 0);
            if ($src > 0 && ($problem = $this->question_show_if_problem($survey_id, $question_id, $src)) !== null) {
                return $this->refuse_field('body.show_if_question_id', $problem);
            }
            $refusal = $this->show_if_refusal($survey_id, $src, $opt);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        return $this->std($this->survey_domain($actor)->questionUpdate($question_id, $f));
    }

    /** Survey::questionDelete (its options go with it; conditions that pointed at it are cleared). @return array<string,mixed> */
    public function delete_question(int $actor, int $question_id): array
    {
        return $this->std($this->survey_domain($actor)->questionDelete($question_id));
    }

    /** Survey::questionDuplicate (the copy sits right after the original). Success carries `Question`. @return array<string,mixed> */
    public function duplicate_question(int $actor, int $question_id): array
    {
        return $this->std($this->survey_domain($actor)->questionDuplicate($question_id));
    }

    /**
     * Survey::questionReorder. Like pages, the list must be exactly the page's questions, each once.
     *
     * @param list<int> $question_ids
     * @return array<string,mixed>
     */
    public function order_questions(int $actor, int $page_id, array $question_ids): array
    {
        $have = $this->question_ids($page_id);
        $want = $question_ids;
        sort($have);
        sort($want);
        if ($have !== $want) {
            return $this->refuse_field('body.survey_question_ids', 'List every question of this page exactly once.');
        }
        return $this->std($this->survey_domain($actor)->questionReorder($page_id, $question_ids));
    }

    /**
     * Survey::questionMove. The target page must belong to the question's own survey (422 on `body.survey_page_id`, P3-41e: the
     * domain checks it too, but the field name is the caller's). `$index` is the 0-based slot on the target page; a number past
     * the end puts the question last.
     *
     * @return array<string,mixed>
     */
    public function move_question(int $actor, int $question_id, int $page_id, int $index): array
    {
        $q = $this->question_row($question_id);
        if ($q === null) {
            return ['Status' => -1, 'Error' => 'Question not found.'];
        }
        $page = $this->page_row($page_id);
        if ($page === null || (int)$page['survey_id'] !== (int)$q['survey_id']) {
            return $this->refuse_field('body.survey_page_id', 'That page does not belong to this survey.');
        }
        return $this->std($this->survey_domain($actor)->questionMove($question_id, $page_id, max(0, $index)));
    }

    /**
     * Survey::optionSet: replaces every option of one role on a question with the list, in that order. `option_id` keeps an
     * existing option (so answers stay attached), an entry without one is new, and an option left out is deleted (with any
     * condition waiting on it). The domain silently skips an entry with an empty label and a stale id, so both are refused here
     * (422 on `body.options[<i>].<field>`). Relabelling is allowed on an opened survey; adding, removing, reordering and the
     * `is_other`/`is_exclusive`/`value_num` flags are not (409).
     *
     * @param list<array<string,mixed>> $options entries with `label` and optionally `option_id`, `value_num`, `is_other`, `is_exclusive`
     * @return array<string,mixed>
     */
    public function set_options(int $actor, int $question_id, string $role, array $options): array
    {
        $q = $this->question_row($question_id);
        if ($q === null) {
            return ['Status' => -1, 'Error' => 'Question not found.'];
        }
        if (!in_array($role, SurveyTypes::OPTION_ROLES[(string)$q['type']] ?? [], true)) {
            return $this->refuse_field('path.option_role', 'A ' . (string)$q['type'] . ' question has no ' . $role . ' options.');
        }
        $own = [];
        $this->db->Clear();
        $this->db->qid = $question_id;
        $this->db->role = $role;
        $rs = $this->db->DataSet('SELECT option_id FROM ' . DB_PREFIX . 'survey_option WHERE question_id = :qid AND role = :role');
        $this->throwOnError($rs, 'set_options');
        while ($rs && $rs->Next()) {
            $own[(int)$rs->option_id] = true;
        }
        $seen = [];
        foreach (array_values($options) as $i => $o) {
            if (trim((string)($o['label'] ?? '')) === '') {
                return $this->refuse_field("body.options[$i].label", 'An option needs a label.');
            }
            $id = (int)($o['option_id'] ?? 0);
            if ($id > 0 && (!isset($own[$id]) || isset($seen[$id]))) {
                return $this->refuse_field("body.options[$i].option_id", isset($seen[$id]) ? 'That option is listed twice.' : 'That option does not belong to this question.');
            }
            $seen[$id] = true;
        }
        return $this->std($this->survey_domain($actor)->optionSet($question_id, $role, array_values($options)));
    }

    /**
     * Survey::imageAdd from the path of a file PHP received as an upload (the route has already sniffed, size-capped and
     * decoded it with UploadReader::validateOnly; the domain re-encodes through GD, which drops EXIF, and writes the files).
     * The client's file name is never passed. Success carries `ImageId`.
     *
     * @return array<string,mixed>
     */
    public function add_image(int $actor, int $survey_id, string $tmp_path): array
    {
        return $this->std($this->survey_domain($actor)->imageAdd($survey_id, $actor, $tmp_path, ''));
    }

    /** Survey::imageDelete (the file, its phone rendition and every reference to the image). @return array<string,mixed> */
    public function delete_image(int $actor, int $image_id): array
    {
        return $this->std($this->survey_domain($actor)->imageDelete($image_id));
    }

    // ==================================================================================================================
    // Respondent side (W-19.1, Phase 3): start, draft, submit and the respondent's own response.
    //
    // $actor is always the Principal's actor (P3-10): no request value names the respondent. SurveyResponse decides
    // eligibility, consent and anonymity (scrubForConsent is the only gate on identity storage); these wrappers only
    // order the calls and translate SurveyResponse's vocabulary (1 = bad request, with a `Reason` for an ineligible
    // caller; 3 = not authorized) into the standard flat one (P3-06). Nothing here selects the edit-link columns: the
    // respondent's own answers are read through SurveyResponse::editableResponse, keyed by the actor's HMAC edit key.
    // ==================================================================================================================

    /** Eligibility reasons that describe the survey's state (409); every other reason means "not for you" (403). */
    public const RESPOND_STATE_REASONS = ['closed', 'not_open_yet', 'completed'];

    /** SurveyResponse texts (without a `Reason`) by standard status: the classification `respond_code` applies. */
    public const RESPOND_TEXTS = [
        'This survey is closed.' => 3,
        'This survey is not open yet.' => 3,
        'You have already completed this survey.' => 3,
        'This survey is not open to retired accounts.' => 5,
        'This survey is open to players who attended the event.' => 5,
        'This survey is open to players who have attended recently.' => 5,
        'This survey is open to players who have been playing longer.' => 5,
        'This survey is not available to you.' => 5,
        'You may not submit a test response to this survey.' => 5,
        'You do not have permission to preview this survey.' => 5,
        'Survey not found.' => -1,
        'Bad request.' => 4,
        'Answers are too large to save.' => 4,
        'Some answers need attention.' => 4,
        'Answers could not be saved.' => 1,
        'Your response could not be saved.' => 1,
        'Your answers could not be saved.' => 1,
    ];

    /** The edit path's refusal when the actor has no response they may still change (409). */
    public const NOT_EDITABLE = 'You have no response to this survey that can still be changed.';

    /** How long a respondent write waits for the same respondent's other write on the same survey (seconds). */
    private const RESPOND_LOCK_WAIT = 5;

    /** The named lock one respondent's submit and edit of one survey run under; not granted in time is `Busy` (503). */
    public static function respond_lock_name(int $survey_id, int $actor): string
    {
        return ApiNamedLock::lock_name('survey-respond:' . $survey_id . ':' . $actor);
    }

    /** A fresh respondent domain object. A seam: tests override it to make a domain call fail. */
    protected function response_domain(): SurveyResponse
    {
        return new SurveyResponse();
    }

    /**
     * The standard status for a SurveyResponse refusal: a `Reason` (an ineligible caller) decides first, then the text.
     * An unknown text is a 500, logged: every text the domain writes is classified (the drift test pins the table).
     */
    public static function respond_code(string $error, ?string $reason): int
    {
        if ($reason !== null && $reason !== '') {
            return in_array($reason, self::RESPOND_STATE_REASONS, true) ? 3 : 5;
        }
        return self::RESPOND_TEXTS[$error] ?? 1;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function respond_std(array $r): array
    {
        if (!isset($r['Status']) || is_array($r['Status'])) {
            return ['Status' => 1, 'Error' => ''];
        }
        $status = (int)$r['Status'];
        $error = (string)($r['Error'] ?? '');
        if ($status === 0) {
            unset($r['Status'], $r['Error']);
            return ['Status' => 0, 'Error' => ''] + $r;
        }
        if ($status === 3) {
            return ['Status' => 5, 'Error' => $error, 'Detail' => $error];
        }
        $code = $status === 1 ? self::respond_code($error, isset($r['Reason']) ? (string)$r['Reason'] : null) : 1;
        if ($code === 1) {
            error_log('ApiDataSurveys: the SurveyResponse domain failed: ' . substr($error, 0, 200));
            return ['Status' => 1, 'Error' => $error];
        }
        $out = ['Status' => $code, 'Error' => $error, 'Detail' => $error];
        if ($code === 4 && isset($r['Errors']) && is_array($r['Errors'])) {
            $out['Errors'] = $r['Errors'];
        }
        if ($error === 'Answers are too large to save.') {
            $out['Field'] = 'body.answers_json';
        }
        return $out;
    }

    /** An ineligible caller's refusal, in the standard vocabulary. @return array<string,mixed> */
    private function ineligible(string $reason): array
    {
        $text = [
            'closed' => 'This survey is closed.',
            'not_open_yet' => 'This survey is not open yet.',
            'completed' => 'You have already completed this survey.',
        ][$reason] ?? 'This survey is not available to you.';
        return ['Status' => self::respond_code($text, $reason), 'Error' => $text, 'Detail' => $text, 'Reason' => $reason];
    }

    /**
     * The survey row a respondent route acts on, or null: unknown, or a draft the actor does not manage (a draft is 404 to
     * everyone else on every respondent route, as the Phase 2 respondent reads answer).
     *
     * @return array<string,mixed>|null
     */
    private function respondent_row(int $actor, int $survey_id): ?array
    {
        $row = $this->survey_row($survey_id);
        if ($row === null || ((string)$row['status'] === 'draft' && !(new Survey())->canManage($actor, $row))) {
            return null;
        }
        return $row;
    }

    /**
     * Answers keyed by this survey's question ids only: a key that is not a positive integer, or names no question of this
     * survey, is a 422 on `body.answers_json` (the domain would ignore it, or keep it in a draft).
     *
     * @param array<int|string,mixed> $answers
     * @return array<string,mixed>|null a refusal, or null when every key is the survey's
     */
    private function foreign_answer(int $survey_id, array $answers): ?array
    {
        if ($answers === []) {
            return null;
        }
        $own = [];
        foreach ($this->survey_questions($survey_id) as $q) {
            $own[(int)$q['question_id']] = true;
        }
        foreach (array_keys($answers) as $key) {
            if (!ctype_digit((string)$key) || (int)$key < 1 || !isset($own[(int)$key])) {
                return $this->refuse_field('body.answers_json', 'Answer keys must be this survey\'s question ids; ' . substr((string)$key, 0, 20) . ' is not one.');
            }
        }
        return null;
    }

    /** INSERT IGNORE of the start marker (survey, player): the completion-rate denominator, no timestamp (P3-42a). */
    public function record_start(int $survey_id, int $player_id): void
    {
        $this->db->Clear();
        $this->db->sid = $survey_id;
        $this->db->pid = $player_id;
        if (!$this->db->ExecuteChecked('INSERT IGNORE INTO ' . DB_PREFIX . 'survey_start (survey_id, mundane_id) VALUES (:sid, :pid)')) {
            throw new \RuntimeException('ApiDataSurveys::record_start failed');
        }
    }

    /**
     * Records that the actor opened the survey to answer it (what SurveyResponse::definitionForRespondent does on the
     * website): SurveyResponse::eligibility, then the start marker. Success carries `Eligibility` (eligible, reason, editing).
     *
     * @return array<string,mixed>
     */
    public function start_response(int $actor, int $survey_id): array
    {
        $row = $this->respondent_row($actor, $survey_id);
        if ($row === null) {
            return ['Status' => -1, 'Error' => 'Survey not found.'];
        }
        $e = $this->response_domain()->eligibility($row, $actor);
        if (empty($e['eligible'])) {
            return $this->ineligible((string)$e['reason']);
        }
        $this->record_start($survey_id, $actor);
        return ['Status' => 0, 'Error' => '', 'Eligibility' => ['eligible' => true, 'reason' => (string)$e['reason'], 'editing' => !empty($e['editing'])]];
    }

    /**
     * SurveyResponse::draftSave, then the stored draft read back. A survey without resume is a no-op success
     * (`Saved` false), and so is a first attempt's autosave after the actor already submitted (`$editing` false while they
     * are editing): the domain's rules. Success carries `Saved` and `Draft` (or null).
     *
     * @param array<int|string,mixed> $answers
     * @return array<string,mixed>
     */
    public function save_draft(int $actor, int $survey_id, array $answers, int $page_index, bool $editing): array
    {
        if ($this->respondent_row($actor, $survey_id) === null) {
            return ['Status' => -1, 'Error' => 'Survey not found.'];
        }
        $refused = $this->foreign_answer($survey_id, $answers);
        if ($refused !== null) {
            return $refused;
        }
        $r = $this->respond_std($this->response_domain()->draftSave($survey_id, $actor, $answers, $page_index, $editing));
        if ($r['Status'] !== 0) {
            return $r;
        }
        return ['Status' => 0, 'Error' => '', 'Saved' => !empty($r['Saved']), 'Draft' => $this->survey_draft($survey_id, $actor)];
    }

    /**
     * A FIRST submission (POST …/responses): SurveyResponse::submit with the actor as the respondent and `is_test` false.
     * A caller who already answered is a 409, even where the survey allows editing (that is `edit_response`): the
     * domain would turn this call into an edit. The eligibility check and the submit run under a named lock per
     * (survey, respondent), so two API submissions of one respondent cannot interleave; the domain's unique
     * participation insert is the final duplicate guard (409). Success carries `Consent` (as stored), `ThanksHtml`,
     * `Credit`, `Edited`, `Editable`; never the response id.
     *
     * @param array<int|string,mixed> $answers
     * @return array<string,mixed>
     */
    public function submit_response(int $actor, int $survey_id, array $answers, string $consent, int $duration, bool $credit_notice): array
    {
        return $this->respond_locked($actor, $survey_id, $answers, false, function (array $row, array $e) use ($actor, $survey_id, $answers, $consent, $duration, $credit_notice): array {
            if (!empty($e['editing'])) {
                return $this->ineligible('completed');
            }
            return $this->respond_std($this->response_domain()->submit($survey_id, $actor, $answers, $consent, $duration, false, $credit_notice));
        });
    }

    /**
     * Replaces the actor's own sent answers (PUT …/responses/mine): SurveyResponse::submit on its edit path (submitEdit),
     * which keeps the consent, identity columns and submission time first stored and grants no credit. Only while the
     * actor may still change the response (allow_edit on, survey open by status and date, an edit link on their
     * response); otherwise 409. The call goes through `edit_domain()`, an edit-only SurveyResponse: should the response
     * stop being editable between the check and the call (a close, editing switched off, or the survey's responses
     * cleared), the domain refuses (409) instead of recording a first response (W-19 fix round 1, M-2). The consent and
     * duration passed are never stored on the edit path.
     *
     * @param array<int|string,mixed> $answers
     * @return array<string,mixed>
     */
    public function edit_response(int $actor, int $survey_id, array $answers): array
    {
        return $this->respond_locked($actor, $survey_id, $answers, true, function (array $row, array $e) use ($actor, $survey_id, $answers): array {
            if (empty($e['editing'])) {
                if (in_array((string)$e['reason'], ['closed', 'not_open_yet'], true)) {
                    return $this->ineligible((string)$e['reason']);
                }
                return ['Status' => 3, 'Error' => self::NOT_EDITABLE, 'Detail' => self::NOT_EDITABLE];
            }
            $r = $this->respond_std($this->edit_domain()->submit($survey_id, $actor, $answers, 'anonymous', 0, false, false));
            if ($r['Status'] === 3 && ($r['Error'] ?? '') === 'You have already completed this survey.') {
                return ['Status' => 3, 'Error' => self::NOT_EDITABLE, 'Detail' => self::NOT_EDITABLE];
            }
            return $r;
        });
    }

    /**
     * An edit-only SurveyResponse (M-2): its eligibility reports the caller ineligible (`completed`) unless they may change
     * an existing response, so SurveyResponse::submit can only take its edit path (submitEdit, which re-checks the edit
     * link under a row lock) and never records a first response. A seam: tests override it.
     */
    protected function edit_domain(): SurveyResponse
    {
        return new class () extends SurveyResponse {
            public function eligibility(array $surveyRow, int $uid, ?bool $participated = null): array
            {
                $e = parent::eligibility($surveyRow, $uid, $participated);
                return !empty($e['eligible']) && !empty($e['editing']) ? $e : ['eligible' => false, 'reason' => 'completed'];
            }
        };
    }

    /**
     * The shared order of a submission: the row (404 for a hidden draft), the answer keys, the named lock, eligibility,
     * then $call. An ineligible caller is refused here, except on the edit path where every refusal is "not editable".
     *
     * @param array<int|string,mixed> $answers
     * @param callable(array<string,mixed>, array<string,mixed>): array<string,mixed> $call
     * @return array<string,mixed>
     */
    private function respond_locked(int $actor, int $survey_id, array $answers, bool $edit, callable $call): array
    {
        if ($this->respondent_row($actor, $survey_id) === null) {
            return ['Status' => -1, 'Error' => 'Survey not found.'];
        }
        $refused = $this->foreign_answer($survey_id, $answers);
        if ($refused !== null) {
            return $refused;
        }
        $locks = new ApiNamedLock();
        $name = self::respond_lock_name($survey_id, $actor);
        if (!$locks->acquire_lock($name, self::RESPOND_LOCK_WAIT)) {
            return self::busy('Another submission of yours to this survey is in progress.');
        }
        try {
            $row = $this->survey_row($survey_id); // re-read under the lock
            if ($row === null) {
                return ['Status' => -1, 'Error' => 'Survey not found.'];
            }
            $e = $this->response_domain()->eligibility($row, $actor);
            if (!$edit && empty($e['eligible'])) {
                return $this->ineligible((string)$e['reason']);
            }
            return $call($row, $e);
        } finally {
            $locks->release_all([$name]);
        }
    }

    /**
     * The actor's own sent answers while they may still change them (SurveyResponse::editableResponse, looked up by the
     * actor's edit key, never by a client value), or -1. Its sweep of a closed survey's edit links is accepted (P2-25).
     * Success carries `Consent` and `Answers` (question id => the value as submitted).
     *
     * @return array<string,mixed>
     */
    public function my_response(int $actor, int $survey_id): array
    {
        $row = $this->respondent_row($actor, $survey_id);
        $mine = $row !== null ? $this->response_domain()->editableResponse($row, $actor) : null;
        if ($mine === null) {
            return ['Status' => -1, 'Error' => 'No response you can change.'];
        }
        return ['Status' => 0, 'Error' => '', 'Consent' => (string)$mine['consent'], 'Answers' => (array)$mine['answers']];
    }

    // ==================================================================================================================
    // Credit side (W-19.2, Phase 3): one org's bonus-credit switch on a survey, and reconciliations.
    //
    // SurveyCredit is the authority (P3-10, catalog section 16 "domain"): it checks that the survey reaches the grantor and
    // that the actor holds create over it (Survey::canCreate, which the admin-write mask covers), writes the switch with the
    // actor as `enabled_by`/`disabled_by`, logs the activity row with `setActor` itself, makes the survey's own category in
    // the owning kingdom (never a client value), and posts every grant through BonusCredit::grantFromSource, whose category
    // rules (archived, adoption, outside credits, one credit per player) decide each grant. Only `reconcileAs` is called,
    // never the unbounded `reconcile()` (P3-42d).
    // ==================================================================================================================

    /** SurveyCredit refusal texts by standard status; any other text (BonusCredit's category set-up, "Could not ...") is a 500. */
    public const CREDIT_TEXTS = [
        'Survey not found.' => -1,
        'Credits are not on for this organization.' => -1,
        'That organization cannot give credits for this survey.' => 4,
        'Turn on the data gate (Privacy) so respondents can choose Any ORK Data; credits are only given to them.' => 3,
        'Credits cannot be turned on for an archived survey.' => 3,
        'Credits can be turned on once this survey is open.' => 3,
        'Your Kingdom has not turned on this survey\'s credit yet. A Kingdom officer can, from the Kingdom\'s survey list; then your park can too.' => 3,
        'Credits are already on for this organization.' => 3,
        'This survey\'s park is not active, so its credit has no Kingdom to belong to.' => 3,
    ];

    /** A fresh credit domain object. A seam: tests override it to make a domain call fail. */
    protected function credit_domain(): SurveyCredit
    {
        return new SurveyCredit();
    }

    /** The standard status for a SurveyCredit refusal (1 = bad request, 3 = not authorized in the domain's vocabulary). */
    public static function credit_code(int $status, string $error): int
    {
        if ($status === 3) {
            return 5;
        }
        return $status === 1 ? (self::CREDIT_TEXTS[$error] ?? 1) : 1;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private function credit_std(array $r, string $grantor_field): array
    {
        if (!isset($r['Status']) || is_array($r['Status'])) {
            return ['Status' => 1, 'Error' => ''];
        }
        $status = (int)$r['Status'];
        $error = (string)($r['Error'] ?? '');
        if ($status === 0) {
            unset($r['Status'], $r['Error']);
            return ['Status' => 0, 'Error' => ''] + $r;
        }
        $code = self::credit_code($status, $error);
        if ($code === 1) {
            error_log('ApiDataSurveys: the SurveyCredit domain failed: ' . substr($error, 0, 200));
            return ['Status' => 1, 'Error' => $error];
        }
        $out = ['Status' => $code, 'Error' => $error, 'Detail' => $error];
        if ($code === 4) {
            $out['Field'] = $grantor_field;
        }
        return $out;
    }

    /**
     * The switch writes' gate before the domain (the credit panel's rule, SurveyCredit::mayView): a caller who does not
     * manage the survey acts only on an open or closed one, so a draft or archived survey is 403 to them, never a state
     * message that would describe it.
     *
     * @param array<string,mixed> $row
     */
    private function credit_visible(int $actor, array $row): bool
    {
        return in_array((string)$row['status'], ['open', 'closed'], true) || (new Survey())->canManage($actor, $row);
    }

    /**
     * SurveyCredit::enable for one grantor: the switch on (made, or a switched-off one cleared), the survey's category made
     * on first use, then a bounded backfill of owed credits. Success carries `CreditId`, `Already`, `Granted`, `Skipped`,
     * `Pending`, `Remaining` (counts for the switches the caller's panel shows) and `CategoryId`.
     *
     * @return array<string,mixed>
     */
    public function enable_credit(int $actor, int $survey_id, string $grantor_type, int $grantor_id): array
    {
        $row = $this->survey_row($survey_id);
        if ($row === null) {
            return ['Status' => -1, 'Error' => 'Survey not found.'];
        }
        if (!$this->credit_visible($actor, $row)) {
            return ['Status' => 5, 'Error' => 'You cannot manage bonus credits for this survey.'];
        }
        $r = $this->credit_std($this->credit_domain()->enable($actor, $survey_id, ['type' => $grantor_type, 'id' => $grantor_id]), 'body.grantor_id');
        if ($r['Status'] === 0) {
            $r['CategoryId'] = (int)($this->survey_row($survey_id)['bonus_category_id'] ?? 0);
        }
        return $r;
    }

    /**
     * SurveyCredit::disable for one grantor: later responses earn nothing from it; credits already given stay. A switch
     * already off is a success; one that was never on is -1.
     *
     * @return array<string,mixed>
     */
    public function disable_credit(int $actor, int $survey_id, string $grantor_type, int $grantor_id): array
    {
        $row = $this->survey_row($survey_id);
        if ($row === null) {
            return ['Status' => -1, 'Error' => 'Survey not found.'];
        }
        if (!$this->credit_visible($actor, $row)) {
            return ['Status' => 5, 'Error' => 'You cannot manage bonus credits for this survey.'];
        }
        return $this->credit_std($this->credit_domain()->disable($actor, $survey_id, ['type' => $grantor_type, 'id' => $grantor_id]), 'query.grantor_id');
    }

    /**
     * SurveyCredit::reconcileAs: posts what is owed (bounded; the rest is `Remaining`) for a manager, or for an officer acting
     * for $grantor (['type' => ..., 'id' => ...]) while the survey is open or closed. Success carries `Granted`, `Skipped`,
     * `Pending`, `Remaining`.
     *
     * @param array{type:string,id:int}|null $grantor
     * @return array<string,mixed>
     */
    public function reconcile_credit(int $actor, int $survey_id, ?array $grantor): array
    {
        return $this->credit_std($this->credit_domain()->reconcileAs($actor, $survey_id, $grantor), 'body.grantor_id');
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $sql, int $survey_id, string $method): array
    {
        $this->db->Clear();
        $this->db->sid = $survey_id;
        $rs = $this->db->DataSet($sql);
        $this->throwOnError($rs, $method);
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /**
     * One row of a bound query, or null.
     *
     * @param array<string,int|string> $params
     * @return array<string,mixed>|null
     */
    private function one(string $sql, array $params, string $method): ?array
    {
        $this->db->Clear();
        foreach ($params as $name => $value) {
            $this->db->$name = $value;
        }
        $rs = $this->db->DataSet($sql);
        $this->throwOnError($rs, $method);
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return $rs->CurrentFieldSet();
    }

    private function throwOnError($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataSurveys::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
