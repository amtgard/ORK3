<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner pure rules (planner-design §12.2 ImpPlanPureTest, item
 * cases): ImpPlanItem::dueUtc, readyProblems (shared with the JS through
 * tests/js/fixtures/imp-plan-ready.json) and cleanDetails. No DB.
 */
final class ImpPlanPureTest extends TestCase
{
    public function testItemConstants(): void
    {
        $this->assertSame(['social', 'print', 'press', 'listing', 'newsletter', 'in_person', 'other'], ImpPlanItem::TYPES);
        $this->assertSame(['draft', 'awaiting_ok', 'ready', 'scheduled', 'posted', 'skipped'], ImpPlanItem::POST_STATUSES);
        $this->assertSame(['todo', 'in_progress', 'done', 'skipped'], ImpPlanItem::TASK_STATUSES);
        $this->assertSame(['draft', 'awaiting_ok', 'ready', 'scheduled', 'todo', 'in_progress'], ImpPlanItem::OPEN);
        $this->assertSame(['posted', 'done', 'skipped'], ImpPlanItem::CLOSED);
        $this->assertSame(['posted', 'done'], ImpPlanItem::LOCKED);
        $this->assertSame([160, 5000, 2000, 12, 366, 500], [
            ImpPlanItem::TITLE_MAX, ImpPlanItem::CAPTION_MAX, ImpPlanItem::NOTES_MAX,
            ImpPlanItem::MAX_CHANNELS, ImpPlanItem::RANGE_MAX_DAYS, ImpPlanItem::LIST_MAX,
        ]);
        $this->assertSame([10, 5], [ImpPlanAsset::MAX_IMAGES, ImpPlanAsset::MAX_OTHER]);
    }

    public function testDueUtcAcrossADaylightSavingChangeAndForABadZone(): void
    {
        $this->assertSame('2026-03-08 08:30:00', ImpPlanItem::dueUtc('2026-03-08', true, '03:30', 'America/Chicago', '18:00')['DueUtc']);   // the hour after spring-forward
        $this->assertSame('2026-11-01 05:30:00', ImpPlanItem::dueUtc('2026-10-31', true, '23:30', 'America/Denver', '18:00')['DueUtc']);
        $bad = ImpPlanItem::dueUtc('2026-12-07', true, '19:00', 'Not/AZone', '18:00');
        $this->assertSame('UTC', $bad['Tz']);
        $this->assertSame('2026-12-07 19:00:00', $bad['DueUtc']);
        $this->assertSame('2026-12-08 00:00:00', ImpPlanItem::dueUtc('2026-12-07', false, '', 'America/Chicago', '18:00')['DueUtc']);       // untimed: the default post time
    }

    public function testOverdueIsTheDueTimeWhenTimedAndTheNextLocalMidnightWhenNot(): void
    {
        $timed = ImpPlanItem::dueUtc('2026-12-07', true, '09:15', 'America/New_York', '18:00');
        $this->assertSame('2026-12-07 14:15:00', $timed['DueUtc']);
        $this->assertSame($timed['DueUtc'], $timed['OverdueUtc']);
        $this->assertSame('America/New_York', $timed['Tz']);

        $untimed = ImpPlanItem::dueUtc('2026-12-07', false, '', 'America/Chicago', '18:00');
        $this->assertSame('2026-12-08 06:00:00', $untimed['OverdueUtc'], 'local midnight after the date, in UTC');

        // The local midnight across the autumn change (Nov 1 2026, US).
        $this->assertSame('2026-11-01 05:00:00', ImpPlanItem::dueUtc('2026-10-31', false, '', 'America/Chicago', '18:00')['OverdueUtc']);
        $this->assertSame('2026-11-02 06:00:00', ImpPlanItem::dueUtc('2026-11-01', false, '', 'America/Chicago', '18:00')['OverdueUtc']);

        // An empty zone and a bad default time fall back to UTC and 18:00.
        $r = ImpPlanItem::dueUtc('2026-12-07', false, '', '', 'nope');
        $this->assertSame(['2026-12-07 18:00:00', '2026-12-08 00:00:00', 'UTC'], [$r['DueUtc'], $r['OverdueUtc'], $r['Tz']]);
        // A seconds-carrying default ('18:00:00' from the TIME column) is accepted.
        $this->assertSame('2026-12-07 17:30:00', ImpPlanItem::dueUtc('2026-12-07', false, '', 'UTC', '17:30:00')['DueUtc']);
    }

    public function testReadyProblemsMatchesTheSharedFixture(): void
    {
        $cases = $this->readyFixture();
        $this->assertNotEmpty($cases);
        foreach ($cases as $c) {
            $this->assertSame($c['expected'], ImpPlanItem::readyProblems(...$this->args($c['input'])), $c['name']);
        }
    }

    public function testCleanDetailsDropsUnknownKeysAndNonHttpUrls(): void
    {
        $press = ImpPlanItem::cleanDetails('press', [
            'outlet' => '  The Daily Bugle ',
            'contact' => 'jj@bugle.test',
            'outcome' => 'interested',
            'coverage_url' => 'javascript:alert(1)',
            'quantity' => 40,          // a print key: dropped on a press item
            'evil' => '<script>',
        ]);
        $this->assertSame(['outlet' => 'The Daily Bugle', 'contact' => 'jj@bugle.test', 'outcome' => 'interested'], $press);
        $this->assertSame(
            ['coverage_url' => 'https://bugle.test/amtgard'],
            ImpPlanItem::cleanDetails('press', ['coverage_url' => 'https://bugle.test/amtgard', 'outcome' => 'maybe'])
        );

        $print = ImpPlanItem::cleanDetails('print', [
            'quantity' => '250', 'places' => 'Game stores', 'cost' => '$18', 'format' => 'letter',
            'hang_by' => '2026-12-01', 'venue' => 'meetup',
        ]);
        $this->assertSame(['quantity' => 250, 'places' => 'Game stores', 'cost' => '$18', 'format' => 'letter', 'hang_by' => '2026-12-01'], $print);
        $this->assertSame(['quantity' => 100000], ImpPlanItem::cleanDetails('print', ['quantity' => 9999999, 'hang_by' => '2026-02-30']));
        $this->assertSame(['quantity' => 0], ImpPlanItem::cleanDetails('print', ['quantity' => -5]));
        $this->assertSame([], ImpPlanItem::cleanDetails('print', ['quantity' => 'lots']));

        $listing = ImpPlanItem::cleanDetails('listing', ['venue' => 'meetup', 'venue_name' => 'Meetup', 'link' => 'ftp://x.test/y']);
        $this->assertSame(['venue' => 'meetup', 'venue_name' => 'Meetup'], $listing);
        $this->assertSame([], ImpPlanItem::cleanDetails('listing', ['venue' => 'billboard']));

        $inPerson = ImpPlanItem::cleanDetails('in_person', [
            'place' => 'Library', 'staffing' => 'Two', 'bring' => ['flyers', 'swords', 'signup_sheet', 'flyers'], 'bring_other' => 'Banner',
        ]);
        $this->assertSame(['place' => 'Library', 'staffing' => 'Two', 'bring' => ['flyers', 'signup_sheet'], 'bring_other' => 'Banner'], $inPerson);

        // Keys for every type; type-specific keys dropped from a social post.
        $social = ImpPlanItem::cleanDetails('social', [
            'size' => 'ig_portrait', 'hint' => 'library_upload', 'assign_hint' => 'the photographer', 'outlet' => 'x', 'place' => 'y',
        ]);
        $this->assertSame(['size' => 'ig_portrait', 'hint' => 'library_upload', 'assign_hint' => 'the photographer'], $social);
        $this->assertSame([], ImpPlanItem::cleanDetails('social', ['size' => 'billboard', 'hint' => 'other']));
        $this->assertSame(['size' => ''], ImpPlanItem::cleanDetails('newsletter', ['size' => '']));

        // Clipping, and an unknown type keeps only the shared keys.
        $long = ImpPlanItem::cleanDetails('press', ['outlet' => str_repeat('é', 200)]);
        $this->assertSame(120, mb_strlen($long['outlet']));
        $this->assertSame([], ImpPlanItem::cleanDetails('nope', ['outlet' => 'x']));
        // Non-scalar values are dropped, never cast to "Array".
        $this->assertSame([], ImpPlanItem::cleanDetails('press', ['outlet' => ['a'], 'contact' => null]));
    }

    public function testNextStep(): void
    {
        foreach ($this->readyFixture() as $c) {
            $want = $c['expected'] === [] ? 'ready' : (trim((string) $c['input']['caption']) === '' ? 'caption' : 'image');
            $this->assertSame($want, ImpPlanItem::nextStep('social', 'draft', ...$this->args($c['input'])), $c['name']);
        }
        $this->assertSame('ok', ImpPlanItem::nextStep('social', 'awaiting_ok', '', [], 0, false));
        $this->assertSame('post', ImpPlanItem::nextStep('social', 'scheduled', '', [], 0, false));
        $this->assertSame('do', ImpPlanItem::nextStep('print', 'todo', '', [], 0, false));
        $this->assertSame('', ImpPlanItem::nextStep('social', 'posted', 'x', [], 0, false));
        $this->assertSame('', ImpPlanItem::nextStep('press', 'done', '', [], 0, false));
    }

    /** @return list<array{name:string, input:array, expected:list<string>}> */
    private function readyFixture(): array
    {
        $json = file_get_contents(dirname(__DIR__) . '/js/fixtures/imp-plan-ready.json');
        $this->assertIsString($json);
        $cases = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($cases);
        return $cases;
    }

    /** The fixture's {caption, platforms, usableImages, imageElsewhere} as the static's four arguments. */
    private function args(array $in): array
    {
        return [(string) $in['caption'], (array) $in['platforms'], (int) $in['usableImages'], (bool) $in['imageElsewhere']];
    }
}
