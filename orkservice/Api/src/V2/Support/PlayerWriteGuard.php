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

    /**
     * M-1 (W-01 fix round): credentials and email are never changed by automation. Anything but a Bearer session
     * (`actorVia` session) is refused with 403 on $field, whoever the target is: an acting key (service_key) and any
     * actor source added later (fails closed).
     *
     * @throws Problem 403
     */
    public static function refuseActingKey(Context $ctx, string $field): void
    {
        if ($ctx->principal->actorVia !== 'session') { // fail closed: only a Bearer session may (fix round 2)
            self::forbidden($field, 'A key that acts as its owner cannot change login credentials or an email address; sign in and use a session.');
        }
    }

    /**
     * I-2 (W-01 fix round; stricter than the website): changing ANOTHER player's username, password or email needs
     * authority covering every grant and officer seat that player holds. The one implementation is the canonical
     * ApiDataPlayerModeration::authority_covered (W-02; its docblock is the reference: park and kingdom scopes of each
     * grant with the grant's role, the global admin row only by an admin with admin:write, seats by role; unit and event
     * grants and inert rows do not count) with its STRICT set (fix round 2): the target's event grants, unit grants and
     * owned events must be covered too, because a credential or email change hands over the whole account. A park
     * officer therefore cannot take over a kingdom officer, another kingdom's event staff or owner, or a unit leader
     * homed in their park.
     *
     * @throws Problem 403 naming $field
     */
    public static function refuseUncoveredGrants(Context $ctx, int $playerId, string $field): void
    {
        if (!$ctx->domain(\ApiDataPlayerModeration::class)->authority_covered($ctx->actorId(), $playerId, true)) {
            self::forbidden($field, 'This player holds officer authority you do not hold or cover, so only someone who does (or an ORK admin) may change their login or email.');
        }
    }

    /**
     * M-5: a domain NoAuthorization (5) that carries a reason (a Legend's record, for example) becomes 403 with that
     * reason as `detail` (sanitised); any other result is left to orThrow().
     *
     * @throws Problem 403
     */
    public static function throwForbiddenWithReason(mixed $r): void
    {
        if (is_array($r) && !is_array($r['Status'] ?? null) && (int) ($r['Status'] ?? 0) === 5 && is_string($r['Detail'] ?? null) && trim($r['Detail']) !== '') {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', DomainResult::sanitise($r['Detail']));
        }
    }

    /** @throws Problem 403 naming $field */
    public static function forbidden(string $field, string $message): never
    {
        throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', $message, [['field' => 'body.' . $field, 'code' => 'forbidden', 'message' => $message]]);
    }

    /**
     * M-7: a login name must have comparable characters under the login collation (the sign-in bucket helper,
     * ApiDataAccount::username_weight): invisible-only names are 422; an uncomputable weight is 503 (fail closed).
     *
     * @throws Problem 422|503
     */
    public static function requireVisibleUsername(Context $ctx, string $username): void
    {
        $weight = $ctx->domain(\ApiDataAccount::class)->username_weight($username);
        if ($weight === null) {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'username check unavailable', 'The service is temporarily unavailable.', [], ['Retry-After' => '5']);
        }
        if ($weight === '') {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body.username', 'code' => 'invalid', 'message' => 'The username needs visible characters.'],
            ]);
        }
    }
}
