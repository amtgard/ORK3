<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpBrand reads: the resolve down the scope ladder (identity nearest-wins,
 * guidance accumulates), the never-empty floor, the primary-mark walk, the
 * public audience, own()/hasOwn()/publicState() and the Press Kit's two
 * actor-free reads.
 *
 * Org tree: kingdom K (IMP on), principality PR under K (IMP on), park X in PR,
 * park Y in K.
 */
final class ImpBrandResolveTest extends TestCase
{
    use ImpBrandFixture;

    private int $K = 0;

    private int $PR = 0;

    private int $X = 0;

    private int $Y = 0;

    /** Member grant at (K,Y). */
    private int $memberY = 0;

    /** Park officer of Y. */
    private int $managerY = 0;

    /** Member grant at (PR,X). */
    private int $memberX = 0;

    /** No role anywhere. */
    private int $nobody = 0;

    /** Heraldry files this test wrote. @var list<string> */
    private array $heraldryFiles = [];

    /** Heraldry directories this test made. @var list<string> */
    private array $heraldryDirs = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('brandK');
        $this->PR = $this->kingdom('brandPR', $this->K);
        $this->X = $this->park($this->PR, 'brandX');
        $this->Y = $this->park($this->K, 'brandY');
        $this->impEnable($this->K);
        $this->impEnable($this->PR);

        $this->memberY = $this->player('brandMY', $this->Y, $this->K);
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $this->managerY = $this->player('brandGY', $this->Y, $this->K);
        $this->officer($this->managerY, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberX = $this->player('brandMX', $this->X, $this->PR);
        $this->grantMember($this->PR, $this->X, $this->memberX);
        $this->nobody = $this->player('brandN', $this->Y, $this->K);
    }

    protected function tearDown(): void
    {
        foreach ($this->heraldryFiles as $f) {
            @unlink($f);
        }
        foreach ($this->heraldryDirs as $d) {
            @rmdir($d);
        }
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function brandAs(int $uid): ImpBrand
    {
        $b = new ImpBrand();
        $b->setActor($uid);
        return $b;
    }

    private function grantMember(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$k, $p, $uid]);
    }

    /** Writes an ORK heraldry file for a park or kingdom; removed in tearDown. */
    private function orkHeraldry(string $type, int $id): void
    {
        $dir = $type === 'park' ? DIR_PARK_HERALDRY : DIR_KINGDOM_HERALDRY;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
            $this->heraldryDirs[] = $dir;
        }
        $path = $dir . sprintf($type === 'park' ? '%05d' : '%04d', $id) . '.png';
        copy($this->tinyPng(false), $path);
        $this->heraldryFiles[] = $path;
    }

    private function resolveY(): array
    {
        $r = $this->brandAs($this->memberY)->resolve($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r['Brand'];
    }

    private static function col(array $rows, string $key): array
    {
        return array_map(static fn (array $r) => $r[$key], $rows);
    }

    // -----------------------------------------------------------------------
    // The floor
    // -----------------------------------------------------------------------

    public function testFloorWhenNothingIsSavedAnywhere(): void
    {
        $b = $this->brandAs($this->memberY)->resolve($this->K, $this->Y)['Brand'];
        $this->assertSame(1, $b['v']);
        $this->assertSame('#14285a', $b['palette'][0]['hex']);
        $this->assertSame('default', $b['palette'][0]['from']);
        $this->assertSame('primary', $b['palette'][0]['role']);
        $this->assertSame('#ffffff', $b['palette'][0]['text']);
        $this->assertSame([20, 40, 90], $b['palette'][0]['rgb']);
        $this->assertSame(['solid', '#14285a', '', 'across', ['#14285a'], 90, 'default'], [
            $b['fill']['mode'], $b['fill']['c1'], $b['fill']['c2'], $b['fill']['dir'], $b['fill']['stops'], $b['fill']['angle'], $b['fill']['from'],
        ]);
        $this->assertSame('open-sans', $b['fonts']['title']['key']);
        $this->assertSame('Open Sans', $b['fonts']['title']['label']);
        $this->assertSame('open-sans', $b['fonts']['body']['key']);
        $this->assertSame('default', $b['fonts']['body']['from']);
        $this->assertNotEmpty($b['marks']);
        $this->assertSame('orkh-a', $b['marks'][0]['id']);
        $this->assertTrue($b['marks'][0]['primary']);
        $this->assertTrue($b['marks'][0]['linked']);
        $this->assertStringContainsString('images/clippy_large.png', $b['marks'][0]['versions']['full']['url']);
        $this->assertStringStartsWith('/', $b['marks'][0]['versions']['full']['url']);
        $this->assertFalse($b['own']['any']);
        $this->assertSame([], $b['words']['taglines']);
        $this->assertSame([], $b['words']['hashtags']);
        $this->assertSame('', $b['words']['website']);
        $this->assertSame('', $b['updated']);
        $this->assertNull($b['lastChange']);
        $this->assertSame(['on' => false, 'listed' => false, 'url' => ''], $b['public']);
        $this->assertSame('p' . $this->Y, $b['scope']['token']);
        $this->assertSame('park', $b['scope']['level']);
        $this->assertArrayHasKey('default', $b['sources']);
        $this->assertArrayHasKey('k' . $this->K, $b['sources']);
        $this->assertArrayHasKey('a', $b['sources']);
        $this->assertMatchesRegularExpression('/^b-[0-9a-f]{16}$/', $b['etag']);
        foreach ($b['marks'] as $m) {
            $this->assertArrayHasKey($m['from'], $b['sources']);
        }
    }

    // -----------------------------------------------------------------------
    // Identity and guidance
    // -----------------------------------------------------------------------

    public function testNearestRungWinsForIdentityAndGuidanceAccumulates(): void
    {
        $k = 'k' . $this->K;
        $y = 'p' . $this->Y;
        $this->brandSet($this->K, 0, [
            'palette_json' => [
                ['key' => 'c1', 'name' => 'Gold', 'hex' => '#c9a227', 'role' => 'primary', 'print' => ''],
                ['key' => 'c2', 'name' => 'Black', 'hex' => '#1b1b1b', 'role' => 'secondary', 'print' => ''],
            ],
            'fill_json' => ['mode' => 'custom', 'c1' => 'c1', 'c2' => 'c2', 'dir' => 'diagonal'],
            'title_font' => 'cinzel',
            'body_font' => 'eb-garamond',
            'font_note' => 'Kingdom note',
            'taglines_json' => ['Kingdom line'],
            'hashtags_json' => [
                ['tag' => 'KingdomTag', 'required' => false, 'below' => true],
                ['tag' => 'forestfriends', 'required' => true, 'below' => true],
                ['tag' => 'StaysHome', 'required' => true, 'below' => false],
            ],
            'required_json' => [['text' => 'Kingdom required', 'below' => true], ['text' => 'Kingdom only', 'below' => false]],
            'rules_json' => [['kind' => 'do', 'text' => 'Kingdom do', 'below' => true, 'internal' => false], ['kind' => 'dont', 'text' => 'Kingdom private', 'below' => false, 'internal' => false]],
            'voice_words_json' => ['regal'],
            'voice_note' => 'Kingdom voice',
            'voice_below' => 1,
            'about_one' => 'K one',
            'about_short' => 'K short',
        ]);
        $this->brandSet($this->K, $this->Y, [
            'palette_json' => [['key' => 'c1', 'name' => 'Purple', 'hex' => '#5e2d79', 'role' => 'primary', 'print' => 'Pantone 268 C']],
            'title_font' => 'rye',
            'font_note' => 'Park note',
            'hashtags_json' => [
                ['tag' => 'AmbientForest', 'required' => false, 'below' => true],
                ['tag' => 'ForestFriends', 'required' => false, 'below' => true],
            ],
            'required_json' => [['text' => 'Park required', 'below' => true]],
            'rules_json' => [['kind' => 'dont', 'text' => 'Park dont', 'below' => true, 'internal' => false]],
            'voice_words_json' => ['friendly'],
            'about_short' => 'Y short',
            'about_long' => "Y long\nsecond line",
        ]);

        $b = $this->resolveY();

        // Palette and fill: the park's palette, and the fill travels with it (park has none: primary solid).
        $this->assertSame(['#5e2d79'], self::col($b['palette'], 'hex'));
        $this->assertSame($y, $b['palette'][0]['from']);
        $this->assertSame('Pantone 268 C', $b['palette'][0]['print']);
        $this->assertSame(['solid', '#5e2d79', ['#5e2d79'], $y], [$b['fill']['mode'], $b['fill']['c1'], $b['fill']['stops'], $b['fill']['from']]);

        // Each font separately; the note follows the title font's rung.
        $this->assertSame(['rye', $y], [$b['fonts']['title']['key'], $b['fonts']['title']['from']]);
        $this->assertSame(['eb-garamond', $k, 'EB Garamond'], [$b['fonts']['body']['key'], $b['fonts']['body']['from'], $b['fonts']['body']['label']]);
        $this->assertSame(['Park note', $y], [$b['fonts']['note'], $b['fonts']['noteFrom']]);

        // Taglines: the first rung with any.
        $this->assertSame([['text' => 'Kingdom line', 'from' => $k]], $b['words']['taglines']);

        // Hashtags: own then ancestors' below; de-duplicated keeping the nearest spelling, required when any copy is; required first.
        $this->assertSame(
            [
                ['tag' => 'ForestFriends', 'required' => true, 'from' => $y],
                ['tag' => 'AmbientForest', 'required' => false, 'from' => $y],
                ['tag' => 'KingdomTag', 'required' => false, 'from' => $k],
            ],
            $b['words']['hashtags']
        );
        $this->assertSame([['text' => 'Park required', 'from' => $y], ['text' => 'Kingdom required', 'from' => $k]], $b['words']['requiredLines']);
        $this->assertSame(['Park dont', 'Kingdom do'], self::col($b['voice']['rules'], 'text'));
        $this->assertSame([['text' => 'friendly', 'from' => $y], ['text' => 'regal', 'from' => $k]], $b['voice']['words']);
        $this->assertSame([['text' => 'Kingdom voice', 'internal' => false, 'from' => $k]], $b['voice']['notes']);

        // About stack: one entry per rung with text, own first.
        $this->assertSame(
            [
                ['one' => '', 'short' => 'Y short', 'long' => "Y long\nsecond line", 'from' => $y],
                ['one' => 'K one', 'short' => 'K short', 'long' => '', 'from' => $k],
            ],
            $b['words']['about']
        );
    }

    public function testFillTravelsWithItsPaletteAtTheKingdom(): void
    {
        $this->brandSet($this->K, 0, [
            'palette_json' => [
                ['key' => 'c1', 'name' => 'Gold', 'hex' => '#c9a227', 'role' => 'primary', 'print' => ''],
                ['key' => 'c2', 'name' => 'Black', 'hex' => '#1b1b1b', 'role' => 'secondary', 'print' => ''],
            ],
            'fill_json' => ['mode' => 'custom', 'c1' => 'c1', 'c2' => 'c2', 'dir' => 'diagonal'],
        ]);
        $b = $this->resolveY();
        $this->assertSame(['#c9a227', '#1b1b1b'], self::col($b['palette'], 'hex'));
        $this->assertSame(
            ['custom', '#c9a227', '#1b1b1b', 'diagonal', ['#c9a227', '#1b1b1b'], 135, 'k' . $this->K],
            [$b['fill']['mode'], $b['fill']['c1'], $b['fill']['c2'], $b['fill']['dir'], $b['fill']['stops'], $b['fill']['angle'], $b['fill']['from']]
        );
        // A park palette takes the fill with it: the kingdom's custom fill does not apply to the park's colours.
        $this->brandSet($this->K, $this->Y, ['palette_json' => [['key' => 'c1', 'name' => 'Purple', 'hex' => '#5e2d79', 'role' => 'primary', 'print' => '']]]);
        $b = $this->resolveY();
        $this->assertSame(['solid', '#5e2d79', '', ['#5e2d79']], [$b['fill']['mode'], $b['fill']['c1'], $b['fill']['c2'], $b['fill']['stops']]);
    }

    public function testOwnOnlyHandlesAlsoTagAndWebsite(): void
    {
        $k = 'k' . $this->K;
        $this->brandSet($this->K, 0, [
            'handles_json' => [['platform' => 'instagram', 'handle' => 'kingdomk', 'url' => 'https://www.instagram.com/kingdomk']],
            'website' => 'https://kingdom.example.org',
        ]);
        $b = $this->resolveY();
        $this->assertSame([], $b['words']['handles']);
        $this->assertSame(
            [
                ['platform' => 'instagram', 'label' => 'Instagram', 'handle' => 'kingdomk', 'url' => 'https://www.instagram.com/kingdomk', 'from' => $k],
                ['platform' => 'website', 'label' => 'Website', 'handle' => '', 'url' => 'https://kingdom.example.org', 'from' => $k],
            ],
            $b['words']['alsoTag']
        );
        // Never the ancestor's website as the park's own.
        $this->assertSame(['', ''], [$b['words']['website'], $b['words']['websiteFrom']]);

        // The park's ORK URL only when valid.
        foreach (['javascript:alert(1)', 'https://x.example.org/"><script>'] as $bad) {
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ? WHERE park_id = ?')->execute([$bad, $this->Y]);
            $b = $this->resolveY();
            $this->assertSame('', $b['words']['website'], $bad);
        }
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET url = ? WHERE park_id = ?')->execute(['https://park.example.org', $this->Y]);
        $b = $this->resolveY();
        $this->assertSame(['https://park.example.org', 'ork'], [$b['words']['website'], $b['words']['websiteFrom']]);

        // A saved website beats the ORK URL; own handles are the park's own.
        $this->brandSet($this->K, $this->Y, [
            'website' => 'https://own.example.org',
            'handles_json' => [['platform' => 'discord', 'handle' => 'Ambient Forest', 'url' => '']],
        ]);
        $b = $this->resolveY();
        $this->assertSame(['https://own.example.org', 'own'], [$b['words']['website'], $b['words']['websiteFrom']]);
        $this->assertSame([['platform' => 'discord', 'label' => 'Discord', 'handle' => 'Ambient Forest', 'url' => '']], $b['words']['handles']);
    }

    public function testAllFourRungs(): void
    {
        $this->brandEnableAmtgard();
        $this->brandSet(0, 0, ['hashtags_json' => [['tag' => 'Amtgard', 'required' => false, 'below' => true]]]);
        $this->brandSet($this->K, 0, ['hashtags_json' => [['tag' => 'KTag', 'required' => false, 'below' => true]], 'body_font' => 'rye']);
        $this->brandSet($this->PR, 0, ['hashtags_json' => [['tag' => 'PRTag', 'required' => false, 'below' => true]], 'title_font' => 'kings']);
        $this->brandSet($this->PR, $this->X, ['hashtags_json' => [['tag' => 'XTag', 'required' => true, 'below' => true]]]);

        $r = $this->brandAs($this->memberX)->resolve($this->PR, $this->X);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $b = $r['Brand'];
        $this->assertSame(['XTag', 'PRTag', 'KTag', 'Amtgard'], self::col($b['words']['hashtags'], 'tag'));
        $this->assertSame(['p' . $this->X, 'k' . $this->PR, 'k' . $this->K, 'a'], self::col($b['words']['hashtags'], 'from'));
        $this->assertSame(['kings', 'k' . $this->PR], [$b['fonts']['title']['key'], $b['fonts']['title']['from']]);
        $this->assertSame(['rye', 'k' . $this->K], [$b['fonts']['body']['key'], $b['fonts']['body']['from']]);
        $this->assertSame(['p' . $this->X, 'k' . $this->PR, 'k' . $this->K, 'a', 'default'], array_keys($b['sources']));
        $this->assertSame('Amtgard', $b['sources']['a']);
    }

    public function testAmtgardPhoenixSettingsRowIsNamedForThePhoenixAndANoOpSaveWritesNothing(): void
    {
        $px = DB_PREFIX;
        $count = fn (string $sql): int => (int) $this->pdo->query($sql)->fetchColumn();
        if ($count("SELECT COUNT(*) FROM {$px}imp_brand_mark WHERE kingdom_id = 0 AND park_id = 0 AND source = 'ork'") > 0) {
            $this->markTestSkipped('ork_test already holds an Amtgard phoenix settings row.');
        }
        $this->brandEnableAmtgard();
        $this->brandSet(0, 0, []);   // the fixture remembers the Amtgard row and puts it back
        $admin = $this->player('brandAdm', $this->Y, $this->K);
        $this->officer($admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $rev = fn (): int => $count("SELECT rev FROM {$px}imp_brand WHERE kingdom_id = 0 AND park_id = 0");
        $logs = fn (): int => $count("SELECT COUNT(*) FROM {$px}imp_brand_log WHERE kingdom_id = 0 AND park_id = 0 AND actor_id = {$admin}");
        $rows = fn (): int => $count("SELECT COUNT(*) FROM {$px}imp_brand_mark WHERE kingdom_id = 0 AND park_id = 0 AND source = 'ork'");
        $revBefore = $rev();

        // The defaults, sent back unchanged: no row, no rev bump, no log line.
        $r = $this->brandAs($admin)->markSave(0, 0, -1, ['Name' => 'Amtgard phoenix', 'ClearSpace' => 'small', 'MinPx' => 64]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([0, $revBefore, 0], [$rows(), $rev(), $logs()]);

        // A real change makes the row, named for the phoenix.
        $r = $this->brandAs($admin)->markSave(0, 0, -1, ['MinPx' => 96]);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->brandAmtgardMarks[] = (int) $r['MarkId'];
        $name = (string) $this->pdo->query("SELECT name FROM {$px}imp_brand_mark WHERE imp_brand_mark_id = " . (int) $r['MarkId'])->fetchColumn();
        $this->assertSame('Amtgard phoenix', $name);
        $this->assertSame([1, $revBefore + 1, 1], [$rows(), $rev(), $logs()]);

        // The same values again: nothing written.
        $this->assertSame(0, $this->brandAs($admin)->markSave(0, 0, -1, ['MinPx' => 96])['Status']);
        $this->assertSame([1, $revBefore + 1, 1], [$rows(), $rev(), $logs()]);
    }

    public function testADisabledAncestorContributesNothingAndADisabledScopeIsDenied(): void
    {
        // Amtgard has a row but IMP is off for Amtgard: it contributes nothing.
        $this->brandSet(0, 0, ['hashtags_json' => [['tag' => 'AmtgardOff', 'required' => true, 'below' => true]], 'title_font' => 'creepster']);
        $this->brandSet($this->K, 0, ['hashtags_json' => [['tag' => 'KTag', 'required' => false, 'below' => true]], 'title_font' => 'cinzel']);
        $this->brandSet($this->PR, $this->X, ['hashtags_json' => [['tag' => 'XTag', 'required' => false, 'below' => true]]]);
        $b = $this->resolveY();
        $this->assertSame(['KTag'], self::col($b['words']['hashtags'], 'tag'));

        // K off: park X in PR (on) no longer inherits from K.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $r = $this->brandAs($this->memberX)->resolve($this->PR, $this->X);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(['XTag'], self::col($r['Brand']['words']['hashtags'], 'tag'));
        $this->assertSame('open-sans', $r['Brand']['fonts']['title']['key']);
        // The ancestor's ORK name still counts.
        $this->assertArrayHasKey('k' . $this->K, $r['Brand']['sources']);

        // Park Y uses K's switch: denied.
        $r = $this->brandAs($this->memberY)->resolve($this->K, $this->Y);
        $this->assertSame(3, $r['Status']);
        $this->assertArrayNotHasKey('Brand', $r);
    }

    public function testMemberWithNoRoleIsDenied(): void
    {
        $r = $this->brandAs($this->nobody)->resolve($this->K, $this->Y);
        $this->assertSame(3, $r['Status']);
        $r = $this->brandAs(0)->resolve($this->K, $this->Y);
        $this->assertSame(3, $r['Status']);
        $r = $this->brandAs($this->memberY)->resolve($this->K, $this->Y, 'other');
        $this->assertSame(1, $r['Status']);
    }

    // -----------------------------------------------------------------------
    // Marks
    // -----------------------------------------------------------------------

    public function testPrimaryMarkWalk(): void
    {
        // Floor: the phoenix.
        $this->assertSame('orkh-a', $this->resolveY()['marks'][0]['id']);

        // An ancestor's designated mark applies to a park with no heraldry of its own.
        $kLogo = $this->brandMark($this->K, 0, ['name' => 'K logo'], [['version' => 'full']]);
        $this->brandSet($this->K, 0, ['primary_kind' => 'mark', 'primary_mark_id' => $kLogo]);
        $b = $this->resolveY();
        $this->assertSame($kLogo, $b['marks'][0]['id']);
        $this->assertSame('k' . $this->K, $b['marks'][0]['from']);

        // The park's first non-internal upload beats the ancestor (no heraldry yet).
        $this->brandMark($this->K, $this->Y, ['name' => 'Y secret', 'internal' => 1, 'sort_order' => 0], [['version' => 'full']]);
        $yUpload = $this->brandMark($this->K, $this->Y, ['name' => 'Y upload', 'sort_order' => 1], [['version' => 'full']]);
        $this->brandMark($this->K, $this->Y, ['name' => 'Y no file', 'sort_order' => 2]);
        $b = $this->resolveY();
        $this->assertSame($yUpload, $b['marks'][0]['id']);
        $this->assertNotContains('Y no file', self::col($b['marks'], 'name'), 'a mark with no full-colour file is left out');

        // The park's own ORK heraldry beats its uploads and the ancestor's designation.
        $this->orkHeraldry('park', $this->Y);
        $b = $this->resolveY();
        $this->assertSame('orkh-p' . $this->Y, $b['marks'][0]['id']);
        $this->assertTrue($b['marks'][0]['linked']);
        $this->assertSame(32, $b['marks'][0]['versions']['full']['w']);
        $this->assertSame(24, $b['marks'][0]['versions']['full']['h']);
        $this->assertFalse($b['marks'][0]['versions']['full']['transparent']);
        $this->assertStringContainsString('?v=', $b['marks'][0]['versions']['full']['url']);
        $this->assertStringStartsWith('/', $b['marks'][0]['versions']['full']['url']);

        // An own designation wins over everything.
        $this->brandSet($this->K, $this->Y, ['primary_kind' => 'mark', 'primary_mark_id' => $yUpload]);
        $b = $this->resolveY();
        $this->assertSame($yUpload, $b['marks'][0]['id']);
        $this->assertSame(1, count(array_filter($b['marks'], static fn ($m) => $m['primary'])));

        // Order after the primary: own heraldry, own uploads by sort order, then ancestors' marks.
        $ids = self::col($b['marks'], 'id');
        $this->assertSame([$yUpload, 'orkh-p' . $this->Y], array_slice($ids, 0, 2));
        $this->assertContains($kLogo, $ids);
        $this->assertGreaterThan(array_search('orkh-p' . $this->Y, $ids, true), array_search($kLogo, $ids, true));
        // Member audience keeps the internal mark, flagged.
        $secret = array_values(array_filter($b['marks'], static fn ($m) => $m['name'] === 'Y secret'));
        $this->assertCount(1, $secret);
        $this->assertTrue($secret[0]['internal']);
    }

    public function testUploadedMarkUrlsAndHeraldrySettings(): void
    {
        $id = $this->brandMark($this->K, $this->Y, ['name' => 'Y logo', 'kind' => 'wordmark', 'clear_space' => 'large', 'min_px' => 96, 'min_in' => 1.5], [
            ['version' => 'full', 'ext' => 'png', 'width' => 800, 'height' => 600, 'transparent' => 1],
            ['version' => 'mono', 'ext' => 'png', 'width' => 800, 'height' => 600, 'transparent' => 1],
        ]);
        $fileId = (int) $this->pdo->query('SELECT imp_brand_mark_file_id FROM ' . DB_PREFIX . "imp_brand_mark_file WHERE imp_brand_mark_id = {$id} AND version = 'full'")->fetchColumn();
        $b = $this->resolveY();
        $m = $b['marks'][0];
        $this->assertSame($id, $m['id']);
        $this->assertSame(['wordmark', 'Y logo', false, 0.33, 96, 1.5], [$m['kind'], $m['name'], $m['linked'], $m['clearSpace'], $m['minPx'], $m['minIn']]);
        $full = $m['versions']['full'];
        $this->assertStringStartsWith('/', $full['url']);
        $this->assertStringEndsWith('ImpBrand/file/' . $fileId . '.display', $full['url']);
        $this->assertStringEndsWith('ImpBrand/file/' . $fileId . '.master', $full['master']);
        $this->assertStringEndsWith('ImpBrand/file/' . $fileId . '.thumb', $full['thumb']);
        $this->assertSame([800, 600, true, 'png'], [$full['w'], $full['h'], $full['transparent'], $full['ext']]);
        $this->assertNull($m['versions']['dark']);
        $this->assertNotNull($m['versions']['mono']);

        // The ORK heraldry's settings row supplies blazon, clear space and a dark version.
        $this->orkHeraldry('park', $this->Y);
        $this->brandMark($this->K, $this->Y, ['source' => 'ork', 'kind' => 'heraldry', 'name' => 'Heraldry (from the ORK)', 'blazon' => 'Purpure, a tree Or', 'clear_space' => 'medium'], [
            ['version' => 'dark', 'width' => 200, 'height' => 200],
        ]);
        $this->brandSet($this->K, $this->Y, ['primary_kind' => 'ork']);
        $b = $this->resolveY();
        $h = $b['marks'][0];
        $this->assertSame('orkh-p' . $this->Y, $h['id']);
        $this->assertSame(['heraldry', 'Purpure, a tree Or', 0.2], [$h['kind'], $h['blazon'], $h['clearSpace']]);
        $this->assertNotNull($h['versions']['dark']);
        $this->assertStringContainsString('ImpBrand/file/', $h['versions']['dark']['url']);
        $this->assertSame($h['versions']['full']['url'], $h['versions']['full']['master']);
        $this->assertCount(1, array_filter($b['marks'], fn ($x) => $x['linked'] && $x['from'] === 'p' . $this->Y), 'the settings row is not a second mark');
    }

    public function testARungWithSixMarksAndTwelveRulesResolvesEveryMarkWithItsVersions(): void
    {
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = $this->brandMark($this->K, $this->Y, ['name' => 'M' . $i, 'sort_order' => $i], [
                ['version' => 'full'], ['version' => 'dark'], ['version' => 'mono'],
            ]);
        }
        $rules = [];
        for ($i = 0; $i < 12; $i++) {
            $rules[] = ['kind' => $i % 2 ? 'dont' : 'do', 'text' => 'Rule ' . $i, 'below' => true, 'internal' => false];
        }
        $this->brandSet($this->K, $this->Y, ['rules_json' => $rules]);
        $b = $this->resolveY();
        $own = array_values(array_filter($b['marks'], static fn ($m) => is_int($m['id'])));
        $this->assertSame($ids, self::col($own, 'id'));
        foreach ($own as $m) {
            $this->assertNotNull($m['versions']['full']);
            $this->assertNotNull($m['versions']['dark']);
            $this->assertNotNull($m['versions']['mono']);
        }
        $this->assertCount(12, $b['voice']['rules']);
    }

    // -----------------------------------------------------------------------
    // own flags, etag, lastChange
    // -----------------------------------------------------------------------

    public function testOwnFlags(): void
    {
        $b = $this->resolveY();
        $this->assertSame(['any' => false, 'palette' => false, 'fonts' => false, 'marks' => false, 'words' => false, 'voice' => false], $b['own']);
        $this->assertFalse((new ImpBrand())->hasOwn($this->K, $this->Y));

        // An ancestor's values are not the park's own.
        $this->brandSet($this->K, 0, ['title_font' => 'cinzel']);
        $this->assertFalse($this->resolveY()['own']['any']);

        $this->brandSet($this->K, $this->Y, ['body_font' => 'rye', 'hashtags_json' => [['tag' => 'Y', 'required' => false, 'below' => true]]]);
        $own = $this->resolveY()['own'];
        $this->assertSame([true, false, true, false, true, false], [$own['any'], $own['palette'], $own['fonts'], $own['marks'], $own['words'], $own['voice']]);
        $this->assertTrue((new ImpBrand())->hasOwn($this->K, $this->Y));

        $this->brandMark($this->K, $this->Y, ['name' => 'Y logo'], [['version' => 'full']]);
        $this->brandSet($this->K, $this->Y, ['voice_note' => 'Warm']);
        $own = $this->resolveY()['own'];
        $this->assertTrue($own['marks']);
        $this->assertTrue($own['voice']);

        // An active uploaded mark alone counts for hasOwn.
        $this->brandMark($this->PR, $this->X, ['name' => 'X logo'], [['version' => 'full']]);
        $this->assertTrue((new ImpBrand())->hasOwn($this->PR, $this->X));
        $this->assertFalse((new ImpBrand())->hasOwn($this->PR, 0));
    }

    public function testEtagIsStableAndChangesAfterAnAncestorSave(): void
    {
        $a = $this->resolveY()['etag'];
        $this->assertSame($a, $this->resolveY()['etag']);
        $this->assertSame($a, $this->brandAs($this->managerY)->resolve($this->K, $this->Y)['Brand']['etag']);

        $this->brandSet($this->K, 0, ['taglines_json' => ['Kingdom line']]);
        $b = $this->resolveY()['etag'];
        $this->assertNotSame($a, $b);

        $this->brandSet($this->K, $this->Y, ['short_name' => 'Ambient']);
        $c = $this->resolveY()['etag'];
        $this->assertNotSame($b, $c);
        $this->assertSame('Ambient', $this->resolveY()['scope']['shortName']);
    }

    public function testLastChangeAndUpdatedForMembers(): void
    {
        $this->brandSet($this->K, $this->Y, ['short_name' => 'Ambient']);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_brand_log (kingdom_id, park_id, actor_id, element, summary, before_json, after_json, created_at) VALUES (?, ?, ?, 'short_name', 'Changed the short name', '\"\"', '\"Ambient\"', '2026-12-01 10:00:00')")
            ->execute([$this->K, $this->Y, $this->managerY]);
        $b = $this->resolveY();
        $this->assertSame(['persona' => 'T11SHARE brandGY', 'at' => '2026-12-01 10:00:00'], $b['lastChange']);
        // updated_at is the DB's NOW(), so compare on the DB's clock.
        $this->assertSame((string) $this->pdo->query('SELECT CURDATE()')->fetchColumn(), $b['updated']);
    }

    // -----------------------------------------------------------------------
    // Public audience
    // -----------------------------------------------------------------------

    public function testPublicAudienceIsDeniedWhileTheSwitchIsOff(): void
    {
        $r = (new ImpBrand())->resolve($this->K, $this->Y, 'public');
        $this->assertSame(['Status' => 3, 'Error' => "This brand page isn't available."], $r);

        $this->brandSet($this->K, $this->Y, ['public_on' => 1]);
        $r = (new ImpBrand())->resolve($this->K, $this->Y, 'public');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);

        // IMP off for the park's kingdom: unavailable again.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $r = (new ImpBrand())->resolve($this->K, $this->Y, 'public');
        $this->assertSame(3, $r['Status']);
        // Unknown scope.
        $this->assertSame(3, (new ImpBrand())->resolve($this->K, 999999999, 'public')['Status']);
    }

    public function testPublicAudienceStripsInternalsAndPrivateAncestorMarks(): void
    {
        $this->brandSet($this->K, 0, ['public_on' => 0]);
        $kLogo = $this->brandMark($this->K, 0, ['name' => 'K logo'], [['version' => 'full']]);
        $this->brandSet($this->K, 0, ['primary_kind' => 'mark', 'primary_mark_id' => $kLogo]);
        $this->brandMark($this->K, $this->Y, ['name' => 'Y secret', 'internal' => 1], [['version' => 'full']]);
        $this->brandSet($this->K, $this->Y, [
            'public_on' => 1,
            'voice_note' => 'Secret voice',
            'voice_internal' => 1,
            'rules_json' => [['kind' => 'do', 'text' => 'Secret rule', 'below' => true, 'internal' => true], ['kind' => 'do', 'text' => 'Open rule', 'below' => true, 'internal' => false]],
        ]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_brand_log (kingdom_id, park_id, actor_id, element, summary, before_json, after_json, created_at) VALUES (?, ?, ?, 'rules', 'x', '[]', '[]', NOW())")
            ->execute([$this->K, $this->Y, $this->managerY]);

        $b = (new ImpBrand())->resolve($this->K, $this->Y, 'public')['Brand'];
        $json = json_encode($b);
        foreach (['Y secret', 'Secret voice', 'Secret rule', 'brandGY', 'brandMY', 'K logo'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $json, $hidden);
        }
        $this->assertNull($b['lastChange']);
        $this->assertSame(['Open rule'], self::col($b['voice']['rules'], 'text'));
        $this->assertSame('orkh-a', $b['marks'][0]['id'], 'the primary walk skips the private ancestor mark');
        $this->assertTrue($b['public']['on']);

        // Once the kingdom's page is on, its uploaded mark flows to the public page.
        $this->brandSet($this->K, 0, ['public_on' => 1]);
        $b = (new ImpBrand())->resolve($this->K, $this->Y, 'public')['Brand'];
        $this->assertSame($kLogo, $b['marks'][0]['id']);
    }

    // -----------------------------------------------------------------------
    // own(), publicState()
    // -----------------------------------------------------------------------

    public function testOwnIsForManagersAndReturnsRawValues(): void
    {
        $this->assertSame(3, $this->brandAs($this->memberY)->own($this->K, $this->Y)['Status']);

        $logo = $this->brandMark($this->K, $this->Y, ['name' => 'Y logo', 'clear_space' => 'medium'], [['version' => 'full']]);
        $this->brandMark($this->K, $this->Y, ['name' => 'Gone', 'status' => 'removed'], [['version' => 'full']]);
        $this->brandSet($this->K, $this->Y, [
            'palette_json' => [['key' => 'c1', 'name' => 'Purple', 'hex' => '#5e2d79', 'role' => 'primary', 'print' => '']],
            'fill_json' => ['mode' => 'solid', 'c1' => 'c1', 'dir' => 'across'],
            'about_one' => 'One', 'about_short' => 'Short', 'about_long' => 'Long',
            'hashtags_json' => [['tag' => 'Y', 'required' => true]],
            'primary_kind' => 'mark', 'primary_mark_id' => $logo,
        ]);
        $r = $this->brandAs($this->managerY)->own($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $o = $r['Own'];
        $this->assertSame(['one' => 'One', 'short' => 'Short', 'long' => 'Long'], $o['about']);
        $this->assertSame([['key' => 'c1', 'name' => 'Purple', 'hex' => '#5e2d79', 'role' => 'primary', 'print' => '']], $o['palette']);
        $this->assertSame('c1', $o['fill']['c1']);
        $this->assertSame(['kind' => 'mark', 'id' => $logo], $o['primary']);
        $this->assertSame([['tag' => 'Y', 'required' => true, 'below' => true]], $o['hashtags']);
        $this->assertSame(['Y logo'], self::col($o['marks'], 'name'));
        $this->assertSame('medium', $o['marks'][0]['clearSpace']);
        $this->assertFalse($o['hasOrkHeraldry']);
        $this->assertSame(['on' => false, 'listed' => false, 'url' => ''], $o['public']);
        foreach (['shortName', 'fontTitle', 'fontBody', 'fontNote', 'taglines', 'handles', 'website', 'requiredLines', 'voice', 'rules'] as $key) {
            $this->assertArrayHasKey($key, $o, $key);
        }

        // Nothing saved: fill null, empty lists.
        $o = $this->brandAs($this->managerY)->own($this->PR, $this->X)['Own'] ?? null;
        $this->assertNull($o, 'a park officer of Y does not manage X');
    }

    public function testPublicState(): void
    {
        $b = new ImpBrand();
        $this->assertSame(['On' => false, 'Listed' => false, 'Url' => ''], $b->publicState($this->K, $this->Y));
        $this->brandSet($this->K, $this->Y, ['public_on' => 1, 'public_listed' => 1]);
        $s = $b->publicState($this->K, $this->Y);
        $this->assertTrue($s['On']);
        $this->assertTrue($s['Listed']);
        $this->assertSame(ImpSuite::publicUrl('ImpBrand/public/p' . $this->Y), $s['Url']);
        $r = $this->resolveY();
        $this->assertSame(['on' => true, 'listed' => true, 'url' => $s['Url']], $r['public']);
        // IMP off: off.
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertSame(['On' => false, 'Listed' => false, 'Url' => ''], (new ImpBrand())->publicState($this->K, $this->Y));
    }

    // -----------------------------------------------------------------------
    // Press Kit reads (Plan Ruling P18)
    // -----------------------------------------------------------------------

    public function testPressViewNeedsNoActorNeedsNoPublicSwitchAndStripsInternals(): void
    {
        $this->brandMark($this->K, 0, ['name' => 'K internal mark', 'internal' => 1], [['version' => 'full']]);
        $kLogo = $this->brandMark($this->K, 0, ['name' => 'K open mark'], [['version' => 'full']]);
        $this->brandSet($this->K, 0, [
            'rules_json' => [['kind' => 'dont', 'text' => 'K internal rule', 'below' => true, 'internal' => true]],
            'voice_note' => 'K voice note', 'voice_internal' => 1, 'voice_below' => 1,
        ]);
        $this->brandSet($this->K, $this->Y, ['about_short' => 'Y short']);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_brand_log (kingdom_id, park_id, actor_id, element, summary, before_json, after_json, created_at) VALUES (?, ?, ?, 'about', 'x', '[]', '[]', NOW())")
            ->execute([$this->K, $this->Y, $this->managerY]);

        $r = (new ImpBrand())->pressView($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $b = $r['Brand'];
        $json = json_encode($b);
        foreach (['K internal mark', 'K internal rule', 'K voice note', 'brandGY', 'brandMY', 'brandMX', 'brandN '] as $hidden) {
            $this->assertStringNotContainsString($hidden, $json, $hidden);
        }
        $this->assertNull($b['lastChange']);
        $k = array_values(array_filter($b['marks'], static fn ($m) => $m['id'] === $kLogo));
        $this->assertCount(1, $k);
        $this->assertSame('k' . $this->K, $k[0]['from']);
        $this->assertFalse($b['sources']['k' . $this->K]['publicOn']);
        $this->assertFalse($b['sources']['p' . $this->Y]['publicOn']);
        $this->assertSame(['short' => 'Y short'], ['short' => $b['words']['about'][0]['short']]);

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertSame(3, (new ImpBrand())->pressView($this->K, $this->Y)['Status']);
        $this->assertSame(3, (new ImpBrand())->pressView($this->K, 999999999)['Status']);
    }

    public function testOwnFactsReadsOnlyTheScopesOwnRow(): void
    {
        $b = new ImpBrand();
        $this->assertSame(['HasAbout' => false, 'HasMark' => false], $b->ownFacts($this->K, $this->Y));
        $this->assertSame(['HasAbout' => false, 'HasMark' => false], $b->ownFacts($this->K, 999999999));

        $this->brandSet($this->K, 0, ['about_short' => 'Kingdom about']);
        $this->assertFalse($b->ownFacts($this->K, $this->Y)['HasAbout'], 'a kingdom About does not count for the park');
        $this->assertTrue($b->ownFacts($this->K, 0)['HasAbout']);

        $this->brandSet($this->K, $this->Y, ['about_short' => 'Park about']);
        $this->assertTrue($b->ownFacts($this->K, $this->Y)['HasAbout']);

        $this->brandMark($this->K, $this->Y, ['name' => 'Internal', 'internal' => 1], [['version' => 'full']]);
        $this->brandMark($this->K, $this->Y, ['name' => 'No file']);
        $this->brandMark($this->K, $this->Y, ['name' => 'Removed', 'status' => 'removed'], [['version' => 'full']]);
        $this->assertFalse($b->ownFacts($this->K, $this->Y)['HasMark']);
        $this->brandMark($this->K, $this->Y, ['name' => 'Open'], [['version' => 'full']]);
        $this->assertTrue($b->ownFacts($this->K, $this->Y)['HasMark']);

        // ORK heraldry on file counts too.
        $this->assertFalse($b->ownFacts($this->PR, $this->X)['HasMark']);
        $this->orkHeraldry('park', $this->X);
        $this->assertTrue($b->ownFacts($this->PR, $this->X)['HasMark']);
    }
}
