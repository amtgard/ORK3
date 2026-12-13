<?php

declare(strict_types=1);

namespace Ork\Api\Auth;

final class Scopes
{
    /** Overview 5.4, without the implicit `public`. */
    public const ALL = [
        'account', 'players:read', 'players:write', 'players:sensitive',
        'attendance:read', 'attendance:write', 'awards:write',
        'recommendations:read', 'recommendations:write',
        'courts:read', 'courts:write', 'org:write',
        'events:write', 'rsvps:write', 'media:write',
        'reports:read', 'explorers:run',
        'surveys:read', 'surveys:write', 'surveys:respond',
        'qualtests:manage', 'qualtests:take',
        'credits:read', 'credits:write', 'dues:write',
        'admin:read', 'admin:write', 'idp:integration',
    ];
    public const PUBLISHABLE_FORBIDDEN = ['admin:read', 'admin:write', 'idp:integration'];
    public const ACTS_AS_OWNER_FORBIDDEN = ['admin:write', 'idp:integration'];
}
