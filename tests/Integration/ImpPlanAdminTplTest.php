<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner's admin pages (Task 66): the campaign list
 * (ImpPlan_campaigns.tpl), one campaign (ImpPlan_campaign.tpl) and the
 * manager's channels page (ImpPlan_channels.tpl). Rendered from fixture data
 * shaped as Controller_ImpPlan::campaigns / campaign / channels set it; no
 * database.
 */
final class ImpPlanAdminTplTest extends TestCase
{
    use ImpTplRender;

    private const NEVER = 'The ORK never posts for you and never needs your account password.';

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

    private function campaignData(string $role, array $campaign, string $access = 'edit'): array
    {
        return $this->shell($role, 'campaigns') + [
            'Campaign' => $campaign,
            'Access' => $access,
            'Results' => null,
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
        ];
    }

    /** window.ImpConfig, decoded; fails when it is missing or not valid JSON. */
    private function config(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.ImpConfig = (.*?);</script>#s', $html, $m), 'window.ImpConfig is printed once');
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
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
        foreach (['Channel', 'Platform', 'Image size', 'Posts a week', 'Status'] as $h) {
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
        $this->assertSame(['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok'], $this->config($html)['planner']['starters']);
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
        $this->assertScriptsInOrder($html, ['revised.js', 'jquery.dataTables.min.js', 'imp/imp-core.js', 'imp/imp-api.js', 'imp/imp-plan-core.js', 'imp/imp-plan-channels.js']);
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
        $c = $this->config($html);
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
        foreach (['Campaign', 'Dates', 'Goal', 'Owner', 'Items', 'State'] as $h) {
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
        $c = $this->config($html);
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
        $this->assertStringContainsString('Target: 15 new players', $due);
        $this->assertStringContainsString('Copy campaign', $due);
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
        $c = $this->config($html);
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
        $c = $this->config($html);
        $this->assertStringContainsString('</script><b>X', $c['planner']['campaign']['Name']);
    }
}
