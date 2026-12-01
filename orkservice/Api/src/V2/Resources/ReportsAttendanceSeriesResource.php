<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\ReportsAttendanceSupport as Rep;
use Ork\Api\V2\Support\ReportSupport as RS;

/**
 * Attendance reports, part 2 (catalog section 13, R-12.2): counts over a date window and the event attendance list.
 * None names a player. `from` and `to` are required (at most 366 days). Every route is charged 5, runs on a report
 * slot and is cached on the server (P2-35). Only typed values reach the domain (P2-21).
 */
final class ReportsAttendanceSeriesResource
{
    private const TTL = 600;
    /** Most rows attendance-summary returns; a wider answer is a 422 asking for a narrower scope or window. */
    private const SUMMARY_ROWS = 5000;

    #[OA\Get(
        path: '/v2/reports/distinct-player-stats',
        operationId: 'getReportsDistinctPlayerStats',
        summary: 'Distinct players over a date window',
        description: 'Returns the number of distinct players with a sign-in between `from` and `to` (at most 366 days), split into in-person and online, and the average per week. '
            . 'Give at most one of `kingdom_id` (with its principalities), `park_id` or `event_id`; with none, the count is site-wide. The answer names no player and is kept on the server for 10 minutes. '
            . 'Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-06-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day of the window, YYYY-MM-DD. At most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Limit to a kingdom and its principalities.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Limit to a park.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'event_id', in: 'query', required: false, description: 'Limit to a published event.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 41)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The counts.', content: new OA\JsonContent(ref: '#/components/schemas/ReportDistinctPlayerStatsEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/GetDistinctPlayerStats']]
    )]
    public function getDistinctPlayerStats(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$from, $to] = RS::range($q, true);
        $scope = $this->scope($ctx, $q, true);
        $data = RS::runObject($ctx, ['from' => $from, 'to' => $to] + $scope, self::TTL, function () use ($ctx, $from, $to, $scope): array {
            $p = RS::payload($ctx->domain(\Report::class)->GetDistinctPlayerStats([
                'EventId' => $scope['event_id'], 'KingdomId' => $scope['kingdom_id'], 'ParkId' => $scope['park_id'], 'PrincipalityId' => 0,
                'ReportFromDate' => $to, 'Periods' => RS::days($from, $to), 'PerWeeks' => 0, 'PerMonths' => 0,
            ]));
            return [
                'total_players' => (int) $p['TotalDistinctPlayers'],
                'total_players_in_person' => (int) $p['TotalDistinctPlayersInPerson'],
                'total_players_online' => (int) $p['TotalDistinctPlayersOnline'],
                'average_per_week' => (float) $p['AvgDistinctPerWeek'],
                'average_per_week_in_person' => (float) $p['AvgDistinctPerWeekInPerson'],
                'average_per_week_online' => (float) $p['AvgDistinctPerWeekOnline'],
            ];
        });

        return Result::ok($data, 'ReportDistinctPlayerStats', Subject::none());
    }

    #[OA\Get(
        path: '/v2/reports/monthly-chart',
        operationId: 'listReportsMonthlyChart',
        summary: 'Distinct players per month',
        description: 'Returns, for each calendar month with a sign-in between `from` and `to` (at most 366 days), the distinct players, split into in-person and online, oldest month first. '
            . 'Give at most one of `kingdom_id` (with its principalities) or `park_id`; with neither, the counts are site-wide. The answer names no player and is kept on the server for 10 minutes. '
            . 'Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-01-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day of the window, YYYY-MM-DD. At most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Limit to a kingdom and its principalities.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Limit to a park.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The months.', content: new OA\JsonContent(ref: '#/components/schemas/ReportMonthlyChartPointListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/GetMonthlyChartData']]
    )]
    public function listMonthlyChart(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$from, $to] = RS::range($q, true);
        $scope = $this->scope($ctx, $q, false);
        $rows = RS::runObject($ctx, ['from' => $from, 'to' => $to] + $scope, self::TTL, function () use ($ctx, $from, $to, $scope): array {
            $r = $ctx->domain(\Report::class)->GetMonthlyChartData([
                'KingdomId' => $scope['kingdom_id'], 'ParkId' => $scope['park_id'], 'PrincipalityId' => 0,
                'ReportFromDate' => $to, 'Periods' => RS::days($from, $to), 'PerWeeks' => 0, 'PerMonths' => 0,
            ]);
            $out = [];
            foreach ((array) $r as $m) {
                $out[] = [
                    'year' => (int) $m['Year'], 'month' => (int) $m['Month'], 'total' => (int) $m['Total'],
                    'in_person' => (int) $m['InPerson'], 'online' => (int) $m['Online'], 'online_only' => (int) $m['OnlineOnly'],
                ];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportMonthlyChartPoint', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/reports/attendance-summary',
        operationId: 'listReportsAttendanceSummary',
        summary: 'Attendance by day or week',
        description: 'Returns sign-in counts between `from` and `to` (at most 366 days), newest first, grouped by day (`by=date`, the default: one row per day, or per event occurrence on a day) or by week. '
            . 'Give exactly one of `kingdom_id` (with its principalities), `park_id` or `event_id`. At most 5000 rows are answered; a wider answer is a 422 asking for a narrower window or scope. '
            . 'Draft events are left out. The answer names no player and is kept on the server for 10 minutes. Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-09-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day of the window, YYYY-MM-DD. At most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'A kingdom and its principalities.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'A park.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'event_id', in: 'query', required: false, description: 'A published event.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 41)),
            new OA\Parameter(name: 'by', in: 'query', required: false, description: 'Group by day (default) or by week.', schema: new OA\Schema(type: 'string', enum: ['date', 'week'], default: 'date', example: 'date')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The rows.', content: new OA\JsonContent(ref: '#/components/schemas/ReportAttendanceSummaryRowListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/AttendanceSummary']]
    )]
    public function listAttendanceSummary(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$from, $to] = RS::range($q, true);
        $scope = $this->scope($ctx, $q, true);
        RS::exactlyOne(['kingdom_id' => $scope['kingdom_id'], 'park_id' => $scope['park_id'], 'event_id' => $scope['event_id']]);
        $by = ((string) ($q['by'] ?? 'date')) === 'week' ? 'week' : 'date';
        $rows = RS::runObject($ctx, ['from' => $from, 'to' => $to, 'by' => $by] + $scope, self::TTL, function () use ($ctx, $from, $to, $scope, $by): array {
            // AttendanceSummary answers a non-success status (carrying the SQL and the request) when there are no rows:
            // that reads as an empty list, and its text is never shown.
            $r = (array) $ctx->domain(\Report::class)->AttendanceSummary([
                'EventId' => $scope['event_id'], 'KingdomId' => $scope['kingdom_id'], 'ParkId' => $scope['park_id'], 'PrincipalityId' => 0,
                'NativePopulace' => 0, 'Waivered' => 0, 'ReportFromDate' => $to, 'Periods' => RS::days($from, $to),
                'PerWeeks' => 0, 'PerMonths' => 0, 'ByPeriod' => $by,
            ]);
            $dates = (array) ($r['Dates'] ?? []);
            if (count($dates) > self::SUMMARY_ROWS) {
                throw RS::invalid('from', 'That window and scope give more than ' . self::SUMMARY_ROWS . ' rows; narrow `from`/`to` or the scope.', 'too_many_rows');
            }
            $drafts = $by === 'date'
                ? array_flip($ctx->domain(\ApiDataReportsAttendance::class)->draft_event_ids(array_map(static fn (array $d): int => (int) $d['EventId'], $dates)))
                : [];
            $out = [];
            foreach ($dates as $d) {
                $eventId = (int) $d['EventId'];
                if (isset($drafts[$eventId])) {
                    continue; // P2-28: a draft event is never listed
                }
                $withEvent = $by === 'date' && $eventId > 0;
                $out[] = [
                    'date' => RS::date($d['Date']),
                    'year' => (int) $d['Year'],
                    'week' => (int) $d['Week'],
                    'attendees' => (int) $d['Attendees'],
                    'distinct_players' => (int) $d['DistinctPlayers'],
                    'distinct_in_person' => (int) $d['DistinctPlayersInPerson'],
                    'distinct_online' => (int) $d['DistinctPlayersOnline'],
                    'distinct_online_only' => (int) $d['DistinctPlayersOnlineOnly'],
                    'event_id' => $withEvent ? $eventId : null,
                    'occurrence_id' => $withEvent && (int) $d['EventCalendarDetailId'] > 0 ? (int) $d['EventCalendarDetailId'] : null,
                    'event_name' => $withEvent && trim((string) $d['EventName']) !== '' ? (string) $d['EventName'] : null,
                ];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportAttendanceSummaryRow', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/reports/event-attendance',
        operationId: 'listReportsEventAttendance',
        summary: 'Attendance and RSVPs of a kingdom\'s or park\'s events',
        description: 'Returns every occurrence of the published events of a kingdom or a park, newest first, with the sign-ins and RSVPs counted for it (at most 1000 occurrences). '
            . 'Give exactly one of `kingdom_id` or `park_id`. Draft events are never listed. The answer names no player and is kept on the server for 10 minutes. Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'List the events of this kingdom.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'List the events of this park.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The event occurrences.', content: new OA\JsonContent(ref: '#/components/schemas/ReportEventAttendanceRowListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/EventAttendanceReport']]
    )]
    public function listEventAttendance(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $kingdomId = RS::queryId($q, 'kingdom_id');
        $parkId = RS::queryId($q, 'park_id');
        RS::exactlyOne(['kingdom_id' => $kingdomId, 'park_id' => $parkId]);
        $kingdomId > 0 ? Rep::requireKingdom($ctx, $kingdomId) : Rep::requirePark($ctx, $parkId);
        // Not Report::EventAttendanceReport: it lists draft events. The bound replacement applies the P2-28 predicate.
        $rows = RS::runObject($ctx, ['kingdom_id' => $kingdomId, 'park_id' => $parkId], self::TTL, function () use ($ctx, $kingdomId, $parkId): array {
            $out = [];
            foreach ($ctx->domain(\ApiDataReportsAttendance::class)->event_attendance($kingdomId, $parkId) as $r) {
                $park = (int) $r['park_id'];
                $out[] = [
                    'event_id' => (int) $r['event_id'],
                    'event_name' => (string) $r['event_name'],
                    'has_heraldry' => (int) $r['has_heraldry'] === 1,
                    'park_id' => $park > 0 ? $park : null,
                    'park_name' => $park > 0 ? self::text($r['park_name']) : null,
                    'park_abbreviation' => $park > 0 ? self::text($r['park_abbr']) : null,
                    'occurrence_id' => (int) $r['event_calendardetail_id'],
                    'start' => RS::dateTime($r['event_start']),
                    'end' => RS::dateTime($r['event_end']),
                    'price' => $r['price'] === null || $r['price'] === '' ? null : (float) $r['price'],
                    'city' => self::text($r['city']),
                    'province' => self::text($r['province']),
                    'attendance_count' => (int) $r['attendance_count'],
                    'rsvp_count' => (int) $r['rsvp_count'],
                ];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportEventAttendanceRow', null, null, ['count' => count($rows)]);
    }

    /**
     * The scope ids of a request, checked to exist (and an event to be published).
     *
     * @return array{kingdom_id:int,park_id:int,event_id:int}
     */
    private function scope(Context $ctx, array $q, bool $withEvent): array
    {
        $ids = ['kingdom_id' => RS::queryId($q, 'kingdom_id'), 'park_id' => RS::queryId($q, 'park_id')];
        if ($withEvent) {
            $ids['event_id'] = RS::queryId($q, 'event_id');
        }
        RS::atMostOne($ids);
        $ids += ['event_id' => 0];
        if ($ids['kingdom_id'] > 0) {
            Rep::requireKingdom($ctx, $ids['kingdom_id']);
        }
        if ($ids['park_id'] > 0) {
            Rep::requirePark($ctx, $ids['park_id']);
        }
        if ($ids['event_id'] > 0) {
            Rep::requireEvent($ctx, $ids['event_id']);
        }
        return $ids;
    }

    private static function text(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }
}
