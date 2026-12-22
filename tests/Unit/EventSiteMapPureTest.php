<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventSiteMapPureTest extends TestCase
{
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/site-map/place-keys.json'), true);
    }

    public function testPlaceKeyMatchesSharedFixture(): void
    {
        foreach (self::fixture()['keys'] as [$in, $out]) {
            $this->assertSame($out, EventSiteMap::placeKey($in), json_encode($in));
        }
    }

    public function testBuildPlacesMatchesSharedFixture(): void
    {
        $g = self::fixture()['grouping'];
        $pois = [];
        foreach ($g['pois'] as $p) {
            $pois[] = [
                'Id' => $p['id'], 'Label' => $p['label'], 'Aliases' => $p['aliases'],
                'Icon' => $p['icon'], 'Color' => $p['color'], 'X' => 0.0, 'Y' => 0.0, 'Version' => '',
            ];
        }
        $expected = [];
        foreach ($g['places'] as $p) {
            $expected[] = [
                'Name' => $p['name'], 'Key' => $p['key'], 'Aliases' => $p['aliases'],
                'Icon' => $p['icon'], 'Color' => $p['color'], 'PoiIds' => $p['poiIds'],
            ];
        }
        $got = EventSiteMap::buildPlaces($pois);
        $this->assertEquals($expected, $got['Places']);
        $this->assertEquals($g['placeKeys'], $got['PlaceKeys']);
    }

    public function testCatalogueKeysUniqueAndScheduleGroupFollowsCategories(): void
    {
        $c = EventSiteMap::markerCatalogue();
        $this->assertSame(['schedule', 'site', 'shapes'], array_column($c['groups'], 'key'));
        $all = [];
        foreach ($c['groups'] as $g) {
            foreach ($g['icons'] as $i) {
                $all[] = $i['key'];
            }
        }
        $this->assertSame(count($all), count(array_unique($all)));

        $cats = EventPlanning::ScheduleCategories();
        $sched = $c['groups'][0]['icons'];
        $this->assertCount(count($cats), $sched);
        $n = 0;
        foreach ($cats as $cfg) {
            $this->assertSame('cat-' . $cfg['tag'], $sched[$n]['key']);
            $this->assertSame($cfg['icon'], $sched[$n]['fa']);
            $this->assertSame($cfg['bold'], $sched[$n]['color']);
            $n++;
        }
        $this->assertSame([
            'site-parking', 'site-restroom', 'site-firstaid', 'site-water', 'site-showers', 'site-camping', 'site-cabins',
            'site-fire', 'site-kitchen', 'site-trash', 'site-gate', 'site-info', 'site-merchants', 'site-accessible', 'site-archery',
        ], array_column($c['groups'][1]['icons'], 'key'));
        $this->assertSame([
            'shape-pin', 'shape-pushpin', 'shape-flag', 'shape-circle', 'shape-square', 'shape-triangle', 'shape-diamond', 'shape-star',
        ], array_column($c['groups'][2]['icons'], 'key'));
        $this->assertSame(['red', 'orange', 'gold', 'green', 'blue', 'purple', 'pink', 'slate'], array_column($c['colors'], 'key'));
    }

    public function testEveryBadgeFillHoldsContrastWithWhite(): void
    {
        $c = EventSiteMap::markerCatalogue();
        $fills = array_column($c['colors'], 'hex');
        foreach ($c['groups'] as $g) {
            foreach ($g['icons'] as $i) {
                if ($i['style'] === 'badge') {
                    $fills[] = $i['color'];
                }
            }
        }
        foreach ($fills as $hex) {
            $this->assertGreaterThanOrEqual(4.5, self::contrastWithWhite($hex), $hex);
        }
    }

    private static function contrastWithWhite(string $hex): float
    {
        $lin = static fn (float $c): float => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $r = hexdec(substr($hex, 1, 2)) / 255;
        $g = hexdec(substr($hex, 3, 2)) / 255;
        $b = hexdec(substr($hex, 5, 2)) / 255;
        $l = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);

        return (1.0 + 0.05) / ($l + 0.05);
    }

    public function testUnknownIconRendersAsPin(): void
    {
        $this->assertSame('shape-pin', EventSiteMap::iconFor('nope')['key']);
        $this->assertSame('shape-flag', EventSiteMap::iconFor('shape-flag')['key']);
        $this->assertFalse(EventSiteMap::isIconKey('nope'));
        $this->assertTrue(EventSiteMap::isIconKey('site-gate'));
        $this->assertTrue(EventSiteMap::isColorKey(''));
        $this->assertTrue(EventSiteMap::isColorKey('blue'));
        $this->assertFalse(EventSiteMap::isColorKey('teal'));
        $this->assertSame('#1565c0', EventSiteMap::colorHex('blue'));
        $this->assertSame('', EventSiteMap::colorHex(''));
        $this->assertSame('', EventSiteMap::colorHex('teal'));
    }

    public static function normalizeCases(): array
    {
        $ok = ['Label' => 'Gate', 'X' => 10, 'Y' => 20];
        return [
            'missing label' => [['X' => 1, 'Y' => 1], true, 'Label: give the place a name.'],
            'blank label' => [['Label' => '   ', 'X' => 1, 'Y' => 1], true, 'Label: give the place a name.'],
            'key-empty label' => [['Label' => '!!!', 'X' => 1, 'Y' => 1], true, 'Label: give the place a name.'],
            'long label' => [['Label' => str_repeat('a', 61), 'X' => 1, 'Y' => 1], true, 'Label: at most 60 characters.'],
            'bad icon' => [$ok + ['Icon' => 'nope'], true, 'Icon: unknown marker icon.'],
            'bad color' => [$ok + ['Color' => 'teal'], true, 'Color: unknown colour.'],
            'bad x' => [['Label' => 'a', 'X' => 'abc', 'Y' => 1], true, 'X: must be a number.'],
            'missing y' => [['Label' => 'a', 'X' => 1], true, 'Y: must be a number.'],
            'bad y update' => [['Y' => 'zz'], false, 'Y: must be a number.'],
            'long alias' => [$ok + ['Aliases' => [str_repeat('b', 41)]], true, 'Also called: each name at most 40 characters.'],
            'six aliases' => [$ok + ['Aliases' => ['a', 'b', 'c', 'd', 'e', 'f']], true, 'Also called: at most 5 names.'],
            'nan x' => [['Label' => 'a', 'X' => NAN, 'Y' => 1], true, 'X: must be a number.'],
            'inf x' => [['Label' => 'a', 'X' => INF, 'Y' => 1], true, 'X: must be a number.'],
            '-inf x' => [['Label' => 'a', 'X' => -INF, 'Y' => 1], true, 'X: must be a number.'],
            'huge x' => [['Label' => 'a', 'X' => '1e999', 'Y' => 1], true, 'X: must be a number.'],
            'nan y' => [['Label' => 'a', 'X' => 1, 'Y' => NAN], true, 'Y: must be a number.'],
            'inf y' => [['Label' => 'a', 'X' => 1, 'Y' => INF], true, 'Y: must be a number.'],
            '-inf y' => [['Label' => 'a', 'X' => 1, 'Y' => -INF], true, 'Y: must be a number.'],
            'huge y' => [['Label' => 'a', 'X' => 1, 'Y' => '1e999'], true, 'Y: must be a number.'],
            'array label' => [['Label' => ['x'], 'X' => 1, 'Y' => 1], true, 'Label: give the place a name.'],
            'array alias' => [$ok + ['Aliases' => [['x']]], true, 'Also called: invalid.'],
            'number alias' => [$ok + ['Aliases' => [5]], true, 'Also called: invalid.'],
            'null alias' => [$ok + ['Aliases' => [null]], true, 'Also called: invalid.'],
            'string aliases' => [$ok + ['Aliases' => 'abc'], true, 'Also called: invalid.'],
            'null aliases' => [$ok + ['Aliases' => null], true, 'Also called: invalid.'],
            'keyed aliases' => [$ok + ['Aliases' => ['a' => 'x']], true, 'Also called: invalid.'],
            'array icon' => [$ok + ['Icon' => ['x']], true, 'Icon: unknown marker icon.'],
            'array color' => [$ok + ['Color' => ['x']], true, 'Color: unknown colour.'],
            'control-only label' => [['Label' => "\x00\n", 'X' => 1, 'Y' => 1], true, 'Label: give the place a name.'],
            'pipe alias' => [$ok + ['Aliases' => ['a|b']], true, 'Also called: names cannot contain "|".'],
        ];
    }

    #[DataProvider('normalizeCases')]
    public function testNormalizePoiFieldsRefusals(array $in, bool $isAdd, string $error): void
    {
        $this->assertSame($error, EventSiteMap::normalizePoiFields($in, $isAdd)[0]);
    }

    public function testEmptySiteMapHasTheServerShapeKeys(): void
    {
        $this->assertSame(['Map', 'Pois', 'Places', 'PlaceKeys'], array_keys(EventSiteMap::emptySiteMap()));
        $this->assertNull(EventSiteMap::emptySiteMap()['Map']);
    }

    public function testNormalizePoiFieldsAccepts(): void
    {
        [$e, $f] = EventSiteMap::normalizePoiFields(['Label' => ' Main Fighting Field ', 'X' => -3, 'Y' => '100.0004'], true);
        $this->assertNull($e);
        $this->assertSame(['label' => 'Main Fighting Field', 'x' => 0.0, 'y' => 100.0], $f);

        [$e, $f] = EventSiteMap::normalizePoiFields(['X' => 20.4567], false);
        $this->assertNull($e);
        $this->assertSame(['x' => 20.457], $f);

        [$e, $f] = EventSiteMap::normalizePoiFields([
            'Label' => 'Main Fighting Field',
            'Aliases' => [' Battlefield ', '', 'battlefield', 'Main Fighting Field'],
            'Icon' => 'cat-bg', 'Color' => '', 'X' => 1, 'Y' => 2,
        ], true);
        $this->assertNull($e);
        $this->assertSame(['Battlefield'], $f['aliases']);
        $this->assertSame('cat-bg', $f['icon']);
        $this->assertSame('', $f['color']);
        $this->assertEqualsCanonicalizing(['label', 'aliases', 'icon', 'color', 'x', 'y'], array_keys($f));

        [$e, $f] = EventSiteMap::normalizePoiFields(['Color' => 'red'], false);
        $this->assertSame(['color' => 'red'], $f);
    }

    public function testControlCharactersCollapseToASpace(): void
    {
        [$e, $f] = EventSiteMap::normalizePoiFields(['Label' => "a\x00\n b", 'Aliases' => ["c\u{200B}\td"], 'X' => 1, 'Y' => 1], true);
        $this->assertNull($e);
        $this->assertSame('a b', $f['label']);
        $this->assertSame(['c d'], $f['aliases']);
    }

    public function testExifOps(): void
    {
        $t = [1 => [0, false], 2 => [0, true], 3 => [180, false], 4 => [180, true], 5 => [270, true], 6 => [270, false], 7 => [90, true], 8 => [90, false], 0 => [0, false], 9 => [0, false]];
        foreach ($t as $o => [$rot, $flip]) {
            $this->assertSame(['rotate' => $rot, 'flip' => $flip], EventSiteMap::exifOps($o), (string) $o);
        }
    }

    public function testClientDataShape(): void
    {
        $poi = ['Id' => 7, 'Label' => 'Gate', 'Aliases' => ['Troll'], 'Icon' => 'site-gate', 'Color' => '', 'X' => 12.5, 'Y' => 30.0, 'Version' => 'v1'];
        $s = [
            'Map' => ['Url' => '/m.jpg', 'SmallUrl' => null, 'Width' => 800, 'Height' => 600, 'Version' => 'abc'],
            'Pois' => [$poi], 'Places' => [], 'PlaceKeys' => [],
        ];
        $d = EventSiteMap::clientData($s, true);
        $this->assertSame(['canEdit', 'map', 'pois', 'catalogue', 'limits'], array_keys($d));
        $this->assertTrue($d['canEdit']);
        $this->assertSame(['url' => '/m.jpg', 'smallUrl' => null, 'width' => 800, 'height' => 600, 'version' => 'abc'], $d['map']);
        $this->assertSame(['id', 'label', 'aliases', 'icon', 'color', 'x', 'y', 'version'], array_keys($d['pois'][0]));
        $this->assertSame(7, $d['pois'][0]['id']);
        $this->assertSame(12.5, $d['pois'][0]['x']);
        $this->assertSame(30.0, $d['pois'][0]['y']);
        $this->assertSame(['pois' => 150, 'label' => 60, 'aliases' => 5, 'alias' => 40, 'uploadBytes' => 921600, 'maxEdge' => 2400], $d['limits']);
        $this->assertSame(EventSiteMap::limits(), $d['limits']);
        $this->assertSame(['groups', 'colors'], array_keys($d['catalogue']));
        $this->assertNull(EventSiteMap::clientData(['Map' => null, 'Pois' => [], 'Places' => [], 'PlaceKeys' => []], false)['map']);
    }
}
