<?php

declare(strict_types=1);

/**
 * The survey definition and structure write world (W-18), seeded through ApiFactsFixture and removed by cleanup():
 *
 *   kingdom $k with parks $park and $park2; a far kingdom $far with park $farPark
 *   players: $kOfficer (kingdom create on $k), $parkOfficer (park create on $park), $farOfficer (kingdom create on $far),
 *            $stranger (no authority, home $k), $admin (global admin grant, home $far)
 *
 * Surveys the routes create are found at cleanup by the fixture's scope ids and creators, never by a whole-table count.
 * Cleanup removes every child row of those surveys and every image file they wrote under DIR_SURVEY_IMAGE (P3-19).
 */
final class W18WriteFixture
{
    public readonly ApiFactsFixture $fx;
    public readonly string $tag;
    public int $k;
    public int $park;
    public int $park2;
    public int $far;
    public int $farPark;
    public int $kOfficer;
    public int $parkOfficer;
    public int $farOfficer;
    public int $stranger;
    public int $admin;
    /** @var list<int> */
    private array $players = [];
    /** @var list<int> */
    private array $seen = [];
    private bool $madeDir = false;

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = 'W18' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->k = $this->fx->insert('kingdom', ['name' => "$t K", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->k, 'name' => "$t Park", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->park2 = $this->fx->insert('park', ['kingdom_id' => $this->k, 'name' => "$t Park2", 'abbreviation' => 'W2', 'active' => 'Active']);
        $this->far = $this->fx->insert('kingdom', ['name' => "$t Far", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->far, 'name' => "$t FarPark", 'abbreviation' => 'FP', 'active' => 'Active']);
        $this->kOfficer = $this->person($this->k, $this->park, 'KOfficer');
        $this->parkOfficer = $this->person($this->k, $this->park, 'ParkOfficer');
        $this->farOfficer = $this->person($this->far, $this->farPark, 'FarOfficer');
        $this->stranger = $this->person($this->k, $this->park, 'Stranger');
        $this->admin = $this->person($this->far, $this->farPark, 'Admin');
        $this->grant($this->kOfficer, ['kingdom_id' => $this->k], 'create');
        $this->grant($this->parkOfficer, ['park_id' => $this->park], 'create');
        $this->grant($this->farOfficer, ['kingdom_id' => $this->far], 'create');
        $this->grant($this->admin, [], 'admin');
        if (!is_dir(DIR_SURVEY_IMAGE) && @mkdir(DIR_SURVEY_IMAGE, 0775, true)) {
            $this->madeDir = true;
        }
    }

    public function person(int $kingdomId, int $parkId, string $name): int
    {
        $id = $this->fx->player(['persona' => "{$this->tag} $name", 'kingdom_id' => $kingdomId, 'park_id' => $parkId, 'is_legend' => 0, 'waivered' => 0, 'has_heraldry' => 0, 'has_image' => 0]);
        $this->players[] = $id;
        return $id;
    }

    public function grant(int $who, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', $scope + ['mundane_id' => $who, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** A survey row (a draft of kingdom $k unless overridden). */
    public function survey(array $values = []): int
    {
        $id = $this->fx->insert('survey', $values + [
            'scope_type' => 'kingdom', 'scope_id' => $this->k, 'title' => "{$this->tag} survey", 'slug' => strtolower($this->tag) . bin2hex(random_bytes(4)),
            'status' => 'draft', 'data_gate_enabled' => 1, 'created_by' => $this->kOfficer, 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-02 11:00:00',
        ]);
        $this->seen[] = $id;
        return $id;
    }

    public function page(int $surveyId, int $sort = 0, array $values = []): int
    {
        return $this->fx->insert('survey_page', $values + ['survey_id' => $surveyId, 'sort_order' => $sort]);
    }

    public function question(int $surveyId, int $pageId, string $type, string $prompt, int $sort = 0, array $values = []): int
    {
        return $this->fx->insert('survey_question', $values + [
            'survey_id' => $surveyId, 'page_id' => $pageId, 'sort_order' => $sort, 'type' => $type, 'prompt' => $prompt,
            'settings' => json_encode(\SurveyTypes::defaultSettings($type)), 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ]);
    }

    public function option(int $questionId, string $label, int $sort = 0, array $values = []): int
    {
        return $this->fx->insert('survey_option', $values + ['question_id' => $questionId, 'role' => 'choice', 'label' => $label, 'sort_order' => $sort]);
    }

    /** An image row (no file; `$createdAt` now keeps the domain's orphan sweep away from it). */
    public function image(int $surveyId, ?string $createdAt = null): int
    {
        return $this->fx->insert('survey_image', ['survey_id' => $surveyId, 'ext' => 'png', 'token' => bin2hex(random_bytes(8)), 'width' => 10, 'height' => 10, 'created_by' => $this->kOfficer, 'created_at' => $createdAt ?? '2026-11-01 10:00:00']);
    }

    /** Opens a survey the way setStatus would have (a locked structure). */
    public function lock(int $surveyId, string $status = 'open'): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'survey SET status = ?, opened_at = ? WHERE survey_id = ?')->execute([$status, '2026-11-03 08:00:00', $surveyId]);
    }

    public function response(int $surveyId, array $values = []): int
    {
        return $this->fx->insert('survey_response', $values + ['survey_id' => $surveyId, 'consent' => 'anonymous', 'submitted_at' => '2026-11-10 14:30:00', 'is_test' => 0]);
    }

    /** Every survey the fixture's scopes or players own (the ones its rows and the routes made). @return list<int> */
    public function surveys(): array
    {
        $ids = $this->seen;
        $in = static fn (array $v): string => implode(',', array_map('intval', $v ?: [0]));
        $rs = $this->pdo->query('SELECT survey_id FROM ' . DB_PREFIX . 'survey WHERE created_by IN (' . $in($this->players) . ')'
            . ' OR (scope_type = \'kingdom\' AND scope_id IN (' . $in([$this->k, $this->far]) . '))'
            . ' OR (scope_type = \'park\' AND scope_id IN (' . $in([$this->park, $this->park2, $this->farPark]) . '))');
        foreach ($rs->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
    }

    public function value(string $sql, array $args = []): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }

    public function row(string $table, string $pk, int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . $table . " WHERE `$pk` = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Image files (master and phone rendition) named for an image id. @return list<string> */
    public function imageFiles(int $imageId): array
    {
        return glob(DIR_SURVEY_IMAGE . sprintf('%06d', $imageId) . '*') ?: [];
    }

    public function cleanup(): void
    {
        $p = DB_PREFIX;
        foreach ($this->surveys() as $sid) {
            foreach ($this->pdo->query("SELECT image_id FROM {$p}survey_image WHERE survey_id = $sid")->fetchAll(PDO::FETCH_COLUMN) as $iid) {
                foreach ($this->imageFiles((int) $iid) as $f) {
                    @unlink($f);
                }
            }
            $this->pdo->exec("DELETE a FROM {$p}survey_answer a JOIN {$p}survey_response r ON r.response_id = a.response_id WHERE r.survey_id = $sid");
            foreach (['survey_response', 'survey_participation', 'survey_start', 'survey_draft', 'survey_dismissal', 'survey_activity', 'survey_credit_grant', 'survey_credit'] as $t) {
                $this->pdo->exec("DELETE FROM {$p}{$t} WHERE survey_id = $sid");
            }
            $this->pdo->exec("DELETE o FROM {$p}survey_option o JOIN {$p}survey_question q ON q.question_id = o.question_id WHERE q.survey_id = $sid");
            foreach (['survey_question', 'survey_page', 'survey_image'] as $t) {
                $this->pdo->exec("DELETE FROM {$p}{$t} WHERE survey_id = $sid");
            }
            $this->pdo->exec("DELETE FROM {$p}survey WHERE survey_id = $sid");
        }
        foreach ($this->players as $id) {
            $this->pdo->exec("DELETE FROM {$p}survey_activity WHERE mundane_id = " . (int) $id);
        }
        $this->fx->cleanup();
        if ($this->madeDir) {
            @rmdir(DIR_SURVEY_IMAGE);
        }
        $this->players = $this->seen = [];
    }
}
