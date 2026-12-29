<?php

// Bypass probe (d): the arrow-function parameter shadows the literal outer variable.
final class ProbeArrowFn
{
    public function run_all($DB, array $qs)
    {
        $sql = 'SELECT 1';
        return array_map(fn ($sql) => $DB->query($sql), $qs);
    }
}
