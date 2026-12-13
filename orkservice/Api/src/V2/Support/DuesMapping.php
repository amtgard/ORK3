<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * The dues-entry mapper (schema `PlayerDuesEntry`), shared by the Phase 2 read (`GET /players/{player_id}/dues`)
 * and the W-04 writes, whose 201 and 200 bodies re-read the row and present it exactly as the list does (P3-14).
 * Moved from `PlayerPrivateResource::listDues`; the normalisers are `Values` (J-7).
 */
final class DuesMapping
{
    /**
     * One `ork_dues` row (the columns `ApiDataPlayerRecords::dues_list` and `ApiDataDues::dues_entry` select) as a
     * `PlayerDuesEntry`.
     *
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function entry(array $d): array
    {
        return [
            'dues_id' => (int) $d['dues_id'],
            'kingdom_id' => Values::id($d['kingdom_id'] ?? null),
            'kingdom_name' => Values::text($d['kingdom_name'] ?? null),
            'park_id' => Values::id($d['park_id'] ?? null),
            'park_name' => Values::text($d['park_name'] ?? null),
            'dues_from' => Values::text($d['dues_from'] ?? null), // the Presenter turns a zero date into null
            'dues_until' => (int) $d['dues_for_life'] === 1 ? null : Values::text($d['dues_until'] ?? null),
            'terms' => (int) $d['terms'],
            'dues_for_life' => (int) $d['dues_for_life'] === 1,
            'revoked' => (int) $d['revoked'] === 1,
            'revoked_on' => Values::text($d['revoked_on'] ?? null),
            'created_on' => Values::text($d['created_on'] ?? null),
        ];
    }
}
