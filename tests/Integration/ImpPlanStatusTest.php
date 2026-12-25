<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner status rules (ImpPlanItem::setStatus / markChannel,
 * planner-design §4.1 rules 1–9, spec PL-M7 / PL-M8): Posted is set only by
 * a person, per channel. Officer sign-off (rule 3's second half, approve,
 * sendBack; spec PL-S7).
 *
 * Org tree: kingdom K (IMP on) with park Y; a Y officer, two members at Y
 * and an outsider at K.
 */
final class ImpPlanStatusTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $memberY = 0;
    private int $member2Y = 0;
    private int $outsider = 0;
    private int $yOfficer = 0;
    private int $ig = 0;
    private int $fb = 0;
    private int $post = 0;
    private int $emptyCaptionPost = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('stsK');
        $this->Y = $this->park($this->K, 'stsY');
        $this->impEnable($this->K);
        $this->memberY = $this->player('stsYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->member2Y = $this->player('stsYMem2', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->member2Y);
        $this->outsider = $this->player('stsOut', $this->Y, $this->K);
        $this->yOfficer = $this->player('stsYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);

        $this->ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Insta');
        $this->fb = $this->planChannel($this->K, $this->Y, 'facebook_page', 'Y Facebook');
        $this->post = $this->newPost('Spring War is coming', 'See you there!', [$this->ig, $this->fb]);
        $this->emptyCaptionPost = $this->newPost('No caption yet', '', [$this->ig]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    public function testEveryTransitionRule(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame(1, $s->setStatus($this->post, 'done')['Status']);                       // rule 1: wrong family
        $this->assertSame(1, $s->setStatus($this->post, 'nonsense')['Status']);
        $r = $s->setStatus($this->emptyCaptionPost, 'ready');                                       // rule 3: readyProblems
        $this->assertSame([1, 'Add a caption first.'], [$r['Status'], $r['Error']]);
        $this->assertSame('draft', $this->itemRow($this->emptyCaptionPost)['status']);
        $this->assertSame(1, $s->setStatus($this->post, 'scheduled')['Status']);                  // rule 4: only from ready
        $ok = $s->setStatus($this->post, 'ready');
        $this->assertSame(0, $ok['Status'], (string) $ok['Error']);
        $this->assertSame('ready', $ok['ItemStatus']);
        $this->assertFalse($ok['AwaitingOk']);
        $this->assertSame('ready', $this->itemRow($this->post)['status']);
        $this->assertSame(1, $s->setStatus($this->post, 'awaiting_ok')['Status']);                // rule 6
        $this->assertSame('scheduled', $s->setStatus($this->post, 'scheduled')['ItemStatus']);   // rule 4 from ready
        $this->assertNull($this->itemRow($this->post)['closed_at']);

        // The image rule: an image-needing channel, no image, no "elsewhere".
        $noImage = $this->newPost('Needs an image', 'Caption here', [$this->ig], 0);
        $r = $s->setStatus($noImage, 'ready');
        $this->assertSame([1, 'Add the image, or tick "Image ready elsewhere".'], [$r['Status'], $r['Error']]);

        // Rule 5: Posted on an item with channels marks every pending channel by the actor.
        $this->assertSame('posted', $s->setStatus($this->post, 'posted')['ItemStatus']);
        foreach ([$this->ig, $this->fb] as $ch) {
            $row = $this->channelRow($this->post, $ch);
            $this->assertSame('posted', $row['state']);
            $this->assertSame($this->memberY, (int) $row['posted_by']);
            $this->assertNotNull($row['posted_at']);
            $this->assertSame('', $row['post_url']);
        }
        $this->assertNotNull($this->itemRow($this->post)['closed_at']);                            // rule 8

        // Task family: To do -> In progress -> Done; Skipped; no post statuses.
        $task = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'print', 'status' => 'todo', 'title' => 'Flyers']);
        $this->assertSame(1, $s->setStatus($task, 'ready')['Status']);
        $this->assertSame(1, $s->setStatus($task, 'posted')['Status']);
        $this->assertSame('in_progress', $s->setStatus($task, 'in_progress')['ItemStatus']);
        $this->assertSame('done', $s->setStatus($task, 'done')['ItemStatus']);
        $this->assertNotNull($this->itemRow($task)['closed_at']);

        // A status change bumps the version, so a stale card can't overwrite it.
        $v = (int) $this->itemRow($this->emptyCaptionPost)['version'];
        $this->assertSame('skipped', $s->setStatus($this->emptyCaptionPost, 'skipped')['ItemStatus']);
        $this->assertSame($v + 1, (int) $this->itemRow($this->emptyCaptionPost)['version']);
        $this->assertNotNull($this->itemRow($this->emptyCaptionPost)['closed_at']);
        // Leaving Skipped needs no unlock and clears closed_at.
        $this->assertSame('draft', $s->setStatus($this->emptyCaptionPost, 'draft')['ItemStatus']);
        $this->assertNull($this->itemRow($this->emptyCaptionPost)['closed_at']);

        // No access, no status.
        $this->assertSame(3, $this->itemAs($this->outsider)->setStatus($this->emptyCaptionPost, 'skipped')['Status']);
    }

    public function testMarkChannelDecidesTheItem(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame(0, $s->setStatus($this->post, 'ready')['Status']);
        $r = $s->markChannel($this->post, $this->ig, 'posted', 'https://www.instagram.com/p/x');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['ready', 'posted'], [$r['ItemStatus'], $r['ChannelState']]);
        $this->assertSame('ready', $this->itemRow($this->post)['status']);                        // facebook still pending
        $this->assertNull($this->itemRow($this->post)['closed_at']);
        $this->assertSame('https://www.instagram.com/p/x', $this->channelRow($this->post, $this->ig)['post_url']);

        $done = $this->itemAs($this->member2Y)->markChannel($this->post, $this->fb, 'skipped');
        $this->assertSame('posted', $done['ItemStatus']);                                          // one posted + one skipped
        $this->assertSame('skipped', $done['ChannelState']);
        $this->assertNotNull($this->itemRow($this->post)['closed_at']);
        $this->assertSame($this->memberY, (int) $this->channelRow($this->post, $this->ig)['posted_by']);
        $this->assertSame(1, $this->logRows($this->post, 'channel_posted'));
        $this->assertSame(1, $this->logRows($this->post, 'channel_skipped'));

        // A non-http link is not stored; an unknown state or a channel not on the item is refused.
        $other = $this->newPost('Another', 'Caption', [$this->ig, $this->fb]);
        $this->assertSame(0, $s->markChannel($other, $this->ig, 'posted', 'javascript:alert(1)')['Status']);
        $this->assertSame('', $this->channelRow($other, $this->ig)['post_url']);
        $this->assertSame(1, $s->markChannel($other, $this->ig, 'gone')['Status']);
        $stray = $this->planChannel($this->K, $this->Y, 'x', 'Y X');
        $this->assertSame(1, $s->markChannel($other, $stray, 'posted')['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->markChannel($other, $this->fb, 'posted')['Status']);
    }

    public function testAllSkippedIsSkippedAndMarkPostedFromDraftIsAllowed(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame('draft', $s->markChannel($this->post, $this->ig, 'skipped')['ItemStatus']);
        $r = $s->markChannel($this->post, $this->fb, 'skipped');
        $this->assertSame('skipped', $r['ItemStatus']);
        $this->assertNotNull($this->itemRow($this->post)['closed_at']);

        // Ruling C1: a Draft with no caption and no image may still be marked posted.
        $this->assertSame('draft', $this->itemRow($this->emptyCaptionPost)['status']);
        $p = $this->itemAs($this->member2Y)->markChannel($this->emptyCaptionPost, $this->ig, 'posted');
        $this->assertSame(0, $p['Status'], (string) $p['Error']);
        $this->assertSame('posted', $p['ItemStatus']);
        $this->assertSame($this->member2Y, (int) $this->channelRow($this->emptyCaptionPost, $this->ig)['posted_by']);

        // Posting one channel of a skipped item makes it Posted.
        $this->assertSame('posted', $s->markChannel($this->post, $this->fb, 'posted')['ItemStatus']);
    }

    public function testMarkingAChannelOnASkippedItemKeepsItSkipped(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame('skipped', $s->setStatus($this->post, 'skipped')['ItemStatus']);   // channels stay pending
        $this->assertSame('pending', $this->channelRow($this->post, $this->ig)['state']);

        // Skipping one channel is not an undo: the item stays Skipped, the version still moves.
        $v = (int) $this->itemRow($this->post)['version'];
        $r = $s->markChannel($this->post, $this->ig, 'skipped');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['skipped', 'skipped'], [$r['ItemStatus'], $r['ChannelState']]);
        $this->assertSame('skipped', $this->itemRow($this->post)['status']);
        $this->assertSame($v + 1, $r['Version']);
        $this->assertSame($v + 1, (int) $this->itemRow($this->post)['version']);
        $this->assertNotNull($this->itemRow($this->post)['closed_at']);

        // A no-op pending on a channel that was already pending changes nothing.
        $r = $s->markChannel($this->post, $this->fb, 'pending');
        $this->assertSame('skipped', $r['ItemStatus']);
        $this->assertSame($v + 1, (int) $this->itemRow($this->post)['version']);
        $this->assertSame(0, $this->logRows($this->post, 'channel_reset'));

        // Undoing the skipped channel is an undo: the post passes rule 3, so Ready.
        $u = $s->markChannel($this->post, $this->ig, 'pending');
        $this->assertSame('ready', $u['ItemStatus']);
        $this->assertNull($this->itemRow($this->post)['closed_at']);
    }

    public function testUndoOnASkippedCaptionlessDraftReturnsToDraft(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame('skipped', $s->setStatus($this->emptyCaptionPost, 'skipped')['ItemStatus']);
        $this->assertSame('skipped', $s->markChannel($this->emptyCaptionPost, $this->ig, 'skipped')['ItemStatus']);
        $u = $s->markChannel($this->emptyCaptionPost, $this->ig, 'pending');
        $this->assertSame(0, $u['Status'], (string) $u['Error']);
        $this->assertSame('draft', $u['ItemStatus']);                                              // rule 3 fails: no caption
        $this->assertSame('draft', $this->itemRow($this->emptyCaptionPost)['status']);
        $this->assertNull($this->itemRow($this->emptyCaptionPost)['closed_at']);

        // The same holds for an undo on a captionless post marked Posted (Ruling C1).
        $this->assertSame('posted', $s->markChannel($this->emptyCaptionPost, $this->ig, 'posted')['ItemStatus']);
        $this->assertSame('draft', $s->markChannel($this->emptyCaptionPost, $this->ig, 'pending')['ItemStatus']);
    }

    public function testClosedToClosedRestampsClosedAt(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame('skipped', $s->setStatus($this->post, 'skipped')['ItemStatus']);
        $old = '2000-01-01 00:00:00';
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET closed_at = '{$old}' WHERE imp_plan_item_id = {$this->post}");
        $this->assertSame('skipped', $s->markChannel($this->post, $this->ig, 'skipped')['ItemStatus']);
        $this->assertSame($old, $this->itemRow($this->post)['closed_at']);                         // no status change, no stamp
        $this->assertSame('posted', $s->markChannel($this->post, $this->fb, 'posted')['ItemStatus']);
        $this->assertNotSame($old, $this->itemRow($this->post)['closed_at']);                      // skipped -> posted stamps

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item SET closed_at = '{$old}' WHERE imp_plan_item_id = {$this->post}");
        $this->assertSame('skipped', $s->setStatus($this->post, 'skipped', true)['ItemStatus']);
        $this->assertNotSame($old, $this->itemRow($this->post)['closed_at']);                      // posted -> skipped stamps
    }

    public function testMarkChannelOnOtherWorkClosesAsDoneAndReopensInProgress(): void
    {
        $s = $this->itemAs($this->memberY);
        $r = $s->create($this->K, $this->Y, [
            'Type' => 'print', 'Title' => 'Flyers to both pages', 'Date' => gmdate('Y-m-d', time() + 7 * 86400),
            'ChannelIds' => [$this->ig, $this->fb],
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $task = (int) $r['ItemId'];
        $this->assertSame('todo', $this->itemRow($task)['status']);

        $this->assertSame('todo', $s->markChannel($task, $this->ig, 'posted')['ItemStatus']);   // fb still pending
        $d = $s->markChannel($task, $this->fb, 'skipped');
        $this->assertSame('done', $d['ItemStatus']);                                                // one posted -> Done, never Posted
        $this->assertNotNull($this->itemRow($task)['closed_at']);
        $this->assertSame(1, $s->markChannel($task, $this->fb, 'posted')['Status']);               // Done is locked

        $u = $s->markChannel($task, $this->ig, 'pending');
        $this->assertSame(0, $u['Status'], (string) $u['Error']);
        $this->assertSame('in_progress', $u['ItemStatus']);
        $this->assertNull($this->itemRow($task)['closed_at']);
    }

    public function testLeavingPostedNeedsUnlockAndReopensTheItem(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame(0, $s->setStatus($this->post, 'ready')['Status']);
        $this->assertSame('posted', $s->setStatus($this->post, 'posted')['ItemStatus']);

        $r = $s->setStatus($this->post, 'ready');
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString('Edit anyway', $r['Error']);
        $this->assertSame('posted', $this->itemRow($this->post)['status']);

        // A locked item takes only an undo (pending) from markChannel.
        $this->assertSame(1, $s->markChannel($this->post, $this->ig, 'skipped')['Status']);

        $u = $s->setStatus($this->post, 'ready', true);
        $this->assertSame(0, $u['Status'], (string) $u['Error']);
        $this->assertSame('ready', $u['ItemStatus']);
        $this->assertNull($this->itemRow($this->post)['closed_at']);

        // Undo one channel on a posted item: it reopens to Ready, the channel is cleared.
        $this->assertSame('posted', $s->setStatus($this->post, 'posted')['ItemStatus']);
        $undo = $s->markChannel($this->post, $this->ig, 'pending');
        $this->assertSame(0, $undo['Status'], (string) $undo['Error']);
        $this->assertSame(['ready', 'pending'], [$undo['ItemStatus'], $undo['ChannelState']]);
        $this->assertNull($this->itemRow($this->post)['closed_at']);
        $row = $this->channelRow($this->post, $this->ig);
        $this->assertSame([0, null, ''], [(int) $row['posted_by'], $row['posted_at'], $row['post_url']]);
        $this->assertSame(1, $this->logRows($this->post, 'channel_reset'));

        // Done needs the same unlock.
        $task = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'other', 'status' => 'todo', 'title' => 'Table at the library']);
        $this->assertSame('done', $s->setStatus($task, 'done')['ItemStatus']);
        $this->assertSame(1, $s->setStatus($task, 'todo')['Status']);
        $this->assertSame('todo', $s->setStatus($task, 'todo', true)['ItemStatus']);
        $this->assertNull($this->itemRow($task)['closed_at']);
    }

    public function testEmptyingTheCaptionOfAReadyItemSendsItBackToDraft(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame(0, $s->setStatus($this->post, 'ready')['Status']);
        $v = (int) $this->itemRow($this->post)['version'];
        $r = $s->update($this->post, ['Caption' => '   '], $v);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('draft', $r['ItemStatus']);
        $this->assertSame('draft', $this->itemRow($this->post)['status']);

        // Scheduled drops too.
        $this->assertSame(0, $s->update($this->post, ['Caption' => 'Back again'], $v + 1)['Status']);
        $this->assertSame(0, $s->setStatus($this->post, 'ready')['Status']);
        $this->assertSame(0, $s->setStatus($this->post, 'scheduled')['Status']);
        $v = (int) $this->itemRow($this->post)['version'];
        $this->assertSame('draft', $s->update($this->post, ['Caption' => ''], $v)['ItemStatus']);
    }

    public function testTypeChangesOnlyFromDraftOrTodo(): void
    {
        $s = $this->itemAs($this->memberY);
        $v = (int) $this->itemRow($this->emptyCaptionPost)['version'];
        $r = $s->update($this->emptyCaptionPost, ['Type' => 'print'], $v);
        $this->assertSame([0, 'todo'], [$r['Status'], $r['ItemStatus']]);                           // draft -> todo
        $r = $s->update($this->emptyCaptionPost, ['Type' => 'social'], $v + 1);
        $this->assertSame([0, 'draft'], [$r['Status'], $r['ItemStatus']]);                          // todo -> draft

        $this->assertSame(0, $s->setStatus($this->post, 'ready')['Status']);
        $v = (int) $this->itemRow($this->post)['version'];
        $this->assertSame(1, $s->update($this->post, ['Type' => 'press'], $v)['Status']);
        $this->assertSame('social', $this->itemRow($this->post)['type']);

        $task = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'print', 'status' => 'in_progress', 'title' => 'Posters']);
        $this->assertSame(1, $s->update($task, ['Type' => 'social'], 1)['Status']);
    }

    public function testNothingEverSetsPostedWithoutAnActor(): void
    {
        $past = gmdate('Y-m-d', time() - 3 * 86400);
        $item = $this->planItem($this->K, $this->Y, $this->memberY, [
            'status' => 'ready', 'caption' => 'Went out?', 'image_elsewhere' => 1, 'plan_date' => $past,
        ]);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state)
                          VALUES ({$item}, {$this->ig}, '', 'pending')");
        $s = $this->itemAs($this->memberY);
        $g = $s->get($item);
        $this->assertSame(0, $g['Status'], (string) $g['Error']);
        $this->assertSame('ready', $g['Item']['Status']);
        $this->assertTrue($g['Item']['PastDue']);
        $c = $s->calendar($this->K, $this->Y, gmdate('Y-m-d', time() - 10 * 86400), gmdate('Y-m-d', time() + 10 * 86400));
        $this->assertSame(0, $c['Status']);
        $this->assertContains($item, array_column($c['Items'], 'ItemId'));
        $this->assertSame(0, $s->listing($this->K, $this->Y, [])['Status']);
        $row = $this->itemRow($item);
        $this->assertSame('ready', $row['status']);
        $this->assertNull($row['closed_at']);
        $this->assertSame('pending', $this->channelRow($item, $this->ig)['state']);
        $this->assertSame(0, (int) $this->channelRow($item, $this->ig)['posted_by']);

        // setStatus / markChannel take no date: their signatures name a person (the actor) only.
        foreach (['setStatus', 'markChannel'] as $m) {
            foreach ((new ReflectionMethod(ImpPlanItem::class, $m))->getParameters() as $param) {
                $this->assertDoesNotMatchRegularExpression('/date|time|when|at$/i', $param->getName());
            }
        }
    }

    public function testLogRecordsVia(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame(0, $s->setStatus($this->post, 'ready', false, 'hub')['Status']);
        $this->assertSame(0, $s->setStatus($this->post, 'scheduled', false, 'chip')['Status']);
        $this->assertSame(0, $s->setStatus($this->post, 'ready', false, 'bogus')['Status']);
        $log = $this->statusLog($this->post);
        $this->assertCount(3, $log);
        $this->assertSame(['from' => 'draft', 'to' => 'ready', 'via' => 'hub'], array_intersect_key($log[0], ['from' => 1, 'to' => 1, 'via' => 1]));
        $this->assertSame('Spring War is coming', $log[0]['title']);
        $this->assertSame('chip', $log[1]['via']);
        $this->assertSame('item', $log[2]['via']);                                               // unknown via -> item

        // markChannel closing the item logs the status change with its via too.
        $s->markChannel($this->post, $this->ig, 'posted', '', 'kit');
        $s->markChannel($this->post, $this->fb, 'posted', '', 'kit');
        $log = $this->statusLog($this->post);
        $last = end($log);
        $this->assertSame(['ready', 'posted', 'kit'], [$last['from'], $last['to'], $last['via']]);
        $ch = $this->pdo->query('SELECT detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = {$this->post} AND action = 'channel_posted' ORDER BY imp_plan_log_id LIMIT 1")->fetchColumn();
        $d = json_decode((string) $ch, true);
        $this->assertSame(['Y Insta', 'kit'], [$d['channel'], $d['via']]);
    }

    public function testStatusLabel(): void
    {
        $this->assertSame('Draft', ImpPlanItem::statusLabel('draft'));
        $this->assertSame('Waiting for OK', ImpPlanItem::statusLabel('awaiting_ok'));
        $this->assertSame('Posted', ImpPlanItem::statusLabel('posted'));
        $this->assertSame('To do', ImpPlanItem::statusLabel('todo'));
        $this->assertSame('In progress', ImpPlanItem::statusLabel('in_progress'));
        $this->assertSame('Skipped', ImpPlanItem::statusLabel('skipped'));
        $this->assertSame('', ImpPlanItem::statusLabel('nope'));
    }

    // -----------------------------------------------------------------------
    // Officer sign-off (PL-S7)
    // -----------------------------------------------------------------------

    public function testSignOff(): void
    {
        $officerPost = $this->newPostBy($this->yOfficer, 'Officer post', 'From the officer', [$this->ig]);
        $post2 = $this->newPost('Second post', 'Another caption', [$this->ig]);
        $set = $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => true]);
        $this->assertSame(0, $set['Status'], (string) ($set['Error'] ?? ''));

        $r = $this->itemAs($this->memberY)->setStatus($this->post, 'ready');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame(['awaiting_ok', true], [$r['ItemStatus'], $r['AwaitingOk']]);
        $row = $this->itemRow($this->post);
        $this->assertSame('awaiting_ok', $row['status']);
        $this->assertSame($this->memberY, (int) $row['ok_requested_by']);
        $log = $this->statusLog($this->post);
        $last = $log[count($log) - 1];
        $this->assertSame(['draft', 'awaiting_ok'], [$last['from'], $last['to']]);
        // Asking again changes nothing; a member can't jump the OK to Scheduled.
        $again = $this->itemAs($this->memberY)->setStatus($this->post, 'ready');
        $this->assertSame(['awaiting_ok', true], [$again['ItemStatus'], $again['AwaitingOk']]);
        $skip = $this->itemAs($this->memberY)->setStatus($this->post, 'scheduled');
        $this->assertSame([1, 'Only an officer can skip the OK.'], [$skip['Status'], $skip['Error']]);

        $own = $this->itemAs($this->yOfficer)->setStatus($officerPost, 'ready');                    // a manager's own
        $this->assertSame(['ready', false], [$own['ItemStatus'], $own['AwaitingOk']]);

        $this->assertSame(0, $this->itemAs($this->memberY)->setStatus($post2, 'ready')['Status']);
        $back = $this->itemAs($this->yOfficer)->sendBack($this->post, '   ');                       // needs a note
        $this->assertSame([1, 'Say what needs changing.'], [$back['Status'], $back['Error']]);
        $this->assertSame(3, $this->itemAs($this->memberY)->approve($post2)['Status']);              // members can't OK
        $this->assertSame(3, $this->itemAs($this->member2Y)->sendBack($post2, 'No')['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->approve($post2)['Status']);

        $ok = $this->itemAs($this->yOfficer)->approve($this->post);
        $this->assertSame(0, $ok['Status'], (string) ($ok['Error'] ?? ''));
        $this->assertSame('ready', $ok['ItemStatus']);
        $row = $this->itemRow($this->post);
        $this->assertSame('ready', $row['status']);
        $this->assertSame($this->yOfficer, (int) $row['approved_by']);
        $this->assertNotNull($row['approved_at']);
        $this->assertSame((int) $row['version'], $ok['Version']);
        $this->assertSame(1, $this->logRows($this->post, 'ok'));
        // Only an item waiting for the OK can be approved or sent back.
        $this->assertSame(1, $this->itemAs($this->yOfficer)->approve($this->post)['Status']);
        $this->assertSame(1, $this->itemAs($this->yOfficer)->sendBack($officerPost, 'Fix it')['Status']);
        // Once approved, the member carries on from Ready.
        $this->assertSame('scheduled', $this->itemAs($this->memberY)->setStatus($this->post, 'scheduled')['ItemStatus']);

        // Without sign-off, a member's Ready is Ready again.
        $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => false]);
        $p3 = $this->newPost('Third post', 'Caption three', [$this->ig]);
        $plain = $this->itemAs($this->memberY)->setStatus($p3, 'ready');
        $this->assertSame(['ready', false], [$plain['ItemStatus'], $plain['AwaitingOk']]);
    }

    /** With sign-off on, nothing a member does takes a post out the door before the officer's OK. */
    public function testAMemberCannotPostAroundTheSignOff(): void
    {
        $this->assertSame(0, $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => true])['Status']);
        $m = $this->itemAs($this->memberY);
        $refused = "This post needs an officer's OK before it goes out. Mark it Ready to ask for one.";

        foreach (['draft', 'awaiting_ok'] as $from) {
            $this->assertSame($from, $this->itemRow($this->post)['status']);
            $r = $m->setStatus($this->post, 'posted');
            $this->assertSame([1, $refused], [$r['Status'], $r['Error']], $from);
            $r = $m->markChannel($this->post, $this->ig, 'posted');
            $this->assertSame([1, $refused], [$r['Status'], $r['Error']], $from . ' by channel');
            $this->assertSame($from, $this->itemRow($this->post)['status']);
            $this->assertSame('pending', $this->channelRow($this->post, $this->ig)['state']);
            $m->setStatus($this->post, 'ready');
        }

        // By way of Skipped: still refused, and undoing a skip lands on Draft, not Ready.
        $two = $this->newPost('Second post', 'Another caption', [$this->ig]);
        $this->assertSame('skipped', $m->setStatus($two, 'skipped')['ItemStatus']);
        $this->assertSame(1, $m->setStatus($two, 'posted')['Status']);
        $three = $this->newPost('Third post', 'One more caption', [$this->ig]);
        $this->assertSame('skipped', $m->markChannel($three, $this->ig, 'skipped')['ItemStatus']);
        $this->assertSame('draft', $m->markChannel($three, $this->ig, 'pending')['ItemStatus']);

        // An officer needs nobody's OK; after the OK the member carries on, undo included.
        $this->assertSame('posted', $this->itemAs($this->yOfficer)->setStatus($three, 'posted')['ItemStatus']);
        $this->assertSame('ready', $this->itemAs($this->yOfficer)->approve($this->post)['ItemStatus']);
        $this->assertSame(0, $m->markChannel($this->post, $this->ig, 'posted')['Status']);
        $this->assertSame('posted', $m->markChannel($this->post, $this->fb, 'posted')['ItemStatus']);
        $this->assertSame('ready', $m->markChannel($this->post, $this->fb, 'pending')['ItemStatus']);
        // Work that is not a post has no sign-off.
        $task = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'print', 'status' => 'todo', 'title' => 'Flyer']);
        $this->assertSame('done', $m->setStatus($task, 'done')['ItemStatus']);
    }

    public function testSendBackReturnsToDraftWithTheNoteAndTellsTheRequester(): void
    {
        $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => true]);
        $this->assertSame('awaiting_ok', $this->itemAs($this->memberY)->setStatus($this->post, 'ready')['ItemStatus']);

        $r = $this->itemAs($this->yOfficer)->sendBack($this->post, '  Please add the date to the caption.  ');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('draft', $r['ItemStatus']);
        $row = $this->itemRow($this->post);
        $this->assertSame('draft', $row['status']);
        $this->assertSame('Please add the date to the caption.', $row['sendback_note']);
        $this->assertSame((int) $row['version'], $r['Version']);
        $this->assertSame(1, $this->logRows($this->post, 'sent_back'));

        $st = $this->pdo->prepare('SELECT message, link FROM ' . DB_PREFIX . "notification WHERE mundane_id = ? AND type = 'imp_plan'");
        $st->execute([$this->memberY]);
        $notes = $st->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $notes);
        $this->assertSame('Sent back: Spring War is coming — Please add the date to the caption.', $notes[0]['message']);
        $this->assertStringContainsString('ImpPlan/item/p' . $this->Y . '&id=' . $this->post, $notes[0]['link']);

        // A note is clipped to 300 characters; a second round notifies again.
        $this->assertSame('awaiting_ok', $this->itemAs($this->memberY)->setStatus($this->post, 'ready')['ItemStatus']);
        $this->assertSame('', $this->itemRow($this->post)['sendback_note']);                     // a new request clears the old note
        $this->assertSame(0, $this->itemAs($this->yOfficer)->sendBack($this->post, str_repeat('x', 400))['Status']);
        $this->assertSame(300, mb_strlen($this->itemRow($this->post)['sendback_note']));
        $st->execute([$this->memberY]);
        $this->assertCount(2, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testAwaitingOkListsWaitingItemsForManagersOnly(): void
    {
        $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => true]);
        $this->itemAs($this->memberY)->setStatus($this->post, 'ready');
        $r = $this->itemAs($this->yOfficer)->awaitingOk($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame([$this->post], array_column($r['Items'], 'ItemId'));
        $this->assertSame('awaiting_ok', $r['Items'][0]['Status']);
        $this->assertSame($this->memberY, $r['Items'][0]['OkRequestedBy']);
        $this->assertStringContainsString('stsYMem', $r['Items'][0]['OkRequestedByPersona']);
        $this->assertSame(3, $this->itemAs($this->memberY)->awaitingOk($this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->itemAs($this->outsider)->awaitingOk($this->K, $this->Y)['Status']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** A social Draft at Y made by memberY through create(), with channels. */
    private function newPost(string $title, string $caption, array $channels, int $imageElsewhere = 1): int
    {
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => $title, 'Date' => gmdate('Y-m-d', time() + 7 * 86400),
            'Caption' => $caption, 'ChannelIds' => $channels, 'ImageElsewhere' => $imageElsewhere,
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['ItemId'];
    }

    /** A social Draft at Y made by $uid through create(), with channels and the image ticked elsewhere. */
    private function newPostBy(int $uid, string $title, string $caption, array $channels): int
    {
        $r = $this->itemAs($uid)->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => $title, 'Date' => gmdate('Y-m-d', time() + 7 * 86400),
            'Caption' => $caption, 'ChannelIds' => $channels, 'ImageElsewhere' => 1,
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        return (int) $r['ItemId'];
    }

    private function channelAs(int $uid): ImpPlanChannel
    {
        $c = new ImpPlanChannel();
        $c->setActor($uid);
        return $c;
    }

    private function itemAs(int $uid): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($uid);
        return $i;
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$k, $p, $uid]);
    }

    private function itemRow(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$itemId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'item ' . $itemId);
        return $row;
    }

    private function channelRow(int $itemId, int $channelId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ? AND imp_plan_channel_id = ?');
        $st->execute([$itemId, $channelId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'channel ' . $channelId . ' on item ' . $itemId);
        return $row;
    }

    private function logRows(int $itemId, string $action): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = ? AND action = ?");
        $st->execute([$itemId, $action]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string, mixed>> the item's 'status' log details, oldest first */
    private function statusLog(int $itemId): array
    {
        $st = $this->pdo->prepare('SELECT detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = ? AND action = 'status' ORDER BY imp_plan_log_id");
        $st->execute([$itemId]);
        return array_map(static fn ($d): array => (array) json_decode((string) $d, true), $st->fetchAll(PDO::FETCH_COLUMN));
    }
}
