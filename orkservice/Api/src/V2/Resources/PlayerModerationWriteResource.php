<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\PlayerModerationState;
use Ork\Api\V2\Support\Values;

/**
 * Player moderation writes I (W-02.1, catalog section 3): the active flag, the restriction, the suspension and the
 * ban. Each is a state-setting PUT that answers 200 with the state read back fresh through
 * `ApiDataPlayerModeration::moderation_state` (a bound primary-key read, never a cached getter; P3-14), presented
 * with the player as Subject so the tiers are the profile's (J-5).
 *
 * Target authority (orchestrator ruling on W-02): every route here refuses with 403 a change to ANOTHER player who holds
 * a grant or officer seat the actor does not hold or cover (`ApiDataPlayerModeration::authority_covered`); a global-admin
 * target only for an admin through `admin:write`. Stricter than the website.
 *
 * Domain calls and the status map (P3-06):
 *   - `Report::SetPlayerActiveStatus` and `Player::SetBan` answer the standard FLAT vocabulary, through
 *     `ApiDataPlayerModeration::set_active` / `set_ban` for the target-authority guard (4 → 422, 5 → 403);
 *   - `Player::SetRestriction` goes through `ApiDataPlayerModeration::set_restriction` (flat; adds the roster and
 *     profile busts the website's model does);
 *   - `Player::SetPlayerSuspension` answers `null` on success, so it goes through
 *     `ApiDataPlayerModeration::set_suspension`, which also fills the actor fields (P3-25a).
 * Domain request keys sent (P3-12): `Token`, `MundaneId`, and `Active` | `Restricted` | `Banned` |
 * `Suspended`, `SuspendedById`, `SuspendedAt`, `SuspendedUntil`, `Suspension`, `SuspensionPropagates` (the wrapper
 * fills the actor and the start date; nothing is forwarded from the body as is).
 */
final class PlayerModerationWriteResource
{
    private const OFFICER_EDIT = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'];

    /** The suspension subject comes from a parentless player fact, so a refusal is 404 (P3-21, H-02 RT-27). */
    private const SUSPENSION_POLICY = ['name' => 'kingdom', 'id' => ['fact' => 'player', 'id' => 'path.player_id', 'field' => 'kingdom_id'], 'role' => 'edit'];

    private const REPORT_LAG = ' Report aggregates under `/reports` that count active or suspended players pick the change up when '
        . 'their server cache expires (up to 10 minutes; the weekly recap up to 15, State of Amtgard up to 30).';

    #[OA\Put(
        path: '/v2/players/{player_id}/active',
        operationId: 'setPlayerActive',
        summary: 'Set whether a player is active',
        description: 'Retires the player (`active: false`) or makes them active again, and returns the flag read back. Officers with '
            . 'edit authority over the player\'s home park may call it, but the change itself needs park create authority over '
            . 'that park or kingdom edit authority (the website\'s rule): an edit-only park officer gets 403 from the ORK. A Legend\'s '
            . 'active flag is fixed (403). A player who holds a grant or officer seat the caller does not hold or cover can only be changed by someone who does (403; a global admin only by an admin). An ORK admin acts through a secret key with `admin:write`.' . self::REPORT_LAG,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerActiveInput')),
        responses: [
            new OA\Response(response: 200, description: 'The active flag after the change.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerActiveStateEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::OFFICER_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Report/SetPlayerActiveStatus']]
    )]
    public function setActive(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // FLAT; the domain needs park create or kingdom edit (stricter than the policy, P3-20) and busts the profile
        // and status-reconciliation caches itself.
        DomainResult::flat($ctx->domain(\ApiDataPlayerModeration::class)->set_active(
            $playerId,
            $request->input['body']['active'] === true,
            $ctx->actorId(),
            $ctx->token()
        ))->orThrow();

        return Result::ok(['active' => PlayerModerationState::read($ctx, $playerId)['active']], 'PlayerActiveState', Subject::player($playerId));
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/restriction',
        operationId: 'setPlayerRestriction',
        summary: 'Set whether a player\'s real name is restricted',
        description: 'Restricts (or lifts the restriction on) the visibility of the player\'s real name and email, and returns the flag '
            . 'read back. Officers with edit authority over the player\'s home park or its kingdom may call it; a Legend\'s record '
            . 'can only be changed by those who may manage it (403 otherwise). A player who holds a grant or officer seat the caller does not hold or cover is 403 (a global admin only by an admin). Rosters reflect the change at once. An ORK admin '
            . 'acts through a secret key with `admin:write`.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerRestrictionInput')),
        responses: [
            new OA\Response(response: 200, description: 'The restriction flag after the change.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerRestrictionStateEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::OFFICER_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Player/SetRestriction']]
    )]
    public function setRestriction(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        DomainResult::flat($ctx->domain(\ApiDataPlayerModeration::class)->set_restriction(
            $playerId,
            $request->input['body']['restricted'] === true,
            $ctx->actorId(),
            $ctx->token()
        ))->orThrow();

        return Result::ok(['restricted' => PlayerModerationState::read($ctx, $playerId)['restricted']], 'PlayerRestrictionState', Subject::player($playerId));
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/suspension',
        operationId: 'setPlayerSuspension',
        summary: 'Suspend a player, change or lift a suspension',
        description: 'Sets the player\'s suspension (`suspended: true` with an optional last day, reason and scope) or lifts it '
            . '(`suspended: false`, nothing else), and returns the suspension read back. The suspending officer is the signed-in '
            . 'player and the start is today; changing a standing (not yet expired) suspension keeps its original officer and start. Officers with '
            . 'edit authority over the player\'s kingdom may call it; any other caller gets 404 (the kingdom is resolved from the '
            . 'player). A player who holds a grant or officer seat the caller does not hold or cover is 403 (a global admin only by an '
            . 'admin). An edit that omits `propagates` keeps the standing scope. An ORK admin acts through a secret key with `admin:write`.' . self::REPORT_LAG . ' A suspension past its last day is cleared by a nightly job; until it runs, reads may still show the player as suspended.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerSuspensionInput')),
        responses: [
            new OA\Response(response: 200, description: 'The suspension after the change.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerSuspensionStateEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => self::SUSPENSION_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Player/SetPlayerSuspension']]
    )]
    public function setSuspension(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $body = $request->input['body'];
        if ($body['suspended'] === false) {
            foreach (['suspended_until', 'reason', 'propagates'] as $field) {
                if (array_key_exists($field, $body)) {
                    throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', '1 field failed validation.', [
                        ['field' => 'body.' . $field, 'code' => 'conflict', 'message' => 'Send no other property when lifting a suspension.'],
                    ]);
                }
            }
        }
        // Free text reaches the legacy method here: `reason` is stored through yapo's bound save()
        // (class.Player.php SetPlayerSuspension, `$this->mundane->suspension = ...; $this->mundane->save()`).
        DomainResult::flat($ctx->domain(\ApiDataPlayerModeration::class)->set_suspension($playerId, [
            'suspended' => $body['suspended'] === true,
            'suspended_until' => $body['suspended_until'] ?? null,
            'reason' => Values::text($body['reason'] ?? null),
            'propagates' => $body['propagates'] ?? null,
        ], $ctx->actorId(), $ctx->token()))->orThrow();

        $s = PlayerModerationState::read($ctx, $playerId);
        return Result::ok([
            'suspended' => $s['suspended'],
            'suspended_until' => $s['suspended'] ? Values::date($s['suspended_until']) : null,
            'suspended_at' => $s['suspended'] ? Values::date($s['suspended_at']) : null,
            'suspension_reason' => $s['suspended'] ? Values::text($s['suspension_reason']) : null,
            'propagates' => $s['suspended'] ? $s['suspension_propagates'] : null,
        ], 'PlayerSuspensionState', Subject::player($playerId));
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/ban',
        operationId: 'setPlayerBan',
        summary: 'Ban a player\'s account or lift the ban',
        description: 'Bans the account (it can no longer sign in or act anywhere in the ORK) or lifts the ban, and returns the flag '
            . 'read back. ORK admins only, through a secret key with `admin:write`.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerBanInput')),
        responses: [
            new OA\Response(response: 200, description: 'The ban flag after the change.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerBanStateEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'admin:write', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 1, 'ork-replaces' => ['Player/SetBan']]
    )]
    public function setBan(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // The admin policy reads no player: check existence here (404), so SetBan's InvalidParameter never stands for it.
        Exists::player($ctx, $playerId);
        DomainResult::flat($ctx->domain(\ApiDataPlayerModeration::class)->set_ban(
            $playerId,
            $request->input['body']['banned'] === true,
            $ctx->actorId(),
            $ctx->token()
        ))->orThrow();

        return Result::ok(['banned' => PlayerModerationState::read($ctx, $playerId)['banned']], 'PlayerBanState', Subject::player($playerId));
    }
}
