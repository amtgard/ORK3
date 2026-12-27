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
use Ork\Api\V2\Support\AttendanceMapping as AM;
use Ork\Api\V2\Support\EventMapping as M;
use Ork\Api\V2\Support\EventPageData;
use Ork\Api\V2\Support\EventVisibility;

/**
 * Events family, write side, part 3 (catalog section 7; Phase 3 W-12): the caller's own RSVP, removing someone else's RSVP,
 * recording a sign-in at an occurrence, and reconciling past-dated sign-ins.
 *
 * Authorisation (P3-34, P3-04). The self routes act on the Principal and nobody else: the player is never a request value. They
 * are `authenticated`, and a draft the caller may not see is 404 (`EventVisibility::visibleOccurrence`, which also pairs the
 * occurrence with the path event). Removing another player's RSVP is `any[event.cap(manage), event.cap(attendance)]` (the same
 * set that lists them), and the domain re-checks edit authority or the staff attendance flag with the caller's token. Sign-ins are
 * `event.cap(attendance)`, reconciliation `event(create)` whose id is proved to be the path event's by a fact reference.
 * The event policies answer 404 for a hidden draft (W-00.2).
 *
 * Domain calls (P3-06 map) and request keys (P3-12), built key by key and never forwarded from the body:
 *   Event::SetRsvp          MIXED (flat refusal, nested success). 4 (invalid status, "Event has ended.") -> 422, 5 (a Legend) -> 403.
 *                           Token, EventCalendarDetailId, MundaneId (always the actor), Status, EndDateGate ('datetime'); never
 *                           CoerceInvalidStatus or AllowToggleOff (no coercion, no toggle-off)
 *   Event::WithdrawRsvp     MIXED. Token, EventCalendarDetailId, MundaneId (the actor)
 *   Event::RemoveRsvp       FLAT. 5 -> 403. Token, EventCalendarDetailId, TargetMundaneId
 *   ApiDataEvents::add_occurrence_attendance (Attendance::AddAttendance)  FLAT; see that method for the keys. 4 is the website's
 *                           "not yet open" window (422, code `sign_in_not_open`) or the row's unique key (409), 5 -> 403
 *   ApiDataEvents::reconcile_past_attendance (EventPlanning::ReconcilePastAttendance)  FLAT after normalising; Token, EventId,
 *                           EventCalendarDetailId. 4 ("nothing to reconcile", or the occurrence is not the event's) -> 422
 * Clocks: the "not yet open" window compares the database's `UNIX_TIMESTAMP()` with the occurrence start read in the PHP zone (the
 * website's reading); the RSVP end gate and the reconciliation's "past" test are the domain's own PHP clock (a legacy path).
 */
final class EventRsvpWriteResource
{
    private const OCC_CAP_MANAGE = ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'manage'];
    private const OCC_CAP_ATTENDANCE = ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'attendance'];
    /** The occurrence's own event, proved to be the path event (404 for an occurrence of another event). */
    private const OCCURRENCE_EVENT_CREATE = [
        'name' => 'event',
        'id' => ['fact' => 'occurrence', 'id' => 'path.occurrence_id', 'field' => 'event_id', 'parent' => 'path.event_id'],
        'role' => 'create',
    ];

    #[OA\Put(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/rsvps/me',
        operationId: 'setMyEventOccurrenceRsvp',
        summary: 'Answer an occurrence\'s RSVP',
        description: 'Records the caller\'s own answer, `going` or `interested`, to the occurrence and returns it with the occurrence\'s totals. '
            . 'The player is always the caller, never a body value. Repeating the call, or sending the answer the caller already has, '
            . 'keeps it; switching answers replaces it; withdrawing is `DELETE .../rsvps/me`. An occurrence whose end has passed '
            . '(its start day when it has no usable end) is 422, and a Legend cannot RSVP (403). A draft the caller may not see is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/EventRsvpInput')),
        responses: [
            new OA\Response(response: 200, description: 'The caller\'s answer and the totals.', content: new OA\JsonContent(ref: '#/components/schemas/EventMyRsvpEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'rsvps:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Event/SetRsvp']]
    )]
    public function set(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        EventVisibility::visibleOccurrence($ctx, $occurrenceId, $eventId);
        $status = (string) $request->input['body']['status'];
        if (!\Event::IsAllowedRsvpStatus($status)) {
            throw AM::invalid('body.status', 'invalid_value', 'Use `going` or `interested`.');
        }
        $r = EventPageData::mixed($ctx->domain(\Event::class)->SetRsvp([
            'Token' => $ctx->token(),
            'EventCalendarDetailId' => $occurrenceId,
            'MundaneId' => $ctx->actorId(),
            'Status' => $status,
            'EndDateGate' => 'datetime',
        ]))->orThrow();

        return $this->state($ctx, $occurrenceId, (array) $r->payload());
    }

    #[OA\Delete(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/rsvps/me',
        operationId: 'withdrawMyEventOccurrenceRsvp',
        summary: 'Withdraw from an occurrence\'s RSVP',
        description: 'Removes the caller\'s own answer and returns the occurrence\'s totals; withdrawing when the caller has no answer is '
            . 'harmless. The player is always the caller. A draft the caller may not see is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The totals, with the caller\'s status null.', content: new OA\JsonContent(ref: '#/components/schemas/EventMyRsvpEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'rsvps:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Event/WithdrawRsvp']]
    )]
    public function withdraw(Request $request, Context $ctx): Result
    {
        $occurrenceId = $request->params['occurrence_id'];
        EventVisibility::visibleOccurrence($ctx, $occurrenceId, $request->params['event_id']);
        $r = EventPageData::mixed($ctx->domain(\Event::class)->WithdrawRsvp([
            'Token' => $ctx->token(),
            'EventCalendarDetailId' => $occurrenceId,
            'MundaneId' => $ctx->actorId(),
        ]))->orThrow();

        return $this->state($ctx, $occurrenceId, (array) $r->payload());
    }

    #[OA\Delete(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/rsvps/{player_id}',
        operationId: 'removeEventOccurrenceRsvp',
        summary: 'Remove a player\'s RSVP',
        description: 'Removes the named player\'s answer to the occurrence. Needs the authority to list the RSVPs: the event\'s officers, staff '
            . 'with the manage flag and staff with the attendance flag; a player removes their own answer with `DELETE .../rsvps/me` instead. '
            . 'Removing an answer that does not exist is harmless. A draft the caller may not see is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId'), new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 204, description: 'The answer is gone.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'events:write', 'ork-policy' => ['any' => [self::OCC_CAP_MANAGE, self::OCC_CAP_ATTENDANCE]], 'ork-cost' => 1, 'ork-replaces' => ['Event/RemoveRsvp']]
    )]
    public function remove(Request $request, Context $ctx): Result
    {
        // RemoveRsvp: FLAT. It re-checks edit authority or the attendance flag with the caller's token.
        DomainResult::flat($ctx->domain(\Event::class)->RemoveRsvp([
            'Token' => $ctx->token(),
            'EventCalendarDetailId' => $request->params['occurrence_id'],
            'TargetMundaneId' => $request->params['player_id'],
        ]))->orThrow();

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/attendance',
        operationId: 'createEventOccurrenceAttendance',
        summary: 'Record a sign-in at an occurrence',
        description: 'Records one sign-in of `player_id` at the occurrence and returns it, as the event page\'s "add attendance" does: the sign-in '
            . 'is dated today while the occurrence is running, otherwise its first day, is credited to the occurrence\'s park, and reactivates an inactive player. Sign-ins open 24 hours '
            . 'before the occurrence starts (422, code `sign_in_not_open`, before that). The class must be an active one, credits are '
            . 'above 0 and at most 99.99 (default 1), and the player must exist and must not be a Legend. Recording the identical sign-in twice is '
            . '409, and so is a sign-in at an event owned by a player or a unit (an old record; manage it on the website). Needs the event\'s officers or staff holding the attendance flag; a draft the caller may not see is 404. The row is attributed to '
            . 'the caller. Requires an Idempotency-Key, because clients retry on a lost response. The Location header names the player\'s attendance list.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/EventAttendanceInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The sign-in was recorded.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the player\'s attendance list.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/AttendanceEntryEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => self::OCC_CAP_ATTENDANCE, 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['Attendance/AddAttendance']]
    )]
    public function signIn(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        $in = $request->input['body'];
        M::requireOrgOwned($ctx, $eventId); // a legacy player- or unit-owned event takes no attendance through the API
        $playerId = (int) $in['player_id'];
        $credits = (float) ($in['credits'] ?? 1);
        if ($ctx->playerScope($playerId) === null) {
            throw AM::invalid('body.player_id', 'not_found', 'No such player.');
        }
        if (\Legend::isLegend($playerId)) {
            throw AM::invalid('body.player_id', 'legend', 'A Legend cannot be signed in.');
        }
        AM::requireActiveClass($ctx, (int) $in['class_id']);
        AM::requireCreditScale($credits);

        $r = $ctx->domain(\ApiDataEvents::class)->add_occurrence_attendance(
            $ctx->token(),
            $eventId,
            $occurrenceId,
            $playerId,
            (int) $in['class_id'],
            $credits,
            ($in['online'] ?? false) === true
        );
        if (!empty($r['NotOpen'])) {
            throw AM::invalid('path.occurrence_id', 'sign_in_not_open', (string) $r['Detail']);
        }
        // The wrapper answers 3 (409) only for the duplicate it re-read, 1 (500) for any other refusal of the validated input.
        $created = DomainResult::flat($r)->orThrow();
        $row = $ctx->domain(\ApiDataAttendance::class)->attendance_row((int) $created->detail());
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Attendance not found');
        }

        return Result::created(
            AM::entry($row, EventVisibility::canView($ctx, $eventId)),
            'AttendanceEntry',
            "/api/v2/players/$playerId/attendance",
            Subject::player($playerId)
        );
    }

    #[OA\Post(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/attendance/reconciliations',
        operationId: 'createEventOccurrenceAttendanceReconciliation',
        summary: 'Move past-dated sign-ins to a new occurrence',
        description: 'For an occurrence of a kingdom or park event (409 for an old player- or unit-owned event) that has sign-ins dated before today (the server\'s PHP date), creates a new, non-current occurrence '
            . 'spanning those dates (a copy of the occurrence\'s venue and details) and moves those sign-ins to it, leaving later ones where they are. '
            . 'Nothing to move is 422. The steps are separate writes without a transaction, an address on the occurrence is looked up on the map '
            . '(not guaranteed), and a failure part-way can leave the new occurrence without the sign-ins; repeating the call with a new key is safe. '
            . 'Needs create authority over the event. A draft the caller may not see is 404. Requires an Idempotency-Key.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The sign-ins were moved.',
                headers: [new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true']))],
                content: new OA\JsonContent(ref: '#/components/schemas/EventAttendanceReconciliationEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => self::OCCURRENCE_EVENT_CREATE, 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['EventPlanning/ReconcilePastAttendance']]
    )]
    public function reconcile(Request $request, Context $ctx): Result
    {
        $occurrenceId = $request->params['occurrence_id'];
        M::requireOrgOwned($ctx, $request->params['event_id']); // it records attendance and adds an occurrence: not for a legacy event
        $created = DomainResult::flat($ctx->domain(\ApiDataEvents::class)->reconcile_past_attendance(
            $ctx->token(),
            $request->params['event_id'],
            $occurrenceId
        ))->orThrow();

        return Result::ok(
            ['occurrence_id' => $occurrenceId, 'new_occurrence_id' => (int) $created->detail()],
            'EventAttendanceReconciliation',
            Subject::event($request->params['event_id'])
        );
    }

    /** The caller's answer and the totals, from SetRsvp / WithdrawRsvp's nested success payload. */
    private function state(Context $ctx, int $occurrenceId, array $p): Result
    {
        $mine = (string) ($p['MyStatus'] ?? '');

        return Result::ok([
            'occurrence_id' => $occurrenceId,
            'status' => $mine === '' ? null : $mine,
            'going' => (int) ($p['Going'] ?? 0),
            'interested' => (int) ($p['Interested'] ?? 0),
            'total' => (int) ($p['Total'] ?? 0),
        ], 'EventMyRsvp', Subject::player($ctx->actorId()));
    }
}
