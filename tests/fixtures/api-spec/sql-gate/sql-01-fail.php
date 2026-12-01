<?php

// SQL-01 failing: concatenation with a request value, a function call, and a built variable.
final class Sql01Fail
{
    public function run($DB, $name, $id)
    {
        $DB->DataSet('SELECT * FROM ' . DB_PREFIX . 'player WHERE persona = \'' . $name . '\'');
        $DB->query('SELECT * FROM ' . DB_PREFIX . 'park WHERE name = ' . addslashes($name));
        $DB->Execute('DELETE FROM ' . DB_PREFIX . 'award WHERE award_id = ' . (int) $id + $name);
        $sql = 'SELECT * FROM ' . DB_PREFIX . 'unit';
        $sql .= ' WHERE name = ' . $name;
        $DB->prepare($sql);
    }
}
