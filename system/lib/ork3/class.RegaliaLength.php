<?php

/**
 * RegaliaLength: how a regalia measurement is typed, stored and shown. Lengths
 * are whole numbers of 0.00001 cm (one inch is exactly 254000), so a value
 * reads back unchanged in the unit it was typed in.
 *
 * startup.php instantiates every class in this directory. Everything here is
 * static and there is no constructor.
 */
class RegaliaLength
{
    /** Units of 0.00001 cm. One inch is exactly 254000; 1/16 inch exactly 15875. */
    private const PER = ['in' => 254000, 'cm' => 100000];

    /**
     * A typed length as units, or null if it cannot be read. Accepts 22, 22.5,
     * 22,5, 22 1/2, 22-1/2, 22½, 1/2, and a trailing ", in, inches or cm that
     * overrides $unit. Fractions are halves to sixteenths.
     */
    public static function parse(string $raw, string $unit): ?int
    {
        $s = strtr(mb_strtolower(trim($raw), 'UTF-8'), [
            '½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅛' => ' 1/8', '⅜' => ' 3/8', '⅝' => ' 5/8', '⅞' => ' 7/8',
            '”' => '"', '″' => '"', "''" => '"', '⁄' => '/', '’' => "'", '′' => "'",
        ]);
        if (preg_match("/^(\d)\s*(?:'|ft\.?|feet|foot)\s*(.*)\z/s", $s, $f)) {
            $rest = trim($f[2]) === '' ? 0 : self::parse($f[2], 'in');
            if ($rest === null || $rest >= 12 * self::PER['in']) {
                return null;
            }
            $units = (int) $f[1] * 12 * self::PER['in'] + $rest;

            return $units > 0 ? $units : null;
        }
        if (preg_match('/^(.*?)\s*("|in\.?|inch|inches|cm\.?)\z/s', $s, $m)) {
            [$s, $unit] = [$m[1], $m[2][0] === 'c' ? 'cm' : 'in'];
        }
        if (!isset(self::PER[$unit])) {
            return null;
        }
        $per = self::PER[$unit];
        if (preg_match('/^(\d{1,3})(?:[.,](\d{1,3}))?\z/', trim($s), $m)) {
            $units = intdiv((int) ($m[1] . str_pad($m[2] ?? '', 3, '0')) * $per, 1000);
        } elseif (preg_match('~^(?:(\d{1,3})(?:\s+|\s*-\s*))?(\d{1,2})/(2|4|8|16)\z~', trim($s), $m) && (int) $m[2] < (int) $m[3]) {
            $units = (int) $m[1] * $per + intdiv((int) $m[2] * $per, (int) $m[3]);
        } else {
            return null;
        }

        return $units > 0 && $units < 1000 * $per ? $units : null;
    }

    /** Units for display: inches as a tape fraction when exact to 1/16, else decimals. */
    public static function format(int $units, string $unit): string
    {
        if ($unit === 'in' && $units % 15875 === 0) {
            $n = intdiv($units, 15875);
            [$whole, $num, $den] = [intdiv($n, 16), $n % 16, 16];
            while ($num && $num % 2 === 0) {
                [$num, $den] = [$num / 2, $den / 2];
            }
            return trim(($whole || !$num ? $whole : '') . ($num ? " {$num}/{$den}" : ''));
        }

        return rtrim(rtrim(number_format($units / self::PER[$unit], $unit === 'in' ? 3 : 2, '.', ''), '0'), '.');
    }

    /**
     * The unit a typed value is in: its own mark when it carries one, else the
     * page's $unit. Only meaningful for a value parse() accepted.
     */
    public static function unitOf(string $raw, string $unit): string
    {
        $s = mb_strtolower(trim($raw), 'UTF-8');
        if (preg_match('/cm\.?\z/', $s)) {
            return 'cm';
        }

        return preg_match('/(["”″]|\'\'|in\.?|inch|inches|[\'’′]|ft\.?|feet|foot)/u', $s) ? 'in' : $unit;
    }

    /** The same typed number read in the other unit: 57 in is 57 cm. */
    public static function swapUnit(int $units, string $unit): int
    {
        $other = $unit === 'in' ? 'cm' : 'in';

        return intdiv($units * self::PER[$other], self::PER[$unit]);
    }

    /** Units as the DECIMAL(10,5) centimetres column holds them. */
    public static function toCm(int $units): string
    {
        return sprintf('%d.%05d', intdiv($units, self::PER['cm']), $units % self::PER['cm']);
    }

    /** A DECIMAL(10,5) column value back to units. */
    public static function fromCm(string $cm): int
    {
        [$whole, $fraction] = array_pad(explode('.', $cm, 2), 2, '');

        return (int) $whole * self::PER['cm'] + (int) str_pad(substr($fraction, 0, 5), 5, '0');
    }
}
