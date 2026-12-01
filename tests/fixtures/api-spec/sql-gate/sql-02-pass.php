<?php

// SQL-02 passing: double-quoted and heredoc strings with no variables inside.
final class Sql02Pass
{
    public function run($DB)
    {
        $DB->DataSet("SELECT name FROM " . DB_PREFIX . "player WHERE active = 1");
        $DB->query(<<<'SQL'
            SELECT name FROM ork_player WHERE active = 1
            SQL);
        $DB->query(<<<SQL
            SELECT name FROM ork_player WHERE active = 1
            SQL);
    }
}
