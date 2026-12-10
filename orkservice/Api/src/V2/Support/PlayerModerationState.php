<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * The read-back of the player moderation writes (W-02, P3-14): the player's moderation columns, read fresh through
 * `ApiDataPlayerModeration::moderation_state` (a bound primary-key read, never a cached getter or `Context::cached()`).
 * One helper for every W-02 resource, so none keeps a private copy.
 */
final class PlayerModerationState
{
    /**
     * @return array<string, mixed> see `ApiDataPlayerModeration::moderation_state`
     * @throws Problem 404 when the player no longer exists
     */
    public static function read(Context $ctx, int $playerId): array
    {
        $s = $ctx->domain(\ApiDataPlayerModeration::class)->moderation_state($playerId);
        if ($s === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Not found', 'No player with that id.');
        }
        return $s;
    }
}
