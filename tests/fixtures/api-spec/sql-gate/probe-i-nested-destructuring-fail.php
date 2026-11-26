<?php

// Round 2 probe p08: nested destructuring overwrites the SQL variable.
final class P
{
    public function a($DB, array $in)
    {
        $sql = 'SELECT 1';
        [[$sql]] = [[$in['q']]];
        $DB->query($sql);
    }
}
