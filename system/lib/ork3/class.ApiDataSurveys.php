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

    private function throwOnError($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataSurveys::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
