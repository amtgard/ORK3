<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Context
{
    public function __construct(public readonly Request $request, public readonly \Ork\Api\Auth\Principal $principal)
    {
    }

    public function actorId(): int
    {
        throw new \LogicException('not implemented');
    }

    /** Session token to hand to domain methods; '' if none. */
    public function token(): string
    {
        throw new \LogicException('not implemented');
    }

    /** new $class() for a system/lib/ork3 class. */
    public function domain(string $class): object
    {
        throw new \LogicException('not implemented');
    }

    /**
     * Every Tier the principal holds for the subject, lower ones included (a set: self and officer never
     * imply each other; an admin's set holds all five), e.g. ['public','authenticated','self'].
     * Resolves a player's home park/kingdom through ApiFacts (F-20).
     */
    public function tierFor(Subject $subject): array
    {
        throw new \LogicException('not implemented');
    }
}
