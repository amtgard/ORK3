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
use Ork\Api\V2\Support\WriteSupport;

/**
 * Events family, write side, part 1 (catalog section 7; Phase 3 W-10.1): create an event, rename it, delete it, publish or
 * unpublish it. Every write answers with the event exactly as `GET /v2/events/{event_id}` presents it (EventMapping::event,
 * P3-14). The occurrence routes are EventOccurrencesWriteResource.
 *
 * Authorisation (P3-32, P3-04). POST /events has policy `authenticated`; the handler then authorises the ONE chosen owner
 * scope through Context::authorize with a body reference (kingdom(create), park(create), unit(create)); a personal event
 * (no scope) needs nothing and is owned by the actor. The other routes use static `event(...)` policies, which answer 404 to
 * a refused caller for a draft they may not see, so a hidden draft is 404 on every write.
 *
 * Domain calls (P3-06 map). Every event-family writer here answers a FLAT standard status (0 ok, 4 -> 422, 5 -> 403,
 * 1 -> 500), so DomainResult::flat()->orThrow() is the whole map; `CreateEventWithCopy` answers NESTED on success and FLAT
 * on error (EventPageData::mixed). The two state refusals the domain words as 422 are answered 409 here, before the call:
 * DeleteEvent while occurrences exist. Domain request keys sent (P3-12), built key by key and never forwarded from the body:
 *   CreateEvent         Token, Name, KingdomId, ParkId, MundaneId, UnitId, Status, Heraldry/HeraldryMimeType/HeraldryUrl ('':
 *                       heraldry is its own route). KingdomId is the body's, or the park's own; MundaneId is the actor for a
 *                       personal event and 0 otherwise.
 *   CreateEventWithCopy Token, Name, KingdomId, ParkId (the park's kingdom is derived), SourceEventId, NewStart, NewEnd, Modules,
 *                       Status
 *   SetEvent            Token, EventId, Name; KingdomId, ParkId, MundaneId, UnitId always '' (the owner never changes, P3-12),
 *                       Heraldry/HeraldryMimeType/HeraldryUrl always ''
 *   SetEventStatus      Token, EventId, Status
 *   DeleteEvent         Token, EventId
 */
final class EventsWriteResource
{
    private const OWNER_KEYS = ['kingdom_id', 'park_id', 'unit_id'];
    private const EVENT_EDIT = ['name' => 'event', 'id' => 'path.event_id', 'role' => 'edit'];
    private const EVENT_CREATE = ['name' => 'event', 'id' => 'path.event_id', 'role' => 'create'];
    private const EVENT_MANAGE = ['name' => 'event.cap', 'event' => 'path.event_id', 'cap' => 'manage'];

    #[OA\Post(
        path: '/v2/events',
        operationId: 'createEvent',
        summary: 'Create an event',
        description: 'Creates an event and returns it. The owner is exactly one of `kingdom_id`, `park_id` or `unit_id`, and the caller needs '
            . 'create authority over it (a park\'s kingdom is derived from the park); with none of the three the event is personal, '
            . 'owned by the caller, and needs no authority. There is no owner field in the body. `status: draft` hides the event from '
            . 'everyone who cannot manage it. With `copy_from` the new event starts from an earlier event of the same kingdom or park '
            . '(visible to the caller): its latest occurrence is copied to the new dates, with the parts named in `modules`; the new '
            . 'event then has that one occurrence. An event has no occurrence until one is added or copied; dates, fees and links are '
            . 'set with the occurrence routes. An `Idempotency-Key` is required, so a retry never creates a second event.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/EventInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The event was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new event.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/EventEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'events:write',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-idempotent' => 'required',
            'ork-replaces' => ['Event/CreateEvent', 'EventPlanning/CreateEventWithCopy'],
        ]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        $sent = array_values(array_filter(self::OWNER_KEYS, static fn (string $k): bool => isset($in[$k])));
        if (count($sent) > 1) {
            WriteSupport::exactlyOne($in, self::OWNER_KEYS); // 422 `conflict` on the second owner sent
        }
        $owner = $sent[0] ?? null;
        $kingdomId = $parkId = $unitId = $mundaneId = 0;
        // The one chosen scope is authorised with a body reference: an unknown id is 404, a refusal 403 (P3-32a).
        if ($owner === 'kingdom_id') {
            $ctx->authorize(['name' => 'kingdom', 'id' => 'body.kingdom_id', 'role' => 'create']);
            $kingdomId = (int) $in['kingdom_id'];
        } elseif ($owner === 'park_id') {
            $ctx->authorize(['name' => 'park', 'id' => 'body.park_id', 'role' => 'create']);
            $parkId = (int) $in['park_id'];
            $kingdomId = (int) $ctx->domain(\ApiFacts::class)->park_scope($parkId)['kingdom_id'];
        } elseif ($owner === 'unit_id') {
            $ctx->authorize(['name' => 'unit', 'id' => 'body.unit_id', 'role' => 'create']);
            $unitId = (int) $in['unit_id'];
        } else {
            $mundaneId = $ctx->actorId(); // a personal event: the owner is the caller, never a body field
        }
        $name = trim((string) $in['name']);
        $status = (string) ($in['status'] ?? 'published');

        if (isset($in['copy_from'])) {
            $eventId = $this->createWithCopy($ctx, $in['copy_from'], $name, $status, $kingdomId, $parkId, $owner);
        } else {
            $created = DomainResult::flat($ctx->domain(\Event::class)->CreateEvent([
                'Token' => $ctx->token(),
                'Name' => $name,
                'KingdomId' => $kingdomId,
                'ParkId' => $parkId,
                'MundaneId' => $mundaneId,
                'UnitId' => $unitId,
                'Status' => $status,
                'Heraldry' => '',
                'HeraldryMimeType' => '',
                'HeraldryUrl' => '',
            ]))->orThrow();
            $eventId = (int) $created->detail();
        }
        if ($eventId < 1) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error'); // the save was dropped: never answer with event 0
        }

        return Result::created(M::event($ctx, $eventId), 'Event', "/api/v2/events/$eventId", Subject::event($eventId));
    }

    #[OA\Patch(
        path: '/v2/events/{event_id}',
        operationId: 'updateEvent',
        summary: 'Rename an event',
        description: 'Changes the event\'s name and returns the event. The name is the only property: the owner is fixed when the event is '
            . 'created, the draft or published state is `PUT /events/{event_id}/status`, and the heraldry and banner are uploads. '
            . 'Needs edit authority over the event (its officers, and officers of its kingdom, park or unit). A draft the caller may not see '
            . 'is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/EventPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed event.', content: new OA\JsonContent(ref: '#/components/schemas/EventEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::EVENT_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Event/SetEvent']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $in = $request->input['body'];
        // SetEvent reads every key unguarded and treats a non-numeric owner as "unchanged": the owner keys are always ''.
        DomainResult::flat($ctx->domain(\Event::class)->SetEvent([
            'Token' => $ctx->token(),
            'EventId' => $eventId,
            'Name' => isset($in['name']) ? trim((string) $in['name']) : '',
            'KingdomId' => '',
            'ParkId' => '',
            'MundaneId' => '',
            'UnitId' => '',
            'Heraldry' => '',
            'HeraldryMimeType' => '',
            'HeraldryUrl' => '',
        ]))->orThrow();

        return Result::ok(M::event($ctx, $eventId), 'Event', Subject::event($eventId));
    }

    #[OA\Delete(
        path: '/v2/events/{event_id}',
        operationId: 'deleteEvent',
        summary: 'Delete an event',
        description: 'Deletes an event that has no occurrences; delete or move its occurrences first (409 while any exist, of any date). '
            . 'Needs create authority over the event, which is stricter than renaming it (as on the website). A draft the caller may not see '
            . 'is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        responses: [
            new OA\Response(response: 204, description: 'The event was deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::EVENT_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Event/DeleteEvent']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        // The domain words this refusal as a bad parameter (422); it is a state conflict (template item 3).
        if ($ctx->domain(\ApiDataEvents::class)->occurrence_count($eventId) > 0) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The event still has occurrences; delete them first.');
        }
        DomainResult::flat($ctx->domain(\Event::class)->DeleteEvent(['Token' => $ctx->token(), 'EventId' => $eventId]))->orThrow();

        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/events/{event_id}/status',
        operationId: 'setEventStatus',
        summary: 'Publish or unpublish an event',
        description: 'Sets whether the event is a `draft` (hidden, with its occurrences, from everyone who cannot manage it) or `published`. '
            . 'Repeating the call is harmless. Needs manage authority over the event: its officers and staff holding the manage flag. A '
            . 'draft the caller may not see is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/EventStatusInput')),
        responses: [
            new OA\Response(response: 204, description: 'The status was set.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::EVENT_MANAGE, 'ork-cost' => 1, 'ork-replaces' => ['EventPlanning/SetEventStatus']]
    )]
    public function setStatus(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\EventPlanning::class)->SetEventStatus([
            'Token' => $ctx->token(),
            'EventId' => $request->params['event_id'],
            'Status' => (string) $request->input['body']['status'],
        ]))->orThrow();

        return Result::noContent();
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /**
     * POST /events with `copy_from`: EventPlanning::CreateEventWithCopy. The source must exist and be visible to the actor
     * (404 for an unknown or hidden draft: the domain never checks the draft rule), belong to the chosen kingdom (a kingdom-level
     * event) or park, and the dates must be in order. Returns the new event's id.
     *
     * @param array<string,mixed> $copy the validated `copy_from` object
     */
    private function createWithCopy(Context $ctx, array $copy, string $name, string $status, int $kingdomId, int $parkId, ?string $owner): int
    {
        if ($owner !== 'kingdom_id' && $owner !== 'park_id') {
            throw self::invalid('body.copy_from', 'invalid', 'An event can be copied into a kingdom or park event only.');
        }
        $sourceId = (int) $copy['event_id'];
        if (!EventVisibility::canView($ctx, $sourceId)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Not found', null, [
                ['field' => 'body.copy_from.event_id', 'code' => 'not_found', 'message' => 'There is no event with this id that you can see.'],
            ]);
        }
        $source = $ctx->domain(\ApiFacts::class)->event_scope($sourceId);
        $inScope = $owner === 'park_id'
            ? (int) $source['park_id'] === $parkId
            : (int) $source['kingdom_id'] === $kingdomId && (int) $source['park_id'] === 0;
        if (!$inScope) {
            throw self::invalid('body.copy_from.event_id', 'invalid', 'This event does not belong to the ' . ($owner === 'park_id' ? 'park' : 'kingdom (kingdom-level events only)') . ' the new event is created in.');
        }
        $start = M::domainDateTime((string) $copy['start']);
        $end = M::domainDateTime((string) $copy['end']);
        if ($end < $start) {
            throw self::invalid('body.copy_from.end', 'minimum', '`end` must not be before `start`.');
        }
        $modules = [];
        foreach (['details', 'schedule', 'staff', 'feast', 'banner'] as $m) {
            $modules[$m] = ($copy['modules'][$m] ?? false) === true;
        }

        $r = EventPageData::mixed($ctx->domain(\EventPlanning::class)->CreateEventWithCopy([
            'Token' => $ctx->token(),
            'Name' => $name,
            'KingdomId' => $kingdomId,
            'ParkId' => $parkId,
            'SourceEventId' => $sourceId,
            'NewStart' => $start,
            'NewEnd' => $end,
            'Modules' => $modules,
            'Status' => $status,
        ]))->orThrow();

        return (int) ($r->payload()['EventId'] ?? 0);
    }

    private static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => $field, 'code' => $code, 'message' => $message],
        ]);
    }
}
