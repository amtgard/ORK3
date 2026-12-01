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

    private const ROLES = ['Monarch' => 'monarch', 'Regent' => 'regent', 'Prime Minister' => 'prime_minister', 'Champion' => 'champion', 'GMR' => 'gmr'];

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
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Search/Park']]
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
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Park/GetParkShortInfo', 'Park/GetParkDetails']]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        $park = $ctx->domain(\Park::class);
        // Both return a NESTED status; a failure after the existence check is a real error, not a 404.
        $d = DomainResult::nested($park->GetParkDetails(['ParkId' => $parkId]))->orThrow()->payload();
        $short = DomainResult::nested($park->GetParkShortInfo(['ParkId' => $parkId]))->orThrow()->payload();
        $kingdom = (array) ($short['KingdomInfo'] ?? []);
        $heraldry = '';
        if ((int) ($d['HasHeraldry'] ?? 0) === 1) {
            $heraldry = (string) ($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => 'Park', 'Id' => $parkId])['Url'] ?? '');
        }
        [$lat, $lng] = self::latLng($d['Location'] ?? null);

        return Result::ok([
            'park_id' => $parkId,
            'name' => (string) ($d['ParkName'] ?? ''),
            'abbreviation' => self::text($d['Abbreviation'] ?? null),
            'kingdom_id' => self::id($d['KingdomId'] ?? null),
            'kingdom_name' => self::text($kingdom['KingdomName'] ?? null),
            'active' => ($d['Active'] ?? '') === 'Active',
            'park_title' => self::text($d['ParkTitle'] ?? null),
            'heraldry_url' => self::text($heraldry),
            'website_url' => self::text($d['Url'] ?? null),
            'address' => self::text($d['Address'] ?? null),
            'city' => self::text($d['City'] ?? null),
            'province' => self::text($d['Province'] ?? null),
            'postal_code' => self::text($d['PostalCode'] ?? null),
            'map_url' => self::text($d['MapUrl'] ?? null),
            'latitude' => $lat,
            'longitude' => $lng,
            'directions' => self::plain($d['Directions'] ?? null),
            'description' => self::plain($d['Description'] ?? null),
        ], 'Park', Subject::park($parkId));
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
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Park/GetParkDays']]
    )]
    public function listDays(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        // GetParkDays answers status 4 (InvalidParameter) when the park has no days; the park exists (checked
        // above), so that is an empty list. Any other non-zero status is a real failure.
        $raw = $ctx->domain(\Park::class)->GetParkDays(['ParkId' => $parkId]);
        $days = [];
        if ((int) ($raw['Status']['Status'] ?? 1) === 0) {
            $days = (array) ($raw['ParkDays'] ?? []);
        } elseif ((int) ($raw['Status']['Status'] ?? 1) !== 4) {
            DomainResult::nested($raw)->orThrow();
        }

        return Result::collection(array_map(self::mapDay(...), $days), 'ParkDay', null, static fn (): Subject => Subject::park($parkId));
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
            'ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => true, 'ork-replaces' => ['Park/GetOfficers'],
            'ork-actor-adds' => 'the officers\' real given names and surnames when the caller holds officer authority over them',
        ]
    )]
    public function listOfficers(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        // GetOfficers answers status 4 when the park has no officers (a vacant park): an empty list, since the park
        // exists. The token lets the domain blank the real names for a caller without authority; the Presenter
        // applies the officer tier again per person.
        $raw = $ctx->domain(\Park::class)->GetOfficers(['ParkId' => $parkId, 'Token' => $ctx->token()]);
        $officers = [];
        if ((int) ($raw['Status']['Status'] ?? 1) === 0) {
            $officers = (array) ($raw['Officers'] ?? []);
        } elseif ((int) ($raw['Status']['Status'] ?? 1) !== 4) {
            DomainResult::nested($raw)->orThrow();
        }
        $items = [];
        foreach ($officers as $o) {
            $role = self::ROLES[(string) ($o['OfficerRole'] ?? '')] ?? null;
            if ($role === null || (int) ($o['MundaneId'] ?? 0) <= 0) {
                continue;
            }
            $items[] = [
                'role' => $role,
                'player_id' => (int) $o['MundaneId'],
                'persona' => (string) ($o['Persona'] ?? ''),
                'given_name' => self::text($o['GivenName'] ?? null),
                'surname' => self::text($o['Surname'] ?? null),
            ];
        }

        // Each officer is a person: the officer-tier names are decided against that player's own home park.
        return Result::collection($items, 'Officer', null, static fn (array $item): Subject => Subject::player($item['player_id']));
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** A public route with a path id answers its own 404. */
    private function requirePark(Context $ctx, int $parkId): void
    {
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
    }

    /** @param array<string,mixed> $d */
    private static function mapDay(array $d): array
    {
        $weekDay = (string) ($d['WeekDay'] ?? '');
        [$lat, $lng] = (int) ($d['AlternateLocation'] ?? 0) === 1 ? self::latLng($d['Location'] ?? null) : [null, null];
        $start = (string) ($d['StartDate'] ?? '');

        return [
            'park_day_id' => (int) $d['ParkDayId'],
            'park_id' => (int) $d['ParkId'],
            'recurrence' => str_replace('-', '_', (string) $d['Recurrence']),
            'week_day' => in_array($weekDay, ['', 'None'], true) ? null : strtolower($weekDay),
            'week_of_month' => self::id($d['WeekOfMonth'] ?? null),
            'month_day' => self::id($d['MonthDay'] ?? null),
            'week_interval' => self::id($d['WeekInterval'] ?? null),
            'start_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) === 1 && $start > '1000-01-01' ? $start : null,
            'time' => self::clock($d['Time'] ?? null),
            'purpose' => str_replace('-', '_', (string) $d['Purpose']),
            'description' => self::text($d['Description'] ?? null),
            'online' => (int) ($d['Online'] ?? 0) === 1,
            'alternate_location' => (int) ($d['AlternateLocation'] ?? 0) === 1,
            'address' => self::text($d['Address'] ?? null),
            'city' => self::text($d['City'] ?? null),
            'province' => self::text($d['Province'] ?? null),
            'postal_code' => self::text($d['PostalCode'] ?? null),
            'map_url' => self::text($d['MapUrl'] ?? null),
            'location_url' => self::text($d['LocationUrl'] ?? null),
            'latitude' => $lat,
            'longitude' => $lng,
        ];
    }

    /** `HH:MM:SS` to `HH:MM`; the wall-clock time is never converted. */
    private static function clock(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^(\d{2}):(\d{2})/', $v, $m) === 1 ? $m[1] . ':' . $m[2] : null;
    }

    /**
     * The geocoder JSON the park and park-day tables store: `{"location":{"lat":..,"lng":..}}`, or only bounds
     * (the website reads the north-east corner then). Anything else is "no coordinates".
     *
     * @return array{0:?float,1:?float}
     */
    private static function latLng(mixed $json): array
    {
        if (!is_string($json) || trim($json) === '') {
            return [null, null];
        }
        $loc = json_decode(stripslashes($json), true);
        if (!is_array($loc)) {
            return [null, null];
        }
        $pt = $loc['location'] ?? ($loc['bounds']['northeast'] ?? null);
        if (!is_array($pt) || !is_numeric($pt['lat'] ?? null) || !is_numeric($pt['lng'] ?? null)) {
            return [null, null];
        }

        return [(float) $pt['lat'], (float) $pt['lng']];
    }

    /** Domain text that went through nl2br: back to plain text with line breaks. */
    private static function plain(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $s = trim(preg_replace('#<br\s*/?>#i', '', $v) ?? $v);

        return $s === '' ? null : $s;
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
