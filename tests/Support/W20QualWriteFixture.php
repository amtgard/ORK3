<?php

declare(strict_types=1);

/**
 * The qualification-test management write world (W-20), seeded through ApiFactsFixture and removed by cleanup():
 *
 *   kingdom $k (with park $park) and a second, unrelated kingdom $k2 (with park $park2)
 *   players: $mgr (named manager of $k), $editor (kingdom edit authority of $k), $stranger (no authority anywhere),
 *            $farMgr (named manager of $k2 only), $target (a plain player of $k), $legend (a Legend), $outsider (home kingdom $k2)
 *   $k reeve: settings row, live (published) version $live holding $q1 and $q2, draft version $draft holding $q1; questions $q1
 *            (single, 3 answers) and $q2 (multi, 3 answers); a corpora question $qc
 *   $k2 reeve: shares questions; live version $k2live holding $k2q1; question $k2q1 (single) and a draft-only $k2q2
 *
 * Rows the routes create are removed by cleanup() by the two kingdom ids, never by a whole-table count.
 */
final class W20QualWriteFixture
{
    public string $tag;
    public int $k;
    public int $k2;
    public int $park;
    public int $park2;
    public int $mgr;
    public int $editor;
    public int $stranger;
    public int $farMgr;
    public int $target;
    public int $legend;
    public int $outsider;
    public int $q1;
    public int $q2;
    public int $qc;
    public int $live;
    public int $draft;
    public int $k2q1;
    public int $k2q2;
    public int $k2live;
    public int $k2draft;

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo)
    {
        $this->tag = 'W20' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->k = $fx->insert('kingdom', ['name' => "{$t}K", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->k2 = $fx->insert('kingdom', ['name' => "{$t}K2", 'abbreviation' => 'W2', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->k, 'name' => "{$t}P", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->park2 = $fx->insert('park', ['kingdom_id' => $this->k2, 'name' => "{$t}P2", 'abbreviation' => 'P2', 'active' => 'Active']);
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $home = ['kingdom_id' => $this->k, 'park_id' => $this->park] + $plain;
        $far = ['kingdom_id' => $this->k2, 'park_id' => $this->park2] + $plain;
        $this->mgr = $fx->player(['persona' => "{$t} Mgr"] + $home);
        $this->editor = $fx->player(['persona' => "{$t} Editor"] + $home);
        $this->stranger = $fx->player(['persona' => "{$t} Stranger"] + $far);
        $this->farMgr = $fx->player(['persona' => "{$t} FarMgr"] + $far);
        $this->target = $fx->player(['persona' => "{$t} Target"] + $home);
        $this->legend = $fx->player(['persona' => "{$t} Legend", 'is_legend' => 1, 'legend_year' => 2020] + $home);
        $this->outsider = $fx->player(['persona' => "{$t} Outsider"] + $far);
        $fx->insert('authorization', ['mundane_id' => $this->editor, 'kingdom_id' => $this->k, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $fx->insert('qual_manager', ['kingdom_id' => $this->k, 'mundane_id' => $this->mgr]);
        $fx->insert('qual_manager', ['kingdom_id' => $this->k2, 'mundane_id' => $this->farMgr]);

        $fx->insert('qual_config', ['kingdom_id' => $this->k, 'test_type' => 'reeve', 'question_count' => 2, 'pass_percent' => 80, 'valid_days' => 200, 'max_retakes' => 3, 'share_questions' => 0, 'rules_version' => "RV{$t}", 'show_correct_on_incorrect' => 0]);
        $fx->insert('qual_config', ['kingdom_id' => $this->k2, 'test_type' => 'reeve', 'question_count' => 2, 'share_questions' => 1, 'rules_version' => 'K2RULES']);

        $this->q1 = $this->question($this->k, 'reeve', "Q1 {$t}", 'single', 'active', ["Q1KEY {$t}" => true, "Q1WRONGA {$t}" => false, "Q1WRONGB {$t}" => false]);
        $this->q2 = $this->question($this->k, 'reeve', "Q2 {$t}", 'multi', 'active', ["Q2KEYA {$t}" => true, "Q2KEYB {$t}" => true, "Q2WRONG {$t}" => false]);
        $this->qc = $this->question($this->k, 'corpora', "QC {$t}", 'single', 'active', ["QCKEY {$t}" => true, "QCWRONG {$t}" => false]);
        $this->k2q1 = $this->question($this->k2, 'reeve', "K2Q1 {$t}", 'multi', 'active', ["K2KEYA {$t}" => true, "K2KEYB {$t}" => true, "K2WRONG {$t}" => false]);
        $this->k2q2 = $this->question($this->k2, 'reeve', "K2DRAFTONLY {$t}", 'single', 'active', ["K2DKEY {$t}" => true, "K2DWRONG {$t}" => false]);

        $this->live = $this->set($this->k, 'reeve', "Live {$t}", 'published', "RV{$t}", [$this->q1, $this->q2]);
        $this->draft = $this->set($this->k, 'reeve', "Draft {$t}", 'draft', "RV2{$t}", [$this->q1]);
        $this->k2live = $this->set($this->k2, 'reeve', "K2 live {$t}", 'published', 'K2RULES', [$this->k2q1]);
        $this->k2draft = $this->set($this->k2, 'reeve', "K2 draft {$t}", 'draft', 'K2RULES', [$this->k2q2]);
    }

    /** One question with its options, seeded straight into the tables. @param array<string,bool> $opts text => correct */
    public function question(int $kingdom, string $type, string $text, string $mode, string $status, array $opts, array $extra = []): int
    {
        $id = $this->fx->insert('qual_question', $extra + ['kingdom_id' => $kingdom, 'test_type' => $type, 'question_text' => $text, 'answer_mode' => $mode, 'status' => $status, 'created_by' => 0]);
        foreach ($opts as $text => $correct) {
            $this->fx->insert('qual_answer', ['qual_question_id' => $id, 'answer_text' => (string) $text, 'is_correct' => $correct ? 1 : 0]);
        }
        return $id;
    }

    /** One version with members, seeded straight into the tables. @param list<int> $members */
    public function set(int $kingdom, string $type, string $name, string $status, string $rules, array $members): int
    {
        $id = $this->fx->insert('qual_question_set', [
            'kingdom_id' => $kingdom, 'test_type' => $type, 'name' => $name, 'rules_version' => $rules, 'status' => $status,
            'published_at' => $status === 'published' ? '2026-04-03 10:00:00' : null,
        ]);
        foreach ($members as $m) {
            $this->fx->insert('qual_set_question', ['qual_question_set_id' => $id, 'qual_question_id' => $m]);
        }
        return $id;
    }

    /** @return list<int> the ids of every question under the fixture's kingdoms (seeded and created) */
    public function questionIds(?int $kingdom = null): array
    {
        $in = $kingdom === null ? "{$this->k},{$this->k2}" : (string) $kingdom;
        return array_map('intval', $this->pdo->query('SELECT qual_question_id FROM ' . DB_PREFIX . "qual_question WHERE kingdom_id IN ($in) ORDER BY qual_question_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string,mixed>> the question's answers, by id */
    public function answers(int $questionId): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "qual_answer WHERE qual_question_id = $questionId ORDER BY qual_answer_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function questionRow(int $id): ?array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "qual_question WHERE qual_question_id = $id")->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<int> the version ids of one kingdom (seeded and created) */
    public function setIds(int $kingdom): array
    {
        return array_map('intval', $this->pdo->query('SELECT qual_question_set_id FROM ' . DB_PREFIX . "qual_question_set WHERE kingdom_id = $kingdom ORDER BY qual_question_set_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> the question ids that belong to a version */
    public function members(int $setId): array
    {
        return array_map('intval', $this->pdo->query('SELECT qual_question_id FROM ' . DB_PREFIX . "qual_set_question WHERE qual_question_set_id = $setId ORDER BY qual_question_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Removes what the routes created, by the two kingdom ids, then every seeded row. */
    public function cleanup(): void
    {
        $in = "{$this->k},{$this->k2}";
        $q = 'SELECT qual_question_id FROM ' . DB_PREFIX . "qual_question WHERE kingdom_id IN ($in)";
        $s = 'SELECT qual_question_set_id FROM ' . DB_PREFIX . "qual_question_set WHERE kingdom_id IN ($in)";
        foreach ([
            'qual_answer' => "qual_question_id IN ($q)",
            'qual_question_stat' => "qual_question_id IN ($q)",
            'qual_report' => "qual_question_id IN ($q)",
            'qual_set_question' => "qual_question_set_id IN ($s) OR qual_question_id IN ($q)",
            'qual_question' => "kingdom_id IN ($in)",
            'qual_question_set' => "kingdom_id IN ($in)",
            'qual_config' => "kingdom_id IN ($in)",
            'qual_manager' => "kingdom_id IN ($in)",
            'qual_retake' => "kingdom_id IN ($in)",
            'qual_attempt' => "kingdom_id IN ($in)",
        ] as $table => $where) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "$table WHERE $where");
        }
        $this->fx->cleanup();
    }
}
