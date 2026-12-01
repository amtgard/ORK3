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

/** Parks family, geographic reads (catalog section 5): meetings near a point, and the park map. Both public. */
final class ParksNearbyResource
{
    private const MAX_SPAN_DAYS = 31;
    private const DEFAULT_SPAN_DAYS = 14;
    private const DEFAULT_LIMIT = 25;

    #[OA\Get(
        path: '/v2/parks/nearby',
        operationId: 'listParksNearby',
        summary: 'Find park days near a point',
        description: 'Returns upcoming park meetings within a distance of a latitude and longitude, soonest first and then '
            . 'nearest first, between two dates (both inclusive; at most 31 days apart; defaults to the next 14 days). Each '
            . 'result is one park day expanded onto a date by its recurrence rule, with the distance to its meeting place. '
            . 'Active parks only. At most 100 results (default 25); the route is not paginated. Results are cached for 5 '
            . 'minutes with the coordinates rounded to two decimals (about a kilometre). Anyone may call it.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'lat', in: 'query', required: true, description: 'Latitude of the point, in degrees.', schema: new OA\Schema(type: 'number', minimum: -90, maximum: 90, example: 39.78)),
            new OA\Parameter(name: 'lng', in: 'query', required: true, description: 'Longitude of the point, in degrees.', schema: new OA\Schema(type: 'number', minimum: -180, maximum: 180, example: -89.65)),
            new OA\Parameter(name: 'distance_km', in: 'query', required: false, description: 'Search radius in kilometres.', schema: new OA\Schema(type: 'number', minimum: 1, maximum: 500, default: 40, example: 40)),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First date to include (default today, server time).', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-05')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last date to include; at most 31 days after `from` (default `from` plus 13 days).', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-19')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most results to return (the route is not paginated).', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25, example: 25)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The upcoming park days.', content: new OA\JsonContent(ref: '#/components/schemas/ParkNearbyDayListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Park/PlayAmtgard']]
    )]
    public function nearby(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        // Rounded to two decimals (about 1 km): the cache key and the computation use the same values, so a hit is
        // exactly what a miss would have computed.
        $lat = round((float) $q['lat'], 2);
        $lng = round((float) $q['lng'], 2);
        $distance = round((float) ($q['distance_km'] ?? 40), 1);
        $limit = (int) ($q['limit'] ?? self::DEFAULT_LIMIT);
        $from = isset($q['from']) ? (string) $q['from'] : gmdate('Y-m-d');
        $fromTs = strtotime($from . ' 00:00:00 UTC');
        $to = isset($q['to']) ? (string) $q['to'] : gmdate('Y-m-d', $fromTs + (self::DEFAULT_SPAN_DAYS - 1) * 86400);
        $toTs = strtotime($to . ' 00:00:00 UTC');
        if ($toTs < $fromTs || ($toTs - $fromTs) > self::MAX_SPAN_DAYS * 86400) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Invalid date range', null, [
                ['field' => 'query.to', 'code' => 'invalid', 'message' => '`to` must be on or after `from` and at most 31 days after it.'],
            ]);
        }

        $rows = $ctx->cached(
            ['lat' => $lat, 'lng' => $lng, 'distance_km' => $distance, 'from' => $from, 'to' => $to, 'limit' => $limit],
            300,
            fn (): array => $ctx->domain(\ApiDataParks::class)->nearby_park_days($lat, $lng, $distance, $from, $to, $limit)
        );

        return Result::collection(array_map(static fn (array $r): array => [
            'park_day_id' => $r['park_day_id'],
            'park_id' => $r['park_id'],
            'park_name' => $r['park_name'],
            'kingdom_id' => $r['kingdom_id'] > 0 ? $r['kingdom_id'] : null,
            'kingdom_name' => $r['kingdom_name'] === null || trim($r['kingdom_name']) === '' ? null : $r['kingdom_name'],
            'date' => $r['date'],
            'time' => preg_match('/^(\d{2}):(\d{2})/', $r['time'], $m) === 1 ? $m[1] . ':' . $m[2] : null,
            'purpose' => str_replace('-', '_', $r['purpose']),
            'description' => trim($r['description']) === '' ? null : $r['description'],
            'online' => $r['online'],
            'recurrence' => str_replace('-', '_', $r['recurrence']),
            'distance_km' => $r['distance_km'],
        ], $rows), 'ParkNearbyDay', null, static fn (): Subject => Subject::none());
    }

    #[OA\Get(
        path: '/v2/map/parks',
        operationId: 'listMapParks',
        summary: 'List active parks for the map',
        description: 'Returns every active park with its name, kingdom, kingdom map colour, city, province and coordinates, '
            . 'optionally only those of one kingdom: the data behind the website\'s park map. A park with no geocoded '
            . 'location is listed with null coordinates. Anyone may call it.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only parks of this kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The active parks.', content: new OA\JsonContent(ref: '#/components/schemas/ParkMapLocationListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Map/GetParkLocations']]
    )]
    public function mapParks(Request $request, Context $ctx): Result
    {
        $kingdomId = isset($request->input['query']['kingdom_id']) ? (int) $request->input['query']['kingdom_id'] : 0;
        // Map::GetParkLocations is safe to call: it reads the active parks and the kingdom list only, takes no
        // viewer, and its own 300 s cache is keyed by the request (kingdom filter), so it never depends on the caller.
        $raw = $ctx->domain(\Map::class)->GetParkLocations($kingdomId > 0 ? ['KingdomId' => $kingdomId] : []);
        $items = [];
        foreach ((array) ($raw['Parks'] ?? []) as $p) {
            [$lat, $lng] = self::latLng($p['Location'] ?? null);
            $items[] = [
                'park_id' => (int) $p['ParkId'],
                'name' => (string) $p['Name'],
                'kingdom_id' => (int) ($p['KingdomId'] ?? 0) > 0 ? (int) $p['KingdomId'] : null,
                'kingdom_name' => self::text($p['KingdomName'] ?? null),
                'kingdom_color' => self::text($p['KingdomColor'] ?? null),
                'parent_kingdom_id' => (int) ($p['ParentKingdomId'] ?? 0) > 0 ? (int) $p['ParentKingdomId'] : null,
                'city' => self::text($p['City'] ?? null),
                'province' => self::text($p['Province'] ?? null),
                'latitude' => $lat,
                'longitude' => $lng,
            ];
        }

        return Result::collection($items, 'ParkMapLocation', null, static fn (): Subject => Subject::none());
    }

    /** @return array{0:?float,1:?float} the geocoder JSON's point (or north-east bound), else none */
    private static function latLng(mixed $json): array
    {
        if (!is_string($json) || trim($json) === '') {
            return [null, null];
        }
        $loc = json_decode(stripslashes($json), true);
        $pt = is_array($loc) ? ($loc['location'] ?? ($loc['bounds']['northeast'] ?? null)) : null;
        if (!is_array($pt) || !is_numeric($pt['lat'] ?? null) || !is_numeric($pt['lng'] ?? null)) {
            return [null, null];
        }

        return [(float) $pt['lat'], (float) $pt['lng']];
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
