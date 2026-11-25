<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\Policy;

/** No credentials required. */
final class PublicPolicy implements Policy
{
    public const NAME = 'public';

    public function decide(Principal $principal, array $args, Request $request): Decision
    {
        return Decision::allow();
    }
}
