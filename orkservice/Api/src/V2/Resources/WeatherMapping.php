<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

/** Value mapping shared by the weather resources: legacy cache arrays to schema properties. No handlers, no SQL. */
abstract class WeatherMapping
{
    /** @return array<string,mixed>|null */
    protected static function mapForecast(mixed $f): ?array
    {
        if (!is_array($f)) {
            return null;
        }
        return [
            'date' => (string) $f['date'],
            'code' => isset($f['code']) ? (int) $f['code'] : null,
            'hi_f' => self::num($f['hi_f'] ?? null),
            'lo_f' => self::num($f['lo_f'] ?? null),
            'app_hi_f' => self::num($f['app_hi_f'] ?? null),
            'app_lo_f' => self::num($f['app_lo_f'] ?? null),
            'uv_max' => self::num($f['uv_max'] ?? null),
            'gusts_max' => self::num($f['gusts_max'] ?? null),
            'precip_pct' => isset($f['precip_pct']) ? (int) $f['precip_pct'] : null,
        ];
    }

    /** @return list<array{icon:string,label:string,severity:string}> */
    protected static function mapBadges(mixed $badges): array
    {
        $out = [];
        foreach ((array) $badges as $b) {
            $out[] = ['icon' => (string) $b['icon'], 'label' => (string) $b['label'], 'severity' => (string) $b['severity']];
        }
        return $out;
    }

    protected static function text(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    protected static function num(mixed $v): ?float
    {
        return $v === null || $v === '' ? null : (float) $v;
    }

    /** 'HH:MM:SS' to 'HH:MM'; empty to null. */
    protected static function clock(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? substr($v, 0, 5) : null;
    }

    /** 'Y-m-d H:i:s' to 'Y-m-d\TH:i:s'; empty or a zero date to null. */
    protected static function localDateTime(mixed $v): ?string
    {
        if (!is_string($v) || $v === '' || str_starts_with($v, '0000-00-00')) {
            return null;
        }
        return str_replace(' ', 'T', substr($v, 0, 19));
    }
}
