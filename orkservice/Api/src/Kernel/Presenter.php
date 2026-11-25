<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Presenter
{
    /** @param array $schemas compiled schemas, shape in plan 3.13 */
    public function __construct(array $schemas)
    {
        throw new \LogicException('not implemented');
    }

    /** Emits only declared properties, cast to the declared type, filtered by the viewer's tier set. */
    public function present(array $data, string $schema, array $viewerTiers, array $ruleFacts = []): array
    {
        throw new \LogicException('not implemented');
    }
}
