<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\ParkMapping;
use Ork\Api\V2\Support\Values;

/**
 * Parks family, read side (catalog section 5): search, one park and its recurring days.
 * Every route is public (the website shows all of this to a logged-out visitor).
 */
final class ParksResource
{
    /** Most rows without a `limit`: far above any one kingdom's parks (the list is not paginated). */
    private const MAX_ROWS = 1000;

    #[OA\Get(
        path: '/v2/parks',
        operationId: 'listParks',
        summary: 'List or search parks',
        description: 'Returns parks, optionally only those whose name contains the search text, those of one kingdom or all but one kingdom\'s. Retired parks are left out unless '
            . '`include_inactive=true`. They are ordered by name, or with `sort=title` highest park title first and then by name. The list is not paginated: at most '
            . '1000 parks (`limit` for fewer), and `meta.truncated` is true when more matched than were returned. An unknown `kingdom_id` is 404. Anyone may call it, with or without a key.',
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Text the park name contains (2 to 100 characters, case-insensitive).', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'dragon')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only parks of this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'exclude_kingdom_id', in: 'query', required: false, description: 'Leave out the parks of this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: 'True also lists retired parks.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: '`name` (the default), or `title` for the highest park title first.', schema: new OA\Schema(type: 'string', enum: ['name', 'title'], default: 'name', example: 'title')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most parks to return, for a search box; at most 1000 when not given.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200, example: 25)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The matching parks.', content: new OA\JsonContent(ref: '#/components/schemas/ParkSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Search/Park', 'SearchService/Park', 'Kingdom/GetParks'],
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when more parks matched than were returned.', 'example' => false]]]
    )]
    public function search(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $text = isset($q['q']) ? trim((string) $q['q']) : null;
        $kingdomId = isset($q['kingdom_id']) ? (int) $q['kingdom_id'] : null;
        if ($kingdomId !== null) {
            Exists::kingdom($ctx, $kingdomId);
        }
        $limit = (int) ($q['limit'] ?? self::MAX_ROWS);
        $rows = $ctx->domain(\ApiDataParks::class)->park_search(
            $text === '' ? null : $text,
            $kingdomId,
            isset($q['exclude_kingdom_id']) ? (int) $q['exclude_kingdom_id'] : null,
            (bool) ($q['include_inactive'] ?? false),
            ($q['sort'] ?? 'name') === 'title',
            $limit + 1
        );
        $truncated = count($rows) > $limit;
        $items = array_map(static fn (array $r): array => [
            'park_id' => $r['park_id'],
            'name' => $r['name'],
            'abbreviation' => Values::text($r['abbreviation']),
            'kingdom_id' => Values::id($r['kingdom_id']),
            'kingdom_name' => Values::text($r['kingdom_name']),
            'active' => $r['active'] === 'Active',
        ], array_slice($rows, 0, $limit));

        return Result::collection($items, 'ParkSummary', null, null, ['count' => count($items), 'truncated' => $truncated]);
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}',
        operationId: 'getPark',
        summary: 'Get a park',
        description: 'Returns one park: its name, rank title, kingdom, heraldry, website, meeting place (address, map link and '
            . 'coordinates), directions and description. All of it is shown on the park page to a logged-out visitor. Retired '
            . 'parks are returned with `active` false. Anyone may call it.',
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The park.', content: new OA\JsonContent(ref: '#/components/schemas/ParkEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Park/GetParkShortInfo', 'Park/GetParkDetails']]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];

        return Result::ok(ParkMapping::park($ctx, $parkId), 'Park', Subject::park($parkId));
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/days',
        operationId: 'listParkDays',
        summary: 'List a park\'s recurring days',
        description: 'Returns the park\'s recurring meeting days (park days, fighter practice, arts days and others), each with '
            . 'its recurrence rule, wall-clock start time and, when it meets somewhere other than the park\'s usual place, the '
            . 'alternate location. The start time is local to the park and is never converted. A park with no days returns an '
            . 'empty list. Anyone may call it.',
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The park\'s days.', content: new OA\JsonContent(ref: '#/components/schemas/ParkDayListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Park/GetParkDays']]
    )]
    public function listDays(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        Exists::park($ctx, $parkId);

        return Result::collection(ParkMapping::days($ctx, $parkId), 'ParkDay', null, static fn (): Subject => Subject::park($parkId));
    }
}
