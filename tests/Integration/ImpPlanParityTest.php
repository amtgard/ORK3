<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Planner's PHP and JavaScript tables agree (planner-design §4.2, §12.2).
 * ImpPlanChannel::PLATFORMS is the source of truth; imp-plan-core.js carries
 * the same table as strict JSON between its PLATFORMS markers. SIZE_KEYS are
 * the keys of ImpCore.SIZES in imp-core.js, in order.
 */
final class ImpPlanParityTest extends TestCase
{
    private const PLAN_CORE = __DIR__ . '/../../orkui/template/revised-frontend/script/imp/imp-plan-core.js';
    private const IMP_CORE = __DIR__ . '/../../orkui/template/revised-frontend/script/imp/imp-core.js';

    public function testPlatformsEqualTheJsTable(): void
    {
        $this->assertSame($this->jsPlatforms(), ImpPlanChannel::PLATFORMS);
    }

    public function testSizeKeysEqualImpCoreSizes(): void
    {
        $this->assertSame($this->impCoreSizeKeys(), ImpPlanChannel::SIZE_KEYS);
    }

    public function testStatusAndTypeListsAgreeWhenThePhpSideExists(): void
    {
        $js = (string) file_get_contents(self::PLAN_CORE);
        $checked = 0;
        foreach (['TYPES', 'STATUS'] as $name) {
            if (!class_exists('ImpPlanItem') || !defined('ImpPlanItem::' . $name)) {
                continue;
            }
            $php = constant('ImpPlanItem::' . $name);
            $phpKeys = array_is_list($php) ? $php : array_keys($php);
            $this->assertSame($this->jsObjectKeys($js, $name), $phpKeys, $name);
            $checked++;
        }
        if ($checked === 0) {
            $this->markTestSkipped('ImpPlanItem::TYPES / STATUS are not built yet.');
        }
    }

    public function testTheJsBlockIsStrictJson(): void
    {
        $platforms = $this->jsPlatforms();
        $this->assertCount(13, $platforms);
        foreach ($platforms as $key => $p) {
            $this->assertSame(
                ['label', 'icon', 'limit', 'fold', 'hashtag_max', 'needs_image', 'default_size', 'feed', 'story', 'link_hint'],
                array_keys($p),
                $key
            );
        }
    }

    // -----------------------------------------------------------------------

    /** @return array<string, array<string, mixed>> the JSON between the PLATFORMS markers */
    private function jsPlatforms(): array
    {
        $js = (string) file_get_contents(self::PLAN_CORE);
        $ok = preg_match('#/\*\s*PLATFORMS:BEGIN\s*\*/(.*?)/\*\s*PLATFORMS:END\s*\*/#s', $js, $m);
        $this->assertSame(1, $ok, 'PLATFORMS markers in imp-plan-core.js');
        $decoded = json_decode($m[1], true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    /** @return list<string> the keys of `var SIZES = { ... };` in imp-core.js, in order */
    private function impCoreSizeKeys(): array
    {
        $js = (string) file_get_contents(self::IMP_CORE);
        $this->assertSame(1, preg_match('/var SIZES = \{(.*?)\n    \};/s', $js, $m), 'SIZES in imp-core.js');
        preg_match_all('/^\s{8}([a-z0-9_]+):\s*\{/m', $m[1], $keys);
        return $keys[1];
    }

    /** @return list<string> the top-level keys of `var NAME = { ... };` */
    private function jsObjectKeys(string $js, string $name): array
    {
        $this->assertSame(1, preg_match('/var ' . $name . ' = \{(.*?)\n    \};/s', $js, $m), $name . ' in imp-plan-core.js');
        preg_match_all('/^\s{8}([a-z_]+):\s*\{/m', $m[1], $keys);
        return $keys[1];
    }
}
