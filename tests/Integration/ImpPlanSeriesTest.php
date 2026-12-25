<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner recurring items (ImpPlanSeries, PL-S3): the repeat rules
 * (shared with ImpPlanCore.occurrences through a JSON fixture), an item that
 * becomes the first occurrence of a series, occurrences made only for the
 * next 30 days and only once (a deleted one is never remade), stopping a
 * series, park-day dates from every ork_parkday recurrence kind, the park-day
 * post two days before each park day, and a deleted park day switching its
 * series off.
 */
final class ImpPlanSeriesTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;
    private int $memberY2 = 0;
    private int $outsider = 0;
    private int $group = 0;
    private string $today = '';

    /** @var list<int> */
    private array $parkdays = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('PLSER K');
        $this->Y = $this->park($this->K, 'PLSER Y');
        $this->Z = $this->park($this->K, 'PLSER Z');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('plseroff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY = $this->player('plsermem', $this->Y, $this->K);
        $this->memberY2 = $this->player('plsermem2', $this->Y, $this->K);
        $this->outsider = $this->player('plserout', $this->Z, $this->K);
        foreach ([$this->memberY, $this->memberY2] as $m) {
            $this->member($this->K, $this->Y, $m);
        }
        $this->group = $this->planChannel($this->K, $this->Y, 'facebook_group', 'PLSER group');
        $this->today = gmdate('Y-m-d');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->parkdays) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'parkday WHERE parkday_id IN (' . implode(',', array_map('intval', $this->parkdays)) . ')');
            }
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // The rule (pure)
    // -----------------------------------------------------------------------

    public function testOccurrencesMatchTheSharedFixture(): void
    {
        $cases = $this->occurrenceFixture();
        $this->assertNotEmpty($cases);
        foreach ($cases as $c) {
            $this->assertSame($c['expected'], ImpPlanSeries::occurrences($c['input']['rule'], $c['input']['from'], $c['input']['to']), $c['name']);
        }
    }

    public function testOccurrencesNamedCases(): void
    {
        $this->assertSame(['2027-01-02', '2027-01-09'], ImpPlanSeries::occurrences(['Rule' => 'weekly', 'Weekday' => 6], '2027-01-01', '2027-01-10'));
        $this->assertSame(['2027-01-07', '2027-01-28'], ImpPlanSeries::occurrences(['Rule' => 'every_n_weeks', 'IntervalWeeks' => 3, 'Weekday' => 4, 'Start' => '2026-12-17'], '2027-01-01', '2027-02-10'));
        $this->assertSame(['2027-02-13'], ImpPlanSeries::occurrences(['Rule' => 'monthly_weekday', 'Weekday' => 6, 'WeekOfMonth' => 2], '2027-02-01', '2027-02-28'));
        $this->assertSame(['2027-04-30'], ImpPlanSeries::occurrences(['Rule' => 'monthly_weekday', 'Weekday' => 5, 'WeekOfMonth' => 5], '2027-04-01', '2027-04-30'));
        $this->assertSame(['2027-02-28'], ImpPlanSeries::occurrences(['Rule' => 'monthly_day', 'MonthDay' => 31], '2027-02-01', '2027-02-28'));
        $this->assertSame(['2027-01-02'], ImpPlanSeries::occurrences(['Rule' => 'weekly', 'Weekday' => '6'], '2027-01-01', '2027-01-08'), 'a digit string is a number');
        $this->assertSame([], ImpPlanSeries::occurrences(['Rule' => 'weekly', 'Weekday' => 6.5], '2027-01-01', '2027-01-08'));
    }

    // -----------------------------------------------------------------------
    // createFromItem
    // -----------------------------------------------------------------------

    public function testCreateFromItemMakesTheItemTheFirstOccurrence(): void
    {
        $first = $this->addDays($this->today, 2);
        $item = $this->createItem($this->memberY, $first, ['Caption' => 'Come fight with us', 'Notes' => 'Bring loaners', 'Time' => '18:30', 'Tz' => 'America/Chicago']);

        $r = $this->seriesAs($this->memberY)->createFromItem($item, ['Rule' => 'weekly']);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $seriesId = (int) $r['SeriesId'];
        $this->assertGreaterThan(0, $seriesId);

        $s = $this->seriesRowOf($seriesId);
        $this->assertSame('weekly', $s['rule']);
        $this->assertSame($this->isoWeekday($first), (int) $s['weekday'], 'Weekday defaults to the item\'s');
        $this->assertSame($first, $s['start_date']);
        $this->assertSame($this->addDays($first, 366), $s['until_date'], 'Until defaults to a year');
        $this->assertSame($this->memberY, (int) $s['created_by']);
        $tpl = json_decode((string) $s['template'], true);
        foreach (['Type', 'Title', 'Caption', 'Notes', 'Details', 'ChannelIds', 'AssigneeId', 'CampaignId', 'HasTime', 'Time', 'Tz', 'Private'] as $key) {
            $this->assertArrayHasKey($key, $tpl, $key);
        }
        $this->assertSame([$this->group], $tpl['ChannelIds']);

        $this->assertSame($seriesId, (int) $this->scalar('SELECT imp_plan_series_id FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ' . $item));
        $occ = $this->occurrences($seriesId);
        $this->assertSame($item, $occ[$first], 'The item is the first occurrence.');

        // Every other weekly date in the next 30 days became its own item.
        $expected = array_values(array_filter(
            ImpPlanSeries::occurrences(['Rule' => 'weekly', 'Weekday' => $this->isoWeekday($first), 'Start' => $first], $this->today, $this->addDays($this->today, 30)),
            fn (string $d): bool => $d !== $first
        ));
        $this->assertSame(count($expected), (int) $r['Created']);
        $this->assertSame(array_merge([$first], $expected), array_keys($occ));
        foreach ($expected as $d) {
            $made = $this->itemRow($occ[$d]);
            $this->assertSame($d, $made['plan_date']);
            $this->assertSame('Weekly practice', $made['title']);
            $this->assertSame('Come fight with us', $made['caption']);
            $this->assertSame('Bring loaners', $made['notes']);
            $this->assertSame('draft', $made['status']);
            $this->assertSame(1, (int) $made['has_time']);
            $this->assertSame('18:30:00', $made['plan_time']);
            $this->assertSame('America/Chicago', $made['tz']);
            $this->assertSame($seriesId, (int) $made['imp_plan_series_id']);
            $this->assertSame($this->memberY, (int) $made['created_by']);
            $this->assertSame((string) $this->group, (string) $this->scalar('SELECT GROUP_CONCAT(imp_plan_channel_id) FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ' . $occ[$d]));
        }
    }

    public function testCreateFromItemRules(): void
    {
        $first = $this->addDays($this->today, 3);
        $item = $this->createItem($this->memberY, $first);
        $s = $this->seriesAs($this->memberY);

        $this->assertSame(1, $s->createFromItem($item, ['Rule' => 'yearly'])['Status']);
        $this->assertSame(1, $s->createFromItem($item, ['Rule' => 'every_n_weeks', 'IntervalWeeks' => 13])['Status']);
        $this->assertSame(1, $s->createFromItem($item, ['Rule' => 'weekly', 'Weekday' => 8])['Status']);
        $this->assertSame(1, $s->createFromItem($item, ['Rule' => 'weekly', 'Until' => $this->addDays($first, 367)])['Status'], 'At most a year');
        $this->assertSame(1, $s->createFromItem($item, ['Rule' => 'weekly', 'Until' => $this->addDays($first, -1)])['Status']);
        $this->assertSame(1, $s->createFromItem($item, ['Rule' => 'weekly', 'Until' => 'soon'])['Status']);
        $this->assertSame(3, $this->seriesAs($this->outsider)->createFromItem($item, ['Rule' => 'weekly'])['Status'], 'No role at the scope');
        $this->assertSame(1, $s->createFromItem(99999999, ['Rule' => 'weekly'])['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_series WHERE kingdom_id = ' . $this->K));

        $r = $s->createFromItem($item, ['Rule' => 'monthly_weekday', 'Until' => $this->addDays($first, 90)]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->seriesRowOf((int) $r['SeriesId']);
        $this->assertSame((int) ceil((int) substr($first, 8, 2) / 7), (int) $row['week_of_month'], 'Week of month defaults to the item\'s');
        $this->assertSame($this->addDays($first, 90), $row['until_date']);
        $this->assertSame(1, $s->createFromItem($item, ['Rule' => 'weekly'])['Status'], 'An item repeats once');
    }

    // -----------------------------------------------------------------------
    // materialize
    // -----------------------------------------------------------------------

    public function testMaterializeMakesTheNextThirtyDaysOnceAndNeverRemakesADeletedOne(): void
    {
        $first = $this->addDays($this->today, 1);
        $item = $this->createItem($this->memberY, $first);
        $r = $this->seriesAs($this->memberY)->createFromItem($item, ['Rule' => 'weekly']);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $seriesId = (int) $r['SeriesId'];
        $this->assertGreaterThan(0, (int) $r['Created']);
        $horizon = $this->addDays($this->today, ImpPlanSeries::HORIZON_DAYS);
        foreach (array_keys($this->occurrences($seriesId)) as $d) {
            $this->assertLessThanOrEqual($horizon, $d, 'Only the next 30 days');
        }

        // A second pass (another page load, another member) makes nothing.
        $again = $this->seriesAs($this->memberY2)->materialize($this->K, $this->Y);
        $this->assertSame(0, $again['Status']);
        $this->assertSame(0, $again['Created']);

        // Delete one made occurrence: it is not made again.
        $occ = $this->occurrences($seriesId);
        $dates = array_keys($occ);
        $gone = $dates[1];
        $items = new ImpPlanItem();
        $items->setActor($this->memberY);
        $this->assertSame(0, $items->delete($occ[$gone])['Status']);
        $this->assertSame(0, $this->seriesAs($this->memberY)->materialize($this->K, $this->Y)['Created']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_series_id = {$seriesId} AND plan_date = '{$gone}'"));

        // A week later one more week comes within reach, once.
        $later = $this->addDays($this->today, 7) . ' 12:00:00';
        $this->assertSame(1, $this->seriesAs($this->memberY)->materialize($this->K, $this->Y, $later)['Created']);
        $this->assertSame(0, $this->seriesAs($this->memberY)->materialize($this->K, $this->Y, $later)['Created']);
        $this->assertSame(count($dates) + 1, count($this->occurrences($seriesId)));
    }

    public function testMaterializeNeedsARoleAndIgnoresOtherScopes(): void
    {
        $item = $this->createItem($this->memberY, $this->addDays($this->today, 1));
        $seriesId = (int) $this->seriesAs($this->memberY)->createFromItem($item, ['Rule' => 'weekly'])['SeriesId'];
        $this->assertSame(3, $this->seriesAs($this->outsider)->materialize($this->K, $this->Y)['Status']);
        $this->member($this->K, $this->Z, $this->outsider);
        $this->assertSame(0, $this->seriesAs($this->outsider)->materialize($this->K, $this->Z, $this->addDays($this->today, 14) . ' 00:00:00')['Created']);
        $this->assertGreaterThan(0, count($this->occurrences($seriesId)));
    }

    public function testATemplateThatNoLongerValidatesStillMakesItems(): void
    {
        $first = $this->addDays($this->today, 1);
        $item = $this->createItem($this->memberY, $first, ['AssigneeId' => $this->memberY2]);
        $seriesId = (int) $this->seriesAs($this->memberY)->createFromItem($item, ['Rule' => 'weekly', 'Until' => $first])['SeriesId'];
        $this->assertGreaterThan(0, $seriesId);
        // Widen the series and take the assignee's role away: the next items are made unassigned.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_series SET until_date = '" . $this->addDays($first, 60) . "' WHERE imp_plan_series_id = {$seriesId}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_member WHERE mundane_id = ' . $this->memberY2);
        $made = $this->seriesAs($this->memberY)->materialize($this->K, $this->Y)['Created'];
        $this->assertGreaterThan(0, $made);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_series_id = {$seriesId} AND imp_plan_item_id <> {$item} AND assignee_id <> 0"));
    }

    // -----------------------------------------------------------------------
    // stop and listing
    // -----------------------------------------------------------------------

    public function testStop(): void
    {
        $item = $this->createItem($this->memberY, $this->addDays($this->today, 1));
        $seriesId = (int) $this->seriesAs($this->memberY)->createFromItem($item, ['Rule' => 'weekly'])['SeriesId'];
        $made = count($this->occurrences($seriesId));

        $this->assertSame(3, $this->seriesAs($this->memberY2)->stop($seriesId)['Status'], 'Another member cannot stop it');
        $this->assertSame(3, $this->seriesAs($this->outsider)->stop($seriesId)['Status']);
        $this->assertSame(1, $this->seriesAs($this->memberY)->stop(99999999)['Status']);
        $this->assertSame(0, $this->seriesAs($this->yOfficer)->stop($seriesId)['Status'], 'A manager can');
        $this->assertSame(0, (int) $this->seriesRowOf($seriesId)['active']);
        $this->assertSame(0, $this->seriesAs($this->memberY)->stop($seriesId)['Status'], 'Stopping twice is fine');

        $this->assertSame(0, $this->seriesAs($this->memberY)->materialize($this->K, $this->Y, $this->addDays($this->today, 21) . ' 00:00:00')['Created']);
        $this->assertSame($made, count($this->occurrences($seriesId)), 'Items already made stay');
        $this->assertSame($made, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_series_id = {$seriesId}"));
    }

    public function testCreatorCanStop(): void
    {
        $item = $this->createItem($this->memberY, $this->addDays($this->today, 1));
        $seriesId = (int) $this->seriesAs($this->memberY)->createFromItem($item, ['Rule' => 'weekly'])['SeriesId'];
        $this->assertSame(0, $this->seriesAs($this->memberY)->stop($seriesId)['Status']);
        $this->assertSame(0, (int) $this->seriesRowOf($seriesId)['active']);
    }

    public function testListing(): void
    {
        $item = $this->createItem($this->memberY, $this->addDays($this->today, 1), ['Private' => true]);
        $seriesId = (int) $this->seriesAs($this->memberY)->createFromItem($item, ['Rule' => 'every_n_weeks', 'IntervalWeeks' => 2])['SeriesId'];

        $mine = $this->seriesAs($this->memberY)->listing($this->K, $this->Y);
        $this->assertSame(0, $mine['Status']);
        $this->assertCount(1, $mine['Series']);
        $row = $mine['Series'][0];
        $this->assertSame($seriesId, $row['SeriesId']);
        $this->assertSame('every_n_weeks', $row['Rule']);
        $this->assertSame(2, $row['IntervalWeeks']);
        $this->assertSame('Weekly practice', $row['Title']);
        $this->assertTrue($row['Active']);
        $this->assertTrue($row['CanStop']);
        $this->assertCount(3, $row['NextDates']);
        $this->assertSame(14, (int) ((strtotime($row['NextDates'][1]) - strtotime($row['NextDates'][0])) / 86400));

        $other = $this->seriesAs($this->memberY2)->listing($this->K, $this->Y)['Series'][0];
        $this->assertSame('Weekly practice', $other['Title'], 'Exact-scope team sees a private series');
        $this->assertFalse($other['CanStop']);

        // A kingdom officer climbs into the park but is not its exact team.
        $kOfficer = $this->player('plserkoff', $this->Y, $this->K);
        $this->officer($kOfficer, AUTH_KINGDOM, $this->K);
        $k = $this->seriesAs($kOfficer)->listing($this->K, $this->Y)['Series'][0];
        $this->assertSame('Private item', $k['Title']);
        $this->assertTrue($k['CanStop'], 'Managers can stop');

        $this->assertSame(3, $this->seriesAs($this->outsider)->listing($this->K, $this->Y)['Status']);
    }

    // -----------------------------------------------------------------------
    // Park days
    // -----------------------------------------------------------------------

    public function testParkDayDatesFromEachRecurrenceKind(): void
    {
        $weekly = $this->parkday($this->Y, 'weekly', 'Saturday', ['time' => '11:00:00']);
        $everyX = $this->parkday($this->Y, 'every-x-weeks', 'Thursday', ['week_interval' => 2, 'start_date' => '2026-12-24', 'purpose' => 'fighter-practice']);
        $wom = $this->parkday($this->Y, 'week-of-month', 'Sunday', ['week_of_month' => 2, 'purpose' => 'arts-day']);
        $last = $this->parkday($this->Y, 'week-of-month', 'Friday', ['week_of_month' => 5, 'description' => 'last friday']);
        $monthly = $this->parkday($this->Y, 'monthly', 'None', ['month_day' => 31, 'purpose' => 'other']);
        $this->parkday($this->Z, 'weekly', 'Saturday');   // another park

        $got = $this->seriesAs($this->outsider)->parkDayDates($this->Y, '2027-02-01', '2027-02-28');
        $byDay = [];
        foreach ($got as $g) {
            $byDay[$g['ParkdayId']][] = $g['Date'];
        }
        $this->assertSame(['2027-02-06', '2027-02-13', '2027-02-20', '2027-02-27'], $byDay[$weekly]);
        $this->assertSame(['2027-02-04', '2027-02-18'], $byDay[$everyX]);
        $this->assertSame(['2027-02-14'], $byDay[$wom]);
        $this->assertArrayNotHasKey($last, $byDay, 'February 2027 has no fifth Friday');
        $this->assertArrayNotHasKey($monthly, $byDay, 'February 2027 has no 31st');
        $this->assertCount(3, $byDay, 'Only this park');
        $jan = [];
        foreach ($this->seriesAs($this->outsider)->parkDayDates($this->Y, '2027-01-01', '2027-01-31') as $g) {
            $jan[$g['ParkdayId']][] = $g['Date'];
        }
        $this->assertSame(['2027-01-29'], $jan[$last]);
        $this->assertSame(['2027-01-31'], $jan[$monthly]);

        $dates = array_column($got, 'Date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates, 'Soonest first');
        $first = $got[0];
        $this->assertSame(['ParkdayId', 'Date', 'Time', 'Purpose'], array_keys($first));
        $sat = array_values(array_filter($got, fn (array $g): bool => $g['ParkdayId'] === $weekly))[0];
        $this->assertSame('11:00', $sat['Time']);
        $this->assertSame('Park day', $sat['Purpose']);

        $this->assertSame([], $this->seriesAs($this->outsider)->parkDayDates($this->Y, '2027-02-28', '2027-02-01'));
        $this->assertSame([], $this->seriesAs($this->outsider)->parkDayDates($this->Y, '2027-01-01', '2028-06-01'), 'At most a year');
        $this->assertSame([], $this->seriesAs($this->outsider)->parkDayDates($this->Y, 'nope', '2027-02-01'));
    }

    public function testCreateForParkDayItemsAreDatedTwoDaysBefore(): void
    {
        $pd = $this->parkday($this->Y, 'weekly', 'Saturday');
        $r = $this->seriesAs($this->memberY)->createForParkDay($this->K, $this->Y, $pd, [$this->group], 'America/Chicago');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $seriesId = (int) $r['SeriesId'];
        $s = $this->seriesRowOf($seriesId);
        $this->assertSame($pd, (int) $s['parkday_id']);
        $this->assertSame(2, (int) $s['lead_days']);
        $this->assertSame($this->addDays($this->today, 366), $s['until_date']);

        $occ = $this->occurrences($seriesId);
        $this->assertSame((int) $r['Created'], count($occ));
        $this->assertGreaterThanOrEqual(3, count($occ));
        $parkName = (string) $this->scalar('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->Y);
        foreach ($occ as $date => $itemId) {
            $this->assertSame(6, $this->isoWeekday($date), 'Occurrences are the Saturdays');
            $made = $this->itemRow($itemId);
            $this->assertSame($this->addDays($date, -2), $made['plan_date'], 'Two days before');
            $this->assertGreaterThanOrEqual($this->today, $made['plan_date']);
            $this->assertSame('See you at ' . $parkName . ' Saturday', $made['title']);
            $this->assertSame('social', $made['type']);
            $this->assertSame('parkday.1', $made['template_key']);
            $this->assertSame('America/Chicago', $made['tz']);
            $this->assertSame((string) $this->group, (string) $this->scalar('SELECT GROUP_CONCAT(imp_plan_channel_id) FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ' . $itemId));
        }

        $this->assertSame(1, $this->seriesAs($this->memberY)->createForParkDay($this->K, $this->Y, $pd, [], '')['Status'], 'One active series per park day');
        // A year on, the first one has run out: it no longer reads as active, and a new one can start.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_series SET until_date = CURDATE() - INTERVAL 2 DAY WHERE parkday_id = {$pd}");
        $this->assertNotContains(true, array_column($this->seriesAs($this->memberY)->listing($this->K, $this->Y)['Series'], 'Active'));
        $this->assertSame(0, $this->seriesAs($this->memberY)->createForParkDay($this->K, $this->Y, $pd, [], '')['Status'], 'An ended series does not block a new one');
        $this->assertSame(0, $this->seriesAs($this->memberY)->materialize($this->K, $this->Y)['Created']);
    }

    public function testCreateForParkDayRefusals(): void
    {
        $pd = $this->parkday($this->Y, 'weekly', 'Saturday');
        $zDay = $this->parkday($this->Z, 'weekly', 'Sunday');
        $other = $this->planChannel($this->K, $this->Z, 'facebook_group', 'PLSER Z group');
        $s = $this->seriesAs($this->memberY);
        $this->assertSame(3, $this->seriesAs($this->outsider)->createForParkDay($this->K, $this->Y, $pd, [], '')['Status']);
        $this->assertSame(1, $s->createForParkDay($this->K, $this->Y, $zDay, [], '')['Status'], 'Another park\'s park day');
        $this->assertSame(1, $s->createForParkDay($this->K, $this->Y, 99999999, [], '')['Status']);
        $this->assertSame(1, $s->createForParkDay($this->K, $this->Y, $pd, [$other], '')['Status'], 'Another scope\'s channel');
        $this->assertSame(1, $s->createForParkDay($this->K, $this->Y, $pd, ['x'], '')['Status']);
        $admin = $this->player('plseradm', $this->Y, $this->K);
        $this->officer($admin, AUTH_KINGDOM, $this->K);
        $this->assertSame(1, $this->seriesAs($admin)->createForParkDay($this->K, 0, $pd, [], '')['Status'], 'Park scopes only');
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_series WHERE kingdom_id = ' . $this->K));
    }

    public function testADeletedParkDayDeactivatesTheSeries(): void
    {
        $pd = $this->parkday($this->Y, 'weekly', 'Wednesday');
        $seriesId = (int) $this->seriesAs($this->memberY)->createForParkDay($this->K, $this->Y, $pd, [], '')['SeriesId'];
        $made = count($this->occurrences($seriesId));
        $this->assertGreaterThan(0, $made);

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'parkday WHERE parkday_id = ' . $pd);
        $this->assertSame(0, $this->seriesAs($this->memberY)->materialize($this->K, $this->Y, $this->addDays($this->today, 14) . ' 00:00:00')['Created']);
        $this->assertSame(0, (int) $this->seriesRowOf($seriesId)['active']);
        $this->assertSame($made, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_series_id = {$seriesId}"), 'Made items stay');
    }

    public function testAParkDaySeriesFollowsItsParkDayRule(): void
    {
        $pd = $this->parkday($this->Y, 'weekly', 'Saturday');
        $seriesId = (int) $this->seriesAs($this->memberY)->createForParkDay($this->K, $this->Y, $pd, [], '')['SeriesId'];
        $before = count($this->occurrences($seriesId));
        // The park moves to Sundays: the next pass makes Sunday posts.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "parkday SET week_day = 'Sunday' WHERE parkday_id = {$pd}");
        $made = $this->seriesAs($this->memberY)->materialize($this->K, $this->Y)['Created'];
        $this->assertGreaterThan(0, $made);
        $sundays = array_filter(array_keys($this->occurrences($seriesId)), fn (string $d): bool => $this->isoWeekday($d) === 7);
        $this->assertCount($made, $sundays);
        $this->assertSame($before + $made, count($this->occurrences($seriesId)));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function seriesAs(int $uid): ImpPlanSeries
    {
        $s = new ImpPlanSeries();
        $s->setActor($uid);
        return $s;
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare('INSERT IGNORE INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
                              VALUES (?, ?, ?, 'member', 0, NOW())")->execute([$k, $p, $uid]);
    }

    /** A real item through ImpPlanItem::create at Y with the group channel. */
    private function createItem(int $actor, string $date, array $extra = []): int
    {
        $items = new ImpPlanItem();
        $items->setActor($actor);
        $r = $items->create($this->K, $this->Y, $extra + ['Title' => 'Weekly practice', 'Date' => $date, 'ChannelIds' => [$this->group]]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['ItemId'];
    }

    public function testAPostAboutAParkDayStartsWrittenAndDue(): void
    {
        $pd = $this->parkday($this->Y, 'weekly', 'Saturday', ['city' => 'Marshton']);
        $a = new ImpPlanAnchor();
        $a->setActor($this->memberY);
        // 2026-12-05 and 2026-12-12 are Saturdays.
        $post = $a->parkdayPost($this->K, $this->Y, $pd, '2026-12-12', '2026-12-01');
        $this->assertNotNull($post);
        $this->assertSame('2026-12-10', $post['Date'], 'two days before');
        $this->assertStringContainsString('Saturday', $post['Title']);
        $this->assertStringContainsString('Saturday, December 12', $post['Caption']);
        $this->assertDoesNotMatchRegularExpression('/[\\[\\]{}]/', $post['Caption']);
        $this->assertSame('2026-12-11', $a->parkdayPost($this->K, $this->Y, $pd, '2026-12-12', '2026-12-11')['Date'], 'never before today');
        $this->assertNotSame($post['Caption'], str_replace('December 5', 'December 12', $a->parkdayPost($this->K, $this->Y, $pd, '2026-12-05', '2026-12-01')['Caption']));
        $this->assertNull($a->parkdayPost($this->K, $this->Y, $pd, '2026-12-11', '2026-12-01'), 'not a park day');
        $this->assertNull($a->parkdayPost($this->K, $this->Y, $pd + 1000000, '2026-12-12', '2026-12-01'));
    }

    private function parkday(int $parkId, string $recurrence, string $weekDay, array $cols = []): int
    {
        $row = $cols + [
            'park_id' => $parkId,
            'recurrence' => $recurrence,
            'week_of_month' => 0,
            'week_day' => $weekDay,
            'month_day' => 0,
            'time' => '10:00:00',
            'purpose' => 'park-day',
            'description' => 'PLSER ' . bin2hex(random_bytes(3)),
            'address' => '', 'city' => '', 'province' => '', 'postal_code' => '', 'google_geocode' => '',
            'latitude' => 0, 'longitude' => 0, 'location' => '', 'map_url' => '', 'location_url' => '',
        ];
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'parkday (' . implode(', ', array_keys($row)) . ')
             VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
        return $this->parkdays[] = (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, int> occurrence date => item id, by date */
    private function occurrences(int $seriesId): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT occurrence_date, imp_plan_item_id FROM ' . DB_PREFIX . "imp_plan_series_occurrence
                                     WHERE imp_plan_series_id = {$seriesId} ORDER BY occurrence_date")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['occurrence_date']] = (int) $r['imp_plan_item_id'];
        }
        return $out;
    }

    private function seriesRowOf(int $id): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'imp_plan_series WHERE imp_plan_series_id = ' . $id)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function itemRow(int $id): array
    {
        return $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ' . $id)->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function addDays(string $date, int $n): string
    {
        return gmdate('Y-m-d', strtotime($date . ' 00:00:00 UTC') + $n * 86400);
    }

    private function isoWeekday(string $date): int
    {
        return (int) gmdate('N', strtotime($date . ' 00:00:00 UTC'));
    }

    /** @return list<array{name:string, input:array, expected:list<string>}> */
    private function occurrenceFixture(): array
    {
        $json = file_get_contents(dirname(__DIR__) . '/js/fixtures/imp-plan-occurrences.json');
        $this->assertNotFalse($json);
        $cases = json_decode((string) $json, true);
        $this->assertIsArray($cases);
        return $cases;
    }
}
