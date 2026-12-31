<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

/** Which occurrence an Event Mode link without one opens: running, then next, then latest past. */
final class EventModePickOccurrenceTest extends TestCase
{
    private const PAST = ['DetailId' => 1, 'Start' => '2026-10-01 09:00:00', 'End' => '2026-10-02 16:00:00'];
    private const OLDER = ['DetailId' => 2, 'Start' => '2026-09-01 09:00:00', 'End' => '2026-09-02 16:00:00'];
    private const LIVE = ['DetailId' => 3, 'Start' => '2026-12-18 09:00:00', 'End' => '2026-12-20 16:00:00'];
    private const NEXT = ['DetailId' => 4, 'Start' => '2027-01-18 09:00:00', 'End' => '2027-01-18 16:00:00'];
    private const LATER = ['DetailId' => 5, 'Start' => '2027-02-18 09:00:00', 'End' => '2027-02-18 16:00:00'];

    /** @dataProvider cases */
    public function testPick(array $list, string $now, int $want): void
    {
        $this->assertSame($want, EventMode::PickOccurrence($list, $now));
        $this->assertSame($want, EventMode::PickOccurrence(array_reverse($list), $now));
    }

    public static function cases(): array
    {
        $all = [self::LATER, self::PAST, self::LIVE, self::NEXT, self::OLDER];
        return [
            'running beats upcoming' => [$all, '2026-12-19 10:00', 3],
            'the 5am tail still runs' => [$all, '2026-12-21 01:00', 3],
            'later the same first morning' => [$all, '2026-12-18 07:00', 3],
            'next when none runs' => [$all, '2026-12-25 10:00', 4],
            'latest past when none is ahead' => [[self::OLDER, self::PAST], '2026-12-25 10:00', 1],
            'no dates at all' => [[['DetailId' => 9, 'Start' => '0000-00-00 00:00:00', 'End' => '']], '2026-12-25 10:00', 9],
            'none' => [[], '2026-12-25 10:00', 0],
        ];
    }
}
