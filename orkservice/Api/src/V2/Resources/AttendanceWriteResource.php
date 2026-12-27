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
use Ork\Api\V2\Support\AttendanceMapping as M;
use Ork\Api\V2\Support\EventMapping;
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Attendance writes, part 1 (catalog section 9; task W-05.1): record, correct and remove a sign-in, and a player's own
 * class change. The links and by-token sign-ins are AttendanceLinksWriteResource.
 *
 * Statuses (G-05, CO-4). An attendance row is a PARENTLESS fact: nothing in `/attendance/{attendance_id}` names its owner.
 * Both row routes therefore resolve the row's own scope through fact references in the policy, so a refused caller gets
 * 404, never a 403 that would show the row exists. The same draft rule as the event routes applies (P3-04): an attendance
 * scope on a draft the caller may not see is 404.
 *
 * Dates. "Not in the future" is judged by the DATABASE clock (`ApiDataAttendance::database_today`), the clock the domain
 * and the reports compare with: PHP runs in the configured local zone, the database in UTC.
 *
 * Read-back (P3-14). Every success body is the same AttendanceEntry the park attendance list returns, mapped by
 * `Support/AttendanceMapping::entry` and presented with the same Subject (the player), so tiers are identical.
 */
final class AttendanceWriteResource
{
    /** First present wins (the policy), the handler then rejects more than one (`WriteSupport::exactlyOne`). */
    private const CREATE_POLICY = ['name' => 'attendance.scope', 'occurrence' => 'body.occurrence_id', 'park' => 'body.park_id', 'kingdom' => 'body.kingdom_id'];

    /**
     * The scope the row was recorded on, read through the parentless `attendance` fact (404 on any refusal, CO-4). The
     * occurrence wins when the row has one, then the event, park and kingdom, as AttendanceScopePolicy and the domain order them.
     */
    private const ROW_POLICY = [
        'name' => 'attendance.scope',
        'occurrence' => ['fact' => 'attendance', 'id' => 'path.attendance_id', 'field' => 'occurrence_id'],
        'event' => ['fact' => 'attendance', 'id' => 'path.attendance_id', 'field' => 'event_id'],
        'park' => ['fact' => 'attendance', 'id' => 'path.attendance_id', 'field' => 'park_id'],
        'kingdom' => ['fact' => 'attendance', 'id' => 'path.attendance_id', 'field' => 'kingdom_id'],
    ];

    #[OA\Post(
        path: '/v2/attendance',
        operationId: 'createAttendance',
        summary: 'Record a sign-in for a player',
        description: 'Records one sign-in of `player_id` at a park, a kingdom or an event occurrence and returns it. An event owned by a player or a unit (an old record, with no kingdom or park) takes no attendance through the API: 409, manage it on the website. Name exactly one of '
            . '`occurrence_id`, `park_id` and `kingdom_id`; more than one is 422. Allowed for officers with edit authority over that park or kingdom, '
            . 'and for the event\'s officers and the staff of that occurrence who hold the attendance flag (a refused caller of a draft event gets 404). '
            . 'The class must be an active one, credits are above 0 and at most 99.99, and the date is never after today by the server\'s database clock '
            . 'or before 1983. An occurrence sign-in is dated on a day the occurrence runs: by default today while it is running, otherwise its first day. The player must exist and must not be a Legend. Like the website, an inactive '
            . 'player is reactivated by the sign-in. Recording the identical sign-in twice (same player, day, scope, class, note and persona) is 409. The row is attributed to the caller. Requires an Idempotency-Key, because clients retry on a lost response. '
            . 'The Location header names the player\'s attendance list: a single sign-in has no route of its own. One call records one player: there is no batch sign-in, so loop over the players with a fresh `Idempotency-Key` for each.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AttendanceInput')),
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
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => self::CREATE_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['Attendance/AddAttendance']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $in = $request->input['body'];
        // The policy authorised the first scope present; more than one is refused here, so only the authorised scope reaches the domain.
        $scope = WriteSupport::exactlyOne($in, ['occurrence_id', 'park_id', 'kingdom_id']);
        if ($scope === 'occurrence_id') {
            EventMapping::requireOrgOwnedOccurrence($ctx, (int) $in['occurrence_id']); // a legacy player- or unit-owned event takes no credit
        }
        $playerId = (int) $in['player_id'];
        $classId = (int) $in['class_id'];
        $credits = (float) $in['credits'];

        if ($ctx->playerScope($playerId) === null) {
            throw M::invalid('body.player_id', 'not_found', 'No such player.');
        }
        if (\Legend::isLegend($playerId)) {
            throw M::invalid('body.player_id', 'legend', 'A Legend cannot be signed in.');
        }
        M::requireActiveClass($ctx, $classId);
        M::requireCreditScale($credits);

        $data = $ctx->domain(\ApiDataAttendance::class);
        if ($scope === 'occurrence_id') {
            $span = $data->occurrence_span((int) $in['occurrence_id']);
            if ($span === null) {
                throw new Problem(404, ErrorCodes::NOT_FOUND, 'Occurrence not found');
            }
            $date = \Event::ClampAttendanceDate($in['date'] ?? null, $span['start'], $span['end'], $data->database_today());
            if (isset($in['date']) && $in['date'] !== $date) {
                throw M::invalid('body.date', 'conflict', 'An event sign-in is dated on a day the event runs; leave `date` out for ' . $date . '.');
            }
            $dateField = isset($in['date']) ? 'body.date' : 'body.occurrence_id';
        } else {
            if (!isset($in['date'])) {
                throw M::invalid('body.date', 'required', 'A park or kingdom sign-in needs a `date`.');
            }
            $date = (string) $in['date'];
            $dateField = 'body.date';
        }
        if ($date > $data->database_today()) {
            throw M::invalid($dateField, 'date_in_future', 'A sign-in cannot be recorded for a day after today.');
        }
        self::requireRealDate($dateField, $date);

        // Attendance::AddAttendance: FLAT status, the new id in `Detail`. It re-checks the caller's authority with the token, and reads every
        // request key unguarded, so each is passed explicitly. ReactivateInactive is true as on the website (Model_Attendance::add_attendance).
        try {
            $created = DomainResult::flat($ctx->domain(\Attendance::class)->AddAttendance([
                'Token' => $ctx->token(),
                'AttendanceId' => 0,
                'EventId' => 0,
                'EventCalendarDetailId' => $scope === 'occurrence_id' ? (int) $in['occurrence_id'] : 0,
                'ParkId' => $scope === 'park_id' ? (int) $in['park_id'] : 0,
                'KingdomId' => $scope === 'kingdom_id' ? (int) $in['kingdom_id'] : 0,
                'MundaneId' => $playerId,
                'ClassId' => $classId,
                'Date' => $date,
                'Credits' => $credits,
                'Persona' => (string) ($in['persona'] ?? ''),
                'Note' => (string) ($in['note'] ?? ''),
                'Online' => ($in['online'] ?? false) === true ? 1 : 0,
                'ReactivateInactive' => true,
            ]))->orThrow();
        } catch (Problem $e) {
            // The domain reports a duplicate (the row's unique key) as "invalid parameter", like any other refusal.
            if ($e->status === 422 && $data->sign_in_exists($scope, (int) $in[$scope], $playerId, $classId, $date, (string) ($in['persona'] ?? ''), (string) ($in['note'] ?? ''))) {
                throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'This sign-in is already recorded.');
            }
            throw $e;
        }

        [$entry] = $this->readBack($ctx, (int) $created->detail());

        return Result::created($entry, 'AttendanceEntry', "/api/v2/players/$playerId/attendance", Subject::player($playerId));
    }

    #[OA\Patch(
        path: '/v2/attendance/{attendance_id}',
        operationId: 'updateAttendance',
        summary: 'Correct a sign-in',
        description: 'Changes the class, credits or date of one sign-in and returns it; only the properties you send change, and the player and '
            . 'the scope never do. Allowed for whoever may record sign-ins at the row\'s own park, kingdom or event (see POST /attendance); anyone '
            . 'else, and an unknown row, gets 404. A Legend\'s rows are corrected by kingdom officers and admins only (403). The change is audited '
            . 'and attributed to the caller. A change that would make the row identical to another sign-in (same player, day, scope, class, note and persona) is 409. A sign-in at an event with no kingdom or park owner (a legacy personal or unit event) cannot be corrected here (409; manage it on the website). There is no If-Match: two simultaneous corrections of one row, each changing different properties, '
            . 'can overwrite one another.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AttendanceId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AttendancePatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The sign-in as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceEntryEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => self::ROW_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Attendance/SetAttendance']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $id = $request->params['attendance_id'];
        $in = $request->input['body'];
        if ($in === []) {
            throw M::invalid('body', 'required', 'Send at least one of `class_id`, `credits` and `date`.');
        }
        $data = $ctx->domain(\ApiDataAttendance::class);
        // User decision 2026-12-02 (events are officer-only): a sign-in at a legacy player- or unit-owned event cannot be edited here.
        $current = $data->attendance_row($id);
        if ($current !== null && (int) ($current['EventId'] ?? 0) > 0) {
            EventMapping::requireOrgOwned($ctx, (int) $current['EventId']);
        }
        $changes = [];
        if (array_key_exists('class_id', $in)) {
            M::requireActiveClass($ctx, (int) $in['class_id']);
            $changes['class_id'] = (int) $in['class_id'];
        }
        if (array_key_exists('credits', $in)) {
            M::requireCreditScale((float) $in['credits']);
            $changes['credits'] = (float) $in['credits'];
        }
        if (array_key_exists('date', $in)) {
            if ((string) $in['date'] > $data->database_today()) {
                throw M::invalid('body.date', 'date_in_future', 'A sign-in cannot be dated after today.');
            }
            self::requireRealDate('body.date', (string) $in['date']);
            $changes['date'] = (string) $in['date'];
        }

        // ApiDataAttendance::update_attendance: reads the row, overlays the sent keys and calls Attendance::SetAttendance once (P3-11); FLAT status.
        DomainResult::flat($data->update_attendance($ctx->token(), $id, $changes))->orThrow();
        [$entry, $playerId] = $this->readBack($ctx, $id);
        // SetAttendance ignores a failed save and answers success. The only way for the row's save to fail is its unique key (the same
        // player, day, scope, class, note and persona already recorded), so a read-back that differs from the request is that conflict.
        if (
            (isset($changes['class_id']) && $entry['class_id'] !== $changes['class_id'])
            || (isset($changes['credits']) && abs($entry['credits'] - $changes['credits']) > 0.001)
            || (isset($changes['date']) && $entry['date'] !== $changes['date'])
        ) {
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', 'The change was not applied: an identical sign-in is already recorded.');
        }

        return Result::ok($entry, 'AttendanceEntry', Subject::player($playerId));
    }

    #[OA\Delete(
        path: '/v2/attendance/{attendance_id}',
        operationId: 'deleteAttendance',
        summary: 'Remove a sign-in',
        description: 'Deletes one sign-in. Allowed for whoever may record sign-ins at the row\'s own park, kingdom or event (see POST /attendance); '
            . 'anyone else, and an unknown row, gets 404. A Legend\'s rows are removed by kingdom officers and admins only (403). The removal is '
            . 'audited with the row\'s prior state. Removing a row that is already gone is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AttendanceId')],
        responses: [
            new OA\Response(response: 204, description: 'The sign-in was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:write', 'ork-policy' => self::ROW_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Attendance/RemoveAttendance']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        // Attendance::RemoveAttendance: FLAT status; it re-checks authority from the row and reads every request key unguarded.
        DomainResult::flat($ctx->domain(\Attendance::class)->RemoveAttendance([
            'Token' => $ctx->token(),
            'AttendanceId' => $request->params['attendance_id'],
            'EventId' => 0,
            'EventCalendarDetailId' => 0,
            'ParkId' => 0,
            'KingdomId' => 0,
        ]))->orThrow();

        return Result::noContent();
    }

    #[OA\Patch(
        path: '/v2/me/attendance/{attendance_id}',
        operationId: 'updateMyAttendance',
        summary: 'Change the class on one of my own sign-ins',
        description: 'Lets a player change the class on any sign-in recorded for them: a self sign-in through a link, or one an officer '
            . 'entered. Credits, date and scope never change here. A row that is not the caller\'s, and an unknown row, answer 404. A Legend '
            . 'cannot change their own sign-ins (403). The change is audited with the prior and new class.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AttendanceId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AttendanceClassInput')),
        responses: [
            new OA\Response(response: 200, description: 'The sign-in as it now stands.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceEntryEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'attendance:write',
            'ork-policy' => ['name' => 'self', 'player' => ['fact' => 'attendance', 'id' => 'path.attendance_id', 'field' => 'player_id']],
            'ork-cost' => 1,
            'ork-replaces' => ['Attendance/UpdateSelfSigninClass'],
        ]
    )]
    public function updateMine(Request $request, Context $ctx): Result
    {
        $id = $request->params['attendance_id'];
        $classId = (int) $request->input['body']['class_id'];
        M::requireActiveClass($ctx, $classId);

        // Attendance::UpdateSelfSigninClass: FLAT status; the ownership check is the policy's fact reference, and the domain checks it again.
        DomainResult::flat($ctx->domain(\Attendance::class)->UpdateSelfSigninClass([
            'Token' => $ctx->token(),
            'AttendanceId' => $id,
            'ClassId' => $classId,
        ]))->orThrow();
        [$entry, $playerId] = $this->readBack($ctx, $id);

        return Result::ok($entry, 'AttendanceEntry', Subject::player($playerId));
    }

    /**
     * The row as the park attendance list presents it, through a bound query (never a cached domain getter).
     *
     * @return array{0:array<string,mixed>,1:int} the AttendanceEntry data and the row's player id
     */
    private function readBack(Context $ctx, int $attendanceId): array
    {
        $row = $ctx->domain(\ApiDataAttendance::class)->attendance_row($attendanceId);
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Attendance not found');
        }
        $eventId = (int) ($row['EventId'] ?? 0);
        $showEvent = $eventId > 0 && EventVisibility::canView($ctx, $eventId);

        return [M::entry($row, $showEvent), (int) ($row['MundaneId'] ?? 0)];
    }

    private static function requireRealDate(string $field, string $date): void
    {
        if (\Attendance::NormalizeAttendanceDate($date) !== $date) {
            throw M::invalid($field, 'invalid', 'A sign-in needs a real date, 1983-01-01 or later.');
        }
    }
}
