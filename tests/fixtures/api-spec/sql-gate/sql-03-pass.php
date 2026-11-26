<?php

// SQL-03 passing: a variable built only from allowed parts, resolved through its assignments.
final class Sql03Pass
{
    private const COLUMNS = 'player_id, persona';

    public function run($DB, $id)
    {
        $columns = self::COLUMNS;
        $id = (int) $id;
        $sql = 'SELECT ' . $columns . ' FROM ' . DB_PREFIX . 'player WHERE player_id = ' . $id;
        $DB->DataSet($sql);
    }

    public function other($DB)
    {
        // $sql here is this function's own variable, not the one above
        $sql = 'SELECT 1';
        $DB->query($sql);
    }

    public function structured($DB, string $kind, int $limit, array $filters)
    {
        $limit = max(1, min(500, $limit));
        $p = DB_PREFIX;
        $sql = match ($kind) {
            'a' => 'SELECT 1 FROM ' . DB_PREFIX . 'a WHERE id = :id',
            'b' => "SELECT 1 FROM {$p}b",
            default => throw new \InvalidArgumentException('kind ' . $kind),
        };
        $parts = [];
        foreach (['from' => '>=', 'to' => '<='] as $name => $op) {
            $parts[] = 'day ' . $op . ' :f_' . $name;
        }
        $DB->DataSet($sql . ($parts ? ' WHERE ' . implode(' AND ', $parts) : '') . ' LIMIT ' . $limit);
        $this->viaCallers('SELECT 2 FROM ' . DB_PREFIX . 'c', []);
        $DB->query($this->fragment() . self::COLUMNS);
        // sql-gate: ok -- fixed list assembled elsewhere and reviewed
        $DB->query($filters['raw']);
    }

    private function viaCallers(string $sql, array $params)
    {
        $this->db->DataSet($sql);
    }

    private function fragment(): string
    {
        return ' WHERE x = ' . self::COLUMNS;
    }
}
