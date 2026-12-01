<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** Survey::canCreate for `scope_type` (ork|kingdom|park) and `scope_id` (0 for ork). The named org must exist. */
final class SurveyCreatePolicy extends ActorPolicy
{
    public const NAME = 'survey.create';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['scope_type', 'scope_id'], 'optional' => [], 'enum' => ['scope_type' => ['ork', 'kingdom', 'park']]];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $type = PolicySupport::str($args, 'scope_type');
        $id = PolicySupport::id($args, 'scope_id');
        $facts = PolicySupport::facts();
        $known = match ($type) {
            'ork' => true,
            'kingdom' => $id > 0 && $facts->kingdom_scope($id) !== null,
            'park' => $id > 0 && $facts->park_scope($id) !== null,
            default => false,
        };
        if (!$known) {
            return Decision::notFound();
        }
        return self::allowIf((bool)\Ork3::$Lib->survey->canCreate($actor, $type, $type === 'ork' ? 0 : $id));
    }
}
