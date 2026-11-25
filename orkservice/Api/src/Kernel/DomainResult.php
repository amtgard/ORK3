<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class DomainResult
{
    /** ['Status' => ['Status' => int, 'Error', 'Detail'], ...payload] */
    public static function nested(mixed $r): self
    {
        throw new \LogicException('not implemented');
    }

    /** ['Status' => int, 'Error', 'Detail', ...] (e.g. AddAward) */
    public static function flat(mixed $r): self
    {
        throw new \LogicException('not implemented');
    }

    /** payload or null/false */
    public static function raw(mixed $r): self
    {
        throw new \LogicException('not implemented');
    }

    public function isOk(): bool
    {
        throw new \LogicException('not implemented');
    }

    public function payload(): mixed
    {
        throw new \LogicException('not implemented');
    }

    /** Success() detail (new ids). */
    public function detail(): mixed
    {
        throw new \LogicException('not implemented');
    }

    /** Maps status to Problem (plan 3.8). */
    public function orThrow(): self
    {
        throw new \LogicException('not implemented');
    }
}
