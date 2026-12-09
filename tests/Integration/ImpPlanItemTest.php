<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner items (ImpPlanItem, planner-design §5.3; ImpPlanAsset
 * first pass, §5.4): create, edit without silent overwrite, move, assign,
 * duplicate, delete, bulk campaign, people, get, calendar, listing and the
 * park-transfer hook.
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z; principality P (parent K,
 * IMP on) with park X; kingdom K2 (IMP on) for transfers. A K officer, a Y
 * officer, a member at K, two members at Y, an ORK admin and an outsider.
 */
final class ImpPlanItemTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $P = 0;
    private int $X = 0;
    private int $K2 = 0;
    private int $kOfficer = 0;
    private int $yOfficer = 0;
    private int $memberK = 0;
    private int $memberY = 0;
    private int $member2Y = 0;
    private int $admin = 0;
    private int $outsider = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('itmK');
        $this->Y = $this->park($this->K, 'itmY');
        $this->Z = $this->park($this->K, 'itmZ');
        $this->P = $this->kingdom('itmP', $this->K);
        $this->X = $this->park($this->P, 'itmX');
        $this->K2 = $this->kingdom('itmK2');
        $this->impEnable($this->K);
        $this->impEnable($this->P);
        $this->impEnable($this->K2);

        $this->kOfficer = $this->player('itmKOff', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K);
        $this->yOfficer = $this->player('itmYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberK = $this->player('itmKMem', $this->Y, $this->K);
        $this->member($this->K, 0, $this->memberK);
        $this->memberY = $this->player('itmYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->member2Y = $this->player('itmYMem2', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->member2Y);
        $this->admin = $this->player('itmAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->outsider = $this->player('itmOut', $this->Z, $this->K);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // create / update / delete basics
    // -----------------------------------------------------------------------

    public function testAnyMemberCreatesAndEditsButOnlyTheCreatorOrAnOfficerDeletes(): void
    {
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, $this->postIn('Spring War reminder', '2026-12-10'));
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Version']);
        $this->assertSame('draft', $r['ItemStatus']);
        $id = $r['ItemId'];
        $this->assertSame(1, $this->logRows('item', $id, 'create'));

        $this->assertSame(0, $this->itemAs($this->member2Y)->update($id, ['Title' => 'Spring War: one week'], 1)['Status']);
        $this->assertSame('Spring War: one week', $this->itemRow($id)['title']);
        $this->assertSame(2, (int) $this->itemRow($id)['version']);
        $this->assertSame((string) $this->member2Y, (string) $this->itemRow($id)['updated_by']);

        $this->assertSame(3, $this->itemAs($this->member2Y)->delete($id)['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->delete($id)['Status']);
        $this->assertSame(0, $this->itemAs($this->yOfficer)->delete($id)['Status']);
        $this->assertNull($this->itemRowOrNull($id));
        $this->assertSame(1, $this->logRows('item', $id, 'delete'));                 // the log row outlives the item
        $detail = json_decode((string) $this->pdo->query(
            'SELECT detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = {$id} AND action = 'delete'"
        )->fetchColumn(), true);
        $this->assertSame('Spring War: one week', $detail['title']);

        // The creator may delete their own.
        $mine = $this->itemAs($this->member2Y)->create($this->K, $this->Y, $this->postIn('Mine to delete', '2026-12-11'))['ItemId'];
        $this->assertSame(0, $this->itemAs($this->member2Y)->delete($mine)['Status']);
        // A kingdom officer manages the park by climbed authority.
        $theirs = $this->itemAs($this->memberY)->create($this->K, $this->Y, $this->postIn('Officer deletes', '2026-12-11'))['ItemId'];
        $this->assertSame(0, $this->itemAs($this->kOfficer)->delete($theirs)['Status']);
    }

    public function testNoSilentOverwrite(): void
    {
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, $this->postIn('Original', '2026-12-10'))['ItemId'];
        $this->assertSame(0, $this->itemAs($this->memberY)->update($id, ['Title' => 'Theirs'], 1)['Status']);

        $r = $this->itemAs($this->member2Y)->update($id, ['Title' => 'Mine'], 1);     // version is already 2
        $this->assertSame([1, true], [$r['Status'], $r['Conflict']]);
        $this->assertSame('Theirs', $this->itemRow($id)['title']);
        $this->assertSame(2, $r['Version']);
        $this->assertStringContainsString('itmYMem', $r['By']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $r['At']);
        $this->assertStringContainsString('changed this', $r['Error']);

        $f = $this->itemAs($this->member2Y)->update($id, ['Title' => 'Mine'], 1, true);    // force
        $this->assertSame(0, $f['Status']);
        $this->assertSame(3, $f['Version']);
        $this->assertSame('Mine', $this->itemRow($id)['title']);
    }

    public function testCreateValidation(): void
    {
        $items = $this->itemAs($this->memberY);
        $this->assertSame('Give the item a title.', $items->create($this->K, $this->Y, $this->postIn('   ', '2026-12-10'))['Error']);
        $this->assertSame('Choose a date.', $items->create($this->K, $this->Y, $this->postIn('Bad date', '2026-02-30'))['Error']);
        $this->assertSame('Choose a date.', $items->create($this->K, $this->Y, ['Title' => 'No date'])['Error']);
        $this->assertSame(1, $items->create($this->K, $this->Y, ['Type' => 'billboard'] + $this->postIn('Bad type', '2026-12-10'))['Status']);
        $this->assertSame(1, $items->create($this->K, $this->Y, ['Time' => '25:00'] + $this->postIn('Bad time', '2026-12-10'))['Status']);

        // A channel of another scope, or an archived one.
        $zChannel = $this->planChannel($this->K, $this->Z, 'instagram', 'Z Insta');
        $this->assertSame('Unknown channel.', $items->create($this->K, $this->Y, ['ChannelIds' => [$zChannel]] + $this->postIn('Other scope', '2026-12-10'))['Error']);
        $archived = $this->planChannel($this->K, $this->Y, 'x', 'Old X');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_channel SET active = 0 WHERE imp_plan_channel_id = {$archived}");
        $this->assertSame('Unknown channel.', $items->create($this->K, $this->Y, ['ChannelIds' => [$archived]] + $this->postIn('Archived', '2026-12-10'))['Error']);
        $many = [];
        for ($i = 0; $i < 13; $i++) {
            $many[] = $this->planChannel($this->K, $this->Y, 'discord', 'D' . $i);
        }
        $this->assertSame(1, $items->create($this->K, $this->Y, ['ChannelIds' => $many] + $this->postIn('Too many', '2026-12-10'))['Status']);

        // An assignee without access.
        $r = $items->create($this->K, $this->Y, ['AssigneeId' => $this->outsider] + $this->postIn('Assignee', '2026-12-10'));
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString("doesn't have Marketing access for", $r['Error']);
        $this->assertStringContainsString('itmOut', $r['Error']);

        // A campaign of another scope.
        $zCampaign = $this->campaign($this->K, $this->Z, 'Z drive');
        $this->assertSame('Unknown campaign.', $items->create($this->K, $this->Y, ['CampaignId' => $zCampaign] + $this->postIn('Campaign', '2026-12-10'))['Error']);

        // An event not visible from the scope (a sibling park's), or a draft for a member.
        [, $zDetail] = $this->planEvent($this->K, $this->Z, 'Z Feast', '2026-12-19', '2026-12-19');
        $this->assertSame('Unknown event.', $items->create($this->K, $this->Y, ['EventDetailId' => $zDetail] + $this->postIn('Event', '2026-12-10'))['Error']);
        [, $draftDetail] = $this->planEvent($this->K, $this->Y, 'Y Draft', '2026-12-19', '2026-12-19', 'draft');
        $this->assertSame('Unknown event.', $items->create($this->K, $this->Y, ['EventDetailId' => $draftDetail] + $this->postIn('Event', '2026-12-10'))['Error']);
        $this->assertSame(0, $this->itemAs($this->yOfficer)->create($this->K, $this->Y, ['EventDetailId' => $draftDetail] + $this->postIn('Officer draft', '2026-12-10'))['Status']);

        // Outsiders and disabled scopes are refused.
        $this->assertSame(3, $this->itemAs($this->outsider)->create($this->K, $this->Y, $this->postIn('Outsider', '2026-12-10'))['Status']);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertSame(3, $items->create($this->K, $this->Y, $this->postIn('Disabled', '2026-12-10'))['Status']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_item WHERE title IN ('Outsider', 'Disabled', 'Assignee')")->fetchColumn());
    }

    public function testCreateStoresUtcColumnsChannelsDetailsAndAnAssignedNotice(): void
    {
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Insta');
        $dc = $this->planChannel($this->K, $this->Y, 'discord', 'Y Discord');
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Title' => '  Park day blast ',
            'Date' => '2026-12-10',
            'Time' => '19:30',
            'Tz' => 'America/Chicago',
            'ChannelIds' => [$ig, $dc, $ig],
            'ChannelCaptions' => [$dc => 'Discord words'],
            'Caption' => 'See you Saturday',
            'Notes' => 'internal',
            'Details' => ['size' => 'ig_square', 'outlet' => 'dropped'],
            'AssigneeId' => $this->member2Y,
            'FollowupDate' => '2026-12-12',
            'AskShare' => true,
            'Private' => false,
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame('Park day blast', $row['title']);
        $this->assertSame('social', $row['type']);
        $this->assertSame('draft', $row['status']);
        $this->assertSame(['1', '19:30:00', 'America/Chicago'], [(string) $row['has_time'], $row['plan_time'], $row['tz']]);
        $this->assertSame('2026-12-11 01:30:00', $row['due_utc']);
        $this->assertSame('2026-12-11 01:30:00', $row['overdue_utc']);
        $this->assertSame('2026-12-12', $row['followup_date']);
        $this->assertSame('2026-12-13 00:00:00', $row['followup_utc'], 'the follow-up day at the default post time (18:00 Chicago)');
        $this->assertSame(['size' => 'ig_square'], json_decode($row['details'], true));
        $this->assertSame('0', (string) $row['ask_share'], 'ask-to-share is for kingdom and Amtgard items only');
        $this->assertSame((string) $this->member2Y, (string) $row['assignee_id']);
        $this->assertSame([$ig => '', $dc => 'Discord words'], $this->channelCaptions($r['ItemId']));
        $this->assertSame(1, $this->notices($r['ItemId'], 'assigned', $this->member2Y));

        // Untimed: the scope's default post time; a bad zone stores UTC.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_setting (kingdom_id, park_id, default_post_time, needs_ok, onboarding_dismissed, updated_by, updated_at)
                          VALUES ({$this->K}, {$this->Y}, '09:00:00', 0, 0, 0, UTC_TIMESTAMP())");
        $u = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['Tz' => 'Mars/Olympus'] + $this->postIn('Untimed', '2026-12-10'));
        $row = $this->itemRow($u['ItemId']);
        $this->assertSame(['0', 'UTC', '2026-12-10 09:00:00', '2026-12-11 00:00:00'], [(string) $row['has_time'], $row['tz'], $row['due_utc'], $row['overdue_utc']]);
        $this->assertSame(0, $this->notices($u['ItemId'], 'assigned', $this->memberY));

        // A task-family type starts as To do; a kingdom item keeps its ask-to-share.
        $t = $this->itemAs($this->memberK)->create($this->K, 0, ['Type' => 'print', 'AskShare' => true, 'AskShareNote' => 'Please share'] + $this->postIn('Flyers', '2026-12-10'));
        $this->assertSame('todo', $t['ItemStatus']);
        $row = $this->itemRow($t['ItemId']);
        $this->assertSame(['print', 'todo', '1', 'Please share'], [$row['type'], $row['status'], (string) $row['ask_share'], $row['ask_share_note']]);

        // Self-assignment sends nothing.
        $s = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['AssigneeId' => $this->memberY] + $this->postIn('Self', '2026-12-10'));
        $this->assertSame(0, $this->notices($s['ItemId'], 'assigned', $this->memberY));
    }

    public function testItemLinksToAnEventByBothIdsAndRemembersItsOffset(): void
    {
        [$eventId, $detailId] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-17 10:00:00', '2026-12-17 18:00:00');
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['EventDetailId' => $detailId] + $this->postIn('One week out', '2026-12-10'));
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame((string) $eventId, (string) $row['event_id']);
        $this->assertSame((string) $detailId, (string) $row['event_calendardetail_id']);
        $this->assertSame('2026-12-17', $row['anchor_date']);
        $this->assertSame(-7, (int) $row['anchor_offset_days']);
        $this->assertSame('Y Feast', $row['anchor_name']);
        $this->assertSame('1', (string) $row['anchor_published']);

        // A kingdom event is an anchor for the park too.
        [$kEvent, $kDetail] = $this->planEvent($this->K, 0, 'K Crown', '2026-12-20', '2026-12-20');
        $this->assertSame(0, $this->itemAs($this->memberY)->update($r['ItemId'], ['EventDetailId' => $kDetail], 1)['Status']);
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame([(string) $kEvent, '2026-12-20', -10, 'K Crown'], [(string) $row['event_id'], $row['anchor_date'], (int) $row['anchor_offset_days'], $row['anchor_name']]);

        // A changed date recomputes the offset; unlinking clears the anchor.
        $this->assertSame(0, $this->itemAs($this->memberY)->update($r['ItemId'], ['Date' => '2026-12-18'], 2)['Status']);
        $this->assertSame(-2, (int) $this->itemRow($r['ItemId'])['anchor_offset_days']);
        $this->assertSame(0, $this->itemAs($this->memberY)->update($r['ItemId'], ['EventDetailId' => 0], 3)['Status']);
        $row = $this->itemRow($r['ItemId']);
        $this->assertSame(['0', '0', '1000-01-01', 0, ''], [(string) $row['event_id'], (string) $row['event_calendardetail_id'], $row['anchor_date'], (int) $row['anchor_offset_days'], $row['anchor_name']]);

        // get() carries the event.
        $this->itemAs($this->memberY)->update($r['ItemId'], ['EventDetailId' => $detailId], 4);
        $g = $this->itemAs($this->memberY)->get($r['ItemId']);
        $this->assertSame('Y Feast', $g['Item']['Event']['Name']);
        $this->assertFalse($g['Item']['Event']['Cancelled']);
        $this->assertNull($g['Item']['Event']['Moved']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET event_start = '2026-12-24 10:00:00', event_end = '2026-12-24 18:00:00' WHERE event_calendardetail_id = {$detailId}");
        $moved = $this->itemAs($this->memberY)->get($r['ItemId'])['Item']['Event']['Moved'];
        $this->assertSame(['Old' => '2026-12-17', 'New' => '2026-12-24', 'Days' => 7], $moved);
    }

    // -----------------------------------------------------------------------
    // update rules
    // -----------------------------------------------------------------------

    public function testLockedItemNeedsUnlock(): void
    {
        $id = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Posted', 'status' => 'posted', 'plan_date' => '2026-12-10']);
        $r = $this->itemAs($this->memberY)->update($id, ['Title' => 'Changed'], 1);
        $this->assertSame([1, 'This item is done. Choose Edit anyway to change it.'], [$r['Status'], $r['Error']]);
        $this->assertSame(1, $this->itemAs($this->memberY)->move($id, '2026-12-12')['Status']);
        $this->assertSame(0, $this->itemAs($this->memberY)->update($id, ['Title' => 'Changed'], 1, false, true)['Status']);
        $this->assertSame(['Changed', 'posted'], [$this->itemRow($id)['title'], $this->itemRow($id)['status']]);
    }

    public function testChannelDiffKeepsPostedRows(): void
    {
        $a = $this->planChannel($this->K, $this->Y, 'facebook_group', 'A');
        $b = $this->planChannel($this->K, $this->Y, 'discord', 'B');
        $c = $this->planChannel($this->K, $this->Y, 'x', 'C');
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['ChannelIds' => [$a, $b]] + $this->postIn('Diff', '2026-12-10'))['ItemId'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item_channel SET state = 'posted', posted_by = {$this->memberY}, posted_at = UTC_TIMESTAMP() WHERE imp_plan_item_id = {$id} AND imp_plan_channel_id = {$a}");

        $r = $this->itemAs($this->memberY)->update($id, ['ChannelIds' => [$c], 'ChannelCaptions' => [$c => 'Short for X']], 1);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $states = $this->pdo->query('SELECT imp_plan_channel_id, state FROM ' . DB_PREFIX . "imp_plan_item_channel WHERE imp_plan_item_id = {$id} ORDER BY imp_plan_channel_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame([$a => 'posted', $c => 'pending'], array_map('strval', $states));
        $this->assertSame('Short for X', $this->channelCaptions($id)[$c]);

        // An archived channel already on the item may stay.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_channel SET active = 0 WHERE imp_plan_channel_id = {$c}");
        $this->assertSame(0, $this->itemAs($this->memberY)->update($id, ['ChannelIds' => [$c], 'Title' => 'Still'], 2)['Status']);
        $this->assertArrayHasKey($c, $this->channelCaptions($id));
    }

    public function testReadyDropsToDraftWhenTheCaptionIsEmptied(): void
    {
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['ChannelIds' => [$ig], 'Caption' => 'Words', 'ImageElsewhere' => true] + $this->postIn('Ready one', '2026-12-10'))['ItemId'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'ready' WHERE imp_plan_item_id = {$id}");

        $r = $this->itemAs($this->memberY)->update($id, ['Title' => 'Ready still'], 1);
        $this->assertSame('ready', $r['ItemStatus']);
        $r = $this->itemAs($this->memberY)->update($id, ['ImageElsewhere' => false], 2);
        $this->assertSame('draft', $r['ItemStatus'], 'Instagram needs an image');
        $this->assertSame('draft', $this->itemRow($id)['status']);

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'scheduled' WHERE imp_plan_item_id = {$id}");
        $r = $this->itemAs($this->memberY)->update($id, ['ImageElsewhere' => true, 'Caption' => '  '], 3);
        $this->assertSame('draft', $r['ItemStatus']);
    }

    public function testTypeChangesOnlyFromDraftOrTodo(): void
    {
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, $this->postIn('Typed', '2026-12-10'))['ItemId'];
        $r = $this->itemAs($this->memberY)->update($id, ['Type' => 'print'], 1);
        $this->assertSame([0, 'todo'], [$r['Status'], $r['ItemStatus']]);
        $this->assertSame(['print', 'todo'], [$this->itemRow($id)['type'], $this->itemRow($id)['status']]);
        $r = $this->itemAs($this->memberY)->update($id, ['Type' => 'press'], 2);
        $this->assertSame('todo', $r['ItemStatus']);
        $r = $this->itemAs($this->memberY)->update($id, ['Type' => 'social'], 3);
        $this->assertSame('draft', $r['ItemStatus']);

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'ready' WHERE imp_plan_item_id = {$id}");
        $r = $this->itemAs($this->memberY)->update($id, ['Type' => 'print'], 4);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('social', $this->itemRow($id)['type']);
        // Sending the same type is not a change.
        $this->assertSame(0, $this->itemAs($this->memberY)->update($id, ['Type' => 'social', 'Caption' => 'x', 'ImageElsewhere' => true], 4)['Status']);
    }

    public function testMoveRecomputesTheDueTimeAndClearsDueNotices(): void
    {
        [, $detailId] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-17', '2026-12-17');
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Time' => '10:00', 'Tz' => 'America/New_York', 'EventDetailId' => $detailId, 'AssigneeId' => $this->member2Y,
        ] + $this->postIn('Moves', '2026-12-10'))['ItemId'];
        foreach (['due_soon', 'overdue', 'takedown'] as $kind) {
            $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_notice (imp_plan_item_id, kind, ref, mundane_id, claim, sent_at)
                              VALUES ({$id}, '{$kind}', 0, {$this->member2Y}, 'abc', UTC_TIMESTAMP())");
        }

        $r = $this->itemAs($this->member2Y)->move($id, '2026-12-12');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $row = $this->itemRow($id);
        $this->assertSame(['2026-12-12', '10:00:00', '2026-12-12 15:00:00', -5], [$row['plan_date'], $row['plan_time'], $row['due_utc'], (int) $row['anchor_offset_days']]);
        $this->assertSame(0, $this->notices($id, 'due_soon', $this->member2Y));
        $this->assertSame(0, $this->notices($id, 'overdue', $this->member2Y));
        $this->assertSame(1, $this->notices($id, 'takedown', $this->member2Y), 'only date-bound notices are cleared');
        $this->assertSame(1, $this->notices($id, 'assigned', $this->member2Y));
        $this->assertSame(1, $this->logRows('item', $id, 'move'));
        $this->assertSame(2, (int) $row['version'], 'a move bumps the version so a stale card cannot put the date back');

        // '' clears the time; a new zone recomputes; bad input is refused.
        $this->itemAs($this->member2Y)->move($id, '2026-12-13', '', 'America/Chicago');
        $row = $this->itemRow($id);
        $this->assertSame(['0', 'America/Chicago', '2026-12-14 00:00:00', '2026-12-14 06:00:00'], [(string) $row['has_time'], $row['tz'], $row['due_utc'], $row['overdue_utc']]);
        $this->assertSame(1, $this->itemAs($this->member2Y)->move($id, 'soon')['Status']);
        $this->assertSame(1, $this->itemAs($this->member2Y)->move($id, '2026-12-14', '9pm')['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->move($id, '2026-12-14')['Status']);
    }

    public function testAssignValidatesNotifiesAndLogs(): void
    {
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, $this->postIn('Assign me', '2026-12-10'))['ItemId'];
        $this->assertSame(1, $this->itemAs($this->memberY)->assign($id, $this->outsider)['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->assign($id, $this->memberK)['Status'], 'a kingdom member has no role at the park');
        $this->assertSame(0, $this->itemAs($this->memberY)->assign($id, $this->yOfficer)['Status']);
        $this->assertSame((string) $this->yOfficer, (string) $this->itemRow($id)['assignee_id']);
        $this->assertSame(1, $this->notices($id, 'assigned', $this->yOfficer));
        $this->assertSame(1, $this->logRows('item', $id, 'assign'));
        $this->assertSame(0, $this->itemAs($this->memberY)->assign($id, 0)['Status']);
        $this->assertSame('0', (string) $this->itemRow($id)['assignee_id']);
        $this->assertSame(3, $this->itemAs($this->outsider)->assign($id, $this->memberY)['Status']);
    }

    // -----------------------------------------------------------------------
    // duplicate / delete / bulk
    // -----------------------------------------------------------------------

    public function testDuplicateCopiesContentNotState(): void
    {
        [, $detailId] = $this->planEvent($this->K, $this->Y, 'Y Feast', '2026-12-24', '2026-12-24');
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        $old = $this->planChannel($this->K, $this->Y, 'x', 'Old X');
        $campaign = $this->campaign($this->K, $this->Y, 'Winter');
        $src = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'ChannelIds' => [$ig, $old], 'ChannelCaptions' => [$ig => 'IG words'], 'Caption' => 'Copy me', 'Notes' => 'n',
            'Details' => ['size' => 'story'], 'CampaignId' => $campaign, 'EventDetailId' => $detailId, 'Time' => '18:30',
            'Tz' => 'America/Chicago', 'AssigneeId' => $this->member2Y, 'FollowupDate' => '2026-12-11',
        ] + $this->postIn('Weekly post', '2026-12-10'))['ItemId'];
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET status = 'posted', closed_at = UTC_TIMESTAMP(), approved_by = {$this->yOfficer} WHERE imp_plan_item_id = {$src}");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item_channel SET state = 'posted', posted_by = {$this->memberY} WHERE imp_plan_item_id = {$src}");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_channel SET active = 0 WHERE imp_plan_channel_id = {$old}");
        $this->asset($src, 'image');

        $r = $this->itemAs($this->member2Y)->duplicate($src, 7);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $copy = $this->itemRow($r['ItemId']);
        $this->assertSame(['Weekly post', 'social', 'draft', '2026-12-17', '18:30:00'], [$copy['title'], $copy['type'], $copy['status'], $copy['plan_date'], $copy['plan_time']]);
        $this->assertSame('2026-12-18 00:30:00', $copy['due_utc']);
        $this->assertSame(['Copy me', 'n', '{"size":"story"}'], [$copy['caption'], $copy['notes'], $copy['details']]);
        $this->assertSame((string) $campaign, (string) $copy['imp_plan_campaign_id']);
        $this->assertSame([(string) $detailId, '2026-12-24', -7], [(string) $copy['event_calendardetail_id'], $copy['anchor_date'], (int) $copy['anchor_offset_days']]);
        $this->assertSame('2026-12-18', $copy['followup_date']);
        $this->assertSame(['0', '', '0', '1', (string) $this->member2Y], [(string) $copy['approved_by'], (string) ($copy['closed_at'] ?? ''), (string) $copy['source_item_id'], (string) $copy['version'], (string) $copy['created_by']]);
        $this->assertSame([$ig => 'IG words'], $this->channelCaptions($r['ItemId']), 'active channels only, with their captions');
        $this->assertSame('pending', (string) $this->pdo->query('SELECT state FROM ' . DB_PREFIX . "imp_plan_item_channel WHERE imp_plan_item_id = {$r['ItemId']}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_asset WHERE imp_plan_item_id = {$r['ItemId']}")->fetchColumn());

        // A task item duplicates back to To do; outsiders can't.
        $task = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'print', 'status' => 'done', 'plan_date' => '2026-12-10']);
        $this->assertSame('todo', $this->itemRow($this->itemAs($this->memberY)->duplicate($task)['ItemId'])['status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->duplicate($task, 7)['Status']);
    }

    public function testDeleteRemovesChildrenAndFiles(): void
    {
        $ch = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['ChannelIds' => [$ch], 'AssigneeId' => $this->member2Y] + $this->postIn('Doomed', '2026-12-10'))['ItemId'];
        [$assetId, $key] = $this->asset($id, 'image');
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, true);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES ({$assetId}, {$photo})");
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_item_kit (imp_plan_item_id, kit_item_id, label, added_by, added_at) VALUES ({$id}, 99, 'Kit', {$this->memberY}, UTC_TIMESTAMP())");
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_dismissal (kingdom_id, park_id, source_item_id, dismissed_by, dismissed_at) VALUES ({$this->K}, {$this->Z}, {$id}, {$this->memberY}, UTC_TIMESTAMP())");
        $files = new ImpPlanFile();
        $this->assertNotNull($files->path($key, 'full'));

        $this->assertSame(0, $this->itemAs($this->memberY)->delete($id)['Status']);
        foreach (['imp_plan_item_channel', 'imp_plan_item_kit', 'imp_plan_notice', 'imp_plan_asset'] as $t) {
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "{$t} WHERE imp_plan_item_id = {$id}")->fetchColumn(), $t);
        }
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_asset_photo WHERE imp_plan_asset_id = {$assetId}")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_dismissal WHERE source_item_id = {$id}")->fetchColumn());
        $this->assertNull($files->path($key, 'full'), 'the stored file is unlinked after the commit');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_photo WHERE imp_photo_id = {$photo}")->fetchColumn(), 'library photos are never touched');
        $this->assertSame(1, $this->itemAs($this->memberY)->delete($id)['Status'], 'already gone');
    }

    public function testAssetForItemAndDeleteForItem(): void
    {
        $id = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-10']);
        [$a1, $key] = $this->asset($id, 'image');
        [$a2] = $this->asset($id, 'design', false);
        $photo = $this->planPhoto($this->K, $this->Y, $this->memberY, false);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_asset_photo (imp_plan_asset_id, imp_photo_id) VALUES ({$a1}, {$photo})");

        $assets = new ImpPlanAsset();
        $rows = $assets->forItem($id);
        $this->assertSame([$a1, $a2], array_column($rows, 'AssetId'));
        $this->assertSame(['image', 'design'], array_column($rows, 'Kind'));
        $this->assertSame([false, false], array_column($rows, 'Blocked'));
        $this->assertSame(
            ['AssetId', 'Kind', 'Origin', 'SizeKey', 'Width', 'Height', 'Bytes', 'AltText', 'CreditLine', 'RefId', 'RefLabel', 'Blocked', 'Gone'],
            array_keys($rows[0])
        );

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'hidden' WHERE imp_photo_id = {$photo}");
        $this->assertSame([true, false], array_column($assets->forItem($id), 'Blocked'), 'availability is derived from the photo');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'active' WHERE imp_photo_id = {$photo}");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_asset SET gone = 1 WHERE imp_plan_asset_id = {$a2}");
        $this->assertSame([false, true], array_column($assets->forItem($id), 'Blocked'));
        $this->assertSame([], $assets->forItem(0));

        $d = $assets->deleteForItem($id);
        $this->assertSame(0, $d['Status']);
        $this->assertSame([$key], $d['FileKeys']);
        $this->assertSame([], $assets->forItem($id));
        $this->assertNotNull((new ImpPlanFile())->path($key, 'full'), 'deleteForItem leaves the files to the caller');
    }

    public function testBulkCampaign(): void
    {
        $campaign = $this->campaign($this->K, $this->Y, 'Spring');
        $other = $this->campaign($this->K, $this->Z, 'Elsewhere');
        $a = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-10']);
        $b = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-11']);
        $z = $this->planItem($this->K, $this->Z, $this->outsider, ['plan_date' => '2026-12-11']);

        $r = $this->itemAs($this->member2Y)->bulkCampaign($this->K, $this->Y, [$a, $b, $z, 0, -4], $campaign);
        $this->assertSame([0, 2], [$r['Status'], $r['Changed']]);
        $this->assertSame((string) $campaign, (string) $this->itemRow($a)['imp_plan_campaign_id']);
        $this->assertSame('0', (string) $this->itemRow($z)['imp_plan_campaign_id'], 'items of another scope are untouched');
        $this->assertSame(0, $this->itemAs($this->member2Y)->bulkCampaign($this->K, $this->Y, [$a], $campaign)['Changed'], 'already set');
        $this->assertSame('Unknown campaign.', $this->itemAs($this->member2Y)->bulkCampaign($this->K, $this->Y, [$a], $other)['Error']);
        $this->assertSame(1, $this->itemAs($this->member2Y)->bulkCampaign($this->K, $this->Y, range(1, 201), 0)['Status']);
        $this->assertSame(2, $this->itemAs($this->member2Y)->bulkCampaign($this->K, $this->Y, [$a, $b], 0)['Changed']);
        $this->assertSame('0', (string) $this->itemRow($b)['imp_plan_campaign_id']);
        $this->assertSame(3, $this->itemAs($this->outsider)->bulkCampaign($this->K, $this->Y, [$a], 0)['Status']);
    }

    // -----------------------------------------------------------------------
    // reads
    // -----------------------------------------------------------------------

    public function testPeopleListsMembersAndExactScopeOfficers(): void
    {
        $r = $this->itemAs($this->memberY)->people($this->K, $this->Y);
        $this->assertSame(0, $r['Status']);
        $ids = array_column($r['People'], 'MundaneId');
        sort($ids);
        $expect = [$this->memberY, $this->member2Y, $this->yOfficer];
        sort($expect);
        $this->assertSame($expect, $ids, 'climbing officers and admins are not listed at a park');
        $byId = array_column($r['People'], 'Role', 'MundaneId');
        $this->assertSame('manager', $byId[$this->yOfficer]);
        $this->assertSame('member', $byId[$this->memberY]);
        $personas = array_column($r['People'], 'Persona');
        $sorted = $personas;
        sort($sorted, SORT_STRING | SORT_FLAG_CASE);
        $this->assertSame($sorted, $personas);

        $k = $this->itemAs($this->memberK)->people($this->K, 0);
        $ids = array_column($k['People'], 'MundaneId');
        $this->assertContains($this->kOfficer, $ids);
        $this->assertContains($this->memberK, $ids);
        $this->assertNotContains($this->yOfficer, $ids);
        $this->assertSame(3, $this->itemAs($this->outsider)->people($this->K, $this->Y)['Status']);
    }

    public function testGetShapeAccessAndPrivateItems(): void
    {
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        $campaign = $this->campaign($this->K, $this->Y, 'Winter');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_campaign SET hashtags = 'amtgard  foam' WHERE imp_plan_campaign_id = {$campaign}");
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'ChannelIds' => [$ig], 'Caption' => '', 'CampaignId' => $campaign, 'AssigneeId' => $this->member2Y, 'Notes' => 'secret plan',
        ] + $this->postIn('Shape', '2026-12-10'))['ItemId'];

        $g = $this->itemAs($this->member2Y)->get($id);
        $this->assertSame(0, $g['Status']);
        $this->assertSame('edit', $g['Access']);
        $this->assertFalse($g['CanDelete']);
        $item = $g['Item'];
        $this->assertSame($id, $item['ItemId']);
        $this->assertSame('p' . $this->Y, $item['Token']);
        $this->assertStringContainsString('itmY', $item['ScopeName']);
        $this->assertSame(['social', 'Shape', 'draft', false, '2026-12-10', false, ''], [$item['Type'], $item['Title'], $item['Status'], $item['Locked'], $item['Date'], $item['HasTime'], $item['Time']]);
        $this->assertSame('secret plan', $item['Notes']);
        $this->assertSame(['Add a caption first.', 'Add the image, or tick "Image ready elsewhere".'], $item['ReadyProblems']);
        $this->assertSame([$this->member2Y, false], [$item['AssigneeId'], $item['AssigneeLost']]);
        $this->assertStringContainsString('itmYMem2', $item['AssigneePersona']);
        $this->assertSame(['Winter', ['amtgard', 'foam']], [$item['CampaignName'], $item['CampaignHashtags']]);
        $this->assertNull($item['Event']);
        $this->assertSame(1, $item['Version']);
        $this->assertCount(1, $item['Channels']);
        $this->assertSame(['Insta', 'instagram', 'pending', true], [$item['Channels'][0]['Name'], $item['Channels'][0]['Platform'], $item['Channels'][0]['State'], $item['Channels'][0]['NeedsImage']]);
        $this->assertSame([], $item['Assets']);
        $this->assertSame([], $item['Kit']);
        $this->assertTrue($this->itemAs($this->memberY)->get($id)['CanDelete'], 'the creator');
        $this->assertTrue($this->itemAs($this->kOfficer)->get($id)['CanDelete'], 'a climbing officer');
        $this->assertSame('edit', $this->itemAs($this->kOfficer)->get($id)['Access']);
        $this->assertSame(3, $this->itemAs($this->outsider)->get($id)['Status']);
        $rollup = $this->itemAs($this->memberK)->get($id);
        $this->assertSame([0, 'read'], [$rollup['Status'], $rollup['Access']], 'a member at the kingdom reads a park item through the roll-up');
        $this->assertFalse($rollup['CanDelete']);
        $this->assertSame(1, $this->itemAs($this->memberY)->get(999999999)['Status']);

        // The assignee lost access.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_member WHERE mundane_id = {$this->member2Y}");
        $this->assertTrue($this->itemAs($this->memberY)->get($id)['Item']['AssigneeLost']);
        $this->member($this->K, $this->Y, $this->member2Y);

        // A private item: the exact team, creator and assignee only; climbed authority does not open it.
        $priv = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['Private' => true] + $this->postIn('Surprise award', '2026-12-10'))['ItemId'];
        $this->assertSame('edit', $this->itemAs($this->member2Y)->accessFor($priv, $this->member2Y), 'a member at exactly the park');
        $this->assertSame('edit', $this->itemAs($this->yOfficer)->accessFor($priv, $this->yOfficer));
        $this->assertSame('edit', $this->itemAs($this->admin)->accessFor($priv, $this->admin));
        $this->assertSame('', $this->itemAs($this->kOfficer)->accessFor($priv, $this->kOfficer));
        $this->assertSame(3, $this->itemAs($this->kOfficer)->get($priv)['Status']);
        $this->assertSame(3, $this->itemAs($this->memberK)->get($priv)['Status'], 'the roll-up never opens a private item');
        $this->assertSame(3, $this->itemAs($this->kOfficer)->update($priv, ['Title' => 'Spoiled'], 1)['Status']);
        $this->assertSame('', $this->itemAs($this->memberY)->accessFor($priv, $this->outsider));
    }

    public function testCalendarAndListing(): void
    {
        $ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Insta');
        $a = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['ChannelIds' => [$ig], 'Time' => '09:00', 'AssigneeId' => $this->member2Y] + $this->postIn('Morning', '2026-12-10'))['ItemId'];
        $b = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['Type' => 'print'] + $this->postIn('Flyers', '2026-12-05'))['ItemId'];
        $priv = $this->itemAs($this->yOfficer)->create($this->K, $this->Y, ['Private' => true] + $this->postIn('Secret', '2026-12-08'))['ItemId'];
        $this->asset($a, 'image');
        $jan = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'January', 'plan_date' => '2027-01-15']);
        $this->planItem($this->K, $this->Z, $this->outsider, ['title' => 'Sibling', 'plan_date' => '2026-12-10']);

        $r = $this->itemAs($this->member2Y)->calendar($this->K, $this->Y, '2026-12-01', '2026-12-31');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([], $r['Rollup']);
        $this->assertFalse($r['Truncated']);
        $this->assertSame(['Flyers', 'Secret', 'Morning'], array_column($r['Items'], 'Title'), 'soonest first; the member is at exactly the park');
        $chip = $r['Items'][2];
        $this->assertSame([$a, 'p' . $this->Y, 'social', 'draft', '2026-12-10', true, '09:00', true, true, ['instagram'], ['Insta']], [
            $chip['ItemId'], $chip['Token'], $chip['Type'], $chip['Status'], $chip['Date'], $chip['HasTime'], $chip['Time'],
            $chip['Mine'], $chip['HasImage'], $chip['Platforms'], $chip['ChannelNames'],
        ]);

        // A climbing kingdom officer sees the private item as a reduced chip.
        $k = $this->itemAs($this->kOfficer)->calendar($this->K, $this->Y, '2026-12-01', '2026-12-31');
        $reduced = $k['Items'][1];
        $this->assertSame(['Private' => true, 'Date' => '2026-12-08', 'Token' => 'p' . $this->Y, 'ScopeName' => $chip['ScopeName']], $reduced);

        $this->assertSame(1, $this->itemAs($this->memberY)->calendar($this->K, $this->Y, '2026-12-01', '2027-02-15')['Status'], 'more than 62 days');
        $this->assertSame(1, $this->itemAs($this->memberY)->calendar($this->K, $this->Y, '2026-12-31', '2026-12-01')['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->calendar($this->K, $this->Y, '2026-12-01', '2026-12-31')['Status']);

        // listing: filters and the extra columns.
        $l = $this->itemAs($this->member2Y)->listing($this->K, $this->Y, ['from' => '2026-12-01', 'to' => '2027-01-31']);
        $this->assertSame(['Flyers', 'Secret', 'Morning', 'January'], array_column($l['Items'], 'Title'));
        $this->assertArrayHasKey('CampaignName', $l['Items'][0]);
        $this->assertArrayHasKey('EventName', $l['Items'][0]);
        $mine = $this->itemAs($this->member2Y)->listing($this->K, $this->Y, ['from' => '2026-12-01', 'to' => '2027-01-31', 'assignee_id' => -1]);
        $this->assertSame([$a], array_column($mine['Items'], 'ItemId'));
        $print = $this->itemAs($this->member2Y)->listing($this->K, $this->Y, ['from' => '2026-12-01', 'to' => '2027-01-31', 'type' => ['print']]);
        $this->assertSame([$b], array_column($print['Items'], 'ItemId'));
        $byChannel = $this->itemAs($this->member2Y)->listing($this->K, $this->Y, ['from' => '2026-12-01', 'to' => '2027-01-31', 'channel_id' => $ig]);
        $this->assertSame([$a], array_column($byChannel['Items'], 'ItemId'));
        $todo = $this->itemAs($this->member2Y)->listing($this->K, $this->Y, ['from' => '2026-12-01', 'to' => '2027-01-31', 'status' => ['todo']]);
        $this->assertSame([$b], array_column($todo['Items'], 'ItemId'));
        // A private item is never matched on a filter by someone outside its team.
        $kf = $this->itemAs($this->kOfficer)->listing($this->K, $this->Y, ['from' => '2026-12-01', 'to' => '2027-01-31', 'status' => ['draft']]);
        $this->assertSame([$a, $jan], array_column($kf['Items'], 'ItemId'), 'the private draft is left out, no reduced chip either');
        $this->assertSame(1, $this->itemAs($this->member2Y)->listing($this->K, $this->Y, ['from' => '2026-01-01', 'to' => '2027-06-01'])['Status'], 'more than 366 days');
        $this->assertSame(0, $this->itemAs($this->member2Y)->listing($this->K, $this->Y, [])['Status'], 'default range');
        $this->assertNotNull($priv);
    }

    public function testParkRowsFollowATransfer(): void
    {
        $item = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => '2026-12-10']);
        $channel = $this->planChannel($this->K, $this->Y, 'discord', 'Y Discord');
        $campaign = $this->campaign($this->K, $this->Y, 'Y drive');
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_setting (kingdom_id, park_id, default_post_time, needs_ok, onboarding_dismissed, updated_by, updated_at)
                          VALUES ({$this->K}, {$this->Y}, '18:00:00', 0, 0, 0, UTC_TIMESTAMP())");
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_series (kingdom_id, park_id, rule, start_date, until_date, template, created_by, created_at)
                          VALUES ({$this->K}, {$this->Y}, 'weekly', '2026-12-01', '2027-03-01', '{}', {$this->memberY}, UTC_TIMESTAMP())");
        $zItem = $this->planItem($this->K, $this->Z, $this->outsider, ['plan_date' => '2026-12-10']);

        $items = $this->itemAs($this->admin);
        $this->assertSame(5, $items->parkRowCount($this->Y, $this->K2));
        $this->assertTrue($items->onParkTransferred($this->Y, $this->K2));
        $this->assertSame((string) $this->K2, (string) $this->itemRow($item)['kingdom_id']);
        foreach (['imp_plan_channel' => "imp_plan_channel_id = {$channel}", 'imp_plan_campaign' => "imp_plan_campaign_id = {$campaign}",
                  'imp_plan_setting' => "park_id = {$this->Y}", 'imp_plan_series' => "park_id = {$this->Y}"] as $t => $where) {
            $this->assertSame((string) $this->K2, (string) $this->pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . "{$t} WHERE {$where}")->fetchColumn(), $t);
        }
        $this->assertSame((string) $this->K, (string) $this->itemRow($zItem)['kingdom_id'], 'other parks stay');
        $this->assertSame(0, $items->parkRowCount($this->Y, $this->K2));
        $this->assertFalse($items->onParkTransferred(0, $this->K2));
    }

    // -----------------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------------

    private function itemAs(int $uid): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        return $i;
    }

    private function postIn(string $title, string $date): array
    {
        return ['Type' => 'social', 'Title' => $title, 'Date' => $date];
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
    }

    private function campaign(int $k, int $p, string $name): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_campaign (kingdom_id, park_id, name, start_date, end_date, retro_note, created_by, created_at, updated_at)
             VALUES (?, ?, ?, '2026-12-01', '2026-12-31', '', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        )->execute([$k, $p, $name]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * An asset row on $itemId; with $file a real stored JPEG.
     *
     * @return array{0:int, 1:string} [assetId, fileKey]
     */
    private function asset(int $itemId, string $kind, bool $file = true): array
    {
        $key = '';
        if ($file) {
            $s = (new ImpPlanFile())->storeImage($this->planJpeg(300, 200), 'image/jpeg');
            $this->assertSame(0, $s['Status']);
            $key = $s['FileKey'];
            $this->planFx['files'][] = $key;
        }
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_asset (imp_plan_item_id, kind, origin, file_key, width, height, created_by, created_at)
             VALUES (?, ?, 'studio', ?, 300, 200, 0, UTC_TIMESTAMP())"
        )->execute([$itemId, $kind, $key]);
        return [(int) $this->pdo->lastInsertId(), $key];
    }

    private function itemRow(int $itemId): array
    {
        $row = $this->itemRowOrNull($itemId);
        $this->assertNotNull($row, 'item ' . $itemId);
        return $row;
    }

    private function itemRowOrNull(int $itemId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$itemId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<int, string> channel id => caption override */
    private function channelCaptions(int $itemId): array
    {
        $rows = $this->pdo->query(
            'SELECT imp_plan_channel_id, caption_override FROM ' . DB_PREFIX . "imp_plan_item_channel WHERE imp_plan_item_id = {$itemId} ORDER BY imp_plan_channel_id"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $out = [];
        foreach ($rows as $id => $cap) {
            $out[(int) $id] = (string) $cap;
        }
        return $out;
    }

    private function logRows(string $entity, int $id, string $action): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_log WHERE entity = ? AND entity_id = ? AND action = ?');
        $st->execute([$entity, $id, $action]);
        return (int) $st->fetchColumn();
    }

    private function notices(int $itemId, string $kind, int $uid): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_notice WHERE imp_plan_item_id = ? AND kind = ? AND mundane_id = ?');
        $st->execute([$itemId, $kind, $uid]);
        return (int) $st->fetchColumn();
    }
}
