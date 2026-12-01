<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** Court::canManage on `kingdom` and optional `park`, for list and create. A park alone names its own kingdom; both must agree. */
final class CourtScopePolicy extends ActorPolicy
{
    public const NAME = 'court.scope';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => [], 'optional' => ['kingdom', 'park']];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $facts = PolicySupport::facts();
        $kingdom = PolicySupport::id($args, 'kingdom');
        $park = PolicySupport::id($args, 'park');
        if ($park > 0) {
            $p = $facts->park_scope($park);
            if ($p === null || ($kingdom > 0 && $p['kingdom_id'] !== $kingdom)) {
                return Decision::notFound();
            }
            $kingdom = $p['kingdom_id'];
        } elseif ($kingdom <= 0 || $facts->kingdom_scope($kingdom) === null) {
            return Decision::notFound();
        }
        return self::allowIf((bool)\Ork3::$Lib->court->canManage($actor, $kingdom, $park));
    }
}
