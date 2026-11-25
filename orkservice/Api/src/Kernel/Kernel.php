<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Kernel
{
    /** @param Middleware[] $middleware */
    public function __construct(array $routes, array $schemas, array $middleware, callable $handlerFactory)
    {
        throw new \LogicException('not implemented');
    }

    /** Never throws. */
    public function handle(Request $request): Response
    {
        throw new \LogicException('not implemented');
    }
}
