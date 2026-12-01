<?php

// SQL-02 failing: interpolation (simple, curly, heredoc).
final class Sql02Fail
{
    public function run($DB, $name, $row)
    {
        $DB->DataSet("SELECT * FROM " . DB_PREFIX . "player WHERE persona = '$name'");
        $DB->query("SELECT * FROM " . DB_PREFIX . "park WHERE park_id = {$row['id']}");
        $DB->Execute(<<<SQL
            SELECT * FROM ork_unit WHERE name = $name
            SQL);
    }
}
