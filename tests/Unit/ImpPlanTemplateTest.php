<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Promotion timeline templates (planner-design §4.4, §5.6). Pure: no DB.
 */
final class ImpPlanTemplateTest extends TestCase
{
    /** The §4.4 table: key => [offset, type, title, channels, size, kingdom_only, ask_share, time, hint, assign_hint, details]. */
    private const TABLE = [
        'major.1'   => [-56, 'social', 'Save the date: {event}', 'feed+discord', 'ig_portrait', false, false, '', '', '', []],
        'major.2'   => [-56, 'listing', 'Create the Facebook event for {event}', 'none', 'fb_event', false, false, '', '', '', ['venue' => 'facebook_event']],
        'major.3'   => [-42, 'print', 'Flyer for parks and game stores', 'none', '', false, false, '', '', '', []],
        'major.4'   => [-28, 'social', 'Details: site, cost, what to bring', 'feed', 'ig_portrait', false, false, '', '', '', []],
        'major.5'   => [-21, 'social', 'Ask parks to share {event}', 'feed', 'ig_portrait', true, true, '', '', '', []],
        'major.6'   => [-14, 'social', 'Rides and carpools', 'feed+discord', 'landscape', false, false, '', '', '', []],
        'major.7'   => [-7, 'social', 'What to bring', 'feed+story', 'story', false, false, '', '', '', []],
        'major.8'   => [-1, 'social', 'Tomorrow!', 'story', 'story', false, false, '', '', '', []],
        'major.9'   => [0, 'social', 'Live from {event}', 'story', 'story', false, false, '10:00', '', 'the photographer', []],
        'major.10'  => [2, 'social', 'Thank you + photo recap', 'feed', '', false, false, '', 'library_upload', '', []],
        'major.11'  => [7, 'social', 'Court and results recap', 'feed', '', true, false, '', '', '', []],
        'day.1'     => [-21, 'social', 'Announce {event}', 'feed+discord', 'ig_portrait', false, false, '', '', '', []],
        'day.2'     => [-21, 'listing', 'Create the Facebook event', 'none', 'fb_event', false, false, '', '', '', ['venue' => 'facebook_event']],
        'day.3'     => [-7, 'social', 'Reminder: {event} is coming up', 'feed+discord', '', false, false, '', '', '', []],
        'day.4'     => [-1, 'social', 'Tomorrow!', 'story', 'story', false, false, '', '', '', []],
        'day.5'     => [2, 'social', 'Thank you + photos', 'feed', '', false, false, '', 'library_upload', '', []],
        'meeting.1' => [-14, 'newsletter', 'Notice: {event}', 'none', '', false, false, '', '', '', []],
        'meeting.2' => [-14, 'social', 'Notice: {event}', 'feed+discord', '', false, false, '', '', '', []],
        'meeting.3' => [-2, 'social', 'Reminder: {event}', 'discord', '', false, false, '', '', '', []],
        'demo.1'    => [-21, 'print', 'Flyers for {place}', 'none', '', false, false, '', '', '', []],
        'demo.2'    => [-14, 'listing', 'List on community calendars', 'none', '', false, false, '', '', '', ['venue' => 'community_calendar']],
        'demo.3'    => [-7, 'social', 'Come find us at {place}', 'feed+discord', 'ig_portrait', false, false, '', '', '', []],
        'demo.4'    => [0, 'in_person', 'Demo kit: loaner gear, flyers, sign-up sheet', 'none', '', false, false, '', '', '', ['bring' => ['flyers', 'loaner_gear', 'signup_sheet']]],
        'demo.5'    => [3, 'social', 'Welcome, new players', 'feed', '', false, false, '', '', '', []],
        'parkday.1' => [-2, 'social', 'See you at {park} {weekday}', 'feed+discord', 'ig_square', false, false, '', '', '', []],
    ];

    public function testEveryTemplateRowOfTheDesignTableExists(): void
    {
        $byKey = [];
        foreach (ImpPlanTemplate::TEMPLATES as $group => $rows) {
            $this->assertArrayHasKey($group, ImpPlanTemplate::LABELS);
            foreach ($rows as $row) {
                $this->assertStringStartsWith($group . '.', $row['key']);
                $byKey[$row['key']] = $row;
            }
        }
        $this->assertSame(array_keys(self::TABLE), array_keys($byKey));
        foreach (self::TABLE as $key => [$offset, $type, $title, $channels, $size, $kOnly, $ask, $time, $hint, $assign, $details]) {
            $row = $byKey[$key];
            $this->assertSame($offset, $row['offset'], $key);
            $this->assertSame($type, $row['type'], $key);
            $this->assertSame($title, $row['title'], $key);
            $this->assertSame($channels, $row['channels'], $key);
            $this->assertSame($size, $row['size'], $key);
            $this->assertSame($kOnly, $row['kingdom_only'], $key);
            $this->assertSame($ask, $row['ask_share'], $key);
            $this->assertSame($time, $row['time'], $key);
            $this->assertSame($hint, $row['hint'], $key);
            $this->assertSame($assign, $row['assign_hint'], $key);
            $this->assertSame($details, $row['details'] ?? [], $key);
        }
    }

    public function testLabels(): void
    {
        $this->assertSame(
            ['major' => 'Major event', 'day' => 'Day event', 'meeting' => 'Meeting / Althing', 'demo' => 'Demo / recruitment', 'parkday' => 'Park day'],
            ImpPlanTemplate::LABELS
        );
        $this->assertSame(array_keys(ImpPlanTemplate::LABELS), array_keys(ImpPlanTemplate::TEMPLATES));
    }

    /** @return array<string, array> the rows of $template planned on $today, by key */
    private static function planned(string $template, string $start, string $end, string $today): array
    {
        return array_column(ImpPlanTemplate::schedule(ImpPlanTemplate::rows($template, true), $start, $end, $today), null, 'key');
    }

    public function testAPlanMadeInGoodTimeKeepsEveryOffset(): void
    {
        $rows = self::planned('major', '2027-03-06', '2027-03-06', '2027-01-01');
        foreach (ImpPlanTemplate::rows('major', true) as $r) {
            $this->assertSame(gmdate('Y-m-d', strtotime('2027-03-06 UTC') + $r['offset'] * 86400), $rows[$r['key']]['date'], $r['key']);
            $this->assertSame([false, false, false], [$rows[$r['key']]['late'], $rows[$r['key']]['past'], $rows[$r['key']]['crowded']]);
        }
    }

    public function testThreeWeeksOutTheAnnouncementIsDueTodayAndComesFirst(): void
    {
        $rows = self::planned('major', '2027-01-15', '2027-01-17', '2026-12-25');
        $this->assertSame([
            'major.1' => '2026-12-25', 'major.2' => '2026-12-25', 'major.3' => '2026-12-26', 'major.4' => '2026-12-29',
            'major.6' => '2027-01-01', 'major.7' => '2027-01-08', 'major.8' => '2027-01-14', 'major.9' => '2027-01-15', 'major.10' => '2027-01-19',
        ], array_map(static fn (array $r): string => $r['date'], $rows));
        $this->assertSame([], array_filter(array_column($rows, 'past')));
        $this->assertSame('Announce {event}', ImpPlanTemplate::titlePattern($rows['major.1'], $rows['major.1']['late']));
        $this->assertSame('Save the date: {event}', ImpPlanTemplate::titlePattern($rows['major.1'], false));
    }

    public function testACloseEventKeepsOnlyWhatStillHelps(): void
    {
        // Six days out: announce and list it today; no flyer, no reminder squeezed in beside them.
        $rows = self::planned('major', '2027-01-15', '2027-01-15', '2027-01-09');
        $this->assertSame(['2027-01-09', '2027-01-09'], [$rows['major.1']['date'], $rows['major.2']['date']]);
        $this->assertTrue($rows['major.3']['past'], 'too late to hang flyers');
        // The one free gap takes one of the late posts, never two.
        $this->assertLessThanOrEqual(1, count(array_filter([$rows['major.4'], $rows['major.6'], $rows['major.7']], static fn (array $r): bool => !$r['past'])));
        // The day before: the announcement takes the day, the Tomorrow story is left for the user to tick.
        $rows = self::planned('day', '2027-01-15', '2027-01-15', '2027-01-14');
        $this->assertTrue($rows['day.4']['crowded']);
        $this->assertFalse($rows['day.1']['past']);
        // Once it has begun, nothing moves up.
        $rows = self::planned('day', '2027-01-15', '2027-01-15', '2027-01-15');
        $this->assertTrue($rows['day.1']['past']);
        $this->assertSame('2027-01-17', $rows['day.5']['date']);
    }

    public function testOffsetLabel(): void
    {
        $this->assertSame('8 weeks before', ImpPlanTemplate::offsetLabel(-56));
        $this->assertSame('10 days before', ImpPlanTemplate::offsetLabel(-10));
        $this->assertSame('3 days before', ImpPlanTemplate::offsetLabel(-3));
        $this->assertSame('1 day before', ImpPlanTemplate::offsetLabel(-1));
        $this->assertSame('1 week before', ImpPlanTemplate::offsetLabel(-7));
        $this->assertSame('Day of', ImpPlanTemplate::offsetLabel(0));
        $this->assertSame('1 day after', ImpPlanTemplate::offsetLabel(1));
        $this->assertSame('2 days after', ImpPlanTemplate::offsetLabel(2));
        $this->assertSame('1 week after', ImpPlanTemplate::offsetLabel(7));
        $this->assertSame('2 weeks after', ImpPlanTemplate::offsetLabel(14));
    }

    public function testTitleFillsVariables(): void
    {
        $this->assertSame('Save the date: Spring War', ImpPlanTemplate::title('Save the date: {event}', ['event' => 'Spring War']));
        $this->assertSame('See you at Dragon Park Saturday', ImpPlanTemplate::title('See you at {park} {weekday}', ['park' => 'Dragon Park', 'weekday' => 'Saturday']));
        $this->assertSame('Reminder: Midreign next Saturday', ImpPlanTemplate::title('Reminder: {event} next {weekday}', ['event' => 'Midreign', 'weekday' => 'Saturday']));
        $this->assertSame('Flyers for the library', ImpPlanTemplate::title('Flyers for {place}', ['place' => 'the library']));
    }

    public function testTitleAppendsTheEventNameWhenThePatternLacksIt(): void
    {
        $this->assertSame('Tomorrow! · Midreign', ImpPlanTemplate::title('Tomorrow!', ['event' => 'Midreign']));
        $this->assertSame('Save the date · Spring War', ImpPlanTemplate::title('Save the date', ['event' => 'Spring War']));
        $this->assertSame('Tomorrow!', ImpPlanTemplate::title('Tomorrow!', []));
        $this->assertSame('Tomorrow!', ImpPlanTemplate::title('Tomorrow!', ['event' => '  ']));
    }

    public function testTitleDropsMissingVariablesAndClipsTo160(): void
    {
        $this->assertSame('Flyers for', ImpPlanTemplate::title('Flyers for {place}', []));
        $long = ImpPlanTemplate::title('Live from {event}', ['event' => str_repeat('é', 300)]);
        $this->assertSame(160, mb_strlen($long));
        $this->assertStringStartsWith('Live from é', $long);
    }

    public function testKingdomOnlyRowsAreDroppedForParks(): void
    {
        $this->assertLessThan(count(ImpPlanTemplate::rows('major', false)), count(ImpPlanTemplate::rows('major', true)));
        $parkKeys = array_column(ImpPlanTemplate::rows('major', true), 'key');
        $this->assertNotContains('major.5', $parkKeys);
        $this->assertNotContains('major.11', $parkKeys);
        $this->assertCount(9, $parkKeys);
        $this->assertCount(11, ImpPlanTemplate::rows('major', false));
    }

    public function testRowsAreCompleteAndUnknownKeysAreEmpty(): void
    {
        $this->assertSame([], ImpPlanTemplate::rows('nope', false));
        $this->assertSame([], ImpPlanTemplate::rows('', true));
        foreach (array_keys(ImpPlanTemplate::LABELS) as $key) {
            foreach (ImpPlanTemplate::rows($key, false) as $row) {
                foreach (['key', 'offset', 'time', 'type', 'title', 'channels', 'size', 'kingdom_only', 'ask_share', 'hint', 'assign_hint', 'details'] as $field) {
                    $this->assertArrayHasKey($field, $row, $row['key'] . ' ' . $field);
                }
                $this->assertIsArray($row['details']);
            }
        }
        $this->assertSame(['venue' => 'facebook_event'], ImpPlanTemplate::rows('day', true)[1]['details']);
    }

    public function testPickByTypeAndLength(): void
    {
        $this->assertSame('major', ImpPlanTemplate::pick('', true));
        $this->assertSame('day', ImpPlanTemplate::pick('', false));
        foreach (['Coronation', 'Midreign', 'Endreign', 'Crown Qualifications', 'Interkingdom Event', 'Weaponmaster', 'Warmaster', 'Dragonmaster'] as $t) {
            $this->assertSame('major', ImpPlanTemplate::pick($t, false), $t);
        }
        $this->assertSame('major', ImpPlanTemplate::pick('  midreign ', false));
        $this->assertSame('meeting', ImpPlanTemplate::pick('Meeting', false));
        $this->assertSame('meeting', ImpPlanTemplate::pick('Althing', true));
        $this->assertSame('day', ImpPlanTemplate::pick('Feast', false));
        $this->assertSame('major', ImpPlanTemplate::pick('Feast', true));
    }

    private static function channels(): array
    {
        return [
            ['ChannelId' => 1, 'Platform' => 'facebook_page'],
            ['ChannelId' => 2, 'Platform' => 'facebook_group'],
            ['ChannelId' => 3, 'Platform' => 'instagram'],
            ['ChannelId' => 4, 'Platform' => 'x'],
            ['ChannelId' => 5, 'Platform' => 'tiktok'],
            ['ChannelId' => 6, 'Platform' => 'discord'],
            ['ChannelId' => 7, 'Platform' => 'website'],
            ['ChannelId' => 8, 'Platform' => 'instagram', 'Active' => false],
        ];
    }

    public function testResolveChannelsPerHint(): void
    {
        $c = self::channels();
        $this->assertSame([1, 2, 3, 4], ImpPlanTemplate::resolveChannels('feed', $c));
        $this->assertSame([1, 3, 5], ImpPlanTemplate::resolveChannels('story', $c));
        $this->assertSame([6], ImpPlanTemplate::resolveChannels('discord', $c));
        $this->assertSame([2], ImpPlanTemplate::resolveChannels('group', $c));
        $this->assertSame([1, 2, 3, 4, 6], ImpPlanTemplate::resolveChannels('feed+discord', $c));
        $this->assertSame([1, 2, 3, 4, 5], ImpPlanTemplate::resolveChannels('feed+story', $c));
        $this->assertSame([], ImpPlanTemplate::resolveChannels('none', $c));
        $this->assertSame([], ImpPlanTemplate::resolveChannels('', $c));
        $this->assertSame([], ImpPlanTemplate::resolveChannels('bogus', $c));
        $this->assertSame([], ImpPlanTemplate::resolveChannels('feed', []));
    }

    public function testEveryTemplateHintResolves(): void
    {
        foreach (ImpPlanTemplate::TEMPLATES as $rows) {
            foreach ($rows as $row) {
                $ids = ImpPlanTemplate::resolveChannels($row['channels'], self::channels());
                if ($row['channels'] === 'none') {
                    $this->assertSame([], $ids, $row['key']);
                } else {
                    $this->assertNotEmpty($ids, $row['key']);
                }
            }
        }
    }
}
