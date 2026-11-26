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
use Ork\Api\RateLimit\Limits;
use Ork\Api\RateLimit\Limiter;
use Ork\Api\V2\Support\SessionGuard;

/**
 * Sign in, rotate and sign out (catalog section 2). Login wraps Authorization::Authorize's credential branch
 * (never its token branch: the domain is always called with Token null) behind the F-09 login throttle.
 */
final class SessionsResource
{
    /** Failed logins take at least this long, whichever way they failed (overview 5.3). */
    private const FAILURE_FLOOR_NS = 300_000_000;
    private const LABEL_MAX = 255;

    #[OA\Post(
        path: '/v2/sessions',
        operationId: 'createSession',
        summary: 'Sign in and get a session token',
        description: 'Exchanges a username and password for a session token. Every failure (unknown user, wrong password, a restricted or suspended '
            . 'account, a Legend) is the same `401 invalid_credentials`, and takes at least 300 ms. Attempts are throttled before the password is checked: '
            . '10 per minute per address and 5 per 15 minutes per username (a locked username stays locked until its window ends, even for the right '
            . 'password), plus per-key and site-wide failure counters; a throttled attempt is `429 rate_limited`. The token is returned only in this body '
            . 'and the answer is never stored or cached. The session lasts until it goes unused for a while, or 180 days at most. Password reset is not '
            . 'part of the API: send players to the website. The key needs the `account` scope.',
        tags: ['Sessions'],
        security: [['orkKey' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SessionCreate')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The session',
                headers: [new OA\Header(header: 'Location', description: 'The current-session path, `/api/v2/me/sessions/current`.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/SessionEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'account',
            'ork-policy' => ['name' => 'key'],
            'ork-cost' => 5,
            'ork-person-level' => false,
            'ork-max-body' => 4096,
            'ork-replaces' => ['Authorization/Authorize'],
        ]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $body = (array) ($request->input['body'] ?? []);
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $client = trim((string) ($body['client'] ?? ''));
        if ($client === '') {
            $client = trim((string) ($request->header('x-ork-client') ?? ''));
        }
        $client = $client === '' ? 'api' : $client;
        if (stripos($client, 'ApiKey/') === 0) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'reserved client label', null, [
                ['field' => 'body.client', 'code' => 'reserved', 'message' => 'Labels beginning with ApiKey/ are reserved.'],
            ]);
        }
        $keyId = $ctx->principal->keyId();
        $prefix = (string) ($ctx->principal->key['key_prefix'] ?? '');
        $label = substr($prefix === '' ? $client : $client . ' via ' . $prefix, 0, self::LABEL_MAX);

        if ($username === '') {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'blank username', null, [
                ['field' => 'body.username', 'code' => 'required', 'message' => 'The username cannot be blank.'],
            ]);
        }

        // The address bucket first, so a refused address costs no lookup. Then the username bucket, keyed on the
        // collation weight of the trimmed name for every attempt: names the database treats as one username share
        // a bucket, and the key never depends on whether the account exists, so a lockout reveals nothing.
        $limiter = $ctx->limiter();
        try {
            $limiter->loginIpGate($request->clientIp);
        } catch (Problem $p) {
            if ($p->status === 429) {
                $this->audit($ctx, $request, 'auth.login_ip_limited', Limiter::ipBucketId($request->clientIp));
            }
            throw $p;
        }
        $weight = $ctx->domain(\ApiDataAccount::class)->username_weight($username);
        if ($weight === null) {
            // cannot key the throttle: refuse rather than guess a bucket
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'login bucket unavailable', 'The service is temporarily unavailable.', [], ['Retry-After' => '5']);
        }
        if ($weight === '') {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'blank username', null, [
                ['field' => 'body.username', 'code' => 'required', 'message' => 'The username cannot be blank.'],
            ]);
        }
        $bucket = hash('sha256', $weight);
        try {
            $limiter->loginUserGate($bucket);
        } catch (Problem $p) {
            if ($p->status === 429) {
                $this->audit($ctx, $request, 'auth.login_locked', $bucket);
            }
            throw $p; // never reaches the credential check
        }

        $started = hrtime(true);
        $raw = \Ork3::$Lib->authorization->Authorize(['UserName' => $username, 'Password' => $password, 'Client' => $label, 'Token' => null]);
        $status = is_array($raw) && isset($raw['Status']['Status']) ? (int) $raw['Status']['Status'] : 1;
        if ($status === 4 || $status === 5) {
            $this->failLogin($ctx, $request, $bucket, $keyId, $started);
        }
        $result = DomainResult::nested($raw);
        if ($status === 3) {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'session not established', 'The session could not be established; try again.', [], ['Retry-After' => '5']);
        }
        if (!$result->isOk()) {
            $result->orThrow(); // unknown status: internal_error, domain text never reaches the client
        }
        $token = (string) (($result->payload()['Token'] ?? ''));
        if ($token === '') {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'login returned no token');
        }
        $limiter->loginSucceeded($bucket);

        $data = $this->sessionData($ctx, $token, (int) ($result->payload()['UserId'] ?? 0));
        return Result::created($data, 'Session', '/api/v2/me/sessions/current', Subject::player($data['player_id']));
    }

    #[OA\Post(
        path: '/v2/me/sessions/current/rotate',
        operationId: 'rotateCurrentSession',
        summary: 'Replace the current session token',
        description: 'Issues a new token for the session the request is signed with and retires the old one at once. The new token is returned only in this '
            . 'body and the answer is never stored or cached. The session keeps its age: rotation does not extend the 180-day absolute limit. '
            . 'Needs a Bearer session token; a key that acts as its owner has none and gets 403.',
        tags: ['Sessions'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The new session token', content: new OA\JsonContent(ref: '#/components/schemas/SessionEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function rotateCurrent(Request $request, Context $ctx): Result
    {
        SessionGuard::require($ctx);
        $new = (string) \Ork3::$Lib->authorization->RotateSession($ctx->token());
        if ($new === '') {
            throw new Problem(401, ErrorCodes::INVALID_TOKEN, 'session not rotated', 'The session is no longer valid.');
        }
        return Result::ok($this->sessionData($ctx, $new, $ctx->actorId()), 'Session', Subject::player($ctx->actorId()));
    }

    #[OA\Delete(
        path: '/v2/me/sessions/current',
        operationId: 'deleteCurrentSession',
        summary: 'Sign out of the current session',
        description: 'Ends the session the request is signed with; its token stops working at once. Other sessions of the player are untouched. '
            . 'Needs a Bearer session token; a key that acts as its owner has none and gets 403.',
        tags: ['Sessions'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 204, description: 'Signed out'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Authorization/DestroySession']]
    )]
    public function deleteCurrent(Request $request, Context $ctx): Result
    {
        SessionGuard::require($ctx);
        \Ork3::$Lib->authorization->DestroySession($ctx->token());
        return Result::noContent();
    }

    /** @return array{token:string,expires_at:string,absolute_expires_at:?string,player_id:int} */
    private function sessionData(Context $ctx, string $token, int $playerId): array
    {
        $summary = $ctx->domain(\ApiDataAccount::class)->session_summary($token);
        if ($summary === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'session row missing after creation');
        }
        $days = defined('ORK_API_SESSION_MAX_AGE_DAYS') ? (int) ORK_API_SESSION_MAX_AGE_DAYS : 180;
        $created = strtotime($summary['created']);
        return [
            'token' => $token,
            'expires_at' => $summary['expires'],
            'absolute_expires_at' => $days > 0 && $created !== false ? date('Y-m-d H:i:s', $created + $days * 86400) : null,
            'player_id' => $playerId,
        ];
    }

    /** Counts the failure, pads to the floor and answers the one generic 401. */
    private function failLogin(Context $ctx, Request $request, string $bucket, int $keyId, int $startedNs): never
    {
        $crossed = $ctx->limiter()->loginFailed($bucket, $keyId);
        $this->audit($ctx, $request, 'auth.login_failed', $bucket);
        if ($crossed['key_threshold']) {
            $this->audit($ctx, $request, 'auth.login_failed', 'key:' . $keyId, ['threshold' => 'key', 'limit' => Limits::LOGIN_KEY_FAILURES_PER_HOUR]);
        }
        if ($crossed['site_threshold']) {
            $this->audit($ctx, $request, 'auth.login_failed', 'site', ['threshold' => 'site', 'limit' => Limits::LOGIN_SITE_FAILURES_PER_HOUR]);
        }
        $left = self::FAILURE_FLOOR_NS - (hrtime(true) - $startedNs);
        if ($left > 0) {
            usleep((int) ceil($left / 1000));
        }
        throw new Problem(401, ErrorCodes::INVALID_CREDENTIALS, 'invalid credentials');
    }

    /** Security signal: the bucket id (player id or name hash), never the username or the password. */
    private function audit(Context $ctx, Request $request, string $event, string $bucket, array $detail = []): void
    {
        $ctx->domain(\ApiAudit::class)->write_event($event, [
            'api_key_id' => $ctx->principal->keyId(),
            'operation' => 'createSession',
            'request_id' => $request->requestId,
            'ip' => $request->clientIp,
            'status' => $event === 'auth.login_failed' ? 401 : 429,
            'bucket' => $bucket,
            'detail' => ['bucket' => $bucket] + $detail,
        ]);
    }
}
