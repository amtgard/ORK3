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
use Ork\Api\V2\Support\EventMapping as M;
use Ork\Api\V2\Support\EventPageData;
use Ork\Api\V2\Support\EventVisibility;

/**
 * Events family, part 2 (catalog section 7; task R-05.2): occurrences, the occurrence page bundle, RSVP counts and
 * nearby occurrences. Every occurrence route applies the one draft rule (P2-28) through EventVisibility, and a child
 * occurrence id under an event path is pair-checked here (public routes carry no fact reference, P2-04).
 */
final class EventOccurrencesResource
{
    /** GetEventDetails has no LIMIT; the largest event in the production copy has 199 occurrences (P2-33). */
    private const MAX_OCCURRENCES = 1000;
    private const KM_PER_MILE = 1.609344;

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences',
        operationId: 'listEventOccurrences',
        summary: 'List an event\'s occurrences',
        description: 'Returns every dated occurrence of the event, latest start first (at most 1000; `meta.count` is the full '
            . 'number). A draft event answers 404 unless the caller may manage it. No credentials are needed for a published event.',
        tags: ['Events'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 200, description: 'The occurrences, latest start first.', content: new OA\JsonContent(ref: '#/components/schemas/EventOccurrenceListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 60,
            'ork-actor-adds' => 'the occurrences of draft events the caller may manage (the response is then `private, no-store`)',
            'ork-replaces' => ['Event/GetEventDetails'],
        ]
    )]
    public function listForEvent(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        EventVisibility::visibleEvent($ctx, $eventId);
        // GetEventDetails: NESTED status; InvalidParameter (4) when the event has no occurrence (P2-32: the event exists,
        // checked above, so that is an empty list). `Current => 0` always: the key is read unguarded (P2-30).
        $r = DomainResult::nested($ctx->domain(\Event::class)->GetEventDetails(['EventId' => $eventId, 'Current' => 0]));
        $rows = $r->isOk() ? (array) ($r->payload()['CalendarEventDetails'] ?? []) : self::emptyOnNoRows($r);
        $items = array_map(M::occurrence(...), $rows);
        // Latest start first, then newest id (the domain's own ORDER BY is not applied by its yapo find()).
        usort($items, static fn (array $a, array $b): int => [(string) $b['start'], $b['occurrence_id']] <=> [(string) $a['start'], $a['occurrence_id']]);
        return Result::collection(array_slice($items, 0, self::MAX_OCCURRENCES), 'EventOccurrence', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/occurrences/{occurrence_id}',
        operationId: 'getOccurrence',
        summary: 'Get an occurrence by id',
        description: 'Returns one occurrence looked up by its own id, without its event. An occurrence of a draft event answers '
            . '404 unless the caller may manage it. No credentials are needed for a published event.',
        tags: ['Events'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The occurrence.', content: new OA\JsonContent(ref: '#/components/schemas/EventOccurrenceEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-actor-adds' => 'occurrences of draft events the caller may manage',
            'ork-replaces' => ['Event/GetEventDetail', 'Search/CalendarDetail'],
        ]
    )]
    public function get(Request $request, Context $ctx): Result
    {
        $occurrenceId = $request->params['occurrence_id'];
        $scope = EventVisibility::visibleOccurrence($ctx, $occurrenceId);
        return Result::ok($this->occurrenceRow($ctx, $occurrenceId), 'EventOccurrence', Subject::event($scope['event_id']));
    }

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}',
        operationId: 'getEventOccurrence',
        summary: 'Get an occurrence with its page details',
        description: 'Returns one occurrence of the event with what its event page shows: the event, the venue park, fees, '
            . 'links, staff and schedule. Staff capability flags are shown to the event\'s officers and admins only. An '
            . 'occurrence that is not the event\'s, or of a draft event the caller may not manage, answers 404. No credentials '
            . 'are needed for a published event.',
        tags: ['Events'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The occurrence and its page details.', content: new OA\JsonContent(ref: '#/components/schemas/EventOccurrenceDetailEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-actor-adds' => 'occurrences of draft events the caller may manage, and staff capability flags for officers of the event',
        ]
    )]
    public function getForEvent(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        EventVisibility::visibleOccurrence($ctx, $occurrenceId, $eventId);
        $page = EventPageData::get($ctx, $eventId, $occurrenceId);
        $event = $ctx->domain(\ApiDataEvents::class)->event_rows([$eventId])[$eventId] ?? null;
        if (!is_array($event)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
        }
        $atPark = is_array($page['AtPark'] ?? null) ? $page['AtPark'] : [];

        return Result::ok([
            'event' => M::summary($event),
            'occurrence' => $this->occurrenceRow($ctx, $occurrenceId),
            'occurrence_count' => (int) ($page['CalendarDetailCount'] ?? 1),
            'venue_name' => M::text($atPark['Name'] ?? null),
            'venue_address' => M::text($atPark['Address'] ?? null),
            'venue_city' => M::text($atPark['City'] ?? null),
            'venue_province' => M::text($atPark['Province'] ?? null),
            'venue_postal_code' => M::text($atPark['PostalCode'] ?? null),
            'venue_location' => M::text($atPark['Location'] ?? null),
            'fees' => array_map(static fn (array $f): array => [
                'admission_type' => (string) ($f['AdmissionType'] ?? ''),
                'cost' => (float) ($f['Cost'] ?? 0),
            ], (array) ($page['EventFees'] ?? [])),
            'links' => array_map(static fn (array $l): array => [
                'title' => (string) ($l['Title'] ?? ''),
                'url' => (string) ($l['Url'] ?? ''),
                'icon' => M::text($l['Icon'] ?? null),
            ], (array) ($page['ExternalLinks'] ?? [])),
            'staff' => array_map(M::staff(...), (array) ($page['StaffList'] ?? [])),
            'schedule' => array_map(M::scheduleItem(...), (array) ($page['ScheduleList'] ?? [])),
        ], 'EventOccurrenceDetail', Subject::event($eventId));
    }

    #[OA\Get(
        path: '/v2/occurrences/rsvp-counts',
        operationId: 'listOccurrencesRsvpCounts',
        summary: 'Count RSVPs for several occurrences',
        description: 'Returns how many players are going to, or interested in, each listed occurrence (up to 100 ids), in the '
            . 'order asked. Ids that do not exist, and occurrences of draft events the caller may not manage, are left out. '
            . 'No credentials are needed.',
        tags: ['Events'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(
                name: 'ids',
                in: 'query',
                required: true,
                description: 'Occurrence ids, comma-separated (1 to 100).',
                style: 'form',
                explode: false,
                schema: new OA\Schema(type: 'array', minItems: 1, maxItems: 100, items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [412, 413])
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The counts, in the order asked.', content: new OA\JsonContent(ref: '#/components/schemas/EventRsvpCountsListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 60,
            'ork-actor-adds' => 'counts for occurrences of draft events the caller may manage (the response is then `private, no-store`)',
        ]
    )]
    public function rsvpCounts(Request $request, Context $ctx): Result
    {
        $ids = [];
        foreach ((array) ($request->input['query']['ids'] ?? []) as $id) {
            $ids[(int) $id] = (int) $id; // de-duplicated, order kept
        }
        $ids = array_values($ids);
        // Keep only existing occurrences whose event this caller may see (P2-28c): unknown and hidden look the same.
        $events = $ctx->domain(\ApiDataEvents::class)->occurrence_events($ids);
        $visible = [];
        foreach ($ids as $id) {
            $e = $events[$id] ?? null;
            if ($e !== null && (EventVisibility::isPublished($e['status']) || EventVisibility::canView($ctx, $e['event_id'], $id))) {
                $visible[] = $id;
            }
        }
        $items = [];
        if ($visible !== []) {
            // GetRsvpCountsBatch: NESTED status (_rsvpOkResponse); (int)-casts the ids into its own SQL.
            $r = DomainResult::nested($ctx->domain(\Event::class)->GetRsvpCountsBatch(['EventCalendarDetailIds' => $visible]))->orThrow();
            foreach ((array) ($r->payload()['Items'] ?? []) as $c) {
                $items[] = [
                    'occurrence_id' => (int) $c['EventCalendarDetailId'],
                    'going' => (int) ($c['Going'] ?? 0),
                    'interested' => (int) ($c['Interested'] ?? 0),
                    'total' => (int) ($c['Total'] ?? 0),
                ];
            }
        }
        return Result::collection($items, 'EventRsvpCounts');
    }

    #[OA\Get(
        path: '/v2/events/nearby',
        operationId: 'listEventsNearby',
        summary: 'List upcoming occurrences near a point',
        description: 'Returns current occurrences of published events starting in a date window (default: today to 90 days '
            . 'ahead, at most 366 days) within `distance_km` of a point, by week of start and then distance, at most `limit` '
            . '(default 12, at most 100). Draft events are never listed. Needs a signed-in player; costs 5.',
        tags: ['Events'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'lat', in: 'query', required: true, description: 'Latitude of the point.', schema: new OA\Schema(type: 'number', minimum: -90, maximum: 90, example: 30.27)),
            new OA\Parameter(name: 'lng', in: 'query', required: true, description: 'Longitude of the point.', schema: new OA\Schema(type: 'number', minimum: -180, maximum: 180, example: -97.74)),
            new OA\Parameter(name: 'distance_km', in: 'query', required: false, description: 'Search radius in kilometres (1 to 500, default 40).', schema: new OA\Schema(type: 'number', minimum: 1, maximum: 500, default: 40, example: 40)),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First start date (inclusive); default today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last start date (inclusive); default 90 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2027-02-28')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most occurrences to return (1 to 100).', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 12, example: 12)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Nearby occurrences.', content: new OA\JsonContent(ref: '#/components/schemas/EventNearbyOccurrenceListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5]
    )]
    public function nearby(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $from = isset($q['from']) ? (string) $q['from'] : date('Y-m-d');
        $to = isset($q['to']) ? (string) $q['to'] : date('Y-m-d', (int) strtotime($from . ' +90 days'));
        if ($to < $from || (strtotime($to) - strtotime($from)) > 366 * 86400) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Invalid window', null, [
                ['field' => 'query.to', 'code' => 'range', 'message' => '`to` must be on or after `from` and at most 366 days later.'],
            ]);
        }
        // PlayAmtgard needs the caller's Token, measures in miles, and returns status 4 (InvalidParameter, NESTED) for
        // no rows (P2-32: no parent to confirm, so that is an empty list). All values passed are typed or schema dates.
        $r = DomainResult::nested($ctx->domain(\Event::class)->PlayAmtgard([
            'Token' => $ctx->token(),
            'latitude' => (float) $q['lat'],
            'longitude' => (float) $q['lng'],
            'distance' => (float) ($q['distance_km'] ?? 40) / self::KM_PER_MILE,
            'start' => $from,
            'end' => $to,
            'limit' => (int) ($q['limit'] ?? 12),
        ]));
        $rows = $r->isOk() ? (array) ($r->payload()['ParkDays'] ?? []) : self::emptyOnNoRows($r);
        // PlayAmtgard has no draft filter: a list shows published events only (P2-28b).
        $events = $ctx->domain(\ApiDataEvents::class)->event_rows(array_map(static fn (array $x): int => (int) $x['EventId'], $rows));
        $items = [];
        foreach ($rows as $x) {
            $e = $events[(int) $x['EventId']] ?? null;
            if ($e === null || !EventVisibility::isPublished($e['status'] ?? null)) {
                continue;
            }
            $items[] = [
                'occurrence_id' => (int) $x['DetailId'],
                'event_id' => (int) $x['EventId'],
                'event_name' => (string) ($x['EventName'] ?? ''),
                'start' => M::localDateTime($x['Start'] ?? null),
                'end' => M::localDateTime($x['End'] ?? null),
                'kingdom_id' => M::id($x['KingdomId'] ?? null),
                'kingdom_name' => M::text($x['KingdomName'] ?? null),
                'park_id' => M::id($x['ParkId'] ?? null),
                'park_name' => M::text($x['ParkName'] ?? null),
                'unit_id' => M::id($x['UnitId'] ?? null),
                'unit_name' => M::text($x['UnitName'] ?? null),
                'distance_km' => round((float) ($x['Distance'] ?? 0) * self::KM_PER_MILE, 1),
                'latitude' => is_numeric($x['Latitude'] ?? null) ? (float) $x['Latitude'] : null,
                'longitude' => is_numeric($x['Longitude'] ?? null) ? (float) $x['Longitude'] : null,
                'address' => M::text($x['Address'] ?? null),
                'province' => M::text($x['Province'] ?? null),
                'postal_code' => M::text($x['PostalCode'] ?? null),
                'location' => M::text($x['Location'] ?? null),
                'url' => M::text($x['Url'] ?? null),
                'url_name' => M::text($x['UrlName'] ?? null),
            ];
        }
        return Result::collection($items, 'EventNearbyOccurrence');
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** One occurrence through GetEventDetail (NESTED status); the caller has already proved it exists and is visible. */
    private function occurrenceRow(Context $ctx, int $occurrenceId): array
    {
        $r = DomainResult::nested($ctx->domain(\Event::class)->GetEventDetail(['EventCalendarDetailId' => $occurrenceId]));
        $row = $r->isOk() ? ($r->payload()['CalendarEventDetails'][0] ?? null) : null;
        if (!is_array($row)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
        }
        return M::occurrence($row);
    }

    /** A failed domain list read: status 4 (InvalidParameter, "no rows") is an empty list, anything else throws. */
    private static function emptyOnNoRows(DomainResult $r): array
    {
        try {
            $r->orThrow();
        } catch (Problem $e) {
            if ($e->status === 422) {
                return [];
            }
            throw $e;
        }
        return [];
    }
}
