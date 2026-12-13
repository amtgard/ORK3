<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;

/**
 * Who may match players by real name and username in a search (ruling P2-12).
 *
 * Persona matches for every caller. given_name, surname and username match only for an admin (anywhere) or an
 * officer, and then only for players whose home kingdom or park is the one the caller is an officer of AND named
 * in the request (kingdom_id, park_id). A restricted player is not special-cased: officers and admins see those
 * names on the profile. The decision is made from the caller's own authority (`$ctx->tierFor`), never from a
 * request value, and it only ever widens which rows match: no real name or username is ever returned.
 */
final class SearchAuthority
{
    /**
     * @return array{all: bool, kingdom_id: int, park_id: int} at most one of the three is set
     */
    public static function names(Context $ctx, int $kingdomId, int $parkId): array
    {
        $none = ['all' => false, 'kingdom_id' => 0, 'park_id' => 0];
        if ($ctx->actorId() <= 0) {
            return $none;
        }
        // Site-wide matching needs the ADMIN tier: an admin whose key lacks admin:read (G-17) holds only the officer
        // tier, so they fall through to the officer checks below and must name an org like any other officer.
        if (in_array(Tier::ADMIN, $ctx->tierFor(Subject::none()), true)) {
            return ['all' => true, 'kingdom_id' => 0, 'park_id' => 0];
        }
        if ($kingdomId > 0 && in_array(Tier::OFFICER, $ctx->tierFor(Subject::kingdom($kingdomId)), true)) {
            return ['all' => false, 'kingdom_id' => $kingdomId, 'park_id' => 0];
        }
        if ($parkId > 0 && in_array(Tier::OFFICER, $ctx->tierFor(Subject::park($parkId)), true)) {
            return ['all' => false, 'kingdom_id' => 0, 'park_id' => $parkId];
        }
        return $none;
    }

    /** A legacy id column: 0 and empty mean "none". */
    public static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    /** A legacy text column: empty means "none". */
    public static function text(mixed $v): ?string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';
        return $s === '' ? null : $s;
    }
}
