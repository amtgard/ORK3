<?php

// Round 2 probe q4: a variable callable takes the SQL variable by reference.
final class P
{
    public function a($DB, array $in)
    {
        $sql = 'SELECT 1';
        $f = static function (&$s) use ($in) {
            $s = $in['q'];
        };
        $f($sql);
        $DB->query($sql);
    }
}
