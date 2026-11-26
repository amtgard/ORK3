<?php

// Bypass probe (c): destructuring overwrites the SQL variable with request input.
final class ProbeDestructuring
{
    public function list_things($DB, array $in)
    {
        $sql = 'SELECT 1';
        [$sql] = [$in['q']];
        $DB->query($sql);
    }
}
