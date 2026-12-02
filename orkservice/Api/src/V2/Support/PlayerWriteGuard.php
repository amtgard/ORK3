<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Policy\PolicySupport;

/**
 * Checks shared by the Players write resources that call Player::UpdatePlayer (W-01): the profile PATCH and the
 * credentials PUT.
 */
final class PlayerWriteGuard
{
    /**
     * Player::UpdatePlayer die()s when a non-admin changes an ORK admin ("Only an Admin may update an Admin"). Under the
     * admin-write mask (U-P3-2) a masked admin counts as a non-admin there, so refuse first with 403. Changing yourself
     * is never refused here (the domain compares the actor with the same masked answer). ApiDataPlayers repeats the
     * check against the domain's own Authorization object, so no path reaches the die().
     *
     * @throws Problem 403
     */
    public static function refuseAdminTarget(Context $ctx, int $playerId): void
    {
        $actor = $ctx->actorId();
        if ($actor !== $playerId && PolicySupport::isAdmin($playerId) && !PolicySupport::isAdmin($actor)) {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', 'Only an ORK admin may change an ORK admin.');
        }
    }

    /**
     * A flat ApiDataPlayers result whose refusal names a domain field (`Field`: a profanity refusal, an unknown pride
     * flag or pronoun set, a username already taken) becomes 422 (or 409 for status 3) on the body property.
     * Other results are left to DomainResult::flat()->orThrow().
     *
     * @param array<string,string> $bodyName domain key => body property
     * @throws Problem 409|422
     */
    public static function throwFieldError(array $r, array $bodyName): void
    {
        $field = (string) ($r['Field'] ?? '');
        $status = (int) ($r['Status'] ?? 0);
        if ($field === '' || $status === 0 || !isset($bodyName[$field])) {
            return;
        }
        $conflict = $status === 3;
        $message = DomainResult::sanitise((string) ($r['Detail'] ?? ''));
        throw new Problem(
            $conflict ? 409 : 422,
            $conflict ? ErrorCodes::CONFLICT : ErrorCodes::VALIDATION_FAILED,
            $conflict ? 'Conflict' : 'Validation failed',
            $message,
            [['field' => 'body.' . $bodyName[$field], 'code' => $conflict ? 'conflict' : 'invalid', 'message' => $message]]
        );
    }
}
