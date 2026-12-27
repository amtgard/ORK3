<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner item page (Task 65): ImpPlan_item.tpl, the item card edited in
 * place and the post-now kit. Rendered from fixture data shaped as
 * Controller_ImpPlan::item sets it (ImpPlanItem::get rows, the scope's
 * channels, people and campaigns); no database.
 */
final class ImpPlanItemTplTest extends TestCase
{
    use ImpTplRender;

    private const EVIL = "</script><b>X\xC3\x28";

    // -----------------------------------------------------------------------
    // Fixture data
    // -----------------------------------------------------------------------

    /** The shell data ImpPage::impGate() sets for $role at park 12. */
    private function shellData(string $role): array
    {
        $urls = ['home' => 'Imp/home/p12', 'library' => 'Imp/index/p12', 'planner' => 'ImpPlan/index/p12'];
        $nav = [];
        foreach ($urls as $key => $route) {
            $nav[] = ['key' => $key, 'label' => ucfirst($key), 'icon' => 'fa-house', 'route' => $route, 'current' => $key === 'planner', 'count' => 0];
        }
        return [
            'ImpScope' => ['kingdom_id' => 7, 'park_id' => 12, 'token' => 'p12', 'name' => 'Marsh Park', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'planner', 'label' => 'Planner', 'title' => 'Marketing Planner', 'icon' => 'fa-calendar-days'],
                'Page' => 'plan', 'PageTitle' => 'Planner · Marketing', 'Nav' => $nav,
                'Subnav' => [
                    ['key' => 'plan', 'label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index/p12', 'current' => true, 'count' => 0],
                    ['key' => 'campaigns', 'label' => 'Campaigns', 'icon' => 'fa-bullhorn', 'route' => 'ImpPlan/campaigns/p12', 'current' => false, 'count' => 0],
                ],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'planner', 'HelpTitle' => 'How the Planner works', 'HelpRelease' => true,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
        ];
    }

    /** One item channel row as ImpPlanItem::shapeItem() builds it. */
    private function itemChannel(int $id, string $name, string $platform, string $state = 'pending', array $over = []): array
    {
        return $over + [
            'ChannelId' => $id, 'Name' => $name, 'Platform' => $platform, 'Icon' => 'fab fa-instagram',
            'OpenUrl' => 'https://www.instagram.com/marshpark', 'DefaultSize' => 'ig_portrait', 'NeedsImage' => true, 'Active' => true,
            'CaptionOverride' => '', 'State' => $state, 'PostedBy' => 0, 'PostedByPersona' => '', 'PostedAt' => '', 'PostUrl' => '',
        ];
    }

    /** One attachment row as ImpPlanAsset::forItem() builds it. */
    private function asset(int $id, array $over = []): array
    {
        return $over + [
            'AssetId' => $id, 'Kind' => 'image', 'Origin' => 'studio', 'SizeKey' => 'ig_portrait', 'Width' => 1080, 'Height' => 1350,
            'Bytes' => 204800, 'AltText' => 'Two fighters cross swords', 'CreditLine' => '', 'RefId' => 0, 'RefLabel' => '',
            'Blocked' => false, 'Gone' => false,
        ];
    }

    /** An Item as ImpPlanItem::get() returns it: a social post at park 12; $over replaces keys. */
    private function item(array $over = []): array
    {
        return $over + [
            'ItemId' => 501, 'Token' => 'p12', 'ScopeName' => 'Marsh Park', 'KingdomId' => 7, 'ParkId' => 12,
            'Type' => 'social', 'Title' => 'Park day this Saturday', 'Status' => 'draft', 'Locked' => false,
            'Date' => '2026-12-12', 'HasTime' => true, 'Time' => '19:00', 'Tz' => 'America/Chicago',
            'DueUtc' => '2026-12-13 01:00:00', 'OverdueUtc' => '2026-12-13 01:00:00', 'PastDue' => false,
            'Caption' => 'Come fight with us at Marsh Park!', 'Notes' => 'Ask Fen for the photo.', 'Details' => [],
            'ImageElsewhere' => false, 'ReadyProblems' => [], 'AssigneeId' => 0, 'AssigneePersona' => '', 'AssigneeLost' => false,
            'CampaignId' => 0, 'CampaignName' => '', 'CampaignColor' => '', 'CampaignHashtags' => [],
            'EventId' => 0, 'EventDetailId' => 0, 'AnchorDate' => '', 'AnchorOffsetDays' => 0, 'AnchorName' => '', 'TemplateKey' => '',
            'Event' => null, 'FollowupDate' => '', 'FollowupDone' => false, 'Private' => false, 'AskShare' => false, 'AskShareNote' => '',
            'ShareStats' => null, 'SourceItemId' => 0, 'SourceName' => '', 'SeriesId' => 0, 'OkRequestedBy' => 0, 'ApprovedBy' => 0,
            'ApprovedByPersona' => '', 'ApprovedAt' => '', 'SendbackNote' => '', 'Version' => 3,
            'CreatedBy' => 41, 'CreatedByPersona' => 'Lady Fen', 'CreatedAt' => '2026-12-01 10:00:00',
            'UpdatedBy' => 41, 'UpdatedByPersona' => 'Lady Fen', 'UpdatedAt' => '2026-12-02 10:00:00',
            'Channels' => [$this->itemChannel(7, 'Park Instagram', 'instagram')],
            'Assets' => [],
            'Kit' => [],
        ];
    }

    private function readyPost(): array
    {
        return $this->item(['Status' => 'ready', 'Assets' => [$this->asset(61)]]);
    }

    /** The data Controller_ImpPlan::item hands the template. */
    private function itemData(string $role, ?array $item, array $over = []): array
    {
        $p = 'index.php?Route=';
        return $over + $this->shellData($role) + [
            'Item' => $item,
            'ItemAccess' => 'edit',
            'CanDelete' => true,
            'NewDefaults' => $item === null ? ['Date' => '2026-12-12', 'Type' => '', 'EventDetailId' => 0, 'CampaignId' => 0] : null,
            'OpenKit' => false,
            'Channels' => [
                ['ChannelId' => 7, 'Name' => 'Park Instagram', 'Platform' => 'instagram', 'PlatformLabel' => 'Instagram', 'Icon' => 'fab fa-instagram',
                    'Link' => '@marshpark', 'OpenUrl' => 'https://www.instagram.com/marshpark', 'DefaultSize' => 'ig_portrait', 'CadencePerWeek' => 0,
                    'Active' => true, 'SortOrder' => 0, 'NeedsImage' => true, 'InUse' => true],
                ['ChannelId' => 8, 'Name' => 'Park Discord', 'Platform' => 'discord', 'PlatformLabel' => 'Discord', 'Icon' => 'fab fa-discord',
                    'Link' => '', 'OpenUrl' => '', 'DefaultSize' => 'landscape', 'CadencePerWeek' => 0,
                    'Active' => true, 'SortOrder' => 1, 'NeedsImage' => false, 'InUse' => false],
            ],
            'People' => [['MundaneId' => 41, 'Persona' => 'Lady Fen', 'Role' => 'member'], ['MundaneId' => 42, 'Persona' => 'Sir Reed', 'Role' => 'manager']],
            'Campaigns' => [['CampaignId' => 3, 'Name' => 'Spring recruitment', 'Color' => '#2a5d3c']],
            'Settings' => ['DefaultPostTime' => '18:00', 'NeedsOk' => false, 'OnboardingDismissed' => false],
            'EventFacts' => null,
            'KitPicker' => [],
            'IsManager' => $role === 'manager',
            'impShowRule' => true,
            'StudioUrl' => $item !== null ? $p . 'Imp/studio/p12&plan=' . $item['ItemId'] . '&size=ig_portrait' : '',
            'PrintUrl' => $item !== null ? $p . 'ImpPrint/index/p12&plan=' . $item['ItemId'] . '&format=' : '',
            'PressUrl' => $item !== null ? $p . 'ImpPress/edit/p12&new=release&date=2026-12-12&plan=' . $item['ItemId'] : '',
        ];
    }

    public function testAnOfficerCanSendAPostBackFromItsOwnPageAndTheNoteShows(): void
    {
        $waiting = $this->item(['Status' => 'awaiting_ok']);
        $officer = $this->impRender('ImpPlan_item.tpl', $this->itemData('manager', $waiting));
        $this->assertStringContainsString('id="imp-plan-sendback"', $officer);
        $this->assertStringContainsString('What needs changing?', $officer);
        $this->assertStringContainsString(' hidden', $this->openTag($officer, 'imp-plan-sentback'), 'no note, no notice');
        $member = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $waiting));
        $this->assertStringNotContainsString('id="imp-plan-sendback"', $member);

        $back = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Status' => 'draft', 'SendbackNote' => 'Add the <address>.'])));
        $this->assertStringNotContainsString(' hidden', $this->openTag($back, 'imp-plan-sentback'));
        $this->assertStringContainsString('An officer asked for a change: <b>“Add the &lt;address&gt;.”</b>', $back);
    }

    /** The opening tag of the element with id $id. */
    private function openTag(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('#<[a-z]+[^>]*\bid="' . preg_quote($id, '#') . '"[^>]*>#', $html, $m), "#{$id} is rendered");
        return $m[0];
    }

    // -----------------------------------------------------------------------
    // The page frame and the kit
    // -----------------------------------------------------------------------

    public function testItemPageShowsTheNoMinorsLineAndTheKitFirstWhenReady(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->readyPost()));
        $this->assertStringContainsString('Photos may never show anyone under 18.', $html);
        $this->assertLessThan(strpos($html, 'id="imp-plan-card"'), strpos($html, 'id="imp-plan-kit"'));
        $this->assertStringNotContainsString(' hidden', $this->openTag($html, 'imp-plan-kit'));
        $this->assertStringContainsString('Ready to post', $html);
    }

    public function testTheKitWaitsBehindPostNowOnADraftAndOpensFirstWithKitInTheUrl(): void
    {
        $draft = $this->item(['Assets' => [$this->asset(61)]]);
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $draft));
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-kit'));

        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $draft, ['OpenKit' => true]));
        $this->assertStringNotContainsString(' hidden', $this->openTag($html, 'imp-plan-kit'));
        $this->assertTrue($this->impConfig($html)['planner']['openKit']);
    }

    public function testOneNextStepLeadsAndTheOtherStatusesWaitBehindChangeStatus(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Assets' => [$this->asset(61)]])));
        // imp-plan-item.js fills the step from ImpPlanCore.nextStep.
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-step'));
        $more = $this->from($html, 'imp-plan-status-more');
        $this->assertStringContainsString('<summary>Change status</summary>', $more);
        $this->assertStringContainsString('id="imp-plan-status-next"', $more);
        $this->assertStringNotContainsString('id="imp-plan-postnow"', $html);

        $posted = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Status' => 'posted', 'Locked' => true, 'Assets' => [$this->asset(61)]])));
        $this->assertStringNotContainsString('id="imp-plan-step"', $posted);
        $this->assertStringContainsString('Where it went', $posted);
    }

    public function testANewPostStartsWithItsDefaults(): void
    {
        $data = $this->itemData('member', null);
        $data['NewDefaults'] = ['Date' => '2026-12-12', 'Type' => 'social', 'EventDetailId' => 9, 'CampaignId' => 0, 'ParkdayId' => 0,
            'Title' => 'See you <Saturday>', 'Caption' => 'Park day is Saturday.', 'ChannelIds' => [7, 999], 'Time' => '18:00', 'AssigneeId' => 41];
        $data['EventChoices'] = [['DetailId' => 9, 'Label' => 'Spring War · Sat, Mar 6']];
        $html = $this->impRender('ImpPlan_item.tpl', $data);
        $this->assertStringContainsString('See you &lt;Saturday&gt;', $html);
        $this->assertStringContainsString('>Park day is Saturday.</textarea>', $html);
        $this->assertMatchesRegularExpression('#data-channel value="7"[^>]* checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#data-channel value="8"[^>]* checked#', $html);
        $this->assertStringContainsString('data-assignee="41" value="Lady Fen"', $html);
        $this->assertStringContainsString('value="18:00"', $this->openTag($html, 'imp-plan-time'));
        $this->assertStringContainsString('<option value="9" selected>Spring War · Sat, Mar 6</option>', $html);
        $this->assertStringContainsString('data-act="ideas"', $html);
    }

    public function testANewItemHasNoKitAndNoPostNow(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', null));
        $this->assertStringNotContainsString('id="imp-plan-kit"', $html);
        $this->assertStringNotContainsString('id="imp-plan-postnow"', $html);
        $this->assertStringContainsString('id="imp-plan-card"', $html);
        $this->assertStringContainsString('data-act="make-image"', $html, 'making the image adds the post first');
        $c = $this->impConfig($html)['planner'];
        $this->assertNull($c['item']);
        $this->assertSame('2026-12-12', $c['newDefaults']['Date']);
    }

    // -----------------------------------------------------------------------
    // Access
    // -----------------------------------------------------------------------

    public function testReadAccessRendersNoControls(): void
    {
        $item = $this->item(['Token' => 'k7', 'ScopeName' => 'Kingdom of the Wetlands', 'KingdomId' => 7, 'ParkId' => 0, 'Assets' => [$this->asset(61)]]);
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $item, [
            'ItemAccess' => 'read', 'CanDelete' => false, 'StudioUrl' => '', 'PrintUrl' => '', 'PressUrl' => '',
        ]));
        $card = substr($html, (int) strpos($html, 'id="imp-plan-item"'));
        $this->assertStringNotContainsString('>Save<', $card);
        $this->assertStringNotContainsString('data-act="save"', $card);
        $this->assertStringNotContainsString('id="imp-plan-status-control"', $card);
        $this->assertStringNotContainsString('id="imp-plan-postnow"', $card);
        $this->assertStringNotContainsString('id="imp-plan-kit"', $card);
        $this->assertStringNotContainsString('<textarea', $card);
        $this->assertStringNotContainsString('data-act="delete"', $card);
        $this->assertStringNotContainsString('>Replace<', $card);
        $this->assertMatchesRegularExpression('#class="[^"]*impl-item-group[^"]*"[^>]*>.*Kingdom of the Wetlands#s', $card);
        $this->assertStringContainsString('Come fight with us at Marsh Park!', $card);
        $this->assertSame('read', $this->impConfig($html)['planner']['access']);
    }

    public function testEditAccessHasSaveStatusAndDeleteBehindAnInPageConfirm(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $this->assertStringContainsString('data-act="save"', $html);
        $this->assertStringContainsString('id="imp-plan-status-control"', $html);
        $this->assertStringContainsString('data-act="delete"', $html);
        $this->assertStringContainsString("Delete this item? It's removed from the plan; this can't be undone.", $html);
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-confirm-delete'));

        $noDelete = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(), ['CanDelete' => false]));
        $this->assertStringNotContainsString('data-act="delete"', $noDelete);
        $this->assertStringNotContainsString('id="imp-plan-confirm-delete"', $noDelete);
    }

    public function testALockedItemIsReadOnlyBehindEditAnyway(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Status' => 'posted', 'Locked' => true]), [
            'StudioUrl' => '', 'PrintUrl' => '', 'PressUrl' => '',
        ]));
        $this->assertStringContainsString('data-act="unlock"', $html);
        $this->assertStringContainsString('Edit anyway', $html);
        $this->assertMatchesRegularExpression('#<textarea[^>]*id="imp-plan-caption"[^>]*\bdisabled\b#', $html);
    }

    // -----------------------------------------------------------------------
    // Studio links and attachments
    // -----------------------------------------------------------------------

    public function testStudioLinksAreAbsentWhenTheirUrlIsEmpty(): void
    {
        $print = $this->item(['ItemId' => 502, 'Type' => 'print', 'Status' => 'todo', 'Channels' => [], 'Details' => ['quantity' => 50, 'places' => 'Game stores']]);
        $with = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $print));
        $this->assertStringContainsString('Make the flyer', $with);
        $this->assertStringContainsString('ImpPrint/index/p12&amp;plan=502', $with);

        $without = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $print, ['PrintUrl' => '']));
        $this->assertStringNotContainsString('Make the flyer', $without);

        $social = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(), ['StudioUrl' => '']));
        $this->assertStringNotContainsString('Make the image', $social);
        $socialWith = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $this->assertStringContainsString('Make the image', $socialWith);
        $this->assertStringContainsString('Our image is somewhere else', $socialWith);
    }

    public function testImagesShowBySizeWithDownloadReplaceAndRemove(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Assets' => [$this->asset(61)]])));
        $this->assertStringContainsString('ImpPlan/file/61.thumb', $html);
        $this->assertStringContainsString('ImpPlan/file/61.full&amp;dl=1', $html);
        $this->assertStringContainsString('Imp/studio/p12&amp;plan=501&amp;size=ig_portrait&amp;replace=61', $html);
        $this->assertStringContainsString('data-act="asset-remove"', $html);
        $this->assertStringContainsString('1080×1350', $html);
    }

    public function testABlockedAttachmentShowsTheTakedownLineWithNoThumbnailOrDownload(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Assets' => [$this->asset(62, ['Blocked' => true])]])));
        $this->assertStringContainsString('The photo in this image was taken down. Make a new image.', $html);
        $this->assertStringNotContainsString('ImpPlan/file/62', $html);
        $this->assertStringContainsString('Make a new image', $html);
    }

    public function testALinkedDesignOpensInPrintStudio(): void
    {
        $print = $this->item(['ItemId' => 502, 'Type' => 'print', 'Status' => 'todo', 'Channels' => [],
            'Assets' => [$this->asset(70, ['Kind' => 'design', 'SizeKey' => '', 'RefId' => 88, 'RefLabel' => 'Park day flyer'])]]);
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $print));
        $this->assertStringContainsString('Park day flyer', $html);
        $this->assertStringContainsString('Open the design', $html);
        $this->assertStringContainsString('ImpPrint/index/p12&amp;plan=502&amp;format=&amp;design=88', $html);
    }

    // -----------------------------------------------------------------------
    // Press items and the Press Kit
    // -----------------------------------------------------------------------

    private function pressItem(array $kit): array
    {
        return $this->item(['ItemId' => 503, 'Type' => 'press', 'Status' => 'todo', 'Channels' => [],
            'Details' => ['outlet' => 'Marsh Gazette', 'contact' => 'news@gazette.example'], 'FollowupDate' => '2026-12-20', 'Kit' => $kit]);
    }

    public function testANonPublicKitItemShowsTheNoteInsteadOfCopyDownloadLink(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->pressItem([
            ['Id' => 31, 'Label' => 'Fact sheet', 'Available' => true, 'PublicUrl' => 'https://ork.example/orkui/index.php?Route=ImpPress/file/31'],
            ['Id' => 32, 'Label' => 'Team-only photo', 'Available' => true, 'PublicUrl' => ''],
        ])));
        $this->assertSame(1, substr_count($html, 'Copy download link'));
        $this->assertStringContainsString('data-copy="https://ork.example/orkui/index.php?Route=ImpPress/file/31"', $html);
        $this->assertStringContainsString('Not public. Ask an officer to make it public before sending it to the press.', $html);
        $this->assertStringContainsString('Marsh Gazette', $html);
    }

    public function testThePressLetterLinkNeedsAPressUrl(): void
    {
        $with = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->pressItem([])));
        $this->assertStringContainsString('Write a press letter', $with);
        $this->assertStringContainsString('ImpPress/edit/p12&amp;new=release&amp;date=2026-12-12&amp;plan=503', $with);
        $without = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->pressItem([]), ['PressUrl' => '']));
        $this->assertStringNotContainsString('Write a press letter', $without);
    }

    // -----------------------------------------------------------------------
    // Safety
    // -----------------------------------------------------------------------

    public function testNoPasswordFieldAnywhere(): void
    {
        foreach ([
            $this->itemData('member', $this->readyPost()),
            $this->itemData('manager', $this->item()),
            $this->itemData('member', null),
            $this->itemData('member', $this->pressItem([])),
        ] as $data) {
            $html = $this->impRender('ImpPlan_item.tpl', $data);
            $this->assertStringNotContainsString('type="password"', $html);
        }
    }

    public function testTheConfigIsScriptSafeAndCarriesNoBrandOfItsOwn(): void
    {
        $item = $this->readyPost();
        $item['Caption'] = self::EVIL;
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $item));
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html)['planner'];
        $this->assertStringStartsWith('</script><b>X', $c['item']['Caption']);
        foreach (['item', 'access', 'canDelete', 'channels', 'people', 'campaigns', 'settings', 'eventFacts', 'kitPicker',
            'studioUrl', 'printUrl', 'pressUrl', 'isManager', 'uid'] as $key) {
            $this->assertArrayHasKey($key, $c, $key);
        }
        $this->assertArrayNotHasKey('brand', $c);
        $this->assertSame('item', $c['page']);
    }

    public function testScriptsLoadCoreBeforeTheItemScriptAndBothStylesheets(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $this->assertLessThan(strpos($html, 'imp-plan-item.js'), strpos($html, 'imp-plan-core.js'));
        $this->assertLessThan(strpos($html, 'imp-plan-core.js'), strpos($html, 'imp-api.js'));
        $this->assertStringContainsString('style/imp-plan.css', $html);
        $this->assertStringContainsString('style/imp-plan-item.css', $html);
    }

    // -----------------------------------------------------------------------
    // Second wave (Task 85): per-channel captions, brand words, an image made
    // elsewhere, repeats, private items, history and asks to share
    // -----------------------------------------------------------------------

    /** The HTML of the element with id $id up to the end of the document (enough to search inside). */
    private function from(string $html, string $id): string
    {
        $at = strpos($html, 'id="' . $id . '"');
        $this->assertNotFalse($at, "#{$id} is rendered");
        return substr($html, (int) $at);
    }

    /** The inside of the first element with id $id, to its matching close tag (for div / section / details). */
    private function inside(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('#<([a-z]+)[^>]*\bid="' . preg_quote($id, '#') . '"[^>]*>#', $html, $m, PREG_OFFSET_CAPTURE), "#{$id} is rendered");
        $tag = $m[1][0];
        $pos = $m[0][1] + strlen($m[0][0]);
        $depth = 1;
        while ($depth > 0 && preg_match('#<(/?)' . $tag . '\b[^>]*>#', $html, $t, PREG_OFFSET_CAPTURE, $pos)) {
            $depth += $t[1][0] === '/' ? -1 : 1;
            $pos = $t[0][1] + strlen($t[0][0]);
        }
        return substr($html, $m[0][1], $pos - $m[0][1]);
    }

    /** An ask to share offered down from the kingdom, as a park member opens it. */
    private function suggestionData(array $over = []): array
    {
        $ask = $this->item($over + ['ItemId' => 520, 'Token' => 'k7', 'ScopeName' => 'Kingdom of the Wetlands', 'KingdomId' => 7, 'ParkId' => 0,
            'Notes' => '', 'AskShare' => true, 'AskShareNote' => 'Please share this before Spring War.', 'Assets' => [$this->asset(61)]]);
        return $this->itemData('member', $ask, ['ItemAccess' => 'suggestion', 'CanDelete' => false, 'StudioUrl' => '', 'PrintUrl' => '', 'PressUrl' => '']);
    }

    public function testAttachElsewhereShowsBothTicksAndTheRule(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $this->assertStringContainsString('Upload an image we already have', $html);
        $form = $this->inside($html, 'imp-plan-elsewhere');
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-elsewhere'));
        foreach (['No one in this image is under 18', 'Everyone recognizable agreed to be shown', 'Photos may never show anyone under 18.'] as $s) {
            $this->assertStringContainsString($s, $form);
        }
        $this->assertMatchesRegularExpression('#<input[^>]*type="file"[^>]*accept="image/jpeg,image/png,image/webp"#', $form);
        $this->assertSame(2, preg_match_all('#<input[^>]*type="checkbox"[^>]*data-attest=#', $form));
        $this->assertStringNotContainsString(' checked', $form, 'both ticks start unticked');
        $this->assertStringContainsString('<option value="ig_portrait" selected', $form, 'the size of the first channel is offered first');
    }

    public function testAttachElsewhereIsNotOfferedOnANewLockedOrReadItem(): void
    {
        $new = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', null));
        $this->assertStringNotContainsString('id="imp-plan-elsewhere"', $new);
        $locked = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Status' => 'posted', 'Locked' => true])));
        $this->assertStringNotContainsString('id="imp-plan-elsewhere"', $locked);
        $read = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(), ['ItemAccess' => 'read']));
        $this->assertStringNotContainsString('id="imp-plan-elsewhere"', $read);
    }

    public function testSuggestionAccessOffersAdoptAndDismissOnly(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->suggestionData());
        $card = $this->from($html, 'imp-plan-item');
        $this->assertStringContainsString('data-act="adopt"', $card);
        $this->assertStringContainsString('Add to our plan', $card);
        $this->assertStringContainsString('data-act="dismiss"', $card);
        $this->assertStringContainsString('Dismiss', $card);
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-confirm-dismiss'));
        $this->assertStringContainsString('Kingdom of the Wetlands asks you to share this', $card);
        $this->assertStringContainsString('Please share this before Spring War.', $card);
        foreach (['data-act="save"', 'id="imp-plan-status-control"', 'id="imp-plan-postnow"', 'id="imp-plan-kit"', 'data-act="delete"',
            '<textarea', 'id="imp-plan-history"', 'id="imp-plan-repeat"', 'id="imp-plan-elsewhere"', '>Replace<'] as $absent) {
            $this->assertStringNotContainsString($absent, $card, $absent);
        }
        $this->assertSame('suggestion', $this->impConfig($html)['planner']['access']);

        $read = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Token' => 'k7', 'KingdomId' => 7, 'ParkId' => 0]), ['ItemAccess' => 'read']));
        $this->assertStringNotContainsString('data-act="adopt"', $read);
        $this->assertStringNotContainsString('data-act="dismiss"', $read);
    }

    public function testEachChosenChannelCanHaveItsOwnCaptionWithItsOwnCounter(): void
    {
        $item = $this->item(['Channels' => [
            $this->itemChannel(7, 'Park Instagram', 'instagram', 'pending', ['CaptionOverride' => 'Link in bio!']),
        ]]);
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $item));
        $this->assertStringContainsString('Use a different caption in one place', $html);
        $this->assertMatchesRegularExpression('#<textarea[^>]*data-override="7"[^>]*>Link in bio!</textarea>#', $html);
        $this->assertStringContainsString('data-override-counter="7"', $html);
        $this->assertStringContainsString('data-override-counter="8"', $html);
        // A chosen channel's block shows (open, since it has its own words); an unchosen one waits hidden.
        $this->assertStringNotContainsString(' hidden', $this->openTag($html, 'impl-ov-7'));
        $this->assertStringNotContainsString(' hidden', $this->openTag($html, 'impl-ov-body-7'));
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'impl-ov-8'));
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'impl-ov-body-8'));
        $this->assertStringContainsString('Use the main caption', $html);
    }

    public function testBrandWordsHaveTheirHostsAndTheConfigStillCarriesNoBrand(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-voice'));
        $this->assertStringContainsString('Writing tips from our brand', $this->inside($html, 'imp-plan-voice'));
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-tagoffer'));
        $this->assertArrayNotHasKey('brand', $this->impConfig($html)['planner']);
        $this->assertLessThan(strpos($html, 'imp-plan-item.js'), strpos($html, 'imp-plan-core.js'));
    }

    public function testRepeatIsOfferedOnASavedItemWithDefaultsFromItsDate(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $box = $this->inside($html, 'imp-plan-repeat');
        $this->assertStringContainsString('Repeat this item…', $box);
        $this->assertStringContainsString(' hidden', $this->openTag($html, 'imp-plan-repeat-form'));
        // 2026-12-12 is the 2nd Saturday of its month.
        $this->assertMatchesRegularExpression('#<select[^>]*id="imp-plan-repeat-weekday".*?<option value="6" selected>Saturday</option>#s', $box);
        $this->assertMatchesRegularExpression('#<select[^>]*id="imp-plan-repeat-week".*?<option value="2" selected>2nd</option>#s', $box);
        foreach (['value="weekly"', 'value="every_n_weeks"', 'value="monthly_weekday"'] as $rule) {
            $this->assertStringContainsString($rule, $box);
        }
        $this->assertStringNotContainsString('value="monthly_day"', $box, 'monthly_day is for park days only');
        $this->assertStringContainsString('Start repeating', $box);

        $new = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', null));
        $this->assertStringNotContainsString('id="imp-plan-repeat-form"', $new);

        $series = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['SeriesId' => 14])));
        $sbox = $this->inside($series, 'imp-plan-repeat');
        $this->assertStringContainsString('This item repeats', $sbox);
        $this->assertStringContainsString('data-act="repeat-stop"', $sbox);
        $this->assertStringContainsString('data-series="14"', $sbox);
        $this->assertStringNotContainsString('id="imp-plan-repeat-form"', $sbox);
    }

    public function testPrivateIsASwitch(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Private' => true])));
        $this->assertMatchesRegularExpression('#<input[^>]*type="checkbox"[^>]*role="switch"[^>]*data-field="Private"[^>]*\bchecked\b#', $html);
        $this->assertStringContainsString('Private', $html);
    }

    public function testHistoryIsOfferedOnASavedItemThisViewerEdits(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $hist = $this->inside($html, 'imp-plan-history');
        $this->assertStringContainsString('History', $hist);
        $this->assertStringContainsString('id="imp-plan-history-list"', $hist);

        $new = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', null));
        $this->assertStringNotContainsString('id="imp-plan-history"', $new);
        $read = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(), ['ItemAccess' => 'read']));
        $this->assertStringNotContainsString('id="imp-plan-history"', $read);
    }

    public function testSecondWaveFieldsAreScriptSafe(): void
    {
        $item = $this->item(['Channels' => [$this->itemChannel(7, 'Park Instagram', 'instagram', 'pending', ['CaptionOverride' => self::EVIL])]]);
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $item));
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html)['planner'];
        $this->assertStringStartsWith('</script><b>X', $c['item']['Channels'][0]['CaptionOverride']);

        $ask = $this->impRender('ImpPlan_item.tpl', $this->suggestionData(['AskShareNote' => self::EVIL]));
        $this->assertStringNotContainsString('</script><b>X', $ask);
        $this->assertStringStartsWith('</script><b>X', $this->impConfig($ask)['planner']['item']['AskShareNote']);
    }

    // -----------------------------------------------------------------------
    // Card layout (design pass): main + rail, the sticky foot, the caption tools
    // -----------------------------------------------------------------------

    public function testTheTypeBodiesAndNotesAreOneMainColumnBesideTheMetaRail(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $mainAt = strpos($html, 'class="impl-item-main"');
        $metaAt = strpos($html, 'class="impl-item-meta"');
        $this->assertNotFalse($mainAt);
        $this->assertLessThan($metaAt, $mainAt);
        $main = substr($html, $mainAt, $metaAt - $mainAt);
        foreach (['social', 'print', 'press', 'listing', 'in_person', 'newsletter', 'other'] as $type) {
            $this->assertStringContainsString('data-type-body="' . $type . '"', $main, "the {$type} body is in the main column");
        }
        $this->assertStringContainsString('id="imp-plan-notes"', $main, 'notes follow the post, in the main column');
        $meta = substr($html, $metaAt);
        $this->assertLessThan(strpos($meta, 'class="impl-item-foot"'), strpos($meta, 'id="imp-plan-date"'));
        $this->assertStringNotContainsString('id="imp-plan-notes"', substr($meta, 0, strpos($meta, 'class="impl-item-foot"')));
    }

    public function testTheFootIsTheCardsLastChildAndTheDeleteConfirmSitsAboveIt(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $foot = strpos($html, 'class="impl-item-foot"');
        $this->assertGreaterThan(strpos($html, 'id="imp-plan-confirm-delete"'), $foot);
        $this->assertGreaterThan(strpos($html, 'id="imp-plan-history"'), $foot);
        $this->assertSame(1, preg_match('#class="impl-item-foot".*?</article>#s', $html, $m));
        $this->assertStringNotContainsString('id="imp-plan-confirm-delete"', $m[0]);
        $this->assertStringContainsString('data-act="delete"', $m[0], 'Delete stays in the foot, under the confirm it raises');
    }

    public function testTheCounterListLivesInTheCaptionToolsAndHowWeSoundJoinsTheOverridesRow(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $this->assertStringContainsString('id="imp-plan-counters"', $this->classBlock($html, 'impl-item-captools'));
        $this->assertStringContainsString('id="imp-plan-voice"', $this->inside($html, 'imp-plan-overrides'));

        $none = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item(['Channels' => []]), ['Channels' => []]));
        $this->assertStringNotContainsString('id="imp-plan-overrides"', $none);
        $this->assertStringContainsString('id="imp-plan-voice"', $none, 'with no channels the voice strip stands alone');
        $this->assertSame(1, substr_count($none, 'id="imp-plan-voice"'));
    }

    public function testPrivateHasAShortSwitchLineAndItsDetailInAHint(): void
    {
        $html = $this->impRender('ImpPlan_item.tpl', $this->itemData('member', $this->item()));
        $this->assertStringContainsString('<strong>Private</strong>: only this group\'s team can see it', $html);
        $this->assertMatchesRegularExpression('#<p class="imp-hint[^"]*" id="imp-plan-private-hint">[^<]*person who made it[^<]*</p>#', $html);
        $this->assertStringContainsString('aria-describedby="imp-plan-private-hint"', $html);
    }

    /** The markup of the first element whose class attribute contains $class, through its closing tag (same-tag nesting counted). */
    private function classBlock(string $html, string $class): string
    {
        $this->assertSame(1, preg_match('#<(div|ul|section)[^>]*class="[^"]*\b' . preg_quote($class, '#') . '\b[^"]*"#', $html, $m, PREG_OFFSET_CAPTURE), "{$class} is rendered");
        $tag = $m[1][0];
        $start = $m[0][1];
        $depth = 0;
        $pos = $start;
        while (preg_match('#<(/?)' . $tag . '\b#', $html, $t, PREG_OFFSET_CAPTURE, $pos)) {
            $depth += $t[1][0] === '/' ? -1 : 1;
            $pos = $t[0][1] + 1;
            if ($depth === 0) {
                return substr($html, $start, $pos - $start);
            }
        }
        return substr($html, $start);
    }
}
