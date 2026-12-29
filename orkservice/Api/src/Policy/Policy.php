<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

interface Policy
{
    public const NAME = '';

    /** $args are resolved from the route's x-ork-policy (path./query./body. references already substituted). */
    public function decide(\Ork\Api\Auth\Principal $principal, array $args, \Ork\Api\Kernel\Request $request): Decision;
}
