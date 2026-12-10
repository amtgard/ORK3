<?php

declare(strict_types=1);

use Ork\Api\V2\Support\Values;
use PHPUnit\Framework\TestCase;

final class ValuesTest extends TestCase
{
    /** @dataProvider ids */
    public function testId(mixed $in, ?int $out): void
    {
        $this->assertSame($out, Values::id($in));
    }

    public static function ids(): array
    {
        return [
            'int' => [12, 12], 'digit string' => ['12', 12], 'padded' => [' 7 ', 7], 'whole float' => [3.0, 3],
            'zero' => [0, null], 'zero string' => ['0', null], 'negative' => [-4, null], 'empty' => ['', null],
            'null' => [null, null], 'junk' => ['3abc', null], 'word' => ['abc', null], 'array' => [[1], null],
            'bool true' => [true, null], 'fraction below one' => ['0.5', null],
        ];
    }

    /** @dataProvider texts */
    public function testText(mixed $in, ?string $out): void
    {
        $this->assertSame($out, Values::text($in));
    }

    public static function texts(): array
    {
        return [
            'plain' => ['Bob', 'Bob'], 'trimmed' => ["  Bob \n", 'Bob'], 'empty' => ['', null], 'blank' => [" \t ", null],
            'null' => [null, null], 'int' => [5, '5'], 'array' => [['x'], null], 'bool' => [false, null],
            'inner space kept' => [' a  b ', 'a  b'],
        ];
    }

    /** @dataProvider dates */
    public function testDate(mixed $in, ?string $out): void
    {
        $this->assertSame($out, Values::date($in));
    }

    public static function dates(): array
    {
        return [
            'date' => ['2026-03-04', '2026-03-04'], 'datetime' => ['2026-03-04 10:11:12', '2026-03-04'],
            'iso' => ['2026-03-04T10:11:12', '2026-03-04'], 'zero' => ['0000-00-00', null],
            'zero datetime' => ['0000-00-00 00:00:00', null], 'empty' => ['', null], 'null' => [null, null],
            'impossible' => ['2026-02-30', null], 'leap' => ['2024-02-29', '2024-02-29'], 'not leap' => ['2026-02-29', null],
            'malformed' => ['2026-3-4', null], 'int' => [20260304, null], 'garbage' => ['today', null],
            'five digit day' => ['2026-03-045', null],
        ];
    }

    /** @dataProvider dateTimes */
    public function testDateTime(mixed $in, ?string $out): void
    {
        $this->assertSame($out, Values::dateTime($in));
    }

    public static function dateTimes(): array
    {
        return [
            'space' => ['2026-03-04 10:11:12', '2026-03-04T10:11:12'], 'T' => ['2026-03-04T10:11:12', '2026-03-04T10:11:12'],
            'fraction dropped' => ['2026-03-04 10:11:12.500', '2026-03-04T10:11:12'], 'zero' => ['0000-00-00 00:00:00', null],
            'date only' => ['2026-03-04', null], 'bad hour' => ['2026-03-04 24:00:00', null], 'bad minute' => ['2026-03-04 10:60:00', null],
            'impossible day' => ['2026-02-30 01:00:00', null], 'empty' => ['', null], 'null' => [null, null], 'int' => [5, null],
        ];
    }
}
