<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/** Sessions are for people signed in with a token; an acting key's ephemeral session is not one. */
final class SessionGuard
{
    /** @throws Problem 403 forbidden */
    public static function require(Context $ctx): void
    {
        if ($ctx->principal->actorVia !== 'session' || $ctx->token() === '') {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'session required', 'This operation needs a Bearer session token.');
        }
    }
}
