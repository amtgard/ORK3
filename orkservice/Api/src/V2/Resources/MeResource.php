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
use Ork\Api\V2\Support\SessionGuard;

/** The signed-in player and their sessions and grants (catalog section 2). The actor is always the Principal's. */
final class MeResource
{
    private const TYPES = ['park' => 'Park', 'kingdom' => 'Kingdom', 'event' => 'Event', 'unit' => 'Unit', 'admin' => 'admin'];

    #[OA\Get(
        path: '/v2/me',
        operationId: 'getMe',
        summary: 'Get the signed-in player',
        description: 'Returns the player behind the Bearer token: id, persona, home park and kingdom, the session\'s expiry and client label, and the scopes '
            . 'this request may use. It never rotates the token and does not extend the session beyond the ordinary sliding of any call.',
        tags: ['Me'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The signed-in player', content: new OA\JsonContent(ref: '#/components/schemas/MeEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Authorization/WhoAmI']]
    )]
    public function getMe(Request $request, Context $ctx): Result
    {
        $actor = $ctx->actorId();
        $account = $ctx->domain(\ApiDataAccount::class);
        $profile = $account->me_profile($actor);
        if ($profile === null) {
            throw new Problem(401, ErrorCodes::INVALID_TOKEN, 'actor not found', 'The account no longer exists.');
        }
        $viaSession = $ctx->principal->actorVia === 'session';
        $session = $viaSession ? $account->session_summary($ctx->token()) : null; // an acting key's session is ephemeral: not shown
        return Result::ok($profile + [
            'acting_via' => $viaSession ? 'session' : 'service_key',
            'session_expires_at' => $session['expires'] ?? null,
            'session_client' => $session['client'] ?? null,
            'key_scopes' => array_values($ctx->principal->scopes),
        ], 'Me', Subject::player($actor));
    }

    #[OA\Get(
        path: '/v2/me/sessions',
        operationId: 'listMySessions',
        summary: 'List my live sessions',
        description: 'Lists the signed-in player\'s live device sessions, most recently used first, with `current` marking the one this request uses. '
            . 'Tokens are never returned. Needs a Bearer session token. The list is bounded (a player keeps a handful of sessions), so it has no cursor.',
        tags: ['Me'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The sessions', content: new OA\JsonContent(ref: '#/components/schemas/SessionEntryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Authorization/ListSessionsForToken']]
    )]
    public function listSessions(Request $request, Context $ctx): Result
    {
        SessionGuard::require($ctx);
        $rows = DomainResult::raw(\Ork3::$Lib->authorization->ListSessionsForToken($ctx->token()))->payload() ?? [];
        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'session_id' => (int) $r['session_id'],
                'created' => (string) $r['created'],
                'last_seen' => (string) $r['last_seen'],
                'client' => (string) $r['user_agent'],
                'ip' => (string) $r['ip'],
                'current' => (bool) $r['current'],
            ];
        }
        $actor = Subject::player($ctx->actorId());
        return Result::collection($items, 'SessionEntry', null, static fn (): Subject => $actor, ['count' => count($items)]);
    }

    #[OA\Delete(
        path: '/v2/me/sessions',
        operationId: 'deleteMySessions',
        summary: 'Sign out of every session',
        description: 'Ends every session of the signed-in player ("log out everywhere"), this one included. With `except=current` the session this request '
            . 'uses is kept. Needs a Bearer session token.',
        tags: ['Me'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'except', in: 'query', required: false, description: 'Set to `current` to keep the session making this request.', schema: new OA\Schema(type: 'string', enum: ['current'], example: 'current')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'The sessions were ended'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Authorization/DestroySessionsForUser']]
    )]
    public function deleteSessions(Request $request, Context $ctx): Result
    {
        SessionGuard::require($ctx);
        $keep = ($request->input['query']['except'] ?? '') === 'current';
        DomainResult::flat(\Ork3::$Lib->authorization->DestroySessionsForUser(['Token' => $ctx->token(), 'KeepCurrent' => $keep]))->orThrow();
        return Result::noContent();
    }

    #[OA\Get(
        path: '/v2/me/authorizations',
        operationId: 'listMyAuthorizations',
        summary: 'List my grants',
        description: 'Lists the officer and staff grants the signed-in player holds, each with the name of the park, kingdom, event or unit it applies to. '
            . 'At most 500 grants are returned (no player holds anywhere near that many). Only the caller\'s own grants are ever listed.',
        tags: ['Me'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The grants', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Authorization/GetAuthorizations']]
    )]
    public function listAuthorizations(Request $request, Context $ctx): Result
    {
        $items = $ctx->domain(\ApiDataAccount::class)->own_authorizations($ctx->actorId());
        $actor = Subject::player($ctx->actorId());
        return Result::collection($items, 'Authorization', null, static fn (): Subject => $actor, ['count' => count($items)]);
    }

    #[OA\Post(
        path: '/v2/me/authorization-checks',
        operationId: 'createMyAuthorizationCheck',
        summary: 'Check my own authority',
        description: 'Answers whether the signed-in player holds a role (`edit` or `create`) over a park, kingdom, event or unit, directly or through a parent '
            . 'scope, or global admin authority with type `admin`. It always asks about the caller; nothing is created and nothing changes.',
        tags: ['Me'],
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationCheckInput')),
        responses: [
            new OA\Response(response: 200, description: 'The answer', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationCheckEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['AuthorizationGate/HasAuthority']]
    )]
    public function createAuthorizationCheck(Request $request, Context $ctx): Result
    {
        $body = (array) ($request->input['body'] ?? []);
        $type = (string) $body['type'];
        $role = (string) $body['role'];
        $id = $type === 'admin' ? 0 : (int) ($body['id'] ?? 0);
        if ($type !== 'admin' && $id < 1) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'id required', null, [
                ['field' => 'body.id', 'code' => 'required', 'message' => 'An id of 1 or more is required unless the type is admin.'],
            ]);
        }
        $allowed = $ctx->domain(\AuthorizationGate::class)->check($ctx->actorId(), self::TYPES[$type], $id, $role);
        return Result::ok(['type' => $type, 'id' => $id, 'role' => $role, 'authorized' => $allowed], 'AuthorizationCheck', Subject::player($ctx->actorId()));
    }
}
