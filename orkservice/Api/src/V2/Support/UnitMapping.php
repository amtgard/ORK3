<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Unit presentation shared by the read routes (UnitsResource) and the write routes (UnitsWriteResource and its
 * siblings): the one place a unit, a unit member and a unit summary are mapped to the API shape (Phase 3 P3-14: moved
 * verbatim out of UnitsResource so a write answers with exactly what the matching GET returns; the Phase 2 tests are
 * unchanged). The unit loader reads the uncached `Unit::GetUnit`, so a write's read-back never shows stale data.
 */
final class UnitMapping
{
    /**
     * One unit as `GET /v2/units/{unit_id}` presents it. 404 when the unit does not exist.
     *
     * @return array<string,mixed>
     */
    public static function unit(Context $ctx, int $unitId): array
    {
        $raw = $ctx->domain(\Unit::class)->GetUnit(['UnitId' => $unitId]);
        // GetUnit reports an unknown id as status 4 (which would map to 422): it is a 404 here.
        if (!is_array($raw['Status'] ?? null) || (int) ($raw['Status']['Status'] ?? 1) === 4) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Unit not found');
        }
        $u = (array) (DomainResult::nested($raw)->orThrow()->payload()['Unit'] ?? []);

        $heraldry = null;
        if ((int) ($u['HasHeraldry'] ?? 0) === 1) {
            $heraldry = self::text($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => 'Unit', 'Id' => $unitId])['Url'] ?? null);
        }

        return [
            'unit_id' => (int) ($u['UnitId'] ?? $unitId),
            'name' => (string) ($u['Name'] ?? ''),
            'type' => self::type($u['Type'] ?? null),
            'active' => (string) ($u['Active'] ?? 'Active') !== 'Retired',
            'description' => self::text($u['Description'] ?? null),
            'history' => self::text($u['History'] ?? null),
            'url' => self::text($u['Url'] ?? null),
            'heraldry_url' => $heraldry,
        ];
    }

    /** @param array<string,mixed> $r a `unit_page` row @return array<string,mixed> */
    public static function summary(array $r): array
    {
        return [
            'unit_id' => (int) $r['unit_id'],
            'name' => (string) $r['name'],
            'type' => self::type($r['type'] ?? null),
        ];
    }

    /** @param array<string,mixed> $r a `member_list` / `member_row` row @return array<string,mixed> */
    public static function member(array $r): array
    {
        return [
            'unit_member_id' => (int) $r['unit_mundane_id'],
            'role' => (string) $r['role'],
            'title' => self::text($r['title'] ?? null),
            'player' => [
                'player_id' => (int) $r['mundane_id'],
                'persona' => (string) $r['persona'],
                'park_id' => self::id($r['park_id'] ?? null),
                'park_name' => self::id($r['park_id'] ?? null) === null ? null : self::text($r['park_name'] ?? null),
                'kingdom_id' => self::id($r['kingdom_id'] ?? null),
                'kingdom_name' => self::id($r['kingdom_id'] ?? null) === null ? null : self::text($r['kingdom_name'] ?? null),
                'active' => (int) ($r['active'] ?? 0) === 1,
                'suspended' => (int) ($r['suspended'] ?? 0) === 1,
                'is_legend' => (int) ($r['is_legend'] ?? 0) === 1,
                'banned' => (int) ($r['penalty_box'] ?? 0) === 1,
            ],
        ];
    }

    /** The stored enum ('Company') as the API enum; an empty value is "none". */
    public static function type(mixed $v): ?string
    {
        $t = strtolower(trim((string) $v));
        return in_array($t, ['company', 'household', 'event'], true) ? $t : null;
    }

    public static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    /** A legacy text column: '' means "none". */
    public static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }
}
