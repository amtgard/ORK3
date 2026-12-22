<?php

declare(strict_types=1);

/**
 * Shared world for the dues and Treasury tests: two kingdoms, three parks, five players, and stub officers.
 *
 * Every table it writes to is shadowed by a TEMPORARY table, so nothing real is touched. Every setup
 * statement is checked: a shadow that failed to appear would let a test write to the real table.
 *
 * Tokens: park77 (user 1, EDIT on park 77), king7 (user 2, EDIT on kingdom 7 and parks 77 and 78),
 * park78 (user 3, EDIT on park 78). Legend::isLegend memoizes by player id for the whole process,
 * so a Legend test needs a player id of its own.
 *
 * Use from a TestCase: call setUpDues() in setUp() and tearDownDues() in tearDown().
 */
trait DuesTreasuryFixture
{
    private const DUES_SHADOWS = ['dues', 'park', 'kingdom', 'configuration', 'danger_audit', 'mundane',
        'parktitle'];
    private const DUES_MIGRATIONS = ['2026-06-06-treasury', '2026-06-07-treasury-counterparty-player', '2026-12-22-dues-payment',
        '2026-12-22c-dues-share'];
    private const DUES_MIGRATED = ['treasury_entry', 'treasury_reconciliation', 'treasury_audit', 'dues_payment', 'treasury_transfer',
        'dues_share'];

    private mixed $duesRealAuth = null;
    private mixed $duesRealTreasury = null;
    private mixed $duesRealPlayer = null;
    private mixed $duesRealDb = null;
    private ?string $duesSqlMode = null;

    protected function setUpDues(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->dropDuesTables();

        // The setup changes the session's sql_mode; later tests must get the original back.
        global $DB;
        $DB->Clear();
        $mode = $DB->DataSet('SELECT @@SESSION.sql_mode AS mode');
        $this->assertTrue($mode->Next());
        $this->duesSqlMode = (string)$mode->mode;

        foreach (self::DUES_SHADOWS as $t) {
            $real = DB_PREFIX . $t;
            $this->sql('DROP TEMPORARY TABLE IF EXISTS tmp_shadow');
            if ($t === 'mundane') {
                // Its FULLTEXT index is refused by temporary tables, so LIKE can't be used.
                $this->sql("CREATE TEMPORARY TABLE tmp_shadow AS SELECT * FROM $real LIMIT 0");
                $this->sql('ALTER TABLE tmp_shadow ADD PRIMARY KEY (mundane_id)');
            } else {
                $this->sql("CREATE TEMPORARY TABLE tmp_shadow LIKE $real");
            }
            $this->sql("ALTER TABLE tmp_shadow RENAME TO $real");
        }

        $sql = '';
        foreach (self::DUES_MIGRATIONS as $m) {
            $sql .= file_get_contents(ORK3_ROOT . "/db-migrations/$m.sql");
        }
        $sql = preg_replace('/^--.*$/m', '', str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $sql));
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $this->sql($statement);
        }

        $this->seedDues();

        $this->duesRealAuth = Ork3::$Lib->authorization;
        $this->duesRealTreasury = Ork3::$Lib->treasury;
        $this->duesRealPlayer = Ork3::$Lib->player;
        Ork3::$Lib->authorization = new class () {
            private const USERS = ['park77' => 1, 'king7' => 2, 'park78' => 3];
            private const GRANTS = [
                1 => [AUTH_PARK => [77]],
                2 => [AUTH_KINGDOM => [7], AUTH_PARK => [77, 78]],
                3 => [AUTH_PARK => [78]],
            ];

            public function IsAuthorized($token)
            {
                return self::USERS[$token] ?? 0;
            }

            public function HasAuthority($mundane_id, $type, $id, $role)
            {
                return in_array((int)$id, self::GRANTS[(int)$mundane_id][$type] ?? [], true);
            }
        };
        // The shared instances were built before these tables existed.
        Ork3::$Lib->treasury = new Treasury();
        Ork3::$Lib->player = new Player();
    }

    protected function tearDownDues(): void
    {
        $this->stopIntercepting();
        if ($this->duesRealAuth !== null) {
            Ork3::$Lib->authorization = $this->duesRealAuth;
            Ork3::$Lib->treasury = $this->duesRealTreasury;
            Ork3::$Lib->player = $this->duesRealPlayer;
            $this->duesRealAuth = null;
        }
        if (ork3_test_db_available()) {
            global $DB;
            // A test that died inside a transaction must not carry it into the next one.
            if ($DB->InTrans()) {
                $this->sql('ROLLBACK');
            }
            $this->dropDuesTables();
            if ($this->duesSqlMode !== null) {
                $this->sql("SET SESSION sql_mode='{$this->duesSqlMode}'");
                $this->duesSqlMode = null;
            }
        }
    }

    private function dropDuesTables(): void
    {
        $this->sql('DROP TEMPORARY TABLE IF EXISTS tmp_shadow');
        foreach (array_merge(self::DUES_SHADOWS, self::DUES_MIGRATED) as $t) {
            $this->sql('DROP TEMPORARY TABLE IF EXISTS ' . DB_PREFIX . $t);
        }
    }

    private function seedDues(): void
    {
        $p = DB_PREFIX;
        $this->sql("SET SESSION sql_mode=''");
        $this->sql("INSERT INTO {$p}kingdom (kingdom_id, name) VALUES (7, 'Kingdom Seven'), (8, 'Kingdom Eight')");
        $this->sql("INSERT INTO {$p}parktitle (parktitle_id, kingdom_id, title, class) VALUES
            (1, 7, 'Shire', 10), (2, 7, 'Barony', 20), (3, 8, 'Shire', 10)");
        $this->sql("INSERT INTO {$p}park (park_id, kingdom_id, name, parktitle_id) VALUES
            (77, 7, 'Iron Keep', 1), (78, 7, 'Low Ford', 2), (88, 8, 'Far Watch', 3)");
        $this->sql("INSERT INTO {$p}configuration (type, id, `key`, value, var_type) VALUES
            ('Kingdom', 7, 'DuesPeriod', '{\"Type\":\"month\",\"Period\":6}', 'mixed'),
            ('Kingdom', 7, 'DuesAmount', '\"6\"', 'number'),
            ('Kingdom', 7, 'KingdomDuesTake', '\"1\"', 'number')");
        $this->sql("INSERT INTO {$p}mundane (mundane_id, persona, username, park_id, kingdom_id, active) VALUES
            (501, 'Aldric', 'aldric', 77, 7, 1), (502, 'Bera', 'bera', 77, 7, 1), (503, 'Cyn', 'cyn', 77, 7, 1),
            (504, 'Dag', 'dag', 78, 7, 1), (505, 'Eir', 'eir', 88, 8, 1)");
        $this->sql("SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    }

    /** Run a statement that must succeed. */
    private function sql(string $sql): void
    {
        global $DB;
        $DB->Clear();
        $this->assertTrue($DB->ExecuteChecked($sql), "SQL failed: $sql");
    }

    /** Column `n` of the query's first row. */
    private function scalar(string $sql): int
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet($sql);
        $this->assertTrue($rs && $rs->Next(), "No row: $sql");
        return (int)$rs->n;
    }

    /** One row by id, or null. $table is given without its prefix. */
    private function row(string $table, string $pk, int $id): ?array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet('SELECT * FROM ' . DB_PREFIX . "$table WHERE `$pk` = $id LIMIT 1");
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    private function ok(array $response): array
    {
        $this->assertSame(0, $response['Status'], json_encode($response));
        return (array)($response['Detail'] ?? []);
    }

    /** Asserts the call was refused and returns what the officer is told. */
    private function refused(array $response): string
    {
        $this->assertNotSame(0, $response['Status'], json_encode($response));
        $detail = $response['Detail'] ?? '';
        return is_array($detail) ? (string)($detail['Message'] ?? json_encode($detail)) : (string)$detail;
    }

    /** Give a ledger its opening balance, which is what puts it "in use". */
    private function openLedger(string $type, int $id, string $date, float $amount): void
    {
        $this->assertContains($type, ['park', 'kingdom']);
        $this->sql('INSERT INTO ' . DB_PREFIX . "treasury_reconciliation
            (owner_type, owner_id, as_of_date, actual_balance, computed_balance, variance, is_opening, created_by, created_at)
            VALUES ('$type', $id, '$date', $amount, $amount, 0, 1, 1, NOW())");
    }

    /** Turn a kingdom's Dues Share on, as its settings screen would leave it. $levels: parktitle id => percent. */
    private function shareOn(int $kingdom, float $percent, array $levels = []): void
    {
        $json = json_encode((object)$levels);
        $this->sql('REPLACE INTO ' . DB_PREFIX . "dues_share
            (kingdom_id, enabled, percent, level_percents, updated_by, updated_at)
            VALUES ($kingdom, 1, $percent, '$json', 2, NOW())");
    }

    /** Make the database refuse some writes to a table from here on, the way a real failure would. */
    private function refuse(string $table, string $unless): void
    {
        $this->sql('ALTER TABLE ' . DB_PREFIX . $table . " ADD CONSTRAINT ck_test CHECK ($unless)");
    }

    /**
     * Until stopIntercepting(), the first library read whose SQL matches $pattern runs $first beforehand
     * (another officer getting in first), or fails when $first is null.
     */
    private function intercept(string $pattern, ?callable $first = null): void
    {
        global $DB;
        $this->stopIntercepting();
        $this->duesRealDb = $DB;
        $DB = new class ($DB, $pattern, $first) {
            private array $state;

            public function __construct(object $db, string $pattern, ?callable $first)
            {
                $this->state = ['db' => $db, 'pattern' => $pattern, 'first' => $first, 'hits' => 0];
            }

            public function DataSet($sql)
            {
                if ($this->state['hits'] === 0 && preg_match($this->state['pattern'], $sql)) {
                    $this->state['hits']++;
                    if ($this->state['first'] === null) {
                        $sql = 'SELECT nothing_here';
                    } else {
                        ($this->state['first'])();
                        $this->state['db']->Clear();
                    }
                }
                return $this->state['db']->DataSet($sql);
            }

            public function hits(): int
            {
                return $this->state['hits'];
            }

            public function __call($method, $args)
            {
                return $this->state['db']->$method(...$args);
            }

            public function __set($name, $value)
            {
                $this->state['db']->$name = $value;
            }
        };
    }

    /** Back to the plain connection; returns how many reads were intercepted. */
    private function stopIntercepting(): int
    {
        global $DB;
        if ($this->duesRealDb === null) {
            return 0;
        }
        $hits = $DB->hits();
        $DB = $this->duesRealDb;
        $this->duesRealDb = null;
        return $hits;
    }
}
