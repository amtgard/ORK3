<?php

// SQL-03 failing: a parameter, and a variable that one assignment taints.
final class Sql03Fail
{
    public function run($DB, $sql)
    {
        $DB->DataSet($sql);
    }

    public function other($DB, $order)
    {
        $sql = 'SELECT 1';
        $sql = $sql . ' ORDER BY ' . $order;
        $DB->query($sql);
    }

    public function callsPrivate($name)
    {
        $this->viaCallers('SELECT 2 FROM x WHERE n = ' . $name, []);
    }

    private function viaCallers(string $sql, array $params)
    {
        $this->db->DataSet($sql);
    }

    public function tainted($DB, $mode)
    {
        $sql = match ($mode) {
            'a' => 'SELECT 1',
            default => $_GET['q'],
        };
        $DB->query($sql);
    }
}
