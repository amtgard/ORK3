<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/** Maps the `ReleaseFeatureUtilization` tree to the `AdminReleaseUtilization` schema (plain arrays and scalars, so it can be cached). */
final class AdminReleaseMapping
{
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
                'features' => array_map(self::feature(...), array_values((array) ($rel['features'] ?? []))),
            ], array_values((array) ($r['releases'] ?? []))),
        ];
    }

    /** @param array<string,mixed> $f @return array<string,mixed> */
    private static function feature(array $f): array
    {
        return [
            'key' => (string) ($f['key'] ?? ''),
            'title' => (string) ($f['title'] ?? ''),
            'description' => Values::text($f['description'] ?? null),
            'kpis' => array_map(self::kpi(...), array_values((array) ($f['kpis'] ?? []))),
            'charts' => array_map(self::chart(...), array_values((array) ($f['charts'] ?? []))),
            'links' => array_map(static fn (array $tile): array => [
                'title' => (string) ($tile['title'] ?? ''),
                'items' => array_map(static fn (array $i): array => [
                    'label' => (string) ($i['label'] ?? ''),
                    'route' => (string) ($i['route'] ?? ''),
                    'sub' => Values::text($i['sub'] ?? null),
                ], array_values((array) ($tile['items'] ?? []))),
            ], array_values((array) ($f['links'] ?? []))),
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
            'categories' => array_map('strval', array_values((array) ($c['categories'] ?? []))),
            'series' => array_map(static fn (array $s): array => [
                'name' => (string) ($s['name'] ?? ''),
                'data' => array_map(static fn ($v) => self::number($v) ?? 0, array_values((array) ($s['data'] ?? []))),
            ], array_values((array) ($c['series'] ?? []))),
            'data' => array_map(static fn ($v) => self::number($v) ?? 0, array_values((array) ($c['data'] ?? []))),
        ];
    }

    private static function number(mixed $v): int|float|null
    {
        return is_int($v) || is_float($v) ? $v : (is_numeric($v) ? $v + 0 : null);
    }
}
