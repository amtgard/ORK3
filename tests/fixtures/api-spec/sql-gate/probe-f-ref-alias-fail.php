<?php

// Round 2 probe p18: a reference alias (`$alias = &$sql`) is rewritten with request input (the & before a variable is its own token since PHP 8.1).
final class P
{
    public function a($DB, array $in)
    {
        $sql = 'SELECT 1';
        $alias = &$sql;
        $alias = $in['q'];
        $DB->query($sql);
    }
}
