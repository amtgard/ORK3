<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** Court::canManage on the court's own kingdom and park (child ids are resolved to `court` by a fact reference). */
final class CourtManagePolicy extends ActorPolicy
{
    public const NAME = 'court.manage';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['court'], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $id = PolicySupport::id($args, 'court');
        $court = $id > 0 ? PolicySupport::facts()->court_scope($id) : null;
        if ($court === null) {
            return Decision::notFound();
        }
        return self::allowIf((bool)\Ork3::$Lib->court->canManage($actor, $court['kingdom_id'], $court['park_id']));
    }
}
