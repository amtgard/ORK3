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
use Ork\Api\RateLimit\Limits;
use Ork\Api\V2\Support\ReportSupport as RS;

/**
 * Reports family, aggregate reports B, part 3 (catalog section 13, R-13.3): the beltline explorer data, tournaments and
 * the park distance matrix. All three are signed-in reports (U-P2-1); the policy runs before the cache (P2-35).
 */
final class ReportsSpecialResource
{
    private const TTL = 600;
    private const MAX_RELATIONSHIPS = 3000;

    #[OA\Get(
        path: '/v2/reports/beltline',
        operationId: 'getReportsBeltline',
        summary: 'Get the beltline explorer data of a kingdom',
        description: 'Returns every squire, page, man-at-arms and woman-at-arms award that is not revoked (across all kingdoms, by recipient persona, cut at 3000 rows: `truncated`), '
            . 'the knights of the given kingdom (and its counted principalities), and the kinds of knighthood every knight of the order holds. This is the data behind the Beltline Explorer. '
            . 'Names individual players, so a signed-in caller is required. Charged 5; cached on the server for 10 minutes. Any signed-in caller may read any kingdom\'s beltline here, whatever their own kingdom, while one player\'s beltline (`GET /v2/players/{player_id}/beltline`) is only for that player and their officers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: true, description: 'The kingdom whose knights are listed.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The beltline data.', content: new OA\JsonContent(ref: '#/components/schemas/ReportBeltlineEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-replaces' => ['Report/BeltlineData']]
    )]
    public function beltline(Request $request, Context $ctx): Result
    {
        $k = (int) $request->input['query']['kingdom_id'];
        $res = RS::runObject($ctx, ['kingdom_id' => $k], self::TTL, function () use ($ctx, $k): array {
            $r = (array) $ctx->domain(\Report::class)->BeltlineData(['KingdomId' => $k]);
            $links = is_array($r['Relationships'] ?? null) ? array_values($r['Relationships']) : [];
            if ($links === [] && (array) ($r['Knights'] ?? []) === []) {
                // Empty on every list means a failed query as likely as an empty order: answer it, never cache it.
                RS::uncached(['kingdom_id' => $k, 'relationships' => [], 'knights' => [], 'knight_types' => [], 'truncated' => false]);
            }
            $truncated = count($links) > self::MAX_RELATIONSHIPS;
            $types = [];
            foreach ((array) ($r['KnightTypes'] ?? []) as $pid => $list) {
                $types[] = ['player_id' => (int) $pid, 'types' => array_values(array_map('strval', (array) $list))];
            }

            return [
                'kingdom_id' => $k,
                'relationships' => array_map(static fn (array $l): array => [
                    'recipient_id' => (int) $l['RecipientId'],
                    'recipient_persona' => (string) $l['RecipientPersona'],
                    'giver_id' => RS::id($l['GiverId'] ?? null),
                    'giver_persona' => RS::text($l['GiverPersona'] ?? null),
                    'title_name' => (string) $l['TitleName'],
                    'peerage' => RS::text($l['Peerage'] ?? null),
                    'date' => RS::date($l['Date'] ?? null),
                ], $truncated ? array_slice($links, 0, self::MAX_RELATIONSHIPS) : $links),
                'knights' => array_map(static fn (array $n): array => ['player_id' => (int) $n['MundaneId'], 'persona' => (string) $n['Persona']], array_values((array) ($r['Knights'] ?? []))),
                'knight_types' => $types,
                'truncated' => $truncated,
            ];
        });

        return Result::ok($res, 'ReportBeltline', Subject::none());
    }

    #[OA\Get(
        path: '/v2/reports/tournaments',
        operationId: 'listReportsTournaments',
        summary: 'List tournaments',
        description: 'Returns tournaments, newest first, narrowed by every filter given: a kingdom or park (the tournament\'s own or its event\'s), an event, or one event occurrence. '
            . 'At most `limit` rows (default 100, at most 200; the whole table is about 150 rows); the route is not paginated. The name of a draft event is never shown. '
            . 'Names no player but is members-only on the website, so a signed-in caller is required. Charged 5; cached on the server for 10 minutes.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only tournaments of this kingdom or of its events.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Only tournaments of this park or of its events.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'event_id', in: 'query', required: false, description: 'Only tournaments of this event.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 21)),
            new OA\Parameter(name: 'occurrence_id', in: 'query', required: false, description: 'Only tournaments of this event occurrence.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 88)),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most rows to return (the route is not paginated).', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200, default: 100, example: 100)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The tournaments.', content: new OA\JsonContent(ref: '#/components/schemas/ReportTournamentListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-replaces' => ['Report/TournamentReport']]
    )]
    public function tournaments(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $k = (int) ($q['kingdom_id'] ?? 0);
        $p = (int) ($q['park_id'] ?? 0);
        $e = (int) ($q['event_id'] ?? 0);
        $o = (int) ($q['occurrence_id'] ?? 0);
        $limit = (int) ($q['limit'] ?? 100);
        $res = RS::run($ctx, ['kingdom_id' => $k, 'park_id' => $p, 'event_id' => $e, 'occurrence_id' => $o, 'limit' => $limit], self::TTL, fn (): array => array_map(
            static function (array $r): array {
                $dt = (string) $r['date_time'];

                return [
                    'tournament_id' => $r['tournament_id'],
                    'name' => $r['name'],
                    'description' => RS::text($r['description']),
                    'url' => RS::text($r['url']),
                    'date_time' => preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $dt, $m) === 1 && $m[1] !== '0000-00-00' ? $m[1] . 'T' . $m[2] : null,
                    'kingdom_id' => RS::id($r['kingdom_id']),
                    'kingdom_name' => RS::text($r['kingdom_name']),
                    'park_id' => RS::id($r['park_id']),
                    'park_name' => RS::text($r['park_name']),
                    'occurrence_id' => RS::id($r['occurrence_id']),
                    'event_name' => RS::text($r['event_name']),
                ];
            },
            $ctx->domain(\ApiDataReports::class)->tournament_rows($k, $p, $e, $o, $limit)
        ));

        return Result::collection($res['rows'], 'ReportTournament', null, static fn (): Subject => Subject::none(), ['count' => count($res['rows'])]);
    }

    #[OA\Get(
        path: '/v2/reports/park-distance-matrix',
        operationId: 'getReportsParkDistanceMatrix',
        summary: 'Get the distances between the parks of a kingdom',
        description: 'Returns the straight-line distance in miles between every pair of active, geocoded parks of one kingdom, as the parks in name order and a square matrix aligned to them. '
            . 'Charged 25, and each call counts against a per-caller daily allowance (50 calls a day; 429 with `Retry-After` when spent); a cached answer is cheap for the server but still counts. '
            . 'Cached on the server for 10 minutes. A signed-in caller is required.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: true, description: 'The kingdom whose parks are measured.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The distance matrix.', content: new OA\JsonContent(ref: '#/components/schemas/ReportParkDistanceMatrixEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 25, 'ork-replaces' => ['Report/GetParkDistanceMatrix']]
    )]
    public function parkDistanceMatrix(Request $request, Context $ctx): Result
    {
        $k = (int) $request->input['query']['kingdom_id'];
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($k) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        // The per-actor daily allowance (P2-01d): one unit a call, 50 a day. Charged on every call, cached or not.
        $day = $ctx->limiter()->hitDay('distance_matrix', (string) $ctx->actorId(), Limits::DISTANCE_MATRIX_PER_ACTOR_DAY);
        if (!$day['allowed']) {
            throw new Problem(429, ErrorCodes::RATE_LIMITED, 'Daily distance matrix allowance spent', 'You have used today\'s allowance of distance matrix reports; try again tomorrow.', [], ['Retry-After' => (string) max(1, (int) $day['reset'])]);
        }
        $res = RS::runObject($ctx, ['kingdom_id' => $k], self::TTL, function () use ($ctx, $k): array {
            $r = (array) $ctx->domain(\Report::class)->GetParkDistanceMatrix(['KingdomId' => $k]);
            $parks = [];
            $order = [];
            foreach ((array) ($r['Parks'] ?? []) as $id => $p) {
                $order[] = (int) $id;
                $parks[] = ['park_id' => (int) $id, 'name' => (string) $p['Name'], 'city' => RS::text($p['City'] ?? null), 'province' => RS::text($p['Province'] ?? null)];
            }
            if ($parks === []) {
                RS::uncached(['kingdom_id' => $k, 'parks' => [], 'miles' => []]); // no parks and a failed query look the same
            }
            $matrix = (array) ($r['Matrix'] ?? []);
            $miles = [];
            foreach ($order as $row) {
                $line = [];
                foreach ($order as $col) {
                    $line[] = $row === $col || !isset($matrix[$row][$col]) ? null : (float) $matrix[$row][$col];
                }
                $miles[] = $line;
            }

            return ['kingdom_id' => $k, 'parks' => $parks, 'miles' => $miles];
        });

        return Result::ok($res, 'ReportParkDistanceMatrix', Subject::none());
    }
}
