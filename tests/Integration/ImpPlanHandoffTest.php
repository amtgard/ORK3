<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner's studio handoff object and Press Kit links (ImpPlanItem::
 * handoff, linkKit, addKit, kitUses; planner-design §5.3 and §10.1 A/D;
 * spec §7.4 item 3, §7.7).
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z. A K officer, a member at
 * K, a member at Y, a member at Z and an outsider.
 */
final class ImpPlanHandoffTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $kOfficer = 0;
    private int $memberK = 0;
    private int $memberY = 0;
    private int $memberZ = 0;
    private int $outsider = 0;

    private int $insta = 0;
    private int $xChan = 0;
    private int $post = 0;
    private int $postedItem = 0;

    /** ork_imp_press_item rows this test made. @var list<int> */
    private array $kitIds = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('hofK');
        $this->Y = $this->park($this->K, 'hofY');
        $this->Z = $this->park($this->K, 'hofZ');
        $this->impEnable($this->K);

        $this->kOfficer = $this->player('hofKOff', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K);
        $this->memberK = $this->player('hofKMem', $this->Y, $this->K);
        $this->member($this->K, 0, $this->memberK);
        $this->memberY = $this->player('hofYMem', $this->Y, $this->K);
        $this->member($this->K, $this->Y, $this->memberY);
        $this->memberZ = $this->player('hofZMem', $this->Z, $this->K);
        $this->member($this->K, $this->Z, $this->memberZ);
        $this->outsider = $this->player('hofOut', $this->Z, $this->K);

        $this->insta = $this->planChannel($this->K, $this->Y, 'instagram', 'Instagram @hofy');
        $this->xChan = $this->planChannel($this->K, $this->Y, 'x', 'X @hofy');
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => 'Park day blast', 'Date' => '2026-12-17', 'Time' => '19:00', 'Tz' => 'America/Chicago',
            'ChannelIds' => [$this->insta, $this->xChan],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->post = (int) $r['ItemId'];
        $this->postedItem = $this->planItem($this->K, $this->Y, $this->memberY, ['title' => 'Already out', 'status' => 'posted']);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            if ($this->kitIds !== []) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_press_item WHERE imp_press_item_id IN (' . implode(',', $this->kitIds) . ')');
            }
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // handoff
    // -----------------------------------------------------------------------

    public function testHandoffForASocialPostListsTheSizesItsChannelsNeed(): void
    {
        $h = $this->itemAs($this->memberY)->handoff($this->post, $this->K, $this->Y);
        $this->assertNotNull($h);
        $this->assertSame('image', $h['Kind']);
        $this->assertSame(['ig_portrait', 'landscape'], array_column($h['Sizes'], 'Key'));
        $this->assertSame(['Instagram @hofy'], $h['Sizes'][0]['Channels']);
        $this->assertSame(['X @hofy'], $h['Sizes'][1]['Channels']);
        $this->assertSame(10, $h['Remaining']);
        $this->assertSame('ImpPlan/item/p' . $this->Y . '&id=' . $this->post, $h['BackRoute']);
        $this->assertSame($this->post, $h['ItemId']);
        $this->assertSame('Park day blast', $h['Title']);
        $this->assertSame('Thu, Dec 17 · 7:00 PM', $h['DateLabel']);
        $this->assertSame('Instagram @hofy, X @hofy', $h['ChannelsLabel']);
        $this->assertSame('', $h['Format']);
        $this->assertSame(0, $h['ReplaceAssetId']);
        foreach (['EventId', 'EventDetailId'] as $k) {
            $this->assertSame(0, $h[$k]);
        }
    }

    public function testDetailsSizeComesFirstAndSizesAreDistinct(): void
    {
        $fb = $this->planChannel($this->K, $this->Y, 'facebook_page', 'Facebook hofy');
        $id = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'social', 'Title' => 'Square first', 'Date' => '2026-12-18',
            'ChannelIds' => [$this->insta, $fb], 'Details' => ['size' => 'ig_square'],
        ])['ItemId'];
        $h = $this->itemAs($this->memberY)->handoff($id, $this->K, $this->Y);
        $this->assertSame(['ig_square', 'ig_portrait'], array_column($h['Sizes'], 'Key'));
        $this->assertSame([], $h['Sizes'][0]['Channels']);
        $this->assertSame(['Facebook hofy', 'Instagram @hofy'], $h['Sizes'][1]['Channels']);
        $this->assertSame('Fri, Dec 18', $h['DateLabel']);                                // untimed
    }

    public function testHandoffIsNullOutsideTheScopeForALockedItemAndForAReader(): void
    {
        $this->assertNull($this->itemAs($this->memberY)->handoff($this->post, $this->K, $this->Z));
        $this->assertNull($this->itemAs($this->memberY)->handoff($this->postedItem, $this->K, $this->Y));
        $this->assertNull($this->itemAs($this->memberK)->handoff($this->post, $this->K, $this->Y));   // a kingdom member reads, does not edit
        $this->assertNull($this->itemAs($this->outsider)->handoff($this->post, $this->K, $this->Y));
        $this->assertNull($this->itemAs($this->memberY)->handoff(999999999, $this->K, $this->Y));
        $this->assertNotNull($this->itemAs($this->kOfficer)->handoff($this->post, $this->K, $this->Y)); // climbed authority (R28)
    }

    public function testReplaceAndRemainingCountTheItemsImages(): void
    {
        $img = $this->assetRow($this->post, 'image');
        $this->assetRow($this->post, 'image');
        $this->assetRow($this->post, 'pdf');
        $h = $this->itemAs($this->memberY)->handoff($this->post, $this->K, $this->Y);
        $this->assertSame(8, $h['Remaining']);
        $this->assertSame(0, $h['ReplaceAssetId']);

        $r = $this->itemAs($this->memberY)->handoff($this->post, $this->K, $this->Y, $img);
        $this->assertSame($img, $r['ReplaceAssetId']);
        $this->assertSame(9, $r['Remaining']);                                            // the replaced slot is free again

        $pdf = $this->assetRow($this->post, 'pdf');
        $notImage = $this->itemAs($this->memberY)->handoff($this->post, $this->K, $this->Y, $pdf);
        $this->assertSame(0, $notImage['ReplaceAssetId']);                               // the studios replace images only
        $this->assertSame(8, $notImage['Remaining']);

        $other = $this->itemAs($this->memberY)->create($this->K, $this->Y, ['Title' => 'Other', 'Date' => '2026-12-19'])['ItemId'];
        $foreign = $this->assetRow($other, 'image');
        $this->assertSame(0, $this->itemAs($this->memberY)->handoff($this->post, $this->K, $this->Y, $foreign)['ReplaceAssetId']);
    }

    public function testPrintAndPressKinds(): void
    {
        [$eventId, $detailId] = $this->planEvent($this->K, $this->Y, 'Hof Feast', '2026-12-20 10:00:00', '2026-12-20 18:00:00');
        $print = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'print', 'Title' => 'Feast flyers', 'Date' => '2026-12-12',
            'Details' => ['format' => 'letter', 'quantity' => 40], 'EventDetailId' => $detailId,
        ]);
        $this->assertSame(0, $print['Status'], (string) $print['Error']);
        $h = $this->itemAs($this->memberY)->handoff($print['ItemId'], $this->K, $this->Y);
        $this->assertSame('print', $h['Kind']);
        $this->assertSame('letter', $h['Format']);
        $this->assertSame([], $h['Sizes']);
        $this->assertSame($eventId, $h['EventId']);
        $this->assertSame($detailId, $h['EventDetailId']);

        $press = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'press', 'Title' => 'Pitch the Gazette', 'Date' => '2026-12-13', 'Details' => ['outlet' => 'Hof Gazette'],
        ])['ItemId'];
        $h = $this->itemAs($this->memberY)->handoff($press, $this->K, $this->Y);
        $this->assertSame('press', $h['Kind']);
        $this->assertSame('', $h['Format']);

        $listing = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'listing', 'Title' => 'FB event', 'Date' => '2026-12-14', 'Details' => ['venue' => 'facebook_event'],
        ])['ItemId'];
        $h = $this->itemAs($this->memberY)->handoff($listing, $this->K, $this->Y);
        $this->assertSame('image', $h['Kind']);
        $this->assertSame([['Key' => 'fb_event', 'Channels' => []]], $h['Sizes']);
    }

    // -----------------------------------------------------------------------
    // Press Kit links
    // -----------------------------------------------------------------------

    public function testLinkKitReplacesTheSetAndKitUsesReadsItBack(): void
    {
        $press = $this->pressItemFor('Pitch to the Hof Gazette', 'Hof Gazette', '2026-12-15');
        $a = $this->kitRow($this->K, $this->Y, 'Fact sheet');
        $b = $this->kitRow($this->K, $this->Y, 'Spring release');
        $c = $this->kitRow($this->K, 0, 'Kingdom fact sheet');                           // a kingdom entry the park team can see

        $r = $this->itemAs($this->memberY)->linkKit($press, [['Id' => $a, 'Label' => 'Fact sheet'], ['Id' => $b, 'Label' => 'Release']]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([['Id' => $a, 'Label' => 'Fact sheet'], ['Id' => $b, 'Label' => 'Release']], $r['Kit']);
        $this->assertSame($r['Kit'], $this->itemAs($this->memberY)->get($press)['Item']['Kit']);

        $r = $this->itemAs($this->memberY)->linkKit($press, [['Id' => $b, 'Label' => 'Release v2'], ['Id' => $c, 'Label' => 'Kingdom']]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertEqualsCanonicalizing([$b, $c], array_column($r['Kit'], 'Id'));
        $this->assertSame('Release v2', $this->kitLabel($press, $b));
        $this->assertSame(0, $this->kitCount($press, $a));

        $uses = $this->itemAs($this->memberY)->kitUses($b);
        $this->assertSame([[
            'ItemId' => $press, 'Token' => 'p' . $this->Y, 'Title' => 'Pitch to the Hof Gazette', 'Outlet' => 'Hof Gazette', 'Date' => '2026-12-15',
        ]], $uses);
        $this->assertSame([], $this->itemAs($this->memberY)->kitUses($a));
        $this->assertSame([], $this->itemAs($this->memberZ)->kitUses($b));                // a sibling park cannot read Y's plan
        $this->assertSame([$press], array_column($this->itemAs($this->memberK)->kitUses($b), 'ItemId'));   // roll-up reader

        $this->assertSame(0, $this->itemAs($this->memberY)->linkKit($press, [])['Status']);
        $this->assertSame([], $this->itemAs($this->memberY)->get($press)['Item']['Kit']);
    }

    public function testLinkKitRefusals(): void
    {
        $press = $this->pressItemFor('Pitch', 'Gazette', '2026-12-15');
        $a = $this->kitRow($this->K, $this->Y, 'Fact sheet');
        $zEntry = $this->kitRow($this->K, $this->Z, 'Sibling sheet');

        $this->assertSame(3, $this->itemAs($this->memberK)->linkKit($press, [['Id' => $a, 'Label' => 'x']])['Status']);   // reader
        $this->assertSame(3, $this->itemAs($this->outsider)->linkKit($press, [['Id' => $a, 'Label' => 'x']])['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->linkKit($press, [['Id' => 0, 'Label' => 'x']])['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->linkKit($press, [['Id' => 987654321, 'Label' => 'x']])['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->linkKit($press, [['Id' => $zEntry, 'Label' => 'x']])['Status']);  // not visible to Y's team
        $eleven = [];
        for ($i = 0; $i < 11; $i++) {
            $eleven[] = ['Id' => $this->kitRow($this->K, $this->Y, 'Entry ' . $i), 'Label' => 'Entry ' . $i];
        }
        $this->assertSame(1, $this->itemAs($this->memberY)->linkKit($press, $eleven)['Status']);
        $this->assertSame(0, $this->kitCount($press));

        $locked = $this->planItem($this->K, $this->Y, $this->memberY, ['type' => 'press', 'status' => 'done']);
        $this->assertSame(0, $this->itemAs($this->memberY)->linkKit($locked, [['Id' => $a, 'Label' => 'Fact sheet']])['Status']);   // any status

        $long = str_repeat('é', 200);
        $r = $this->itemAs($this->memberY)->linkKit($press, [['Id' => $a, 'Label' => $long]]);
        $this->assertSame(160, mb_strlen($r['Kit'][0]['Label']));
    }

    public function testAddKitAddsOrRelabelsOneLink(): void
    {
        $press = $this->pressItemFor('Pitch', 'Gazette', '2026-12-15');
        $a = $this->kitRow($this->K, $this->Y, 'Fact sheet');
        $b = $this->kitRow($this->K, $this->Y, 'Release');
        $this->assertSame(0, $this->itemAs($this->memberY)->addKit($press, $a, 'Fact sheet')['Status']);
        $r = $this->itemAs($this->memberY)->addKit($press, $b, 'Release');
        $this->assertSame([$a, $b], array_column($r['Kit'], 'Id'));
        $r = $this->itemAs($this->memberY)->addKit($press, $a, 'Fact sheet (2026)');
        $this->assertSame(0, $r['Status']);
        $this->assertSame(2, $this->kitCount($press));
        $this->assertSame('Fact sheet (2026)', $this->kitLabel($press, $a));

        $this->assertSame(3, $this->itemAs($this->memberK)->addKit($press, $a, 'x')['Status']);
        $this->assertSame(1, $this->itemAs($this->memberY)->addKit($press, 987654321, 'x')['Status']);
        for ($i = 0; $i < 8; $i++) {
            $this->assertSame(0, $this->itemAs($this->memberY)->addKit($press, $this->kitRow($this->K, $this->Y, 'E' . $i), 'E' . $i)['Status']);
        }
        $this->assertSame(1, $this->itemAs($this->memberY)->addKit($press, $this->kitRow($this->K, $this->Y, 'Eleventh'), 'Eleventh')['Status']);
        $this->assertSame(0, $this->itemAs($this->memberY)->addKit($press, $a, 'Relabel at the cap')['Status']);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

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

    private function pressItemFor(string $title, string $outlet, string $date): int
    {
        $r = $this->itemAs($this->memberY)->create($this->K, $this->Y, [
            'Type' => 'press', 'Title' => $title, 'Date' => $date, 'Details' => ['outlet' => $outlet],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return (int) $r['ItemId'];
    }

    /** A Press Kit entry row at [k,p] (a live team document). */
    private function kitRow(int $k, int $p, string $title): int
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_press_item (kingdom_id, park_id, type, title, status, body, draft_body, created_by, created_at, updated_at)
             VALUES (?, ?, 'document', ?, 'live', '', '', 0, ?, ?)"
        )->execute([$k, $p, $title, $now, $now]);
        return $this->kitIds[] = (int) $this->pdo->lastInsertId();
    }

    private function assetRow(int $itemId, string $kind): int
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_plan_asset (imp_plan_item_id, kind, origin, created_by, created_at)
             VALUES (?, ?, 'studio', 0, UTC_TIMESTAMP())"
        )->execute([$itemId, $kind]);
        return (int) $this->pdo->lastInsertId();
    }

    private function kitCount(int $itemId, int $kitId = 0): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_item_kit WHERE imp_plan_item_id = ' . $itemId . ($kitId > 0 ? ' AND kit_item_id = ' . $kitId : '');
        return (int) $this->pdo->query($sql)->fetchColumn();
    }

    private function kitLabel(int $itemId, int $kitId): string
    {
        return (string) $this->pdo->query(
            'SELECT label FROM ' . DB_PREFIX . "imp_plan_item_kit WHERE imp_plan_item_id = {$itemId} AND kit_item_id = {$kitId}"
        )->fetchColumn();
    }
}
