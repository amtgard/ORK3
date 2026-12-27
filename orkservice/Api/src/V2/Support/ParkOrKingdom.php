<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Subject;

/**
 * The park or kingdom named by a `/{org_type}/{org_id}` path (parameters `OrgType` and `OrgId`), for the
 * operations that answer the same thing for either.
 */
final class ParkOrKingdom
{
    /** @return array{0: 'park'|'kingdom', 1: int} the type and id in the path; 404 when there is no such park or kingdom */
    public static function of(Request $request, Context $ctx): array
    {
        $id = (int) $request->params['org_id'];
        if ($request->params['org_type'] === 'park') {
            Exists::park($ctx, $id);
            return ['park', $id];
        }
        Exists::kingdom($ctx, $id);
        return ['kingdom', $id];
    }

    public static function subject(string $type, int $id): Subject
    {
        return $type === 'park' ? Subject::park($id) : Subject::kingdom($id);
    }
}
