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

        if ($this->itemConstant('TYPES') !== null) {
            $php = $this->itemConstant('TYPES');
            $phpKeys = array_is_list($php) ? $php : array_keys($php);
            $this->assertSame($this->jsObjectKeys($js, 'TYPES'), $phpKeys, 'TYPES');
            $checked++;
        }

        // planner-design §4.1: POST_STATUSES and TASK_STATUSES both end in the
        // shared `skipped`; the JS STATUS table lists post, then task, then
        // skipped (family 'both'). Compare as sets, then each JS family.
        $post = $this->itemConstant('POST_STATUSES');
        $task = $this->itemConstant('TASK_STATUSES');
        if ($post !== null && $task !== null) {
            $jsStatus = $this->jsStatusFamilies($js);
            $phpAll = array_values(array_unique(array_merge($post, $task)));
            $jsAll = array_keys($jsStatus);
            sort($phpAll);
            sort($jsAll);
            $this->assertSame($jsAll, $phpAll, 'STATUS keys = POST_STATUSES ∪ TASK_STATUSES');
            foreach ($jsStatus as $key => $s) {
                $expected = in_array($key, $post, true)
                    ? (in_array($key, $task, true) ? 'both' : 'post')
                    : 'task';
                $this->assertSame($expected, $s['family'], 'STATUS.' . $key . '.family');
            }
            $open = $this->itemConstant('OPEN');
            if ($open !== null) {
                $jsOpen = array_keys(array_filter($jsStatus, static fn (array $s): bool => $s['open']));
                $phpOpen = array_values($open);
                sort($jsOpen);
                sort($phpOpen);
                $this->assertSame($jsOpen, $phpOpen, 'STATUS.open = ImpPlanItem::OPEN');
            }
            $checked++;
        } elseif ($post !== null || $task !== null) {
            $this->fail('ImpPlanItem defines only one of POST_STATUSES / TASK_STATUSES.');
        }

        if ($checked === 0) {
            $this->markTestSkipped('ImpPlanItem::TYPES / POST_STATUSES / TASK_STATUSES are not built yet.');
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

    /** @return array<mixed>|null ImpPlanItem::$name, or null while it is not built */
    private function itemConstant(string $name): ?array
    {
        if (!class_exists('ImpPlanItem') || !defined('ImpPlanItem::' . $name)) {
            return null;
        }
        $v = constant('ImpPlanItem::' . $name);
        $this->assertIsArray($v, 'ImpPlanItem::' . $name);
        return $v;
    }

    /** @return array<string, array{family: string, open: bool}> each `var STATUS` entry's family and open flag, in order */
    private function jsStatusFamilies(string $js): array
    {
        $this->assertSame(1, preg_match('/var STATUS = \{(.*?)\n    \};/s', $js, $m), 'STATUS in imp-plan-core.js');
        preg_match_all(
            "/^\\s{8}([a-z_]+):\\s*\\{[^}]*?family:\\s*'([a-z]+)'[^}]*?open:\\s*(true|false)[^}]*\\}/m",
            $m[1],
            $rows,
            PREG_SET_ORDER
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r[1]] = ['family' => $r[2], 'open' => $r[3] === 'true'];
        }
        $this->assertSame($this->jsObjectKeys($js, 'STATUS'), array_keys($out), 'every STATUS entry has family and open');
        return $out;
    }

    /** @return list<string> the top-level keys of `var NAME = { ... };` */
    private function jsObjectKeys(string $js, string $name): array
    {
        $this->assertSame(1, preg_match('/var ' . $name . ' = \{(.*?)\n    \};/s', $js, $m), $name . ' in imp-plan-core.js');
        preg_match_all('/^\s{8}([a-z_]+):\s*\{/m', $m[1], $keys);
        return $keys[1];
    }
}
