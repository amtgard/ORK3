<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The regalia catalog: measurements, pieces, readiness and award suggestions.
 */
final class RegaliaCatalogTest extends TestCase
{
    public function testCatalogShape(): void
    {
        $this->assertCount(22, RegaliaCatalog::MEASURES);
        $this->assertCount(33, RegaliaCatalog::PIECES);
        $this->assertCount(14, RegaliaCatalog::CHOICES);
        $this->assertSame(['tapered', 'straight', 'curved', 'full'], array_keys(RegaliaCatalog::SILHOUETTES));

        $usedMeasures = $usedChoices = [];
        foreach (RegaliaCatalog::PIECES as $key => $piece) {
            $this->assertLessThanOrEqual(32, strlen($key), $key);
            $this->assertArrayHasKey($piece['group'], RegaliaCatalog::PIECE_GROUPS, $key);
            $this->assertNotEmpty($piece['sets'], $key);
            foreach ($piece['sets'] as $i => $set) {
                foreach ($set as $measure) {
                    $this->assertArrayHasKey($measure, RegaliaCatalog::MEASURES, $key);
                    $usedMeasures[$measure] = true;
                }
                foreach ($piece['sets'] as $j => $other) {
                    if ($i !== $j && $other !== []) {
                        $this->assertNotSame([], array_diff($other, $set), "{$key}: a set contains another");
                    }
                }
            }
            foreach ($piece['nice'] ?? [] as $measure) {
                $this->assertArrayHasKey($measure, RegaliaCatalog::MEASURES, $key);
                $usedMeasures[$measure] = true;
                foreach ($piece['sets'] as $set) {
                    $this->assertNotContains($measure, $set, "{$key}: nice-to-have repeats a set member");
                }
            }
            foreach ($piece['choices'] ?? [] as $choice) {
                $this->assertArrayHasKey($choice, RegaliaCatalog::CHOICES, $key);
                $usedChoices[$choice] = true;
            }
        }
        $this->assertSame([], array_diff(array_keys(RegaliaCatalog::MEASURES), array_keys($usedMeasures)), 'unused measurement');
        $this->assertSame([], array_diff(array_keys(RegaliaCatalog::CHOICES), array_keys($usedChoices)), 'unused choice');
        foreach (RegaliaCatalog::CHOICES as $key => $choice) {
            $this->assertArrayNotHasKey('any', $choice['options'], $key);
        }
        foreach (RegaliaCatalog::MEASURES as $key => $measure) {
            $this->assertNotSame('', $measure['short'] ?? '', $key);
        }
    }

    public function testFieldKeys(): void
    {
        $fields = RegaliaCatalog::fields();
        $this->assertSame(
            array_merge(
                array_keys(RegaliaCatalog::MEASURES),
                array_keys(RegaliaCatalog::CHOICES),
                ['fav_colors', 'avoid_colors', 'avoid_materials', 'general_notes']
            ),
            array_keys($fields)
        );
        foreach ($fields as $key => $field) {
            $this->assertLessThanOrEqual(40, strlen($key), $key);
            $this->assertContains($field['kind'], ['length', 'choice', 'multi', 'text'], $key);
        }
        $this->assertSame(5, $fields['fav_colors']['max']);
        $this->assertSame(500, $fields['general_notes']['max']);
        $this->assertSame('Notes for makers', $fields['general_notes']['label']);
        $this->assertSame('yellow', array_search('Yellow or gold', $fields['avoid_colors']['options'], true));
    }

    public function testFieldsForPieces(): void
    {
        $keys = RegaliaCatalog::fieldsFor(['belt', 'nope']);
        foreach (['belt_line', 'waist', 'belt_sits', 'belt_width', 'belt_closure', 'fav_colors', 'avoid_materials', 'general_notes'] as $k) {
            $this->assertContains($k, $keys);
        }
        foreach (['chest', 'head', 'sash_loop', 'metal'] as $k) {
            $this->assertNotContains($k, $keys);
        }
        $this->assertSame(['fav_colors', 'avoid_colors', 'avoid_materials', 'general_notes'], RegaliaCatalog::fieldsFor(['nope']));
    }

    public function testPieceNamesAndOptions(): void
    {
        $this->assertSame('Hood', RegaliaCatalog::pieceName('hood'));
        $this->assertSame('Circlet', RegaliaCatalog::pieceName('circlet'));
        $this->assertSame('Pin', RegaliaCatalog::pieceName('brooch'));
        $this->assertSame('Regalia', RegaliaCatalog::pieceName('other'));
        $this->assertSame('Lantern', RegaliaCatalog::pieceName('other', 'Lantern'));
        $this->assertSame('retired', RegaliaCatalog::pieceName('retired'));

        $options = RegaliaCatalog::pieceOptions();
        $this->assertSame(array_values(RegaliaCatalog::PIECE_GROUPS), array_keys($options));
        $this->assertSame('Hood or cowl', $options['Hoods and mantles']['hood']);
        $this->assertCount(33, array_merge(...array_values($options)));
    }

    public function testReadinessStates(): void
    {
        $this->assertSame('fits_anyone', RegaliaCatalog::readiness('favor', [])['State']);
        $this->assertSame('ready', RegaliaCatalog::readiness('circlet', ['head'])['State']);
        $r = RegaliaCatalog::readiness('hood', ['head']);
        $this->assertSame(['missing', ['hood_drape']], [$r['State'], $r['Missing']]);
        $this->assertSame(['neck', 'shoulder_round'], $r['Nice']);
    }

    public function testATieGoesToTheEarlierSetAndALaterSetAddsTheFirstsGapToNice(): void
    {
        $tie = RegaliaCatalog::readiness('belt', []);
        $this->assertSame(['belt_line'], $tie['Missing']);

        $later = RegaliaCatalog::readiness('belt', ['waist']);
        $this->assertSame('ready', $later['State']);
        $this->assertSame(['waist'], $later['Set']);
        $this->assertSame(['belt_line'], $later['Nice']);
    }

    public function testUnknownPieceThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RegaliaCatalog::readiness('surplice', []);
    }

    public function testNextMeasureOrderAndReadyCounts(): void
    {
        $have = [];
        $order = [];
        $counts = [];
        for ($i = 0; $i < 11; $i++) {
            $next = RegaliaCatalog::nextMeasure($have);
            $this->assertNotNull($next);
            $have[] = $next;
            $order[] = RegaliaCatalog::numberOf($next);
            $ready = 0;
            foreach (array_keys(RegaliaCatalog::PIECES) as $piece) {
                $ready += RegaliaCatalog::readiness($piece, $have)['State'] === 'ready' ? 1 : 0;
            }
            $counts[] = $ready;
        }
        $this->assertSame([1, 3, 11, 10, 4, 14, 13, 7, 9, 15, 16], $order);
        $this->assertSame([5, 6, 8, 10, 11, 13, 14, 15, 16, 17, 19], $counts);
        $this->assertNull(RegaliaCatalog::nextMeasure(array_keys(RegaliaCatalog::MEASURES)));
    }

    public function testClosedGarbNeedsTheHips(): void
    {
        $noHips = ['chest', 'shoulder_knee', 'shoulder_floor', 'head', 'sleeve', 'upper_arm', 'hand_round'];
        foreach (['surcoat', 'tunic', 'robe'] as $piece) {
            $this->assertSame(['hip'], RegaliaCatalog::readiness($piece, $noHips)['Missing'], $piece);
        }
        $this->assertSame('ready', RegaliaCatalog::readiness('tabard', ['chest', 'shoulder_knee', 'head'])['State']);
        $this->assertSame('ready', RegaliaCatalog::readiness('tabard', ['shoulder_width', 'shoulder_knee', 'head'])['State']);

        $noArm = ['chest', 'hip', 'shoulder_knee', 'shoulder_floor', 'head', 'sleeve', 'hand_round'];
        foreach (['tunic', 'robe'] as $piece) {
            $this->assertSame(['upper_arm'], RegaliaCatalog::readiness($piece, $noArm)['Missing'], $piece);
        }
    }

    public function testAwardDefaults(): void
    {
        $defaults = static function (array $award, int $catalogId = 0): array {
            return RegaliaCatalog::defaultsFor(Award::OptionGroupLabelFor($award, []), $catalogId)['Pieces'];
        };
        $title = static fn (int $class, string $name): array => ['AwardName' => $name, 'IsTitle' => 1, 'TitleClass' => $class, 'Peerage' => ''];

        $this->assertSame(['sash'], $defaults(['AwardName' => 'Paragon Healer', 'Peerage' => 'Paragon']));
        $this->assertSame(['hood'], $defaults(['AwardName' => 'Warlord', 'Peerage' => 'Master']));
        $this->assertSame(['hood'], $defaults($title(10, 'Battlemaster')));
        $this->assertSame(['circlet'], $defaults($title(30, 'Baron')));
        $this->assertSame(['circlet'], $defaults($title(30, 'Keeper of the Keys')));
        $this->assertSame(['belt'], $defaults(['AwardName' => 'Knight of the Crown', 'Peerage' => 'Knight']));
        $this->assertSame([], $defaults(['AwardName' => 'Order of the Crown', 'IsLadder' => 1]));
        $this->assertSame(['belt'], $defaults(['AwardName' => 'Squire of the Household', 'Peerage' => 'Squire']));
        $this->assertSame(['circlet'], $defaults(['AwardName' => 'Defender']));
        $this->assertSame(['hood'], $defaults(['AwardName' => 'Master'], 226));
        $this->assertSame(['hood'], $defaults(['AwardName' => 'Master of the Lists'], 226));
        $this->assertSame([], $defaults(['AwardName' => 'Weaponmaster'], 36));
        $this->assertSame([], $defaults(['AwardName' => 'Dragonmaster'], 207));
        $this->assertSame(['coronet', 'medallion'], RegaliaCatalog::defaultsFor('Noble Titles')['Also']);
        $this->assertSame(['Pieces' => [], 'Also' => []], RegaliaCatalog::defaultsFor('Other'));
    }

    public function testSecondLook(): void
    {
        $in = static fn (string $raw, string $unit): ?int => RegaliaLength::parse($raw, $unit);
        $this->assertNull(RegaliaCatalog::secondLook('head', $in('22 1/2', 'in'), 'in'));
        $this->assertSame('unit', RegaliaCatalog::secondLook('head', $in('57', 'in'), 'in'));
        $this->assertSame('unit', RegaliaCatalog::secondLook('head', $in('22', 'cm'), 'cm'));
        $this->assertSame('range', RegaliaCatalog::secondLook('head', $in('230', 'in'), 'in'));
    }
}
