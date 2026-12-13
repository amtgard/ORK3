<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * V-08 / V-09: the v1 reference and the migration guide. Model rules (what may be listed),
 * the two Markdown sources, the rendered templates (both themes are by inspection: only
 * var(--ork-*) tokens and html[data-theme="dark"] overrides), and the acceptance check that
 * every v1 call of catalog section 21 appears in the rendered migration table with its own
 * field-difference table. No database: traffic is injected.
 */
final class ApiDocsPagesTest extends TestCase
{
    private const CATALOG = DIR_BASENAME . 'docs/api-v2/plan/01-resource-catalog.md';

    private static function model(): Model_ApiDocs
    {
        require_once DIR_UI . 'model/model.ApiDocs.php';
        return (new ReflectionClass(Model_ApiDocs::class))->newInstanceWithoutConstructor();
    }

    /** @return list<string> every "Class/Method" named in catalog section 21 (wildcards expanded from the map) */
    private static function section21(): array
    {
        $cat = (string)file_get_contents(self::CATALOG);
        $sec = explode("\n## ", explode('## 21.', $cat)[1])[0];
        $map = json_decode((string)file_get_contents(DIR_SERVICE . 'Api/generated/v1-map.json'), true);
        $out = [];
        foreach (explode("\n", $sec) as $line) {
            if (strncmp($line, '| ', 2) !== 0 || strncmp($line, '| v1 call', 9) === 0 || strncmp($line, '|---', 4) === 0) {
                continue;
            }
            $cell = trim(explode('|', $line)[1]);
            // "(and SearchService/Kingdom, Park, Unit)": the parenthetical lists more calls of the same row.
            if (preg_match('/\(and ([^)]*)\)/', $cell, $pm)) {
                $cell = trim(str_replace($pm[0], '', $cell)) . ', ' . $pm[1];
            }
            $base = '';
            foreach (explode(',', $cell) as $c) {
                $c = trim($c);
                if (strpos($c, '/') === false) {
                    $c = explode('/', $base)[0] . '/' . $c;
                }
                $base = $c;
                if (substr($c, -2) === '/*') {
                    foreach (array_keys($map) as $k) {
                        if (strncmp($k, substr($c, 0, -1), strlen($c) - 1) === 0) {
                            $out[] = $k;
                        }
                    }
                } else {
                    $out[] = $c;
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** @return array{html:string,toc:array} */
    private static function migration(): array
    {
        return self::model()->guide('migration');
    }

    private function render(string $template, array $vars): string
    {
        extract($vars);
        ob_start();
        include DIR_UI . 'template/revised-frontend/' . $template;
        return (string)ob_get_clean();
    }

    public function testCatalogSection21IsParsed(): void
    {
        $m = self::section21();
        $this->assertGreaterThan(40, count($m));
        $this->assertContains('Authorization/Authorize', $m);
        $this->assertContains('IdpIntegration/ValidateClaimOrkCode', $m);
        $this->assertContains('Weather/GetForecastForPark', $m);
    }

    public function testEverySection21MethodIsInTheRenderedTableWithItsOwnFieldTable(): void
    {
        $g = self::migration();
        $this->assertSame('', $g['error'] ?? '');
        $html = $g['html'];
        $callTable = explode('<h3 id="', $html, 2)[0];
        $this->assertStringContainsString('<th>v1 call</th>', $callTable);
        foreach (self::section21() as $method) {
            $anchor = Model_ApiDocs::anchor($method);
            // in the "every v1 call" table: a row whose first cell links to the section
            $this->assertStringContainsString('<a href="#' . $anchor . '">' . $method . '</a>', $callTable, "$method is in the call table");
            // its own section with a field-difference table (a table follows the heading, before the next one)
            $this->assertMatchesRegularExpression('#<h3 id="' . preg_quote($anchor, '#') . '">#', $html, "$method has a section");
            $part = explode('<h3 id="' . $anchor . '">', $html, 2)[1];
            $part = preg_split('#<h3 id="#', $part, 2)[0];
            $this->assertStringContainsString('<table>', $part, "$method has a field-difference table");
            $this->assertStringContainsString('v1 field', $part, "$method table compares v1 fields");
        }
    }

    public function testMethodAnchorsMatchTheDeprecationHeaderFormat(): void
    {
        require_once DIR_SYSTEM . 'lib/system/class.V1Deprecation.php';
        $src = (string)file_get_contents(DIR_SYSTEM . 'lib/system/class.V1Deprecation.php');
        $this->assertStringContainsString("strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', \$key))", $src);
        $this->assertSame('player-getplayer', Model_ApiDocs::anchor('Player/GetPlayer'));
        $this->assertSame('searchservice-player', Model_ApiDocs::anchor('SearchService/Player'));
    }

    public function testMigrationGuideCoversTheRequiredTopics(): void
    {
        $html = self::migration()['html'];
        foreach (['rotates', 'GET /me', 'Idempotency-Key', 'issued by an ORK administrator', 'confirmation', 'offset-free', 'UTC', 'No retirement date has been set', 'problem+json', 'Retry-After', 'ORK login', 'Suspended players'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringNotContainsString('Sunset:', $html);
    }

    public function testLegacyGuideRendersAndMentionsNoSunset(): void
    {
        $g = self::model()->guide('legacy');
        $this->assertSame('', $g['error']);
        $text = strip_tags($g['html']);
        foreach (['ClassCode', 'numeric checking', 'Deprecation: @', 'No Sunset header is sent', 'No retirement date has been set'] as $needle) {
            $this->assertStringContainsString($needle, $text, $needle);
        }
    }

    public function testGuideRejectsAnUnknownPage(): void
    {
        $g = self::model()->guide('../../etc/passwd');
        $this->assertSame('', $g['html']);
        $this->assertNotSame('', $g['error']);
    }

    public function testLegacyRowsListMapAndTrafficOnly(): void
    {
        $m = self::model();
        $rows = $m->legacy_rows(['Kingdom/GetKingdoms', 'Player/NoSuchMethodXyz', 'Search/Nope'], ['player-getplayer']);
        $by = array_column($rows, null, 'method');
        $this->assertArrayHasKey('Player/GetPlayer', $by, 'a method with a successor is listed');
        $this->assertSame('player-getplayer', $by['Player/GetPlayer']['section']);
        $this->assertFalse($by['Player/GetPlayer']['traffic']);
        $this->assertTrue($by['Kingdom/GetKingdoms']['traffic']);
        $this->assertSame('GET /kingdoms', $by['Kingdom/GetKingdoms']['successors'][0]['label']);
        $this->assertArrayNotHasKey('Player/NoSuchMethodXyz', $by, 'traffic for a method that is not callable is not listed');
        $this->assertArrayHasKey('Search/Nope', $by, 'a JSONService action with traffic is listed');
        $this->assertSame([], $by['Search/Nope']['successors']);
        $this->assertSame('', $by['Kingdom/GetKingdoms']['section'] ?? '', 'no section when the guide has none');
    }

    public function testFrozenBridgeMethodWithTrafficButNoSuccessorIsListedByNameOnly(): void
    {
        $frozen = include DIR_SERVICE . 'Json/v1-methods.frozen.php';
        $map = json_decode((string)file_get_contents(DIR_SERVICE . 'Api/generated/v1-map.json'), true);
        $lcMap = array_change_key_case($map);
        $target = null;
        foreach ($frozen['methods'] as $lc) {
            if (!isset($lcMap[$lc]) && strpos($lc, '/') !== false) {
                $target = $lc;
                break;
            }
        }
        $this->assertNotNull($target, 'the frozen list has a method with no successor');
        [$cls, $meth] = explode('/', $target);
        $name = ucfirst($cls) . '/' . ucfirst($meth);
        $rows = array_column(self::model()->legacy_rows([$name]), null, 'method');
        $this->assertArrayHasKey($name, $rows);
        $this->assertSame([], $rows[$name]['successors']);
        $this->assertSame('', $rows[$name]['section']);
    }

    public function testAdminOnlySuccessorsAreNotListed(): void
    {
        $map = json_decode((string)file_get_contents(DIR_SERVICE . 'Api/generated/v1-map.json'), true);
        $this->assertArrayHasKey('Administration/GetGlobalAdminGrants', $map);
        $by = array_column(self::model()->legacy_rows([]), null, 'method');
        $this->assertArrayNotHasKey('Administration/GetGlobalAdminGrants', $by);
        $mapped = array_column(self::model()->mapping_rows(), null, 'method');
        $this->assertArrayNotHasKey('Administration/GetGlobalAdminGrants', $mapped);
        foreach ($mapped as $row) {
            foreach ($row['successors'] as $s) {
                $this->assertStringNotContainsString('/admin', $s['label']);
            }
        }
    }

    /**
     * V-12: v1-map.json also names domain, model and AJAX methods (x-ork-replaces) that were never
     * v1 endpoints (e.g. Court/StageAward). Neither list calls them v1 methods.
     */
    public function testOnlyMethodsCallableOnV1AreListed(): void
    {
        $map = json_decode((string)file_get_contents(DIR_SERVICE . 'Api/generated/v1-map.json'), true);
        $this->assertArrayHasKey('Court/StageAward', $map, 'fixture: a mapped method that is not a v1 endpoint');
        $frozen = array_flip((include DIR_SERVICE . 'Json/v1-methods.frozen.php')['methods']);
        $m = self::model();
        foreach (['legacy' => $m->legacy_rows([]), 'mapping' => $m->mapping_rows()] as $list => $rows) {
            $this->assertNotSame([], $rows, $list);
            foreach ($rows as $row) {
                $callable = isset($frozen[strtolower($row['method'])])
                    || preg_match('#^(Search|Live|Weather|EraPhoenice)/#', $row['method']) === 1;
                $this->assertTrue($callable, "$list list names {$row['method']}, which is not a v1 endpoint");
            }
        }
    }

    public function testMultiOperationMethodListsEverySuccessor(): void
    {
        $by = array_column(self::model()->mapping_rows(), null, 'method');
        $labels = array_column($by['Attendance/AddAttendance']['successors'], 'label');
        $this->assertContains('POST /attendance', $labels);
        $this->assertGreaterThanOrEqual(2, count($labels));
    }

    public function testMigrationAnchorsComeFromTheGuideHeadings(): void
    {
        $a = self::model()->migration_anchors();
        $this->assertContains('authorization-authorize', $a);
        $this->assertContains('player-getplayer', $a);
    }

    public function testLegacyTemplateRendersBannerPillsAndNoParameterDetail(): void
    {
        $rows = [
            ['method' => 'Player/GetPlayer', 'successors' => [['label' => 'GET /players/{player_id}', 'operation' => 'getPlayer']], 'traffic' => true, 'section' => 'player-getplayer'],
            ['method' => 'Zork/Hidden', 'successors' => [], 'traffic' => true, 'section' => ''],
        ];
        $html = $this->render('ApiDocs_legacy.tpl', [
            'GuideHtml' => '<h1>x</h1><h2 id="a">A</h2><p>t</p>', 'GuideToc' => [['id' => 'a', 'text' => 'A', 'level' => 2]],
            'GuideUpdated' => 1700000000, 'Error' => '', 'Deprecation' => ['configured' => true, 'at' => 1796515200], 'Methods' => $rows,
        ]);
        $this->assertStringContainsString('API v1 is deprecated', $html);
        $this->assertStringContainsString('No retirement date has been set', $html);
        $this->assertStringContainsString('December 6, 2026', $html);
        $this->assertStringNotContainsString('Sunset', $html);
        $this->assertStringContainsString('ad-pill-dep', $html);
        $this->assertStringContainsString('data-tip=', $html);
        $this->assertStringNotContainsString(' title="', $html);
        $this->assertStringContainsString('GET /players/{player_id}', $html);
        $this->assertStringContainsString('ApiDocs/migration#player-getplayer', $html);
        $this->assertStringContainsString('No v2 replacement yet', $html);
        $this->assertStringContainsString('html[data-theme="dark"]', $html);
        $this->assertStringContainsString("targets: ['ad-col-guide']", $html);
        $this->assertLocalScriptsOnly($html);
        $this->assertSame(0, preg_match('#(?:alert|confirm|prompt)\(#', $html));
        // the no-successor row carries nothing but its name
        $this->assertSame(1, preg_match('#<tr>\s*<td><code>Zork/Hidden</code></td>(.*?)</tr>#s', $html, $m));
        $this->assertStringNotContainsString('<a ', $m[1]);
    }

    public function testBannerOmitsTheDateWhenNoneIsConfigured(): void
    {
        $html = $this->render('ApiDocs_legacy.tpl', ['GuideHtml' => '', 'GuideToc' => [], 'Error' => '', 'Deprecation' => ['configured' => false, 'at' => null], 'Methods' => []]);
        $this->assertStringNotContainsString('marked deprecated on', $html);
        $this->assertStringContainsString('No retirement date has been set', $html);
    }

    public function testMigrationTemplateRendersMappingWithSectionLinksAndRowAnchors(): void
    {
        $rows = [
            ['method' => 'Player/GetPlayer', 'successors' => [['label' => 'GET /players/{player_id}', 'operation' => 'getPlayer']], 'section' => 'player-getplayer'],
            ['method' => 'Attendance/GetClasses', 'successors' => [['label' => 'GET /attendance/classes', 'operation' => 'listAttendanceClasses']], 'section' => ''],
        ];
        $html = $this->render('ApiDocs_migration.tpl', [
            'GuideHtml' => '<h2 id="a">A</h2>', 'GuideToc' => [['id' => 'a', 'text' => 'A', 'level' => 2]], 'Error' => '',
            'Deprecation' => ['configured' => false, 'at' => null], 'Mapping' => $rows,
        ]);
        $this->assertStringContainsString('id="full-mapping"', $html);
        $this->assertStringContainsString('<tr data-anchor="attendance-getclasses" id="attendance-getclasses">', $html, 'a method without a section is its own anchor');
        $this->assertStringContainsString('<tr data-anchor="player-getplayer">', $html);
        $this->assertStringContainsString('href="#player-getplayer"', $html);
        $this->assertLocalScriptsOnly($html);
    }

    /** Spec U18: every script and stylesheet comes from this site's own template directory. */
    private function assertLocalScriptsOnly(string $html): void
    {
        preg_match_all('#<(?:script|link)[^>]+(?:src|href)="(https?://[^"]+)"#i', $html, $m);
        foreach ($m[1] as $url) {
            $this->assertStringStartsWith(HTTP_TEMPLATE, $url, 'asset is served from the site, not a third party');
        }
    }

    public function testTemplatesUseOnlyThemeTokensForColour(): void
    {
        foreach (['ApiDocs_legacy.tpl', 'ApiDocs_migration.tpl', '_ApiDocs_guide.tpl'] as $f) {
            $src = (string)file_get_contents(DIR_UI . 'template/revised-frontend/' . $f);
            // no hard-coded background without a dark-mode counterpart: every literal hex is either a
            // tooltip surface, the shared accent (both have a dark rule) or inside rgba() animation
            $stripped = preg_replace('/var\(--[a-z0-9-]+\)/i', '', $src);
            preg_match_all('/(?:background|color)\s*:\s*(#[0-9a-f]{3,6})/i', $stripped, $m);
            foreach ($m[1] as $hex) {
                $this->assertContains(strtolower($hex), ['#2b6cb0', '#1a202c', '#fff'], "$f uses an unexpected literal colour $hex");
            }
            $this->assertStringNotContainsString('cdn.', $src);
        }
    }
}
