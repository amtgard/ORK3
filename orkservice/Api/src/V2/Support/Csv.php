<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * The one CSV cell escaper for v2 exports (wave 2C review M-10, C-5).
 *
 * Spreadsheets run a cell that begins with `=`, `+`, `-`, `@`, a tab or a carriage return as a formula (OWASP CSV
 * injection); a leading line feed is treated the same, and Excel also folds the full-width forms ＝ ＋ － ＠. Such a
 * cell gets a leading apostrophe. A plain decimal number (`-5`, `3.25`, anchored with \z so `-5\n` is not one) is
 * left alone so numeric answers stay numbers: this one rule holds for every export.
 *
 * Both tests are byte-wise (no /u: one invalid UTF-8 sequence anywhere in a cell would make a /u match fail, and
 * the prefix would then be skipped), anchored and linear, so a long cell cannot backtrack catastrophically. A PCRE
 * failure throws; it never passes the cell through unescaped.
 */
final class Csv
{
    /** @throws \RuntimeException when PCRE fails */
    public static function safe(mixed $value): string
    {
        $v = (string) $value;
        if ($v === '') {
            return $v;
        }
        $number = preg_match('/^-?\d++(?:\.\d++)?\z/', $v);
        // EF BC 9D/8B/8D/A0 are the UTF-8 bytes of ＝ ＋ － ＠.
        $formula = preg_match('/^(?:[=+\-@\t\r\n]|\xEF\xBC[\x9D\x8B\x8D\xA0])/', $v);
        if ($number === false || $formula === false) {
            throw new \RuntimeException('CSV cell check failed: ' . preg_last_error_msg());
        }
        return $number === 0 && $formula === 1 ? "'" . $v : $v;
    }
}
