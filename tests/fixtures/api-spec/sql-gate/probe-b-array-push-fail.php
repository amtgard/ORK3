<?php

// Bypass probe (b): array_push() adds request input to an array that is imploded into the SQL.
final class ProbeArrayPush
{
    public function list_things($DB, array $filters)
    {
        $parts = ['active = 1'];
        array_push($parts, 'name = ' . $filters['n']);
        $DB->query('SELECT 1 FROM ork_x WHERE ' . implode(' AND ', $parts));
    }
}
