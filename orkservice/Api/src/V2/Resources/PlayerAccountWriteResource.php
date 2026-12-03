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
use Ork\Api\RateLimit\Limits;
use Ork\Api\V2\Support\PlayerWriteGuard;

/**
 * Players write I, account part (W-01.2): login credentials, the player's own email and dietary preferences.
 *
 * Password step-up (P3-23c, P3-24): `current_password` is checked with ApiDataAccount::verify_password (never
 * Authorize, which would mint a session and can evict the player's devices) behind the per-username login bucket of the
 * player's username (5 per 15 minutes, shared with POST /v2/sessions; a spent bucket refuses even the right password).
 * A wrong password counts as a failed login (per-key and site-wide counters, `auth.login_failed` audit) and is 403 on
 * `body.current_password`. Passwords are never echoed, logged or stored in an audit row. The bucket is cleared only when
 * the whole change succeeds (fix round 1, M-4).
 *
 * Fix round 1 (W-01 review): a key that acts as its owner never changes credentials or an email (M-1); another
 * player's credentials need authority covering each of their grants (I-2, PlayerWriteGuard::refuseUncoveredGrants);
 * a Legend refusal carries its reason (M-5); invisible-only usernames are 422 (M-7); a failed session purge is 500 (M-3).
 *
 * Domain calls (P3-06): UpdatePlayer and the session purge through ApiDataPlayers::change_credentials (flat standard; 3 with `Field` for a
 * taken username -> 409); SaveOwnEmail through ApiDataPlayers::save_own_email (flat standard); SaveDietaryPreferences
 * (returns true) through ApiDataPlayers::save_dietary (flat standard); DestroySessionsForUser (flat standard, ignored
 * beyond the call: the change already happened).
 */
final class PlayerAccountWriteResource
{
    /** Body property => SaveDietaryPreferences key (the input allow-list, P3-12; the names GET …/dietary-preferences emits). */
    private const DIET_FLAGS = [
        'is_anonymous' => 'IsAnonymous', 'no_restrictions' => 'NoRestrictions',
        'diet_vegetarian' => 'DietVegetarian', 'diet_vegan' => 'DietVegan', 'diet_halal' => 'DietHalal', 'diet_kosher' => 'DietKosher',
        'diet_keto' => 'DietKeto', 'diet_paleo' => 'DietPaleo', 'restrict_dairy' => 'RestrictDairy', 'restrict_eggs' => 'RestrictEggs',
        'restrict_fish' => 'RestrictFish', 'restrict_honey' => 'RestrictHoney', 'restrict_poultry' => 'RestrictPoultry',
        'restrict_beef' => 'RestrictBeef', 'restrict_pork' => 'RestrictPork', 'restrict_shellfish' => 'RestrictShellfish',
    ];
    private const ALLERGENS = [
        'allergen_milk' => 'AllergenMilk', 'allergen_eggs' => 'AllergenEggs', 'allergen_fish' => 'AllergenFish',
        'allergen_shellfish' => 'AllergenShellfish', 'allergen_treenuts' => 'AllergenTreenuts', 'allergen_peanuts' => 'AllergenPeanuts',
        'allergen_wheat' => 'AllergenWheat', 'allergen_soy' => 'AllergenSoy', 'allergen_sesame' => 'AllergenSesame',
        'allergen_garlic' => 'AllergenGarlic', 'allergen_gluten' => 'AllergenGluten', 'allergen_onion' => 'AllergenOnion',
        'allergen_mushroom' => 'AllergenMushroom', 'allergen_corn' => 'AllergenCorn', 'allergen_coconut' => 'AllergenCoconut',
        'allergen_cocoa' => 'AllergenCocoa', 'allergen_nightshades' => 'AllergenNightshades',
    ];
    private const SEVERITY = ['none' => 0, 'mild' => 1, 'severe' => 2];

    #[OA\Put(
        path: '/v2/players/{player_id}/credentials',
        operationId: 'setPlayerCredentials',
        summary: 'Change a player\'s username or password',
        description: 'Sets a new username, a new password, or both. Changing your own needs `current_password`, which is checked against the same '
            . 'per-username limit as sign-in (5 attempts per 15 minutes; a wrong password is 403 and counts as a failed sign-in). An officer with edit '
            . 'authority over the player\'s home park or kingdom (or an ORK admin) may change another player\'s without it, but must send a new password '
            . 'with a new username, and needs authority covering every officer grant that player holds (a park officer cannot reset a kingdom '
            . 'officer). An officer with authority over either the source or the destination park may move an ordinary player and then set that player\'s credentials, as on the website; players who hold grants or officer seats, own events or manage an event\'s staff are protected. Only an ORK admin may change an ORK admin\'s. A key that acts as its owner cannot call this. A username already in use is 409. Afterwards your other sessions '
            . 'are signed out (this one stays); when an officer changes another player\'s credentials, all of that player\'s sessions end. A Legend\'s '
            . 'login cannot be changed. Nothing is returned, and the password is never echoed or logged.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerCredentialsInput')),
        responses: [
            new OA\Response(response: 204, description: 'The credentials were changed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'players:write',
            'ork-policy' => ['name' => 'self_or_officer', 'player' => 'path.player_id'],
            'ork-cost' => 5,
            'ork-max-body' => 4096,
        ]
    )]
    public function setCredentials(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $in = (array) $request->input['body'];
        PlayerWriteGuard::refuseActingKey($ctx, isset($in['username']) ? 'username' : 'password');
        $username = isset($in['username']) ? (string) $in['username'] : null;
        $password = isset($in['password']) ? trim((string) $in['password']) : null;
        if ($username === null && $password === null) {
            throw self::invalid('password', 'required', 'Send a new `username`, a new `password`, or both.');
        }
        if ($password !== null && strlen($password) < 10) {
            throw self::invalid('password', 'too_short', 'The password needs at least 10 characters, not counting surrounding spaces.');
        }
        if ($username !== null) {
            PlayerWriteGuard::requireVisibleUsername($ctx, $username);
        }
        PlayerWriteGuard::refuseAdminTarget($ctx, $playerId);
        $self = $ctx->actorId() === $playerId;
        $bucket = null;
        if (!$self) {
            PlayerWriteGuard::refuseUncoveredGrants($ctx, $playerId, $username !== null ? 'username' : 'password');
        }
        if ($self) {
            $current = (string) ($in['current_password'] ?? '');
            if ($current === '') {
                throw self::invalid('current_password', 'required', 'Changing your own credentials needs your current password.');
            }
            $bucket = $this->stepUp($ctx, $request, $playerId, $current, 'setPlayerCredentials');
            // A rename alone re-salts with the verified current password, so the account never locks out (P3-23c).
            $password ??= trim($current);
        } elseif ($password === null) {
            throw self::invalid('password', 'required', 'A new username needs a new password: the stored password is keyed on the username.');
        }

        // The credential write and its session purge are one ApiData method (wave 3A review, minor 3).
        $r = $ctx->domain(\ApiDataPlayers::class)->change_credentials($ctx->token(), $ctx->actorId(), $playerId, $username, $password);
        PlayerWriteGuard::throwFieldError($r, ['UserName' => 'username']);
        PlayerWriteGuard::throwForbiddenWithReason($r);
        DomainResult::flat($r)->orThrow();
        if (($r['SessionsEnded'] ?? false) !== true) {
            // M-3: the purge is part of the change; if it failed the caller must not read success.
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'sessions not ended', 'The credentials were changed but the other sessions could not be ended; sign out everywhere and try again.');
        }
        if ($bucket !== null) {
            $ctx->limiter()->loginSucceeded($bucket); // M-4: only once the whole change succeeded
        }
        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/me/email',
        operationId: 'setMyEmail',
        summary: 'Change my email address',
        description: 'Sets the signed-in player\'s email address, which is also where a password reset is sent, so the change needs '
            . '`current_password`. It is checked against the same per-username limit as sign-in (5 attempts per 15 minutes); a wrong password is 403 '
            . 'and counts as a failed sign-in. A key that acts as its owner cannot call this. An officer changes another player\'s email through '
            . 'PATCH /v2/players/{player_id}. Nothing is returned.',
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/MyEmailInput')),
        responses: [
            new OA\Response(response: 204, description: 'The email address was changed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'account',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 5,
            'ork-max-body' => 4096,
            'ork-replaces' => ['Player/SaveOwnEmail'],
        ]
    )]
    public function setMyEmail(Request $request, Context $ctx): Result
    {
        $in = (array) $request->input['body'];
        PlayerWriteGuard::refuseActingKey($ctx, 'email');
        $actor = $ctx->actorId();
        $bucket = $this->stepUp($ctx, $request, $actor, (string) $in['current_password'], 'setMyEmail');
        $r = $ctx->domain(\ApiDataPlayers::class)->save_own_email($ctx->token(), $actor, (string) $in['email']);
        PlayerWriteGuard::throwForbiddenWithReason($r);
        DomainResult::flat($r)->orThrow();
        $ctx->limiter()->loginSucceeded($bucket);
        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/dietary-preferences',
        operationId: 'setPlayerDietaryPreferences',
        summary: 'Replace my dietary preferences',
        description: 'Replaces the signed-in player\'s dietary flags and allergy severities for event feasts with the set sent, as the website\'s form '
            . 'does: a flag left out is false and an allergy left out is `none`. `is_anonymous` decides whether organisers see your name next to these '
            . 'needs. Only the player themself may call it. Read them back with GET …/dietary-preferences; nothing is returned here.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerDietaryPreferencesInput')),
        responses: [
            new OA\Response(response: 204, description: 'The preferences were saved.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:write',
            'ork-policy' => ['name' => 'self', 'player' => 'path.player_id'],
            'ork-cost' => 1,
            'ork-max-body' => 8192,
        ]
    )]
    public function setDietaryPreferences(Request $request, Context $ctx): Result
    {
        $in = (array) $request->input['body'];
        $data = [];
        foreach (self::DIET_FLAGS as $prop => $key) {
            $data[$key] = ($in[$prop] ?? false) ? 1 : 0;
        }
        foreach (self::ALLERGENS as $prop => $key) {
            $data[$key] = self::SEVERITY[(string) ($in[$prop] ?? 'none')];
        }
        // The domain checks nothing: the `self` policy is the gate, and the id written is the actor's (P3-10).
        DomainResult::flat($ctx->domain(\ApiDataPlayers::class)->save_dietary($ctx->actorId(), $data))->orThrow();
        return Result::noContent();
    }

    /**
     * The password step-up: the per-username login bucket of $playerId's username, then verify_password. Every
     * refusal is decided before the domain write.
     *
     * @throws Problem 403 wrong password, 429 bucket spent, 503 bucket unavailable
     */
    private function stepUp(Context $ctx, Request $request, int $playerId, string $current, string $operation): string
    {
        $username = $ctx->domain(\ApiDataPlayers::class)->username_of($playerId);
        if ($username === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Player not found');
        }
        $weight = $ctx->domain(\ApiDataAccount::class)->username_weight($username);
        if ($weight === null) {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'login bucket unavailable', 'The service is temporarily unavailable.', [], ['Retry-After' => '5']);
        }
        $bucket = hash('sha256', $weight); // the bucket POST /v2/sessions uses for this username
        $limiter = $ctx->limiter();
        try {
            $limiter->loginUserGate($bucket);
        } catch (Problem $p) {
            if ($p->status === 429) {
                $this->audit($ctx, $request, 'auth.login_locked', $bucket, $operation, 429);
            }
            throw $p;
        }
        if (!$ctx->domain(\ApiDataAccount::class)->verify_password($playerId, $current)) {
            $keyId = $ctx->principal->keyId();
            $crossed = $limiter->loginFailed($bucket, $keyId);
            $this->audit($ctx, $request, 'auth.login_failed', $bucket, $operation, 403);
            // M-2: the hourly per-key and site-wide lines, exactly as POST /v2/sessions records them.
            if ($crossed['key_threshold']) {
                $this->audit($ctx, $request, 'auth.login_failed', 'key:' . $keyId, $operation, 403, ['threshold' => 'key', 'limit' => Limits::LOGIN_KEY_FAILURES_PER_HOUR]);
            }
            if ($crossed['site_threshold']) {
                $this->audit($ctx, $request, 'auth.login_failed', 'site', $operation, 403, ['threshold' => 'site', 'limit' => Limits::LOGIN_SITE_FAILURES_PER_HOUR]);
            }
            $msg = 'The current password is not correct.';
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', $msg, [['field' => 'body.current_password', 'code' => 'invalid', 'message' => $msg]]);
        }
        // M-4: the bucket is cleared by the caller only once the whole change has succeeded, so a correct password that
        // ends in a refusal (a taken username) still counts as an attempt.
        return $bucket;
    }

    /** Security signal, as POST /v2/sessions writes it: the bucket id, never the username or a password. */
    private function audit(Context $ctx, Request $request, string $event, string $bucket, string $operation, int $status, array $detail = []): void
    {
        $ctx->domain(\ApiAudit::class)->write_event($event, [
            'api_key_id' => $ctx->principal->keyId(),
            'actor_mundane_id' => $ctx->actorId(),
            'operation' => $operation,
            'request_id' => $request->requestId,
            'ip' => $request->clientIp,
            'status' => $status,
            'bucket' => $bucket,
            'detail' => ['bucket' => $bucket, 'step_up' => true] + $detail,
        ]);
    }

    private static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => 'body.' . $field, 'code' => $code, 'message' => $message],
        ]);
    }
}
