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
use Ork\Api\V2\Support\ParkMapping;

/**
 * Parks family, read side (catalog section 5): search, one park, its recurring days and its officers.
 * Every route is public (the website shows all of this to a logged-out visitor); the officers route is the one
 * whose output widens with a signed-in caller (real names).
 */
final class ParksResource
{
    /** Hard cap on `GET /parks` (the route has no cursor; the query caps it). */
    private const SEARCH_MAX = 100;
    private const SEARCH_DEFAULT = 25;

    #[OA\Get(
        path: '/v2/parks',
        operationId: 'listParks',
        summary: 'Search parks',
        description: 'Returns parks whose name contains the search text, ordered by name, optionally only those of one kingdom or '
            . 'all but one kingdom. Retired parks are included and flagged. With no search text it lists parks up to the limit. '
            . 'The result is capped at 100 parks and is not paginated: narrow it with `q` or `kingdom_id`. Anyone may call it.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Text the park name contains (2 to 100 characters, case-insensitive).', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100, example: 'dragon')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only parks of this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'exclude_kingdom_id', in: 'query', required: false, description: 'Leave out the parks of this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most parks to return (the route is not paginated).', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25, example: 25)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The matching parks.', content: new OA\JsonContent(ref: '#/components/schemas/ParkSummaryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Search/Park']]
    )]
    public function search(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $text = isset($q['q']) ? trim((string) $q['q']) : null;
        $rows = $ctx->domain(\ApiDataParks::class)->park_search(
            $text === '' ? null : $text,
            isset($q['kingdom_id']) ? (int) $q['kingdom_id'] : null,
            isset($q['exclude_kingdom_id']) ? (int) $q['exclude_kingdom_id'] : null,
            min(self::SEARCH_MAX, (int) ($q['limit'] ?? self::SEARCH_DEFAULT))
        );

        return Result::collection(array_map(static fn (array $r): array => [
            'park_id' => $r['park_id'],
            'name' => $r['name'],
            'abbreviation' => self::text($r['abbreviation']),
            'kingdom_id' => self::id($r['kingdom_id']),
            'kingdom_name' => self::text($r['kingdom_name']),
            'active' => $r['active'] === 'Active',
        ], $rows), 'ParkSummary', null, static fn (): Subject => Subject::none());
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}',
        operationId: 'getPark',
        summary: 'Get a park',
        description: 'Returns one park: its name, rank title, kingdom, heraldry, website, meeting place (address, map link and '
            . 'coordinates), directions and description. All of it is shown on the park page to a logged-out visitor. Retired '
            . 'parks are returned with `active` false. Anyone may call it.',
        tags: ['Parks'],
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
        tags: ['Parks'],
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
        $this->requirePark($ctx, $parkId);

        return Result::collection(ParkMapping::days($ctx, $parkId), 'ParkDay', null, static fn (): Subject => Subject::park($parkId));
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/officers',
        operationId: 'listParkOfficers',
        summary: 'List a park\'s officers',
        description: 'Returns the park\'s officers (monarch, regent, prime minister, champion, GMR) in that order: the office, '
            . 'the officer\'s player id and persona. A vacant park returns an empty list. Anyone may call it; real names are '
            . 'officer tier and email is never returned.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The park\'s officers.', content: new OA\JsonContent(ref: '#/components/schemas/OfficerListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Park/GetOfficers'],
            'ork-actor-adds' => 'the officers\' real given names and surnames when the caller holds officer authority over them',
        ]
    )]
    public function listOfficers(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);
        $items = ParkMapping::officers($ctx, $parkId);

        // The officer tier of the real names is edit authority over the park (its own officers and its kingdom's), so
        // the Subject is the park, as the kingdom list uses the kingdom (ruling J-2).
        return Result::collection($items, 'Officer', null, static fn (): Subject => Subject::park($parkId), ['count' => count($items)]);
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** A public route with a path id answers its own 404. */
    private function requirePark(Context $ctx, int $parkId): void
    {
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
    }

    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }
}
