<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\AttendanceMapping;
use Ork\Api\V2\Support\EventVisibility;

/**
 * Attendance reads, part 2 (catalog section 9; task R-10.2): a park's averages and day type, an occurrence's attendance
 * list and the caller's last class. The occurrence list uses the one draft rule (P2-28): a draft the caller may not see,
 * an unknown occurrence and an occurrence under the wrong event all answer 404; the pair is checked here because a
 * `key` route cannot carry a fact reference (P2-04).
 */
final class AttendanceOccurrenceResource
{
    private const MAX_ROWS = 1000;
    private const TYPES = ['all', 'in_person', 'online'];

    #[OA\Get(
        path: '/v2/parks/{park_id}/attendance/averages',
        operationId: 'getParkAttendanceAverages',
        summary: 'Get a park\'s average attendance',
        description: 'Returns the park\'s average distinct players per month over the last year and per week over the last six months, '
            . 'as the park page shows them. `type` splits in-person from online sign-ins (default `all`). The result is cached for '
            . 'ten minutes. Anyone may call it.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'type', in: 'query', required: false, description: 'Which sign-ins to count.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The averages.', content: new OA\JsonContent(ref: '#/components/schemas/ParkAveragesEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => 600, 'ork-replaces' => ['ParkProfile/GetParkAttendanceAverages']]
    )]
    public function averages(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $type = (string) ($request->input['query']['type'] ?? 'all');
        if (!in_array($type, self::TYPES, true)) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => 'query.type', 'message' => 'Must be all, in_person or online.']]);
        }
        $this->requirePark($ctx, $parkId);

        // ParkProfile::GetParkAttendanceAverages (RAW array); it takes no viewer, so the result is shared by every caller.
        $d = $ctx->cached(['park_id' => $parkId, 'type' => $type], 600, static function () use ($ctx, $parkId, $type): array {
            $a = $ctx->domain(\ParkProfile::class)->GetParkAttendanceAverages($parkId, $type);

            return ['weekly_average' => (float) ($a['WeeklyAvg'] ?? 0), 'monthly_average' => (float) ($a['MonthlyAvg'] ?? 0)];
        });

        return Result::ok($d, 'ParkAverages', Subject::park($parkId));
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/day-type',
        operationId: 'getParkDayType',
        summary: 'Get which kinds of park day fall on a date',
        description: 'Returns whether an in-person and/or an online park day of the park falls on the date, from its recurring days. '
            . 'Anyone may call it.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'date', in: 'query', required: true, description: 'The day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-11-21')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The day type.', content: new OA\JsonContent(ref: '#/components/schemas/ParkDayTypeEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Park/GetParkDayTypeForDate']]
    )]
    public function dayType(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        // Park::GetParkDayTypeForDate(int, string): nested status, Online and InPerson flags.
        $raw = $ctx->domain(\Park::class)->GetParkDayTypeForDate($parkId, (string) $request->input['query']['date']);
        if ((int) ($raw['Status']['Status'] ?? 1) !== 0) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::ok(['online' => !empty($raw['Online']), 'in_person' => !empty($raw['InPerson'])], 'ParkDayType', Subject::park($parkId));
    }

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/attendance',
        operationId: 'listEventOccurrenceAttendance',
        summary: 'List the attendance of an event occurrence',
        description: 'Returns every sign-in recorded for the occurrence, by persona (at most 1000; `meta.count` is the full number): who, '
            . 'class, credits and home park. The sign-in note is not carried on this list. An occurrence of a draft event the caller may '
            . 'not manage, an unknown occurrence and an occurrence that is not the event\'s all answer 404. Any application key may call it.',
        tags: ['Events'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The sign-ins.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceEntryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:read', 'ork-policy' => ['name' => 'key'], 'ork-cost' => 1, 'ork-person-level' => true, 'ork-replaces' => ['Report/AttendanceForEvent']]
    )]
    public function listForOccurrence(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        // The one draft rule and the P2-04 pair check: 404 for a hidden draft, an unknown occurrence or a wrong parent.
        EventVisibility::visibleOccurrence($ctx, $occurrenceId, $eventId);

        // Report::AttendanceForEvent: NESTED status, no ORDER BY; status 4 with no rows is an empty list (the occurrence exists, P2-32).
        // Its keys are read unguarded, so each is passed with an explicit 0. It carries no SQL or note.
        $raw = $ctx->domain(\Report::class)->AttendanceForEvent([
            'EventId' => $eventId, 'EventCalendarDetailId' => $occurrenceId,
            'KingdomId' => 0, 'ParkId' => 0, 'UnitId' => 0, 'MundandeId' => 0, 'MundaneId' => 0, 'ClassId' => 0,
        ]);
        $items = array_map(static fn (array $x): array => [
            'attendance_id' => (int) $x['AttendanceId'],
            'player_id' => AttendanceMapping::id($x['MundaneId'] ?? null),
            'persona' => AttendanceMapping::text($x['Persona'] ?? null),
            'date' => AttendanceMapping::date($x['Date'] ?? null),
            'class_id' => AttendanceMapping::id($x['ClassId'] ?? null),
            'class_name' => AttendanceMapping::text($x['ClassName'] ?? null),
            'flavor' => null,
            'credits' => (float) ($x['Credits'] ?? 0),
            'online' => (int) ($x['Online'] ?? 0) === 1,
            'park_id' => null,
            'park_name' => null,
            'kingdom_id' => AttendanceMapping::id($x['KingdomId'] ?? null),
            'kingdom_name' => null,
            // AttendanceForEvent joins the player's own park and kingdom names (not the credited ones).
            'home_park_id' => AttendanceMapping::id($x['ParkId'] ?? null),
            'home_park_name' => AttendanceMapping::text($x['ParkName'] ?? null),
            'home_kingdom_id' => null,
            'home_kingdom_name' => AttendanceMapping::text($x['KingdomName'] ?? null),
            'event_id' => $eventId,
            'event_name' => null,
            'occurrence_id' => $occurrenceId,
            'note' => null,
            'entered_by_id' => AttendanceMapping::id($x['EnteredById'] ?? null),
            'entered_by' => null,
        ], AttendanceMapping::rowsOrEmpty($raw, 'Attendance'));
        usort($items, static fn (array $a, array $b): int => [(string) $a['persona'], $a['attendance_id']] <=> [(string) $b['persona'], $b['attendance_id']]);

        return Result::collection(
            array_slice($items, 0, self::MAX_ROWS),
            'AttendanceEntry',
            null,
            static fn (array $row): Subject => $row['player_id'] === null ? Subject::none() : Subject::player($row['player_id']),
            ['count' => count($items)]
        );
    }

    #[OA\Get(
        path: '/v2/me/attendance/last-class',
        operationId: 'getMyLastAttendanceClass',
        summary: 'Get the class of my latest sign-in',
        description: 'Returns the class the caller played at their most recent sign-in, so a sign-in form can preselect it. Both fields '
            . 'are null when the caller has never signed in.',
        tags: ['Me'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The last class.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceLastClassEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Attendance/GetPlayerLastClass']]
    )]
    public function myLastClass(Request $request, Context $ctx): Result
    {
        $actor = $ctx->actorId();
        // Attendance::GetPlayerLastClass takes the id of the actor only (the actor is never read from the request); it returns a bare class id, 0 for none.
        $classId = (int) $ctx->domain(\Attendance::class)->GetPlayerLastClass(['MundaneId' => $actor]);
        $name = null;
        if ($classId > 0) {
            // GetClasses reads `Active` unguarded; '' is not numeric, so every class (including retired ones) is returned.
            foreach ((array) ($ctx->domain(\Attendance::class)->GetClasses(['Active' => ''])['Classes'] ?? []) as $c) {
                if ((int) $c['ClassId'] === $classId) {
                    $name = AttendanceMapping::text($c['Name'] ?? null);
                    break;
                }
            }
        }

        return Result::ok(['class_id' => $classId > 0 ? $classId : null, 'class_name' => $name], 'AttendanceLastClass', Subject::player($actor));
    }

    private function requirePark(Context $ctx, int $parkId): void
    {
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
    }
}
