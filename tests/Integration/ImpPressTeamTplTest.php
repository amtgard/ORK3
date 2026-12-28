<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Press Kit team pages (Task 58): ImpPress_index.tpl (the team view: the
 * go-live checklist, the media contact card, the built-in Brand item, the
 * Add menu and one table per item type) and ImpPress_edit.tpl (the item
 * editor). Rendered from fixture data shaped as Controller_ImpPress::index
 * and ::edit set it; no database.
 *
 * Members are never sent to a page where they can do nothing: an undone
 * manager-only checklist line reads "An officer needs to: {label}" with no
 * link, and members never see a control that publishes at Public.
 */
final class ImpPressTeamTplTest extends TestCase
{
    use ImpTplRender;

    private const SCRIPT_BREAK = "</script><b>X \xC3\x28 flyer";

    // -----------------------------------------------------------------------
    // Fixture data
    // -----------------------------------------------------------------------

    /** The shell data ImpPage::impGate() sets for $role at kingdom 7. */
    private function shellData(string $role): array
    {
        $urls = ['home' => 'Imp/home/k7', 'library' => 'Imp/index/k7', 'press' => 'ImpPress/index/k7', 'brand' => 'ImpBrand/index/k7'];
        $nav = [];
        foreach ($urls as $key => $route) {
            $nav[] = ['key' => $key, 'label' => ucfirst($key), 'icon' => 'fa-house', 'route' => $route, 'current' => $key === 'press', 'count' => 0];
        }
        return [
            'ImpScope' => ['kingdom_id' => 7, 'park_id' => 0, 'token' => 'k7', 'name' => 'Kingdom of the Wetlands', 'enabled' => true],
            'ImpRole' => $role,
            'ImpIsAdmin' => false,
            'ImpIsOfficer' => $role === 'manager',
            'ImpShell' => [
                'Module' => ['key' => 'press', 'label' => 'Press Kit', 'title' => 'Press Kit & Downloads', 'icon' => 'fa-newspaper'],
                'Page' => 'kit', 'PageTitle' => 'Press Kit & Downloads · Marketing', 'Nav' => $nav,
                'Subnav' => [
                    ['key' => 'kit', 'label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index/k7', 'current' => true, 'count' => 0],
                    ['key' => 'downloads', 'label' => 'Downloads', 'icon' => 'fa-download', 'route' => 'ImpPress/downloads/k7', 'current' => false, 'count' => 0],
                ],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'imp', 'HelpTitle' => 'How Marketing works', 'HelpRelease' => true,
                'ShowRule' => true, 'Urls' => $urls,
            ],
            'ImpScopes' => [],
            'ImpPending' => null,
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => [
                'v' => 1,
                'scope' => ['token' => 'k7', 'name' => 'Kingdom of the Wetlands', 'shortName' => 'Wetlands'],
                'updated' => '2026-11-30 14:05:00',
                'palette' => [['hex' => '#2a5d3c', 'name' => 'Marsh green', 'from' => 'k7']],
                'marks' => [],
                'words' => ['about' => [['one' => 'A kingdom of Amtgard.', 'short' => 'We fight with foam in the wetlands.', 'long' => '', 'from' => 'k7']]],
            ],
        ];
    }

    /** One ImpPress::buildItems() row; $over replaces keys. */
    private function itemRow(array $over = []): array
    {
        $id = (int) ($over['ItemId'] ?? 31);
        $type = (string) ($over['Type'] ?? 'document');
        return $over + [
            'ItemId' => $id, 'Type' => $type, 'Title' => 'Park day flyer', 'Summary' => 'Where and when we play.',
            'Audience' => 'players', 'Status' => 'live', 'State' => 'live', 'Block' => '', 'BlockText' => '', 'Blocked' => false,
            'BlockedAt' => '', 'OwnerToken' => 'k7', 'OwnerName' => 'Kingdom of the Wetlands', 'Inherited' => false,
            'HiddenHere' => false, 'CanHideHere' => false, 'PublicRequested' => false, 'RequestedByPersona' => '',
            'PublishAt' => '', 'ShowUntil' => '', 'ReviewBy' => '', 'ReviewDue' => false, 'ReviewedAt' => '',
            'NamesOfficers' => false, 'ShowBelow' => false, 'HasDraft' => false, 'PhotoId' => 0, 'CurrentVersion' => 1,
            'Ext' => 'pdf', 'Bytes' => 204800, 'SourceDesignId' => 0, 'EventDetailId' => 0,
            'UpdatedAt' => '2026-11-28 09:00:00', 'PublishedAt' => '2026-11-28 09:00:00',
            'CanEdit' => true, 'CanManage' => false,
            'Can' => ['Edit' => true, 'Manage' => false, 'Remove' => true, 'ShowBelow' => false, 'Replace' => true, 'DeleteVersion' => false],
            'Downloads' => ['Total' => 12, 'Last30' => 4, 'Public' => 0, 'Signed' => 12],
            'Url' => 'ImpPress/file/' . $id, 'EditUrl' => 'ImpPress/edit/k7&item=' . $id,
        ];
    }

    /** The go-live checklist as ImpPressKit::checklist() returns it; $done lists the done keys. */
    private function checklist(array $done): array
    {
        $line = static fn (string $key, string $label, bool $req, bool $mgr, string $route): array => [
            'Key' => $key, 'Label' => $label, 'Done' => in_array($key, $done, true), 'Required' => $req, 'ManagerOnly' => $mgr, 'Route' => $route,
        ];
        $lines = [
            $line('on', 'Turn on Marketing', true, true, 'Imp/access/k7'),
            $line('contact', 'Confirm the media contact', true, true, 'ImpPress/index/k7'),
            $line('about', 'Write your About text', true, true, 'ImpBrand/index/k7'),
            $line('mark', 'Add a logo or heraldry of your own', true, false, 'ImpBrand/index/k7'),
            $line('handout', 'Add something to hand out', false, false, 'ImpPress/index/k7'),
        ];
        $live = true;
        foreach ($lines as $l) {
            if ($l['Required'] && !$l['Done']) {
                $live = false;
            }
        }
        return ['Lines' => $lines, 'Live' => $live];
    }

    /** The data Controller_ImpPress::index hands the template for $role. */
    private function indexData(string $role, array $over = []): array
    {
        return $over + $this->shellData($role) + [
            'Attestation' => ['graphic' => ImpPress::attestationText('graphic'), 'document' => ImpPress::attestationText('document')],
            'Kit' => [
                'Contact' => ['Name' => 'Wetlands Communications', 'Email' => 'press@wetlands.example', 'Phone' => '', 'Reply' => 'Usually within two days',
                    'Confirmed' => true, 'ConfirmedAt' => '2026-10-01 12:00:00', 'ConfirmedByPersona' => 'Sir Reed', 'Stale' => false, 'StaleReason' => ''],
                'QuotaBytes' => 262144000, 'UsedBytes' => 5242880, 'OfficerChangedAt' => '',
            ],
            'Checklist' => $this->checklist(['on', 'contact', 'mark']),
            'Items' => [
                $this->itemRow(),
                $this->itemRow(['ItemId' => 32, 'Type' => 'release', 'Title' => 'Spring War comes to town', 'Audience' => 'team', 'Status' => 'draft', 'State' => 'draft',
                    'PublicRequested' => true, 'RequestedByPersona' => 'Lady Fen', 'Url' => 'ImpPress/read/32', 'EditUrl' => 'ImpPress/edit/k7&item=32',
                    'Downloads' => ['Total' => 0, 'Last30' => 0, 'Public' => 0, 'Signed' => 0]]),
                $this->itemRow(['ItemId' => 33, 'Type' => 'graphic', 'Title' => 'Banner art', 'Ext' => 'png', 'ReviewBy' => '2026-10-01', 'ReviewDue' => true, 'EditUrl' => 'ImpPress/edit/k7&item=33']),
                $this->itemRow(['ItemId' => 34, 'Type' => 'photo', 'Title' => 'Shield wall', 'Audience' => 'public', 'Block' => 'photo_hidden',
                    'BlockText' => 'Hidden in the library while a report is reviewed', 'Blocked' => true, 'PhotoId' => 12, 'EditUrl' => 'ImpPress/edit/k7&item=34']),
            ],
            'Inherited' => [],
            'ImpPressAttention' => ['Awaiting' => 1, 'ReviewDue' => 1, 'Blocked' => 1, 'ContactStale' => false, 'Total' => 3],
            'PublicUrl' => 'https://ork.example/orkui/index.php?Route=ImpPress/kit/k7',
            'DownloadsUrl' => 'https://ork.example/orkui/index.php?Route=ImpPress/downloads/k7',
            'PressUseVersion' => 'press-1.0',
            'Assets' => ['Logos' => [], 'Usage' => [], 'Accent' => '#2a5d3c', 'AboutShort' => 'We fight with foam in the wetlands.', 'HasOwnMark' => true,
                'Updated' => '2026-11-30 14:05:00', 'BrandPublicRoute' => ''],
            'IsManager' => $role === 'manager',
        ];
    }

    /** A text item as ImpPress::get() returns it: a draft press release at the team audience. */
    private function teamItem(array $over = []): array
    {
        return $over + $this->itemRow([
            'ItemId' => 32, 'Type' => 'release', 'Title' => 'Spring War comes to town', 'Audience' => 'team', 'Status' => 'draft', 'State' => 'draft',
            'Url' => 'ImpPress/read/32', 'EditUrl' => 'ImpPress/edit/k7&item=32', 'HasDraft' => true, 'CurrentVersion' => 0, 'Ext' => '', 'Bytes' => 0,
            'Can' => ['Edit' => true, 'Manage' => false, 'Remove' => true, 'ShowBelow' => false, 'Replace' => false, 'DeleteVersion' => false],
        ]) + [
            'Body' => [],
            'DraftBody' => ['headline' => 'Spring War comes to town', 'subhead' => 'Three days of battle in the park', 'city' => 'Austin',
                'date' => '2026-12-10', 'body' => "It happens in May.\n\nEveryone is welcome.", 'quotes' => [['text' => 'Come fight with us.', 'who' => 'Sir Reed']]],
            'Versions' => [],
        ];
    }

    /** A graphic item with two versions, with the Can a manager or a member gets. */
    private function graphicItem(bool $manager = false): array
    {
        return $this->itemRow(['ItemId' => 33, 'Type' => 'graphic', 'Title' => 'Banner art', 'Ext' => 'png', 'CurrentVersion' => 2, 'EditUrl' => 'ImpPress/edit/k7&item=33',
            'CanManage' => $manager, 'Can' => ['Edit' => true, 'Manage' => $manager, 'Remove' => true, 'ShowBelow' => $manager, 'Replace' => true, 'DeleteVersion' => $manager]]) + [
            'Body' => [], 'DraftBody' => [],
            'Versions' => [
                ['VersionNo' => 1, 'Ext' => 'png', 'Bytes' => 10240, 'Width' => 800, 'Height' => 600, 'Note' => '', 'UploadedAt' => '2026-10-01 10:00:00',
                    'UploadedByPersona' => 'Lady Fen', 'Deleted' => false, 'Current' => false, 'Downloads' => ['Total' => 3, 'Public' => 0, 'Signed' => 3], 'Url' => 'ImpPress/file/33.v1'],
                ['VersionNo' => 2, 'Ext' => 'png', 'Bytes' => 20480, 'Width' => 800, 'Height' => 600, 'Note' => 'New park day time', 'UploadedAt' => '2026-11-01 10:00:00',
                    'UploadedByPersona' => 'Sir Reed', 'Deleted' => false, 'Current' => true, 'Downloads' => ['Total' => 9, 'Public' => 0, 'Signed' => 9], 'Url' => 'ImpPress/file/33.v2'],
            ],
        ];
    }

    /** The data Controller_ImpPress::edit hands the template for $role and $item (null = a new $type). */
    private function editData(string $role, ?array $item, string $type = '', array $over = []): array
    {
        $shell = $this->shellData($role);
        $shell['ImpShell']['Page'] = 'kit';
        return $over + $shell + [
            'Attestation' => ['graphic' => ImpPress::attestationText('graphic'), 'document' => ImpPress::attestationText('document')],
            'Item' => $item,
            'Type' => $item !== null ? (string) $item['Type'] : $type,
            'IsNew' => $item === null,
            'Date' => '',
            'Plan' => 0,
            'IsManager' => $role === 'manager',
            'PressUseVersion' => 'press-1.0',
        ];
    }

    /** The HTML of the element with id $id (a <section> or <div> holding no element of the same tag name). */
    private function block(string $html, string $tag, string $id): string
    {
        $this->assertSame(1, preg_match('#<' . $tag . '[^>]*id="' . preg_quote($id, '#') . '"[^>]*>.*?</' . $tag . '>#s', $html, $m), "#{$id}");
        return $m[0];
    }

    /** The <tr> for item $id. */
    private function rowHtml(string $html, int $id): string
    {
        $this->assertSame(1, preg_match('#<tr[^>]*data-id="' . $id . '"[^>]*>.*?</tr>#s', $html, $m), "row {$id}");
        return $m[0];
    }

    // -----------------------------------------------------------------------
    // The team view
    // -----------------------------------------------------------------------

    public function testTeamViewShowsTheRuleTheChecklistAndTheBrandItem(): void
    {
        $html = $this->impRender('ImpPress_index.tpl', $this->indexData('manager'));
        foreach (['Photos may never show anyone under 18.', 'About your group', 'Download brand sheet', 'Download logos', 'imp-brand-kit.js', 'imp-pdf.js'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
        $this->assertStringNotContainsString('type="file" accept="image/svg', $html);
        $brand = $this->block($html, 'section', 'imppk-brand');
        $this->assertStringContainsString('Updated Nov 30, 2026', $brand);
        $this->assertStringNotContainsString('data-act="delete"', $brand, 'the Brand item cannot be deleted');
        $this->assertStringNotContainsString(' title="', $html, 'tooltips use data-tip');
    }

    public function testMembersNeverSeeALinkToAPageWhereTheyCanDoNothing(): void
    {
        $member = $this->block($this->impRender('ImpPress_index.tpl', $this->indexData('member')), 'section', 'imppk-golive');
        $this->assertStringContainsString('An officer needs to: Write your About text', $member);
        $this->assertStringNotContainsString('ImpBrand/index', $member);
        // A manager gets the link for every undone line.
        $manager = $this->block($this->impRender('ImpPress_index.tpl', $this->indexData('manager')), 'section', 'imppk-golive');
        $this->assertStringContainsString('name="about"', $manager, 'an officer writes the About right here');
        $this->assertStringNotContainsString('An officer needs to:', $manager);
        $this->assertStringNotContainsString('Write your About text', $manager);
    }

    public function testOneSetupFormHoldsWhatIsMissingAndNamesTheResult(): void
    {
        $form = fn (array $done, array $over = []): string => $this->impRender('ImpPress_index.tpl', $this->indexData('manager', $over + ['Checklist' => $this->checklist($done)]));
        $both = $form(['on', 'mark'], ['AboutDraft' => 'Wetlands is <b>a</b> kingdom.']);
        $this->assertStringContainsString('name="email"', $this->block($both, 'form', 'imppk-setup-form'));
        $this->assertStringContainsString('Wetlands is &lt;b&gt;a&lt;/b&gt; kingdom.</textarea>', $both);
        $this->assertStringContainsString('Save and open our press page', $both);
        $this->assertStringNotContainsString('id="imppk-contact"', $both, 'one place to enter the contact');

        $this->assertStringNotContainsString('Save and open', $form(['on']), 'a logo is still missing');
        $this->assertStringContainsString('id="imppk-contact"', $form(['on', 'contact', 'mark']));
        $this->assertStringNotContainsString('imppk-setup-form', $form([]), 'Marketing is off: nothing to save yet');
        $this->assertStringNotContainsString('imppk-setup-form', $form(['on', 'contact', 'about', 'mark']));
        $member = $this->impRender('ImpPress_index.tpl', $this->indexData('member', ['Checklist' => $this->checklist(['on'])]));
        $this->assertStringNotContainsString('imppk-setup-form', $member);
    }

    public function testThePlayersAddressWaitsForAPlayersFile(): void
    {
        $data = $this->indexData('manager');
        $data['Items'] = [$this->itemRow(['Audience' => 'team'])];
        $this->assertStringNotContainsString('imppk-downloads-url', $this->impRender('ImpPress_index.tpl', $data));
        $data['Items'][] = $this->itemRow(['ItemId' => 40, 'Audience' => 'players']);
        $this->assertStringContainsString('>Files for your players</label>', $this->impRender('ImpPress_index.tpl', $data));
    }

    public function testAnOfficersNewReleaseStartsPublicAndTheButtonSaysWhereItGoes(): void
    {
        $new = fn (string $role, string $type, bool $live): string => $this->impRender('ImpPress_edit.tpl', $this->editData($role, null, $type, ['PressLive' => $live,
            'PressContact' => ['Name' => 'Press <Desk>', 'Email' => 'press@example.org', 'Phone' => '', 'Confirmed' => true]]));
        $html = $new('manager', 'release', true);
        $this->assertMatchesRegularExpression('#value="public" checked#', $html);
        $this->assertStringContainsString('Publish to our public press page</span>', $html);
        $this->assertStringContainsString('Press &lt;Desk&gt;, press@example.org', $html);
        $this->assertStringNotContainsString('id="imppk-more" open', $html);
        $this->assertStringContainsString('Publish for anyone with the link</span>', $new('manager', 'factsheet', false));
        $this->assertMatchesRegularExpression('#value="team" checked#', $new('manager', 'statement', true));
        $member = $new('member', 'release', true);
        $this->assertMatchesRegularExpression('#value="team" checked#', $member);
        $this->assertStringContainsString('Share with the Marketing team</span>', $member);
    }

    public function testAMemberSeesTheMemberLinesAndNoOfficerAside(): void
    {
        $data = $this->indexData('member', ['Checklist' => $this->checklist(['on', 'contact', 'about'])]);
        $golive = $this->block($this->impRender('ImpPress_index.tpl', $data), 'section', 'imppk-golive');
        $this->assertStringContainsString('href="' . htmlspecialchars(UIR, ENT_QUOTES) . 'ImpBrand/index/k7#edit-primary_mark"', $golive, 'the mark line is not manager-only');
        $this->assertStringContainsString('Add a logo or heraldry of your own', $golive);
        $this->assertStringNotContainsString('An officer needs to:', $golive);
    }

    public function testALiveKitShowsItsAddressWithCopyLink(): void
    {
        $notLive = $this->block($this->impRender('ImpPress_index.tpl', $this->indexData('manager')), 'section', 'imppk-golive');
        $this->assertStringNotContainsString('Copy link', $notLive);
        $this->assertStringNotContainsString('Your press page is live', $notLive);

        $data = $this->indexData('manager', ['Checklist' => $this->checklist(['on', 'contact', 'about', 'mark'])]);
        $live = $this->block($this->impRender('ImpPress_index.tpl', $data), 'section', 'imppk-golive');
        $this->assertStringContainsString('Your press page is live', $live);
        $this->assertStringContainsString('value="https://ork.example/orkui/index.php?Route=ImpPress/kit/k7"', $live);
        $this->assertStringContainsString('Copy link', $live);
        $this->assertStringContainsString('Add something to hand out', $live, 'an undone recommended line stays under the address');
    }

    public function testTheMediaContactIsEditedByManagersOnly(): void
    {
        $manager = $this->block($this->impRender('ImpPress_index.tpl', $this->indexData('manager')), 'section', 'imppk-contact');
        $this->assertStringContainsString('Wetlands Communications', $manager);
        $this->assertStringContainsString('Confirmed by Sir Reed on Oct 1, 2026', $manager);
        $this->assertStringContainsString('data-act="contact-edit"', $manager);
        $this->assertStringContainsString('id="imppk-contact-form"', $manager);

        $member = $this->block($this->impRender('ImpPress_index.tpl', $this->indexData('member')), 'section', 'imppk-contact');
        $this->assertStringContainsString('Wetlands Communications', $member);
        $this->assertStringNotContainsString('data-act="contact-edit"', $member);
        $this->assertStringNotContainsString('<form', $member);
    }

    public function testAStaleContactOffersStillRightToManagers(): void
    {
        $data = $this->indexData('manager');
        $data['Kit']['Contact']['Stale'] = true;
        $data['Kit']['Contact']['StaleReason'] = 'age';
        $manager = $this->block($this->impRender('ImpPress_index.tpl', $data), 'section', 'imppk-contact');
        $this->assertStringContainsString('Contact not confirmed this reign — still right?', $manager);
        $this->assertStringContainsString('Still right', $manager);

        $data['Kit']['Contact']['StaleReason'] = 'officers';
        $data['ImpIsOfficer'] = false;
        $lead = $this->block($this->impRender('ImpPress_index.tpl', $data), 'section', 'imppk-contact');
        $this->assertStringNotContainsString('data-act="contact-', $lead, 'a Marketing lead reads the contact, an officer sets it');
        $data['ImpRole'] = 'member';
        $data['IsManager'] = false;
        $member = $this->block($this->impRender('ImpPress_index.tpl', $data), 'section', 'imppk-contact');
        $this->assertStringContainsString('Your officers changed. Is this still the right press contact?', $member);
        $this->assertStringNotContainsString('data-act="contact-confirm"', $member);
    }

    public function testItemsAreListedPerTypeWithStateAudienceBlockReviewAndDownloads(): void
    {
        $html = $this->impRender('ImpPress_index.tpl', $this->indexData('manager'));
        foreach (['imppk-sec-release', 'imppk-sec-file', 'imppk-sec-photo'] as $sec) {
            $this->assertStringContainsString('id="' . $sec . '"', $html);
        }
        $this->assertSame(1, preg_match('#<table[^>]*id="imppk-t-file"[^>]*>#', $html, $t));
        $this->assertStringContainsString('imp-dt', $t[0], 'the shared table class stacks rows into cards under 600px');
        foreach (['Title', 'Who sees it', 'Status', 'Check it by', 'Downloads'] as $h) {
            $this->assertMatchesRegularExpression('#<th[^>]*>' . preg_quote($h, '#') . '</th>#', $html, $h);
        }

        $doc = $this->rowHtml($html, 31);
        $this->assertStringContainsString('Players', $doc);
        $this->assertStringContainsString('data-state="live"', $doc);
        $this->assertStringContainsString('>12<', $doc);
        $this->assertStringContainsString('30 days: 4 · Public: 0 · Signed-in: 12', $doc);
        $this->assertStringContainsString('href="' . htmlspecialchars(UIR, ENT_QUOTES) . 'ImpPress/edit/k7&amp;item=31"', $doc);
        $this->assertStringContainsString('data-label="Status"', $doc);

        $this->assertStringContainsString('Time to check it', $this->rowHtml($html, 33));
        $photo = $this->rowHtml($html, 34);
        $this->assertStringContainsString('Hidden in the library while a report is reviewed', $photo);
        $this->assertStringContainsString('data-state="blocked"', $photo);
        $this->assertStringContainsString('Asked to be public by Lady Fen', $this->rowHtml($html, 32));
    }

    public function testOnlyManagersSeeMakePublicAndOnlyOnRequestedItems(): void
    {
        $manager = $this->impRender('ImpPress_index.tpl', $this->indexData('manager'));
        $this->assertStringContainsString('data-act="makepublic"', $this->rowHtml($manager, 32));
        $this->assertStringContainsString('Make public', $this->rowHtml($manager, 32));
        $this->assertStringNotContainsString('data-act="makepublic"', $this->rowHtml($manager, 31));

        $member = $this->impRender('ImpPress_index.tpl', $this->indexData('member'));
        $this->assertStringNotContainsString('data-act="makepublic"', $member);
        $this->assertStringNotContainsString('Make public', $member);
    }

    public function testTheAddMenuOffersEveryTypeButAbout(): void
    {
        $html = $this->impRender('ImpPress_index.tpl', $this->indexData('member'));
        $add = $this->block($html, 'div', 'imppk-add-menu');
        foreach (['Fact sheet', 'Press release', 'Statement', 'Document or graphic', 'Press photo'] as $s) {
            $this->assertStringContainsString($s, $add);
        }
        $u = htmlspecialchars(UIR, ENT_QUOTES);
        $this->assertStringContainsString('href="' . $u . 'ImpPress/edit/k7&amp;new=release"', $add);
        $this->assertStringContainsString('href="' . $u . 'ImpPress/edit/k7&amp;new=statement"', $add);
        $this->assertStringContainsString('href="' . $u . 'ImpPress/edit/k7&amp;new=factsheet"', $add);
        $this->assertStringNotContainsString('new=about', $html);
    }

    public function testGraphicUploadCarriesTheAttestation(): void
    {
        $member = $this->impRender('ImpPress_index.tpl', $this->indexData('member'));
        $upload = $this->block($member, 'form', 'imppk-upload-form');
        $this->assertStringContainsString('This is not a photograph of people.', $upload);
        $this->assertStringContainsString(ImpPress::attestationText('graphic'), $upload, 'the same words as the server');
        $this->assertStringContainsString(ImpPress::attestationText('document'), $upload);
        $this->assertStringNotContainsString('value="public"', $upload, 'a member has no Public choice');
        $this->assertStringContainsString('Ask an officer to make this public', $upload);
        $this->assertStringContainsString('value="public"', $this->block($this->impRender('ImpPress_index.tpl', $this->indexData('manager')), 'form', 'imppk-upload-form'));

        $edit = $this->impRender('ImpPress_edit.tpl', $this->editData('member', $this->graphicItem()));
        $this->assertStringContainsString('This is not a photograph of people.', $this->block($edit, 'form', 'imppk-replace-form'));
        $this->assertStringContainsString('Replace file', $edit);
    }

    public function testThePhotoPickerCarriesThePersonaReminder(): void
    {
        $html = $this->impRender('ImpPress_index.tpl', $this->indexData('member'));
        $photo = $this->block($html, 'form', 'imppk-photo-form');
        $this->assertStringContainsString('Use persona names unless the person has agreed to be named.', $photo);
        $this->assertStringNotContainsString('value="public"', $photo);
    }

    public function testScriptsLoadInOrder(): void
    {
        $html = $this->impRender('ImpPress_index.tpl', $this->indexData('manager'));
        $order = array_map(fn ($f) => strpos($html, $f), ['jquery.dataTables.min.js', 'imp-core.js', 'imp-api.js', 'imp-pdf.js', 'imp-brand-sheet.js', 'imp-brand-kit.js', 'imp-press-core.js', 'imp-press.js']);
        $this->assertNotContains(false, $order, 'every script is loaded');
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        $this->assertSame(1, substr_count($html, 'imp-brand-core.js'), 'the header loads ImpBrandCore once with the brand');
        $this->assertStringContainsString('imp-press.css', $html);

        $noBrand = $this->impRender('ImpPress_index.tpl', $this->indexData('manager', ['ImpBrand' => null]));
        $this->assertSame(1, substr_count($noBrand, 'imp-brand-core.js'), 'without a brand the page loads ImpBrandCore itself');
    }

    public function testTheIndexConfigIsScriptSafeAndShapedAsPlanned(): void
    {
        $data = $this->indexData('member');
        $data['Items'][0]['Title'] = self::SCRIPT_BREAK;
        $html = $this->impRender('ImpPress_index.tpl', $data);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html);
        $this->assertSame(['kit', 'checklist', 'items', 'assets', 'publicUrl', 'downloadsUrl', 'pressUseVersion', 'isManager'], array_keys($c['press']));
        $this->assertStringContainsString('</script><b>X', $c['press']['items'][0]['Title']);
        $this->assertNull($c['plan']);
        $this->assertFalse($c['press']['isManager']);
        $this->assertSame('press-1.0', $c['press']['pressUseVersion']);
        $this->assertSame('k7', $c['scope']);
        $this->assertSame('csrf-token-x', $c['csrf']);
    }

    // -----------------------------------------------------------------------
    // The editor
    // -----------------------------------------------------------------------

    public function testMembersNeverSeeAPublishToPublicControl(): void
    {
        $member = $this->impRender('ImpPress_edit.tpl', $this->editData('member', $this->teamItem()));
        $manager = $this->impRender('ImpPress_edit.tpl', $this->editData('manager', $this->teamItem()));
        $this->assertStringNotContainsString('value="public"', $member);
        $this->assertStringContainsString('value="public"', $manager);
        $this->assertStringContainsString('Ask an officer to make this public', $member);
        $this->assertStringNotContainsString('Ask an officer to make this public', $manager);
    }

    public function testAMemberShareAStatementOnlyWithTheTeam(): void
    {
        $member = $this->impRender('ImpPress_edit.tpl', $this->editData('member', null, 'statement'));
        $this->assertStringContainsString('value="team"', $member);
        $this->assertStringNotContainsString('value="players"', $member);
        $this->assertStringContainsString('value="players"', $this->impRender('ImpPress_edit.tpl', $this->editData('manager', null, 'statement')));
    }

    public function testTheReleaseIsEditedInTheShapeItIsRead(): void
    {
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData('member', $this->teamItem()));
        $doc = $this->block($html, 'form', 'imppk-doc');
        foreach (['data-field="headline"', 'data-field="subhead"', 'data-field="city"', 'data-field="date"', 'data-field="body"', 'data-quote="text"', 'data-quote="who"'] as $f) {
            $this->assertStringContainsString($f, $doc, $f);
        }
        $this->assertStringContainsString('Three days of battle in the park', $doc);
        $this->assertStringContainsString('Come fight with us.', $doc);
        $this->assertStringContainsString('###', $doc);
        $this->assertStringNotContainsString('contenteditable', $html, 'plain text fields only');
        foreach (['Show until', 'Check it by', 'One-line description'] as $s) {
            $this->assertStringContainsString($s, $html);
        }
        $this->assertStringContainsString('flatpickr', $html);
        $this->assertStringContainsString('Photos may never show anyone under 18.', $html);
    }

    public function testConsequentialActionsConfirmInPage(): void
    {
        $live = $this->teamItem(['Status' => 'live', 'State' => 'live', 'Audience' => 'players']);
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData('member', $live));
        foreach (['unpublish', 'archive', 'delete'] as $act) {
            $this->assertStringContainsString('data-act="' . $act . '"', $html, $act);
            $this->assertStringContainsString('id="imppk-confirm-' . $act . '"', $html, $act);
        }
        $this->assertStringContainsString('Links to it will stop working.', $this->block($html, 'div', 'imppk-confirm-delete'));
        $this->assertStringContainsString('imp-press-edit.js', $html);
    }

    public function testAMemberCannotChangeAPublicItem(): void
    {
        $public = $this->teamItem(['Status' => 'live', 'State' => 'live', 'Audience' => 'public', 'CanEdit' => false,
            'Can' => ['Edit' => false, 'Manage' => false, 'ShowBelow' => false, 'Replace' => false, 'DeleteVersion' => false]]);
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData('member', $public));
        $this->assertStringContainsString('Only an officer can change a public item.', $html);
        $this->assertStringNotContainsString('data-act="publish"', $html);
        $this->assertStringNotContainsString('data-act="delete"', $html);
        $this->assertStringNotContainsString('value="public"', $html);
    }

    public function testAFileItemShowsItsVersions(): void
    {
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData('manager', $this->graphicItem(true)));
        $this->assertSame(1, preg_match('#<table[^>]*id="imppk-versions"[^>]*>#', $html, $t));
        $this->assertStringContainsString('imp-dt', $t[0]);
        $this->assertStringContainsString('New park day time', $html);
        $this->assertStringContainsString('href="' . htmlspecialchars(UIR, ENT_QUOTES) . 'ImpPress/file/33.v1"', $html);
        $this->assertStringNotContainsString('data-version="2"', $html, 'the current version cannot be deleted');
        $this->assertStringContainsString('data-version="1"', $html);

        $member = $this->impRender('ImpPress_edit.tpl', $this->editData('member', $this->graphicItem()));
        $this->assertStringNotContainsString('data-act="deleteversion"', $member, 'only managers delete old versions');
    }

    public function testTheEditConfigIsScriptSafeAndShapedAsPlanned(): void
    {
        $item = $this->teamItem();
        $item['DraftBody']['headline'] = self::SCRIPT_BREAK;
        $item['Title'] = self::SCRIPT_BREAK;
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData('member', $item, '', ['Date' => '2026-12-10']));
        $this->assertStringNotContainsString('</script><b>X', $html);
        $c = $this->impConfig($html);
        $this->assertSame(['item', 'type', 'isNew', 'date', 'isManager', 'live', 'publishWords'], array_keys($c['press']));
        $this->assertStringContainsString('</script><b>X', $c['press']['item']['DraftBody']['headline']);
        $this->assertSame(['release', false, '2026-12-10', false], [$c['press']['type'], $c['press']['isNew'], $c['press']['date'], $c['press']['isManager']]);
        $this->assertNull($c['plan']);

        $new = $this->impConfig($this->impRender('ImpPress_edit.tpl', $this->editData('manager', null, 'release', ['Date' => '2026-12-10'])));
        $this->assertSame([null, 'release', true, true], [$new['press']['item'], $new['press']['type'], $new['press']['isNew'], $new['press']['isManager']]);
    }

    public function testANewReleaseStartsOnTheAskedDate(): void
    {
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData('member', null, 'release', ['Date' => '2026-12-10']));
        $this->assertMatchesRegularExpression('#data-field="date"[^>]*value="2026-12-10"#', $html);
        $this->assertStringContainsString('New press release', $html);
    }

    // -----------------------------------------------------------------------
    // Density pass: one band, one kit card, one editor with a rail
    // -----------------------------------------------------------------------

    public function testTheTopBandHoldsPressPageContactAndBrandInOrder(): void
    {
        $html = $this->impRender('ImpPress_index.tpl', $this->indexData('manager'));
        $this->assertSame(1, preg_match('#<div class="imppk-top">.*?</div>\s*<section class="imp-section imppk-materials"#s', $html, $m), 'the band sits right above the materials');
        $band = $m[0];
        $g = strpos($band, 'id="imppk-golive"');
        $c = strpos($band, 'id="imppk-contact"');
        $b = strpos($band, 'id="imppk-brand"');
        $this->assertTrue($g !== false && $c !== false && $b !== false && $g < $c && $c < $b, 'press page, media contact, brand');
        $this->assertSame(0, preg_match('#<section[^>]*imppk-storage#', $band));
        $this->assertSame(0, substr_count($this->block($html, 'section', 'imppk-golive'), '<section') - 1, 'no section nested in the go-live card');
    }

    public function testEverySectionStaysInsideThePageRoot(): void
    {
        foreach (['manager', 'member'] as $role) {
            $html = $this->impRender('ImpPress_index.tpl', $this->indexData($role));
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
            foreach (['imppk-golive', 'imppk-contact', 'imppk-brand', 'imppk-materials', 'imppk-kit', 'imppk-storage'] as $id) {
                $el = $dom->getElementById($id);
                $this->assertNotNull($el, "{$role} #{$id}");
                $in = false;
                for ($n = $el->parentNode; $n instanceof \DOMElement; $n = $n->parentNode) {
                    if ($n->getAttribute('id') === 'imppk-root') {
                        $in = true;
                    }
                }
                $this->assertTrue($in, "{$role}: #{$id} is inside #imppk-root (a stray </div> closes the root and the script finds no tables)");
            }
        }
    }

    public function testTheReignPromptComesBeforeTheBand(): void
    {
        $data = $this->indexData('manager');
        $data['Kit']['OfficerChangedAt'] = '2026-11-01 00:00:00';
        $data['Items'][0]['NamesOfficers'] = true;
        $data['Items'][0]['ReviewDue'] = true;
        $html = $this->impRender('ImpPress_index.tpl', $data);
        $this->assertTrue(strpos($html, 'id="imppk-reign"') < strpos($html, 'class="imppk-top"'));
    }

    public function testTheDownloadsAddressLivesInTheGoLiveCardNotStorage(): void
    {
        $manager = $this->indexData('manager');
        $storage = $this->block($this->impRender('ImpPress_index.tpl', $manager), 'section', 'imppk-storage');
        $this->assertStringNotContainsString('imppk-downloads-url', $storage);
        $this->assertStringContainsString('MB used', $storage);
        $notLive = $this->block($this->impRender('ImpPress_index.tpl', $manager), 'section', 'imppk-golive');
        $this->assertStringContainsString('id="imppk-downloads-url"', $notLive);
        $this->assertStringContainsString('aria-label="Copy the downloads address"', $notLive);
        $this->assertStringNotContainsString('Copy link', $notLive);

        $data = $this->indexData('manager', ['Checklist' => $this->checklist(['on', 'contact', 'about', 'mark'])]);
        $live = $this->block($this->impRender('ImpPress_index.tpl', $data), 'section', 'imppk-golive');
        $this->assertStringContainsString('id="imppk-downloads-url"', $live);
        $this->assertLessThan(strpos($live, 'id="imppk-downloads-url"'), strpos($live, 'id="imppk-public-url"'));
        $this->assertStringContainsString('data-tip="Open the press page"', $live);
        $this->assertStringContainsString('imp-btn-icon', $live);
    }

    public function testTheContactCardKeepsItsEditButtonInsideTheViewAndMergesTheNotes(): void
    {
        $contact = $this->block($this->impRender('ImpPress_index.tpl', $this->indexData('manager')), 'section', 'imppk-contact');
        $this->assertStringContainsString('class="imppk-contact-ways"', $contact);
        $this->assertSame(1, preg_match('#id="imppk-contact-view".*?data-act="contact-edit".*?</div>#s', $contact), 'Edit stays inside #imppk-contact-view');
        $this->assertSame(1, substr_count($contact, 'imppk-contact-note'), 'reply and Confirmed by share one line');
    }

    public function testTheKitIsOneCardWithOneColumnStripAndAnAddActionPerEmptyGroup(): void
    {
        $html = $this->impRender('ImpPress_index.tpl', $this->indexData('manager'));
        $this->assertSame(1, substr_count($html, 'class="imppk-kit-cols"'));
        $this->assertStringContainsString('<div class="imp-card imppk-kit" id="imppk-kit">', $html);
        $this->assertSame(1, preg_match('#<div class="imppk-kit-cols" aria-hidden="true"><span>Title</span><span>Who sees it</span><span>Status</span><span>Check it by</span><span[^>]*>Downloads</span><span></span></div>#', $html));
        $this->assertStringContainsString('Counts are approximate', substr($html, strpos($html, 'imppk-kit-cols'), 700), 'the Downloads tip is on the strip');
        $this->assertStringContainsString('imppk-sec-none', $html, 'an empty group is marked');
        $this->assertStringContainsString('imppk-sec-add', $html);
        $empty = $this->impRender('ImpPress_index.tpl', $this->indexData('manager', ['Items' => []]));
        $this->assertSame(4, substr_count($empty, 'imppk-sec-none'), 'no Statements row until there is one');
        $this->assertStringNotContainsString('imppk-kit-cols', $empty, 'no column names over an empty kit');
        $bare = $this->indexData('manager', ['Items' => []]);
        $bare['Kit']['UsedBytes'] = 0;
        $this->assertStringNotContainsString('imppk-storage', $this->impRender('ImpPress_index.tpl', $bare));
        foreach (['new=factsheet', 'new=release'] as $q) {
            $this->assertMatchesRegularExpression('#class="imp-btn imp-btn-link imppk-sec-add" href="[^"]*' . $q . '"#', $empty, $q);
        }
        $this->assertMatchesRegularExpression('#imppk-sec-add" data-act="open-upload"#', $empty, 'an empty files group opens the upload panel');
        $this->assertMatchesRegularExpression('#imppk-sec-add" data-act="open-photo"#', $empty, 'an empty photo group opens the photo panel');
    }

    public function testAPublishedReleaseHandsOverItsLinkAndADraftOffersItsPreview(): void
    {
        $mail = ['Email' => ['Subject' => 'Spring War', 'Body' => 'It happens in May.']];
        $live = $this->impRender('ImpPress_edit.tpl', $this->editData('manager', $this->teamItem(['Status' => 'live', 'State' => 'live', 'Audience' => 'public']), '', $mail));
        $this->assertMatchesRegularExpression('#data-act="copy-link" data-link="[^"]*ImpPress/read/32"#', $live);
        foreach (['Send it to a reporter', 'Copy the email subject', 'Copy the email text', 'Save without publishing'] as $s) {
            $this->assertStringContainsString($s, $live, $s);
        }
        $draft = $this->impRender('ImpPress_edit.tpl', $this->editData('manager', $this->teamItem(), '', $mail));
        $this->assertStringNotContainsString('data-act="copy-link"', $draft, 'a draft has no link to give out');
        $this->assertStringContainsString('Save draft', $draft);
        $this->assertMatchesRegularExpression('#id="imppk-preview"[^>]*rel="noopener">#', $draft);
        $new = $this->impRender('ImpPress_edit.tpl', $this->editData('manager', null, 'release'));
        $this->assertMatchesRegularExpression('#id="imppk-preview"[^>]* hidden>#', $new, 'shown after the first save');
    }

    public function testTheEditorIsADocumentColumnAndAPublishingRail(): void
    {
        $html = $this->impRender('ImpPress_edit.tpl', $this->editData('manager', $this->teamItem(['Status' => 'live', 'State' => 'live', 'Audience' => 'players'])));
        $this->assertSame(1, preg_match('#<div class="imppk-edit-cols">\s*<div class="imppk-edit-main">(.*?)</div>\s*<aside class="imppk-edit-rail" aria-label="Publishing">(.*?)</aside>#s', $html, $m));
        [, $main, $rail] = $m;
        $this->assertStringContainsString('id="imppk-doc"', $main);
        $this->assertStringContainsString('<div class="imppk-settings imppk-summary">', $main);
        $this->assertStringContainsString('id="imppk-s-summary"', $main);
        foreach (['imppk-settings', 'imppk-publish', 'id="imppk-actionbar"', 'id="imppk-confirm-delete"'] as $s) {
            $this->assertStringContainsString($s, $rail, $s);
        }
        $this->assertStringNotContainsString('id="imppk-s-summary"', $rail, 'the one-line description left the settings grid');
        $this->assertStringContainsString('class="imppk-actionbar-gap"', $rail);
    }
}
