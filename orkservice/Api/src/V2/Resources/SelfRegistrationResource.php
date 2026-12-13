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
use Ork\Api\V2\Support\PlayerWriteGuard;

/**
 * Park self-registration (catalog section 3; task W-23.2, P3-46): an officer makes a link, a newcomer reads it and
 * registers through it, without a key or an account.
 *
 * The link token is a capability: 48 hex characters (192 random bits, made by the domain), single use, alive 15 minutes,
 * bound to one park. It is returned once, in the 201 of the create route (no-store, never in a header, never
 * idempotency-stored), and accepted only in the path of the two by-token routes. Every audit row, log line and `links.self`
 * records the path through `Request::redactedPath()` (`{link_token}`); no error, Location or response body carries it. An
 * unknown, malformed, used or expired link, or one whose park was retired, is the same 404 everywhere.
 *
 * Registration (POST …/registrations) is keyless (scope public, policy link_token), so the kernel's WriteAudit (verified
 * keys only, G-07) does not record it: the handler writes its own `request.write` row for every outcome it sees when no key
 * was sent (CO-3; a request with a key is audited by the kernel, never twice). It is rationed per IP before anything is
 * looked up (`Limiter::registerGate`, 5 an hour, fail closed), refuses a signed-in caller (the website does too: a player
 * would get a second account), takes only the new player's own fields (the park, kingdom and every account flag come from
 * the link and the domain), and returns who was created, never a session (the domain's auto-login session is destroyed at
 * once, P3-46a). Idempotency is required; keyless callers share one namespace (key 0, actor 0), and the stored request hash
 * covers the path token and the body (the password only as a keyed digest), so clients must use random keys.
 */
final class SelfRegistrationResource
{
    #[OA\Post(
        path: '/v2/parks/{park_id}/self-registration-links',
        operationId: 'createParkSelfRegistrationLink',
        summary: 'Create a self-registration link for a park',
        description: 'Returns a link newcomers use to create their own account in this park, usually shown as a QR code: its secret '
            . '`link_token` (keep it private; it is never logged) and when it expires. A link registers one player and lives 15 minutes. '
            . 'When the park already has a live, unused link, the server may hand that one out again, as the website does. A retired park '
            . 'takes no link (409). Needs create authority over the park (a park or kingdom officer, or an ORK admin with a secret key '
            . 'holding `admin:write`). Not idempotency-stored, so a stored response never keeps the secret; a retry makes or returns a link. The API returns only the token: the QR code carries your app\'s link with the token in it, or the website\'s own sign-up page for it, `index.php?Route=SelfReg/form/{link_token}` on the ORK website.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(
                response: 201,
                description: 'The link.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the park (the secret is never in a header).', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/SelfRegistrationLinkEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:write', 'ork-policy' => ['name' => 'park', 'id' => 'path.park_id', 'role' => 'create'], 'ork-cost' => 1, 'ork-replaces' => ['Player/CreateSelfRegLink']]
    )]
    public function createLink(Request $request, Context $ctx): Result
    {
        $parkId = (int) $request->params['park_id'];
        // ApiDataAccount::create_selfreg_link: standard flat status (0; -1 → 404; 3 retired park → 409; 4 → 422; 5 → 403).
        $made = DomainResult::flat($ctx->domain(\ApiDataAccount::class)->create_selfreg_link($ctx->token(), $parkId))->orThrow();
        $d = (array) $made->detail();

        return Result::created([
            'link_token' => (string) $d['token'],
            'park_id' => (int) $d['park_id'],
            'expires_at' => (string) $d['expires_at'],
        ], 'SelfRegistrationLink', "/api/v2/parks/$parkId", Subject::park($parkId));
    }

    #[OA\Get(
        path: '/v2/self-registration-links/{link_token}',
        operationId: 'getSelfRegistrationLink',
        summary: 'Get the park a self-registration link signs players up to',
        description: 'Returns the park and kingdom a self-registration link creates an account in, and when it expires, so a sign-up page can '
            . 'show them before the newcomer fills in the form. Possession of the token is the authorization; no account or key is needed '
            . 'and the token is never returned. A link that is unknown, already used, expired, or whose park was retired answers 404. The security list shows a key, but none is needed: a call without `X-Ork-Key` is accepted.',
        security: [['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/LinkToken')],
        responses: [
            new OA\Response(response: 200, description: 'Where the link registers players.', content: new OA\JsonContent(ref: '#/components/schemas/SelfRegistrationLinkInfoEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'link_token', 'token' => 'path.link_token'], 'ork-cost' => 1, 'ork-replaces' => ['Player/ValidateSelfRegLink']]
    )]
    public function getLink(Request $request, Context $ctx): Result
    {
        $link = self::liveLink($ctx, (string) $request->params['link_token']);

        return Result::ok([
            'park_id' => $link['park_id'],
            'park_name' => $link['park_name'],
            'kingdom_id' => $link['kingdom_id'],
            'kingdom_name' => $link['kingdom_name'],
            'expires_at' => $link['expires_at'],
        ], 'SelfRegistrationLinkInfo', Subject::park($link['park_id']));
    }

    #[OA\Post(
        path: '/v2/self-registration-links/{link_token}/registrations',
        operationId: 'createSelfRegistration',
        summary: 'Create my own account through a self-registration link',
        description: 'Creates a new player in the link\'s park (and its kingdom) and returns their id and the username they sign in with: a '
            . 'taken username gets a short suffix, so show the returned one. No session is returned: the client signs in afterwards with '
            . 'POST /v2/sessions. No account or key is needed: possession of the token is the authorization, and the link then stops working. '
            . 'A signed-in caller is refused (409): self-registration is for people who have no account yet. The persona is at most 100 '
            . 'characters and must pass the word filter; the password needs at least 10 characters and is never echoed or logged; an email address that already has an account is 409 and leaves the link usable, so for its 15 minutes a link holder can learn whether an address has an account (as on the website). Nothing else can be chosen: the park, the kingdom and every account flag come from '
            . 'the link. Limited to 5 attempts an hour per IP address (429; 503 when the limit cannot be checked); every device behind one '
            . 'public address counts together, so a park\'s shared Wi-Fi or a carrier gateway signs up at most 5 an hour. A link that is unknown, '
            . 'used, expired, or whose park was retired answers 404. Send a random `Idempotency-Key`: callers without a key share one '
            . 'namespace, and a retry with the same key and body returns the first answer instead of a second account. '
            . 'Every attempt is recorded in the API audit log without its body. The security list shows a key, but none is needed: a call without `X-Ork-Key` is accepted.',
        security: [['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/LinkToken'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SelfRegistrationInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The account was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new player.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/SelfRegistrationEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'link_token', 'token' => 'path.link_token'], 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-max-body' => 4096, 'ork-replaces' => ['Player/SelfRegister']]
    )]
    public function register(Request $request, Context $ctx): Result
    {
        $status = 500;
        $playerId = 0;
        try {
            $result = $this->registerOnce($request, $ctx, $playerId);
            $status = 201;
            return $result;
        } catch (Problem $p) {
            $status = $p->status;
            throw $p;
        } finally {
            self::selfAudit($ctx, $request, $status, $playerId);
        }
    }

    private function registerOnce(Request $request, Context $ctx, int &$playerId): Result
    {
        if ($ctx->actorId() > 0) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'You are signed in: self-registration is for people who have no account yet.');
        }
        // Before the token or the body is looked at: every attempt spends the allowance (fails closed when the store is down).
        $ctx->limiter()->registerGate($request->clientIp);
        $token = (string) $request->params['link_token'];
        self::liveLink($ctx, $token);

        $in = $request->input['body'];
        $persona = trim((string) $in['persona']);
        if ($persona === '') {
            throw self::invalid('persona', 'required', 'Give the persona you play under.');
        }
        if ($ctx->domain(\ProfanityFilter::class)->containsProfanity($persona)) {
            throw self::invalid('persona', 'invalid', 'This text contains words that are not allowed; change it and try again.');
        }
        $email = trim((string) $in['email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw self::invalid('email', 'invalid', 'Give a valid email address.');
        }
        $password = trim((string) $in['password']);
        if (strlen($password) < 10) {
            throw self::invalid('password', 'too_short', 'The password needs at least 10 characters, not counting surrounding spaces.');
        }
        $username = (string) $in['username'];
        PlayerWriteGuard::requireVisibleUsername($ctx, $username);

        // ApiDataAccount::self_register: standard flat status (0; -1 dead link → 404; 3 email taken → 409; 4 → 422). Only these keys
        // reach the domain (P3-12); the park and every account flag are the link's and the domain's.
        $made = DomainResult::flat($ctx->domain(\ApiDataAccount::class)->self_register($token, [
            'persona' => $persona,
            'given_name' => trim((string) ($in['given_name'] ?? '')),
            'surname' => trim((string) ($in['surname'] ?? '')),
            'email' => $email,
            'username' => $username,
            'password' => $password,
        ]));
        $d = (array) $made->orThrow()->detail();
        $playerId = (int) $d['player_id'];

        return Result::created([
            'player_id' => $playerId,
            'username' => (string) $d['username'],
            'park_id' => (int) $d['park_id'],
            'kingdom_id' => (int) $d['kingdom_id'],
        ], 'SelfRegistration', "/api/v2/players/$playerId");
    }

    /** The live link of a token, or the generic 404 (unknown, malformed, used, expired, park retired: one answer for all). */
    private static function liveLink(Context $ctx, string $token): array
    {
        $link = $ctx->domain(\ApiDataAccount::class)->live_selfreg_link($token);
        if ($link === null) {
            throw self::deadLink();
        }
        return $link;
    }

    private static function deadLink(): Problem
    {
        // Exactly what DomainResult::orThrow answers for -1, so the wrapper's late refusal reads the same.
        return new Problem(404, ErrorCodes::NOT_FOUND, 'Not found');
    }

    private static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => 'body.' . $field, 'code' => $code, 'message' => $message]]);
    }

    /**
     * CO-3: the keyless write's own `request.write` row, in the shape WriteAudit writes (method only in the detail, ids as the
     * target), plus the redacted path. Never the body, a header, the client label or the token. A request that sent a key is the
     * kernel's to audit (WriteAudit), so it is skipped here. Never throws.
     */
    private static function selfAudit(Context $ctx, Request $request, int $status, int $playerId): void
    {
        try {
            if ($request->principal !== null && $request->principal->hasKey()) {
                return;
            }
            $ctx->domain(\ApiAudit::class)->write_event('request.write', [
                'api_key_id' => 0,
                'actor_mundane_id' => 0,
                'operation' => (string) ($request->route['id'] ?? 'createSelfRegistration'),
                'target' => $playerId > 0 ? 'player_id=' . $playerId : '',
                'status' => $status,
                'request_id' => $request->requestId,
                'ip' => $request->clientIp,
                'detail' => ['method' => $request->method, 'path' => $request->redactedPath(), 'keyless' => true],
            ]);
        } catch (\Throwable $e) {
            // auditing never fails a request
        }
    }
}
