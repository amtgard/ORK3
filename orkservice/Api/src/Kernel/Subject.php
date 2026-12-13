<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/** Value object: kind + id only, no I/O. */
final class Subject
{
    /** none | player | park | kingdom | event | unit */
    public readonly string $kind;
    /** 0 for none */
    public readonly int $id;

    private function __construct(string $kind, int $id)
    {
        $this->kind = $kind;
        $this->id = $id;
    }

    public static function none(): self
    {
        return new self('none', 0);
    }

    /** Home park/kingdom are resolved by Context::tierFor, not here. */
    public static function player(int $playerId): self
    {
        return new self('player', $playerId);
    }

    public static function park(int $parkId): self
    {
        return new self('park', $parkId);
    }

    public static function kingdom(int $kingdomId): self
    {
        return new self('kingdom', $kingdomId);
    }

    public static function event(int $eventId): self
    {
        return new self('event', $eventId);
    }

    public static function unit(int $unitId): self
    {
        return new self('unit', $unitId);
    }
}
