<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\ReportSupport as RS;
use Ork\Api\V2\Support\Values;

/**
 * Admin reports (catalog section 19, R-21.3): inactive kingdoms, inactive parks, park activity and new players by
 * kingdom. All four are policy `admin` on scope `admin:read`, cost 5, run through `ReportSupport` (the report
 * semaphore and the server cache, 10 minutes), and name no player: the policy runs first, the cache holds counts.
 */
final class AdminReportsResource
{
    private const TTL = 600;
    private const SECURITY = [['orkKey' => [], 'bearer' => []]];
    private const TRUNCATED = ['truncated' => ['type' => 'boolean', 'description' => 'True when the report held more than 2000 rows and was cut.', 'example' => false]];

    #[OA\Get(
        path: '/v2/admin/reports/inactive-kingdoms',
        operationId: 'listAdminReportInactiveKingdoms',
        summary: 'List inactive kingdoms',
        description: 'Returns every kingdom and principality whose status is not Active, by name, with the type, the parent of a principality and the date of the last sign-in at any of its parks. '
            . 'Not paginated: at most 2000 rows, and `meta.truncated` says when more existed. Shared and kept on the server for 10 minutes. '
            . 'For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        responses: [
            new OA\Response(response: 200, description: 'The inactive kingdoms.', content: new OA\JsonContent(ref: '#/components/schemas/AdminInactiveKingdomListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5, 'ork-replaces' => ['Report/GetInactiveKingdoms'], 'ork-list-meta' => self::TRUNCATED]
    )]
    public function inactiveKingdoms(Request $request, Context $ctx): Result
    {
        $res = RS::run($ctx, [], self::TTL, fn (): array => array_map(static fn (array $r): array => [
            'kingdom_id' => (int) $r['KingdomId'],
            'name' => (string) $r['KingdomName'],
            'status' => (string) $r['Active'],
            'type' => strtolower((string) $r['Type']),
            'parent_kingdom_id' => Values::id($r['ParentKingdomId']),
            'parent_kingdom_name' => Values::text($r['ParentKingdomName']),
            'modified' => Values::dateTime($r['Modified']),
            'last_attendance' => Values::date($r['LastAttendance']),
        ], RS::legacyRows($ctx->domain(\Report::class)->GetInactiveKingdoms([]), 'Kingdoms')));

        return self::list($res, 'AdminInactiveKingdom');
    }

    #[OA\Get(
        path: '/v2/admin/reports/inactive-parks',
        operationId: 'listAdminReportInactiveParks',
        summary: 'List inactive parks',
        description: 'Returns every park whose status is not Active, by kingdom and name, with its title and the date of its last sign-in. '
            . '`kingdom_id` narrows it to that kingdom and its counted principalities. Not paginated: at most 2000 rows, and `meta.truncated` says when more existed. '
            . 'Shared and kept on the server for 10 minutes. For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only parks of this kingdom (and its counted principalities).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The inactive parks.', content: new OA\JsonContent(ref: '#/components/schemas/AdminInactiveParkListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5, 'ork-replaces' => ['Report/GetInactiveParks'], 'ork-list-meta' => self::TRUNCATED]
    )]
    public function inactiveParks(Request $request, Context $ctx): Result
    {
        $k = RS::queryId($request->input['query'], 'kingdom_id');
        if ($k > 0) {
            Exists::kingdom($ctx, $k);
        }
        $res = RS::run($ctx, ['kingdom_id' => $k], self::TTL, fn (): array => array_map(static fn (array $r): array => [
            'park_id' => (int) $r['ParkId'],
            'name' => (string) $r['ParkName'],
            'status' => (string) $r['Active'],
            'park_type' => Values::text($r['ParkType']),
            'kingdom_id' => (int) $r['KingdomId'],
            'kingdom_name' => (string) $r['KingdomName'],
            'modified' => Values::dateTime($r['Modified']),
            'last_attendance' => Values::date($r['LastAttendance']),
        ], RS::legacyRows($ctx->domain(\Report::class)->GetInactiveParks(['KingdomId' => $k]), 'Parks')));

        return self::list($res, 'AdminInactivePark');
    }

    #[OA\Get(
        path: '/v2/admin/reports/park-activity',
        operationId: 'listAdminReportParkActivity',
        summary: 'List park activity',
        description: 'Returns every active park (or retired ones too with `include_retired`), by kingdom and name, with its last sign-in and its sign-in totals '
            . '(days with a sign-in, sign-ins, distinct players) over the last `months` whole months. `kingdom_id` narrows it to that kingdom and its counted principalities. '
            . 'Not paginated: at most 2000 rows, and `meta.truncated` says when more existed. `meta.report_date` and `meta.window_start` give the window. Shared and kept on the server for 10 minutes. '
            . 'For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Only parks of this kingdom (and its counted principalities).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'months', in: 'query', required: false, description: 'Length of the trailing window, in months.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 120, default: 24, example: 24)),
            new OA\Parameter(name: 'include_retired', in: 'query', required: false, description: 'Also list parks whose status is not Active.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The parks and their activity.', content: new OA\JsonContent(ref: '#/components/schemas/AdminParkActivityListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'admin:read',
            'ork-policy' => ['name' => 'admin'],
            'ork-cost' => 5,
            'ork-replaces' => ['Report/GetParkActivity'],
            'ork-list-meta' => self::TRUNCATED + [
                'report_date' => ['type' => 'string', 'format' => 'date', 'description' => 'The day the window ends on (server date).', 'example' => '2026-11-30'],
                'window_start' => ['type' => 'string', 'format' => 'date', 'description' => 'The day the window starts after.', 'example' => '2024-11-30'],
            ],
        ]
    )]
    public function parkActivity(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $k = RS::queryId($q, 'kingdom_id');
        $months = (int) ($q['months'] ?? 24);
        $retired = (bool) ($q['include_retired'] ?? false);
        if ($k > 0) {
            Exists::kingdom($ctx, $k);
        }
        $d = RS::runObject($ctx, ['kingdom_id' => $k, 'months' => $months, 'retired' => $retired, 'day' => date('Y-m-d')], self::TTL, function () use ($ctx, $k, $months, $retired): array {
            $r = (array) $ctx->domain(\Report::class)->GetParkActivity(['KingdomId' => $k, 'Months' => $months, 'IncludeRetired' => $retired]);
            $rows = array_map(static fn (array $p): array => [
                'park_id' => (int) $p['ParkId'],
                'name' => (string) $p['ParkName'],
                'status' => (string) $p['Active'],
                'park_type' => Values::text($p['ParkType']),
                'kingdom_id' => (int) $p['KingdomId'],
                'kingdom_name' => (string) $p['KingdomName'],
                'last_attendance' => Values::date($p['LastAttendance']),
                'days_inactive' => isset($p['DaysInactive']) ? (int) $p['DaysInactive'] : null,
                'signin_days' => (int) $p['SigninDays'],
                'attendances' => (int) $p['Attendances'],
                'distinct_players' => (int) $p['DistinctPlayers'],
            ], array_values((array) ($r['Parks'] ?? [])));
            $out = [
                'rows' => count($rows) > RS::MAX_ROWS ? array_slice($rows, 0, RS::MAX_ROWS) : $rows,
                'truncated' => count($rows) > RS::MAX_ROWS,
                'report_date' => Values::date($r['ReportDate'] ?? null),
                'window_start' => Values::date($r['WindowStart'] ?? null),
            ];
            if ($rows === []) {
                RS::uncached($out); // no parks and a failed query look the same: answered, never cached
            }

            return $out;
        });

        return Result::collection($d['rows'], 'AdminParkActivity', null, static fn (): Subject => Subject::none(), [
            'count' => count($d['rows']),
            'truncated' => $d['truncated'],
            'report_date' => $d['report_date'],
            'window_start' => $d['window_start'],
        ]);
    }

    #[OA\Get(
        path: '/v2/admin/reports/new-player-attendance-by-kingdom',
        operationId: 'listAdminReportNewPlayerAttendanceByKingdom',
        summary: 'List new-player figures by kingdom',
        description: 'Returns, for each active kingdom, how many players signed in for the first time ever at one of its parks between `from` and `to`, '
            . 'how many of them signed in at least twice in that window, their visits and the averages. `attendance_type` narrows which sign-ins count (all, in person or online). '
            . 'Both dates are required and the window is at most 366 days. Counts only; no player is named. Shared and kept on the server for 10 minutes. '
            . 'For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-01-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Which sign-ins count: all, in_person or online.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The figures of each active kingdom.', content: new OA\JsonContent(ref: '#/components/schemas/AdminNewPlayerKingdomListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5, 'ork-replaces' => ['Report/GetNewPlayerAttendanceByKingdom'], 'ork-list-meta' => self::TRUNCATED]
    )]
    public function newPlayerAttendanceByKingdom(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        // The domain method concatenates both dates into its SQL (its escape call is a no-op there), so they
        // must be real calendar dates: RS::range accepts only ^\d{4}-\d{2}-\d{2}$ that survives a gmdate round trip.
        [$from, $to] = RS::range($q, true);
        $type = RS::type($q);
        $res = RS::run($ctx, ['from' => $from, 'to' => $to, 'type' => $type], self::TTL, fn (): array => array_map(static fn (array $r): array => [
            'kingdom_id' => (int) $r['KingdomId'],
            'kingdom_name' => (string) $r['KingdomName'],
            'new_players' => (int) $r['NewPlayers'],
            'returning_players' => (int) $r['ReturningPlayers'],
            'return_pct' => (float) $r['ReturnPct'],
            'new_player_visits' => (int) $r['NewPlayerVisits'],
            'avg_visits_per_new_player' => (float) $r['AvgVisitsPerNewPlayer'],
        ], RS::legacyRows($ctx->domain(\Report::class)->GetNewPlayerAttendanceByKingdom(['StartDate' => $from, 'EndDate' => $to, 'AttendanceType' => $type]), 'Summary')));

        return self::list($res, 'AdminNewPlayerKingdom');
    }

    /** @param array{rows:array<int,array<string,mixed>>,truncated:bool} $res */
    private static function list(array $res, string $schema): Result
    {
        return Result::collection($res['rows'], $schema, null, static fn (): Subject => Subject::none(), ['count' => count($res['rows']), 'truncated' => $res['truncated']]);
    }
}
