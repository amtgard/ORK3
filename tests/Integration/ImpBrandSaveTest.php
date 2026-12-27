<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpBrand writes: save() for every element with its limits and error text,
 * reset(), the change log (one row per real change, none for a no-op), rev,
 * log() and the profile link.
 *
 * Org tree: kingdom K (IMP on) with park Y. yOfficer manages Y; kOfficer
 * manages K; memberY holds a member grant at (K,Y).
 */
final class ImpBrandSaveTest extends TestCase
{
    use ImpBrandFixture;

    private int $K = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $kOfficer = 0;

    private int $memberY = 0;

    /** Heraldry files this test wrote. @var list<string> */
    private array $heraldryFiles = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('brSvK');
        $this->Y = $this->park($this->K, 'brSvY');
        $this->impEnable($this->K);
        $this->yOfficer = $this->player('brSvYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->kOfficer = $this->player('brSvKO', $this->Y, $this->K);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        $this->memberY = $this->player('brSvM', $this->Y, $this->K);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$this->K, $this->Y, $this->memberY]);
    }

    protected function tearDown(): void
    {
        foreach ($this->heraldryFiles as $f) {
            @unlink($f);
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

    private function y(): ImpBrand
    {
        return $this->brandAs($this->yOfficer);
    }

    private function err(string $element, $value): string
    {
        $r = $this->y()->save($this->K, $this->Y, $element, $value);
        $this->assertSame(1, $r['Status'], $element . ': ' . json_encode($value));
        return (string) $r['Error'];
    }

    private function ok(string $element, $value): array
    {
        $r = $this->y()->save($this->K, $this->Y, $element, $value);
        $this->assertSame(0, $r['Status'], $element . ': ' . (string) $r['Error']);
        $this->assertSame($element, $r['Element']);
        $this->assertNotSame('', $r['Summary']);
        return $r;
    }

    private function brandRow(int $k, int $p): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'imp_brand WHERE kingdom_id = ? AND park_id = ?');
        $st->execute([$k, $p]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? null : $r;
    }

    private function logCount(int $k, int $p): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'imp_brand_log WHERE kingdom_id = ? AND park_id = ?');
        $st->execute([$k, $p]);
        return (int) $st->fetchColumn();
    }

    private function own(): array
    {
        $r = $this->y()->own($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r['Own'];
    }

    private function resolveY(): array
    {
        $r = $this->y()->resolve($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        return $r['Brand'];
    }

    // -----------------------------------------------------------------------
    // Access
    // -----------------------------------------------------------------------

    public function testMembersAreDeniedEveryWrite(): void
    {
        foreach (ImpBrand::ELEMENTS as $e) {
            $this->assertSame(3, $this->brandAs($this->memberY)->save($this->K, $this->Y, $e, '')['Status'], $e);
        }
        foreach (ImpBrand::RESETTABLE as $e) {
            $this->assertSame(3, $this->brandAs($this->memberY)->reset($this->K, $this->Y, $e)['Status'], $e);
        }
        $this->assertNull($this->brandRow($this->K, $this->Y));
        $this->assertSame(3, $this->brandAs($this->memberY)->log($this->K, $this->Y)['Status']);
    }

    public function testAParkOfficerCannotWriteTheKingdomAndIMPOffDeniesEveryone(): void
    {
        $this->assertSame(3, $this->y()->save($this->K, 0, 'short_name', 'Nope')['Status']);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ?')->execute([$this->K]);
        $this->assertSame(3, $this->y()->save($this->K, $this->Y, 'short_name', 'Nope')['Status']);
    }

    public function testUnknownElementIsInvalid(): void
    {
        $r = $this->y()->save($this->K, $this->Y, 'bogus', 'x');
        $this->assertSame(1, $r['Status']);
        $this->assertSame(1, $this->y()->reset($this->K, $this->Y, 'website')['Status']);
    }

    // -----------------------------------------------------------------------
    // Elements
    // -----------------------------------------------------------------------

    public function testShortName(): void
    {
        $this->assertSame('A short name can be up to 30 characters.', $this->err('short_name', str_repeat('a', 31)));
        $this->ok('short_name', "  Ambient \t  Forest\x07 ");
        $this->assertSame('Ambient Forest', $this->own()['shortName']);
        $this->assertSame('Ambient Forest', $this->resolveY()['scope']['shortName']);
        $this->ok('short_name', str_repeat('é', 30));
    }

    public function testPaletteRules(): void
    {
        $b = $this->y();
        $this->assertSame('Choose one Primary (main) color.', $b->save($this->K, $this->Y, 'palette', [['name' => 'A', 'hex' => '#112233', 'role' => 'accent']])['Error']);
        $this->assertSame("That isn't a color code. Use six letters or numbers, like #5E2D79.", $b->save($this->K, $this->Y, 'palette', [['name' => 'A', 'hex' => 'purple', 'role' => 'primary']])['Error']);
        $this->assertSame(0, $b->save($this->K, $this->Y, 'palette', [['name' => 'Royal', 'hex' => '#5E2D79', 'role' => 'primary']])['Status']);
        $this->assertSame('#5e2d79', $b->resolve($this->K, $this->Y)['Brand']['palette'][0]['hex']);

        $seven = [];
        for ($i = 0; $i < 7; $i++) {
            $seven[] = ['name' => 'C' . $i, 'hex' => '#11223' . $i, 'role' => $i === 0 ? 'primary' : 'accent'];
        }
        $this->assertSame('A palette can have up to 6 colors.', $this->err('palette', $seven));
        $this->assertSame('Choose one Primary (main) color.', $this->err('palette', [
            ['name' => 'A', 'hex' => '#112233', 'role' => 'primary'], ['name' => 'B', 'hex' => '#112234', 'role' => 'primary'],
        ]));
        $this->assertSame('Only one color can be Secondary.', $this->err('palette', [
            ['name' => 'A', 'hex' => '#112233', 'role' => 'primary'],
            ['name' => 'B', 'hex' => '#112234', 'role' => 'secondary'],
            ['name' => 'C', 'hex' => '#112235', 'role' => 'secondary'],
        ]));
        $this->assertSame('Give each color a name (30 characters or fewer).', $this->err('palette', [['name' => '', 'hex' => '#112233', 'role' => 'primary']]));
        $this->assertSame('Give each color a name (30 characters or fewer).', $this->err('palette', [['name' => str_repeat('n', 31), 'hex' => '#112233', 'role' => 'primary']]));
        $this->assertSame('A print match can be up to 60 characters.', $this->err('palette', [['name' => 'A', 'hex' => '#112233', 'role' => 'primary', 'print' => str_repeat('p', 61)]]));
        $this->assertSame("That isn't a color code. Use six letters or numbers, like #5E2D79.", $this->err('palette', [['name' => 'A', 'hex' => '#12345', 'role' => 'primary']]));
    }

    public function testPaletteOrderAndKeyStability(): void
    {
        $this->ok('palette', [
            ['name' => 'Gold', 'hex' => '#c9a227', 'role' => 'accent'],
            ['name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary', 'print' => 'Pantone 268 C'],
            ['name' => 'Silver', 'hex' => '#c0c0c0', 'role' => 'secondary'],
        ]);
        $p = $this->own()['palette'];
        $this->assertSame(['Royal', 'Silver', 'Gold'], array_column($p, 'name'));
        $this->assertSame(['primary', 'secondary', 'accent'], array_column($p, 'role'));
        $this->assertSame('Pantone 268 C', $p[0]['print']);
        $keys = array_column($p, 'key', 'name');
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^c[1-9][0-9]?$/', $key);
        }
        $this->assertCount(3, array_unique($keys));

        // Keep Royal and Gold by key, drop Silver, add Green: Green gets the lowest unused key.
        $this->ok('palette', [
            ['key' => $keys['Royal'], 'name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary'],
            ['key' => $keys['Gold'], 'name' => 'Gold', 'hex' => '#c9a227', 'role' => 'accent'],
            ['name' => 'Green', 'hex' => '#2e7d32', 'role' => 'accent'],
        ]);
        $p2 = array_column($this->own()['palette'], 'key', 'name');
        $this->assertSame($keys['Royal'], $p2['Royal']);
        $this->assertSame($keys['Gold'], $p2['Gold']);
        $used = [$keys['Royal'], $keys['Gold']];
        for ($n = 1; in_array('c' . $n, $used, true); $n++) {
        }
        $this->assertSame('c' . $n, $p2['Green']);
    }

    public function testRemovingAPaletteKeyClearsAFillThatUsedIt(): void
    {
        $this->ok('palette', [
            ['name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary'],
            ['name' => 'Gold', 'hex' => '#c9a227', 'role' => 'accent'],
        ]);
        $keys = array_column($this->own()['palette'], 'key', 'name');
        $this->ok('fill', ['mode' => 'custom', 'c1' => $keys['Royal'], 'c2' => $keys['Gold'], 'dir' => 'diagonal']);
        $fill = $this->resolveY()['fill'];
        $this->assertSame(['custom', '#5e2d79', '#c9a227', 135], [$fill['mode'], $fill['c1'], $fill['c2'], $fill['angle']]);

        // Keeping both keys keeps the fill.
        $this->ok('palette', [
            ['key' => $keys['Royal'], 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'role' => 'primary'],
            ['key' => $keys['Gold'], 'name' => 'Gold', 'hex' => '#c9a227', 'role' => 'accent'],
        ]);
        $this->assertNotSame('', $this->brandRow($this->K, $this->Y)['fill_json']);

        // Dropping Gold clears it in the same update.
        $this->ok('palette', [['key' => $keys['Royal'], 'name' => 'Royal Purple', 'hex' => '#5e2d79', 'role' => 'primary']]);
        $this->assertSame('', $this->brandRow($this->K, $this->Y)['fill_json']);
        $this->assertSame('solid', $this->resolveY()['fill']['mode']);
    }

    public function testFillRules(): void
    {
        $this->assertSame('Add your colors first.', $this->err('fill', ['mode' => 'solid', 'c1' => 'c1']));
        $this->ok('palette', [
            ['name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary'],
            ['name' => 'Gold', 'hex' => '#c9a227', 'role' => 'accent'],
        ]);
        $keys = array_column($this->own()['palette'], 'key', 'name');
        $this->assertSame('Pick the fill from your own colors.', $this->err('fill', ['mode' => 'solid', 'c1' => 'c9']));
        $this->assertSame('Pick the fill from your own colors.', $this->err('fill', ['mode' => 'custom', 'c1' => $keys['Royal'], 'c2' => $keys['Royal']]));
        $this->assertSame('Pick the fill from your own colors.', $this->err('fill', ['mode' => 'custom', 'c1' => $keys['Royal']]));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'fill', ['mode' => 'stripes', 'c1' => $keys['Royal']])['Status']);

        $this->ok('fill', ['mode' => 'tone', 'c1' => $keys['Gold']]);
        $own = $this->own()['fill'];
        $this->assertSame(['tone', $keys['Gold'], 'across'], [$own['mode'], $own['c1'], $own['dir']]);
        $this->assertSame(['#c9a227'], $this->resolveY()['fill']['stops']);

        $this->ok('fill', null);
        $this->assertSame('', $this->brandRow($this->K, $this->Y)['fill_json']);
        $this->assertNull($this->own()['fill']);
    }

    public function testFonts(): void
    {
        $this->assertSame("That font isn't available for brands.", $this->err('font_title', 'comic-sans'));
        $this->assertSame("That font isn't available for brands.", $this->err('font_body', 'arial'));
        $this->ok('font_title', 'cinzel');
        $this->ok('font_body', 'eb-garamond');
        $this->ok('font_note', 'Cinzel for titles only.');
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'font_note', str_repeat('n', 201))['Status']);
        $f = $this->resolveY()['fonts'];
        $this->assertSame(['cinzel', 'eb-garamond', 'Cinzel for titles only.'], [$f['title']['key'], $f['body']['key'], $f['note']]);
        $this->ok('font_title', '');
        $this->assertSame('open-sans', $this->resolveY()['fonts']['title']['key']);
    }

    public function testPrimaryMarkRules(): void
    {
        $this->assertSame('There is no heraldry on the ORK profile yet.', $this->err('primary_mark', ['kind' => 'ork', 'id' => 0]));
        $this->assertSame('Choose one of your own logos.', $this->err('primary_mark', ['kind' => 'mark', 'id' => 999999999]));

        $logo = $this->brandMark($this->K, $this->Y, ['name' => 'Logo'], [['version' => 'full']]);
        $secret = $this->brandMark($this->K, $this->Y, ['name' => 'Secret', 'internal' => 1], [['version' => 'full']]);
        $noFile = $this->brandMark($this->K, $this->Y, ['name' => 'Empty']);
        $gone = $this->brandMark($this->K, $this->Y, ['name' => 'Gone', 'status' => 'removed'], [['version' => 'full']]);
        $theirs = $this->brandMark($this->K, 0, ['name' => 'Kingdom logo'], [['version' => 'full']]);

        $this->assertSame("An internal logo can't be the main logo.", $this->err('primary_mark', ['kind' => 'mark', 'id' => $secret]));
        $this->assertSame('Choose one of your own logos.', $this->err('primary_mark', ['kind' => 'mark', 'id' => $noFile]));
        $this->assertSame('Choose one of your own logos.', $this->err('primary_mark', ['kind' => 'mark', 'id' => $gone]));
        $this->assertSame('Choose one of your own logos.', $this->err('primary_mark', ['kind' => 'mark', 'id' => $theirs]));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'primary_mark', ['kind' => 'nope', 'id' => 0])['Status']);

        $this->ok('primary_mark', ['kind' => 'mark', 'id' => (string) $logo]);
        $this->assertSame(['kind' => 'mark', 'id' => $logo], $this->own()['primary']);
        $this->assertSame($logo, $this->resolveY()['marks'][0]['id']);

        $this->ok('primary_mark', ['kind' => 'auto', 'id' => $logo]);
        $this->assertSame(['kind' => 'auto', 'id' => 0], $this->own()['primary']);

        // With ORK heraldry on file the 'ork' choice is accepted.
        $dir = DIR_PARK_HERALDRY;
        if (is_dir($dir)) {
            $path = $dir . sprintf('%05d', $this->Y) . '.png';
            copy($this->tinyPng(false), $path);
            $this->heraldryFiles[] = $path;
            $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET has_heraldry = 1 WHERE park_id = ?')->execute([$this->Y]);
            $this->ok('primary_mark', ['kind' => 'ork', 'id' => 0]);
            $this->assertSame('ork', $this->own()['primary']['kind']);
        }
    }

    public function testTaglines(): void
    {
        $this->assertSame('You can have up to 3 taglines.', $this->err('taglines', ['a', 'b', 'c', 'd']));
        $this->assertSame('Each tagline can be up to 80 characters.', $this->err('taglines', [str_repeat('t', 81)]));
        $this->ok('taglines', ['  Swords  and   sorcery ', '', 'Come fight']);
        $this->assertSame(['Swords and sorcery', 'Come fight'], $this->own()['taglines']);
    }

    public function testHashtags(): void
    {
        $eleven = [];
        for ($i = 0; $i < 11; $i++) {
            $eleven[] = ['tag' => 'Tag' . $i];
        }
        $this->assertSame('You can have up to 10 hashtags.', $this->err('hashtags', $eleven));
        $this->assertSame('Hashtags use letters, numbers and underscores only, with no spaces.', $this->err('hashtags', [['tag' => 'two words']]));
        $this->assertSame('You already have #ambientforest.', $this->err('hashtags', [['tag' => '#AmbientForest'], ['tag' => 'ambientforest']]));
        $this->ok('hashtags', [['tag' => '#AmbientForest', 'required' => true], ['tag' => 'Amtgard', 'below' => false]]);
        $this->assertSame([
            ['tag' => 'AmbientForest', 'required' => true, 'below' => true],
            ['tag' => 'Amtgard', 'required' => false, 'below' => false],
        ], $this->own()['hashtags']);
    }

    public function testHandles(): void
    {
        $this->assertSame('One account for each site or app.', $this->err('handles', [
            ['platform' => 'instagram', 'handle' => 'a'], ['platform' => 'instagram', 'handle' => 'b'],
        ]));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'handles', [['platform' => 'myspace', 'handle' => 'a']])['Status']);
        $this->assertSame('Links must start with https://', $this->err('handles', [['platform' => 'facebook', 'handle' => 'a', 'url' => 'http://facebook.com/a']]));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'handles', [['platform' => 'x', 'handle' => 'bad handle']])['Status']);
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'handles', [['platform' => 'x', 'handle' => '', 'url' => '']])['Status']);
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'handles', [['platform' => 'discord', 'handle' => '<script>']])['Status']);

        $this->ok('handles', [
            ['platform' => 'instagram', 'handle' => '@ambientforest', 'url' => ''],
            ['platform' => 'discord', 'handle' => 'Ambient Forest Server', 'url' => ''],
            ['platform' => 'facebook', 'handle' => '', 'url' => 'https://www.facebook.com/groups/123'],
        ]);
        $this->assertSame([
            ['platform' => 'instagram', 'handle' => 'ambientforest', 'url' => 'https://www.instagram.com/ambientforest'],
            ['platform' => 'discord', 'handle' => 'Ambient Forest Server', 'url' => ''],
            ['platform' => 'facebook', 'handle' => '', 'url' => 'https://www.facebook.com/groups/123'],
        ], $this->own()['handles']);
    }

    public function testWebsite(): void
    {
        $this->assertSame('Links must start with https://', $this->err('website', 'http://example.org'));
        $this->assertSame('Links must start with https://', $this->err('website', 'https://example.org/"><script>'));
        $this->assertSame('Links must start with https://', $this->err('website', 'javascript:alert(1)'));
        $this->ok('website', ' https://example.org/a ');
        $this->assertSame('https://example.org/a', $this->resolveY()['words']['website']);
        $this->ok('website', '');
        $this->assertSame('', $this->own()['website']);
    }

    public function testAbout(): void
    {
        $this->assertSame('A one-line About can be up to 200 characters.', $this->err('about', ['one' => str_repeat('o', 201), 'short' => '', 'long' => '']));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'about', ['one' => '', 'short' => str_repeat('s', 301), 'long' => ''])['Status']);
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'about', ['one' => '', 'short' => '', 'long' => str_repeat('l', 1201)])['Status']);
        $this->ok('about', ['one' => 'We fight with foam.', 'short' => 'A park  in Austin.', 'long' => "First paragraph.\r\n\r\nSecond  paragraph."]);
        $this->assertSame(['one' => 'We fight with foam.', 'short' => 'A park in Austin.', 'long' => "First paragraph.\n\nSecond  paragraph."], $this->own()['about']);
        $about = $this->resolveY()['words']['about'];
        $this->assertSame('We fight with foam.', $about[0]['one']);
        // A missing key reads as ''.
        $this->ok('about', ['short' => 'Only short.']);
        $this->assertSame(['one' => '', 'short' => 'Only short.', 'long' => ''], $this->own()['about']);
    }

    public function testRequiredLinesVoiceAndRules(): void
    {
        $this->assertSame('You can have up to 3 required lines.', $this->err('required_lines', [['text' => 'a'], ['text' => 'b'], ['text' => 'c'], ['text' => 'd']]));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'required_lines', [['text' => str_repeat('r', 161)]])['Status']);
        $this->ok('required_lines', [['text' => 'Loaner gear available'], ['text' => 'Ask first', 'below' => false]]);
        $this->assertSame([['text' => 'Loaner gear available', 'below' => true], ['text' => 'Ask first', 'below' => false]], $this->own()['requiredLines']);

        $this->assertSame('You can have up to 5 voice words.', $this->err('voice', ['words' => ['a', 'b', 'c', 'd', 'e', 'f'], 'note' => '']));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'voice', ['words' => [str_repeat('w', 21)], 'note' => ''])['Status']);
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'voice', ['words' => [], 'note' => str_repeat('n', 601)])['Status']);
        $this->ok('voice', ['words' => ['friendly', 'bold'], 'note' => 'Warm.', 'internal' => true]);
        $this->assertSame(['words' => ['friendly', 'bold'], 'note' => 'Warm.', 'internal' => true, 'below' => false], $this->own()['voice']);

        $thirteen = array_fill(0, 13, ['kind' => 'do', 'text' => 'x']);
        $this->assertSame('You can have up to 12 rules.', $this->err('rules', $thirteen));
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'rules', [['kind' => 'maybe', 'text' => 'x']])['Status']);
        $this->assertSame(1, $this->y()->save($this->K, $this->Y, 'rules', [['kind' => 'do', 'text' => str_repeat('x', 201)]])['Status']);
        $this->ok('rules', [['kind' => 'dont', 'text' => 'No boffers.', 'internal' => true], ['kind' => 'do', 'text' => 'Smile.', 'below' => false]]);
        $this->assertSame([
            ['kind' => 'dont', 'text' => 'No boffers.', 'below' => true, 'internal' => true],
            ['kind' => 'do', 'text' => 'Smile.', 'below' => false, 'internal' => false],
        ], $this->own()['rules']);
    }

    public function testWrongShapesAreInvalidNotErrors(): void
    {
        foreach (['palette' => 'red', 'taglines' => 'one', 'hashtags' => 5, 'handles' => 'x', 'about' => 'text',
            'required_lines' => 'x', 'voice' => 'x', 'rules' => 'x', 'short_name' => ['x'], 'website' => ['x'],
            'primary_mark' => 'auto', 'fill' => 'solid'] as $e => $v) {
            $this->assertSame(1, $this->y()->save($this->K, $this->Y, $e, $v)['Status'], $e);
        }
        $this->assertNull($this->brandRow($this->K, $this->Y));
    }

    // -----------------------------------------------------------------------
    // Log, rev, no-op
    // -----------------------------------------------------------------------

    public function testASaveEqualToTheStoredValueWritesNoLogRowAndKeepsRev(): void
    {
        $palette = [['name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary']];
        $this->ok('palette', $palette);
        $rev = (int) $this->brandRow($this->K, $this->Y)['rev'];
        $this->assertGreaterThan(0, $rev);
        $this->assertSame(1, $this->logCount($this->K, $this->Y));

        // Same value again (key omitted, hex in capitals): nothing is written.
        $palette[0]['hex'] = '#5E2D79';
        $palette[0]['key'] = $this->own()['palette'][0]['key'];
        $this->ok('palette', $palette);
        $this->assertSame($rev, (int) $this->brandRow($this->K, $this->Y)['rev']);
        $this->assertSame(1, $this->logCount($this->K, $this->Y));

        // An empty value with no row writes no row at all.
        $this->ok('short_name', '');
        $this->assertSame(1, $this->logCount($this->K, $this->Y));

        // A real change bumps rev by one and logs once.
        $this->ok('short_name', 'Ambient');
        $this->assertSame($rev + 1, (int) $this->brandRow($this->K, $this->Y)['rev']);
        $this->assertSame(2, $this->logCount($this->K, $this->Y));
        $this->assertSame($this->yOfficer, (int) $this->brandRow($this->K, $this->Y)['updated_by']);
    }

    public function testLogRowsCarryBeforeAndAfterNewestFirstAndManagersOnly(): void
    {
        $this->ok('short_name', 'One');
        $this->ok('short_name', 'Two');
        $this->ok('taglines', ['Fight on']);
        $r = $this->y()->log($this->K, $this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $e = $r['Entries'];
        $this->assertSame(['taglines', 'short_name', 'short_name'], array_column($e, 'element'));
        $this->assertSame('"One"', $e[1]['before']);
        $this->assertSame('"Two"', $e[1]['after']);
        $this->assertSame('[]', $e[0]['before']);
        $this->assertSame('["Fight on"]', $e[0]['after']);
        $this->assertSame('T11SHARE brSvYO', $e[0]['persona']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $e[0]['at']);
        foreach ($e as $row) {
            $this->assertSame(['at', 'persona', 'element', 'summary', 'before', 'after'], array_keys($row));
            $this->assertNotSame('', $row['summary']);
        }
        $this->assertCount(2, $this->y()->log($this->K, $this->Y, 2)['Entries']);
        $this->assertSame(3, $this->brandAs($this->memberY)->log($this->K, $this->Y)['Status']);

        // The member resolve shows the last change.
        $last = $this->brandAs($this->memberY)->resolve($this->K, $this->Y)['Brand']['lastChange'];
        $this->assertSame('T11SHARE brSvYO', $last['persona']);
    }

    public function testEtagChangesAfterASave(): void
    {
        $before = $this->resolveY()['etag'];
        $b = $this->y();
        $first = $b->resolve($this->K, $this->Y)['Brand']['etag'];
        $this->assertSame($before, $first);
        $this->assertSame(0, $b->save($this->K, $this->Y, 'taglines', ['New'])['Status']);
        // The same instance answers fresh after a write (memo cleared).
        $this->assertNotSame($first, $b->resolve($this->K, $this->Y)['Brand']['etag']);
    }

    // -----------------------------------------------------------------------
    // Reset
    // -----------------------------------------------------------------------

    public function testResetLetsTheAncestorValueApplyAgain(): void
    {
        $this->brandSet($this->K, 0, [
            'palette_json' => [['key' => 'c1', 'name' => 'Kingdom Red', 'hex' => '#aa0000', 'role' => 'primary']],
            'title_font' => 'cinzel',
            'body_font' => 'texturina',
            'taglines_json' => ['Kingdom line'],
        ]);
        $this->ok('palette', [['name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary']]);
        $keys = array_column($this->own()['palette'], 'key');
        $this->ok('fill', ['mode' => 'tone', 'c1' => $keys[0]]);
        $this->ok('font_title', 'rye');
        $this->ok('font_body', 'kings');
        $this->ok('taglines', ['Park line']);
        $logo = $this->brandMark($this->K, $this->Y, ['name' => 'Logo'], [['version' => 'full']]);
        $this->ok('primary_mark', ['kind' => 'mark', 'id' => $logo]);
        $b = $this->resolveY();
        $this->assertSame('#5e2d79', $b['palette'][0]['hex']);
        $this->assertSame('tone', $b['fill']['mode']);

        $r = $this->y()->reset($this->K, $this->Y, 'fill');
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame('fill', $r['Element']);
        $this->assertSame('solid', $this->resolveY()['fill']['mode']);
        $this->assertSame('#5e2d79', $this->resolveY()['palette'][0]['hex']);

        foreach (['palette', 'font_title', 'font_body', 'taglines', 'primary_mark'] as $e) {
            $this->assertSame(0, $this->y()->reset($this->K, $this->Y, $e)['Status'], $e);
        }
        $b = $this->resolveY();
        $this->assertSame('#aa0000', $b['palette'][0]['hex']);
        $this->assertSame('k' . $this->K, $b['palette'][0]['from']);
        $this->assertSame('cinzel', $b['fonts']['title']['key']);
        $this->assertSame('texturina', $b['fonts']['body']['key']);
        $this->assertSame(['Kingdom line'], array_column($b['words']['taglines'], 'text'));
        $this->assertSame(['kind' => 'auto', 'id' => 0], $this->own()['primary']);

        // A second reset of the same element is a no-op: no new log row.
        $n = $this->logCount($this->K, $this->Y);
        $this->assertSame(0, $this->y()->reset($this->K, $this->Y, 'palette')['Status']);
        $this->assertSame($n, $this->logCount($this->K, $this->Y));
    }

    public function testAnEmptyPaletteIsTheSameAsReset(): void
    {
        $this->ok('palette', [['name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary']]);
        $this->ok('palette', []);
        $this->assertSame('[]', $this->brandRow($this->K, $this->Y)['palette_json']);
        $this->assertSame('default', $this->resolveY()['palette'][0]['from']);
    }

    // -----------------------------------------------------------------------
    // Profile link
    // -----------------------------------------------------------------------

    public function testProfileLinkOnlyWhenOnAndListed(): void
    {
        $b = new ImpBrand();
        $this->assertSame([], $b->suiteProfileLinks($this->K, $this->Y, 0));
        $this->brandSet($this->K, $this->Y, ['public_on' => 1]);
        $this->assertSame([], $b->suiteProfileLinks($this->K, $this->Y, 0));
        $this->brandSet($this->K, $this->Y, ['public_on' => 1, 'public_listed' => 1]);
        $this->assertSame(
            [['Key' => 'brand', 'Label' => 'Brand', 'Icon' => 'fa-palette', 'Route' => 'ImpBrand/public/p' . $this->Y]],
            $b->suiteProfileLinks($this->K, $this->Y, 0)
        );
        // Listed but IMP off: nothing.
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ?')->execute([$this->K]);
        $this->assertSame([], $b->suiteProfileLinks($this->K, $this->Y, 0));
    }

    public function testProfileLinksReachTheSuiteThroughTheProviderSeam(): void
    {
        $this->brandSet($this->K, $this->Y, ['public_on' => 1, 'public_listed' => 1]);
        ImpSuite::setProviders(['brand' => new ImpBrand(), 'press' => null]);
        try {
            $links = (new ImpSuite())->profileLinks($this->K, $this->Y, 0);
        } finally {
            ImpSuite::setProviders(null);
        }
        $this->assertSame(['brand'], array_column($links, 'Key'));
    }
}
