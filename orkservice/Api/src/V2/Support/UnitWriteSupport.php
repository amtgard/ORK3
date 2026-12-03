<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/** Checks shared by the Units write routes (Phase 3 W-09). No SQL: it reads through `Exists::unit`. */
final class UnitWriteSupport
{
    /**
     * A retired unit takes no roster, owner, type or detail writes (409); only `DELETE …/retirement` brings it back.
     *
     * @return array{type:string,active:bool}
     * @throws Problem 404 for an unknown unit, 409 for a retired one
     */
    public static function requireActive(Context $ctx, int $unitId): array
    {
        $scope = Exists::unit($ctx, $unitId);
        if ($scope['active'] !== true) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The unit is retired; restore it before changing it.');
        }

        return $scope;
    }
}
