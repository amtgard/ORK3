<?php

declare(strict_types=1);

/**
 * People and a corpora for the ballot tests, on top of SurveyOrgFixture. Voting
 * and corpora rules are keyed by kingdom id, so these run in kingdom 17 (Crystal
 * Groves), creating its row when the database has none.
 */
trait BallotFixture
{
    use SurveyOrgFixture {
        setUpFixture as private setUpOrgs;
        tearDownFixture as private tearDownOrgs;
    }

    private bool $madeKingdom = false;
    private int $parkId = 0;
    private int $pm = 0;
    /** @var array<int, array<string, mixed>> */
    private array $priorOfficers = [];

    private const CORPORA = <<<'TXT'
        ## Article I: Membership
        ### Section 1: Voting
        1. Voting members must have paid dues.
        2. Voting members should attend six times.
          a. A kingdom event counts once.
          b. Online events count.
        3. See I.1.2.a for how events count.
        ## Article II: Officers
        ### Section 1: Duties
        1. The Prime Minister may keep the rolls.
        TXT;

    private function setUpFixture(): void
    {
        $this->setUpOrgs();
        $p = DB_PREFIX;
        if (!$this->pdo->query("SELECT 1 FROM {$p}kingdom WHERE kingdom_id = 17")->fetchColumn()) {
            $this->pdo->exec("INSERT INTO {$p}kingdom (kingdom_id, name, abbreviation, parent_kingdom_id, active) VALUES (17, 'Crystal Groves', 'CG', 0, 'Active')");
            $this->madeKingdom = true;
        }
        $this->priorOfficers = $this->pdo->query("SELECT * FROM {$p}officer WHERE kingdom_id = 17 AND park_id = 0")->fetchAll(PDO::FETCH_ASSOC);
        $this->pdo->exec("DELETE FROM {$p}officer WHERE kingdom_id = 17 AND park_id = 0");
        $this->parkId = $this->park(17, 'ballot');
        $this->pm     = $this->seated('Prime Minister');
    }

    private function tearDownFixture(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $p     = DB_PREFIX;
        $mine  = implode(',', $this->fx['mundane'] ?: [0]);
        $where = "ballot_id IN (SELECT ballot_id FROM {$p}ballot WHERE created_by IN ($mine))";
        foreach (['cast', 'paper', 'candidate'] as $t) {
            $this->pdo->exec("DELETE FROM {$p}ballot_{$t} WHERE item_id IN (SELECT item_id FROM {$p}ballot_item WHERE $where)");
        }
        foreach (['item', 'roll', 'log'] as $t) {
            $this->pdo->exec("DELETE FROM {$p}ballot_{$t} WHERE $where");
        }
        $this->pdo->exec("DELETE FROM {$p}ballot WHERE created_by IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}corpora_change WHERE by_id IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}corpora_review WHERE mundane_id IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}corpora_proposal WHERE author_id IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}corpora_document WHERE created_by IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}corpora_committee WHERE mundane_id IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}dues WHERE mundane_id IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}notification WHERE mundane_id IN ($mine)");
        $this->pdo->exec("DELETE FROM {$p}officer WHERE kingdom_id = 17 AND park_id = 0");
        foreach ($this->priorOfficers as $o) {
            $this->pdo->prepare("INSERT INTO {$p}officer (" . implode(',', array_keys($o)) . ') VALUES (' . implode(',', array_fill(0, count($o), '?')) . ')')->execute(array_values($o));
        }
        if ($this->madeKingdom) {
            $this->pdo->exec("DELETE FROM {$p}kingdom WHERE kingdom_id = 17");
        }
        $this->tearDownOrgs();
    }

    /** A kingdom officer, with the authority row the first three offices carry. */
    private function seated(string $role): int
    {
        $id   = $this->voter(strtolower(str_replace(' ', '', $role)));
        $auth = 0;
        if (!in_array($role, ['GMR', 'Champion'], true)) {
            $this->officer($id, AUTH_KINGDOM, 17);
            $auth = end($this->fx['auth']);
        }
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'officer (kingdom_id, park_id, mundane_id, role, authorization_id, system) VALUES (17, 0, ?, ?, ?, 0)')->execute([$id, $role, $auth]);
        return $id;
    }

    /** A Crystal Groves player who meets every voting requirement. */
    private function voter(string $name, bool $dues = true, int $signins = 6): int
    {
        $p  = DB_PREFIX;
        $id = $this->player($name, $this->parkId, 17);
        $this->pdo->exec("UPDATE {$p}mundane SET waivered = 1, park_member_since = DATE_SUB(CURDATE(), INTERVAL 2 YEAR),
                          reeve_qualified_until = DATE_ADD(CURDATE(), INTERVAL 1 YEAR), corpora_qualified_until = DATE_ADD(CURDATE(), INTERVAL 1 YEAR) WHERE mundane_id = $id");
        if ($dues) {
            $this->pdo->exec("INSERT INTO {$p}dues (mundane_id, kingdom_id, park_id, created_by, terms, dues_until, dues_for_life, revoked) VALUES ($id, 17, {$this->parkId}, 0, 1, DATE_ADD(CURDATE(), INTERVAL 3 MONTH), 0, 0)");
        }
        for ($i = 0; $i < $signins; $i++) {
            $t = strtotime('-' . (7 + $i * 14) . ' days');
            $this->pdo->prepare("INSERT INTO {$p}attendance (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id, event_id, event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at)
                                 VALUES (?, 1, ?, ?, ?, ?, ?, ?, 17, 0, 0, 1, '', '', '', 0, NOW())")
                ->execute([$id, date('Y-m-d', $t), date('Y', $t), date('n', $t), date('W', $t), date('W', $t), $this->parkId]);
        }
        return $id;
    }

    /** Moves a ballot's clock without waiting for it. */
    private function set(int $ballotId, array $cols): void
    {
        $set = implode(', ', array_map(fn ($c) => "$c = ?", array_keys($cols)));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "ballot SET $set WHERE ballot_id = $ballotId")->execute(array_values($cols));
    }

    private function openNow(int $ballotId): void
    {
        $this->set($ballotId, ['declare_close_at' => date('Y-m-d H:i:s', time() - 120), 'vote_open_at' => date('Y-m-d H:i:s', time() - 60)]);
    }

    private function closeNow(int $ballotId): void
    {
        $this->set($ballotId, ['vote_close_at' => date('Y-m-d H:i:s', time() - 1)]);
    }

    /** Runs $do while another connection holds a row, as when someone else is partway through changing it. */
    private function whileHeld(string $table, string $key, int $id, callable $do): void
    {
        global $DB;
        $DB->Clear();
        $DB->Execute('SET SESSION innodb_lock_wait_timeout = 1');
        $this->pdo->beginTransaction();
        $this->pdo->query('SELECT 1 FROM ' . DB_PREFIX . "$table WHERE $key = $id FOR UPDATE")->fetchAll();
        try {
            $this->refused('Someone else is changing this', $do);
        } finally {
            $this->pdo->rollBack();
            $DB->Clear();
            $DB->Execute('SET SESSION innodb_lock_wait_timeout = 50');
        }
    }

    /** Runs $do while another connection has $lock and, half a second later, writes $write and lets go. */
    private function whileAnotherWrites(string $lock, string $write, callable $do): void
    {
        $other = new mysqli(DB_HOSTNAME, DB_USERNAME, DB_PASSWORD, DB_DATABASE, (int) DB_PORT);
        $other->begin_transaction();
        $other->query($lock)->free();
        $other->query('BEGIN NOT ATOMIC DO SLEEP(0.5); ' . $write . '; COMMIT; END', MYSQLI_ASYNC);
        try {
            $do();
        } finally {
            $other->reap_async_query();
            $other->close();
        }
    }

    private static function in(string $when): string
    {
        return date('Y-m-d H:i:s', strtotime($when));
    }

    private function refused(string $like, callable $do): void
    {
        try {
            $do();
        } catch (BallotRefusal $e) {
            $this->assertStringContainsString($like, $e->getMessage());
            return;
        }
        $this->fail('Expected a refusal: ' . $like);
    }
}
