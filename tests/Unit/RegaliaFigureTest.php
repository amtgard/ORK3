<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'template/revised-frontend/_regalia_figure.tpl';

/** The measuring drawings (_regalia_figure.tpl). Geometry only; how they look is checked in a browser. */
final class RegaliaFigureTest extends TestCase
{
    public function testEveryMeasurementIsDrawnOnEverySilhouette(): void
    {
        foreach (array_keys(RegaliaCatalog::SILHOUETTES) as $shape) {
            $svg = $this->parse(rg_figure(array_keys(RegaliaCatalog::MEASURES), $shape, []));
            $drawn = [];
            foreach ($svg->xpath('//svg') as $view) {
                foreach ($view->xpath('.//g[@data-line]') as $line) {
                    $key = (string) $line['data-line'];
                    $drawn[$key] = (string) $view['data-view'];
                    $this->assertNotEmpty($line->xpath('.//path'), "{$shape} {$key}");
                    $this->assertSame((string) RegaliaCatalog::numberOf($key), (string) $view->xpath(".//g[@data-dot='{$key}']//text")[0]);
                }
            }
            $views = array_map(static fn (array $m): string => $m['view'], RegaliaCatalog::MEASURES);
            ksort($drawn);
            ksort($views);
            $this->assertSame($views, $drawn, $shape);
        }
    }

    public function testDrawsOnlyTheLinesAskedForAndIsHiddenFromScreenReaders(): void
    {
        $svg = $this->parse(rg_figure(['head', 'below_knee', 'not_a_measurement'], 'curved', []));
        $this->assertSame(['head_front', 'leg'], array_map('strval', $svg->xpath('//svg/@data-view')));
        $this->assertSame(['head', 'below_knee'], array_map('strval', $svg->xpath('//g/@data-line')));
        $this->assertSame(['true', 'true'], array_map('strval', $svg->xpath('//svg/@aria-hidden')));
        $this->assertSame('', rg_figure([], 'curved', []));
    }

    /** The sash starts on the player's left shoulder (the right of the drawing) unless they chose the right. */
    public function testTheSashFollowsTheChosenShoulder(): void
    {
        $badge = function (array $choices): float {
            $g = $this->parse(rg_figure(['sash_loop'], 'straight', $choices));
            preg_match('/translate\(([\d.]+)/', (string) $g->xpath('//g[@data-dot]')[0]['transform'], $m);

            return (float) $m[1];
        };
        $flip = fn (array $choices): string => (string) ($this->parse(rg_figure(['sash_loop'], 'straight', $choices))->xpath('//g[@class="rg-paths"]')[0]['transform'] ?? '');

        $this->assertSame('', $flip([]));
        $this->assertSame('', $flip(['sash_side' => 'left']));
        $this->assertSame('matrix(-1 0 0 1 120 0)', $flip(['sash_side' => 'right']));
        $this->assertEqualsWithDelta(120.0, $badge([]) + $badge(['sash_side' => 'right']), 0.02);
    }

    /** Every line, badge included, stays inside its drawing, and inside its own close-up. */
    public function testBadgesStayInsideTheDrawingAndTheCloseUp(): void
    {
        foreach (array_keys(RegaliaCatalog::SILHOUETTES) as $shape) {
            $svg = $this->parse(rg_figure(array_keys(RegaliaCatalog::MEASURES), $shape, []));
            foreach ($svg->xpath('//svg') as $view) {
                foreach ($view->xpath('.//g[@data-line]') as $line) {
                    preg_match('/translate\(([\d.-]+) ([\d.-]+)\)/', (string) $view->xpath(".//g[@data-dot='{$line['data-line']}']")[0]['transform'], $at);
                    foreach ([(string) $view['data-full'], (string) $line['data-crop']] as $box) {
                        [$x, $y, $w, $h] = array_map('floatval', explode(' ', $box));
                        $where = "{$shape} {$line['data-line']} in {$box}";
                        $this->assertTrue((float) $at[1] >= $x && (float) $at[1] <= $x + $w, $where);
                        $this->assertTrue((float) $at[2] >= $y && (float) $at[2] <= $y + $h, $where);
                    }
                }
            }
        }
    }

    /** On a sheet every line can be drawn at once, so no number may cover another. */
    public function testBadgesDoNotCoverEachOther(): void
    {
        foreach (array_keys(RegaliaCatalog::SILHOUETTES) as $shape) {
            foreach (['left', 'right'] as $side) {
                $svg = $this->parse(rg_figure(array_keys(RegaliaCatalog::MEASURES), $shape, ['sash_side' => $side]));
                foreach ($svg->xpath('//svg') as $view) {
                    preg_match('/--rg-k:([\d.]+)/', (string) $view['style'], $k);
                    $at = [];
                    foreach ($view->xpath('.//g[@data-line]') as $line) {
                        preg_match('/translate\(([\d.-]+) ([\d.-]+)\)/', (string) $view->xpath(".//g[@data-dot='{$line['data-line']}']")[0]['transform'], $m);
                        foreach ($at as $other => [$x, $y]) {
                            $this->assertGreaterThan(18 * (float) $k[1], hypot($x - (float) $m[1], $y - (float) $m[2]), "{$shape} {$side}: {$other} and {$line['data-line']}");
                        }
                        $at[(string) $line['data-line']] = [(float) $m[1], (float) $m[2]];
                    }
                }
            }
        }
    }

    private function parse(string $html): SimpleXMLElement
    {
        $xml = simplexml_load_string('<div>' . $html . '</div>');
        $this->assertNotFalse($xml, 'well-formed');

        return $xml;
    }
}
