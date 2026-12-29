<?php

// SQL-04 passing: well-formed escapes (reason of at least 10 characters), own line above or trailing.
final class Sql04Pass
{
    public function run($DB, $fragment)
    {
        // sql-gate: ok - fragment is built by a reviewed, literal-only helper
        $DB->query($fragment);
        $DB->query($fragment); // sql-gate: ok — same reviewed fragment, en dash form
    }
}
