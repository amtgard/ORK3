<?php

// SQL-04 failing: a bare escape, a too-short reason, and mentions in a docblock and a block comment (which do not count).
final class Sql04Fail
{
    /**
     * sql-gate: ok - this docblock mention does not escape anything
     */
    public function run($DB, $a, $b, $c, $d)
    {
        $DB->query($a); // sql-gate: ok
        // sql-gate: ok - short
        $DB->query($b);
        /* sql-gate: ok - block comments do not count either */
        $DB->query($c);
        $DB->query($d);
    }
}
