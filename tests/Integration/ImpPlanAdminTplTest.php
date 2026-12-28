<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner's admin pages (Task 66): the campaign list
 * (ImpPlan_campaigns.tpl), one campaign (ImpPlan_campaign.tpl) and the
 * manager's channels page (ImpPlan_channels.tpl); and (Task 86) My items
 * (ImpPlan_mine.tpl), the channels page's sign-off setting, recurring items
 * and hand-over, and the campaign page's "Who came". Rendered from
 * fixture data shaped as Controller_ImpPlan::campaigns / campaign / channels
 * / mine set it; no database.
 */
final class ImpPlanAdminTplTest extends TestCase
{
    use ImpTplRender;

    private const NEVER = 'The ORK never posts by itself and never needs your account password.';

    // -----------------------------------------------------------------------
    // Fixture data
    // -----------------------------------------------------------------------

    /** The shell data impGate() sets for a Planner page at park 7 (kingdom 3). */
    private function shell(string $role, string $page): array
    {
        $scope = ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7'];
        $urls = ['home' => 'Imp/home/p7', 'planner' => 'ImpPlan/index/p7', 'library' => 'Imp/index/p7'];
        $nav = [];
        foreach ($urls as $key => $route) {
            $nav[] = ['key' => $key, 'label' => ucfirst($key), 'icon' => 'fa-house', 'route' => $route, 'current' => $key === 'planner', 'count' => 0];
        }
        $sub = [
            ['key' => 'plan', 'label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index/p7', 'current' => $page === 'plan'],
            ['key' => 'campaigns', 'label' => 'Campaigns', 'icon' => 'fa-bullhorn', 'route' => 'ImpPlan/campaigns/p7', 'current' => $page === 'campaigns'],
            ['key' => 'mine', 'label' => 'My items', 'icon' => 'fa-user-check', 'route' => 'ImpPlan/mine/p7', 'current' => $page === 'mine'],
        ];
        if ($role === 'manager') {
            $sub[] = ['key' => 'channels', 'label' => 'Channels', 'icon' => 'fa-share-nodes', 'route' => 'ImpPlan/channels/p7', 'current' => $page === 'channels'];
        }
        return [
            'ImpScope' => $scope + ['name' => 'Ambient Forest', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'planner', 'label' => 'Planner', 'title' => 'Planner', 'icon' => 'fa-calendar-days'],
                'Page' => $page, 'PageTitle' => 'Planner · Marketing', 'Nav' => $nav, 'Subnav' => $sub,
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'planner', 'HelpTitle' => 'Planner', 'HelpRelease' => false,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-x',
            'ImpBrand' => null,
        ];
    }

    private function people(): array
    {
        return [
            ['MundaneId' => 11, 'Persona' => 'Sir Bob', 'Role' => 'manager'],
            ['MundaneId' => 12, 'Persona' => 'Lady Ann', 'Role' => 'member'],
        ];
    }

    /** One ImpPlanCampaign::listing() row. */
    private function listRow(array $over = []): array
    {
        return $over + [
            'CampaignId' => 21, 'Name' => 'Spring recruitment', 'Goal' => 'Bring 15 new players to park days in April',
            'StartDate' => '2027-04-01', 'EndDate' => '2027-04-30', 'Color' => '#2f855a', 'OwnerPersona' => 'Sir Bob',
            'Counts' => ['Planned' => 12, 'Posted' => 7, 'Skipped' => 1, 'Open' => 4], 'State' => 'running', 'RetroDue' => false,
        ];
    }

    private function campaignsData(string $role, array $campaigns): array
    {
        return $this->shell($role, 'campaigns') + [
            'Campaigns' => $campaigns,
            'People' => $this->people(),
            'IsManager' => $role === 'manager',
        ];
    }

    /** One ImpPlanCampaign::get() Campaign. */
    private function campaign(array $over = []): array
    {
        return $over + [
            'CampaignId' => 21, 'Token' => 'p7', 'Name' => 'Spring recruitment',
            'Goal' => 'Bring 15 new players to park days in April', 'TargetValue' => 15, 'TargetUnit' => 'new players',
            'StartDate' => '2027-04-01', 'EndDate' => '2027-04-30', 'Color' => '#2f855a', 'Hashtags' => ['SpringWar', 'Amtgard'],
            'OwnerId' => 11, 'OwnerPersona' => 'Sir Bob', 'RetroNote' => '', 'ResultValue' => null, 'ResultAt' => '',
            'CopiedFromId' => 0, 'CopiedFromName' => '', 'CopiedFromRetro' => '', 'Version' => 3, 'CanDelete' => true,
            'Events' => [['DetailId' => 501, 'EventId' => 50, 'Name' => 'Spring Faire', 'Start' => '2027-04-17 10:00:00']],
            'Items' => [
                ['ItemId' => 301, 'Token' => 'p7', 'ScopeName' => 'Ambient Forest', 'Type' => 'social', 'Title' => 'Save the date',
                    'Status' => 'posted', 'Date' => '2027-04-02', 'HasTime' => true, 'Time' => '18:00', 'Tz' => 'America/Chicago',
                    'PastDue' => false, 'AssigneeId' => 11, 'AssigneePersona' => 'Sir Bob', 'Mine' => false, 'CampaignId' => 21,
                    'EventDetailId' => 501, 'Platforms' => ['instagram'], 'ChannelNames' => ['Park Instagram'], 'HasImage' => true,
                    'Private' => false, 'AskShare' => false, 'SourceItemId' => 0],
                ['Private' => true, 'Date' => '2027-04-20', 'Token' => 'p7', 'ScopeName' => 'Ambient Forest'],
            ],
            'Counts' => ['Planned' => 12, 'Posted' => 7, 'Skipped' => 1, 'Open' => 4],
            'ChannelMix' => [
                ['ChannelId' => 1, 'Name' => 'Park Instagram', 'Platform' => 'instagram', 'Count' => 6],
                ['ChannelId' => 2, 'Name' => 'Park Facebook group', 'Platform' => 'facebook_group', 'Count' => 3],
            ],
            'Gaps' => [['From' => '2027-04-05', 'To' => '2027-04-14', 'Days' => 10]],
            'RetroDue' => false,
        ];
    }

    private function campaignData(string $role, array $campaign, string $access = 'edit', ?array $results = null): array
    {
        return $this->shell($role, 'campaigns') + [
            'Campaign' => $campaign,
            'Access' => $access,
            'Results' => $results,
            'People' => $this->people(),
            'Events' => [
                ['DetailId' => 501, 'EventId' => 50, 'Name' => 'Spring Faire', 'Start' => '2027-04-17 10:00:00', 'Place' => 'Riverside'],
                ['DetailId' => 502, 'EventId' => 51, 'Name' => 'Midreign', 'Start' => '2027-05-08 09:00:00', 'Place' => ''],
            ],
            'IsManager' => $role === 'manager',
        ];
    }

    /** One ImpPlanChannel::listing() row. */
    private function channel(array $over = []): array
    {
        return $over + [
            'ChannelId' => 1, 'Name' => 'Park Instagram', 'Platform' => 'instagram', 'PlatformLabel' => 'Instagram',
            'Icon' => 'fab fa-instagram', 'Link' => '@ambientforest', 'OpenUrl' => 'https://www.instagram.com/ambientforest',
            'DefaultSize' => 'ig_portrait', 'CadencePerWeek' => 2, 'Active' => true, 'SortOrder' => 0, 'NeedsImage' => true, 'InUse' => true,
        ];
    }

    private function platforms(): array
    {
        $out = [];
        foreach (['facebook_page' => 'Facebook page', 'facebook_group' => 'Facebook group', 'instagram' => 'Instagram', 'x' => 'X',
            'tiktok' => 'TikTok', 'discord' => 'Discord', 'website' => 'Website', 'other' => 'Other'] as $key => $label) {
            $out[$key] = ['label' => $label, 'icon' => $key === 'website' ? 'fas fa-globe' : 'fab fa-' . $key, 'limit' => 0, 'fold' => 0,
                'hashtag_max' => 0, 'needs_image' => true, 'default_size' => $key === 'tiktok' ? 'story' : 'ig_portrait',
                'feed' => true, 'story' => false, 'link_hint' => false];
        }
        return $out;
    }

    private function channelsData(?array $channels = null): array
    {
        return $this->shell('manager', 'channels') + [
            'Channels' => $channels ?? [
                $this->channel(),
                $this->channel(['ChannelId' => 2, 'Name' => 'Park Facebook group', 'Platform' => 'facebook_group', 'PlatformLabel' => 'Facebook group',
                    'Icon' => 'fab fa-facebook', 'Link' => '', 'OpenUrl' => '', 'CadencePerWeek' => 0, 'Active' => false, 'InUse' => false]),
            ],
            'Settings' => ['DefaultPostTime' => '19:30', 'NeedsOk' => false, 'OnboardingDismissed' => false],
            'Platforms' => $this->platforms(),
            'SizeKeys' => ['ig_square', 'ig_portrait', 'story', 'landscape'],
            'People' => $this->people(),
            'Series' => [],
        ];
    }

    /** One ImpPlanSeries::listing() row. */
    private function series(array $over = []): array
    {
        return $over + [
            'SeriesId' => 41, 'Rule' => 'weekly', 'IntervalWeeks' => 1, 'Weekday' => 6, 'WeekOfMonth' => 0, 'MonthDay' => 0,
            'StartDate' => '2027-03-06', 'UntilDate' => '2028-03-04', 'LeadDays' => 0, 'ParkdayId' => 0,
            'Title' => 'Saturday fighter practice', 'Type' => 'social', 'Private' => false, 'Active' => true,
            'CreatedBy' => 11, 'CreatedByPersona' => 'Sir Bob', 'CanStop' => true, 'NextDates' => ['2027-03-13', '2027-03-20', '2027-03-27'],
        ];
    }

    /** One chip of ImpPlanItem::mine() Groups[].Items. */
    private function mineChip(array $over = []): array
    {
        return $over + [
            'ItemId' => 301, 'Token' => 'p7', 'ScopeName' => 'Ambient Forest', 'Type' => 'social', 'Title' => 'Save the date',
            'Status' => 'ready', 'Date' => '2027-04-02', 'HasTime' => true, 'Time' => '18:00', 'Tz' => 'America/Chicago',
            'DueUtc' => '2027-04-02 23:00:00', 'OverdueUtc' => '2027-04-03 23:00:00', 'PastDue' => false,
            'AssigneeId' => 12, 'AssigneePersona' => 'Lady Ann', 'Mine' => true, 'CampaignId' => 0, 'EventDetailId' => 0,
            'Platforms' => ['instagram'], 'ChannelNames' => ['Park Instagram'], 'HasImage' => true,
            'Private' => false, 'AskShare' => false, 'SourceItemId' => 0,
        ];
    }

    private function mineData(?array $groups = null, array $feed = ['On' => false, 'Url' => '']): array
    {
        return $this->shell('member', 'mine') + [
            'Groups' => $groups ?? [
                ['Token' => 'p7', 'ScopeName' => 'Ambient Forest', 'Items' => [
                    $this->mineChip(),
                    $this->mineChip(['ItemId' => 302, 'Title' => 'Park day reminder', 'Status' => 'draft', 'Platforms' => [], 'ChannelNames' => [],
                        'HasImage' => false, 'PastDue' => true, 'HasTime' => false, 'Time' => '', 'Date' => '2027-03-30']),
                ]],
                ['Token' => 'k3', 'ScopeName' => 'Kingdom of the Wetlands', 'Items' => [
                    $this->mineChip(['ItemId' => 303, 'Token' => 'k3', 'ScopeName' => 'Kingdom of the Wetlands', 'Type' => 'print',
                        'Title' => 'Coronation flyers', 'Status' => 'in_progress', 'Platforms' => [], 'ChannelNames' => []]),
                    $this->mineChip(['ItemId' => 304, 'Token' => 'k3', 'ScopeName' => 'Kingdom of the Wetlands', 'Title' => 'Posted last week',
                        'Status' => 'posted']),
                ]],
            ],
            'Truncated' => false,
            'Feed' => $feed,
        ];
    }

    /** The text a person reads: no <script> bodies, no tags. */
    private function visibleText(string $html): string
    {
        return strip_tags((string) preg_replace('#<script\b[^>]*>.*?</script>#si', '', $html));
    }

    private function assertScriptsInOrder(string $html, array $files): void
    {
        $order = array_map(static fn (string $f) => strpos($html, $f), $files);
        $this->assertNotContains(false, $order, 'every script is loaded: ' . implode(', ', $files));
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'scripts load in order');
    }

    // -----------------------------------------------------------------------
    // Channels
    // -----------------------------------------------------------------------

    public function testChannelsPageSaysTheOrkNeverNeedsAPassword(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertStringContainsString(self::NEVER, $html);
        $this->assertStringNotContainsString('type="password"', $html);
        // Ruling: the plan's strip_tags() check reads only what a person sees. The header's
        // shell JSON names the scope's route `token` ("p7"), which is not an account token.
        $this->assertStringNotContainsString('token', strtolower($this->visibleText($html)));
    }

    public function testChannelsListShowsEveryChannelWithItsActions(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertSame(1, preg_match('#<table[^>]*id="impla-channels"[^>]*>#', $html, $t));
        $this->assertStringContainsString('imp-dt', $t[0]);
        foreach (['Channel', 'Site or app', 'Image shape', 'Posts wanted a week', 'Status'] as $h) {
            $this->assertMatchesRegularExpression('#<th[^>]*>' . preg_quote($h, '#') . '</th>#', $html, $h);
        }
        $this->assertSame(1, preg_match('#<tr[^>]*data-id="1"[^>]*>.*?</tr>#s', $html, $used));
        $this->assertStringContainsString('Park Instagram', $used[0]);
        $this->assertStringContainsString('data-act="edit"', $used[0]);
        $this->assertStringContainsString('data-act="archive"', $used[0]);
        $this->assertStringNotContainsString('data-act="remove"', $used[0], 'a channel on items is archived, never removed');
        $this->assertSame(1, preg_match('#<tr[^>]*data-id="2"[^>]*>.*?</tr>#s', $html, $archived));
        $this->assertStringContainsString('Archived', $archived[0]);
        $this->assertStringContainsString('data-act="unarchive"', $archived[0]);
        $this->assertStringContainsString('data-act="remove"', $archived[0]);
        $this->assertStringNotContainsString('id="impla-starters"', $html, 'the starter list is for a group with no channels');
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
    }

    public function testConnectIsOfferedOnlyWhenTheServerCanStoreConnections(): void
    {
        $row = static fn (string $html, int $id): string => preg_match('#<tr[^>]*data-id="' . $id . '"[^>]*>.*?</tr>#s', $html, $m) === 1 ? $m[0] : '';
        $off = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertStringNotContainsString('data-act="connect"', $off);
        $this->assertStringNotContainsString('Zapier', $this->visibleText(explode('<template', $off)[0]));

        $on = $this->impRender('ImpPlan_channels.tpl', ['CanConnect' => true] + $this->channelsData());
        $this->assertStringContainsString('<span>Connect</span>', $row($on, 1));
        $this->assertStringNotContainsString('data-act="connect"', $row($on, 2), 'an archived channel');
        $this->assertStringContainsString('<template id="impla-chconnect-tpl">', $on);

        $conn = [1 => ['Kind' => 'webhook', 'Label' => 'Zapier']];
        $html = $this->impRender('ImpPlan_channels.tpl', ['CanConnect' => true, 'Connections' => $conn] + $this->channelsData());
        $this->assertStringContainsString('Through Zapier', $row($html, 1));
        $this->assertStringContainsString('<span>Connection</span>', $row($html, 1));
        $this->assertSame($conn, $this->impConfig($html)['planner']['connections']);
        $this->assertStringNotContainsString('token', strtolower($this->visibleText($html)));
    }

    public function testTheAddFormOffersEveryPlatformAndSize(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertStringContainsString('id="impla-chform"', $html);
        $this->assertStringContainsString('<option value="tiktok">TikTok</option>', $html);
        $this->assertStringContainsString('<option value="ig_portrait"', $html);
        $this->assertStringContainsString('maxlength="80"', $html);
        $this->assertStringContainsString('<template id="impla-chedit-tpl">', $html);
        $this->assertStringContainsString('<template id="impla-chremove-tpl">', $html);
    }

    public function testAGroupWithNoChannelsGetsTheSixStarters(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData([]));
        $this->assertStringContainsString('id="impla-starters"', $html);
        foreach (['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok'] as $key) {
            $this->assertMatchesRegularExpression('#<li[^>]*data-platform="' . $key . '"#', $html, $key);
        }
        $this->assertStringNotContainsString('id="impla-channels"', $html, 'no empty table');
        $this->assertSame(['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok'], $this->impConfig($html)['planner']['starters']);
        $this->assertStringContainsString(self::NEVER, $html);
    }

    public function testScopeSettingsShowTheDefaultPostTime(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertStringContainsString('id="impla-settings"', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-posttime"[^>]*value="19:30"#', $html);
        $this->assertStringContainsString('7:30 PM', $html, 'the time reads as a person would say it');
    }

    public function testChannelsScriptsAndStyles(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertScriptsInOrder($html, ['revised.js', 'jquery.dataTables.min.js', 'imp/imp-core.js', 'imp/imp-api.js', 'imp/imp-plan-core.js', 'imp/imp-plan-connect.js', 'imp/imp-plan-channels.js']);
        $this->assertStringContainsString('style/imp-plan.css', $html);
        $this->assertStringContainsString('style/imp-plan-admin.css', $html);
        $this->assertLessThan(strpos($html, 'imp-plan-admin.css'), strpos($html, 'style/imp-plan.css'), 'the shared Planner sheet loads first');
        $this->assertStringContainsString('flatpickr', $html);
    }

    public function testTheChannelsConfigIsScriptSafe(): void
    {
        $data = $this->channelsData([$this->channel(['Name' => "</script><b>X \xC3\x28 group"])]);
        $html = $this->impRender('ImpPlan_channels.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html);
        $this->assertStringContainsString('</script><b>X', $c['planner']['channels'][0]['Name']);
        $this->assertSame('p7', $c['scope']);
        $this->assertSame('csrf-x', $c['csrf']);
        $this->assertSame('channels', $c['planner']['page']);
    }

    // -----------------------------------------------------------------------
    // Campaign list
    // -----------------------------------------------------------------------

    public function testCampaignListIsATableWithCountsAndState(): void
    {
        $html = $this->impRender('ImpPlan_campaigns.tpl', $this->campaignsData('member', [
            $this->listRow(),
            $this->listRow(['CampaignId' => 22, 'Name' => 'Coronation', 'State' => 'ended', 'RetroDue' => true, 'OwnerPersona' => '']),
        ]));
        $this->assertSame(1, preg_match('#<table[^>]*id="impla-campaigns"[^>]*>#', $html, $t));
        $this->assertStringContainsString('imp-dt', $t[0]);
        foreach (['Campaign', 'Dates', 'Goal', 'Led by', 'Items', 'Status'] as $h) {
            $this->assertMatchesRegularExpression('#<th[^>]*>' . preg_quote($h, '#') . '</th>#', $html, $h);
        }
        $this->assertSame(1, preg_match('#<tr[^>]*data-id="21"[^>]*>.*?</tr>#s', $html, $row));
        $this->assertStringContainsString('12 planned · 7 posted · 1 skipped', $row[0]);
        $this->assertStringContainsString('ImpPlan/campaign/p7&amp;id=21', $row[0]);
        $this->assertStringContainsString('Apr 1 – Apr 30, 2027', $row[0]);
        $this->assertStringContainsString('Running', $row[0]);
        $this->assertStringContainsString('background-color: #2f855a', $row[0]);
        $this->assertSame(1, preg_match('#<tr[^>]*data-id="22"[^>]*>.*?</tr>#s', $html, $ended));
        $this->assertStringContainsString('Ended', $ended[0]);
        $this->assertStringContainsString('How did it go?', $ended[0]);
        $this->assertStringNotContainsString(' title="', $html);
    }

    public function testNewCampaignIsAnInlineFormAndAnEmptyListSaysWhatACampaignIs(): void
    {
        $html = $this->impRender('ImpPlan_campaigns.tpl', $this->campaignsData('member', []));
        $this->assertStringContainsString('New campaign', $html);
        $this->assertStringContainsString('id="impla-new-form"', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-new-name"[^>]*maxlength="120"#', $html);
        $this->assertStringContainsString('No campaigns yet', $html);
        $this->assertStringNotContainsString('id="impla-campaigns"', $html, 'no empty table');
        $this->assertScriptsInOrder($html, ['revised.js', 'imp/imp-core.js', 'imp/imp-api.js', 'imp/imp-plan-core.js', 'imp/imp-plan-campaign.js']);
        $this->assertStringContainsString('style/imp-plan-admin.css', $html);
    }

    public function testTheCampaignListConfigIsScriptSafe(): void
    {
        $html = $this->impRender('ImpPlan_campaigns.tpl', $this->campaignsData('member', [$this->listRow(['Name' => "</script><b>X \xC3\x28"])]));
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html);
        $this->assertStringContainsString('</script><b>X', $c['planner']['campaigns'][0]['Name']);
        $this->assertSame('campaigns', $c['planner']['page']);
    }

    // -----------------------------------------------------------------------
    // One campaign
    // -----------------------------------------------------------------------

    public function testCampaignPageOffersRetroOnlyAfterTheEndAndAlwaysCopy(): void
    {
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(['EndDate' => '2099-04-30'])));
        $this->assertStringNotContainsString('id="impla-retro-form"', $html);
        $this->assertStringNotContainsString('How did it go?', $html);
        $this->assertStringContainsString('Copy campaign', $html);
        $this->assertStringContainsString('id="impla-copy-form"', $html);

        $due = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(['RetroDue' => true, 'EndDate' => '2020-04-30'])));
        $this->assertStringContainsString('id="impla-retro-form"', $due);
        $this->assertStringContainsString('How did it go?', $due);
        $this->assertStringContainsString('You were aiming for 15 new players', $due);
        $this->assertStringContainsString('Copy campaign', $due);
    }

    public function testACopyStartsOnTheSameWeekdayInTheFuture(): void
    {
        foreach (['2020-04-04', date('Y-m-d')] as $start) {
            $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(['StartDate' => $start])));
            $this->assertSame(1, preg_match('#id="impla-copy-start" value="(\d{4}-\d{2}-\d{2})"#', $html, $m));
            $this->assertGreaterThanOrEqual(date('Y-m-d'), $m[1]);
            $this->assertNotSame($start, $m[1]);
            $this->assertSame(date('D', strtotime($start)), date('D', strtotime($m[1])));
        }
    }

    public function testASavedRetroIsShownAndTheCopyFormCarriesItForward(): void
    {
        $c = $this->campaign(['EndDate' => '2020-04-30', 'RetroNote' => 'Flyers at the game store worked best.', 'ResultValue' => 11, 'ResultAt' => '2020-05-02 10:00:00']);
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $c));
        $this->assertStringContainsString('Flyers at the game store worked best.', $html);
        $this->assertStringContainsString('11 of 15 new players', $html);
        $this->assertSame(1, preg_match('#<form[^>]*id="impla-copy-form".*?</form>#s', $html, $copy));
        $this->assertStringContainsString('Flyers at the game store worked best.', $copy[0], 'the note is shown to whoever copies the campaign');

        $copied = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign([
            'CopiedFromId' => 9, 'CopiedFromName' => 'Spring recruitment 2026', 'CopiedFromRetro' => 'Start the posts two weeks earlier.',
        ])));
        $this->assertStringContainsString('Spring recruitment 2026', $copied);
        $this->assertStringContainsString('Start the posts two weeks earlier.', $copied);
    }

    public function testCampaignHeaderIsEditableInPlace(): void
    {
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign()));
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-name"[^>]*value="Spring recruitment"#', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-goal"[^>]*maxlength="200"#', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-start"[^>]*value="2027-04-01"#', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-end"[^>]*value="2027-04-30"#', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-hashtags"[^>]*value="\#SpringWar \#Amtgard"#', $html);
        $this->assertMatchesRegularExpression('#<option value="11" selected>Sir Bob</option>#', $html);
        $this->assertStringContainsString('id="impla-swatches"', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*type="checkbox"[^>]*name="event"[^>]*value="501"[^>]*checked#', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*type="checkbox"[^>]*name="event"[^>]*value="502"#', $html);
        $this->assertStringContainsString('id="impla-save"', $html);
        $this->assertStringContainsString('id="impla-conflict"', $html);
    }

    public function testCountsMixAndGaps(): void
    {
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign()));
        $this->assertStringContainsString('12 planned · 7 posted · 1 skipped', $html);
        $this->assertStringContainsString('id="impla-timeline"', $html);
        $this->assertSame(1, preg_match('#id="impla-mix".*?</section>#s', $html, $mix));
        $this->assertStringContainsString('Park Instagram', $mix[0]);
        $this->assertStringContainsString('data-platform="facebook_group"', $mix[0]);
        $this->assertSame(1, preg_match('#id="impla-gaps".*?</section>#s', $html, $gaps));
        $this->assertStringContainsString('Apr 5 – Apr 14', $gaps[0]);
        $this->assertStringContainsString('10 days', $gaps[0]);
        $this->assertStringContainsString('+ Add a post here', $gaps[0]);
        $this->assertStringContainsString('ImpPlan/item/p7&amp;new=1&amp;date=2027-04-05&amp;campaign=21&amp;type=social', $gaps[0]);
    }

    public function testDeleteIsOfferedOnlyWhereAllowedAndConfirmedInPage(): void
    {
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign()));
        $this->assertStringContainsString('id="impla-delete"', $html);
        $this->assertStringContainsString('Its items stay on the plan', $html);
        $none = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(['CanDelete' => false])));
        $this->assertStringNotContainsString('id="impla-delete"', $none);
    }

    public function testReadAccessRendersNoControls(): void
    {
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(['RetroDue' => true, 'EndDate' => '2020-04-30']), 'read'));
        $this->assertStringContainsString('Spring recruitment', $html);
        $this->assertStringContainsString('View only', $html);
        foreach (['id="impla-save"', 'id="impla-name"', 'id="impla-copy-form"', 'id="impla-delete"', 'id="impla-retro-form"', '+ Add a post here'] as $s) {
            $this->assertStringNotContainsString($s, $html, $s);
        }
        $this->assertStringContainsString('12 planned · 7 posted · 1 skipped', $html);
    }

    public function testCampaignScriptsAndConfig(): void
    {
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('manager', $this->campaign()));
        $this->assertScriptsInOrder($html, ['revised.js', 'imp/imp-core.js', 'imp/imp-api.js', 'imp/imp-plan-core.js', 'imp/imp-plan-campaign.js']);
        $this->assertSame(1, substr_count($html, 'imp-brand-core.js'), 'the swatches read the brand through ImpBrandCore');
        $c = $this->impConfig($html);
        $this->assertSame('campaign', $c['planner']['page']);
        $this->assertSame(21, $c['planner']['campaign']['CampaignId']);
        $this->assertSame('edit', $c['planner']['access']);
        $this->assertSame(3, $c['planner']['campaign']['Version']);
        $this->assertSame(['MundaneId' => 11, 'Persona' => 'Sir Bob'], $c['planner']['people'][0]);
        $this->assertArrayNotHasKey('brand', $c['planner'], 'the brand comes only from window.ImpBrand (R10)');
    }

    public function testTheCampaignConfigIsScriptSafe(): void
    {
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(['Name' => "</script><b>X \xC3\x28"])));
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html);
        $this->assertStringContainsString('</script><b>X', $c['planner']['campaign']['Name']);
    }

    // -----------------------------------------------------------------------
    // My items (Task 86, PL-S5, PL-S6)
    // -----------------------------------------------------------------------

    public function testMinePageListsEveryScopeAndOffersTheFeedControl(): void
    {
        $html = $this->impRender('ImpPlan_mine.tpl', $this->mineData());
        $this->assertSame(2, preg_match_all('#<section[^>]*class="[^"]*impla-mine-group[^"]*"#', $html), 'one block per group');
        $this->assertStringContainsString('Ambient Forest', $html);
        $this->assertStringContainsString('Kingdom of the Wetlands', $html);
        $this->assertNotFalse(strpos($html, 'Coronation flyers'));
        $this->assertLessThan(strpos($html, 'Coronation flyers'), strpos($html, 'Save the date'), 'groups keep the lib order');
        $this->assertStringContainsString('ImpPlan/index/k3', $html, "each group links to its own plan");
        $this->assertStringContainsString('id="impla-feed"', $html);
        $this->assertStringContainsString('Get my calendar link', $html);
        $this->assertStringNotContainsString('Copy link', $html, 'no link to copy while the feed is off');

        $url = 'https://ork.example/orkui/index.php?Route=ImpPlan/feed/' . str_repeat('a', 40) . '.ics';
        $on = $this->impRender('ImpPlan_mine.tpl', $this->mineData(null, ['On' => true, 'Url' => $url]));
        $this->assertStringContainsString('Copy link', $on);
        $this->assertStringContainsString('Make a new link', $on);
        $this->assertStringContainsString('Turn off', $on);
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-feed-url"[^>]*readonly#', $on);
        $this->assertStringContainsString(htmlspecialchars($url, ENT_QUOTES), $on);
        $this->assertStringContainsString('id="impla-feed-confirm"', $on, 'reset and turn off are confirmed in the page');
        $this->assertStringNotContainsString(' title="', $on);
    }

    public function testMineRowsCarryThePostNowActions(): void
    {
        $html = $this->impRender('ImpPlan_mine.tpl', $this->mineData());
        $row = static function (int $id) use ($html): string {
            return preg_match('#<li[^>]*data-item="' . $id . '"[^>]*>.*?</li>#s', $html, $m) === 1 ? $m[0] : '';
        };
        $post = $row(301);
        $this->assertStringContainsString('ImpPlan/item/p7&amp;id=301&amp;kit=1', $post, 'Post now opens the post-now kit');
        $this->assertStringContainsString('Post now', $post);
        $this->assertStringContainsString('data-act="skip"', $post);
        $this->assertStringNotContainsString('data-act="posted"', $post, 'with channels, each place is marked in the kit');
        $this->assertStringContainsString('Park Instagram', $post);
        $this->assertStringContainsString('Fri, Apr 2 · 6:00 PM', $post);
        $this->assertStringContainsString('impl-status-ready', $post);

        $bare = $row(302);
        $this->assertStringContainsString('data-act="posted"', $bare, 'a post with no channels is marked posted in one tap');
        $this->assertStringContainsString('Past due', $bare);
        $this->assertStringContainsString('Tue, Mar 30', $bare);

        $task = $row(303);
        $this->assertStringContainsString('data-act="done"', $task);
        $this->assertStringNotContainsString('kit=1', $task);
        $this->assertStringContainsString('ImpPlan/item/k3&amp;id=303', $task, 'every row opens in its own group');

        $closed = $row(304);
        $this->assertStringNotContainsString('data-act=', $closed, 'a posted item has nothing left to do');
        $this->assertStringContainsString('impl-status-posted', $closed);
    }

    public function testMineSaysSoWhenNothingIsAssigned(): void
    {
        $html = $this->impRender('ImpPlan_mine.tpl', $this->mineData([]));
        $this->assertStringContainsString('Nothing is assigned to you', $html);
        $this->assertStringContainsString('ImpPlan/index/p7', $html);
        $this->assertStringContainsString('id="impla-feed"', $html, 'the feed can be turned on before anything is assigned');
        $trunc = $this->impRender('ImpPlan_mine.tpl', ['Truncated' => true] + $this->mineData());
        $this->assertStringContainsString('id="impla-mine-truncated"', $trunc);
    }

    public function testMineScriptsAndStyles(): void
    {
        $html = $this->impRender('ImpPlan_mine.tpl', $this->mineData());
        $this->assertScriptsInOrder($html, ['revised.js', 'imp/imp-core.js', 'imp/imp-api.js', 'imp/imp-plan-core.js', 'imp/imp-plan-mine.js']);
        $this->assertStringContainsString('style/imp-plan.css', $html);
        $this->assertStringContainsString('style/imp-plan-admin.css', $html);
        $c = $this->impConfig($html);
        $this->assertSame('mine', $c['planner']['page']);
        $this->assertSame(['On' => false, 'Url' => ''], $c['planner']['feed']);
        $this->assertSame('p7', $c['scope']);
    }

    public function testTheMineConfigIsScriptSafe(): void
    {
        $groups = [['Token' => 'p7', 'ScopeName' => 'Ambient Forest', 'Items' => [$this->mineChip(['Title' => "</script><b>X \xC3\x28 post"])]]];
        $html = $this->impRender('ImpPlan_mine.tpl', $this->mineData($groups));
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html);
        $this->assertStringContainsString('</script><b>X', $c['planner']['groups'][0]['Items'][0]['Title']);
    }

    // -----------------------------------------------------------------------
    // Channels page, second wave (Task 86): sign-off, recurring items, hand-over
    // -----------------------------------------------------------------------

    public function testSettingsOfferOfficerSignOff(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertMatchesRegularExpression('#<input[^>]*type="checkbox"[^>]*id="impla-needsok"#', $html);
        $this->assertStringContainsString("An officer must OK each post before it goes out", $html);
        $this->assertDoesNotMatchRegularExpression('#<input[^>]*id="impla-needsok"[^>]*checked#', $html);
        $on = $this->channelsData();
        $on['Settings']['NeedsOk'] = true;
        $this->assertMatchesRegularExpression('#<input[^>]*id="impla-needsok"[^>]*checked#', $this->impRender('ImpPlan_channels.tpl', $on));
    }

    public function testRecurringItemsAreListedWithStop(): void
    {
        $data = $this->channelsData();
        $data['Series'] = [
            $this->series(),
            $this->series(['SeriesId' => 42, 'Rule' => 'monthly_weekday', 'Weekday' => 2, 'WeekOfMonth' => 5, 'Title' => 'Monthly business meeting',
                'CanStop' => false, 'CreatedByPersona' => 'Lady Ann']),
            $this->series(['SeriesId' => 43, 'Rule' => 'every_n_weeks', 'IntervalWeeks' => 2, 'Weekday' => 7, 'ParkdayId' => 9, 'LeadDays' => 2,
                'Title' => 'See you at Ambient Forest Sunday']),
            $this->series(['SeriesId' => 44, 'Title' => 'Old repeat', 'Active' => false, 'CanStop' => false, 'NextDates' => []]),
        ];
        $html = $this->impRender('ImpPlan_channels.tpl', $data);
        $this->assertStringContainsString('id="impla-series"', $html);
        $this->assertSame(1, preg_match('#<table[^>]*id="impla-series-table"[^>]*>#', $html, $t));
        $this->assertStringContainsString('imp-dt', $t[0]);
        $row = static fn (int $id): string => preg_match('#<tr[^>]*data-series="' . $id . '"[^>]*>.*?</tr>#s', $html, $m) === 1 ? $m[0] : '';
        $this->assertStringContainsString('Every Saturday', $row(41));
        $this->assertStringContainsString('Sat, Mar 13', $row(41));
        $this->assertStringContainsString('data-act="stop"', $row(41));
        $this->assertStringContainsString('The last Tuesday of each month', $row(42));
        $this->assertStringNotContainsString('data-act="stop"', $row(42), 'only its creator or an officer can stop it');
        $this->assertStringContainsString('Every 2 weeks on Sunday', $row(43));
        $this->assertStringContainsString('2 days before', $row(43));
        $this->assertStringContainsString('Stopped', $row(44));
        $this->assertStringNotContainsString('data-act="stop"', $row(44));
        $this->assertStringContainsString('<template id="impla-seriesstop-tpl">', $html, 'Stop is confirmed in the page');
        $this->assertStringContainsString('Items already on the plan stay', $html);

        $none = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertStringNotContainsString('id="impla-series-table"', $none, 'no empty table');
        $this->assertStringContainsString('None yet. To set one up', $none);
    }

    public function testHandOverConfirmsWithACountBeforeItMovesAnything(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertSame(1, preg_match('#<form[^>]*id="impla-handover"[^>]*>.*?</form>#s', $html, $f));
        $this->assertMatchesRegularExpression('#<select[^>]*id="impla-handover-from"#', $f[0]);
        $this->assertMatchesRegularExpression('#<select[^>]*id="impla-handover-to"#', $f[0]);
        $this->assertStringContainsString('<option value="12">Lady Ann</option>', $f[0]);
        $this->assertStringContainsString('No one yet', $f[0], 'items can be left for someone to pick up');
        $this->assertStringContainsString('Next: check how many', $f[0], 'the first step only counts');
        $this->assertSame(1, preg_match('#<div[^>]*id="impla-handover-confirm"[^>]*>.*?</div>\s*</div>#s', $f[0], $confirm));
        $this->assertStringContainsString('hidden', $confirm[0]);
        $this->assertStringContainsString('data-act="apply"', $confirm[0]);
        $this->assertStringContainsString('data-act="cancel"', $confirm[0]);
        $this->assertStringContainsString('data-fill="question"', $confirm[0]);
        $this->assertStringNotContainsString('confirm(', $html);
        $this->assertSame('Sir Bob', $this->impConfig($html)['planner']['people'][0]['Persona']);
    }

    public function testTheSeriesListIsScriptSafe(): void
    {
        $data = $this->channelsData();
        $data['Series'] = [$this->series(['Title' => "</script><b>X \xC3\x28 repeat"])];
        $html = $this->impRender('ImpPlan_channels.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $this->assertStringContainsString('</script><b>X', $this->impConfig($html)['planner']['series'][0]['Title']);
    }

    // -----------------------------------------------------------------------
    // Campaign page, second wave (Task 86): Who came (PL-S9)
    // -----------------------------------------------------------------------

    public function testCampaignShowsWhatTheOrkSaw(): void
    {
        $results = ['Started' => true, 'Attendance' => 42, 'FirstTimers' => 6, 'FirstTimersLastYear' => 4, 'Through' => '2027-04-20'];
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(), 'edit', $results));
        $this->assertSame(1, preg_match('#<section[^>]*id="impla-results".*?</section>#s', $html, $r));
        $this->assertStringContainsString('Who came', $r[0]);
        $this->assertStringContainsString('42', $r[0]);
        $this->assertStringContainsString('at the events it promotes', $r[0]);
        $this->assertStringContainsString('6', $r[0]);
        $this->assertStringContainsString('first-time players', $r[0]);
        $this->assertStringContainsString('Same dates last year: 4', $r[0]);
        $this->assertStringContainsString('Apr 20', $r[0], 'a running campaign says how far the counts go');
        $this->assertStringContainsString('No names', $r[0]);

        $amtgard = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData(
            'member',
            $this->campaign(),
            'edit',
            ['Started' => true, 'Attendance' => null, 'FirstTimers' => null, 'FirstTimersLastYear' => null, 'Through' => '2027-04-20']
        ));
        $this->assertSame(1, preg_match('#<section[^>]*id="impla-results".*?</section>#s', $amtgard, $a));
        $this->assertStringNotContainsString('first-time players', $a[0]);
        $this->assertStringContainsString('Tick an event above', $a[0]);

        $early = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData(
            'member',
            $this->campaign(),
            'edit',
            ['Started' => false, 'Attendance' => null, 'FirstTimers' => null, 'FirstTimersLastYear' => null, 'Through' => '']
        ));
        $this->assertStringContainsString('once the campaign starts', $early);

        $none = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign()));
        $this->assertStringNotContainsString('id="impla-results"', $none, 'refused results show nothing');
    }

    // -----------------------------------------------------------------------
    // Design pass: main column + rail, Add channel behind a button
    // -----------------------------------------------------------------------

    public function testTheCampaignPlanSitsBesideItsAnalysis(): void
    {
        $results = ['Started' => true, 'Attendance' => 3, 'FirstTimers' => null, 'FirstTimersLastYear' => null, 'Through' => '2027-04-20'];
        $html = $this->impRender('ImpPlan_campaign.tpl', $this->campaignData('member', $this->campaign(['RetroDue' => true, 'EndDate' => '2020-04-30']), 'edit', $results));
        $cols = strpos($html, 'imp-cols impla-campaign-cols');
        $this->assertNotFalse($cols);
        $this->assertLessThan(strpos($html, '<aside class="imp-rail">'), strpos($html, 'id="impla-timeline"'), 'the plan is the main column');
        foreach (['id="impla-mix"', 'id="impla-gaps"', 'id="impla-results"', 'id="impla-retro"'] as $id) {
            $this->assertGreaterThan(strpos($html, '<aside class="imp-rail">'), strpos($html, $id), $id . ' is in the rail');
            $this->assertLessThan(strpos($html, '</aside>'), strpos($html, $id), $id . ' is in the rail');
        }
        $this->assertSame(1, preg_match('#<section[^>]*id="impla-timeline".*?</section>#s', $html, $tl));
        $this->assertStringContainsString('imp-btn-sm', $tl[0], 'Add an item sits in the section head');
        $this->assertStringContainsString('impla-f-owner', $html);
    }

    public function testChannelsSplitIntoMainAndRailAndAddChannelIsBehindAButton(): void
    {
        $html = $this->impRender('ImpPlan_channels.tpl', $this->channelsData());
        $this->assertSame(1, preg_match('#<button[^>]*id="impla-ch-new"[^>]*>#', $html, $b));
        $this->assertStringContainsString('aria-expanded="false"', $b[0]);
        $this->assertStringContainsString('aria-controls="impla-chform"', $b[0]);
        $this->assertSame(1, preg_match('#<form[^>]*id="impla-chform"[^>]*>#', $html, $f));
        $this->assertStringContainsString(' hidden', $f[0], 'the form is closed while channels exist');
        $rail = strpos($html, '<aside class="imp-rail">');
        $this->assertNotFalse($rail);
        $this->assertLessThan($rail, strpos($html, 'id="impla-series"'), 'Recurring items are in the main column');
        $this->assertGreaterThan($rail, strpos($html, 'id="impla-settings"'));
        $this->assertGreaterThan(strpos($html, 'id="impla-settings"'), strpos($html, 'id="impla-handover"'));

        $none = $this->impRender('ImpPlan_channels.tpl', $this->channelsData([]));
        $this->assertSame(1, preg_match('#<form[^>]*id="impla-chform"[^>]*>#', $none, $nf));
        $this->assertStringNotContainsString(' hidden', $nf[0], 'the form stays open when there are no channels');
        $this->assertStringContainsString('aria-expanded="true"', $none);
    }

    public function testMineListsTheItemsBeforeTheFeedAndRowsHaveNoOpenButton(): void
    {
        $html = $this->impRender('ImpPlan_mine.tpl', $this->mineData());
        $this->assertLessThan(strpos($html, 'id="impla-feed"'), strpos($html, 'Save the date'), 'the items come first');
        $this->assertGreaterThan(strpos($html, '<aside class="imp-rail">'), strpos($html, 'id="impla-feed"'));
        $this->assertStringNotContainsString('<span>Open</span>', $html, 'the title is the link');
        $empty = $this->impRender('ImpPlan_mine.tpl', $this->mineData([]));
        $this->assertStringContainsString('imp-empty-line', $empty);
    }
}
