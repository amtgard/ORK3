<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * Maps the `ReleaseFeatureUtilization` tree to the `AdminReleaseUtilization` schema (plain arrays and scalars, so it can be
 * cached). Every list is cut to its schema's `maxItems` (the constants below), so the answer stays on-spec however large
 * the data grows; a link tile that was cut says so in `truncated` (wave 3D review T-1: a tile listing every row of a
 * table passed 500 links on a busy database). The tree is one cached report, not a paged list, so a cut is the answer.
 */
final class AdminReleaseMapping
{
    /** `maxItems` of `AdminReleaseUtilization.releases`. */
    public const MAX_RELEASES = 50;
    /** `maxItems` of `AdminRelease.features` and `AdminReleaseFeature.kpis`. */
    public const MAX_FEATURES = 50;
    public const MAX_KPIS = 50;
    /** `maxItems` of `AdminReleaseFeature.charts`, `.links` and `AdminReleaseChart.series`. */
    public const MAX_CHARTS = 20;
    public const MAX_TILES = 20;
    public const MAX_SERIES = 20;
    /** `maxItems` of a chart's `categories` and `data`, a series' `data` and a link tile's `items`. */
    public const MAX_POINTS = 500;
    public const MAX_LINKS = 500;

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    public static function map(array $r): array
    {
        $t = (array) ($r['totals'] ?? []);

        return [
            'generated_at' => Values::dateTime($r['generated_at'] ?? null),
            'totals' => [
                'active_players' => (int) ($t['active_players'] ?? 0),
                'players_with_design' => (int) ($t['players_with_design'] ?? 0),
                'active_recommendations' => (int) ($t['active_recommendations'] ?? 0),
            ],
            'releases' => array_map(static fn (array $rel): array => [
                'version' => (string) ($rel['version'] ?? ''),
                'name' => (string) ($rel['name'] ?? ''),
                'date' => Values::date($rel['date'] ?? null),
                'blurb' => Values::text($rel['blurb'] ?? null),
                'features' => array_map(self::feature(...), self::cap($rel['features'] ?? [], self::MAX_FEATURES)),
            ], self::cap($r['releases'] ?? [], self::MAX_RELEASES)),
        ];
    }

    /** @param array<string,mixed> $f @return array<string,mixed> */
    private static function feature(array $f): array
    {
        return [
            'key' => (string) ($f['key'] ?? ''),
            'title' => (string) ($f['title'] ?? ''),
            'description' => Values::text($f['description'] ?? null),
            'kpis' => array_map(self::kpi(...), self::cap($f['kpis'] ?? [], self::MAX_KPIS)),
            'charts' => array_map(self::chart(...), self::cap($f['charts'] ?? [], self::MAX_CHARTS)),
            'links' => array_map(static fn (array $tile): array => [
                'title' => (string) ($tile['title'] ?? ''),
                'items' => array_map(static fn (array $i): array => [
                    'label' => (string) ($i['label'] ?? ''),
                    'route' => (string) ($i['route'] ?? ''),
                    'sub' => Values::text($i['sub'] ?? null),
                ], self::cap($tile['items'] ?? [], self::MAX_LINKS)),
                'truncated' => count((array) ($tile['items'] ?? [])) > self::MAX_LINKS,
            ], self::cap($f['links'] ?? [], self::MAX_TILES)),
        ];
    }

    /** @param array<string,mixed> $k @return array<string,mixed> */
    private static function kpi(array $k): array
    {
        return [
            'label' => (string) ($k['label'] ?? ''),
            'value' => self::number($k['value'] ?? null),
            'denom' => isset($k['denom']) ? (int) $k['denom'] : null,
            'pct' => self::number($k['pct'] ?? null),
            'hint' => Values::text($k['hint'] ?? null),
            'delta' => Values::text($k['delta'] ?? null),
            'delta_dir' => (string) ($k['deltaDir'] ?? 'flat'),
            'pct_label' => Values::text($k['pctLabel'] ?? null),
            'suffix' => Values::text($k['suffix'] ?? null),
            'decimals' => isset($k['decimals']) ? (int) $k['decimals'] : null,
        ];
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private static function chart(array $c): array
    {
        return [
            'id' => (string) ($c['id'] ?? ''),
            'type' => (string) ($c['type'] ?? ''),
            'title' => (string) ($c['title'] ?? ''),
            'categories' => array_map('strval', self::cap($c['categories'] ?? [], self::MAX_POINTS)),
            'series' => array_map(static fn (array $s): array => [
                'name' => (string) ($s['name'] ?? ''),
                'data' => array_map(static fn ($v) => self::number($v) ?? 0, self::cap($s['data'] ?? [], self::MAX_POINTS)),
            ], self::cap($c['series'] ?? [], self::MAX_SERIES)),
            'data' => array_map(static fn ($v) => self::number($v) ?? 0, self::cap($c['data'] ?? [], self::MAX_POINTS)),
        ];
    }

    /** The first `$max` values of a list. @return list<mixed> */
    private static function cap(mixed $list, int $max): array
    {
        return array_slice(array_values((array) $list), 0, $max);
    }

    private static function number(mixed $v): int|float|null
    {
        return is_int($v) || is_float($v) ? $v : (is_numeric($v) ? $v + 0 : null);
    }
}
