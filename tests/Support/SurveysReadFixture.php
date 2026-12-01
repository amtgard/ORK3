<?php

declare(strict_types=1);

/**
 * Rows for the R-17 survey read tests (SurveysReadTest, SurveyResultsTest). Seeds through ApiFactsFixture::insert
 * on the test's own connection; every survey it creates is torn down with all of its child rows (pages, questions,
 * options, responses, answers, starts, drafts, activity, credit configs) before ApiFactsFixture removes the rest.
 * Personas carry a per-test tag so a leak canary can search for them. Never a real account (P2-43).
 */
final class SurveysReadFixture
{
    public readonly ApiFactsFixture $fx;
    public readonly string $tag;
    /** @var list<int> */
    private array $surveys = [];
    /** @var list<int> */
    private array $players = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = 'SV' . bin2hex(random_bytes(3));
    }

    public function kingdom(string $name, int $parentId = 0): int
    {
        return $this->fx->insert('kingdom', ['name' => "{$this->tag} $name", 'abbreviation' => 'SV', 'parent_kingdom_id' => $parentId, 'active' => 'Active']);
    }

    public function park(int $kingdomId, string $name): int
    {
        return $this->fx->insert('park', ['kingdom_id' => $kingdomId, 'name' => "{$this->tag} $name", 'abbreviation' => 'SVP', 'active' => 'Active']);
    }

    /** A player named "<tag> <name>" with canary real names and email. */
    public function player(string $name, int $kingdomId, int $parkId, array $overrides = []): int
    {
        $id = $this->fx->player($overrides + [
            'persona' => "{$this->tag} $name", 'given_name' => "{$this->tag}Given", 'surname' => "{$this->tag}Surname",
            'email' => strtolower($this->tag) . '@example.test', 'kingdom_id' => $kingdomId, 'park_id' => $parkId,
            'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '',
        ]);
        $this->players[] = $id;
        return $id;
    }

    /** An authorization row: $type kingdom | park | admin. */
    public function grant(int $playerId, string $type, int $scopeId = 0, string $role = 'create'): void
    {
        $this->fx->insert('authorization', [
            'mundane_id' => $playerId, 'park_id' => $type === 'park' ? $scopeId : 0, 'kingdom_id' => $type === 'kingdom' ? $scopeId : 0,
            'event_id' => 0, 'unit_id' => 0, 'role' => $type === 'admin' ? 'admin' : $role,
        ]);
    }

    /** A survey row (open, kingdom scope unless overridden) with a unique slug. */
    public function survey(int $createdBy, array $values = []): int
    {
        $id = $this->fx->insert('survey', $values + [
            'scope_type' => 'kingdom', 'scope_id' => 0, 'title' => "{$this->tag} survey", 'slug' => strtolower($this->tag) . bin2hex(random_bytes(4)),
            'status' => 'open', 'data_gate_enabled' => 1, 'created_by' => $createdBy,
            'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-02 11:00:00',
        ]);
        $this->surveys[] = $id;
        return $id;
    }

    public function page(int $surveyId, int $sort = 0, array $values = []): int
    {
        return $this->fx->insert('survey_page', $values + ['survey_id' => $surveyId, 'sort_order' => $sort]);
    }

    public function question(int $surveyId, int $pageId, string $type, string $prompt, array $values = []): int
    {
        return $this->fx->insert('survey_question', $values + [
            'survey_id' => $surveyId, 'page_id' => $pageId, 'type' => $type, 'prompt' => $prompt,
            'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ]);
    }

    public function option(int $questionId, string $label, int $sort = 0, array $values = []): int
    {
        return $this->fx->insert('survey_option', $values + ['question_id' => $questionId, 'label' => $label, 'sort_order' => $sort]);
    }

    /** A stored response row: identity columns only for `full` (as SurveyResponse::scrubForConsent stores them). */
    public function response(int $surveyId, string $consent, ?int $playerId, ?int $kingdomId, array $values = []): int
    {
        return $this->fx->insert('survey_response', $values + [
            'survey_id' => $surveyId, 'consent' => $consent, 'mundane_id' => $playerId, 'kingdom_id' => $kingdomId,
            'tenure_months' => $consent === 'anonymous' ? null : 40, 'submitted_at' => '2026-11-10 14:30:00',
            'duration_seconds' => $consent === 'full' ? 95 : null,
        ]);
    }

    public function answer(int $responseId, int $questionId, array $values): int
    {
        return $this->fx->insert('survey_answer', $values + ['response_id' => $responseId, 'question_id' => $questionId]);
    }

    public function activity(int $surveyId, int $playerId, string $action, string $createdAt, ?string $detail = null): int
    {
        return $this->fx->insert('survey_activity', ['survey_id' => $surveyId, 'mundane_id' => $playerId, 'action' => $action, 'detail' => $detail, 'created_at' => $createdAt]);
    }

    public function draft(int $surveyId, int $playerId, string $answersJson, int $pageIndex = 0): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'survey_draft (survey_id, mundane_id, answers_json, page_index, started_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$surveyId, $playerId, $answersJson, $pageIndex, '2026-11-20 09:00:00', '2026-11-20 09:05:00']);
    }

    public function start(int $surveyId, int $playerId): void
    {
        $this->pdo->prepare('INSERT IGNORE INTO ' . DB_PREFIX . 'survey_start (survey_id, mundane_id) VALUES (?, ?)')->execute([$surveyId, $playerId]);
    }

    public function count(string $sql, array $args = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return (int) $st->fetchColumn();
    }

    public function cleanup(): void
    {
        $p = DB_PREFIX;
        foreach ($this->surveys as $sid) {
            $this->pdo->exec("DELETE a FROM {$p}survey_answer a JOIN {$p}survey_response r ON r.response_id = a.response_id WHERE r.survey_id = {$sid}");
            foreach (['survey_response', 'survey_participation', 'survey_start', 'survey_draft', 'survey_dismissal', 'survey_activity', 'survey_credit_grant', 'survey_credit'] as $t) {
                $this->pdo->exec("DELETE FROM {$p}{$t} WHERE survey_id = {$sid}");
            }
            $this->pdo->exec("DELETE o FROM {$p}survey_option o JOIN {$p}survey_question q ON q.question_id = o.question_id WHERE q.survey_id = {$sid}");
            $this->pdo->exec("DELETE FROM {$p}survey_question WHERE survey_id = {$sid}");
            $this->pdo->exec("DELETE FROM {$p}survey_page WHERE survey_id = {$sid}");
            $this->pdo->exec("DELETE FROM {$p}survey_image WHERE survey_id = {$sid}");
        }
        foreach ($this->players as $id) {
            $this->pdo->exec("DELETE FROM {$p}survey_activity WHERE mundane_id = " . (int) $id);
        }
        $this->fx->cleanup();
        $this->surveys = [];
        $this->players = [];
    }
}
