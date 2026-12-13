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
use Ork\Api\V2\Support\CourtReadBack;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Court writes, the court itself (catalog section 11, task W-16.1; rulings P3-39, P3-10, P3-13): create, change, status, mode and
 * printed. The lines, artisans and presence are `CourtLinesWriteResource`; the notes `CourtNotesWriteResource`.
 *
 * Authorization (P3-10): `Court::*` checks NOTHING, so the route's static policy is the whole gate and no route uses policy `domain`.
 * The create is `court.scope` (`Court::canManage` on the body's park, else kingdom: a kingdom editor, the park's editor for a park
 * court, or a Monarch, Regent or Prime Minister of that scope; ORK admins with `admin:write`). Every other route is `court.manage`
 * on the path court (the same rule on the court's own kingdom and park). A refused caller gets 403 for an existing court and 404 for
 * an unknown one (CO-4, a plain path reference).
 *
 * Per-call status map (P3-06). Every call goes through `ApiDataCourts` (the domain returns a bare id, bool or nothing), which
 * returns the standard FLAT status: 0 success, -1 not found (404), 3 state conflict (409; a complete court is never changed again
 * and `PUT /status` never accepts `complete`), 4 invalid (422).
 *   create_court   Court::createCourt (0 = bad date) then setCourtMode: 0 -> 201 with the re-read court; 4 -> 422.
 *   update_court   Court::updateCourt (false = complete, bad date or Legend): 0 -> 200 with the re-read court; -1 -> 404; 3 -> 409; 4 -> 422.
 *   set_status     Court::setCourtMode, getDefaultRecorder, updateCourt, snapshotCourtGivers, updateCourtStatus (the website's publish
 *                  sequence): 0 -> 200; -1; 3; 4 as above.
 *   set_mode       Court::setCourtMode: 0 -> 200; -1; 3.
 *   mark_printed   Court::markCourtPrinted: 0 -> 200; -1; 3.
 * Domain request keys sent (P3-12), built key by key from validated input, never the body: createCourt `kingdom_id` (always derived from
 * the park when a park is named), `park_id`, `name`, `court_date`, `event_calendardetail_id` (the occurrence, checked against the
 * kingdom and the draft rule first), `created_by` (the ACTOR); updateCourt `Name`, `CourtDate`, `EventCalendarDetailId`,
 * `RecorderMundaneId` (only the sent keys); setCourtMode `mode`. None is a fetch-by-URL key.
 *
 * Read-back (P3-14): every success body is the `Court` of `GET /courts/{id}` (CourtMapping::mapCourt, through the uncached domain
 * getters). Idempotency is optional on the create (the domain does not dedupe courts).
 */
final class CourtsWriteResource
{
    private const MANAGE_POLICY = ['name' => 'court.manage', 'court' => 'path.court_id'];
    private const CREATE_POLICY = ['name' => 'court.scope', 'kingdom' => 'body.kingdom_id', 'park' => 'body.park_id'];

    #[OA\Post(
        path: '/v2/courts',
        operationId: 'createCourt',
        summary: 'Create a court',
        description: 'Creates a draft court for a kingdom or park and returns it with its (empty) agenda. Name exactly one of `park_id` and `kingdom_id` '
            . '(both is 422); a park court carries its park\'s kingdom. `occurrence_id`, when given, must be an occurrence of an event of that '
            . 'kingdom that the caller may see (422 otherwise). The court is created by the caller. Allowed for whoever manages courts there: a '
            . 'kingdom editor, the park\'s editor for a park court, or a Monarch, Regent or Prime Minister of the kingdom or park; anyone else '
            . 'gets 403. ORK admins need a secret key with `admin:write` when their authority rests only on the global grant. An '
            . 'Idempotency-Key is optional: without one, a retried request creates a second court. The Location header names the new court.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKeyOptional')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The court was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new court.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::CREATE_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Court/CreateCourt']]
    )]
    public function createCourt(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        // The policy authorised the park when it is present; both ids are refused here, so only the authorised scope reaches the domain.
        $scope = WriteSupport::exactlyOne($in, ['park_id', 'kingdom_id']);
        $parkId = 0;
        if ($scope === 'park_id') {
            $parkId = (int) $in['park_id'];
            $kingdomId = (int) Exists::park($ctx, $parkId)['kingdom_id']; // the kingdom is always derived from the park
        } else {
            $kingdomId = (int) $in['kingdom_id'];
        }
        $occurrence = (int) ($in['occurrence_id'] ?? 0);
        if ($occurrence > 0) {
            self::checkOccurrence($ctx, $occurrence, $kingdomId);
        }

        $created = DomainResult::flat($ctx->domain(\ApiDataCourts::class)->create_court($ctx->actorId(), [
            'kingdom_id' => $kingdomId,
            'park_id' => $parkId,
            'name' => (string) $in['name'],
            'court_date' => (string) ($in['court_date'] ?? ''),
            'occurrence_id' => $occurrence,
            'mode' => (string) ($in['mode'] ?? 'run'),
        ]))->orThrow();
        $id = (int) $created->detail();

        return Result::created(CourtReadBack::court($ctx, $id), 'Court', "/api/v2/courts/$id", Subject::none());
    }

    #[OA\Patch(
        path: '/v2/courts/{court_id}',
        operationId: 'updateCourt',
        summary: 'Change a court\'s details',
        description: 'Changes a court\'s name, date, event occurrence or recorder and returns it; only the properties you send change (`null` clears the '
            . 'date, the occurrence or the recorder). Status, mode and the print stamp have their own routes and are not accepted here, and the '
            . 'court\'s kingdom and park never change. A new `recorder_id` must be a player who can manage courts of this kingdom or park and '
            . 'is not a Legend (422). A complete court cannot be changed (409). Allowed for whoever manages courts there; anyone else gets 403 '
            . 'and an unknown court 404. There is no If-Match: two simultaneous changes of one court, each changing other properties, can '
            . 'overwrite one another.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtPatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The court as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/CourtEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::MANAGE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/UpdateCourt']]
    )]
    public function updateCourt(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $in = $request->input['body'];
        $changes = [];
        foreach (['name', 'court_date', 'occurrence_id', 'recorder_id'] as $k) {
            if (array_key_exists($k, $in)) {
                $changes[$k] = $in[$k];
            }
        }
        if ($changes === []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body', 'code' => 'required', 'message' => 'Send at least one property to change.'],
            ]);
        }
        if (isset($changes['name']) && trim((string) $changes['name']) === '') {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body.name', 'code' => 'required', 'message' => 'The name cannot be empty.'],
            ]);
        }
        $data = $ctx->domain(\ApiDataCourts::class);
        if (isset($changes['occurrence_id'])) {
            $row = $data->court_row($courtId);
            if ($row !== null) {
                self::checkOccurrence($ctx, (int) $changes['occurrence_id'], $row['kingdom_id']);
            }
        }
        DomainResult::flat($data->update_court($courtId, $changes))->orThrow();

        return Result::ok(CourtReadBack::court($ctx, $courtId), 'Court', Subject::none());
    }

    #[OA\Put(
        path: '/v2/courts/{court_id}/status',
        operationId: 'setCourtStatus',
        summary: 'Set the status of a court',
        description: 'Moves a court between `draft` and `published` and returns it. Publishing also sets the mode when `mode` is sent, fills an empty '
            . 'recorder with the kingdom or park\'s Prime Minister (else the caller) and freezes the Crown that will confer the honors, so a '
            . 'later reign change cannot change who is credited. `complete` is never accepted here: a court is completed only by finalizing '
            . 'it. A complete court cannot be moved back (409). Allowed for whoever manages courts there; anyone else gets 403 and an unknown '
            . 'court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtStatusInput')),
        responses: [
            new OA\Response(response: 200, description: 'The court as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/CourtEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::MANAGE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/UpdateCourtStatus']]
    )]
    public function setCourtStatus(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $in = $request->input['body'];
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->set_status($ctx->actorId(), $courtId, (string) $in['status'], isset($in['mode']) ? (string) $in['mode'] : null))->orThrow();

        return Result::ok(CourtReadBack::court($ctx, $courtId), 'Court', Subject::none());
    }

    #[OA\Put(
        path: '/v2/courts/{court_id}/mode',
        operationId: 'setCourtMode',
        summary: 'Set the mode of a court',
        description: 'Sets whether the court is being planned (`plan`) or run (`run`) and returns it. A complete court cannot be changed (409). Allowed '
            . 'for whoever manages courts there; anyone else gets 403 and an unknown court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtModeInput')),
        responses: [
            new OA\Response(response: 200, description: 'The court as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/CourtEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::MANAGE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/SetCourtMode']]
    )]
    public function setCourtMode(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->set_mode($courtId, (string) $request->input['body']['mode']))->orThrow();

        return Result::ok(CourtReadBack::court($ctx, $courtId), 'Court', Subject::none());
    }

    #[OA\Post(
        path: '/v2/courts/{court_id}/printed',
        operationId: 'markCourtPrinted',
        summary: 'Record that the court packet was printed',
        description: 'Stamps the court with the time of printing and the number of lines on the printed agenda, and freezes the Crown roster that will confer '
            . 'the honors, then returns the court. The planner compares the stamped count with the live one to warn that a line was added or '
            . 'removed after printing. Sends no body. A complete court cannot be changed (409). Allowed for whoever manages courts there; '
            . 'anyone else gets 403 and an unknown court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The court with its print stamp.', content: new OA\JsonContent(ref: '#/components/schemas/CourtEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::MANAGE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/MarkCourtPrinted']]
    )]
    public function markCourtPrinted(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->mark_printed($courtId))->orThrow();

        return Result::ok(CourtReadBack::court($ctx, $courtId), 'Court', Subject::none());
    }

    #[OA\Put(
        path: '/v2/courts/{court_id}/presence',
        operationId: 'touchCourtPresence',
        summary: 'Announce that I am viewing a court',
        description: 'Records the caller on the court\'s roster of managers who are looking at it right now and returns the whole roster. Call it about '
            . 'every 15 seconds while a court is open: a manager who has not called for 45 seconds drops off. It shares the roster the website\'s '
            . 'court planner keeps, so API clients and website users see each other. The roster is best-effort and is held in a cache: it is empty '
            . 'but for the caller when the cache is unavailable, and two managers calling in the same instant can miss one another for one beat. '
            . 'Sends no body. Allowed for whoever manages courts there, including on a complete court; anyone else gets 403 and an unknown court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'Everyone currently viewing the court, the caller included.', content: new OA\JsonContent(ref: '#/components/schemas/CourtPresenceListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::MANAGE_POLICY, 'ork-cost' => 1]
    )]
    public function touchCourtPresence(Request $request, Context $ctx): Result
    {
        $roster = $ctx->domain(\ApiDataCourts::class)->touch_presence($request->params['court_id'], $ctx->actorId());
        $items = array_map(static fn (array $e): array => [
            'player_id' => (int) $e['uid'],
            'persona' => (string) $e['name'],
            'last_seen_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $e['last_seen']),
        ], $roster);

        return Result::collection($items, 'CourtPresence', null, null, ['count' => count($items)]);
    }

    /**
     * The occurrence must be one the caller may see (the draft rule, P3-04) of an event of the court's kingdom (P3-39b); anything
     * else is the same 422, so the answer never reveals that a hidden draft exists.
     */
    private static function checkOccurrence(Context $ctx, int $occurrenceId, int $kingdomId): void
    {
        try {
            $scope = EventVisibility::visibleOccurrence($ctx, $occurrenceId);
        } catch (Problem $e) {
            $scope = null;
        }
        if ($scope === null || (int) $scope['kingdom_id'] !== $kingdomId) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body.occurrence_id', 'code' => 'not_found', 'message' => 'No such occurrence of an event of this court\'s kingdom.'],
            ]);
        }
    }
}
