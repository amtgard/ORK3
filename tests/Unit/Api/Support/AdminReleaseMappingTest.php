<?php

declare(strict_types=1);

use Ork\Api\V2\Support\AdminReleaseMapping;
use PHPUnit\Framework\TestCase;

/**
 * Wave 3D review T-1: the release-utilization tree is cut to its schema's maxItems, so a tile that lists more than 500
 * links (or any other list past its cap) still answers on-spec.
 */
final class AdminReleaseMappingTest extends TestCase
{
    public function testEveryListIsCutToItsSchemaCapAndAnOverfullTileSaysSo(): void
    {
        $links = array_map(static fn (int $i): array => ['label' => "L$i", 'route' => "Player/profile/$i"], range(1, 612));
        $points = range(1, 700);
        $small = ['key' => 'k', 'title' => 't'];
        $wide = $small + [
            'kpis' => array_fill(0, 51, ['label' => 'k', 'value' => 1]),
            'charts' => array_merge(
                [['id' => 'c', 'type' => 'bar', 'title' => 'c', 'categories' => $points, 'data' => $points,
                    'series' => array_merge([['name' => 's', 'data' => $points]], array_fill(0, 20, ['name' => 's', 'data' => []]))]],
                array_fill(0, 21, ['id' => 'c', 'type' => 'bar', 'title' => 'c'])
            ),
            'links' => array_merge([['title' => 'big', 'items' => $links], ['title' => 'small', 'items' => array_slice($links, 0, 3)]], array_fill(0, 25, ['title' => 'x', 'items' => []])),
        ];
        $tree = [
            'generated_at' => '2026-12-06 10:00:00',
            'releases' => array_merge(
                [['version' => '1', 'name' => 'R', 'date' => '2026-01-01', 'features' => array_merge([$wide], array_fill(0, 54, $small))]],
                array_fill(0, 59, ['version' => '0', 'name' => 'R'])
            ),
        ];
        $m = AdminReleaseMapping::map($tree);
        $this->assertCount(50, $m['releases']);
        $f = $m['releases'][0]['features'];
        $this->assertCount(50, $f);
        $this->assertCount(50, $f[0]['kpis']);
        $this->assertCount(20, $f[0]['charts']);
        $this->assertCount(500, $f[0]['charts'][0]['categories']);
        $this->assertCount(500, $f[0]['charts'][0]['data']);
        $this->assertCount(20, $f[0]['charts'][0]['series']);
        $this->assertCount(500, $f[0]['charts'][0]['series'][0]['data']);
        $this->assertCount(20, $f[0]['links']);
        $big = $f[0]['links'][0];
        $this->assertCount(500, $big['items']);
        $this->assertTrue($big['truncated']);
        $this->assertSame('L1', $big['items'][0]['label'], 'the first links are kept, in order');
        $this->assertSame('L500', $big['items'][499]['label']);
        $this->assertFalse($f[0]['links'][1]['truncated']);
        $this->assertCount(3, $f[0]['links'][1]['items']);
    }

    public function testExactly500LinksIsNotTruncated(): void
    {
        $links = array_map(static fn (int $i): array => ['label' => "L$i", 'route' => 'r'], range(1, 500));
        $m = AdminReleaseMapping::map(['releases' => [['features' => [['links' => [['title' => 't', 'items' => $links]]]]]]]);
        $tile = $m['releases'][0]['features'][0]['links'][0];
        $this->assertCount(500, $tile['items']);
        $this->assertFalse($tile['truncated']);
    }
}
