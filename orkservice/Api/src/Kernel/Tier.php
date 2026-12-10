<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Tier
{
    public const PUBLIC = 'public';
    public const AUTHENTICATED = 'authenticated';
    public const SELF = 'self';
    public const OFFICER = 'officer';
    public const ADMIN = 'admin';
}
