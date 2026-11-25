<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** Global ORK admin. */
final class AdminPolicy extends ActorPolicy
{
    public const NAME = 'admin';

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        return self::allowIf(PolicySupport::isAdmin($actor));
    }
}
