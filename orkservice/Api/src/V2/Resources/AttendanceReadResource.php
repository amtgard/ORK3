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
use Ork\Api\V2\Support\EventVisibility;

/**
 * Attendance reads, part 1 (catalog section 9; task R-10): a park's attendance on a date, its dates, the neighbouring
 * dates, recent attendees and today's field count. Every route answers its own 404 for an unknown park (public and
 * key routes carry no fact reference).
 *
 * `Report::AttendanceForDate` puts its SQL in `Status.Detail` even on success (P2-21, P2-38): nothing from its
 * `Detail` or `Error` ever reaches a response. A failure is a generic 500, never the domain text.
 */
final class AttendanceReadResource
{
    /** AttendanceForDate and AttendanceForEvent have no LIMIT; one date at one park or one occurrence is far below this (P2-33). */
    private const MAX_ROWS = 1000;
    /** GetAttendanceDates has no LIMIT; it returns one row per distinct day (P2-33). */
    private const MAX_DATES = 5000;

    #[OA\Get(
        path: '/v2/parks/{park_id}/attendance',
        operationId: 'listParkAttendance',
        summary: 'List a park\'s attendance on a date',
        description: 'Returns every sign-in credited to the park on the date (park days and events held there), ordered by kingdom, '
            . 'park and persona (at most 1000; `meta.count` is the full number): who, class, credits and where they are from. The '
            . 'sign-in note and who entered it are shown only to an officer over the player\'s home park or kingdom and to admins. '
            . 'The event of a sign-in is left out when the event is a draft the caller may not see. A date with no sign-ins returns an '
            . 'empty list. Any application key may call it.',
        tags: ['Parks'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'date', in: 'query', required: true, description: 'The day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-11-21')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The sign-ins.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceEntryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:read', 'ork-policy' => ['name' => 'key'], 'ork-cost' => 1, 'ork-person-level' => true, 'ork-replaces' => ['Report/AttendanceForDate']]
    )]
    public function listForDate(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $date = (string) $request->input['query']['date'];
        $this->requirePark($ctx, $parkId);

        // Report::AttendanceForDate: NESTED status. Its keys are read unguarded (and one is misspelt, `MundandeId`), so every
        // one is passed with an explicit 0. A status 4 with no rows is an empty list (the park exists, P2-32). Its Detail is
        // the SQL: it is never read.
        $raw = $ctx->domain(\Report::class)->AttendanceForDate([
            'Date' => $date, 'ParkId' => $parkId, 'KingdomId' => 0, 'UnitId' => 0, 'MundandeId' => 0, 'MundaneId' => 0, 'ClassId' => 0,
        ]);
        $rows = self::rowsOrEmpty($raw, 'Attendance');

        $hidden = [];
        $items = [];
        foreach ($rows as $x) {
            $eventId = (int) ($x['EventId'] ?? 0);
            if ($eventId > 0 && !isset($hidden[$eventId])) {
                $hidden[$eventId] = !EventVisibility::canView($ctx, $eventId);
            }
            $showEvent = $eventId > 0 && !$hidden[$eventId];
            $items[] = [
                'attendance_id' => (int) $x['AttendanceId'],
                'player_id' => self::id($x['MundaneId'] ?? null),
                'persona' => self::text($x['Persona'] ?? null),
                'date' => self::date($x['Date'] ?? null),
                'class_id' => self::id($x['ClassId'] ?? null),
                'class_name' => self::text($x['ClassName'] ?? null),
                'flavor' => self::text($x['Flavor'] ?? null),
                'credits' => (float) ($x['Credits'] ?? 0),
                'online' => (int) ($x['Online'] ?? 0) === 1,
                'park_id' => self::id($x['ParkId'] ?? null),
                'park_name' => self::text($x['ParkName'] ?? null),
                'kingdom_id' => self::id($x['KingdomId'] ?? null),
                'kingdom_name' => self::text($x['KingdomName'] ?? null),
                'home_park_id' => self::id($x['FromParkId'] ?? null),
                'home_park_name' => self::text($x['FromParkName'] ?? null),
                'home_kingdom_id' => self::id($x['FromKingdomId'] ?? null),
                'home_kingdom_name' => self::text($x['FromKingdomName'] ?? null),
                'event_id' => $showEvent ? $eventId : null,
                'event_name' => $showEvent ? self::text($x['EventName'] ?? null) : null,
                'occurrence_id' => $showEvent ? self::id($x['EventCalendarDetailId'] ?? null) : null,
                'note' => self::text($x['Note'] ?? null),
                'entered_by_id' => self::id($x['EnteredById'] ?? null),
                'entered_by' => self::text($x['EnteredBy'] ?? null),
            ];
        }

        return Result::collection(
            array_slice($items, 0, self::MAX_ROWS),
            'AttendanceEntry',
            null,
            static fn (array $row): Subject => $row['player_id'] === null ? Subject::none() : Subject::player($row['player_id']),
            ['count' => count($items)]
        );
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/attendance/dates',
        operationId: 'getParkAttendanceDates',
        summary: 'List the dates a park has attendance',
        description: 'Returns the distinct days on which at least one sign-in is credited to the park, newest first (at most 5000). '
            . 'The website\'s public attendance report shows the same list. Anyone may call it.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The dates.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceDatesEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Report/GetAttendanceDates']]
    )]
    public function dates(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        // Report::GetAttendanceDates: FLAT status, `Dates` newest first; ungated by design (public report).
        $raw = $ctx->domain(\Report::class)->GetAttendanceDates(['Type' => 'Park', 'Id' => $parkId]);
        if ((int) ($raw['Status']['Status'] ?? 1) !== 0) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
        $dates = [];
        foreach ((array) ($raw['Dates'] ?? []) as $d) {
            $d = self::date($d);
            if ($d !== null) {
                $dates[] = $d;
            }
        }

        return Result::ok(['dates' => array_slice($dates, 0, self::MAX_DATES)], 'AttendanceDates', Subject::park($parkId));
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/attendance/adjacent-dates',
        operationId: 'getParkAttendanceAdjacentDates',
        summary: 'Get the attendance dates either side of a date',
        description: 'Returns the latest day before the date and the earliest day after it on which the park has sign-ins, for '
            . '"previous" and "next" navigation. Either is null when there is none. Anyone may call it.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'date', in: 'query', required: true, description: 'The day to look around.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-11-21')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The neighbouring dates.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceAdjacentDatesEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-replaces' => ['Attendance/GetAdjacentParkDates']]
    )]
    public function adjacentDates(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        // Attendance::GetAdjacentParkDates: FLAT status, the pair in `Detail` (['prev' => ?date, 'next' => ?date]).
        $raw = $ctx->domain(\Attendance::class)->GetAdjacentParkDates(['ParkId' => $parkId, 'Date' => (string) $request->input['query']['date']]);
        if ((int) ($raw['Status'] ?? 1) !== 0 || !is_array($raw['Detail'] ?? null)) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::ok([
            'previous' => self::date($raw['Detail']['prev'] ?? null),
            'next' => self::date($raw['Detail']['next'] ?? null),
        ], 'AttendanceAdjacentDates', Subject::park($parkId));
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/attendance/recent-attendees',
        operationId: 'listParkRecentAttendees',
        summary: 'List who has attended a park lately',
        description: 'Returns the players who signed in at the park in the last 90 days, by persona (at most 1000; `meta.count` is the '
            . 'full number), each with the class and date of their latest sign-in there. Legends are left out. Any application key may call it.',
        tags: ['Parks'],
        security: [['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The recent attendees.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceRecentAttendeeListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'attendance:read', 'ork-policy' => ['name' => 'key'], 'ork-cost' => 1, 'ork-person-level' => true, 'ork-replaces' => ['Report/RecentParkAttendees']]
    )]
    public function recentAttendees(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        // Report::RecentParkAttendees: FLAT-ish (`Status` is a nested Success()), the list in `Attendees`; an unknown park would be status 4.
        $raw = $ctx->domain(\Report::class)->RecentParkAttendees(['ParkId' => $parkId]);
        if ((int) ($raw['Status']['Status'] ?? 1) !== 0) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
        $items = array_map(static fn (array $a): array => [
            'player_id' => (int) $a['MundaneId'],
            'persona' => self::text($a['Persona'] ?? null),
            'last_class_id' => self::id($a['ClassId'] ?? null),
            'last_class_name' => self::text($a['ClassName'] ?? null),
            'last_sign_in' => self::date($a['LastSignIn'] ?? null),
        ], (array) ($raw['Attendees'] ?? []));

        return Result::collection(
            array_slice($items, 0, self::MAX_ROWS),
            'AttendanceRecentAttendee',
            null,
            static fn (array $row): Subject => Subject::player($row['player_id']),
            ['count' => count($items)]
        );
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/attendance/field-count',
        operationId: 'getParkFieldCount',
        summary: 'Count who is at a park today',
        description: 'Returns how many distinct players have an in-person sign-in at the park today. The park page shows it on a park '
            . 'day. Anyone may call it; the answer is cached for a minute.',
        tags: ['Parks'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/ParkId')],
        responses: [
            new OA\Response(response: 200, description: 'The count.', content: new OA\JsonContent(ref: '#/components/schemas/ParkFieldCountEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 60, 'ork-replaces' => ['Report/GetParkFieldCountToday']]
    )]
    public function fieldCount(Request $request, Context $ctx): Result
    {
        $parkId = $request->params['park_id'];
        $this->requirePark($ctx, $parkId);

        $raw = $ctx->domain(\Report::class)->GetParkFieldCountToday(['ParkId' => $parkId]);
        if ((int) ($raw['Status']['Status'] ?? 1) !== 0) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::ok(['count' => (int) ($raw['Count'] ?? 0)], 'ParkFieldCount', Subject::park($parkId));
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    /** A public or key route with a path id answers its own 404. */
    private function requirePark(Context $ctx, int $parkId): void
    {
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
    }

    /**
     * The list of a NESTED-status attendance report: status 0 gives it, status 4 with no rows is an empty list (the
     * parent was confirmed to exist, P2-32), anything else is a generic failure. Domain `Detail` and `Error` are never read.
     *
     * @return list<array<string,mixed>>
     */
    private static function rowsOrEmpty(mixed $raw, string $key): array
    {
        $status = is_array($raw) ? (int) ($raw['Status']['Status'] ?? 1) : 1;
        if ($status === 0) {
            return array_values((array) ($raw[$key] ?? []));
        }
        if ($status === 4 && empty($raw[$key])) {
            return [];
        }
        throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
    }

    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    /** `Y-m-d` (or the date part of a datetime); a zero or missing date is null (P2-31). */
    private static function date(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) !== 1 || $m[1] < '1000-01-01') {
            return null;
        }

        return $m[1];
    }
}
