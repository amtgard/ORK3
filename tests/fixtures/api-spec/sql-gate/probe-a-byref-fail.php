<?php

// Bypass probe (a): a by-reference out-parameter appends request input to the SQL fragment.
final class ProbeByRef
{
    public function list_things($DB, array $f)
    {
        $where = '';
        $this->build_where($f, $where);
        $DB->query('SELECT 1 FROM ork_x' . $where);
    }

    private function build_where(array $f, string &$where)
    {
        $where = ' WHERE n = ' . $f['n'];
    }
}
