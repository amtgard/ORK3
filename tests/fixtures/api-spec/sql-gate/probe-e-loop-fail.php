<?php

// Bypass probe (e): the reassignment comes after the use, inside the loop that carries it back.
final class ProbeLoop
{
    public function run_all($DB, array $qs)
    {
        $sql = 'SELECT 1';
        foreach ($qs as $q) {
            $DB->query($sql);
            $sql = $q;
        }
    }
}
