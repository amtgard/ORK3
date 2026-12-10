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
use Ork\Api\V2\Support\CalendarItemMapping;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Calendar item writes (catalog section 8, task W-13, ruling P3-35): create, update and delete a park or kingdom item.
 *
 * Policy `calendar_item.manage`, the same rule as `CalendarItem::canManage` (create authority on the item's park, else its
 * kingdom). The create names its scope in the body (`park: body.park_id, kingdom: body.kingdom_id`, the park wins); the handler
 * then rejects both (422, P3-13), so only the authorised scope reaches the domain, and fills the kingdom in from the park (the
 * domain trusts the kingdom over the park when both are sent). With neither id the policy has nothing to authorise: 404.
 * The row routes take the scope from the stored item (`item: path.calendar_item_id`), never from the request.
 *
 * Per-call status map (P3-06), every call through `ApiDataCalendar`, which returns the standard FLAT status:
 *   create_item  CalendarItem::CreateCalendarItem (flat, the new id in Detail): 0 -> 201 with the re-read item; 4 (an end before
 *                the start, the wrapper's check; the domain's own name/date refusals) -> 422; 5 -> 403.
 *   update_item  CalendarItem::UpdateCalendarItem (flat): 0 -> 200 with the re-read item; -1 (wrapper: item gone) -> 404; 4 -> 422; 5 -> 403.
 *   delete_item  CalendarItem::DeleteCalendarItem (flat): 0 -> 204; -1 (wrapper) -> 404; 5 -> 403.
 * Domain request keys sent (P3-12): CreateCalendarItem `Token`, `KingdomId`, `ParkId`, `Name`, `Description`, `AllDay`,
 * `EventStart`, `EventEnd`, `IsOfficerOnly`, `IsLocalsOnly`, `Color`; UpdateCalendarItem the same without the two scope ids and
 * with `CalendarItemId`; DeleteCalendarItem `Token`, `CalendarItemId`. `created_by` is the actor (the domain's own).
 *
 * Read-back (P3-14): every success body is the `CalendarItem` of `GET /calendar-items/{id}`, mapped by `Support/CalendarItemMapping`
 * and presented with the same Subject, through the uncached `CalendarItem::GetCalendarItem`.
 */
final class CalendarItemsWriteResource
{
    private const CREATE_POLICY = ['name' => 'calendar_item.manage', 'park' => 'body.park_id', 'kingdom' => 'body.kingdom_id'];
    private const ITEM_POLICY = ['name' => 'calendar_item.manage', 'item' => 'path.calendar_item_id'];

    #[OA\Post(
        path: '/v2/calendar-items',
        operationId: 'createCalendarItem',
        summary: 'Create a calendar item',
        description: 'Creates a calendar item on a park or kingdom calendar and returns it. Name exactly one of `park_id` and `kingdom_id` (both is 422); '
            . 'a park item carries its park\'s kingdom. Allowed for officers with create authority over that park, or over that kingdom for a kingdom item '
            . '(the same rule as the website). The name is required, the colour is `#rrggbb` (default slate), and an end before the start is 422. '
            . 'An all-day item uses the dates of `start` and `end` only. The item is attributed to the caller. ORK admins need a secret key with `admin:write` '
            . 'when their authority rests only on the global grant. An Idempotency-Key is optional: without one, a retried request creates a second item. '
            . 'The Location header names the new item.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CalendarItemInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The item was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new item.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/CalendarItemEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::CREATE_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['CalendarItem/CreateCalendarItem']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        // The policy authorised the park when it is present; both ids are refused here, so only the authorised scope reaches the domain.
        $scope = WriteSupport::exactlyOne($in, ['park_id', 'kingdom_id']);
        $parkId = 0;
        $kingdomId = 0;
        if ($scope === 'park_id') {
            $parkId = (int) $in['park_id'];
            $kingdomId = (int) Exists::park($ctx, $parkId)['kingdom_id']; // the kingdom is always derived from the park
        } else {
            $kingdomId = (int) $in['kingdom_id'];
        }

        $created = DomainResult::flat($ctx->domain(\ApiDataCalendar::class)->create_item($ctx->token(), [
            'park_id' => $parkId,
            'kingdom_id' => $kingdomId,
            'name' => trim((string) $in['name']),
            'description' => (string) ($in['description'] ?? ''),
            'all_day' => ($in['all_day'] ?? false) === true,
            'start' => (string) $in['start'],
            'end' => (string) ($in['end'] ?? $in['start']),
            'is_officer_only' => ($in['is_officer_only'] ?? false) === true,
            'is_locals_only' => ($in['is_locals_only'] ?? false) === true,
            'color' => (string) ($in['color'] ?? ''),
        ]))->orThrow();
        $id = (int) $created->detail();
        $item = $this->readBack($ctx, $id);

        return Result::created($item, 'CalendarItem', "/api/v2/calendar-items/$id", CalendarItemMapping::subject($item));
    }

    #[OA\Patch(
        path: '/v2/calendar-items/{calendar_item_id}',
        operationId: 'updateCalendarItem',
        summary: 'Change a calendar item',
        description: 'Changes a calendar item and returns it; only the properties you send change, and the park and kingdom never do (`description: null` clears it). '
            . 'Allowed for whoever may create items at the item\'s own park or kingdom (see POST /calendar-items); anyone else gets 403 and an unknown item 404. '
            . 'The merged end must not be before the merged start (422). There is no If-Match: two simultaneous changes of one item, each changing other properties, can overwrite one another.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CalendarItemId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CalendarItemPatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The item as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/CalendarItemEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::ITEM_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['CalendarItem/UpdateCalendarItem']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $id = $request->params['calendar_item_id'];
        $in = $request->input['body'];
        if ($in === []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body', 'code' => 'required', 'message' => 'Send at least one property to change.'],
            ]);
        }
        $changes = [];
        foreach (['name', 'description', 'all_day', 'start', 'end', 'is_officer_only', 'is_locals_only', 'color'] as $k) {
            if (array_key_exists($k, $in)) {
                $changes[$k] = $k === 'name' ? trim((string) $in[$k]) : $in[$k];
            }
        }
        DomainResult::flat($ctx->domain(\ApiDataCalendar::class)->update_item($ctx->token(), $id, $changes))->orThrow();
        $item = $this->readBack($ctx, $id);

        return Result::ok($item, 'CalendarItem', CalendarItemMapping::subject($item));
    }

    #[OA\Delete(
        path: '/v2/calendar-items/{calendar_item_id}',
        operationId: 'deleteCalendarItem',
        summary: 'Delete a calendar item',
        description: 'Deletes a calendar item. Allowed for whoever may create items at the item\'s own park or kingdom (see POST /calendar-items); '
            . 'anyone else gets 403 and an unknown item, or one already deleted, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CalendarItemId')],
        responses: [
            new OA\Response(response: 204, description: 'The item was deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => self::ITEM_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['CalendarItem/DeleteCalendarItem']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataCalendar::class)->delete_item($ctx->token(), $request->params['calendar_item_id']))->orThrow();

        return Result::noContent();
    }

    /**
     * The item as `GET /calendar-items/{id}` presents it, through the uncached domain getter (never `cached()`; P3-14).
     *
     * @return array<string,mixed>
     */
    private function readBack(Context $ctx, int $id): array
    {
        $r = DomainResult::nested($ctx->domain(\CalendarItem::class)->GetCalendarItem(['CalendarItemId' => $id]));
        if (!$r->isOk()) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return CalendarItemMapping::item($id, $r->payload());
    }
}
