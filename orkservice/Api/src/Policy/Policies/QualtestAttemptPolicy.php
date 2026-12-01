<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** The attempt's owner, or QualTest::canManage on the attempt's own kingdom. */
final class QualtestAttemptPolicy extends ActorPolicy
{
    public const NAME = 'qualtest.attempt';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['attempt'], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $id = PolicySupport::id($args, 'attempt');
        $attempt = $id > 0 ? PolicySupport::facts()->qual_scope('attempt', $id) : null;
        if ($attempt === null) {
            return Decision::notFound();
        }
        return self::allowIf($attempt['player_id'] === $actor || (bool)\Ork3::$Lib->qualtest->canManage($actor, $attempt['kingdom_id']));
    }
}
