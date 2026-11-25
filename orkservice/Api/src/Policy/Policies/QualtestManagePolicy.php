<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** QualTest::canManage on `kingdom` (question, set and attempt ids are resolved to their kingdom by a fact reference). */
final class QualtestManagePolicy extends ActorPolicy
{
    public const NAME = 'qualtest.manage';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['kingdom'], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $kingdom = PolicySupport::id($args, 'kingdom');
        if ($kingdom <= 0 || PolicySupport::facts()->kingdom_scope($kingdom) === null) {
            return Decision::notFound();
        }
        return self::allowIf((bool)\Ork3::$Lib->qualtest->canManage($actor, $kingdom));
    }
}
