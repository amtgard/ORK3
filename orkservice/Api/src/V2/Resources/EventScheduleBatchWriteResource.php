<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\EventMapping as M;
use Ork\Api\V2\Support\EventScheduleInput as In;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Events family, write side, part 4 (catalog section 7; Phase 3 W-11.2): a batch of schedule changes and a copy of another
 * occurrence's schedule. Both are noun-named actions that create no addressable record, so they answer 200 with the outcome.
 *
 * Authorisation: `event.cap(schedule)` with the path occurrence (the pair is checked, a hidden draft is 404 to a refused caller).
 * Staff with only the feast flag may not batch or copy (the domain's schedule capability, not the feast one).
 *
 * Idempotency (P3-15). Both routes require an `Idempotency-Key`. The domain's own `BatchToken`/`RequestToken` (stored per
 * occurrence for a day) is DERIVED from it, never the raw header, because the domain accepts only `^[A-Za-z0-9_-]{16,64}$`:
 * `substr(hash('sha256', key_id . ':' . actor_id . ':' . operation_id . ':' . Idempotency-Key), 0, 64)`. So a retry after the kernel's
 * stored response expired still applies once.
 *
 * Domain calls (P3-06 map). Both answer NESTED (`Status => ['Status' => int, ...]`) for success and failure; ApiDataEventSchedule::flat_standard()
 * flattens them: 0 ok, 4 -> 422 (a batch's refused change names its index, `body.ops[i]`), 5 -> 403 (a copy source that is not one of the
 * copy sources, or no schedule capability), 1 -> 500. Domain request keys sent (P3-12), built key by key, never the body:
 *   ApplyScheduleOps  Token, EventId, EventCalendarDetailId, BatchToken, Ops: list of
 *                     {op:'add', cid, item:{Title, StartTime, EndTime, Location, Description, Category, SecondaryCategory, Menu, Cost, Dietary, Allergens, Leads?}} |
 *                     {op:'update', cid, id, seen?, fields:{only the keys sent}} | {op:'remove', cid, id}
 *   CopyScheduleInto  Token, EventId, EventCalendarDetailId, SourceDetailId, RequestToken
 */
final class EventScheduleBatchWriteResource
{
    private const SCHEDULE_CAP = ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'schedule'];
    private const OP_KEYS = ['add' => ['item'], 'update' => ['schedule_item_id', 'etag', 'changes'], 'remove' => ['schedule_item_id']];

    #[OA\Post(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/schedule/batches',
        operationId: 'createEventOccurrenceScheduleBatch',
        summary: 'Apply a batch of schedule changes',
        description: 'Applies up to 200 changes (add, update, remove) to the occurrence\'s schedule in order, all or none: when one is refused nothing is '
            . 'written and the answer is 422 naming it (`body.ops[i]`). Each change is the same as its single-item route; an `update` carrying '
            . '`etag` is not applied when someone else changed the item since, and says `conflict` in its result with the current item (the rest '
            . 'of the batch still applies); an `update` without `etag` is applied unchecked. An update or remove of an item that no longer '
            . 'exists, or that is not this occurrence\'s, is `gone`, not an error. Items are added in order up to 500 per occurrence. The meal fields are written only when the caller '
            . 'may edit feast items, else dropped without an error. Needs the schedule capability (officers, admins, staff with the schedule or '
            . 'manage flag; not feast-only staff). `Idempotency-Key` is required: a retry with the same key answers with the first outcome and '
            . 'changes nothing. A draft the caller may not see is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ScheduleBatchInput')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The outcome of each change, in order.',
                headers: [new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true']))],
                content: new OA\JsonContent(ref: '#/components/schemas/ScheduleBatchResultEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::SCHEDULE_CAP, 'ork-cost' => 5, 'ork-idempotent' => 'required', 'ork-max-body' => 1048576, 'ork-replaces' => ['EventPlanning/ApplyScheduleOps']]
    )]
    public function batch(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        $ops = [];
        foreach ((array) $request->input['body']['ops'] as $i => $op) {
            $ops[] = self::op((array) $op, "body.ops[$i]");
        }
        $r = $ctx->domain(\ApiDataEventSchedule::class)->apply_ops($ctx->token(), $eventId, $occurrenceId, $ops, In::derivedToken($request, $ctx));
        if ($r['Status'] === 4 && ($r['FailedIndex'] ?? -1) >= 0) {
            $field = 'body.ops[' . (int) $r['FailedIndex'] . ']';
            $msg = DomainResult::sanitise((string) ($r['Detail'] ?? $r['Error'] ?? ''));
            throw new Problem(422, \Ork\Api\Kernel\ErrorCodes::VALIDATION_FAILED, 'Validation failed', $msg, [['field' => $field, 'code' => 'invalid', 'message' => $msg]]);
        }
        $payload = DomainResult::flat($r)->orThrow()->payload();
        $results = [];
        foreach ((array) ($payload['Results'] ?? []) as $res) {
            $cid = (string) ($res['cid'] ?? '');
            $results[] = [
                'op' => (string) $res['op'],
                'client_ref' => $cid === '' ? null : $cid,
                'schedule_item_id' => (int) $res['id'],
                'status' => !empty($res['conflict']) ? 'conflict' : (!empty($res['gone']) ? 'gone' : 'applied'),
                'item' => is_array($res['schedule'] ?? null) ? M::scheduleItem($res['schedule']) : null,
            ];
        }

        return Result::ok(['results' => $results], 'ScheduleBatchResult', Subject::event($eventId));
    }

    #[OA\Post(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/schedule/copies',
        operationId: 'createEventOccurrenceScheduleCopy',
        summary: 'Copy another occurrence\'s schedule into this one',
        description: 'Appends a copy of the source occurrence\'s schedule to this one, every item moved by the whole days between the two '
            . 'occurrences\' start dates (clock times kept). The source must be one of the occurrences the schedule copy-sources list gives for this '
            . 'occurrence, else 403. Feast items are skipped, and counted in `skipped_feast`, for a caller who may not edit feast items. A copied '
            . 'item with no lead gets the occurrence\'s category leads. More than 500 items on this occurrence in all is 422 and nothing is copied. '
            . 'Needs the schedule capability (officers, admins, staff with the schedule or manage flag). `Idempotency-Key` is required: a retry '
            . 'with the same key answers with the first copy\'s items and copies nothing. A draft the caller may not see is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ScheduleCopyInput')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The items the copy added.',
                headers: [new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true']))],
                content: new OA\JsonContent(ref: '#/components/schemas/ScheduleCopyResultEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::SCHEDULE_CAP, 'ork-cost' => 5, 'ork-idempotent' => 'required', 'ork-replaces' => ['EventPlanning/CopyScheduleInto']]
    )]
    public function copy(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $r = $ctx->domain(\ApiDataEventSchedule::class)->copy_into(
            $ctx->token(),
            $eventId,
            $request->params['occurrence_id'],
            (int) $request->input['body']['source_occurrence_id'],
            In::derivedToken($request, $ctx)
        );
        $payload = DomainResult::flat($r)->orThrow()->payload();

        return Result::ok([
            'items' => array_map(M::scheduleItem(...), (array) ($payload['Schedule'] ?? [])),
            'skipped_feast' => (int) ($payload['SkippedFeast'] ?? 0),
        ], 'ScheduleCopyResult', Subject::event($eventId));
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /**
     * One validated batch change in the form ApiDataEventSchedule::apply_ops takes, after the combination of properties it needs is checked
     * (422 naming the property): `add` needs `item`, `update` needs `schedule_item_id` and `changes`, `remove` needs `schedule_item_id`.
     *
     * @param array<string,mixed> $op
     * @return array<string,mixed>
     */
    private static function op(array $op, string $path): array
    {
        $kind = (string) $op['op'];
        foreach (array_diff(array_merge(...array_values(self::OP_KEYS)), self::OP_KEYS[$kind]) as $key) {
            if (array_key_exists($key, $op)) {
                throw In::invalid("$path.$key", 'conflict', "`$key` is not used by a `$kind` change.");
            }
        }
        foreach (['add' => ['item'], 'update' => ['schedule_item_id', 'changes'], 'remove' => ['schedule_item_id']][$kind] as $need) {
            if (!isset($op[$need])) {
                throw In::invalid("$path.$need", 'required', "A `$kind` change needs `$need`.");
            }
        }
        $out = ['op' => $kind, 'client_ref' => (string) ($op['client_ref'] ?? '')];
        if ($kind === 'add') {
            $out['item'] = In::prepared((array) $op['item'], "$path.item");
            In::orderedTimes((string) $out['item']['start'], (string) $out['item']['end'], "$path.item.end");
        } else {
            $out['schedule_item_id'] = (int) $op['schedule_item_id'];
        }
        if ($kind === 'update') {
            $changes = In::prepared((array) $op['changes'], "$path.changes");
            foreach (['title', 'start', 'end', 'category'] as $required) {
                if (array_key_exists($required, $changes) && $changes[$required] === null) {
                    throw In::invalid("$path.changes.$required", 'type', "`$required` cannot be null.");
                }
            }
            if (isset($changes['start'], $changes['end'])) {
                In::orderedTimes((string) $changes['start'], (string) $changes['end'], "$path.changes.end");
            }
            $out['changes'] = $changes;
            if (isset($op['etag'])) {
                $seen = WriteSupport::parseQuotedTime((string) $op['etag']);
                if ($seen === null) {
                    throw In::invalid("$path.etag", 'format', 'Not an item `etag` (a quoted date and time).');
                }
                $out['seen'] = $seen;
            }
        }

        return $out;
    }
}
