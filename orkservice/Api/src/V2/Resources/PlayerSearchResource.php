<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\SearchAuthority;

/**
 * Player search (catalog section 3, `GET /players`, ruling P2-12). New bound queries in ApiDataSearch replace the
 * legacy SearchService::ScopedPlayerSearch, which matched real names and usernames for anyone.
 *
 * Matching rule: persona for every caller; given name, surname and username only for an admin, or an officer over
 * the kingdom or park named in the request, and then only for players of that kingdom or park
 * (SearchAuthority::names). The response is a PlayerSummary per hit: no username, email or real name.
 */
final class PlayerSearchResource
{
    private const DEFAULT_LIMIT = 20;
    private const SCOPES = ['global', 'kingdom_own', 'kingdom_exclude', 'kingdom_all', 'park_own', 'park_exclude', 'park_all'];

    #[OA\Get(
        path: '/v2/players',
        operationId: 'listPlayers',
        summary: 'Search players by persona',
        description: 'Finds players whose persona contains the search text, at most `limit` (50) of them, ordered active first, then '
            . 'the preferred park and kingdom, then persona. Every hit is a short summary: persona, home park and kingdom and status '
            . 'flags; the response never contains a username, email or real name. Retired players are left out unless '
            . '`include_inactive` is true, suspended players unless `include_suspended` is true, and Legends unless `include_legends` is true. `scope` narrows or ranks by a home kingdom or park: `kingdom_own` and '
            . '`park_own` list only that kingdom (and its principalities) or park, `*_exclude` everyone else, `*_all` everyone with that kingdom or park first '
            . '(`kingdom_*` needs `kingdom_id`, `park_*` needs `park_id`; with `global`, the ids only rank). Players are matched by '
            . 'persona only, except for an officer or admin: with a session token, an officer of the kingdom or park named by '
            . '`kingdom_id` or `park_id` also matches the given name, surname and username of that kingdom\'s (and its principalities\') or park\'s own players, '
            . 'including restricted ones, and an admin whose key has the admin:read scope matches them everywhere. There is no cursor: narrow the search instead.',
        tags: ['Players'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: true, description: 'Search text, 2 to 100 characters, matched anywhere in the persona.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'bold')),
            new OA\Parameter(name: 'scope', in: 'query', required: false, description: 'How `kingdom_id` or `park_id` applies: only inside it (`*_own`), only outside it (`*_exclude`), everyone with it first (`*_all`), or just ranked (`global`, the default).', schema: new OA\Schema(type: 'string', enum: self::SCOPES, default: 'global', example: 'park_own')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'A kingdom id: required by the `kingdom_*` scopes, a ranking preference otherwise.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'A park id: required by the `park_*` scopes, a ranking preference otherwise.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: 'Also list retired (inactive) players.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'include_suspended', in: 'query', required: false, description: 'Also list suspended players.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'include_legends', in: 'query', required: false, description: 'Also list Legends (In Memoriam profiles). Hidden by default for every caller.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most hits to return, 1 to 50.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50, default: 20, example: 20)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The matching players.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerSummaryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'players:read',
            'ork-policy' => ['name' => 'key'],
            'ork-cost' => 1,
            'ork-person-level' => true,
            'ork-replaces' => ['SearchService/Player', 'SearchService/ScopedPlayerSearch', 'Search/Player'],
        ]
    )]
    public function list(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'];
        $q = trim((string) $query['q']);
        if (mb_strlen($q) < 2) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'search text too short', null, [
                ['field' => 'query.q', 'code' => 'min_length', 'message' => 'Search text must be at least 2 characters after trimming.'],
            ]);
        }
        $scope = (string) ($query['scope'] ?? 'global');
        $kingdomId = (int) ($query['kingdom_id'] ?? 0);
        $parkId = (int) ($query['park_id'] ?? 0);
        if (str_starts_with($scope, 'kingdom_') && $kingdomId < 1) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'kingdom_id required', null, [
                ['field' => 'query.kingdom_id', 'code' => 'required', 'message' => 'A kingdom_id is required with a kingdom_* scope.'],
            ]);
        }
        if (str_starts_with($scope, 'park_') && $parkId < 1) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'park_id required', null, [
                ['field' => 'query.park_id', 'code' => 'required', 'message' => 'A park_id is required with a park_* scope.'],
            ]);
        }

        // Who may match real names and usernames is decided from the caller's own authority, never the request.
        $names = SearchAuthority::names($ctx, $kingdomId, $parkId);
        $rows = $ctx->domain(\ApiDataSearch::class)->player_matches(
            $q,
            (int) ($query['limit'] ?? self::DEFAULT_LIMIT),
            (bool) ($query['include_inactive'] ?? false),
            (bool) ($query['include_suspended'] ?? false),
            (bool) ($query['include_legends'] ?? false),
            $scope,
            $kingdomId,
            $parkId,
            $names['all'],
            $names['kingdom_id'],
            $names['park_id']
        );

        // A per-person collection: the officer-tier `banned` flag is decided against each hit's own home.
        return Result::collection(
            array_map(self::mapPlayer(...), $rows),
            'PlayerSummary',
            null,
            static fn (array $item): Subject => Subject::player((int) $item['player_id']),
            ['count' => count($rows)]
        );
    }

    /** @param array<string,mixed> $r */
    private static function mapPlayer(array $r): array
    {
        return [
            'player_id' => (int) $r['mundane_id'],
            'persona' => (string) $r['persona'],
            'park_id' => SearchAuthority::id($r['park_id'] ?? null),
            'park_name' => SearchAuthority::text($r['park_name'] ?? null),
            'kingdom_id' => SearchAuthority::id($r['kingdom_id'] ?? null),
            'kingdom_name' => SearchAuthority::text($r['kingdom_name'] ?? null),
            'active' => (int) ($r['active'] ?? 0) === 1,
            'suspended' => (int) ($r['suspended'] ?? 0) === 1,
            'is_legend' => (int) ($r['is_legend'] ?? 0) === 1,
            'banned' => (int) ($r['banned'] ?? 0) === 1,
        ];
    }
}
