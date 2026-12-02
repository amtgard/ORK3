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

/**
 * Events family, write side, part 2 (catalog section 7; Phase 3 W-10.2): add, change and delete an occurrence of an event, and
 * make one current. Create and change answer with the occurrence exactly as `GET /v2/events/{event_id}/occurrences/{occurrence_id}`
 * presents it (EventMapping::occurrenceDetail, P3-14).
 *
 * Authorisation (P3-32, P3-13, P3-04). Create is `event(create)` on the path event; change is `event.cap(manage)` with the path
 * occurrence (the pair is checked, so an occurrence of another event is 404); delete and current are `event(create)` whose id is
 * the occurrence's own event, proved to be the path event by a fact reference with a parent. Every one of these answers 404 to a
 * refused caller for a hidden draft.
 *
 * Domain calls (P3-06 map). All flat standard statuses (0 ok, 4 -> 422, 5 -> 403, 1 -> 500) through ApiDataEvents wrappers or
 * DomainResult::flat(); the two refusals the domain words as a bad parameter but that are state conflicts (an occurrence with
 * RSVPs or attendance) are 409 here, checked before the call, because the domain would otherwise cascade-delete the RSVPs
 * (P3-32e). Domain request keys sent (P3-12), built key by key and never forwarded from the body:
 *   CreateEventDetails  Token, EventId, AtParkId, Current, Price, EventStart, EventEnd, Description, Url, UrlName, Address, City,
 *                       Province, PostalCode, Country, MapUrl, MapUrlName, EventType
 *   SetEventDetails     Token, EventId, EventCalendarDetailId, Price, EventStart, EventEnd, Description, Url, UrlName, Address, City,
 *                       Province, PostalCode, Country, MapUrl, MapUrlName, EventType (the stored one), Current (always 0: it has its
 *                       own route), Heraldry/HeraldryMimeType/HeraldryUrl (always '') -- every key the body does not send is read from
 *                       the stored row (ApiDataEvents::update_occurrence, P3-11)
 *   SetCalendarDetailFeesAndLinks  Token, EventId, EventCalendarDetailId, Fees, Links (both lists, re-keyed with array_values(),
 *                       at most 20 each)
 *   SetCalendarDetailEventType     Token, EventId, EventCalendarDetailId, EventType
 *   DeleteEventDetail   Token, EventCalendarDetailId
 *   SetCurrent          not called: Event::SetCurrent always answers ProcessingError and rolls itself back (Yapo::save() returns null on
 *                       an update, so its `!$saveResult` test is always true). ApiDataEvents::set_current keeps its authority rule (create
 *                       over the event) and does its one change atomically (flagged in the W-10 report)
 */
final class EventOccurrencesWriteResource
{
    private const EVENT_CREATE = ['name' => 'event', 'id' => 'path.event_id', 'role' => 'create'];
    private const OCCURRENCE_MANAGE = ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'manage'];
    /** The occurrence's own event, proved to be the path event (404 for an occurrence of another event). */
    private const OCCURRENCE_EVENT_CREATE = [
        'name' => 'event',
        'id' => ['fact' => 'occurrence', 'id' => 'path.occurrence_id', 'field' => 'event_id', 'parent' => 'path.event_id'],
        'role' => 'create',
    ];
    /** `event_type` value => the domain's name for it (EventPlanning::CALENDAR_DETAIL_EVENT_TYPES). */
    private const EVENT_TYPES = [
        'coronation' => 'Coronation', 'midreign' => 'Midreign', 'endreign' => 'Endreign', 'crown_qualifications' => 'Crown Qualifications',
        'day_event' => 'Day Event', 'park_raid' => 'Park Raid', 'meeting' => 'Meeting', 'althing' => 'Althing',
        'interkingdom_event' => 'Interkingdom Event', 'weaponmaster' => 'Weaponmaster', 'warmaster' => 'Warmaster', 'dragonmaster' => 'Dragonmaster',
        'other' => 'Other',
    ];
    /** The text properties a create sends to the domain as-is: property => domain key. */
    private const CREATE_TEXT = [
        'description' => 'Description', 'url' => 'Url', 'url_name' => 'UrlName', 'address' => 'Address', 'city' => 'City',
        'province' => 'Province', 'postal_code' => 'PostalCode', 'country' => 'Country', 'map_url' => 'MapUrl', 'map_url_name' => 'MapUrlName',
    ];

    #[OA\Post(
        path: '/v2/events/{event_id}/occurrences',
        operationId: 'createEventOccurrence',
        summary: 'Add an occurrence to an event',
        description: 'Adds a dated occurrence to the event and returns it with its page details. `start` and `end` are wall-clock times at the '
            . 'event, never converted. By default the new occurrence becomes the current one (`current: true`), which retires the others. '
            . 'With neither `at_park_id` nor an address the event\'s own park is used as the venue. Fees and links are lists of at most 20, '
            . 'in display order; a link target is an http, https or mailto address. A given address is looked up on the map, which sets the '
            . 'coordinates; the lookup is not guaranteed, and a failed one leaves the coordinates empty. Needs create authority over the '
            . 'event. A draft the caller may not see is 404. An `Idempotency-Key` makes a retry safe.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/OccurrenceInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The occurrence was added.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new occurrence.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/EventOccurrenceDetailEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::EVENT_CREATE, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Event/CreateEventDetails', 'EventPlanning/SetCalendarDetailFeesAndLinks']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $in = $request->input['body'];
        $start = M::domainDateTime((string) $in['start']);
        $end = M::domainDateTime((string) $in['end']);
        self::orderedDates($start, $end);
        $atParkId = (int) ($in['at_park_id'] ?? 0);
        if ($atParkId > 0 && $ctx->domain(\ApiFacts::class)->park_scope($atParkId) === null) {
            throw self::invalid('body.at_park_id', 'not_found', 'There is no park with this id.');
        }

        $req = [
            'Token' => $ctx->token(),
            'EventId' => $eventId,
            'AtParkId' => $atParkId,
            'Current' => ($in['current'] ?? true) === false ? 0 : 1,
            'Price' => (float) ($in['price'] ?? 0),
            'EventStart' => $start,
            'EventEnd' => $end,
            'EventType' => self::EVENT_TYPES[(string) ($in['event_type'] ?? '')] ?? '',
        ];
        foreach (self::CREATE_TEXT as $field => $key) {
            $req[$key] = (string) ($in[$field] ?? '');
        }
        $created = DomainResult::flat($ctx->domain(\ApiDataEvents::class)->create_occurrence($req, $in['fees'] ?? null, $in['links'] ?? null))->orThrow();
        $occurrenceId = (int) $created->detail();

        return Result::created(
            M::occurrenceDetail($ctx, $eventId, $occurrenceId),
            'EventOccurrenceDetail',
            "/api/v2/events/$eventId/occurrences/$occurrenceId",
            Subject::event($eventId)
        );
    }

    #[OA\Patch(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}',
        operationId: 'updateEventOccurrence',
        summary: 'Change an occurrence',
        description: 'Changes the properties sent and leaves the others as they are (`null` clears a nullable one); returns the occurrence with its '
            . 'page details. `fees` and `links`, when sent, replace the whole list (at most 20 each, in display order; a link target is an http, '
            . 'https or mailto address). The occurrence being current has its own route, `PUT .../current`, and the venue park is set when '
            . 'the occurrence is created. The change is read, merged and written in one request, so two simultaneous changes can overwrite '
            . 'each other, and it is made in up to three steps (details, then fees and links, then type): a failure after the first leaves '
            . 'the earlier steps in place. An address is looked up on the map whenever the occurrence has one, which can refresh the '
            . 'coordinates; an occurrence with no address, city, province or postal code keeps no country either.  Needs manage authority over the event: its officers and staff holding the manage flag. An occurrence that is not '
            . 'this event\'s, or belongs to a draft the caller may not see, is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/OccurrencePatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed occurrence with its page details.', content: new OA\JsonContent(ref: '#/components/schemas/EventOccurrenceDetailEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::OCCURRENCE_MANAGE, 'ork-cost' => 1, 'ork-replaces' => ['Event/SetEventDetails', 'EventPlanning/SetCalendarDetailFeesAndLinks', 'EventPlanning/SetCalendarDetailEventType']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        $changes = $request->input['body'];
        $data = $ctx->domain(\ApiDataEvents::class);
        $cur = $data->occurrence_row($occurrenceId);
        if ($cur === null || (int) $cur['event_id'] !== $eventId) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
        }
        foreach (['start', 'end'] as $k) {
            if (isset($changes[$k])) {
                $changes[$k] = M::domainDateTime((string) $changes[$k]);
            }
        }
        if (array_key_exists('event_type', $changes)) {
            $changes['event_type'] = self::EVENT_TYPES[(string) ($changes['event_type'] ?? '')] ?? null; // null clears
        }
        // The merged dates must stay in order (a date sent as null is not allowed by the schema).
        self::orderedDates((string) ($changes['start'] ?? $cur['event_start']), (string) ($changes['end'] ?? $cur['event_end']), 'body.end');

        DomainResult::flat($data->update_occurrence($ctx->token(), $eventId, $occurrenceId, $changes))->orThrow();

        return Result::ok(M::occurrenceDetail($ctx, $eventId, $occurrenceId), 'EventOccurrenceDetail', Subject::event($eventId));
    }

    #[OA\Delete(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}',
        operationId: 'deleteEventOccurrence',
        summary: 'Delete an occurrence',
        description: 'Deletes one occurrence of the event and expires its attendance links; the deletion is '
            . 'recorded in the ORK audit trail. 409 while the occurrence has RSVPs (remove them first) or attendance entered: both would be '
            . 'lost. Needs create authority over the event. An occurrence that is not this event\'s, or belongs to a draft the caller may not '
            . 'see, is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 204, description: 'The occurrence was deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::OCCURRENCE_EVENT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Event/DeleteEventDetail']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        $occurrenceId = $request->params['occurrence_id'];
        // The domain would cascade-delete the RSVPs and refuses attendance with a bad-parameter status: both are conflicts (P3-32e).
        $deps = $ctx->domain(\ApiDataEvents::class)->occurrence_dependents($occurrenceId);
        if ($deps['rsvps'] > 0) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The occurrence has RSVPs; remove them first.');
        }
        if ($deps['attendance'] > 0) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'Attendance has been entered for the occurrence, so it cannot be deleted.');
        }
        DomainResult::flat($ctx->domain(\Event::class)->DeleteEventDetail(['Token' => $ctx->token(), 'EventCalendarDetailId' => $occurrenceId]))->orThrow();

        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/current',
        operationId: 'setEventOccurrenceCurrent',
        summary: 'Make an occurrence the current one',
        description: 'Makes this occurrence the event\'s current one, the one listings and the nearby search show, and retires the event\'s other '
            . 'occurrences from that role. There is no body, and no way to unset it directly: make another occurrence current instead. '
            . 'Repeating the call is harmless. Needs create authority over the event. An occurrence that is not this event\'s, or belongs '
            . 'to a draft the caller may not see, is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 204, description: 'The occurrence is now current.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::OCCURRENCE_EVENT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Event/SetCurrent']]
    )]
    public function setCurrent(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataEvents::class)->set_current($ctx->token(), $request->params['event_id'], $request->params['occurrence_id']))->orThrow();

        return Result::noContent();
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** 422 naming `$field` when the end is before the start (both 'Y-m-d H:i:s', so a string comparison orders them). */
    private static function orderedDates(string $start, string $end, string $field = 'body.end'): void
    {
        if ($end < $start) {
            throw self::invalid($field, 'minimum', '`end` must not be before `start`.');
        }
    }

    private static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => $field, 'code' => $code, 'message' => $message],
        ]);
    }
}
