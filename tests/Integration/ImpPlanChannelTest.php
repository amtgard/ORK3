<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner channels and per-scope settings (ImpPlanChannel,
 * planner-design §5.2, spec PL-M3). Channels are the group's own accounts,
 * named by a manager; the ORK never holds a password for them (a
 * connected channel's webhook link: ImpPlanConnectionTest).
 *
 * Org tree: kingdom K (IMP on) with parks Y and Z; kingdom D (IMP off) with
 * park W. A K officer, a Y officer, a member at Y, an ORK admin, an outsider
 * and a W officer.
 */
final class ImpPlanChannelTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $D = 0;
    private int $W = 0;
    private int $kOfficer = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;
    private int $admin = 0;
    private int $outsider = 0;
    private int $wOfficer = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('chanK');
        $this->Y = $this->park($this->K, 'chanY');
        $this->Z = $this->park($this->K, 'chanZ');
        $this->impEnable($this->K);
        $this->D = $this->kingdom('chanD');
        $this->W = $this->park($this->D, 'chanW');

        $this->kOfficer = $this->player('chanKOff', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K);
        $this->yOfficer = $this->player('chanYOff', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y);
        $this->memberY = $this->player('chanYMem', $this->Y, $this->K);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())"
        )->execute([$this->K, $this->Y, $this->memberY]);
        $this->admin = $this->player('chanAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->outsider = $this->player('chanOut', $this->Z, $this->K);
        $this->wOfficer = $this->player('chanWOff', $this->W, $this->D);
        $this->officer($this->wOfficer, AUTH_PARK, $this->W);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->planCleanup();
            $this->tearDownFixture();
        }
    }

    // -----------------------------------------------------------------------
    // Access
    // -----------------------------------------------------------------------

    public function testMembersListButOnlyManagersSave(): void
    {
        $this->assertSame(0, $this->channelAs($this->memberY)->listing($this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->channelAs($this->memberY)->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => '@forest'])['Status']);
        $this->assertGreaterThan(0, $this->channelAs($this->yOfficer)->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => '@forest'])['ChannelId']);
        // A kingdom officer manages its parks by climbed authority; an ORK admin everywhere.
        $this->assertSame(0, $this->channelAs($this->kOfficer)->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'Park X'])['Status']);
        $this->assertSame(0, $this->channelAs($this->admin)->save($this->K, $this->Y, ['Platform' => 'discord', 'Name' => 'Park Discord'])['Status']);
        $this->assertCount(3, $this->channelAs($this->memberY)->listing($this->K, $this->Y)['Channels']);
    }

    public function testOutsiderAndDisabledScopeAreRefused(): void
    {
        $this->assertSame(3, $this->channelAs($this->outsider)->listing($this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->channelAs($this->outsider)->settings($this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->channelAs($this->yOfficer)->save($this->K, $this->Z, ['Platform' => 'x', 'Name' => 'Z'])['Status'], 'a sibling park');
        // IMP off for D: even its own park officer is refused.
        $this->assertSame(3, $this->channelAs($this->wOfficer)->listing($this->D, $this->W)['Status']);
        $this->assertSame(3, $this->channelAs($this->wOfficer)->save($this->D, $this->W, ['Platform' => 'x', 'Name' => 'W'])['Status']);
        $this->assertSame(3, $this->channelAs($this->wOfficer)->saveSettings($this->D, $this->W, ['NeedsOk' => true])['Status']);
        // A scope tuple that does not resolve (Y under D).
        $this->assertSame(1, $this->channelAs($this->admin)->listing($this->D, $this->Y)['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_plan_channel WHERE park_id IN (' . $this->Z . ',' . $this->W . ')'));
    }

    // -----------------------------------------------------------------------
    // Save
    // -----------------------------------------------------------------------

    public function testNoCredentialIsEverStored(): void
    {
        $id = $this->channelAs($this->yOfficer)->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'x', 'Password' => 'hunter2', 'Token' => 'abc'])['ChannelId'];
        $this->assertStringNotContainsString('hunter2', json_encode($this->channelRow($id)));
        $this->assertStringNotContainsString('abc', json_encode($this->channelRow($id)));
        $cols = $this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . 'imp_plan_channel')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($cols as $c) {
            $this->assertDoesNotMatchRegularExpression('/pass|token|secret|cred/i', $c, 'No credential column exists.');
        }
        $log = $this->pdo->query('SELECT detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'channel' AND entity_id = {$id}")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotEmpty($log);
        $this->assertStringNotContainsString('hunter2', implode('', $log));
    }

    public function testSaveValidates(): void
    {
        $c = $this->channelAs($this->yOfficer);
        $this->assertSame('Give the channel a name.', $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => '  '])['Error']);
        $this->assertSame('Choose a site or app.', $c->save($this->K, $this->Y, ['Platform' => 'myspace', 'Name' => 'Old'])['Error']);
        $this->assertSame('Choose a site or app.', $c->save($this->K, $this->Y, ['Name' => 'No platform'])['Error']);
        $this->assertSame('Unknown image size.', $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'X', 'DefaultSize' => 'huge'])['Error']);
        $r = $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'X', 'CadencePerWeek' => 22]);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_channel WHERE park_id = {$this->Y}"));

        // Name clipped to 80; link to 255.
        $id = $c->save($this->K, $this->Y, ['Platform' => 'website', 'Name' => str_repeat('n', 90), 'Link' => 'https://example.org/' . str_repeat('a', 300)])['ChannelId'];
        $row = $this->channelRow($id);
        $this->assertSame(80, mb_strlen($row['name']));
        $this->assertLessThanOrEqual(255, mb_strlen($row['link']));
    }

    public function testDefaultSizeFollowsThePlatformOnCreate(): void
    {
        $c = $this->channelAs($this->yOfficer);
        $ig = $c->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => 'IG'])['ChannelId'];
        $tt = $c->save($this->K, $this->Y, ['Platform' => 'tiktok', 'Name' => 'TT'])['ChannelId'];
        $nl = $c->save($this->K, $this->Y, ['Platform' => 'newsletter', 'Name' => 'List'])['ChannelId'];
        $own = $c->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => 'IG2', 'DefaultSize' => 'ig_square'])['ChannelId'];
        $none = $c->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => 'IG3', 'DefaultSize' => ''])['ChannelId'];
        $this->assertSame('ig_portrait', $this->channelRow($ig)['default_size']);
        $this->assertSame('story', $this->channelRow($tt)['default_size']);
        $this->assertSame('', $this->channelRow($nl)['default_size']);
        $this->assertSame('ig_square', $this->channelRow($own)['default_size']);
        $this->assertSame('', $this->channelRow($none)['default_size'], 'an explicit blank stays blank');
    }

    public function testManagerUpdatesAndListingShape(): void
    {
        $c = $this->channelAs($this->yOfficer);
        $id = $c->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => 'Forest IG', 'Link' => '@forest', 'CadencePerWeek' => 2])['ChannelId'];
        $r = $c->save($this->K, $this->Y, ['ChannelId' => $id, 'Name' => 'Forest Instagram']);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame($id, $r['ChannelId']);
        $row = $this->channelRow($id);
        $this->assertSame('Forest Instagram', $row['name']);
        $this->assertSame('instagram', $row['platform'], 'absent keys keep their value');
        $this->assertSame('@forest', $row['link']);
        $this->assertSame(2, (int) $row['cadence_per_week']);

        // A channel id from another scope is not editable through this one.
        $zc = $this->planChannel($this->K, $this->Z, 'x', 'Z X');
        $this->assertSame('Unknown channel.', $c->save($this->K, $this->Y, ['ChannelId' => $zc, 'Name' => 'Mine now'])['Error']);
        $this->assertSame('Z X', $this->channelRow($zc)['name']);

        $list = $c->listing($this->K, $this->Y)['Channels'];
        $this->assertCount(1, $list);
        $ch = $list[0];
        $this->assertSame([
            'ChannelId', 'Name', 'Platform', 'PlatformLabel', 'Icon', 'Link', 'OpenUrl', 'DefaultSize',
            'CadencePerWeek', 'Active', 'SortOrder', 'NeedsImage', 'InUse',
        ], array_keys($ch));
        $this->assertSame($id, $ch['ChannelId']);
        $this->assertSame('Instagram', $ch['PlatformLabel']);
        $this->assertSame('fab fa-instagram', $ch['Icon']);
        $this->assertSame('https://www.instagram.com/forest', $ch['OpenUrl']);
        $this->assertSame('ig_portrait', $ch['DefaultSize']);
        $this->assertTrue($ch['Active']);
        $this->assertTrue($ch['NeedsImage']);
        $this->assertFalse($ch['InUse']);

        // A save that changes nothing succeeds without writing a log row.
        $same = $c->save($this->K, $this->Y, ['ChannelId' => $id, 'Name' => 'Forest Instagram', 'Platform' => 'instagram']);
        $this->assertSame(0, $same['Status'], (string) $same['Error']);
        $this->assertSame($id, $same['ChannelId']);

        $actions = $this->pdo->query('SELECT action FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'channel' AND entity_id = {$id} ORDER BY imp_plan_log_id")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['channel_create', 'channel_update'], $actions);
    }

    public function testListingOrderIsSortOrderThenName(): void
    {
        $c = $this->channelAs($this->yOfficer);
        $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'Bravo', 'SortOrder' => 5]);
        $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'Alpha', 'SortOrder' => 5]);
        $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'Zulu', 'SortOrder' => 1]);
        $names = array_column($c->listing($this->K, $this->Y)['Channels'], 'Name');
        $this->assertSame(['Zulu', 'Alpha', 'Bravo'], $names);
    }

    public function testFortyChannelCeiling(): void
    {
        for ($i = 0; $i < ImpPlanChannel::MAX_PER_SCOPE; $i++) {
            $this->planChannel($this->K, $this->Y, 'other', 'Ch ' . $i);
        }
        $c = $this->channelAs($this->yOfficer);
        $this->assertSame('This group already has 40 channels.', $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'One more'])['Error']);
        $this->assertSame(1, $c->addStarters($this->K, $this->Y, [['Platform' => 'x', 'Name' => 'X']])['Status']);
        // Archiving one frees room; unarchiving it again is then refused while full.
        $first = (int) $this->scalar('SELECT MIN(imp_plan_channel_id) FROM ' . DB_PREFIX . "imp_plan_channel WHERE park_id = {$this->Y}");
        $this->assertSame(0, $c->setArchived($this->K, $this->Y, $first, true)['Status']);
        $this->assertSame(0, $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'One more'])['Status']);
        $this->assertSame('This group already has 40 channels.', $c->setArchived($this->K, $this->Y, $first, false)['Error']);
    }

    // -----------------------------------------------------------------------
    // Archive and remove
    // -----------------------------------------------------------------------

    public function testArchiveHidesFromListingAndRemoveIsRefusedWhenInUse(): void
    {
        $c = $this->channelAs($this->yOfficer);
        $id = $c->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => '@forest'])['ChannelId'];
        $item = $this->planItem($this->K, $this->Y, $this->yOfficer, ['title' => 'Save the date']);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state)
                          VALUES ({$item}, {$id}, '', 'posted')");

        $this->assertTrue($c->listing($this->K, $this->Y)['Channels'][0]['InUse']);
        $r = $c->remove($this->K, $this->Y, $id);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('This channel is on past items. Archive it instead.', $r['Error']);
        $this->assertNotNull($this->channelRow($id));

        $this->assertSame(3, $this->channelAs($this->memberY)->setArchived($this->K, $this->Y, $id, true)['Status']);
        $this->assertSame(0, $c->setArchived($this->K, $this->Y, $id, true)['Status']);
        $this->assertSame([], $c->listing($this->K, $this->Y)['Channels']);
        $all = $c->listing($this->K, $this->Y, true)['Channels'];
        $this->assertCount(1, $all);
        $this->assertFalse($all[0]['Active']);
        // The item keeps its channel row.
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_item_channel WHERE imp_plan_channel_id = {$id}"));

        $this->assertSame(0, $c->setArchived($this->K, $this->Y, $id, false)['Status']);
        $this->assertCount(1, $c->listing($this->K, $this->Y)['Channels']);
        $this->assertSame('Unknown channel.', $c->setArchived($this->K, $this->Y, 999999999, true)['Error']);
    }

    public function testRemoveDeletesAnUnusedChannel(): void
    {
        $c = $this->channelAs($this->yOfficer);
        $id = $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'Spare'])['ChannelId'];
        $this->assertSame(3, $this->channelAs($this->memberY)->remove($this->K, $this->Y, $id)['Status']);
        $zc = $this->planChannel($this->K, $this->Z, 'x', 'Z X');
        $this->assertSame('Unknown channel.', $c->remove($this->K, $this->Y, $zc)['Error'], 'another scope\'s channel');
        $this->assertNotNull($this->channelRow($zc));

        $this->assertSame(0, $c->remove($this->K, $this->Y, $id)['Status']);
        $this->assertNull($this->channelRow($id));
        $log = $this->pdo->query('SELECT action, detail FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'channel' AND entity_id = {$id} ORDER BY imp_plan_log_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('channel_remove', $log['action']);
        $this->assertSame('Spare', json_decode($log['detail'], true)['title']);
    }

    // -----------------------------------------------------------------------
    // Starters
    // -----------------------------------------------------------------------

    public function testStarters(): void
    {
        $this->assertSame(['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok'], ImpPlanChannel::STARTERS);
        $c = $this->channelAs($this->yOfficer);
        $this->assertSame(3, $this->channelAs($this->memberY)->addStarters($this->K, $this->Y, [['Platform' => 'x', 'Name' => 'X']])['Status']);
        $this->assertSame(1, $c->addStarters($this->K, $this->Y, [['Platform' => 'bluesky', 'Name' => 'Sky']])['Status'], 'not a starter platform');
        $seven = array_fill(0, 7, ['Platform' => 'x', 'Name' => 'X']);
        $this->assertSame(1, $c->addStarters($this->K, $this->Y, $seven)['Status'], 'at most six');
        $this->assertSame(1, $c->addStarters($this->K, $this->Y, [])['Status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_channel WHERE park_id = {$this->Y}"));

        $r = $c->addStarters($this->K, $this->Y, [
            ['Platform' => 'facebook_group', 'Name' => 'Forest Park players', 'Password' => 'hunter2'],
            ['Platform' => 'instagram', 'Name' => '', 'Link' => '@forestpark'],
            ['Platform' => 'discord', 'Name' => 'Forest Discord'],
        ]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(3, $r['Created']);
        $list = $c->listing($this->K, $this->Y)['Channels'];
        $byPlatform = array_column($list, null, 'Platform');
        $this->assertSame('Forest Park players', $byPlatform['facebook_group']['Name']);
        $this->assertSame('Instagram', $byPlatform['instagram']['Name'], 'a blank name takes the platform label');
        $this->assertSame('https://www.instagram.com/forestpark', $byPlatform['instagram']['OpenUrl']);
        $this->assertSame('ig_portrait', $byPlatform['instagram']['DefaultSize']);
        $this->assertSame(['Forest Park players', 'Instagram', 'Forest Discord'], array_column($list, 'Name'), 'starters keep their order');
        $this->assertStringNotContainsString('hunter2', json_encode($this->pdo->query('SELECT * FROM ' . DB_PREFIX . "imp_plan_channel WHERE park_id = {$this->Y}")->fetchAll()));
    }

    // -----------------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------------

    public function testSettingsDefaultsAndUpsert(): void
    {
        $member = $this->channelAs($this->memberY);
        $s = $member->settings($this->K, $this->Y);
        $this->assertSame(0, $s['Status']);
        $this->assertSame(['DefaultPostTime' => '18:00', 'NeedsOk' => false, 'OnboardingDismissed' => false], $s['Settings']);

        $this->assertSame(3, $member->saveSettings($this->K, $this->Y, ['DefaultPostTime' => '09:00'])['Status']);
        $c = $this->channelAs($this->yOfficer);
        $this->assertSame(1, $c->saveSettings($this->K, $this->Y, ['DefaultPostTime' => '25:00'])['Status']);
        $this->assertSame(1, $c->saveSettings($this->K, $this->Y, ['DefaultPostTime' => '9am'])['Status']);

        $this->assertSame(0, $c->saveSettings($this->K, $this->Y, ['DefaultPostTime' => '09:30', 'NeedsOk' => true])['Status']);
        $this->assertSame(['DefaultPostTime' => '09:30', 'NeedsOk' => true, 'OnboardingDismissed' => false], $member->settings($this->K, $this->Y)['Settings']);
        // Second save updates the same row; absent keys keep their value.
        $this->assertSame(0, $c->saveSettings($this->K, $this->Y, ['NeedsOk' => false])['Status']);
        $this->assertSame(['DefaultPostTime' => '09:30', 'NeedsOk' => false, 'OnboardingDismissed' => false], $member->settings($this->K, $this->Y)['Settings']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_setting WHERE kingdom_id = {$this->K} AND park_id = {$this->Y}"));
        $this->assertSame($this->yOfficer, (int) $this->scalar('SELECT updated_by FROM ' . DB_PREFIX . "imp_plan_setting WHERE park_id = {$this->Y}"));

        // Each scope has its own settings.
        $this->assertSame('18:00', $this->channelAs($this->kOfficer)->settings($this->K, 0)['Settings']['DefaultPostTime']);
        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_log WHERE entity = 'setting' AND action = 'settings' AND park_id = {$this->Y}"));
    }

    public function testAnyRoleDismissesOnboardingOnceForTheScope(): void
    {
        // A member (no manager rights) dismisses; nothing else in the settings changes.
        $this->assertSame(0, $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['DefaultPostTime' => '09:30', 'NeedsOk' => true])['Status']);
        $r = $this->channelAs($this->memberY)->dismissOnboarding($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame(['DefaultPostTime' => '09:30', 'NeedsOk' => true, 'OnboardingDismissed' => true], $r['Settings']);
        $this->assertSame(['DefaultPostTime' => '09:30', 'NeedsOk' => true, 'OnboardingDismissed' => true], $this->channelAs($this->yOfficer)->settings($this->K, $this->Y)['Settings']);
        // Saving settings later never brings the card back.
        $this->assertSame(0, $this->channelAs($this->yOfficer)->saveSettings($this->K, $this->Y, ['NeedsOk' => false])['Status']);
        $this->assertTrue($this->channelAs($this->memberY)->settings($this->K, $this->Y)['Settings']['OnboardingDismissed']);
        // Twice is fine; still one row.
        $this->assertSame(0, $this->channelAs($this->memberY)->dismissOnboarding($this->K, $this->Y)['Status']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_setting WHERE kingdom_id = {$this->K} AND park_id = {$this->Y}"));

        // A scope with no settings row yet gets one with the defaults.
        $r = $this->channelAs($this->kOfficer)->dismissOnboarding($this->K, 0);
        $this->assertSame(['DefaultPostTime' => '18:00', 'NeedsOk' => false, 'OnboardingDismissed' => true], $r['Settings']);
        // Only that scope.
        $this->assertFalse($this->channelAs($this->kOfficer)->settings($this->K, $this->Z)['Settings']['OnboardingDismissed']);

        $this->assertSame(3, $this->channelAs($this->outsider)->dismissOnboarding($this->K, $this->Y)['Status']);
        $this->assertSame(3, $this->channelAs($this->wOfficer)->dismissOnboarding($this->D, $this->W)['Status'], 'IMP off');
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_setting WHERE park_id = {$this->W}"));
    }

    // -----------------------------------------------------------------------
    // Cadence (PL-S8)
    // -----------------------------------------------------------------------

    public function testCadenceCountsPostedItemsByWeek(): void
    {
        $c = $this->channelAs($this->yOfficer);
        $ig = $c->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => 'Y Instagram', 'CadencePerWeek' => 2])['ChannelId'];
        $fb = $c->save($this->K, $this->Y, ['Platform' => 'facebook_group', 'Name' => 'Y Group', 'CadencePerWeek' => 1])['ChannelId'];
        $dc = $c->save($this->K, $this->Y, ['Platform' => 'discord', 'Name' => 'Y Discord'])['ChannelId'];
        $old = $c->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'Y X', 'CadencePerWeek' => 3])['ChannelId'];
        $this->assertSame(0, $c->setArchived($this->K, $this->Y, $old, true)['Status']);

        // Week of Sunday 2026-12-06: Instagram twice (posted and a draft: both count), the group only skipped.
        $this->postOn('2026-12-07', 'posted', [$ig, $dc]);
        $this->postOn('2026-12-08', 'draft', [$ig, $old]);
        $this->postOn('2026-12-09', 'skipped', [$fb]);
        // Week of Sunday 2026-12-13: Instagram once, the group once; a skipped channel row does not count.
        $this->postOn('2026-12-15', 'ready', [$ig]);
        $this->postOn('2026-12-16', 'scheduled', [$fb]);
        $skippedThere = $this->postOn('2026-12-17', 'posted', [$ig]);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_plan_item_channel SET state = 'skipped' WHERE imp_plan_item_id = {$skippedThere}");
        // Saturday 2026-12-19 is the last day of that week; Sunday 2026-12-20 starts the next one.
        $this->postOn('2026-12-20', 'draft', [$fb]);

        $r = $this->channelAs($this->memberY)->cadence($this->K, $this->Y, '2026-12-06', '2026-12-19');
        $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        $this->assertSame([
            ['WeekStart' => '2026-12-06', 'ChannelId' => $fb, 'Name' => 'Y Group', 'Planned' => 0, 'Target' => 1],
            ['WeekStart' => '2026-12-13', 'ChannelId' => $ig, 'Name' => 'Y Instagram', 'Planned' => 1, 'Target' => 2],
        ], array_map(static fn (array $w): array => array_intersect_key($w, array_flip(['WeekStart', 'ChannelId', 'Name', 'Planned', 'Target'])), $r['Weeks']));

        // A range inside one week counts the whole week (Sunday start).
        $mid = $this->channelAs($this->memberY)->cadence($this->K, $this->Y, '2026-12-08', '2026-12-08')['Weeks'];
        $this->assertSame([['2026-12-06', $fb]], array_map(static fn (array $w): array => [$w['WeekStart'], $w['ChannelId']], $mid));
        // The next week: the group has its one post, Instagram has none.
        $next = $this->channelAs($this->memberY)->cadence($this->K, $this->Y, '2026-12-20', '2026-12-26')['Weeks'];
        $this->assertSame([['2026-12-20', $ig, 0]], array_map(static fn (array $w): array => [$w['WeekStart'], $w['ChannelId'], $w['Planned']], $next));

        // Another scope's items never count here.
        $this->planItem($this->K, $this->Z, $this->outsider, ['plan_date' => '2026-12-14']);
        $this->assertCount(2, $this->channelAs($this->memberY)->cadence($this->K, $this->Y, '2026-12-06', '2026-12-19')['Weeks']);
        // No targets: nothing to say.
        $this->assertSame([], $this->channelAs($this->kOfficer)->cadence($this->K, 0, '2026-12-06', '2026-12-19')['Weeks']);

        $this->assertSame(1, $this->channelAs($this->memberY)->cadence($this->K, $this->Y, '2026-12-19', '2026-12-06')['Status']);
        $this->assertSame(1, $this->channelAs($this->memberY)->cadence($this->K, $this->Y, 'nope', '2026-12-06')['Status']);
        $this->assertSame(1, $this->channelAs($this->memberY)->cadence($this->K, $this->Y, '2026-01-01', '2027-06-01')['Status'], 'over a year');
        $this->assertSame(3, $this->channelAs($this->outsider)->cadence($this->K, $this->Y, '2026-12-06', '2026-12-19')['Status']);
    }

    // -----------------------------------------------------------------------
    // openUrl (pure)
    // -----------------------------------------------------------------------

    public function testOpenUrlOnlyEverReturnsHttp(): void
    {
        $this->assertSame('', ImpPlanChannel::openUrl('other', 'javascript:alert(1)'));
        $this->assertSame('https://www.instagram.com/forest', ImpPlanChannel::openUrl('instagram', '@forest'));
        $this->assertSame('https://www.instagram.com/forest.park_1', ImpPlanChannel::openUrl('instagram', 'forest.park_1'));
        $this->assertSame('https://x.com/forest', ImpPlanChannel::openUrl('x', '@forest'));
        $this->assertSame('https://bsky.app/profile/forest.bsky.social', ImpPlanChannel::openUrl('bluesky', '@forest.bsky.social'));
        $this->assertSame('https://www.threads.net/@forest', ImpPlanChannel::openUrl('threads', 'forest'));
        $this->assertSame('https://www.tiktok.com/@forest', ImpPlanChannel::openUrl('tiktok', '@forest'));
        $this->assertSame('https://facebook.com/groups/1', ImpPlanChannel::openUrl('facebook_group', 'https://facebook.com/groups/1'));
        $this->assertSame('http://example.org/a', ImpPlanChannel::openUrl('website', ' http://example.org/a '));
        $this->assertSame('', ImpPlanChannel::openUrl('facebook_group', '@forest'), 'no handle form for Facebook');
        $this->assertSame('', ImpPlanChannel::openUrl('instagram', 'javascript:alert(1)'));
        $this->assertSame('', ImpPlanChannel::openUrl('instagram', 'JaVaScRiPt://x.com/%0aalert(1)'));
        $this->assertSame('', ImpPlanChannel::openUrl('x', 'data:text/html,hi'));
        $this->assertSame('', ImpPlanChannel::openUrl('x', 'forest park'));
        $this->assertSame('', ImpPlanChannel::openUrl('x', '@' . str_repeat('a', 61)));
        $this->assertSame('', ImpPlanChannel::openUrl('instagram', ''));
        $this->assertSame('', ImpPlanChannel::openUrl('website', 'https://'));
        $this->assertSame('', ImpPlanChannel::openUrl('website', 'https://exa mple.org'));
        $this->assertSame('', ImpPlanChannel::openUrl('nope', 'https://example.org'));

        // LINK_MAX counts characters, as storage clips them: 255 multibyte
        // characters (more than 255 bytes) still open; 256 do not.
        $base = 'https://example.org/';
        $long = $base . str_repeat('é', ImpPlanChannel::LINK_MAX - strlen($base));
        $this->assertSame(ImpPlanChannel::LINK_MAX, mb_strlen($long));
        $this->assertGreaterThan(ImpPlanChannel::LINK_MAX, strlen($long));
        $this->assertSame($long, ImpPlanChannel::openUrl('website', $long));
        $this->assertSame('', ImpPlanChannel::openUrl('website', $long . 'é'));
    }

    public function testConstants(): void
    {
        $this->assertSame(0, ImpPlanChannel::WEEK_START);
        $this->assertSame(40, ImpPlanChannel::MAX_PER_SCOPE);
        $this->assertCount(13, ImpPlanChannel::PLATFORMS);
        $this->assertCount(14, ImpPlanChannel::SIZE_KEYS);
        foreach (ImpPlanChannel::PLATFORMS as $key => $p) {
            $ds = $p['default_size'];
            $this->assertTrue($ds === '' || in_array($ds, ImpPlanChannel::SIZE_KEYS, true), $key);
        }
        foreach (ImpPlanChannel::STARTERS as $s) {
            $this->assertArrayHasKey($s, ImpPlanChannel::PLATFORMS);
        }
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function channelAs(int $uid): ImpPlanChannel
    {
        $c = new ImpPlanChannel();
        $c->setActor($uid);
        return $c;
    }

    /** An item at K/Y dated $date with status $status, on $channelIds (pending rows); → its id. */
    private function postOn(string $date, string $status, array $channelIds): int
    {
        $id = $this->planItem($this->K, $this->Y, $this->memberY, ['plan_date' => $date, 'status' => $status]);
        foreach ($channelIds as $ch) {
            $this->pdo->prepare(
                'INSERT INTO ' . DB_PREFIX . "imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state) VALUES (?, ?, '', 'pending')"
            )->execute([$id, $ch]);
        }
        return $id;
    }

    /** @return array<string, mixed>|null */
    private function channelRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_plan_channel WHERE imp_plan_channel_id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    public function testACommitThatFailsIsReportedAndLogsNothing(): void
    {
        $id = (int) $this->channelAs($this->yOfficer)->save($this->K, $this->Y, ['Platform' => 'instagram', 'Name' => '@forest'])['ChannelId'];
        $logs = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_plan_log WHERE kingdom_id = {$this->K} AND park_id = {$this->Y}")->fetchColumn();
        $before = $logs();
        $ch = $this->channelAs($this->yOfficer);
        ImpFailingCommitDb::on($ch);
        $this->assertSame("The channel couldn't be saved. Please try again.", $ch->save($this->K, $this->Y, ['Platform' => 'x', 'Name' => 'X'])['Error']);
        $this->assertSame("The channels couldn't be saved. Please try again.", $ch->addStarters($this->K, $this->Y, [['Platform' => 'x', 'Name' => 'X']])['Error']);
        $this->assertSame("The channel couldn't be saved. Please try again.", $ch->setArchived($this->K, $this->Y, $id, true)['Error']);
        $this->assertSame($before, $logs());
        $this->assertSame([1], array_map('intval', $this->pdo->query('SELECT active FROM ' . DB_PREFIX . "imp_plan_channel WHERE park_id = {$this->Y}")->fetchAll(PDO::FETCH_COLUMN)));
    }
}
