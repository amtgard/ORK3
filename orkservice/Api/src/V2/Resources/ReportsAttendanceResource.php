<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;
use Ork\Api\V2\Support\ReportsAttendanceSupport as Rep;
use Ork\Api\V2\Support\ReportSupport as RS;

/**
 * Attendance reports, part 1 (catalog section 13, R-12.1): kingdom and park aggregates. None names a player. Every
 * route is charged 5, runs on a report slot and is cached on the server (P2-35). Only typed values reach the domain
 * (P2-21). Parts 2 and 3 are ReportsAttendanceSeriesResource and ReportsAttendancePlayersResource.
 */
final class ReportsAttendanceResource
{
    private const TTL = 600;

    #[OA\Get(
        path: '/v2/reports/active-kingdoms',
        operationId: 'listReportsActiveKingdoms',
        summary: 'Active kingdoms with attendance figures',
        description: 'Returns every active kingdom and principality with its park count and attendance over rolling windows: player-weeks in the last 26 weeks, '
            . 'player-months and the average distinct players per month in the last 12 months, and the parks with attendance in the last 4 weeks. '
            . '`attendance_type` narrows the figures to in-person or online sign-ins. The answer names no player and is kept on the server for 10 minutes. Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Count all sign-ins (default), in-person only or online only.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The kingdoms.', content: new OA\JsonContent(ref: '#/components/schemas/ReportActiveKingdomListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/GetActiveKingdomsSummary']]
    )]
    public function listActiveKingdoms(Request $request, Context $ctx): Result
    {
        $type = RS::type($request->input['query']);
        $rows = RS::runObject($ctx, ['type' => $type], self::TTL, function () use ($ctx, $type): array {
            $p = RS::payload($ctx->domain(\Report::class)->GetActiveKingdomsSummary([
                'AttendanceType' => $type, 'KingdomAverageWeeks' => 26, 'ParkAttendanceWithin' => 4, 'ReportFromDate' => '',
            ]));
            $out = [];
            foreach ((array) ($p['ActiveKingdomsSummaryList'] ?? []) as $k) {
                $parent = (int) ($k['ParentKingdomId'] ?? 0);
                $out[] = [
                    'kingdom_id' => (int) $k['KingdomId'],
                    'name' => (string) $k['KingdomName'],
                    'parent_kingdom_id' => $parent > 0 ? $parent : null,
                    'is_principality' => $parent > 0,
                    'park_count' => $k['ParkCount'] === null ? null : (int) $k['ParkCount'],
                    'attendance' => (int) $k['Attendance'],
                    'monthly' => (int) $k['Monthly'],
                    'monthly_average' => (float) $k['MonthlyAvg'],
                    'participation' => (int) $k['Participation'],
                ];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportActiveKingdom', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/reports/top-parks',
        operationId: 'listReportsTopParks',
        summary: 'Top parks by attendance',
        description: 'Returns the active parks of active kingdoms ranked by player-weeks of attendance in a window (a player counts once per week), highest first. '
            . '`from` and `to` give the window (at most 366 days; the default is the last 365 days), `limit` the number of parks (default 25). '
            . 'The answer names no player and is kept on the server for 10 minutes. Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-01-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last day of the window, YYYY-MM-DD. Defaults to today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most parks to return, 1 to 100.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 25, example: 25)),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Count all sign-ins (default), in-person only or online only.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The ranked parks.', content: new OA\JsonContent(ref: '#/components/schemas/ReportTopParkListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/GetTopParksByAttendance']]
    )]
    public function listTopParks(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$from, $to] = RS::range($q, false);
        $limit = max(1, min(100, (int) ($q['limit'] ?? 25)));
        $type = RS::type($q);
        $rows = RS::runObject($ctx, ['from' => $from, 'to' => $to, 'limit' => $limit, 'type' => $type], self::TTL, function () use ($ctx, $from, $to, $limit, $type): array {
            $p = RS::payload($ctx->domain(\Report::class)->GetTopParksByAttendance([
                'StartDate' => $from, 'EndDate' => $to, 'Limit' => $limit, 'AttendanceType' => $type, 'NativePopulace' => 0, 'Waivered' => 0,
            ]));
            $out = [];
            foreach ((array) ($p['TopParksSummary'] ?? []) as $r) {
                $out[] = [
                    'park_id' => (int) $r['ParkId'],
                    'name' => (string) $r['ParkName'],
                    'kingdom_id' => (int) $r['KingdomId'],
                    'kingdom_name' => (string) $r['KingdomName'],
                    'park_title' => self::text($r['Title'] ?? null),
                    'attendance' => (int) $r['AttendanceCount'],
                    'has_heraldry' => (int) $r['HasHeraldry'] === 1,
                ];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportTopPark', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/reports/kingdoms/{kingdom_id}/park-averages',
        operationId: 'listReportsKingdomParkAverages',
        summary: 'Weekly attendance of a kingdom\'s parks',
        description: 'Returns each active park of the kingdom with its player-weeks of attendance over the last `weeks` weeks (default 26), by park name. '
            . 'The list shows the kingdom\'s own parks only; principalities have their own. The answer names no player and is kept on the server for 10 minutes. Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'weeks', in: 'query', required: false, description: 'Length of the window in weeks, 1 to 104.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 104, default: 26, example: 26)),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Count all sign-ins (default), in-person only or online only.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The parks.', content: new OA\JsonContent(ref: '#/components/schemas/ReportParkAverageListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/GetKingdomParkAverages']]
    )]
    public function listKingdomParkAverages(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        Rep::requireKingdom($ctx, $kingdomId);
        $q = $request->input['query'];
        $weeks = max(1, min(104, (int) ($q['weeks'] ?? 26)));
        $type = RS::type($q);
        $rows = RS::runObject($ctx, ['kingdom_id' => $kingdomId, 'weeks' => $weeks, 'type' => $type], self::TTL, function () use ($ctx, $kingdomId, $weeks, $type): array {
            $p = RS::payload($ctx->domain(\Report::class)->GetKingdomParkAverages([
                'KingdomId' => $kingdomId, 'AverageWeeks' => $weeks, 'AverageMonths' => '', 'ReportFromDate' => '',
                'AttendanceType' => $type, 'NativePopulace' => 0, 'Waivered' => 0,
            ]));
            $out = [];
            foreach ((array) ($p['KingdomParkAveragesSummary'] ?? []) as $r) {
                $out[] = [
                    'park_id' => (int) $r['ParkId'],
                    'name' => (string) $r['ParkName'],
                    'park_title' => self::text($r['Title'] ?? null),
                    'attendance' => (int) $r['AttendanceCount'],
                    'has_heraldry' => (int) $r['HasHeraldry'] === 1,
                ];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportParkAverage', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/reports/kingdoms/{kingdom_id}/park-monthly-averages',
        operationId: 'listReportsKingdomParkMonthlyAverages',
        summary: 'Monthly attendance averages of a kingdom\'s parks',
        description: 'Returns, for each park of the kingdom with attendance in the last year, the average number of distinct players per month, '
            . 'counted over the months the park had attendance. The answer names no player and is kept on the server for 10 minutes. Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Count all sign-ins (default), in-person only or online only.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The averages.', content: new OA\JsonContent(ref: '#/components/schemas/ReportParkMonthlyAverageListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-replaces' => ['Report/GetKingdomParkMonthlyAverages']]
    )]
    public function listKingdomParkMonthlyAverages(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        Rep::requireKingdom($ctx, $kingdomId);
        $type = RS::type($request->input['query']);
        $rows = RS::runObject($ctx, ['kingdom_id' => $kingdomId, 'type' => $type], self::TTL, function () use ($ctx, $kingdomId, $type): array {
            $p = RS::payload($ctx->domain(\Report::class)->GetKingdomParkMonthlyAverages(['KingdomId' => $kingdomId, 'AttendanceType' => $type]));
            $out = [];
            foreach ((array) ($p['KingdomParkMonthlySummary'] ?? []) as $r) {
                $out[] = ['park_id' => (int) $r['ParkId'], 'monthly_average' => (float) $r['MonthlyAvg']];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportParkMonthlyAverage', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/reports/kingdoms/{kingdom_id}/extended-park-averages',
        operationId: 'getReportsKingdomExtendedParkAverages',
        summary: 'Extended park averages of a kingdom',
        description: 'Returns, for every park of the kingdom (and its principalities) with figures, weekly attendance over 6 months, the monthly average and the distinct '
            . 'players and home-park members over 12 months, plus the kingdom-wide totals. An ORK admin (with the admin:read scope) also gets the figures for the period before. '
            . 'The answer names no player and is kept on the server for 20 minutes. The signed-in admin form is never shared with other callers. Anyone may call it, with or without a key.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Count all sign-ins (default), in-person only or online only.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The averages.', content: new OA\JsonContent(ref: '#/components/schemas/ReportKingdomExtendedAveragesEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL,
            'ork-actor-adds' => 'the figures for the previous period, when the caller is an ORK admin whose key has the admin:read scope',
            'ork-replaces' => ['Report/GetKingdomExtendedParkAverages'],
        ]
    )]
    public function getKingdomExtendedParkAverages(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        Rep::requireKingdom($ctx, $kingdomId);
        $type = RS::type($request->input['query']);
        // The domain's IsAdmin comes from the caller's own tier, never the request (G-17); it is part of the cache key.
        $isAdmin = in_array(Tier::ADMIN, $ctx->tierFor(Subject::none()), true);
        $data = RS::runObject($ctx, ['kingdom_id' => $kingdomId, 'type' => $type, 'admin' => $isAdmin], 1200, function () use ($ctx, $kingdomId, $type, $isAdmin): array {
            $r = (array) $ctx->domain(\Report::class)->GetKingdomExtendedParkAverages(['KingdomId' => $kingdomId, 'IsAdmin' => $isAdmin, 'AttendanceType' => $type]);
            $k = (array) ($r['_kingdom'] ?? []);
            unset($r['_kingdom']);
            ksort($r);
            $parks = [];
            foreach ($r as $parkId => $p) {
                $row = [
                    'park_id' => (int) $parkId,
                    'attendance' => (int) ($p['att'] ?? 0),
                    'monthly_average' => (float) ($p['mo'] ?? 0),
                    'total_players' => (int) ($p['tp'] ?? 0),
                    'total_members' => (int) ($p['tm'] ?? 0),
                ];
                if ($isAdmin) {
                    $row['previous_attendance'] = isset($p['prev_att']) ? (int) $p['prev_att'] : null;
                    $row['previous_monthly_average'] = isset($p['prev_mo']) ? (float) $p['prev_mo'] : null;
                }
                $parks[] = $row;
            }
            $data = [
                'kingdom_id' => $kingdomId,
                'attendance' => (int) ($k['att'] ?? 0),
                'monthly_average' => (float) ($k['mo'] ?? 0),
                'weeks' => (int) ($k['wk_count'] ?? 0),
                'parks' => $parks,
            ];

            return $parks === [] ? RS::uncached($data) : $data;
        });

        return Result::ok($data, 'ReportKingdomExtendedAverages', Subject::none());
    }

    /** A legacy text column: '' means none. */
    private static function text(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }
}
