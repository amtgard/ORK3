<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;

/** Actor required; the domain method receives the actor id and enforces its own rule. */
final class DomainPolicy extends ActorPolicy
{
    public const NAME = 'domain';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => [], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        return Decision::allow();
    }
}
