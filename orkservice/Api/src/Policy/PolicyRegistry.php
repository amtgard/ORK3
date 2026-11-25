<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

final class PolicyRegistry
{
    /** The closed plan 3.6 list, in that order; usable without startup.php (the linter reads it). */
    public const NAMES = [
        'public', 'key', 'authenticated', 'self', 'self_or_officer', 'player.officer',
        'park', 'kingdom', 'event', 'unit', 'org', 'unit.officer', 'event.cap',
        'attendance.scope', 'court.manage', 'court.scope',
        'calendar_item.manage', 'calendar_item.view',
        'survey.manage', 'survey.create', 'survey.results',
        'qualtest.manage', 'qualtest.attempt',
        'domain', 'link_token', 'admin',
    ];

    public function names(): array
    {
        return self::NAMES;
    }

    /** F-18 maps names to classes; an unknown name throws \InvalidArgumentException. */
    public function get(string $name): Policy
    {
        if (!in_array($name, self::NAMES, true)) {
            throw new \InvalidArgumentException('Unknown policy: ' . $name);
        }
        throw new \LogicException('not implemented');
    }
}
