<?php

// Each proof path that sql-03-pass.php accepts has a tainted twin here.
final class Sql03Negative
{
    private const COLUMNS = 'a, b';

    public function ternary($DB, $mode, $in)
    {
        $DB->query('SELECT 1' . ($mode ? ' WHERE x = ' . $in : ''));
    }

    public function imploded($DB, array $in)
    {
        $parts = [];
        foreach (['a', 'b'] as $c) {
            $parts[] = $c . ' = ' . $in[$c];
        }
        $DB->query('SELECT 1 WHERE ' . implode(' AND ', $parts));
    }

    public function loopVariable($DB, array $names)
    {
        foreach ($names as $name) {
            $DB->query('SELECT 1 WHERE n = ' . $name);
        }
    }

    public function method($DB)
    {
        $DB->query('SELECT 1' . $this->tainted());
    }

    private function tainted(): string
    {
        return ' WHERE x = ' . $_GET['x'];
    }

    public function matched($DB, $kind)
    {
        $sql = match ($kind) {
            'a' => 'SELECT 1',
            default => $_GET['q'],
        };
        $DB->query($sql);
    }

    public function compound($DB)
    {
        $sql = 'SELECT 1';
        $sql .= ' LIMIT ';
        $sql += $_GET['n'];
        $DB->query($sql);
    }
}
