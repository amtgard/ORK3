<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** The actor is player `player`. */
final class SelfPolicy extends ActorPolicy
{
    public const NAME = 'self';

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $player = PolicySupport::id($args, 'player');
        if ($player <= 0) {
            return Decision::notFound();
        }
        return self::allowIf($actor === $player);
    }
}
