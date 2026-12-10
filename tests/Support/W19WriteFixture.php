<?php

declare(strict_types=1);

require_once __DIR__ . '/W18WriteFixture.php';

/**
 * The survey respondent and credit write world (W-19). It reuses the W-18 world (W18WriteFixture: kingdom $k with parks
 * $park and $park2, far kingdom $far with $farPark, $kOfficer, $parkOfficer, $farOfficer, $stranger, $admin) and adds
 * respondents and an open, answerable survey. cleanup() also removes the bonus-credit rows a survey's credit made
 * (categories by source, their credits and adoptions), found by the fixture's survey ids, never by a whole-table count.
 */
final class W19WriteFixture
{
    public readonly W18WriteFixture $w;
    public readonly string $tag;
    public int $k;
    public int $park;
    public int $far;
    public int $farPark;
    public int $kOfficer;
    public int $parkOfficer;
    public int $farOfficer;
    public int $stranger;
    public int $admin;
    /** Respondents homed in $park (kingdom $k). */
    public int $resp;
    public int $resp2;
    /** A player of the far kingdom, outside a $k survey's audience. */
    public int $farPlayer;

    public function __construct(private readonly PDO $pdo)
    {
        $this->w = new W18WriteFixture($pdo);
        $w = $this->w;
        $this->tag = $w->tag;
        [$this->k, $this->park, $this->far, $this->farPark] = [$w->k, $w->park, $w->far, $w->farPark];
        [$this->kOfficer, $this->parkOfficer, $this->farOfficer, $this->stranger, $this->admin] = [$w->kOfficer, $w->parkOfficer, $w->farOfficer, $w->stranger, $w->admin];
        $this->resp = $w->person($this->k, $this->park, 'Resp');
        $this->resp2 = $w->person($this->k, $this->park, 'Resp2');
        $this->farPlayer = $w->person($this->far, $this->farPark, 'FarPlayer');
    }

    /**
     * An open survey of kingdom $k (data gate on, resume on) with one page: a required single-choice question (Yes, No)
     * and an optional short-text question.
     *
     * @return array{survey:int, single:int, yes:int, no:int, text:int}
     */
    public function openSurvey(array $values = []): array
    {
        $w = $this->w;
        $sid = $w->survey($values + ['status' => 'open', 'opened_at' => '2026-11-03 08:00:00', 'close_at' => '2099-12-31 23:59:00', 'allow_resume' => 1, 'title' => "{$this->tag} Open"]);
        $page = $w->page($sid);
        $single = $w->question($sid, $page, 'single', 'Pick one', 0, ['required' => 1]);
        $yes = $w->option($single, 'Yes', 0);
        $no = $w->option($single, 'No', 1);
        $text = $w->question($sid, $page, 'short_text', 'Say more', 1);
        return ['survey' => $sid, 'single' => $single, 'yes' => $yes, 'no' => $no, 'text' => $text];
    }

    public function value(string $sql, array $args = []): mixed
    {
        return $this->w->value($sql, $args);
    }

    public function row(string $table, string $pk, int $id): ?array
    {
        return $this->w->row($table, $pk, $id);
    }

    /** @return list<array<string,mixed>> */
    public function rows(string $sql, array $args = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function cleanup(): void
    {
        $p = DB_PREFIX;
        $ids = implode(',', array_map('intval', $this->w->surveys() ?: [0]));
        $cats = $this->pdo->query("SELECT category_id FROM {$p}bonus_credit_category WHERE source_type = 'survey' AND source_id IN ($ids)"
            . " UNION SELECT bonus_category_id FROM {$p}survey WHERE survey_id IN ($ids) AND bonus_category_id > 0")->fetchAll(PDO::FETCH_COLUMN);
        $in = implode(',', array_map('intval', $cats ?: [0]));
        $this->pdo->exec("DELETE FROM {$p}survey_credit_grant WHERE survey_id IN ($ids)");
        $this->pdo->exec("DELETE FROM {$p}bonus_credit WHERE category_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}bonus_credit_adoption WHERE category_id IN ($in)");
        $this->pdo->exec("UPDATE {$p}survey SET bonus_category_id = NULL WHERE survey_id IN ($ids)");
        $this->pdo->exec("DELETE FROM {$p}bonus_credit_category WHERE category_id IN ($in)");
        $this->w->cleanup();
    }
}
