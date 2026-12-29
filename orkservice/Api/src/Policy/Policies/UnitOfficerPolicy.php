<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** HasUnitOfficerAuthority: global admin, or edit authority over a park or kingdom the unit's roster sits in. */
final class UnitOfficerPolicy extends ActorPolicy
{
    public const NAME = 'unit.officer';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['id'], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $unit = PolicySupport::id($args, 'id');
        if ($unit <= 0 || PolicySupport::facts()->unit_scope($unit) === null) {
            return Decision::notFound();
        }
        return self::allowIf((bool)\Ork3::$Lib->authorization->HasUnitOfficerAuthority($actor, $unit));
    }
}
