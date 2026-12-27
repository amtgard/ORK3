<?php

/**
 * Reading a DataSet safely. `DataSet()` never returns false: a failed query is visible only in the SQLSTATE of its result,
 * and would otherwise read as "no rows".
 */
class ApiDb
{
    /** Throws when the query behind $rs failed. $what names it in the message (`Class::method`). */
    public static function assert_ok(mixed $rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException($what . ' failed: SQLSTATE ' . $err[1]);
        }
    }

    /** @return list<array<string,mixed>> every row of $rs; throws when its query failed */
    public static function rows_of(mixed $rs, string $what): array
    {
        self::assert_ok($rs, $what);
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}
