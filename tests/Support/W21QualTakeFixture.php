<?php

declare(strict_types=1);

require_once __DIR__ . '/W20QualWriteFixture.php';

/**
 * The qualification-test taking world (W-21): W-20's world (see W20QualWriteFixture) plus
 *
 *   the reeve test of $w->k switched on for players (QualTestReeveEnabled); its corpora test and $w->k2's tests stay off
 *   a principality $kp of $w->k (park $pp) with a player $prince, so the family rule can be shown
 *   the test taker is $w->target (home $w->k); $w->outsider's home is the unrelated $w->k2
 *
 * $w->k's reeve test draws two questions ($w->q1 single, $w->q2 multi) from its live version, pass mark 80, three attempts.
 * cleanup() removes the rows the routes wrote (open attempts, attempts and their snapshots, results, reports, retakes) by
 * the fixture's kingdoms and players, then W-20's world.
 */
final class W21QualTakeFixture
{
    public W20QualWriteFixture $w;
    public int $kp;
    public int $pp;
    public int $prince;

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo)
    {
        $this->w = new W20QualWriteFixture($fx, $pdo);
        $w = $this->w;
        $this->kp = $fx->insert('kingdom', ['name' => "{$w->tag}KP", 'abbreviation' => 'KP', 'parent_kingdom_id' => $w->k, 'active' => 'Active']);
        $this->pp = $fx->insert('park', ['kingdom_id' => $this->kp, 'name' => "{$w->tag}PP", 'abbreviation' => 'PP', 'active' => 'Active']);
        $this->prince = $fx->player(['persona' => "{$w->tag} Prince", 'kingdom_id' => $this->kp, 'park_id' => $this->pp, 'has_heraldry' => 0, 'has_image' => 0,
            'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '']);
        $this->enable($w->k, 'reeve');
        // Every fixture player starts unqualified, so a sync is visible.
        foreach ([$w->target, $w->outsider, $this->prince, $w->mgr] as $p) {
            $fx->updatePlayer($p, ['reeve_qualified' => 0, 'reeve_qualified_until' => null, 'corpora_qualified' => 0, 'corpora_qualified_until' => null]);
        }
    }

    /** Switches a kingdom's test on for players (the kingdom configuration flag, JSON-quoted as the website stores it). */
    public function enable(int $kingdom, string $type): void
    {
        $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $kingdom, 'key' => $type === 'reeve' ? 'QualTestReeveEnabled' : 'QualTestCorporaEnabled',
            'value' => json_encode('1'), 'var_type' => 'fixed', 'user_setting' => 1, 'allowed_values' => 'null']);
    }

    /** Changes $w->k's reeve settings (qual_config columns). @param array<string,mixed> $set */
    public function settings(array $set): void
    {
        $parts = [];
        foreach (array_keys($set) as $c) {
            $parts[] = "`$c` = ?";
        }
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'qual_config SET ' . implode(', ', $parts) . " WHERE kingdom_id = ? AND test_type = 'reeve'")
            ->execute([...array_values($set), $this->w->k]);
    }

    /** @return list<array<string,mixed>> the open attempts of one player (every kingdom) */
    public function openRows(int $player): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "qual_open_attempt WHERE player_id = $player ORDER BY qual_open_attempt_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<int> the correct answer ids of a question, ascending */
    public function key(int $question): array
    {
        return array_map('intval', $this->pdo->query('SELECT qual_answer_id FROM ' . DB_PREFIX . "qual_answer WHERE qual_question_id = $question AND is_correct = 1 ORDER BY qual_answer_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> the wrong answer ids of a question, ascending */
    public function wrong(int $question): array
    {
        return array_map('intval', $this->pdo->query('SELECT qual_answer_id FROM ' . DB_PREFIX . "qual_answer WHERE qual_question_id = $question AND is_correct = 0 ORDER BY qual_answer_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The player's retake counter for $w->k's reeve test (0 without a row). */
    public function retakes(int $player): int
    {
        return (int) $this->pdo->query('SELECT COALESCE(MAX(retake_count), 0) FROM ' . DB_PREFIX . "qual_retake WHERE player_id = $player AND kingdom_id = {$this->w->k} AND test_type = 'reeve'")->fetchColumn();
    }

    /** @return list<array<string,mixed>> the completed attempts of one player in $w->k */
    public function attempts(int $player): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "qual_attempt WHERE player_id = $player AND kingdom_id = {$this->w->k} ORDER BY qual_attempt_id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null the player's result row for $w->k's reeve test */
    public function result(int $player): ?array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "qual_result WHERE player_id = $player AND kingdom_id = {$this->w->k} AND test_type = 'reeve'")->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return array{reeve_qualified:int,reeve_qualified_until:?string} the player's qualification columns */
    public function qualification(int $player): array
    {
        $r = $this->pdo->query('SELECT reeve_qualified, reeve_qualified_until FROM ' . DB_PREFIX . "mundane WHERE mundane_id = $player")->fetch(PDO::FETCH_ASSOC);
        return ['reeve_qualified' => (int) $r['reeve_qualified'], 'reeve_qualified_until' => $r['reeve_qualified_until']];
    }

    /** Removes what the routes wrote, by the fixture's kingdoms and players, then W-20's world. */
    public function cleanup(): void
    {
        $w = $this->w;
        $kingdoms = "{$w->k},{$w->k2},{$this->kp}";
        $players = implode(',', [$w->mgr, $w->editor, $w->stranger, $w->farMgr, $w->target, $w->legend, $w->outsider, $this->prince]);
        $attempts = 'SELECT qual_attempt_id FROM ' . DB_PREFIX . "qual_attempt WHERE kingdom_id IN ($kingdoms) OR player_id IN ($players)";
        foreach ([
            'qual_open_attempt' => "kingdom_id IN ($kingdoms) OR player_id IN ($players)",
            'qual_attempt_answer' => "qual_attempt_id IN ($attempts)",
            'qual_attempt' => "kingdom_id IN ($kingdoms) OR player_id IN ($players)",
            'qual_result' => "kingdom_id IN ($kingdoms) OR player_id IN ($players)",
            'qual_retake' => "kingdom_id IN ($kingdoms) OR player_id IN ($players)",
            'qual_report' => "player_id IN ($players)",
        ] as $table => $where) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "$table WHERE $where");
        }
        $w->cleanup();
    }
}
