<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

final class PolicyEngine
{
    public function __construct(PolicyRegistry $registry)
    {
        throw new \LogicException('not implemented');
    }

    /** Throws Problem. */
    public function enforce(array $routePolicy, \Ork\Api\Auth\Principal $p, \Ork\Api\Kernel\Request $r): void
    {
        throw new \LogicException('not implemented');
    }
}
