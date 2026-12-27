<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Press Kit's public pages (Task 59; spec §5.6 S-MUST-5, -11, -12,
 * Ruling R26; presskit-design §8.3): the public press page in the order a
 * reporter reads it, the read page with its print stylesheet, Players
 * downloads in its two frames, and the Press Use text. Rendered from fixture
 * data shaped as Controller_ImpPress sets it (ImpPressPublic::kit / item /
 * downloads); no database.
 */
final class ImpPressPublicTplTest extends TestCase
{
    use ImpTplRender;

    private const CSS = 'revised-frontend/style/imp-press-public.css';

    /** Member names the lib never hands a public page; the page must not invent them either. */
    private function fixturePersonas(): array
    {
        return ['Sir Bob the Bold', 'Dame Alys Grey', 'robert.smith@example.com'];
    }

    /** The press-view brand (ImpPressBrand::brandForKit): every mark URL is ImpPress/logo/…. */
    private function pressBrand(): array
    {
        $v = static fn (string $key) => [
            'url' => 'ImpPress/logo/p7.m41.' . $key, 'master' => 'ImpPress/logo/p7.m41.' . $key, 'thumb' => 'ImpPress/logo/p7.m41.' . $key,
            'w' => 800, 'h' => 800, 'transparent' => true, 'ext' => 'png',
        ];
        return [
            'v' => 1,
            'scope' => ['token' => 'p7', 'level' => 'park', 'name' => 'Ambient Forest', 'rank' => 'Barony of',
                'fullName' => 'Barony of Ambient Forest', 'shortName' => 'Ambient Forest'],
            'updated' => '2026-12-01',
            'palette' => [['key' => 'c1', 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'role' => 'primary', 'from' => 'p7']],
            'fonts' => ['title' => ['key' => 'cinzel', 'label' => 'Cinzel', 'from' => 'k3'], 'body' => ['key' => 'open-sans', 'label' => 'Open Sans', 'from' => 'default']],
            'marks' => [['id' => 41, 'kind' => 'logo', 'name' => 'Device', 'primary' => true, 'internal' => false, 'from' => 'p7',
                'versions' => ['full' => $v('full'), 'dark' => null, 'mono' => null]]],
            'words' => ['taglines' => [], 'hashtags' => [['tag' => 'AmbientForest', 'required' => true, 'from' => 'p7']],
                'about' => [['one' => 'Foam fighting every Saturday in Ambient Forest.', 'short' => 'We fight with foam every Saturday.', 'long' => '', 'from' => 'p7']]],
            'voice' => ['words' => [], 'notes' => [], 'rules' => []],
            // Press mode (ImpBrand::built($k, $p, 'press')): every source is a {name, publicOn} row.
            'sources' => [
                'p7' => ['name' => 'Barony of Ambient Forest', 'publicOn' => true],
                'k3' => ['name' => 'Celestial Kingdom', 'publicOn' => true],
                'a' => ['name' => 'Amtgard', 'publicOn' => false],
                'default' => ['name' => 'ORK default', 'publicOn' => true],
            ],
            'lastChange' => null,
        ];
    }

    /** A live public kit for park p7 (kingdom 3), shaped as ImpPressPublic::kit returns it. */
    private function publicKit(array $over = []): array
    {
        return $over + [
            'Scope' => ['kingdom_id' => 3, 'park_id' => 7, 'name' => 'Barony of Ambient Forest', 'token' => 'p7'],
            'HeraldryUrl' => 'ImpPress/logo/p7.m41.full',
            'Accent' => '#5e2d79',
            'OneLiner' => 'Foam fighting every Saturday in Ambient Forest.',
            'Contact' => ['Name' => 'Press Office', 'Email' => 'press@ambient.example', 'Phone' => '+1 (555) 010-2030', 'Reply' => 'We reply within two days.'],
            'News' => [
                ['ItemId' => 91, 'Type' => 'statement', 'Title' => 'On the park closure', 'Summary' => 'Our statement on the closure.', 'Date' => '2026-12-05', 'Url' => 'ImpPress/read/91', 'From' => ''],
                ['ItemId' => 90, 'Type' => 'release', 'Title' => 'Spring War comes to Ambient Forest', 'Summary' => 'Three hundred fighters expected.', 'Date' => '2026-11-20', 'Url' => 'ImpPress/read/90', 'From' => ''],
            ],
            'About' => [
                ['one' => 'Foam fighting every Saturday in Ambient Forest.', 'short' => 'We fight with foam every Saturday.', 'long' => "A long about.\n\nSecond paragraph.", 'from' => 'p7'],
                ['one' => 'The Celestial Kingdom.', 'short' => 'A kingdom of Amtgard.', 'long' => '', 'from' => 'k3'],
            ],
            'Logos' => [['Key' => 'm41', 'Name' => 'Device', 'From' => 'p7', 'Variants' => [
                ['Key' => 'full', 'Label' => 'Full color', 'Ext' => 'png', 'W' => 800, 'H' => 800, 'Url' => 'ImpPress/logo/p7.m41.full'],
            ]]],
            'Usage' => ['Do: keep the device upright.', "Device: keep 10% of the mark's height clear on every side."],
            'Sections' => [
                'factsheet' => [
                    'ItemId' => 80, 'Title' => 'Fact sheet', 'Summary' => 'The facts.', 'Url' => 'ImpPress/read/80',
                    'Paragraphs' => ['Founded in 1998.', 'Meets at Oak Park.'],
                    'Facts' => ['AsOf' => '2026-11-01', 'Lines' => [['key' => 'players', 'text' => 'more than 350 players in the last 12 months']]],
                    'Updated' => '2026-11-02', 'From' => '',
                ],
                'photos' => [[
                    'ItemId' => 70, 'Title' => 'Shield wall', 'Caption' => 'Fighters hold the line at Spring War.',
                    'Credit' => 'Jo Smith', 'CreditRequired' => true, 'CreditLine' => 'Photo: Jo Smith',
                    'Thumb' => 'ImpPress/photo/70.thumb',
                    'Web' => ['Url' => 'ImpPress/photo/70.web', 'W' => 1600, 'H' => 1067],
                    'Hires' => ['Url' => 'ImpPress/photo/70.hires', 'W' => 3000, 'H' => 2000],
                    'From' => '',
                ]],
                'documents' => [['ItemId' => 60, 'Type' => 'document', 'Title' => 'Site permit letter', 'Summary' => 'Template for permits.',
                    'Ext' => 'pdf', 'Bytes' => 831488, 'Updated' => '2026-10-15', 'Url' => 'ImpPress/file/60', 'From' => '']],
                'graphics' => [['ItemId' => 61, 'Type' => 'graphic', 'Title' => 'Event banner', 'Summary' => 'Banner art.',
                    'Ext' => 'png', 'Bytes' => 2516582, 'Updated' => '2026-10-16', 'Url' => 'ImpPress/file/61', 'From' => '']],
            ],
            'BrandItem' => ['Updated' => '2026-12-01'],
            'BrandPublicRoute' => '',
            'Brand' => $this->pressBrand(),
            'Og' => ['title' => 'Barony of Ambient Forest — Press kit', 'description' => 'x', 'image' => '', 'url' => ''],
            'TakedownContact' => 'takedown@amtgard.example',
            'PressUseUrl' => 'ImpPress/pressuse',
        ];
    }

    private function kitHtml(array $over = []): string
    {
        return $this->impRender('ImpPress_kit.tpl', ['Kit' => $this->publicKit($over)]);
    }

    /** One section's HTML, from its id to the next </section>. */
    private function section(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('#<section[^>]*id="' . preg_quote($id, '#') . '".*?</section>#s', $html, $m), $id);
        return $m[0];
    }

    /** A read page payload (ImpPressPublic::item). */
    private function readData(string $type = 'release', array $over = []): array
    {
        $body = $type === 'release'
            ? ['headline' => 'Spring War comes to Ambient Forest', 'subhead' => 'Three hundred fighters expected', 'city' => 'Springfield',
                'date' => '2026-11-20', 'body' => "First paragraph.\n\nSecond paragraph.", 'quotes' => [['text' => 'It will be grand.', 'who' => 'Baron Ash']]]
            : ['body' => "First paragraph.\n\nSecond paragraph."];
        return $over + [
            'Item' => ['ItemId' => 90, 'Type' => $type, 'Title' => 'Spring War comes to Ambient Forest', 'Summary' => 'S',
                'Audience' => 'public', 'Date' => '2026-11-20', 'Url' => 'ImpPress/read/90'],
            'Body' => $body,
            'Paragraphs' => ['First paragraph.', 'Second paragraph.'],
            'Scope' => ['kingdom_id' => 3, 'park_id' => 7, 'name' => 'Barony of Ambient Forest', 'token' => 'p7'],
            'AboutShort' => 'We fight with foam every Saturday.',
            'Contact' => ['Name' => 'Press Office', 'Email' => 'press@ambient.example', 'Phone' => '', 'Reply' => ''],
            'KitUrl' => 'ImpPress/kit/p7',
            'Plain' => "Spring War comes to Ambient Forest\n\nFirst paragraph.",
            'IsTeam' => false,
            'Preview' => false,
        ];
    }

    /** Downloads in the Marketing shell (a viewer with a role at the scope). */
    private function shellData(): array
    {
        $urls = ['home' => 'Imp/home/p7', 'press' => 'ImpPress/index/p7'];
        return [
            'ImpScope' => ['kingdom_id' => 3, 'park_id' => 7, 'token' => 'p7', 'name' => 'Barony of Ambient Forest', 'enabled' => true],
            'ImpRole' => 'member',
            'ImpIsAdmin' => false,
            'ImpShell' => [
                'Module' => ['key' => 'press', 'label' => 'Press Kit', 'title' => 'Press Kit', 'icon' => 'fa-newspaper'],
                'Page' => 'downloads', 'PageTitle' => 'Downloads · Press Kit · Marketing',
                'Nav' => [['key' => 'press', 'label' => 'Press Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index/p7', 'current' => true, 'count' => 0]],
                'Subnav' => [['key' => 'downloads', 'label' => 'Downloads', 'icon' => 'fa-download', 'route' => 'ImpPress/downloads/p7', 'current' => true]],
                'Scopes' => [], 'Pending' => null, 'HelpDoc' => 'press', 'HelpTitle' => 'Press Kit', 'HelpRelease' => false,
                'ShowRule' => false, 'Urls' => $urls,
            ],
            'ImpContext' => null,
            'ImpCsrf' => 'csrf-token-x',
            'ImpBrand' => null,
        ];
    }

    private function downloads(?array $items = null): array
    {
        return [
            'Scope' => ['kingdom_id' => 3, 'park_id' => 7, 'name' => 'Barony of Ambient Forest', 'token' => 'p7'],
            'Items' => $items ?? [
                ['ItemId' => 60, 'Type' => 'document', 'Title' => 'Site permit letter', 'Summary' => 'Template for permits.',
                    'Ext' => 'pdf', 'Bytes' => 831488, 'Updated' => '2026-10-15', 'Url' => 'ImpPress/file/60', 'From' => ''],
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // The public press page
    // -----------------------------------------------------------------------

    public function testPressPageHasNoFormNoLoginChromeAndNoPersonalData(): void
    {
        $html = $this->impRender('ImpPress_kit.tpl', ['Kit' => $this->publicKit()]);
        foreach (['<form', 'imp-suite-nav', 'imp-scope-select', 'imp-api.js', 'X-CSRF-Token'] as $no) {
            $this->assertStringNotContainsString($no, $html);
        }
        foreach ($this->fixturePersonas() as $name) {
            $this->assertStringNotContainsString($name, $html);
        }
        $this->assertSame(1, substr_count($html, 'class="imp-public-rule"'));
        $this->assertStringContainsString('--imp-public-accent:#5e2d79', $html);
        $this->assertStringNotContainsString('noindex', $html, 'a live press page is indexable (Plan Ruling P16)');
        $this->assertDoesNotMatchRegularExpression('/\stitle=/', $html);
    }

    public function testCreditRequiredPhotoPrintsItsCreditBesideTheDownload(): void
    {
        $html = $this->kitHtml();
        // The printed credit, then the two downloads: with the credit on it first, since it must run.
        $this->assertMatchesRegularExpression('#Photo: Jo Smith</p>\s*<button [^>]*impp-btn-primary[^>]*>.*?Download with credit on it.*?</button>\s*<a class="impp-btn" [^>]*ImpPress/photo/70\.hires"[^>]*>.*?Download full size#s', $html);
        $photos = $this->section($html, 'press-photos');
        $this->assertSame(2, preg_match_all('/<(a|button) /', $photos));
    }

    public function testAboutComesFromBrandAndThereIsNoAboutItemSection(): void
    {
        $about = $this->section($this->kitHtml(), 'press-about');
        $this->assertStringContainsString('We fight with foam every Saturday.', $about);
        $this->assertStringContainsString('A kingdom of Amtgard.', $about);
        $this->assertStringContainsString('>About Celestial Kingdom</h3>', $about, 'each About block names its rung');
        $this->assertStringContainsString('>About Barony of Ambient Forest</h3>', $about);
        $this->assertStringNotContainsString('>About</h3>', $about, 'no inherited block is left unattributed');
        $this->assertStringNotContainsString('ImpPress/read', $about);
        $this->assertStringContainsString('Copy text', $about);
        $this->assertStringContainsString('Second paragraph.', $about);
    }

    public function testSectionOrderMatchesHowReportersRead(): void
    {
        $html = $this->kitHtml();
        $pos = array_map(fn ($s) => strpos($html, $s), ['id="press-oneliner"', 'id="press-contact"', 'id="press-news"', 'id="press-about"', 'id="press-facts"', 'id="press-photos"', 'id="press-logos"', 'id="press-documents"']);
        $this->assertNotContains(false, $pos);
        $sorted = $pos;
        sort($sorted);
        $this->assertSame($sorted, $pos);
        $this->assertLessThan(strpos($html, 'id="press-oneliner"'), strpos($html, 'class="imp-public-rule"'), 'the header comes first');
    }

    public function testAStatementSitsInNewsAboveTheFactSheet(): void
    {
        $html = $this->kitHtml();
        $news = $this->section($html, 'press-news');
        $this->assertStringContainsString('ImpPress/read/91', $news);
        $this->assertLessThan(strpos($html, 'id="press-facts"'), strpos($html, 'ImpPress/read/91'));
        $this->assertLessThan(strpos($news, 'ImpPress/read/90'), strpos($news, 'ImpPress/read/91'), 'newest first, as the lib ordered them');
        $this->assertStringContainsString('Statement', $news);
        $this->assertStringContainsString('Press release', $news);
    }

    public function testThePageServesLogosOnlyThroughThePressRoute(): void
    {
        $html = $this->kitHtml();
        $this->assertStringNotContainsString('ImpBrand/file/', $html);
        $this->assertStringContainsString('window.ImpPressBrand', $html);
        $this->assertStringContainsString('imp-brand-kit.js', $html);
        $this->assertStringNotContainsString('Imp_brand_quick', $html);
        foreach (['imp-fonts.js', 'imp-brand-core.js', 'imp-pdf.js', 'imp-brand-sheet.js', 'imp-core.js', 'imp-press-core.js', 'imp-press-public.js'] as $js) {
            $this->assertStringContainsString($js, $html);
        }
        $brand = $this->jsonVar($html, 'ImpPressBrand');
        $url = (string) $brand['marks'][0]['versions']['full']['master'];
        $this->assertStringStartsWith('/', $url, 'mark URLs are root-relative so the browser fetches them from the route');
        $this->assertStringContainsString('Route=ImpPress/logo/p7.m41.full', $url);
        $this->assertNull($this->jsonVar($html, 'ImpPressBrandQr'));
        // ImpBrandCore.aboutStack builds 'About ' + sources[from]: the page hands it names, not {name, publicOn} rows.
        $this->assertSame('Celestial Kingdom', $brand['sources']['k3']);
        $this->assertSame('Barony of Ambient Forest', $brand['sources']['p7']);
        $this->assertSame('ORK default', $brand['sources']['default']);
        $logos = $this->section($html, 'press-logos');
        $this->assertStringContainsString('impp-brand-sheet', $logos);
        $this->assertStringContainsString('impp-brand-logos', $logos);
        $this->assertStringContainsString('Updated December 1, 2026', $logos);
        $this->assertStringContainsString('keep the device upright', $logos);
    }

    public function testBrandItemIsOmittedWithoutABrandAndTheBrandGuideLinkNeedsARoute(): void
    {
        $html = $this->kitHtml(['Brand' => null]);
        $this->assertStringNotContainsString('impp-brand-sheet', $html);
        $this->assertStringNotContainsString('imp-brand-kit.js', $html);
        $this->assertSame(null, $this->jsonVar($html, 'ImpPressBrand'));
        $this->assertStringNotContainsString('Brand guide', $html);

        $html = $this->kitHtml(['BrandPublicRoute' => 'ImpBrand/public/p7']);
        $this->assertMatchesRegularExpression('#<a [^>]*href="[^"]*ImpBrand/public/p7"[^>]*>(?:(?!</a>).)*Brand guide#s', $html);
        $html = $this->kitHtml(['BrandPublicRoute' => 'ImpBrand/public/p7', 'Brand' => null]);
        $this->assertMatchesRegularExpression('#<a [^>]*href="[^"]*ImpBrand/public/p7"[^>]*>(?:(?!</a>).)*Brand guide#s', $html);
        $this->assertSame(1, substr_count($html, 'Brand guide'), 'once, in the Logos section');

        // No logos and no brand: the Logos section is gone, so the footer carries the link.
        $html = $this->kitHtml(['BrandPublicRoute' => 'ImpBrand/public/p7', 'Brand' => null, 'Logos' => [], 'Usage' => []]);
        $this->assertStringNotContainsString('id="press-logos"', $html);
        $this->assertSame(1, preg_match('#<footer class="impp-foot">.*?</footer>#s', $html, $m));
        $this->assertMatchesRegularExpression('#<a [^>]*href="[^"]*ImpBrand/public/p7"[^>]*>(?:(?!</a>).)*Brand guide#s', $m[0]);
        $this->assertSame(1, substr_count($html, 'Brand guide'));
    }

    public function testAnInheritedLogoNamesTheRungItComesFrom(): void
    {
        $kit = $this->publicKit();
        $kit['Logos'][] = ['Key' => 'm9', 'Name' => 'Kingdom arms', 'From' => 'k3', 'Variants' => [
            ['Key' => 'full', 'Label' => 'Full color', 'Ext' => 'png', 'W' => 600, 'H' => 600, 'Url' => 'ImpPress/logo/k3.m9.full'],
        ]];
        $logos = $this->section($this->impRender('ImpPress_kit.tpl', ['Kit' => $kit]), 'press-logos');
        $this->assertStringContainsString('<p class="impp-muted">Celestial Kingdom</p>', $logos);
    }

    public function testRemovalLineWithAndWithoutAContact(): void
    {
        $with = $this->kitHtml();
        $this->assertMatchesRegularExpression('#Ask for a photo to be removed:</strong>\s*<a [^>]*href="mailto:takedown@amtgard\.example"#', $with);
        $this->assertStringContainsString('ImpPress/pressuse', $with);

        $without = $this->kitHtml(['TakedownContact' => '']);
        $this->assertStringContainsString('Ask for a photo to be removed:', $without);
        $this->assertMatchesRegularExpression('#Ask for a photo to be removed:</strong>\s*<a [^>]*href="[^"]*Imp/release\#9-removal"[^>]*>see section 9 of the Amtgard Media Release</a>#', $without);
        $this->assertStringNotContainsString('mailto:takedown', $without);
    }

    public function testCreditedDownloadIsDrawnFromTheFullSizeFile(): void
    {
        $html = $this->kitHtml();
        $this->assertSame(1, preg_match('#<button[^>]*data-impp-credit-src="([^"]*)"[^>]*>(.*?)</button>#s', $html, $m));
        $this->assertStringContainsString('ImpPress/photo/70.hires', $m[1]);
        $this->assertStringNotContainsString('.web', $m[1]);
        $this->assertMatchesRegularExpression('/Download with credit on it · \d+×\d+/u', strip_tags($m[2]));
        $this->assertStringContainsString('3000×2000', strip_tags($m[2]));
    }

    public function testCreditedDownloadOfAHugeMasterStatesTheSixteenMegapixelSize(): void
    {
        $kit = $this->publicKit();
        $kit['Sections']['photos'][0]['Hires'] = ['Url' => 'ImpPress/photo/70.hires', 'W' => 8000, 'H' => 6000];
        $html = $this->impRender('ImpPress_kit.tpl', ['Kit' => $kit]);
        $this->assertSame(1, preg_match('#<button[^>]*data-impp-credit-src="[^"]*"[^>]*data-impp-out-w="(\d+)" data-impp-out-h="(\d+)"[^>]*>(.*?)</button>#s', $html, $m));
        [$w, $h] = [(int) $m[1], (int) $m[2]];
        $this->assertLessThanOrEqual(16777216, $w * $h);
        $this->assertGreaterThan(16000000, $w * $h);
        $this->assertStringContainsString($w . '×' . $h, strip_tags($m[3]));
    }

    public function testCreditNotRequiredPhotoHasNoPrintedCreditLine(): void
    {
        $kit = $this->publicKit();
        $kit['Sections']['photos'][0]['CreditRequired'] = false;
        $html = $this->impRender('ImpPress_kit.tpl', ['Kit' => $kit]);
        $this->assertDoesNotMatchRegularExpression('#class="impp-credit"#', $html);
        $this->assertStringContainsString('Credit not required', $html);
    }

    public function testEmptySectionsAreOmittedEntirely(): void
    {
        $kit = $this->publicKit(['OneLiner' => '', 'Contact' => null, 'News' => [], 'Logos' => [], 'Usage' => [], 'Brand' => null]);
        $kit['About'] = [];
        $kit['Sections'] = ['factsheet' => null, 'photos' => [], 'documents' => [], 'graphics' => []];
        $html = $this->impRender('ImpPress_kit.tpl', ['Kit' => $kit]);
        foreach (['press-oneliner', 'press-contact', 'press-news', 'press-about', 'press-facts', 'press-photos', 'press-logos', 'press-documents'] as $id) {
            $this->assertStringNotContainsString('id="' . $id . '"', $html, $id);
        }
        $this->assertStringContainsString('Ask for a photo to be removed:', $html, 'the footer always prints');
    }

    public function testContactAndDocumentsPrintTheirLinksAndSizes(): void
    {
        $html = $this->kitHtml();
        $contact = $this->section($html, 'press-contact');
        $this->assertStringContainsString('href="mailto:press@ambient.example"', $contact);
        $this->assertStringContainsString('href="tel:+15550102030"', $contact);
        $this->assertStringContainsString('We reply within two days.', $contact);
        $docs = $this->section($html, 'press-documents');
        $this->assertStringContainsString('ImpPress/file/60', $docs);
        $this->assertStringContainsString('PDF · 812 KB · Updated October 15, 2026', $docs);
        $this->assertStringContainsString('PNG · 2.4 MB', $docs);
        $facts = $this->section($html, 'press-facts');
        $this->assertStringContainsString('as of November 1, 2026', $facts);
        $this->assertStringNotContainsString('ImpPress/read/80', $facts, 'the whole fact sheet is on the page already');
        $kit = $this->publicKit();
        $kit['Sections']['factsheet']['Paragraphs'][] = 'A third paragraph.';
        $this->assertStringContainsString('ImpPress/read/80', $this->section($this->impRender('ImpPress_kit.tpl', ['Kit' => $kit]), 'press-facts'));
    }

    public function testVisitBlockEscapesAndIsOmittedWhenEmpty(): void
    {
        $this->assertStringNotContainsString('id="press-visit"', $this->kitHtml());
        $visit = $this->section($this->kitHtml(['Visit' => [
            'Days' => [['When' => 'Every Sunday at 1:00 PM', 'What' => 'Park day', 'Online' => false, 'Place' => '<b>Oak</b> Park', 'MapUrl' => 'https://www.google.com/maps/search/?api=1&query=Oak']],
            'Links' => [['Label' => 'Website', 'Text' => 'example.org', 'Url' => 'https://example.org/'], ['Label' => 'ORK', 'Text' => 'Our page on the ORK', 'Url' => 'https://ork.example/x']],
        ]]), 'press-visit');
        $this->assertStringContainsString('Visit us', $visit);
        $this->assertStringContainsString('&lt;b&gt;Oak&lt;/b&gt; Park', $visit);
        $this->assertStringContainsString('Website: example.org', $visit);
        $this->assertStringContainsString('>Our page on the ORK</a>', $visit);
    }

    public function testWithdrawnPageNamesTheGroupAndNothingElse(): void
    {
        $html = $this->impRender('ImpPress_withdrawn.tpl', ['Gone' => ['Type' => 'release', 'Scope' => ['name' => 'Ambient Forest', 'token' => 'p7'], 'KitUrl' => 'ImpPress/kit/p7']]);
        $this->assertStringContainsString('This release has been withdrawn or has expired.', $html);
        $this->assertStringContainsString('noindex', $html);
        $this->assertStringContainsString('ImpPress/kit/p7', $html);
    }

    public function testScriptSafeConfig(): void
    {
        $bad = "</script><b>X \xC3\x28";
        $kit = $this->publicKit();
        $kit['Brand']['words']['hashtags'][0]['tag'] = $bad;
        $kit['Brand']['scope']['fullName'] = $bad;
        $kit['News'][0]['Title'] = $bad;
        $html = $this->impRender('ImpPress_kit.tpl', ['Kit' => $kit]);
        $this->assertStringNotContainsString('</script><b>X', $html);
        $brand = $this->jsonVar($html, 'ImpPressBrand');
        $this->assertIsArray($brand);
        $this->assertStringContainsString('</script><b>X', (string) $brand['words']['hashtags'][0]['tag']);
    }

    // -----------------------------------------------------------------------
    // The read page
    // -----------------------------------------------------------------------

    public function testReadPageHasAPrintStylesheetAndNoPdfLink(): void
    {
        $html = $this->impRender('ImpPress_read.tpl', ['Read' => $this->readData(), 'no_index' => false]);
        $css = (string) file_get_contents(DIR_TEMPLATE . self::CSS);
        $this->assertStringContainsString('@media print', $css);
        $this->assertStringNotContainsString('ImpPress/pdf', $html);
        $this->assertStringContainsString('imp-press-public.css', $html);
        $this->assertStringContainsString('Copy text', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function testReadPageLaysOutAReleaseAsPlainText(): void
    {
        $read = $this->readData();
        $read['Paragraphs'] = ["First <b>paragraph</b>.\nLine two.", 'Second paragraph.'];
        $html = $this->impRender('ImpPress_read.tpl', ['Read' => $read, 'no_index' => false]);
        $this->assertStringContainsString('SPRINGFIELD — November 20, 2026 —', $html);
        $this->assertStringContainsString('First &lt;b&gt;paragraph&lt;/b&gt;.<br />', $html);
        $this->assertStringNotContainsString('<b>paragraph', $html);
        $this->assertMatchesRegularExpression('#<blockquote[^>]*>.*It will be grand\..*Baron Ash.*</blockquote>#s', $html);
        $this->assertStringContainsString('About Barony of Ambient Forest', $html);
        $this->assertStringContainsString('###', $html);
        $this->assertStringContainsString('ImpPress/kit/p7', $html);
        $this->assertStringNotContainsString('noindex', $html);
    }

    public function testReadPageOfANonPublicItemIsNoindexAndTeamToolsShowOnlyForTheTeam(): void
    {
        $read = $this->readData('statement', ['IsTeam' => true, 'Preview' => true,
            'Email' => ['Subject' => 'On the closure', 'Body' => 'Body text']]);
        $read['Item']['Audience'] = 'team';
        $html = $this->impRender('ImpPress_read.tpl', ['Read' => $read, 'no_index' => true]);
        $this->assertStringContainsString('noindex', $html);
        $this->assertStringContainsString('Draft preview — not published.', $html);
        $this->assertStringContainsString('Copy as email', $html);
        $this->assertStringContainsString('ImpPress/edit/p7&amp;item=90', $html);

        $html = $this->impRender('ImpPress_read.tpl', ['Read' => $this->readData('statement'), 'no_index' => false]);
        $this->assertStringNotContainsString('Copy as email', $html);
        $this->assertStringNotContainsString('ImpPress/edit', $html);
    }

    // -----------------------------------------------------------------------
    // Players downloads
    // -----------------------------------------------------------------------

    public function testDownloadsPageUsesTheShellForATeamViewerAndPublicChromeOtherwise(): void
    {
        $shell = $this->impRender('ImpPress_downloads.tpl', $this->shellData() + ['Downloads' => $this->downloads(), 'no_index' => true]);
        $this->assertStringContainsString('imp-suite-nav', $shell);
        $this->assertStringNotContainsString('imp-public-rule', $shell);
        $this->assertStringContainsString('ImpPress/file/60', $shell);

        $public = $this->impRender('ImpPress_downloads.tpl', ['ImpPublicChrome' => true, 'Downloads' => $this->downloads(), 'no_index' => true]);
        $this->assertStringContainsString('imp-public-rule', $public);
        $this->assertStringNotContainsString('imp-suite-nav', $public);
        $this->assertStringContainsString('noindex', $public);
        $this->assertStringContainsString('ImpPress/file/60', $public);
        $this->assertStringContainsString('id="impp-downloads"', $public);
        $this->assertStringContainsString('jquery.dataTables.min.js', $public);
    }

    public function testDownloadsEmptyState(): void
    {
        $html = $this->impRender('ImpPress_downloads.tpl', ['ImpPublicChrome' => true, 'Downloads' => $this->downloads([]), 'no_index' => true]);
        $this->assertStringContainsString('Nothing to download yet.', $html);
        $this->assertStringNotContainsString('id="impp-downloads"', $html);
        // A player is not told how to publish; the team is, with a link to the Kit.
        $this->assertStringNotContainsString('Publish a document or graphic', $html);

        $team = $this->impRender('ImpPress_downloads.tpl', $this->shellData() + ['Downloads' => $this->downloads([]), 'no_index' => true]);
        $this->assertStringContainsString('Publish a document or graphic to Players or Public and it shows here.', $team);
        $this->assertMatchesRegularExpression('#<a href="[^"]*ImpPress/index/p7">#', $team);
    }

    public function testDownloadsTableHasFileColumnDownloadButtonAndHousePlainSkin(): void
    {
        $html = $this->impRender('ImpPress_downloads.tpl', ['ImpPublicChrome' => true, 'Downloads' => $this->downloads(), 'no_index' => true]);
        $this->assertStringContainsString('class="impp-dl-table" id="impp-downloads"', $html);
        $this->assertStringNotContainsString('impp-dl-table display', $html);
        $this->assertStringContainsString('rp-table-area impp-dl-area', $html);
        $this->assertStringContainsString('impp-dl-head', $html);
        // Title, File (type and size in one, ordered by bytes), Updated, Download; From only when it differs.
        foreach (['>Title</th>', '>File</th>', '>Updated</th>'] as $th) {
            $this->assertStringContainsString($th, $html);
        }
        $this->assertStringNotContainsString('>Type</th>', $html);
        $this->assertStringNotContainsString('>Size</th>', $html);
        $this->assertStringNotContainsString('>From</th>', $html);
        $this->assertStringContainsString('data-label="File" data-order="831488">PDF · 812 KB</td>', $html);
        $this->assertStringContainsString('<th scope="col" class="impp-dl-act"><span class="rp-sr-only">Download</span></th>', $html);
        $this->assertMatchesRegularExpression('#<a class="impp-btn impp-btn-primary" href="[^"]*ImpPress/file/60" download [^>]*><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></a>#', $html);

        $other = $this->downloads();
        $other['Items'][0]['From'] = 'Kingdom of Crystal Groves';
        $html = $this->impRender('ImpPress_downloads.tpl', ['ImpPublicChrome' => true, 'Downloads' => $other, 'no_index' => true]);
        $this->assertStringContainsString('>From</th>', $html);
        $this->assertStringContainsString('<td data-label="From">Kingdom of Crystal Groves</td>', $html);
    }

    public function testDownloadsPageClosesEveryDivItOpensInBothFrames(): void
    {
        foreach ([[$this->shellData(), 'shell'], [['ImpPublicChrome' => true], 'public']] as [$frame, $label]) {
            foreach ([$this->downloads(), $this->downloads([])] as $dl) {
                $html = $this->impRender('ImpPress_downloads.tpl', $frame + ['Downloads' => $dl, 'no_index' => true]);
                // The page closes .rp-root (opened by the frame head) itself, before the scripts.
                $this->assertSame(
                    preg_match_all('#<div\b#i', $html),
                    preg_match_all('#</div>#i', $html),
                    "unbalanced divs in the $label frame"
                );
            }
        }
    }

    // -----------------------------------------------------------------------
    // Press Use text and the release page
    // -----------------------------------------------------------------------

    public function testPressUsePageRendersTheDocAndItsError(): void
    {
        $html = $this->impRender('ImpPress_pressuse.tpl', [
            'PressUseHtml' => '<h1>Amtgard Press Use</h1><h2 id="1-who">1. Who</h2><p>Text.</p>',
            'PressUseToc' => [['id' => '1-who', 'text' => '1. Who', 'level' => 2]],
            'PressUseVersion' => 'press-1.0',
        ]);
        $this->assertStringContainsString('<p>Text.</p>', $html);
        $this->assertStringContainsString('href="#1-who"', $html);
        $this->assertStringContainsString('press-1.0', $html);
        $this->assertStringNotContainsString('<h1>Amtgard Press Use</h1>', $html);
        $this->assertStringContainsString('Imp/release', $html);

        $err = $this->impRender('ImpPress_pressuse.tpl', ['PressUseHtml' => '', 'PressUseToc' => [], 'PressUseVersion' => 'press-1.0',
            'Error' => 'The press use text is missing from this installation.']);
        $this->assertStringContainsString('role="alert"', $err);
    }

    public function testReleasePageLinksThePressUseText(): void
    {
        $this->assertStringContainsString('ImpPress/pressuse', (string) file_get_contents(DIR_TEMPLATE . 'revised-frontend/Imp_release.tpl'));
        $html = $this->impRender('Imp_release.tpl', ['ReleaseHtml' => '<p>x</p>', 'ReleaseToc' => [], 'ReleaseVersion' => 'amr-1.0']);
        $this->assertMatchesRegularExpression('#<a [^>]*href="[^"]*ImpPress/pressuse"#', $html);
    }

    // -----------------------------------------------------------------------

    /** window.{name} = …; decoded (the JSON must parse). */
    private function jsonVar(string $html, string $name)
    {
        $this->assertSame(1, preg_match('#window\.' . preg_quote($name, '#') . ' = (.*?);</script>#s', $html, $m), "window.{$name} is printed once");
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
