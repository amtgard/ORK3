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
use Ork\Api\V2\Support\EventScheduleInput as In;

/**
 * Events family, write side, part 3 (catalog section 7; Phase 3 W-11.1): one schedule item of an occurrence, created, changed
 * and deleted. Every answer is the item exactly as `GET .../schedule` presents it (EventMapping::scheduleItem, P3-14), with its new
 * `etag` (also the ETag header). The batch and copy routes are in EventScheduleBatchWriteResource, staff in EventStaffWriteResource.
 *
 * Authorisation (P3-13, P3-04). `event.cap(feast)` is "may edit the schedule or the feast items": event officers and admins, staff
 * with the schedule or manage flag (any item), and staff with only the feast flag (feast items only, which the domain checks). The
 * pair (event, occurrence) is proved by the policy; the item id in the path is proved to belong to the path occurrence by a fact
 * reference with a parent, so an unknown item or one of another occurrence is 404. A hidden draft is 404 for a refused caller.
 *
 * Domain calls (P3-06 map). The family answers FLAT on error and NESTED on success; ApiDataEventSchedule::flat_standard() makes them one
 * flat standard status: 0 ok, 4 -> 422 (an invalid item, the ceiling of 500 items, a lead who cannot be a lead), 5 -> 403 (not
 * allowed to edit that item or category), 1 -> 500. Domain request keys sent (P3-12), built key by key, never the body:
 *   AddEventSchedule     Token, EventId, EventCalendarDetailId, Title, StartTime, EndTime, Location, Description, Category,
 *                        SecondaryCategory, Menu, Cost, Dietary, Allergens, Leads (only when `leads` is given)
 *   UpdateEventSchedule  the same plus ScheduleId and Seen (the If-Match version, P3-16), over the stored item overlaid with the body
 *                        (ApiDataEventSchedule::update_item, P3-11); Leads only when the body gives `leads`
 *   RemoveEventSchedule  Token, EventId, EventCalendarDetailId, ScheduleId (no version in the domain: the item's version is read and
 *                        compared just before the call)
 */
final class EventScheduleWriteResource
{
    private const SCHEDULE_COLLECTION = ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'feast'];
    /** The item's own occurrence, proved to be the path occurrence (an unknown item or one of another occurrence is 404). */
    private const SCHEDULE_ITEM = [
        'name' => 'event.cap',
        'event' => 'path.event_id',
        'occurrence' => ['fact' => 'schedule_item', 'id' => 'path.schedule_item_id', 'field' => 'occurrence_id', 'parent' => 'path.occurrence_id'],
        'cap' => 'feast',
    ];

    #[OA\Post(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/schedule',
        operationId: 'createEventOccurrenceScheduleItem',
        summary: 'Add a schedule item',
        description: 'Adds one item to the occurrence\'s schedule and returns it with its `etag`. `start` and `end` are wall-clock times at the '
            . 'event and must fall within a week either side of the occurrence\'s dates. `category` is one of the names of the schedule '
            . 'categories reference list (default `Other`). Without `leads` the item gets the occurrence\'s category leads for its primary '
            . 'category as automatic leads. The meal fields (`menu`, `cost`, `dietary`, `allergens`) are written only for a caller who may edit '
            . 'feast items (event officers, admins, staff with the schedule, feast or manage flag); for schedule-only staff they are dropped '
            . 'without an error. A staff member with only the feast flag may add only feast items (category or secondary category `Feast and '
            . 'Food`), else 403. At most 500 items per occurrence (422). Needs the schedule or feast capability on the occurrence. A draft the '
            . 'caller may not see is 404. An `Idempotency-Key` makes a retry safe; without one a retried request adds a second item.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ScheduleItemInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The item was added.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new item.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'ETag', description: 'The item\'s version, the `If-Match` value for changing or deleting it.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/EventScheduleItemEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::SCHEDULE_COLLECTION, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['EventPlanning/AddEventSchedule']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        $in = In::prepared($request->input['body']);
        In::orderedTimes((string) $in['start'], (string) $in['end']);

        $r = DomainResult::flat($ctx->domain(\ApiDataEventSchedule::class)->add_item($ctx->token(), $eventId, $occurrenceId, $in))->orThrow();
        $item = M::scheduleItem((array) ($r->payload()['Schedule'] ?? []));

        return Result::created($item, 'EventScheduleItem', "/api/v2/events/$eventId/occurrences/$occurrenceId/schedule/{$item['schedule_item_id']}", Subject::event($eventId))
            ->withEtag($item['etag']);
    }

    #[OA\Patch(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/schedule/{schedule_item_id}',
        operationId: 'updateEventOccurrenceScheduleItem',
        summary: 'Change a schedule item',
        description: 'Changes the properties sent and leaves the others as they are (`null` clears a nullable one); returns the item with its '
            . 'new `etag`. `If-Match` is required and carries the item\'s `etag` from the schedule list or an earlier write: when someone '
            . 'else changed the item since, nothing is changed and the answer is 412. The item is read, merged and written in one request; '
            . 'the domain writes the whole item, so `start` and `end` are always checked, and an item whose stored times lie outside a week '
            . 'either side of the occurrence\'s dates cannot be changed until they are moved into it (422). Changing `category` swaps the '
            . 'item\'s automatic leads for the new category\'s; `leads`, when sent, replaces them all. The meal fields change only for a '
            . 'caller who may edit feast items; for schedule-only staff they are dropped without an error. A staff member with only the '
            . 'feast flag may change feast items only, and the item must stay a feast item (403, 422). Needs the schedule or feast capability '
            . 'on the occurrence. An item that is not on this occurrence, or belongs to a draft the caller may not see, is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/EventId'),
            new OA\Parameter(ref: '#/components/parameters/OccurrenceId'),
            new OA\Parameter(ref: '#/components/parameters/ScheduleItemId'),
            new OA\Parameter(ref: '#/components/parameters/IfMatch'),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ScheduleItemPatch')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The changed item.',
                headers: [new OA\Header(header: 'ETag', description: 'The item\'s new version.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/EventScheduleItemEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 412, ref: '#/components/responses/Problem412'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 428, ref: '#/components/responses/Problem428'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::SCHEDULE_ITEM, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['EventPlanning/UpdateEventSchedule']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        $itemId = $request->params['schedule_item_id'];
        $data = $ctx->domain(\ApiDataEventSchedule::class);
        $cur = $data->item_row($occurrenceId, $itemId);
        if ($cur === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Schedule item not found');
        }
        $changes = In::prepared($request->input['body']);
        foreach (['title', 'start', 'end', 'category'] as $required) {
            if (array_key_exists($required, $changes) && $changes[$required] === null) {
                throw In::invalid('body.' . $required, 'type', '`' . $required . '` cannot be null.');
            }
        }
        In::orderedTimes((string) ($changes['start'] ?? $cur['start_time']), (string) ($changes['end'] ?? $cur['end_time']), 'body.end');

        $seen = In::seen($request, $cur);
        $r = $data->update_item($ctx->token(), $eventId, $occurrenceId, $itemId, $changes, $seen);
        if (!empty($r['Stale'])) {
            throw In::stale();
        }
        $item = M::scheduleItem((array) (DomainResult::flat($r)->orThrow()->payload()['Schedule'] ?? []));

        return Result::ok($item, 'EventScheduleItem', Subject::event($eventId))->withEtag($item['etag']);
    }

    #[OA\Delete(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/schedule/{schedule_item_id}',
        operationId: 'deleteEventOccurrenceScheduleItem',
        summary: 'Delete a schedule item',
        description: 'Deletes one schedule item and its leads. `If-Match` is required and carries the item\'s `etag`: when someone else changed '
            . 'the item since, nothing is deleted and the answer is 412. The version is read just before the delete, which the domain does '
            . 'not check itself, so a change made in that instant can still be lost. A staff member with only the feast flag may delete '
            . 'feast items only (403). Needs the schedule or feast capability on the occurrence. An item that is not on this occurrence, or '
            . 'belongs to a draft the caller may not see, is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/EventId'),
            new OA\Parameter(ref: '#/components/parameters/OccurrenceId'),
            new OA\Parameter(ref: '#/components/parameters/ScheduleItemId'),
            new OA\Parameter(ref: '#/components/parameters/IfMatch'),
        ],
        responses: [
            new OA\Response(response: 204, description: 'The item was deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 412, ref: '#/components/responses/Problem412'),
            new OA\Response(response: 428, ref: '#/components/responses/Problem428'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::SCHEDULE_ITEM, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['EventPlanning/RemoveEventSchedule']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        $occurrenceId = $request->params['occurrence_id'];
        $itemId = $request->params['schedule_item_id'];
        $data = $ctx->domain(\ApiDataEventSchedule::class);
        $cur = $data->item_row($occurrenceId, $itemId);
        if ($cur === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Schedule item not found');
        }
        In::seen($request, $cur); // 428 / 412 before anything is removed
        DomainResult::flat($data->remove_item($ctx->token(), $request->params['event_id'], $occurrenceId, $itemId))->orThrow();

        return Result::noContent();
    }
}
