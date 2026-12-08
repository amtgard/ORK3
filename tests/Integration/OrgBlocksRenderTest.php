<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The OGRE org_roster / org_chart block partials, rendered for real through
 * Model_OrgStructure -> OrgPublic -> OrgStore against ork_test.
 *
 * The blocks read the GLOBAL org scope (v1 data is global only), so every
 * fixture body here is a global body with a random slug, and every render
 * filters on those slugs through the block's own body_slugs option. Other
 * global org data in the DB therefore never reaches these assertions, and the
 * slug filter is itself under test.
 */
final class OrgBlocksRenderTest extends TestCase
{
    private OrgFixture $fixture;

    private OrgStore $store;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = OrgFixture::create();
        $this->store = new OrgStore();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /* ---------------------------------------------------------------- helpers */

    private function makeBody(string $name): string
    {
        $slug = 'obr-' . bin2hex(random_bytes(5));
        $id = $this->store->_SaveBody([
            'scope_type' => 'global',
            'scope_id' => 0,
            'name' => $name,
            'slug' => $slug,
            'sort' => 0,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->fixture->trackBody($id);
        $this->bodyIds[$slug] = $id;

        return $slug;
    }

    /** @var array<string, int> slug => body_id */
    private array $bodyIds = [];

    private function makeSeat(string $slug, string $title, ?int $parentId = null, array $extra = []): int
    {
        $id = $this->store->_InsertSeat(array_merge([
            'body_id' => $this->bodyIds[$slug],
            'parent_seat_id' => $parentId,
            'title' => $title,
        ], $extra));
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function hold(int $seatId, int $mundaneId, array $extra = []): void
    {
        $id = $this->store->_InsertHolder(array_merge(
            ['seat_id' => $seatId, 'mundane_id' => $mundaneId, 'start_date' => '2020-01-01'],
            $extra
        ));
        $this->assertGreaterThan(0, $id);
    }

    private function player(string $persona, string $given = 'Gwen', string $surname = 'Realname'): int
    {
        $pid = $this->fixture->createPlayer(substr(md5($persona), 0, 8));
        $this->fixture->updatePlayer($pid, ['persona' => $persona, 'given_name' => $given, 'surname' => $surname]);

        return $pid;
    }

    /** Render one block partial exactly as render_blocks.tpl includes it. */
    private function render(string $type, array $fields, bool $preview = false): string
    {
        $GLOBALS['__fd_roster_modal_emitted'] = false;

        return (static function () use ($type, $fields, $preview): string {
            $blockFields = $fields;
            $blockMeta = ['type' => $type, 'fields' => $fields, 'enabled' => 1];
            $fdIsPreview = $preview;
            $SiteNavScopeType = '';
            $SiteNavScopeId = 0;
            require_once DIR_TEMPLATE . 'default/frontdoor/_helpers.tpl';
            ob_start();
            try {
                include DIR_TEMPLATE . 'default/frontdoor/blocks/' . $type . '.tpl';
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }

            return (string) ob_get_clean();
        })();
    }

    private function roster(array $slugs, array $extra = [], bool $preview = false): string
    {
        return $this->render('org_roster', array_merge([
            'kicker' => 'Kick', 'heading' => 'Our Staff', 'subheading' => 'Sub',
            'body_slugs' => $slugs, 'show_vacant' => false, 'show_contact' => true,
        ], $extra), $preview);
    }

    private function chart(array $slugs, array $extra = [], bool $preview = false): string
    {
        return $this->render('org_chart', array_merge([
            'kicker' => 'Kick', 'heading' => 'Org Chart', 'subheading' => 'Sub',
            'body_slugs' => $slugs,
        ], $extra), $preview);
    }

    /* --------------------------------------------------------------- registry */

    public function testRegistryDeclaresBothBlocksAndTheSaveAllowlistAcceptsThem(): void
    {
        $defs = CmsBlockRegistry::BlockDefs();
        foreach (['org_roster', 'org_chart'] as $type) {
            $this->assertArrayHasKey($type, $defs);
            $d = $defs[$type];
            $this->assertTrue($d['dynamic'], $type);
            $this->assertTrue($d['addable'], $type);
            $this->assertSame(['global'], $d['scopes'], $type);
            $this->assertSame('Content', $d['group'], $type);
            foreach (['kicker', 'heading', 'subheading', 'body_slugs'] as $k) {
                $this->assertArrayHasKey($k, $d['starter_fields'], $type . '.' . $k);
            }
            $this->assertSame([], $d['starter_fields']['body_slugs']);
            $this->assertFileExists(DIR_TEMPLATE . 'default/frontdoor/blocks/' . $type . '.tpl');
        }
        $this->assertFalse($defs['org_roster']['starter_fields']['show_vacant']);
        $this->assertTrue($defs['org_roster']['starter_fields']['show_contact']);
        $this->assertFalse($defs['org_chart']['starter_fields']['show_vacant']);
        $this->assertTrue($defs['org_chart']['starter_fields']['show_contact']);

        require_once DIR_UI . 'controller/controller.Cms.php';
        $this->assertContains('org_roster', Controller_Cms::CanonicalBlockTypes());
        $this->assertContains('org_chart', Controller_Cms::CanonicalBlockTypes());

        $editor = (string) file_get_contents(DIR_TEMPLATE . 'default/script/cms-block-editor.js');
        $this->assertStringContainsString('org_roster: [', $editor, 'editor field schema');
        $this->assertStringContainsString('org_chart: [', $editor, 'editor field schema');
        $this->assertStringContainsString("case 'org_roster':", $editor, 'summarize() entry');
        $this->assertStringContainsString("case 'org_chart':", $editor, 'summarize() entry');
    }

    public function testEditorBodyListIsNamesAndSlugsOnly(): void
    {
        $slug = $this->makeBody('Picker Body');
        require_once DIR_MODEL . 'model.OrgStructure.php';
        $found = null;
        foreach ((new Model_OrgStructure())->public_bodies('global', 0) as $b) {
            $this->assertSame(['name', 'slug'], array_keys($b));
            if ($b['slug'] === $slug) {
                $found = $b;
            }
        }
        $this->assertSame(['name' => 'Picker Body', 'slug' => $slug], $found);
    }

    public function testSaveNormalizesOrgFieldsToSlugStringsAndBooleans(): void
    {
        $page = new CmsPage();
        $norm = new ReflectionMethod(CmsPage::class, '_normalizeBlocks');
        $norm->setAccessible(true);

        $many = [];
        for ($i = 0; $i < 80; $i++) {
            $many[] = 'body-' . $i;
        }
        $out = $norm->invoke($page, [
            ['type' => 'org_roster', 'fields' => [
                'heading' => ['not', 'a', 'string'],
                'body_slugs' => array_merge(['  AICOM ', 'Board<script>', ['nested'], 'aicom', ''], $many),
                'show_vacant' => '1', 'show_contact' => '0', 'evil' => 'dropped',
            ]],
            ['type' => 'org_chart', 'fields' => ['body_slugs' => 'aicom', 'show_vacant' => 'yes']],
        ]);

        $r = $out[0]['fields'];
        $this->assertSame('', $r['heading']);
        $this->assertTrue($r['show_vacant']);
        $this->assertFalse($r['show_contact']);
        $this->assertArrayNotHasKey('evil', $r);
        $this->assertContains('aicom', $r['body_slugs']);
        $this->assertContains('boardscript', $r['body_slugs']);
        $this->assertLessThanOrEqual(CmsRenderCache::ORG_BODY_SLUGS_MAX, count($r['body_slugs']));
        foreach ($r['body_slugs'] as $s) {
            $this->assertIsString($s);
            $this->assertMatchesRegularExpression('/^[a-z0-9_-]+$/', $s);
        }
        $this->assertSame(count(array_unique($r['body_slugs'])), count($r['body_slugs']));

        $c = $out[1]['fields'];
        $this->assertSame([], $c['body_slugs'], 'a non-array body_slugs becomes the empty (all bodies) filter');
        $this->assertTrue($c['show_vacant']);
        $this->assertTrue($c['show_contact'], 'org_chart contact defaults on, like the roster');
    }

    /* ------------------------------------------------------------------ empty */

    public function testEmptyForestRendersNothingPubliclyAndAHintInPreview(): void
    {
        $none = ['obr-none-' . bin2hex(random_bytes(5))];
        $this->assertSame('', trim($this->roster($none)));
        $this->assertSame('', trim($this->chart($none)));
        $this->assertSame('', trim($this->roster($none, ['show_vacant' => true])));

        $this->assertStringContainsString('fd-empty', $this->roster($none, [], true));
        $this->assertStringContainsString('fd-empty', $this->chart($none, [], true));
        $this->assertStringNotContainsString('Our Staff', $this->roster($none, [], true), 'no heading over nothing');
    }

    public function testVacantOnlySeatsRenderNothingWithoutShowVacant(): void
    {
        $slug = $this->makeBody('Empty Team');
        $this->makeSeat($slug, 'Lonely Seat');

        $this->assertSame('', trim($this->roster([$slug])));
        $this->assertSame('', trim($this->chart([$slug])));

        $on = $this->roster([$slug], ['show_vacant' => true]);
        $this->assertStringContainsString('Lonely Seat', $on);
        $this->assertStringContainsString('Open seats:', $on);
        $this->assertStringContainsString('fd-orgr-open', $on);
        $this->assertStringNotContainsString('fd-roster-card', $on, 'a vacancy is a line, never a card');

        $chartOn = $this->chart([$slug], ['show_vacant' => true]);
        $this->assertStringContainsString('Lonely Seat', $chartOn);
        $this->assertStringContainsString('is-vacant', $chartOn);
    }

    /* ------------------------------------------------------------- disclosure */

    public function testConsentDecidesWhetherTheRealNameIsInTheMarkup(): void
    {
        $slug = $this->makeBody('Board');
        $seat = $this->makeSeat($slug, 'Board Member');
        $office = $this->makeSeat($slug, 'Chair', null, ['public_office' => 1]);

        $shared = $this->player('Sir Shares', 'Sharon', 'Sharedsurname');
        $unset = $this->player('Lady Unset', 'Ursula', 'Unsetsurname');
        $refused = $this->player('Lord Refuses', 'Rufus', 'Refusedsurname');
        $officeUnset = $this->player('Dame Office', 'Olive', 'Officesurname');
        $this->assertTrue($this->store->_SetConsent($shared, 1, null));
        $this->assertTrue($this->store->_SetConsent($refused, 0, null));
        $this->hold($seat, $shared);
        $this->hold($seat, $unset);
        $this->hold($seat, $refused);
        $this->hold($office, $officeUnset);

        $html = $this->roster([$slug]);
        $this->assertSame(4, substr_count($html, 'class="fd-roster-card'), 'one card per holder');
        $this->assertSame(4, substr_count($html, '<button type="button" class="fd-roster-name fd-roster-open fd-roster-card-modal"'), 'each card opens through one real button');
        $this->assertStringNotContainsString('role="button"', $html, 'no div pretending to be a button');
        $this->assertStringContainsString('Sir Shares', $html);
        $this->assertStringContainsString('Sharon Sharedsurname', $html);
        $this->assertStringContainsString('Lady Unset', $html);
        $this->assertStringNotContainsString('Unsetsurname', $html);
        $this->assertStringContainsString('Lord Refuses', $html);
        $this->assertStringNotContainsString('Refusedsurname', $html);
        $this->assertStringContainsString('Olive Officesurname', $html, 'public_office: unset resolves to shared');
        $this->assertStringContainsString('Board Member', $html, 'seat title is the role line');
        $this->assertStringContainsString('>Board</h3>', $html, 'body name sub-heading');
        $this->assertStringContainsString('data-fd-link="' . htmlspecialchars(UIR . 'Player/profile/' . $shared, ENT_QUOTES) . '"', $html);
        $this->assertSame(1, substr_count($html, 'id="fdRosterModal"'), 'shared modal emitted once');

        $chart = $this->chart([$slug]);
        $this->assertStringContainsString('Sir Shares', $chart);
        $this->assertStringNotContainsString('Unsetsurname', $chart);
        $this->assertStringNotContainsString('Refusedsurname', $chart);
        $this->assertStringNotContainsString('>Sharon Sharedsurname<', $chart, 'the node shows the primary name only');
        $this->assertStringContainsString('data-fd-secondary="Sharon Sharedsurname"', $chart, 'the consented real name reaches the contact card, as on the roster');
    }

    public function testShowContactOffEmitsNoContactAnywhere(): void
    {
        $slug = $this->makeBody('Tech');
        $seat = $this->makeSeat($slug, 'Webmaster', null, ['contact_email' => 'webmaster@example.test']);
        $vacant = $this->makeSeat($slug, 'Deputy', null, ['contact_email' => 'deputy@example.test']);
        $agreed = $this->player('Opted In');
        $this->assertTrue($this->store->_SetConsent($agreed, null, 1));
        $this->hold($seat, $agreed, ['contact_mode' => 'personal']);
        $email = $this->fixture->playerEmail($agreed);

        $off = $this->roster([$slug], ['show_contact' => false, 'show_vacant' => true]);
        $this->assertStringContainsString('Opted In', $off);
        $this->assertStringContainsString('Deputy', $off);
        foreach (['@', '&#64;', 'mailto', 'data-fd-contact', 'fd-orgr-contact', $email,
                  OrgDisclosure::EncodeEmail($email), OrgDisclosure::EncodeEmail('webmaster@example.test'),
                  OrgDisclosure::EncodeEmail('deputy@example.test')] as $needle) {
            $this->assertStringNotContainsString($needle, $off, 'show_contact off leaked: ' . $needle);
        }

        $on = $this->roster([$slug], ['show_contact' => true, 'show_vacant' => true]);
        $this->assertStringContainsString(OrgDisclosure::EncodeEmail($email), $on, 'opted-in personal address, encoded');
        $this->assertStringContainsString('data-fd-contact="' . OrgDisclosure::EncodeEmail($email) . '"', $on);
        $this->assertStringContainsString(OrgDisclosure::EncodeEmail('deputy@example.test'), $on, 'vacant seat role address');
        $this->assertStringContainsString('mailto:', $on);
        $this->assertStringNotContainsString($email, $on, 'never the literal address');
        $this->assertStringNotContainsString('&amp;#', $on, 'encoded contact is not re-escaped');

        $chartOff = $this->chart([$slug], ['show_vacant' => true, 'show_contact' => false]);
        $this->assertStringContainsString('Opted In', $chartOff);
        foreach (['@', '&#64;', 'mailto', 'data-fd-contact', 'fd-orgc-contact', $email,
                  OrgDisclosure::EncodeEmail($email), OrgDisclosure::EncodeEmail('webmaster@example.test'),
                  OrgDisclosure::EncodeEmail('deputy@example.test')] as $needle) {
            $this->assertStringNotContainsString($needle, $chartOff, 'chart show_contact off leaked: ' . $needle);
        }

        $chart = $this->chart([$slug], ['show_vacant' => true, 'show_contact' => true]);
        $this->assertStringContainsString('href="mailto:' . OrgDisclosure::EncodeEmail('webmaster@example.test') . '"', $chart, 'seat role mailbox on the node');
        $this->assertStringContainsString('href="mailto:' . OrgDisclosure::EncodeEmail('deputy@example.test') . '"', $chart, 'vacant seat keeps its mailbox');
        $this->assertStringContainsString('data-fd-contact="' . OrgDisclosure::EncodeEmail($email) . '"', $chart, 'holder contact rides to the dialog');
        $this->assertStringNotContainsString($email, $chart, 'never the literal address');
        $this->assertStringNotContainsString('&amp;#', $chart, 'encoded contact is not re-escaped');
        // The mailto is a sibling of the name button, never inside it.
        preg_match_all('#<button\b.*?</button>#s', $chart . $on, $buttons);
        $this->assertNotEmpty($buttons[0]);
        foreach ($buttons[0] as $b) {
            $this->assertStringNotContainsString('<a ', $b, 'link nested in a button: ' . $b);
        }
    }

    /* ---------------------------------------------------------- vacancies */

    public function testOpenSeatsKeepMailboxedGroupSeatsAndFollowChartOrder(): void
    {
        $slug = $this->makeBody('Staff');
        $ed = $this->makeSeat($slug, 'Director', null, ['sort' => 1]);
        $adA = $this->makeSeat($slug, 'AD Alpha', $ed, ['sort' => 2, 'contact_email' => 'alpha@example.test']);
        $this->makeSeat($slug, 'Zed Area', $adA, ['sort' => 1]);
        $adB = $this->makeSeat($slug, 'AD Beta', $ed, ['sort' => 3]);
        $this->makeSeat($slug, 'Able Area', $adB, ['sort' => 1]);

        $html = $this->roster([$slug], ['show_vacant' => true, 'show_contact' => true]);
        $this->assertStringContainsString('href="mailto:' . OrgDisclosure::EncodeEmail('alpha@example.test') . '"', $html,
            'a vacant seat with seats under it still lists its role mailbox');
        $this->assertStringNotContainsString('Director', $html, 'a vacant group seat without a mailbox stays silent');
        $this->assertStringNotContainsString('AD Beta', $html);
        preg_match('#<p class="fd-orgr-open">(.*?)</p>#s', $html, $m);
        $this->assertNotEmpty($m);
        $line = strip_tags($m[1]);
        $this->assertLessThan(strpos($line, 'Zed Area'), strpos($line, 'AD Alpha'), 'parent before its seats');
        $this->assertLessThan(strpos($line, 'Able Area'), strpos($line, 'Zed Area'), 'chart (tree) order, not sort-then-title');
    }

    public function testSeatWithChildrenIsAGroupNeverACard(): void
    {
        $slug = $this->makeBody('Council');
        $group = $this->makeSeat($slug, 'Circle Of Elders');                 // vacant, heads others
        $filled = $this->makeSeat($slug, 'Elder Seat', $group);
        $this->makeSeat($slug, 'Scribe', $group);                            // vacant leaf
        $this->makeSeat($slug, 'Herald', $group);                            // vacant leaf
        $this->hold($filled, $this->player('Elder Person'));

        $html = $this->roster([$slug], ['show_vacant' => true]);
        $this->assertSame(1, substr_count($html, 'class="fd-roster-card'), 'only the person gets a card');
        $this->assertStringContainsString('Elder Person', $html);
        $this->assertStringNotContainsString('Circle Of Elders', $html, 'a vacant grouping seat is not a person nor an open seat');
        $this->assertSame(1, substr_count($html, 'class="fd-orgr-open"'), 'one open-seats line per group');
        $this->assertMatchesRegularExpression('#Open seats:</span> (Scribe, Herald|Herald, Scribe)</p>#', $html);

        $off = $this->roster([$slug], ['show_vacant' => false]);
        $this->assertStringNotContainsString('Open seats', $off);
        $this->assertStringNotContainsString('Scribe', $off);

        // A FILLED seat with children is still a person.
        $this->hold($group, $this->player('Elder Chair'));
        $this->assertStringContainsString('Elder Chair', $this->roster([$slug], ['show_vacant' => true]));
    }

    public function testChartQuietsVacancies(): void
    {
        $slug = $this->makeBody('Assembly');
        $root = $this->makeSeat($slug, 'Assembly');                          // vacant structural root
        $filled = $this->makeSeat($slug, 'Speaker', $root);
        $this->makeSeat($slug, 'Clerk', $root);
        $this->makeSeat($slug, 'Usher', $root);
        $this->hold($filled, $this->player('Speaker Person'));

        $html = $this->chart([$slug], ['show_vacant' => true]);
        $this->assertStringNotContainsString('fd-orgc-body', $html, 'kicker equal to the title is suppressed');
        $this->assertSame(0, substr_count($html, '>Vacant<'), 'structural root prints no Vacant; leaves collapse');
        $this->assertStringContainsString('is-group', $html);
        $this->assertSame(1, substr_count($html, '>Open seats<'), 'vacant leaves collapse into one node');
        $this->assertStringContainsString('Clerk, Usher', $html);
        $this->assertStringContainsString('Speaker Person', $html);
    }

    public function testChartNodesOpenTheSharedContactCard(): void
    {
        $slug = $this->makeBody('Crown');
        $seat = $this->makeSeat($slug, 'Regent');
        $pid = $this->player('Regent Person', 'Rena', 'Realname');
        $this->assertTrue($this->store->_SetConsent($pid, 1, null));
        $this->hold($seat, $pid, ['bio' => 'Regent bio', 'photo_url' => '/assets/regent.png']);
        $kids = [];
        for ($i = 1; $i <= 8; $i++) {
            $kids[] = $s = $this->makeSeat($slug, 'Ward ' . $i, $seat);
            $this->hold($s, $this->player('Ward Holder ' . $i));
        }

        $html = $this->chart([$slug]);
        $this->assertMatchesRegularExpression('#<button type="button" class="fd-orgc-name fd-orgc-open fd-roster-card-modal" aria-haspopup="dialog"[^>]*data-fd-name="Regent Person"[^>]*>Regent Person</button>#', $html);
        $this->assertStringContainsString('data-fd-role="Regent"', $html);
        $this->assertStringContainsString('data-fd-secondary="Rena Realname"', $html, 'the dialog carries the consented real name');
        $this->assertStringContainsString('data-fd-bio="Regent bio"', $html);
        $this->assertStringContainsString('data-fd-img="/assets/regent.png"', $html);
        $this->assertStringContainsString('data-fd-link="' . htmlspecialchars(UIR . 'Player/profile/' . $pid, ENT_QUOTES) . '"', $html);
        $this->assertStringContainsString('is-single', $html);
        $this->assertSame(1, substr_count($html, 'id="fdRosterModal"'), 'the shared dialog ships with the chart');
        // A long sibling run folds on phones behind a <details>.
        $this->assertSame(5, substr_count($html, 'fd-orgc-item is-folded'));
        $this->assertStringContainsString('<details class="fd-orgc-fold">', $html);
        $this->assertStringContainsString('Show 5 more under Regent', $html);
    }

    public function testPersonalEmailOfANonOptedInHolderNeverAppears(): void
    {
        $slug = $this->makeBody('Mail');
        $seat = $this->makeSeat($slug, 'Scribe', null, ['contact_email' => 'scribe@example.test', 'public_office' => 1]);
        $unset = $this->player('Mail Unset');
        $refused = $this->player('Mail Refused');
        $this->assertTrue($this->store->_SetConsent($refused, 1, 0));
        $this->hold($seat, $unset, ['contact_mode' => 'personal']);
        $this->hold($seat, $refused, ['contact_mode' => 'personal']);

        $html = $this->roster([$slug], ['show_contact' => true, 'show_vacant' => true])
            . $this->chart([$slug], ['show_vacant' => true]);
        foreach ([$unset, $refused] as $pid) {
            $email = $this->fixture->playerEmail($pid);
            $this->assertNotSame('', $email);
            $this->assertStringNotContainsString($email, $html);
            $this->assertStringNotContainsString(OrgDisclosure::EncodeEmail($email), $html);
            $this->assertStringNotContainsString(htmlspecialchars($email, ENT_QUOTES), $html);
        }
        // Falls back to the seat's role address.
        $this->assertStringContainsString(OrgDisclosure::EncodeEmail('scribe@example.test'), $html);
    }

    /* ------------------------------------------------------------------ chart */

    public function testChartRendersBothRootsAsNestedLists(): void
    {
        $a = $this->makeBody('Alpha Council');
        $b = $this->makeBody('Beta Board');
        $rootA = $this->makeSeat($a, 'Alpha Root');
        $rootB = $this->makeSeat($b, 'Beta Root');
        $childA = $this->makeSeat($a, 'Alpha Child', $rootA);
        $grand = $this->makeSeat($b, 'Cross Body Grandchild', $childA);
        $this->hold($rootA, $this->player('Root Holder A'));
        $this->hold($rootB, $this->player('Root Holder B'));
        $this->hold($childA, $this->player('Child Holder'));
        $this->hold($grand, $this->player('Grand Holder'));
        $many = $this->makeSeat($b, 'Volunteer', $rootB);
        for ($i = 1; $i <= 6; $i++) {
            $this->hold($many, $this->player('Volunteer ' . $i));
        }

        $html = $this->chart([$a, $b]);
        $this->assertSame(2, substr_count($html, 'class="fd-orgc-tree"'), 'two roots side by side');
        $this->assertStringContainsString('Alpha Root', $html);
        $this->assertStringContainsString('Beta Root', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html, 'no JS dependency');
        // Nesting: the grandchild sits inside a list nested under Alpha Child.
        $posChild = strpos($html, 'Alpha Child');
        $posGrand = strpos($html, 'Cross Body Grandchild');
        $posBeta = strpos($html, 'Beta Root');
        $this->assertNotFalse($posChild);
        $this->assertTrue($posChild < $posGrand && $posGrand < $posBeta, 'grandchild nested under Alpha before Beta tree');
        $between = substr($html, $posChild, $posGrand - $posChild);
        $this->assertStringContainsString('<ul', $between);
        $this->assertStringContainsString('aria-label=', $html);
        // list-style:none drops list semantics in Safari/VoiceOver: every list says role="list".
        preg_match_all('/<ul\b[^>]*>/', $html, $uls);
        $this->assertNotEmpty($uls[0]);
        foreach ($uls[0] as $ul) {
            $this->assertStringContainsString('role="list"', $ul, $ul);
        }
        // Holder collapse beyond the cap.
        $this->assertStringContainsString('+3 more', $html);
        $this->assertStringNotContainsString('Volunteer 6', $html);
        // Body label where a node's body differs from its parent's.
        $this->assertStringContainsString('Beta Board', $html);

        // Filter to one body: the other root disappears; an orphaned seat becomes a root.
        $only = $this->chart([$b]);
        $this->assertStringNotContainsString('Alpha Root', $only);
        $this->assertStringContainsString('Beta Root', $only);
        $this->assertStringContainsString('Cross Body Grandchild', $only);
    }

    /* ------------------------------------------------------------ body filter */

    public function testBodySlugsFilterIsHonoured(): void
    {
        $a = $this->makeBody('Shown Body');
        $b = $this->makeBody('Hidden Body');
        $this->hold($this->makeSeat($a, 'Shown Seat'), $this->player('Shown Person'));
        $this->hold($this->makeSeat($b, 'Hidden Seat'), $this->player('Hidden Person'));

        $html = $this->roster([$a]);
        $this->assertStringContainsString('Shown Person', $html);
        $this->assertStringContainsString('Shown Body', $html);
        $this->assertStringNotContainsString('Hidden Person', $html);
        $this->assertStringNotContainsString('Hidden Body', $html);

        $both = $this->roster([$a, strtoupper($b)]);
        $this->assertStringContainsString('Hidden Person', $both, 'slugs compare case-insensitively');
    }

    /* --------------------------------------------------------------- escaping */

    public function testHostileStringsAreEscapedEverywhere(): void
    {
        $slug = $this->makeBody('<b>Body</b>');
        $seat = $this->makeSeat($slug, '"><script>alert(1)</script>');
        $pid = $this->player('<script>alert("p")</script>\'x', 'Given', 'Surname');
        $this->hold($seat, $pid, [
            'bio' => '<img src=x onerror=alert(2)> "quoted" & \'single\'',
            'photo_url' => '/assets/p.png?a=1&b="2"',
        ]);

        $html = $this->roster([$slug]) . $this->chart([$slug]);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>Body</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;p&quot;)&lt;/script&gt;&#039;x', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;Body&lt;/b&gt;', $html);
        $this->assertStringContainsString('/assets/p.png?a=1&amp;b=&quot;2&quot;', $html);
        $this->assertStringContainsString('class="fd-roster-photo"', $html, 'photo rendered when present');
    }
}
