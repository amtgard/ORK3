<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * The identity provider's claim flow (catalog section 2, task W-24, ruling P3-47): the Amtgard IdP links one of its accounts
 * to an ORK player by proving the player's mailbox. Server to server: policy `key`, scope `idp:integration`, which a
 * publishable key never holds (`Scopes::PUBLISHABLE_FORBIDDEN`), and which only a key owned by an ORK admin and limited to
 * allowed IP ranges (each /16 or narrower for IPv4, /48 or narrower for IPv6) may hold (`ApiKey::IDP_SCOPE`, CL-P3D, Phase 3
 * gate F-1). At request time the scope works only while the owner is still an admin and not restricted, like `admin:*`
 * (`PrincipalFactory::isAdminHeld`). Both bodies' one-time secrets (`send_nonce`, `code`) are listed in
 * `x-ork-redact`, so the idempotency request hash digests them.
 *
 * W-24 ruling, actors: a link lets the IdP account sign in as the player, so the flow is the IdP's own act and never a
 * person's. Any request that carries an actor (a key that acts as its owner, or a Bearer session) is refused with 403
 * before the domain is called: an acting key with this scope would let its owner, or anyone holding the key, take over
 * records in their own name, and nothing in the flow needs a person.
 *
 * Per-call status map (P3-06; both calls go through ApiDataIdp, flat 0 / 3 / 4, plus Busy and Unavailable):
 *   begin_claim   IdpIntegration::BeginClaimOrkMail (flat Success | NoAuthorization): 0 -> 204 for every player outcome
 *                 (mailed, no mailbox, a Legend, suspended, throttled: no enumeration); 4 (nonce not vouched for) -> 422 on
 *                 body.send_nonce; Unavailable (IdP or outbound mail not configured) -> 503; 1 -> 500.
 *   verify_claim  IdpIntegration::ValidateClaimOrkCode (flat Success + Email/MundaneId | NoAuthorization): 0 -> 200; 3 (this
 *                 IdP account is linked to another player) -> 409; 4 (any refusal of the code, including an id that differs only in case and a player
 *                 suspended or banned since the code was sent) -> 422 on body.code, one fixed
 *                 text; Busy -> 503; 1 -> 500.
 * Domain request keys sent (P3-12): BeginClaimOrkMail `SendNonce`; ValidateClaimOrkCode `IdpUserId`, `MundaneId`, `Code`, each
 * from the validated body (P3-47: the IdP names its own account, the player and the code by design). The domain's `Email`
 * is never returned: a key-only route has no viewer tier that may see it, and the idempotency record would keep it.
 */
final class IdpResource
{
    private const REFUSED = 'The code was not accepted.';

    #[OA\Post(
        path: '/v2/idp/claims',
        operationId: 'createIdpClaim',
        summary: 'Mail a claim code to an ORK player',
        description: 'For the Amtgard identity provider only. Send the send nonce the identity provider minted for one of its accounts and an ORK player; '
            . 'the ORK confirms the nonce with the identity provider, and mails a single-use 16-character code to the player\'s address on file. The code expires after '
            . '10 minutes and allows 8 tries; check it with `POST /idp/claims/verify`. '
            . 'The answer is 204 with no body whenever the nonce is accepted, whether or not a code was sent (no address on file, a suspended or Legend record, or '
            . 'too many codes to one address in the last hour), and takes about the same time either way, so it never tells whether a player or address exists. '
            . 'A nonce the identity provider does not vouch for is 422. Needs a secret key with `idp:integration`, without an actor: a key that acts as its owner, '
            . 'or a Bearer token, gets 403. 503 when outbound mail is not configured. An Idempotency-Key is optional and makes a retry mail once.',
        security: [['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/IdpClaimInput')),
        responses: [
            new OA\Response(response: 204, description: 'The nonce was accepted; a code was mailed if the player can receive one.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'idp:integration', 'ork-policy' => ['name' => 'key'], 'ork-person-level' => false, 'ork-cost' => 5, 'ork-idempotent' => 'optional', 'ork-redact' => ['send_nonce'], 'ork-replaces' => ['IdpIntegration/BeginClaimOrkMail']]
    )]
    public function claim(Request $request, Context $ctx): Result
    {
        return self::claimVia($request, $ctx, $ctx->domain(\ApiDataIdp::class));
    }

    #[OA\Post(
        path: '/v2/idp/claims/verify',
        operationId: 'verifyIdpClaim',
        summary: 'Check a claim code and link the player',
        description: 'For the Amtgard identity provider only. Send your account id, the ORK player and the code the player received; when it matches the newest '
            . 'live code mailed for that account and player, the ORK links the account to the player (the account can then sign in to the ORK as that player) and '
            . 'returns the pair. Letters are matched without regard to case. A code works once, for 10 minutes, and 8 wrong tries spend it. '
            . 'The account id is matched exactly, case included. Every refusal of a code (wrong, expired, spent, never sent, for another account or player, an '
            . 'unknown player, a Legend, a player suspended or banned since the code was sent) is the same 422, so the answer tells nothing about which players '
            . 'or codes exist. One identity provider account links one player: an account already linked to another player gets 409 and the code is not tried. '
            . 'A player has one link: proving the mailbox again from a new account moves that link to the new account, and the earlier account can no longer '
            . 'sign in as the player. '
            . 'Needs a secret key with `idp:integration`, without an actor: a key that acts as its owner, or a Bearer token, gets 403. '
            . 'An Idempotency-Key is optional and makes a retry answer as the first try did.',
        security: [['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/IdpClaimVerificationInput')),
        responses: [
            new OA\Response(response: 200, description: 'The account is linked to the player.', content: new OA\JsonContent(ref: '#/components/schemas/IdpClaimVerificationEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'idp:integration', 'ork-policy' => ['name' => 'key'], 'ork-person-level' => false, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-redact' => ['code'], 'ork-replaces' => ['IdpIntegration/ValidateClaimOrkCode']]
    )]
    public function verify(Request $request, Context $ctx): Result
    {
        self::refuseActor($ctx);
        $in = $request->input['body'];
        $r = $ctx->domain(\ApiDataIdp::class)->verify_claim((string) $in['idp_user_id'], (int) $in['player_id'], strtoupper((string) $in['code']));
        switch ((int) $r['Status']) {
            case 0:
                return Result::ok(['player_id' => (int) $r['Detail']['player_id'], 'idp_user_id' => (string) $r['Detail']['idp_user_id']], 'IdpClaimVerification');
            case 3:
                throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'This identity provider account is already linked to another player.');
            case 4:
                throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', self::REFUSED, [['field' => 'body.code', 'code' => 'not_accepted', 'message' => self::REFUSED]]);
        }
        self::unavailableIfBusy($r);
        throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
    }

    /** The claim handler's body, with the wrapper as an argument (tests reach it by reflection with a stubbed domain). */
    private static function claimVia(Request $request, Context $ctx, \ApiDataIdp $idp): Result
    {
        self::refuseActor($ctx);
        $r = $idp->begin_claim((string) $request->input['body']['send_nonce']);
        switch ((int) $r['Status']) {
            case 0:
                return Result::noContent();
            case 4:
                throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', 'The identity provider did not accept the send nonce.', [['field' => 'body.send_nonce', 'code' => 'not_accepted', 'message' => 'Not accepted by the identity provider.']]);
        }
        if (!empty($r['Unavailable'])) {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'Service unavailable', 'Claim codes cannot be mailed: outbound mail is not configured.');
        }
        throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
    }

    /**
     * W-24 ruling: only the identity provider's own key, with no actor, may claim or link (fails closed for any actor source).
     *
     * @throws Problem 403
     */
    private static function refuseActor(Context $ctx): void
    {
        if ($ctx->principal->actorVia !== 'none' || $ctx->actorId() > 0) {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', 'Identity provider claims take the identity provider\'s own secret key, without a Bearer token or a key that acts as its owner.');
        }
    }

    /** @throws Problem 503 busy, when the wrapper could not take its lock in time */
    private static function unavailableIfBusy(array $r): void
    {
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'Another check of this claim is in progress; retry shortly.', [], ['Retry-After' => (string) \ApiDataIdp::BUSY_RETRY_AFTER]);
        }
    }
}
