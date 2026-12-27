<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner item rules found in the suite's final review
 * (ImpPlanItem::update / markChannel):
 *  - rule 7 runs only when a channel's state changes, so a link added to a
 *    posted channel leaves a reopened item where it is;
 *  - Ruling G04: under officer sign-off, a member's content edit on an OK'd
 *    Ready / Scheduled item sends it back to Waiting for OK; a manager's
 *    edit, or a member's edit of anything else, keeps the OK.
 *
 * Org tree: kingdom K (IMP on) with park Y; a Y officer and a member at Y.
 */
final class ImpPlanItemRulesTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $memberY = 0;
    private int $yOfficer = 0;
    private int $ig = 0;
    private int $fb = 0;
    private int $post = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('rulK');
        $this->Y = $this->park($this->K, 'rulY');
        $this->impEnable($this->K);
        $this->memberY = $this->player('rulYMem', $this->Y, $this->K);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$this->K, $this->Y, $this->memberY]);
        $this->yOfficer = $this->player('rulYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);

        $this->ig = $this->planChannel($this->K, $this->Y, 'instagram', 'Y Insta');
        $this->fb = $this->planChannel($this->K, $this->Y, 'facebook_page', 'Y Facebook');
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => 'Spring War is coming', 'Date' => gmdate('Y-m-d', time() + 7 * 86400),
            'Caption' => 'See you there!', 'ChannelIds' => [$this->ig, $this->fb], 'ImageElsewhere' => 1,
        ]);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->post = (int) $r['ItemId'];
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    public function testALinkOnAPostedChannelLeavesAReopenedItemReady(): void
    {
        $s = $this->itemAs($this->memberY);
        $this->assertSame('ready', $s->setStatus($this->post, 'ready')['ItemStatus']);
        $this->assertSame('posted', $s->setStatus($this->post, 'posted')['ItemStatus']);
        $reopen = $s->setStatus($this->post, 'ready', true);
        $this->assertSame([0, 'ready'], [$reopen['Status'], $reopen['ItemStatus']], (string) ($reopen['Error'] ?? ''));
        $this->assertSame('posted', $this->channelRow($this->ig)['state'], 'reopening keeps the channel marks');
        $v = (int) $this->itemRow()['version'];
        $statusLogs = $this->logRows('status');

        $r = $s->markChannel($this->post, $this->ig, 'posted', 'https://example.com/p/1');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame(['ready', 'posted'], [$r['ItemStatus'], $r['ChannelState']]);
        $row = $this->itemRow();
        $this->assertSame('ready', $row['status']);
        $this->assertNull($row['closed_at']);
        $this->assertSame($v + 1, (int) $row['version'], 'the new link still bumps the version');
        $this->assertSame($v + 1, $r['Version']);
        $this->assertSame('https://example.com/p/1', $this->channelRow($this->ig)['post_url']);
        $this->assertSame($statusLogs, $this->logRows('status'), 'no status change logged');

        // Re-marking a posted channel without a link changes nothing at all.
        $same = $s->markChannel($this->post, $this->fb, 'posted');
        $this->assertSame(['ready', $v + 1], [$same['ItemStatus'], $same['Version']]);
        $this->assertSame('ready', $this->itemRow()['status']);

        // A real state change still runs rule 7: undo then re-post closes the item again.
        $this->assertSame('ready', $s->markChannel($this->post, $this->ig, 'pending')['ItemStatus']);
        $this->assertSame('posted', $s->markChannel($this->post, $this->ig, 'posted')['ItemStatus']);
    }

    public function testAMembersContentEditOnAnApprovedItemAsksForTheOkAgain(): void
    {
        $this->assertSame(0, $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => true])['Status']);
        $this->approvedReady();

        // A member changes the caption: back to Waiting for OK, the approval cleared.
        $r = $this->itemAs($this->memberY)->update($this->post, ['Caption' => 'See you there, bring water!'], $this->version());
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame('awaiting_ok', $r['ItemStatus']);
        $row = $this->itemRow();
        $this->assertSame(['awaiting_ok', 0, $this->memberY, 'See you there, bring water!'], [$row['status'], (int) $row['approved_by'], (int) $row['ok_requested_by'], $row['caption']]);
        $this->assertNull($row['approved_at']);
        $this->assertSame((int) $row['version'], $r['Version']);
        $log = $this->statusLog();
        $last = $log[count($log) - 1];
        $this->assertSame(['ready', 'awaiting_ok', 'edited'], [$last['from'], $last['to'], $last['reason']]);
        $reminders = new ImpPlanReminder();
        $reminders->setActor($this->yOfficer);
        $this->assertSame([$this->post], array_column($reminders->needsYou($this->K, $this->Y), 'ItemId'));

        // Scheduled too, and a channel caption counts as content.
        $this->approvedReady();
        $this->assertSame('scheduled', $this->itemAs($this->memberY)->setStatus($this->post, 'scheduled')['ItemStatus']);
        $r = $this->itemAs($this->memberY)->update($this->post, ['ChannelIds' => [$this->ig, $this->fb], 'ChannelCaptions' => [$this->ig => 'IG only words']], $this->version());
        $this->assertSame([0, 'awaiting_ok'], [$r['Status'], $r['ItemStatus']]);
        $this->assertSame(0, (int) $this->itemRow()['approved_by']);

        // So does a changed channel set.
        $this->approvedReady();
        $r = $this->itemAs($this->memberY)->update($this->post, ['ChannelIds' => [$this->ig]], $this->version());
        $this->assertSame('awaiting_ok', $r['ItemStatus']);

        // Resending the same captions, or editing the title or notes, keeps the OK.
        $this->itemAs($this->memberY)->update($this->post, ['ChannelIds' => [$this->ig, $this->fb]], $this->version());
        $this->approvedReady();
        $r = $this->itemAs($this->memberY)->update($this->post, [
            'Title' => 'Spring War is nearly here', 'Notes' => 'check the date',
            'ChannelIds' => [$this->ig, $this->fb], 'ChannelCaptions' => [$this->ig => 'IG only words'],
        ], $this->version());
        $this->assertSame([0, 'ready'], [$r['Status'], $r['ItemStatus']]);
        $this->assertSame($this->yOfficer, (int) $this->itemRow()['approved_by']);

        // A manager's content edit keeps the OK.
        $r = $this->itemAs($this->yOfficer)->update($this->post, ['Caption' => 'Officer polish'], $this->version());
        $this->assertSame([0, 'ready'], [$r['Status'], $r['ItemStatus']]);
        $row = $this->itemRow();
        $this->assertSame(['ready', $this->yOfficer], [$row['status'], (int) $row['approved_by']]);
        $this->assertNotNull($row['approved_at']);

        // Without sign-off a member's edit keeps Ready.
        $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => false]);
        $r = $this->itemAs($this->memberY)->update($this->post, ['Caption' => 'No OK needed now'], $this->version());
        $this->assertSame([0, 'ready'], [$r['Status'], $r['ItemStatus']]);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** The member asks for the OK and the Y officer gives it: the post is Ready, approved. */
    private function approvedReady(): void
    {
        $this->assertSame('awaiting_ok', $this->itemAs($this->memberY)->setStatus($this->post, 'ready')['ItemStatus']);
        $ok = $this->itemAs($this->yOfficer)->approve($this->post);
        $this->assertSame([0, 'ready'], [$ok['Status'], $ok['ItemStatus']], (string) ($ok['Error'] ?? ''));
        $this->assertSame($this->yOfficer, (int) $this->itemRow()['approved_by']);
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

    private function version(): int
    {
        return (int) $this->itemRow()['version'];
    }

    private function itemRow(): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = ?');
        $st->execute([$this->post]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        return $row;
    }

    private function channelRow(int $channelId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = ? AND imp_plan_channel_id = ?');
        $st->execute([$this->post, $channelId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        return $row;
    }

    private function logRows(string $action): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = ? AND action = ?");
        $st->execute([$this->post, $action]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string, mixed>> the item's 'status' log details, oldest first */
    private function statusLog(): array
    {
        $st = $this->pdo->prepare('SELECT detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'item' AND entity_id = ? AND action = 'status' ORDER BY imp_plan_log_id");
        $st->execute([$this->post]);
        return array_map(static fn ($d): array => (array) json_decode((string) $d, true), $st->fetchAll(PDO::FETCH_COLUMN));
    }
}
