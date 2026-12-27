<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner campaigns (ImpPlanCampaign, planner-design §5.5, spec
 * PL-M9): save with validation and no silent overwrite, counts, channel mix,
 * gaps, the retro note only after the end, Copy campaign, delete that keeps
 * the items, listing, calendar bands and read-only access from an ancestor
 * scope, and the results the ORK already knows (PL-S9): attendance at the
 * linked events and first-time players, counts only.
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z. A K officer, a Y officer,
 * a member at K, two members at Y, a member at Z and an outsider.
 */
final class ImpPlanCampaignTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $kOfficer = 0;
    private int $yOfficer = 0;
    private int $memberK = 0;
    private int $memberY = 0;
    private int $member2Y = 0;
    private int $memberZ = 0;
    private int $outsider = 0;
    /** Attendance rows this test wrote (removed in tearDown). @var list<int> */
    private array $attendance = [];
    /** Set when this test turned IMP on for Amtgard (row 0), so tearDown removes it. */
    private bool $amtgardEnabledHere = false;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('cmpK');
        $this->Y = $this->park($this->K, 'cmpY');
        $this->Z = $this->park($this->K, 'cmpZ');
        $this->impEnable($this->K);

        $this->kOfficer = $this->player('cmpKOff', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K);
        $this->yOfficer = $this->player('cmpYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberK = $this->player('cmpKMem', $this->Y, $this->K);
        $this->impMember($this->K, 0, $this->memberK);
        $this->memberY = $this->player('cmpYMem', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->member2Y = $this->player('cmpYMem2', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->member2Y);
        $this->memberZ = $this->player('cmpZMem', $this->Z, $this->K);
        $this->impMember($this->K, $this->Z, $this->memberZ);
        $this->outsider = $this->player('cmpOut', $this->Z, $this->K);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->attendance !== []) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'attendance WHERE attendance_id IN (' . implode(',', $this->attendance) . ')');
            }
            if ($this->amtgardEnabledHere) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0');
            }
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // gaps (pure)
    // -----------------------------------------------------------------------

    public function testGapsFindEveryStretchOfSevenQuietDays(): void
    {
        $this->assertSame([['from' => '2026-12-02', 'to' => '2026-12-09', 'days' => 8]], ImpPlanCampaign::gaps('2026-12-01', '2026-12-12', ['2026-12-01', '2026-12-10', '2026-12-12']));
        $this->assertSame([], ImpPlanCampaign::gaps('2026-12-01', '2026-12-07', ['2026-12-01', '2026-12-07']));
    }

    public function testGapsAtBothEndsIgnoreOutsideDatesAndHonourMin(): void
    {
        // Nothing planned: the whole range is one gap.
        $this->assertSame([['from' => '2026-12-01', 'to' => '2026-12-10', 'days' => 10]], ImpPlanCampaign::gaps('2026-12-01', '2026-12-10', []));
        // Dates outside the range and duplicates don't matter; a trailing run counts.
        $this->assertSame(
            [['from' => '2026-12-01', 'to' => '2026-12-07', 'days' => 7], ['from' => '2026-12-09', 'to' => '2026-12-20', 'days' => 12]],
            ImpPlanCampaign::gaps('2026-12-01', '2026-12-20', ['2026-11-30', '2026-12-08', '2026-12-08', '2026-12-21'])
        );
        // A shorter minimum.
        $this->assertSame(
            [['from' => '2026-12-02', 'to' => '2026-12-04', 'days' => 3]],
            ImpPlanCampaign::gaps('2026-12-01', '2026-12-06', ['2026-12-01', '2026-12-05', '2026-12-06'], 3)
        );
        // Bad input: no gaps.
        $this->assertSame([], ImpPlanCampaign::gaps('2026-12-10', '2026-12-01', []));
        $this->assertSame([], ImpPlanCampaign::gaps('nope', '2026-12-01', []));
    }

    // -----------------------------------------------------------------------
    // save
    // -----------------------------------------------------------------------

    public function testSaveCreatesAndValidates(): void
    {
        $c = $this->as($this->memberY);
        [, $ownDetail] = $this->planEvent($this->K, $this->Y, 'Spring War', '2026-04-10', '2026-04-12');
        [, $siblingDetail] = $this->planEvent($this->K, $this->Z, 'Z Feast', '2026-04-10', '2026-04-10');

        $base = ['Name' => 'Spring recruitment', 'StartDate' => '2026-04-01', 'EndDate' => '2026-04-30'];
        $bad = [
            'blank name' => ['Name' => '   '] + $base,
            'end before start' => ['EndDate' => '2026-03-31'] + $base,
            'span over a year' => ['EndDate' => '2027-04-03'] + $base,
            'bad date' => ['StartDate' => '2026-02-30'] + $base,
            'bad color' => ['Color' => 'red'] + $base,
            'bad hashtag' => ['Hashtags' => ['ok', 'not ok']] + $base,
            'too many hashtags' => ['Hashtags' => array_map(static fn (int $i): string => 'tag' . $i, range(1, 11))] + $base,
            'negative target' => ['TargetValue' => -1] + $base,
            'owner without access' => ['OwnerId' => $this->outsider] + $base,
            'event of a sibling park' => ['EventDetailIds' => [$siblingDetail]] + $base,
            'too many events' => ['EventDetailIds' => range(1, 21)] + $base,
        ];
        foreach ($bad as $name => $in) {
            $this->assertSame(1, $c->save($this->K, $this->Y, $in)['Status'], $name);
        }

        $r = $c->save($this->K, $this->Y, $base + [
            'Goal' => 'Bring 15 new players to park days in April',
            'TargetValue' => 15,
            'TargetUnit' => 'new players',
            'Color' => '#AA3311',
            'Hashtags' => ['#Amtgard', 'SpringWar', 'amtgard'],
            'OwnerId' => $this->member2Y,
            'EventDetailIds' => [$ownDetail],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Version']);
        $row = $this->campaignRow($r['CampaignId']);
        $this->assertSame([(string) $this->K, (string) $this->Y], [(string) $row['kingdom_id'], (string) $row['park_id']]);
        $this->assertSame('Spring recruitment', $row['name']);
        $this->assertSame('#aa3311', $row['color']);
        $this->assertSame('Amtgard SpringWar', $row['hashtags']);       // '#' dropped, duplicates (any case) once
        $this->assertSame((string) $this->member2Y, (string) $row['owner_id']);
        $this->assertSame('', $row['retro_note']);
        $this->assertNull($row['result_at']);
        $this->assertSame(1, $this->logRows('campaign', $r['CampaignId'], 'campaign_create'));
        $this->assertSame([$ownDetail], $this->linkedDetails($r['CampaignId']));

        // Default color is the house navy.
        $d = $c->save($this->K, $this->Y, ['Name' => 'Plain'] + $base);
        $this->assertSame('#14285a', $this->campaignRow($d['CampaignId'])['color']);

        // Outsiders and members of a sibling park are refused.
        $this->assertSame(3, $this->as($this->outsider)->save($this->K, $this->Y, $base)['Status']);
        $this->assertSame(3, $this->as($this->memberZ)->save($this->K, $this->Y, $base)['Status']);
    }

    public function testUpdateHasNoSilentOverwrite(): void
    {
        $id = $this->as($this->memberY)->save($this->K, $this->Y, ['Name' => 'Original', 'StartDate' => '2026-04-01', 'EndDate' => '2026-04-30'])['CampaignId'];
        $u = $this->as($this->memberY)->save($this->K, $this->Y, ['CampaignId' => $id, 'Name' => 'Theirs'], 1);
        $this->assertSame([0, 2], [$u['Status'], $u['Version']]);
        $this->assertSame('2026-04-30', $this->campaignRow($id)['end_date']);   // absent keys keep their value

        $r = $this->as($this->member2Y)->save($this->K, $this->Y, ['CampaignId' => $id, 'Name' => 'Mine'], 1);
        $this->assertSame([1, true], [$r['Status'], $r['Conflict']]);
        $this->assertSame(2, $r['Version']);
        $this->assertStringContainsString('cmpYMem', $r['By']);
        $this->assertSame('Theirs', $this->campaignRow($id)['name']);

        $f = $this->as($this->member2Y)->save($this->K, $this->Y, ['CampaignId' => $id, 'Name' => 'Mine'], 1, true);
        $this->assertSame([0, 3], [$f['Status'], $f['Version']]);
        $this->assertSame('Mine', $this->campaignRow($id)['name']);
        $this->assertSame(2, $this->logRows('campaign', $id, 'campaign_update'));

        // A campaign of another scope can't be saved through this one.
        $this->assertSame(1, $this->as($this->kOfficer)->save($this->K, $this->Z, ['CampaignId' => $id, 'Name' => 'X'], 3)['Status']);
    }

    // -----------------------------------------------------------------------
    // get: counts, channel mix, gaps
    // -----------------------------------------------------------------------

    public function testCountsAndChannelMix(): void
    {
        $id = $this->campaign('Spring recruitment', '2026-12-01', '2026-12-20');
        $fb = $this->planChannel($this->K, $this->Y, 'facebook_group', 'Y Facebook');
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Instagram');
        $statuses = ['draft', 'ready', 'posted', 'posted', 'skipped'];
        $posts = [];
        foreach ($statuses as $i => $st) {
            $item = $this->planItem($this->K, $this->Y, $this->memberY, [
                'title' => 'Post ' . $i, 'status' => $st, 'plan_date' => '2026-12-0' . ($i + 1), 'imp_plan_campaign_id' => $id,
            ]);
            $posts[] = $item;
            $this->link($item, $fb);
            if ($i < 2) {
                $this->link($item, $ig);
            }
        }
        // Post 0 has a usable image; Post 1's image places a photo that is gone.
        $this->imageAsset($posts[0]);
        $gone = $this->imageAsset($posts[1]);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES ({$gone}, 999999999)");
        $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'print', 'title' => 'Flyers', 'status' => 'done', 'plan_date' => '2026-12-08', 'imp_plan_campaign_id' => $id]);
        $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'press', 'title' => 'Pitch', 'status' => 'todo', 'plan_date' => '2026-12-09', 'imp_plan_campaign_id' => $id]);
        $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Not in it', 'plan_date' => '2026-12-09']);

        $g = $this->as($this->memberY)->get($id, '2026-12-05 12:00:00');
        $this->assertSame(0, $g['Status'], (string) $g['Error']);
        $this->assertSame('edit', $g['Access']);
        $c = $g['Campaign'];
        $this->assertSame(['Planned' => 7, 'Posted' => 3, 'Skipped' => 1, 'Open' => 3], $c['Counts']);
        $this->assertSame(
            [['ChannelId' => $fb, 'Name' => 'Y Facebook', 'Platform' => 'facebook_group', 'Count' => 5],
             ['ChannelId' => $ig, 'Name' => 'Y Instagram', 'Platform' => 'instagram', 'Count' => 2]],
            $c['ChannelMix']
        );
        $this->assertCount(7, $c['Items']);
        $this->assertSame('Post 0', $c['Items'][0]['Title']);
        // Full §5.3 chips: the past-due flag, the scope token and the image indicator.
        $first = $c['Items'][0];
        $this->assertTrue($first['PastDue']);                            // draft, due 2026-12-01, now the 5th
        $this->assertFalse($c['Items'][2]['PastDue']);                   // posted is never past due
        $this->assertSame(ImpAccess::scopeToken($this->K, $this->Y), $first['Token']);
        $this->assertTrue($first['HasImage']);
        $this->assertFalse($c['Items'][1]['HasImage']);                  // its photo is gone
        $this->assertSame(['Y Facebook', 'Y Instagram'], $first['ChannelNames']);
        $this->assertSame($id, $first['CampaignId']);
        // The same chip, key for key, as the calendar's.
        $items = new ImpPlanItem();
        $items->setActor($this->memberY);
        $cal = $items->calendar($this->K, $this->Y, '2026-12-01', '2026-12-20', ['now' => '2026-12-05 12:00:00']);
        $this->assertSame(0, $cal['Status'], (string) ($cal['Error'] ?? ''));
        $calById = array_column($cal['Items'], null, 'ItemId');
        foreach ($c['Items'] as $chip) {
            $this->assertSame($calById[$chip['ItemId']], $chip, 'chip ' . $chip['ItemId']);
        }
        $this->assertSame(ImpAccess::scopeToken($this->K, $this->Y), $c['Token']);
        // Planned on 1..4, 8, 9 (the skipped item on the 5th doesn't fill a day; 5..7 is too short): 10..20 is quiet.
        $this->assertSame([['From' => '2026-12-10', 'To' => '2026-12-20', 'Days' => 11]], $c['Gaps']);
        $this->assertFalse($c['RetroDue']);
        $this->assertFalse($c['CanDelete']);                             // memberY did not create it (the fixture did)
        $this->assertTrue($this->as($this->yOfficer)->get($id)['Campaign']['CanDelete']);
    }

    public function testGapsSkipSkippedItems(): void
    {
        $id = $this->campaign('Quiet', '2026-12-01', '2026-12-16');
        $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-01', 'imp_plan_campaign_id' => $id]);
        $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-05', 'status' => 'skipped', 'imp_plan_campaign_id' => $id]);
        $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-16', 'imp_plan_campaign_id' => $id]);
        $gaps = $this->as($this->memberY)->get($id)['Campaign']['Gaps'];
        $this->assertSame([['From' => '2026-12-02', 'To' => '2026-12-15', 'Days' => 14]], $gaps);
    }

    // -----------------------------------------------------------------------
    // retro
    // -----------------------------------------------------------------------

    public function testRetroOnlyAfterTheEnd(): void
    {
        $running = $this->campaign('Running', $this->day(-2), $this->day(5));
        $ended = $this->campaign('Ended', $this->day(-20), $this->day(-1));
        $c = $this->as($this->memberY);

        $this->assertSame(1, $c->saveRetro($running, 'Went well', null)['Status']);
        $this->assertFalse($c->get($running)['Campaign']['RetroDue']);
        $this->assertTrue($c->get($ended)['Campaign']['RetroDue']);
        $this->assertTrue($c->get($running, $this->day(6) . ' 00:00:01')['Campaign']['RetroDue']);   // tomorrow-after-the-end
        $this->assertFalse($c->get($running, $this->day(5) . ' 23:59:59')['Campaign']['RetroDue']);  // the last day itself

        $this->assertSame(1, $c->saveRetro($ended, '', null)['Status']);                     // nothing to save
        $this->assertSame(1, $c->saveRetro($ended, 'x', -3)['Status']);                      // negative result
        $this->assertSame(3, $this->as($this->outsider)->saveRetro($ended, 'Went well', 40)['Status']);
        $this->assertSame(3, $this->as($this->memberK)->saveRetro($ended, 'Went well', 40)['Status']);   // ancestor reads only

        // A note without a result leaves the result unset.
        $this->assertSame(0, $c->saveRetro($ended, 'Fliers worked; Discord did not', null)['Status']);
        $row = $this->campaignRow($ended);
        $this->assertSame('Fliers worked; Discord did not', $row['retro_note']);
        $this->assertNull($row['result_at']);
        $this->assertFalse($c->get($ended)['Campaign']['RetroDue']);

        $r = $c->saveRetro($ended, 'Went well', 40);
        $this->assertSame(0, $r['Status']);
        $row = $this->campaignRow($ended);
        $this->assertSame(['Went well', '40'], [$row['retro_note'], (string) $row['result_value']]);
        $this->assertNotNull($row['result_at']);
        $g = $c->get($ended)['Campaign'];
        $this->assertSame([40, 'Went well'], [$g['ResultValue'], $g['RetroNote']]);
        $this->assertSame(2, $this->logRows('campaign', $ended, 'campaign_retro'));
        $this->assertSame(3, (int) $row['version']);

        // A result-only save (empty note) keeps the note saved earlier.
        $this->assertSame(0, $c->saveRetro($ended, '   ', 55)['Status']);
        $row = $this->campaignRow($ended);
        $this->assertSame(['Went well', '55', 4], [$row['retro_note'], (string) $row['result_value'], (int) $row['version']]);
    }

    // -----------------------------------------------------------------------
    // copy
    // -----------------------------------------------------------------------

    public function testCopyReDatesItemsByOffsetDropsEventLinksAndCarriesTheRetroNote(): void
    {
        [$eventId, $detailId] = $this->planEvent($this->K, $this->Y, 'Coronation 2026', '2026-03-14', '2026-03-15');
        $src = $this->campaign('Coronation', '2026-03-01', '2026-03-15', ['retro_note' => 'Start the flyers earlier', 'goal' => 'Fill the hall', 'hashtags' => 'Coronation', 'owner_id' => $this->memberY]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'imp_plan_campaign_event (imp_plan_campaign_id, event_calendardetail_id, event_id) VALUES (?, ?, ?)')
            ->execute([$src, $detailId, $eventId]);
        $fb = $this->planChannel($this->K, $this->Y, 'facebook_group', 'Y Facebook');
        $a = $this->planItem($this->K, $this->Y, $this->memberY, [
            'title' => 'Save the date', 'status' => 'posted', 'plan_date' => '2026-03-04', 'caption' => 'Come!',
            'imp_plan_campaign_id' => $src, 'event_id' => $eventId, 'event_calendardetail_id' => $detailId,
            'anchor_date' => '2026-03-14', 'anchor_offset_days' => -10, 'anchor_name' => 'Coronation 2026',
            'assignee_id' => $this->member2Y,
        ]);
        $this->link($a, $fb, 'posted');
        $this->planItem($this->K, $this->Y, $this->memberY, [
            'type' => 'print', 'title' => 'Flyers', 'status' => 'done', 'plan_date' => '2026-03-01',
            'imp_plan_campaign_id' => $src, 'assignee_id' => $this->outsider,
        ]);
        $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Not in it', 'plan_date' => '2026-03-05']);

        $this->assertSame(1, $this->as($this->memberY)->copy($src, '2027-02-30')['Status']);
        $this->assertSame(3, $this->as($this->memberZ)->copy($src, '2027-03-01')['Status']);

        $r = $this->as($this->member2Y)->copy($src, '2027-02-28');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(2, $r['Items']);
        $this->assertSame('Start the flyers earlier', $r['RetroNote']);
        $new = $this->campaignRow($r['CampaignId']);
        $this->assertSame(['Coronation (copy)', '2027-02-28', '2027-03-14'], [$new['name'], $new['start_date'], $new['end_date']]);
        $this->assertSame([(string) $src, 'Fill the hall', 'Coronation', ''], [(string) $new['copied_from_id'], $new['goal'], $new['hashtags'], $new['retro_note']]);
        $this->assertSame((string) $this->memberY, (string) $new['owner_id']);
        $this->assertSame([], $this->linkedDetails($r['CampaignId']));    // the new year's event is a different occurrence

        $items = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_campaign_id = ' . (int) $r['CampaignId'] . ' ORDER BY plan_date')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $items);
        [$flyers, $save] = $items;
        $this->assertSame(['Flyers', '2027-02-28', 'todo', '0'], [$flyers['title'], $flyers['plan_date'], $flyers['status'], (string) $flyers['assignee_id']]);
        $this->assertSame(['Save the date', '2027-03-03', 'draft', 'Come!'], [$save['title'], $save['plan_date'], $save['status'], $save['caption']]);
        $this->assertSame((string) $this->member2Y, (string) $save['assignee_id']);   // still has access
        $this->assertSame(['0', '0', '1000-01-01', ''], [(string) $save['event_id'], (string) $save['event_calendardetail_id'], $save['anchor_date'], $save['anchor_name']]);
        $this->assertSame((string) $this->member2Y, (string) $save['created_by']);
        $this->assertNotSame('1000-01-01 00:00:00', $save['due_utc']);
        $states = $this->pdo->query('SELECT imp_plan_channel_id, state FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ' . (int) $save['imp_plan_item_id'])->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame([$fb => 'pending'], array_map('strval', $states));

        // The new campaign remembers where it came from.
        $g = $this->as($this->memberY)->get($r['CampaignId'])['Campaign'];
        $this->assertSame([$src, 'Coronation', 'Start the flyers earlier'], [$g['CopiedFromId'], $g['CopiedFromName'], $g['CopiedFromRetro']]);
        $this->assertSame(1, $this->logRows('campaign', $r['CampaignId'], 'campaign_create'));

        // A chosen name wins.
        $n = $this->as($this->memberY)->copy($src, '2028-03-01', 'Coronation 2028');
        $this->assertSame('Coronation 2028', $this->campaignRow($n['CampaignId'])['name']);
    }

    public function testCopySkipsPrivateItemsTheCopierCantOpen(): void
    {
        $src = $this->campaign('Knighting', '2026-05-01', '2026-05-10');
        $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Public', 'plan_date' => '2026-05-02', 'imp_plan_campaign_id' => $src]);
        $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Surprise', 'plan_date' => '2026-05-03', 'is_private' => 1, 'imp_plan_campaign_id' => $src]);

        // A kingdom officer manages Y by climbed authority but is not Y's exact team.
        $r = $this->as($this->kOfficer)->copy($src, '2027-05-01');
        $this->assertSame([0, 1, 1], [$r['Status'], $r['Items'], $r['Skipped']]);
        // Y's own member is the exact team.
        $r2 = $this->as($this->member2Y)->copy($src, '2028-05-01');
        $this->assertSame([2, 0], [$r2['Items'], $r2['Skipped']]);
    }

    // -----------------------------------------------------------------------
    // delete
    // -----------------------------------------------------------------------

    public function testDeleteUnlinksItemsButKeepsThem(): void
    {
        [$eventId, $detailId] = $this->planEvent($this->K, $this->Y, 'Spring War', '2026-04-10', '2026-04-12');
        $id = $this->as($this->memberY)->save($this->K, $this->Y, ['Name' => 'Spring', 'StartDate' => '2026-04-01', 'EndDate' => '2026-04-30', 'EventDetailIds' => [$detailId]])['CampaignId'];
        $i1 = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-04-02', 'imp_plan_campaign_id' => $id]);
        $i2 = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-04-03', 'imp_plan_campaign_id' => $id]);

        $this->assertSame(3, $this->as($this->member2Y)->delete($id)['Status']);      // not the creator, not an officer
        $this->assertSame(3, $this->as($this->memberK)->delete($id)['Status']);       // ancestor reads only
        $this->assertSame(0, $this->as($this->memberY)->delete($id)['Status']);       // the creator
        $this->assertNull($this->campaignRowOrNull($id));
        $this->assertSame([], $this->linkedDetails($id));
        foreach ([$i1, $i2] as $item) {
            $this->assertSame('0', (string) $this->pdo->query('SELECT imp_plan_campaign_id FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_item_id = {$item}")->fetchColumn());
        }
        $this->assertSame(1, $this->logRows('campaign', $id, 'campaign_delete'));
        $this->assertSame(1, $this->as($this->memberY)->delete($id)['Status']);       // already gone

        // An officer may delete anyone's.
        $o = $this->as($this->memberY)->save($this->K, $this->Y, ['Name' => 'Other', 'StartDate' => '2026-04-01', 'EndDate' => '2026-04-30'])['CampaignId'];
        $this->assertSame(0, $this->as($this->kOfficer)->delete($o)['Status']);
        unset($eventId);
    }

    // -----------------------------------------------------------------------
    // access
    // -----------------------------------------------------------------------

    public function testAnAncestorReadsButDoesNotEdit(): void
    {
        $id = $this->as($this->memberY)->save($this->K, $this->Y, ['Name' => 'Park push', 'StartDate' => '2026-04-01', 'EndDate' => '2026-04-30'])['CampaignId'];
        $fb = $this->planChannel($this->K, $this->Y, 'facebook_group', 'Y Facebook');
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Instagram');
        $this->link($this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Open', 'plan_date' => '2026-04-02', 'imp_plan_campaign_id' => $id]), $fb);
        $this->link($this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Surprise knighting', 'status' => 'posted', 'plan_date' => '2026-04-03', 'is_private' => 1, 'imp_plan_campaign_id' => $id]), $ig);
        $token = ImpAccess::scopeToken($this->K, $this->Y);

        $g = $this->as($this->memberK)->get($id);
        $this->assertSame(0, $g['Status'], (string) $g['Error']);
        $this->assertSame('read', $g['Access']);
        $this->assertFalse($g['Campaign']['CanDelete']);
        $this->assertSame('Open', $g['Campaign']['Items'][0]['Title']);
        $scopeName = $g['Campaign']['Items'][0]['ScopeName'];
        $this->assertNotSame('', $scopeName);
        $this->assertSame(['Private' => true, 'Date' => '2026-04-03', 'Token' => $token, 'ScopeName' => $scopeName], $g['Campaign']['Items'][1]);
        // The private item counts in Planned only: its status and channels stay with its team.
        $this->assertSame(['Planned' => 2, 'Posted' => 0, 'Skipped' => 0, 'Open' => 1], $g['Campaign']['Counts']);
        $this->assertSame([$fb], array_column($g['Campaign']['ChannelMix'], 'ChannelId'));
        // A kingdom officer edits by climbed authority but is not Y's exact team: the same.
        $o = $this->as($this->kOfficer)->get($id)['Campaign'];
        $this->assertSame(['Planned' => 2, 'Posted' => 0, 'Skipped' => 0, 'Open' => 1], $o['Counts']);
        $this->assertSame(['Planned' => 2, 'Posted' => 0, 'Skipped' => 0, 'Open' => 1], $this->campaignCounts($this->kOfficer, $id));

        // The park's own member sees the private item in full, and counts it.
        $team = $this->as($this->member2Y)->get($id)['Campaign'];
        $this->assertSame('Surprise knighting', $team['Items'][1]['Title']);
        $this->assertSame(['Planned' => 2, 'Posted' => 1, 'Skipped' => 0, 'Open' => 1], $team['Counts']);
        $this->assertSame([$fb, $ig], array_column($team['ChannelMix'], 'ChannelId'));
        $this->assertSame(['Planned' => 2, 'Posted' => 1, 'Skipped' => 0, 'Open' => 1], $this->campaignCounts($this->member2Y, $id));

        $this->assertSame(3, $this->as($this->memberK)->save($this->K, $this->Y, ['CampaignId' => $id, 'Name' => 'Mine'], 1)['Status']);
        $this->assertSame(3, $this->as($this->memberZ)->save($this->K, $this->Y, ['CampaignId' => $id, 'Name' => 'Mine'], 1)['Status']);
        $this->assertSame(3, $this->as($this->memberZ)->get($id)['Status']);
        $this->assertSame(3, $this->as($this->outsider)->get($id)['Status']);
        $this->assertSame(3, $this->as($this->memberK)->copy($id, '2027-04-01')['Status']);
        $this->assertSame(1, $this->as($this->memberY)->get(999999999)['Status']);

        // A kingdom officer is a manager of the park: edit.
        $this->assertSame('edit', $this->as($this->kOfficer)->get($id)['Access']);
    }

    // -----------------------------------------------------------------------
    // listing and bands
    // -----------------------------------------------------------------------

    public function testListingOrdersRunningUpcomingEndedAndBandsOverlap(): void
    {
        $now = '2026-06-15 12:00:00';
        $old = $this->campaign('Old', '2026-01-01', '2026-01-31');
        $recent = $this->campaign('Recent', '2026-05-01', '2026-05-31', ['retro_note' => 'Done']);
        $run = $this->campaign('Running', '2026-06-01', '2026-06-30');
        $soon = $this->campaign('Soon', '2026-07-01', '2026-07-31');
        $later = $this->campaign('Later', '2026-09-01', '2026-09-30');
        $this->campaign('Other park', '2026-06-01', '2026-06-30', [], $this->Z);
        $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-06-02', 'status' => 'posted', 'imp_plan_campaign_id' => $run]);

        $l = $this->as($this->memberY)->listing($this->K, $this->Y, $now);
        $this->assertSame(0, $l['Status']);
        $this->assertSame([$run, $soon, $later, $recent, $old], array_column($l['Campaigns'], 'CampaignId'));
        $this->assertSame(['running', 'upcoming', 'upcoming', 'ended', 'ended'], array_column($l['Campaigns'], 'State'));
        $this->assertSame([false, false, false, false, true], array_column($l['Campaigns'], 'RetroDue'));
        $this->assertSame(['Planned' => 1, 'Posted' => 1, 'Skipped' => 0, 'Open' => 0], $l['Campaigns'][0]['Counts']);
        $this->assertSame(3, $this->as($this->outsider)->listing($this->K, $this->Y, $now)['Status']);

        $b = $this->as($this->memberY)->bands($this->K, $this->Y, '2026-05-31', '2026-07-01');
        $this->assertSame(0, $b['Status']);
        $this->assertSame([$recent, $run, $soon], array_column($b['Bands'], 'CampaignId'));
        $this->assertSame(['CampaignId', 'Name', 'Color', 'StartDate', 'EndDate'], array_keys($b['Bands'][0]));
        $this->assertSame(1, $this->as($this->memberY)->bands($this->K, $this->Y, '2026-07-01', '2026-05-31')['Status']);
        $this->assertSame(3, $this->as($this->memberZ)->bands($this->K, $this->Y, '2026-05-31', '2026-07-01')['Status']);
    }

    // -----------------------------------------------------------------------
    // results (PL-S9)
    // -----------------------------------------------------------------------

    public function testResultsUseOnlyWhatTheOrkKnows(): void
    {
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Y Spring Feast', '2026-03-14 10:00:00', '2026-03-14 18:00:00');
        [, $otherDetail] = $this->planEvent($this->K, $this->Z, 'Z Feast', '2026-03-21', '2026-03-21');
        $id = $this->campaign('Spring push', '2026-03-01', '2026-03-31');
        $this->linkEvent($id, $event, $detail);

        $first = $this->player('cmpRes1', $this->Y, $this->K);      // first ever: in range at Y
        $back = $this->player('cmpRes2', $this->Y, $this->K);       // came before the range (at Z)
        $atFeast = $this->player('cmpRes3', $this->Y, $this->K);    // first ever: at the linked event
        $lastYear = $this->player('cmpRes4', $this->Y, $this->K);   // first ever a year earlier
        $elsewhere = $this->player('cmpRes5', $this->Z, $this->K);  // first ever, at Z
        $this->attend($first, '2026-03-05', $this->K, $this->Y);
        $this->attend($first, '2026-03-14', $this->K, $this->Y, $event, $detail);
        $this->attend($back, '2025-12-01', $this->K, $this->Z);
        $this->attend($back, '2026-03-14', $this->K, $this->Y, $event, $detail);
        $this->attend($atFeast, '2026-03-14', $this->K, $this->Y, $event, $detail);
        $this->attend($lastYear, '2025-03-10', $this->K, $this->Y);
        $this->attend($lastYear, '2026-03-10', $this->K, $this->Y);
        $this->attend($elsewhere, '2026-03-06', $this->K, $this->Z);
        $this->attend($elsewhere, '2026-03-21', $this->K, $this->Z, 0, $otherDetail);   // not a linked event

        $r = $this->as($this->memberY)->results($id, '2026-04-15 12:00:00');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertTrue($r['Started']);
        $this->assertSame(3, $r['Attendance'], 'players signed in at the linked event');
        $this->assertSame(2, $r['FirstTimers'], 'first-ever attendance at Y inside the range');
        $this->assertSame(1, $r['FirstTimersLastYear'], 'the same range a year earlier');
        $this->assertSame('2026-03-31', $r['Through']);
        $this->assertSame(
            ['Status', 'Error', 'Started', 'Attendance', 'FirstTimers', 'FirstTimersLastYear', 'Through'],
            array_keys($r),
            'counts only: no per-person data'
        );

        // Part-way through: counted to today.
        $mid = $this->as($this->memberY)->results($id, '2026-03-07 09:00:00');
        $this->assertSame('2026-03-07', $mid['Through']);
        $this->assertSame(1, $mid['FirstTimers']);
        $this->assertSame(0, $mid['FirstTimersLastYear']);
        // Not started (today is not after the start): nothing yet.
        $before = $this->as($this->memberY)->results($id, '2026-03-01 23:00:00');
        $this->assertSame(0, $before['Status']);
        $this->assertFalse($before['Started']);
        $this->assertNull($before['Attendance']);
        $this->assertNull($before['FirstTimers']);
        $this->assertNull($before['FirstTimersLastYear']);

        // A kingdom campaign counts first-timers anywhere in the kingdom.
        $kId = $this->campaign('Kingdom push', '2026-03-01', '2026-03-31', [], 0);
        $k = $this->as($this->memberK)->results($kId, '2026-04-15 12:00:00');
        $this->assertSame(0, $k['Status'], (string) ($k['Error'] ?? ''));
        $this->assertNull($k['Attendance'], 'no linked events');
        $this->assertSame(3, $k['FirstTimers']);
        $this->assertSame(1, $k['FirstTimersLastYear']);

        // An ancestor reads the park's results; outsiders and other parks do not.
        $this->assertSame(2, $this->as($this->memberK)->results($id, '2026-04-15 12:00:00')['FirstTimers']);
        $this->assertSame(3, $this->as($this->outsider)->results($id, '2026-04-15 12:00:00')['Status']);
        $this->assertSame(3, $this->as($this->memberZ)->results($id, '2026-04-15 12:00:00')['Status']);
        $this->assertSame(1, $this->as($this->memberY)->results(0)['Status']);

        // Amtgard: attendance at linked events only; no first-timers.
        $admin = $this->player('cmpResAdm', $this->Y, $this->K);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        if ($this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = 0')->fetchColumn() == 0) {
            $this->impEnable(0);
            $this->amtgardEnabledHere = true;
        }
        $aId = $this->campaign('Amtgard push', '2026-03-01', '2026-03-31', ['kingdom_id' => 0, 'park_id' => 0]);
        $a = $this->as($admin)->results($aId, '2026-04-15 12:00:00');
        $this->assertSame(0, $a['Status'], (string) ($a['Error'] ?? ''));
        $this->assertNull($a['Attendance']);
        $this->assertNull($a['FirstTimers']);
        $this->assertNull($a['FirstTimersLastYear']);
        $this->linkEvent($aId, $event, $detail);
        $a = $this->as($admin)->results($aId, '2026-04-16 12:00:00');
        $this->assertSame(3, $a['Attendance']);
        $this->assertNull($a['FirstTimers']);
    }

    // -----------------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------------

    public function testAnUnpublishedLinkedEventIsNamedOnlyToThoseWhoManageIt(): void
    {
        $id = $this->campaign('Secret spring', '2027-03-01', '2027-04-01');
        [$event, $detail] = $this->planEvent($this->K, $this->Y, 'Hush Hush', '2027-03-20', '2027-03-21', 'draft');
        $this->linkEvent($id, $event, $detail);
        $seen = fn (int $uid): array => $this->as($uid)->get($id)['Campaign']['Events'][0];
        $this->assertSame('Hush Hush', $seen($this->yOfficer)['Name']);
        $m = $seen($this->memberY);
        $this->assertSame([$detail, ''], [$m['DetailId'], $m['Start']]);
        $this->assertStringNotContainsString('Hush', $m['Name']);
    }

    public function testACopiedPitchStartsWithNoResult(): void
    {
        $id = $this->campaign('Press spring', '2027-03-01', '2027-04-01');
        $details = json_encode(['outlet' => 'The Gazette', 'outcome' => 'covered', 'coverage_url' => 'https://example.org/a']);
        $src = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'press', 'status' => 'done', 'plan_date' => '2027-03-10',
            'details' => $details, 'imp_plan_campaign_id' => $id]);
        $items = new ImpPlanItem();
        $items->setActor($this->memberY);
        $dup = (int) $items->duplicate($src, 7)['ItemId'];
        $new = (int) $this->as($this->memberY)->copy($id, '2028-03-01')['CampaignId'];
        $copies = $this->pdo->query('SELECT details FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_item_id = {$dup} OR imp_plan_campaign_id = {$new}")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(3, $copies, 'the duplicate, and the campaign copy of both');
        foreach ($copies as $d) {
            $this->assertSame(['outlet' => 'The Gazette'], json_decode((string) $d, true));
        }
        $this->assertSame('', ImpPlanItem::copiedDetails(''));
        $this->assertSame('{}', ImpPlanItem::copiedDetails('{}'));
    }

    private function linkEvent(int $campaignId, int $eventId, int $detailId): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_campaign_event (imp_plan_campaign_id, event_calendardetail_id, event_id) VALUES (?, ?, ?)'
        )->execute([$campaignId, $detailId, $eventId]);
    }

    /** One ork_attendance row (removed in tearDown). */
    private function attend(int $uid, string $date, int $k, int $p, int $eventId = 0, int $detailId = 0): void
    {
        $ts = strtotime($date . ' 00:00:00 UTC');
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "attendance
             (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id, event_id,
              event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at)
             VALUES (?, 1, ?, ?, ?, 0, 0, ?, ?, ?, ?, 1, '', '', '', 0, UTC_TIMESTAMP())"
        )->execute([$uid, $date, (int) gmdate('Y', $ts), (int) gmdate('n', $ts), $p, $k, $eventId, $detailId]);
        $this->attendance[] = (int) $this->pdo->lastInsertId();
    }

    private function as(int $uid): ImpPlanCampaign
    {
        $c = new ImpPlanCampaign();
        $c->setActor($uid);
        return $c;
    }

    /** A raw campaign row at K/Y (or K/$park) made by nobody in particular (created_by 0). */
    private function campaign(string $name, string $start, string $end, array $cols = [], int $park = -1): int
    {
        $row = $cols + [
            'kingdom_id' => $this->K, 'park_id' => $park >= 0 ? $park : $this->Y, 'name' => $name,
            'start_date' => $start, 'end_date' => $end, 'retro_note' => '', 'created_by' => 0,
        ];
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_campaign (' . implode(', ', array_keys($row)) . ', created_at, updated_at)
             VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())'
        )->execute(array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    private function link(int $itemId, int $channelId, string $state = 'pending'): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state) VALUES (?, ?, '', ?)"
        )->execute([$itemId, $channelId, $state]);
    }

    /** An image attachment row for $itemId (no stored file); returns its asset id. */
    private function imageAsset(int $itemId): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_asset (imp_plan_item_id, kind, origin, created_by, created_at) VALUES (?, 'image', 'upload', ?, UTC_TIMESTAMP())"
        )->execute([$itemId, $this->memberY]);
        return (int) $this->pdo->lastInsertId();
    }

    /** The Counts listing() gives $uid for campaign $id at K/Y. */
    private function campaignCounts(int $uid, int $id): array
    {
        $l = $this->as($uid)->listing($this->K, $this->Y);
        $this->assertSame(0, $l['Status'], (string) ($l['Error'] ?? ''));
        return array_column($l['Campaigns'], 'Counts', 'CampaignId')[$id];
    }

    private function day(int $offset): string
    {
        return gmdate('Y-m-d', time() + $offset * 86400);
    }

    private function campaignRow(int $id): array
    {
        $row = $this->campaignRowOrNull($id);
        $this->assertNotNull($row, 'campaign ' . $id);
        return $row;
    }

    private function campaignRowOrNull(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_campaign WHERE imp_plan_campaign_id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return list<int> */
    private function linkedDetails(int $campaignId): array
    {
        return array_map('intval', $this->pdo->query(
            'SELECT event_calendardetail_id FROM ' . DB_PREFIX . "imp_plan_campaign_event WHERE imp_plan_campaign_id = {$campaignId} ORDER BY event_calendardetail_id"
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    private function logRows(string $entity, int $id, string $action): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_log WHERE entity = ? AND entity_id = ? AND action = ?');
        $st->execute([$entity, $id, $action]);
        return (int) $st->fetchColumn();
    }
}
