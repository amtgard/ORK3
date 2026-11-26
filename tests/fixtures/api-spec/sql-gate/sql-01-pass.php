<?php

// SQL-01 passing: literals, DB_PREFIX, (int), intval(), class constants, and variables built only from those.
final class Sql01Pass
{
    private const ORDER = ' ORDER BY name';

    public function run($DB, $id, $limit, $mode)
    {
        $DB->DataSet('SELECT name FROM ' . DB_PREFIX . 'player WHERE player_id = ' . (int) $id . ' LIMIT ' . intval($limit));
        $DB->query("SELECT 1 FROM " . DB_PREFIX . "park" . self::ORDER . static::ORDER . Other::ORDER);
        $sql = 'SELECT name FROM ' . DB_PREFIX . 'unit';
        if ($mode) {
            $sql .= ' WHERE unit_id = ' . (int) $id;
        }
        $sql .= self::ORDER;
        $DB->Execute($sql);
        $DB->prepare(('SELECT 1 FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :id'));
        $DB->Clear();
        $DB->DataSet();
    }
}
