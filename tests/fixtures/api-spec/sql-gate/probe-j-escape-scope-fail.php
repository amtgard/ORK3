<?php

// Round 2 probe p16: an own-line escape covers only the first statement on the next line.
final class P
{
    public function a($DB, $in, $c)
    {
        // sql-gate: ok - only the first query is reviewed here
        if ($c) {
            $DB->query('SELECT 1');
        } $x = 1;
        $DB->query($in);
    }
}
