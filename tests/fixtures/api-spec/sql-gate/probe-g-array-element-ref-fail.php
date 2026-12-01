<?php

// Round 2 probe p19: a reference to an array element is rewritten, then the array is imploded into SQL.
final class P
{
    public function a($DB, array $in)
    {
        $parts = ['a = 1'];
        $p = &$parts[0];
        $p = $in['q'];
        $DB->query('SELECT 1 WHERE ' . implode(' AND ', $parts));
    }
}
