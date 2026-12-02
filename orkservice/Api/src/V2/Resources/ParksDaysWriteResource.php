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
use Ork\Api\V2\Support\ParkWriteSupport;

/**
 * Parks family, write side, part 3a (Phase 3 W-07.3): recurring park days. A day carries one of four recurrence rules; the
 * body is checked and cleaned by ParkWriteSupport::normaliseDay (the fields the rule needs are required, the others are
 * cleared) and turned into the domain request by ParkWriteSupport::dayRequest, key by key (P3-12). Times are wall-clock
 * `HH:MM` and are never converted.
 *
 * Domain calls (P3-06 map): Park::AddParkDay answers null on success, so ApiDataParks::add_park_day reads the new id back
 * by the row's unique values (a duplicate of the table's key, which the domain drops silently, is a 409). Park::EditParkDay
 * answers a FLAT standard status (0, 4 -> 422, 5 -> 403); the table's unique key is checked first so a clash is a 409
 * instead of a silent no-op. Park::RemoveParkDay goes through ApiDataParks::remove_park_day (its 403-for-not-found is -1,
 * 404). PATCH is read, merge, write (P3-11): EditParkDay replaces every field, so the stored day is read first.
 */
final class ParksDaysWriteResource
{
    private const PARK_EDIT = ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'];
    /** The day's own park, proved to be the path park (404 for a day of another park). */
    private const DAY_PARK_EDIT = [
        'name' => 'park',
        'id' => ['fact' => 'park_day', 'id' => 'path.park_day_id', 'field' => 'park_id', 'parent' => 'path.park_id'],
        'role' => 'edit',
    ];
    /** The properties of a day a PATCH merges: the input schema's. */
    private const DAY_FIELDS = [
        'recurrence', 'week_day', 'week_of_month', 'month_day', 'week_interval', 'start_date', 'time', 'purpose', 'description',
        'online', 'alternate_location', 'address', 'city', 'province', 'postal_code', 'map_url', 'location_url',
    ];

    #[OA\Post(
        path: '/v2/parks/{park_id}/days',
        operationId: 'createParkDay',
        summary: 'Add a recurring park day',
        description: 'Adds a recurring meeting day to the park and returns it. The recurrence decides which properties are required: weekly '
            . 'needs `week_day`, week-of-month needs `week_of_month` and `week_day`, monthly needs `month_day`, every-x-weeks needs '
            . '`week_interval` and `start_date`; properties the recurrence does not use are cleared. The time is the park\'s wall-clock '
            . '`HH:MM`. A day that meets at the park uses the park\'s own address; an alternate location is looked up on the map. A park '
            . 'may not have two days with the same weekday, month day, purpose and description (409). Needs edit authority over the park.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkDayInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The day was added.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new park day.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/ParkDayEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::PARK_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Park/AddParkDay']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $day = ParkWriteSupport::normaliseDay($request->input['body']);
        $req = ParkWriteSupport::dayRequest($day);
        $data = $ctx->domain(\ApiDataParks::class);
        $this->refuseDuplicate($data, $parkId, $req, 0);

        $added = DomainResult::flat($data->add_park_day($req + ['Token' => $ctx->token(), 'ParkId' => $parkId]))->orThrow();
        $dayId = (int) $added->detail();

        return Result::created($this->dayOf($ctx, $parkId, $dayId), 'ParkDay', "/api/v2/parks/$parkId/days/$dayId", Subject::park($parkId));
    }

    #[OA\Patch(
        path: '/v2/parks/{park_id}/days/{park_day_id}',
        operationId: 'updateParkDay',
        summary: 'Change a recurring park day',
        description: 'Changes the properties sent and leaves the others as they are (`null` clears a nullable one); returns the day. The day '
            . 'as changed must still be valid for its recurrence: changing the recurrence needs the properties the new rule uses. Without '
            . '`If-Match` the change is read, merged and written in one request, so two simultaneous changes to the same day can overwrite '
            . 'each other. A day that does not belong to this park is 404; two days of a park may not share weekday, month day, purpose and '
            . 'description (409). Needs edit authority over the park.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId'), new OA\Parameter(ref: '#/components/parameters/ParkDayId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ParkDayPatch')),
        responses: [
            new OA\Response(response: 200, description: 'The changed day.', content: new OA\JsonContent(ref: '#/components/schemas/ParkDayEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::DAY_PARK_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Park/EditParkDay']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $dayId = $request->params['park_day_id'];
        $current = $this->dayOf($ctx, $parkId, $dayId);
        // EditParkDay replaces every field, so the stored day is the base and the body overlays it (P3-11).
        $merged = array_intersect_key($current, array_flip(self::DAY_FIELDS));
        $day = ParkWriteSupport::normaliseDay(array_replace($merged, $request->input['body']));
        $req = ParkWriteSupport::dayRequest($day);
        $data = $ctx->domain(\ApiDataParks::class);
        $this->refuseDuplicate($data, $parkId, $req, $dayId);

        DomainResult::flat($ctx->domain(\Park::class)->EditParkDay($req + ['Token' => $ctx->token(), 'ParkDayId' => $dayId]))->orThrow();

        return Result::ok($this->dayOf($ctx, $parkId, $dayId), 'ParkDay', Subject::park($parkId));
    }

    #[OA\Delete(
        path: '/v2/parks/{park_id}/days/{park_day_id}',
        operationId: 'deleteParkDay',
        summary: 'Remove a recurring park day',
        description: 'Removes one recurring day from the park; the removal is recorded in the ORK audit trail. A day that does not belong '
            . 'to this park is 404. Needs edit authority over the park.',
        tags: ['Parks'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId'), new OA\Parameter(ref: '#/components/parameters/ParkDayId')],
        responses: [
            new OA\Response(response: 204, description: 'The day was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'org:write', 'ork-policy' => self::DAY_PARK_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Park/RemoveParkDay']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataParks::class)->remove_park_day([
            'Token' => $ctx->token(),
            'ParkDayId' => $request->params['park_day_id'],
        ]))->orThrow();

        return Result::noContent();
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** The day as `GET /v2/parks/{park_id}/days` lists it, read after the write; 404 when it is not one of the park's. */
    private function dayOf(Context $ctx, int $parkId, int $dayId): array
    {
        foreach (ParkMapping::days($ctx, $parkId) as $day) {
            if ($day['park_day_id'] === $dayId) {
                return $day;
            }
        }
        throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park day not found');
    }

    /**
     * The table's unique key (park, weekday, month day, purpose, description): the domain drops a clashing save without
     * a word, so the clash is answered here.
     *
     * @param array<string,mixed> $req the domain request from dayRequest()
     */
    private function refuseDuplicate(object $data, int $parkId, array $req, int $excludeId): void
    {
        if ($data->park_day_conflict($parkId, (string) $req['WeekDay'], (int) $req['MonthDay'], (string) $req['Purpose'], (string) $req['Description'], $excludeId) !== null) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'This park already has a day with the same weekday, month day, purpose and description.');
        }
    }
}
