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
 * Attendance reports, part 3 (catalog section 13, R-12.3): the reports that can name players. park-attendance and
 * new-player-attendance are keyless aggregates; the form of each that names players needs a signed-in caller
 * (U-P2-1, checked here with Context::authorize before the server cache is read). active-players is signed-in only.
 * Every route is charged 5, runs on a report slot and is cached on the server (P2-35); the cached payload holds no
 * viewer data and the Presenter applies the tiers to it.
 */
final class ReportsAttendancePlayersResource
{
    private const TTL = 600;
    private const SHORT_TTL = 300;
    /** Most rows a players report answers; a wider answer is a 422 asking for a narrower window or scope. */
    private const MAX_ROWS = 5000;
    private const PERIODS = ['weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'annually' => 'Annually'];

    #[OA\Get(
        path: '/v2/reports/park-attendance',
        operationId: 'getReportsParkAttendance',
        summary: 'Park attendance by period',
        description: 'Without `park_id` (the all-parks form) returns, for the kingdom and its active parks, sign-ins, distinct players and members, and how many home-park members signed in 2, 3 or 4 or more times, '
            . 'per period (`weekly`, `monthly` by default, `quarterly` or `annually`), plus kingdom-wide distinct counts; it names no player and anyone may call it. With `park_id` (the single-park form) returns one row per player and period, '
            . 'with persona and sign-in count, and whether the player has a waiver and current dues (for an officer of the park only); this form needs a signed-in caller (401 without one). '
            . '`from` and `to` are required (at most 366 days). At most 5000 rows are answered; a wider answer is a 422. `local_players_only` keeps home-park members, `min_sign_ins` (single-park form) keeps players with at least that many sign-ins in the window.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-01-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day of the window, YYYY-MM-DD. At most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'The kingdom (and its principalities) for the all-parks form. Required without `park_id`; with `park_id` it is taken from the park.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'A park: selects the single-park form, which names players and needs a signed-in caller.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'period', in: 'query', required: false, description: 'Length of each row\'s period.', schema: new OA\Schema(type: 'string', enum: ['weekly', 'monthly', 'quarterly', 'annually'], default: 'monthly', example: 'monthly')),
            new OA\Parameter(name: 'local_players_only', in: 'query', required: false, description: 'Count only players whose home park is the park.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'min_sign_ins', in: 'query', required: false, description: 'Single-park form: only players with at least this many sign-ins in the window.', schema: new OA\Schema(type: 'integer', minimum: 0, maximum: 1000, default: 0, example: 2)),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Count all sign-ins (default), in-person only or online only.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The attendance.', content: new OA\JsonContent(ref: '#/components/schemas/ReportParkAttendanceEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::SHORT_TTL,
            'ork-actor-adds' => 'the single-park form (`park_id`), which lists players by persona, and for an officer of the park whether each has a waiver and current dues',
            'ork-replaces' => ['Report/ParkAttendanceAllParks', 'Report/ParkAttendanceSinglePark'],
        ]
    )]
    public function getParkAttendance(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $parkId = RS::queryId($q, 'park_id');
        if ($parkId > 0) {
            // The form that names players needs a signed-in caller (U-P2-1). Before the cache is read.
            $ctx->authorize(['name' => 'authenticated']);
        }
        [$from, $to] = RS::range($q, true);
        $kingdomId = RS::queryId($q, 'kingdom_id');
        if ($parkId > 0) {
            $scope = $ctx->domain(\ApiFacts::class)->park_scope($parkId);
            if ($scope === null) {
                Rep::requirePark($ctx, $parkId); // throws 404
            }
            $kingdomId = (int) $scope['kingdom_id'];
        } elseif ($kingdomId < 1) {
            throw RS::invalid('kingdom_id', 'Give `kingdom_id` (all-parks form) or `park_id` (single-park form).', 'one_of');
        } else {
            Rep::requireKingdom($ctx, $kingdomId);
        }
        $period = self::PERIODS[(string) ($q['period'] ?? 'monthly')] ?? 'Monthly';
        $local = (bool) ($q['local_players_only'] ?? false);
        $min = max(0, min(1000, (int) ($q['min_sign_ins'] ?? 0)));
        $type = RS::type($q);

        $params = ['kingdom_id' => $kingdomId, 'park_id' => $parkId, 'from' => $from, 'to' => $to, 'period' => $period, 'local' => $local, 'min' => $parkId > 0 ? $min : 0, 'type' => $type];
        $data = RS::runObject($ctx, $params, self::SHORT_TTL, function () use ($ctx, $params): array {
            $base = [
                'KingdomId' => $params['kingdom_id'], 'StartDate' => $params['from'], 'EndDate' => $params['to'], 'Period' => $params['period'],
                'LocalPlayersOnly' => $params['local'] ? 1 : 0, 'AttendanceType' => $params['type'],
            ];
            $out = ['kingdom_id' => $params['kingdom_id'], 'park_id' => null, 'unique_players' => null, 'unique_members' => null, 'parks' => [], 'players' => []];
            if ($params['park_id'] > 0) {
                $p = RS::payload($ctx->domain(\Report::class)->ParkAttendanceSinglePark($base + ['ParkId' => $params['park_id'], 'MinimumSignIns' => $params['min']]));
                $rows = (array) ($p['Attendance'] ?? []);
                self::capRows($rows);
                $out['park_id'] = $params['park_id'];
                foreach ($rows as $r) {
                    if ((int) $r['MundaneId'] < 1) {
                        continue; // the domain's do/while loop ends with one empty row
                    }
                    $out['players'][] = [
                        'player_id' => (int) $r['MundaneId'],
                        'persona' => (string) $r['Persona'],
                        'period' => (string) $r['PeriodLabel'],
                        'sign_in_count' => (int) $r['SignInCount'],
                        'waivered' => (int) $r['Waivered'] === 1,
                        'dues_paid' => $r['DuesPaid'] === null || $r['DuesPaid'] === '' ? null : (string) (RS::date($r['DuesPaid']) ?? $r['DuesPaid']),
                    ];
                }
                return $out['players'] === [] ? RS::uncached($out) : $out;
            }
            $p = RS::payload($ctx->domain(\Report::class)->ParkAttendanceAllParks($base));
            $rows = (array) ($p['Attendance'] ?? []);
            self::capRows($rows);
            foreach ($rows as $r) {
                if ((int) $r['ParkId'] < 1) {
                    continue; // the domain's do/while loop ends with one empty row
                }
                $out['parks'][] = [
                    'park_id' => (int) $r['ParkId'], 'name' => (string) $r['ParkName'], 'period' => (string) $r['PeriodLabel'],
                    'total_sign_ins' => (int) $r['TotalSignins'], 'unique_players' => (int) $r['UniquePlayers'], 'unique_members' => (int) $r['UniqueMembers'],
                    'weeks_in_period' => (int) $r['WeeksInPeriod'], 'months_in_period' => (int) $r['MonthsInPeriod'],
                    'members_2plus' => (int) $r['Members2Plus'], 'members_3plus' => (int) $r['Members3Plus'], 'members_4plus' => (int) $r['Members4Plus'],
                ];
            }
            $out['unique_players'] = (int) ($p['Summary']['UniquePlayers'] ?? 0);
            $out['unique_members'] = (int) ($p['Summary']['UniqueMembers'] ?? 0);
            return $out['parks'] === [] ? RS::uncached($out) : $out;
        });

        // Officer-tier fields (waiver, dues) are read as an officer of the park the report is about.
        return Result::ok($data, 'ReportParkAttendance', $parkId > 0 ? Subject::park($parkId) : Subject::none());
    }

    #[OA\Get(
        path: '/v2/reports/new-player-attendance',
        operationId: 'getReportsNewPlayerAttendance',
        summary: 'New players and how many return',
        description: 'Returns, for each active park of a kingdom (`kingdom_id`) or for one park (`park_id`), the players whose first ever sign-in falls between `from` and `to` (at most 366 days), how many of them came back, and their visits; '
            . 'with neither id, one row per active kingdom. With `include_player_details=true` it also lists the new players by persona with their first and last sign-in; that form needs a signed-in caller (401 without one) '
            . 'and a `kingdom_id` or `park_id`. At most 5000 players are listed; a wider answer is a 422. The summary names no player; anyone may call it.',
        tags: ['Reports'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: true, description: 'First day of the window, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-01-01')),
            new OA\Parameter(name: 'to', in: 'query', required: true, description: 'Last day of the window, YYYY-MM-DD. At most 366 days after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'A kingdom (and its principalities); one row per active park.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'A park. Give at most one of `kingdom_id` and `park_id`.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'include_player_details', in: 'query', required: false, description: 'Also list the new players. Needs a signed-in caller and a `kingdom_id` or `park_id`.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Count all sign-ins (default), in-person only or online only.', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The new-player attendance.', content: new OA\JsonContent(ref: '#/components/schemas/ReportNewPlayerAttendanceEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::SHORT_TTL,
            'ork-actor-adds' => 'the list of new players by persona (`include_player_details`), which needs a signed-in caller',
            'ork-replaces' => ['Report/GetNewPlayerAttendance', 'Report/GetNewPlayerAttendanceByKingdom'],
        ]
    )]
    public function getNewPlayerAttendance(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $details = (bool) ($q['include_player_details'] ?? false);
        if ($details) {
            $ctx->authorize(['name' => 'authenticated']);
        }
        [$from, $to] = RS::range($q, true);
        $kingdomId = RS::queryId($q, 'kingdom_id');
        $parkId = RS::queryId($q, 'park_id');
        RS::atMostOne(['kingdom_id' => $kingdomId, 'park_id' => $parkId]);
        if ($details && $kingdomId < 1 && $parkId < 1) {
            throw RS::invalid('include_player_details', 'Listing the new players needs a `kingdom_id` or `park_id`.', 'scope');
        }
        if ($kingdomId > 0) {
            Rep::requireKingdom($ctx, $kingdomId);
        }
        if ($parkId > 0) {
            Rep::requirePark($ctx, $parkId);
        }
        $type = RS::type($q);

        $params = ['kingdom_id' => $kingdomId, 'park_id' => $parkId, 'from' => $from, 'to' => $to, 'details' => $details, 'type' => $type];
        $data = RS::runObject($ctx, $params, self::SHORT_TTL, function () use ($ctx, $params): array {
            $out = ['summary' => [], 'players' => []];
            $report = $ctx->domain(\Report::class);
            if ($params['kingdom_id'] < 1 && $params['park_id'] < 1) {
                $p = RS::payload($report->GetNewPlayerAttendanceByKingdom(['StartDate' => $params['from'], 'EndDate' => $params['to'], 'AttendanceType' => $params['type']]));
                foreach ((array) ($p['Summary'] ?? []) as $r) {
                    $out['summary'][] = self::summaryRow($r, null, (int) $r['KingdomId'], (string) $r['KingdomName']);
                }
                return $out['summary'] === [] ? RS::uncached($out) : $out;
            }
            $p = RS::payload($report->GetNewPlayerAttendance([
                'KingdomId' => $params['kingdom_id'], 'ParkId' => $params['park_id'], 'StartDate' => $params['from'], 'EndDate' => $params['to'],
                'IncludePlayerDetails' => $params['details'] ? 1 : 0, 'AttendanceType' => $params['type'],
            ]));
            foreach ((array) ($p['Summary'] ?? []) as $r) {
                $out['summary'][] = self::summaryRow($r, (int) $r['ParkId'], null, (string) $r['ParkName']);
            }
            $players = (array) ($p['PlayerDetails'] ?? []);
            self::capRows($players);
            foreach ($players as $r) {
                $out['players'][] = [
                    'player_id' => (int) $r['MundaneId'], 'persona' => (string) $r['Persona'],
                    'park_id' => (int) $r['ParkId'], 'park_name' => (string) $r['ParkName'],
                    'first_sign_in' => RS::date($r['FirstSignInDate']), 'visits_in_period' => (int) $r['VisitsInPeriod'],
                    'last_sign_in' => RS::date($r['LastSignInDate']),
                ];
            }
            return $out['summary'] === [] ? RS::uncached($out) : $out;
        });

        return Result::ok($data, 'ReportNewPlayerAttendance', Subject::none());
    }

    #[OA\Get(
        path: '/v2/reports/active-players',
        operationId: 'listReportsActivePlayers',
        summary: 'Active players of a kingdom or park',
        description: 'Returns the players of a kingdom (`kingdom_id`, with its principalities) or a park (`park_id`) who meet the attendance minimums over a window (the last `months` months, 6 by default, or the last `weeks` weeks), '
            . 'by kingdom, park and persona, with their weeks, days and credits. Whether each player has current dues and a waiver is shown only to the player themselves or an officer over that player (and an admin with the admin:read scope). '
            . 'Suspended players and Legends are left out. This report is members-only: it needs a signed-in caller. At most 5000 players are answered; a wider answer is a 422. The answer is kept on the server for 10 minutes.',
        tags: ['Reports'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'A kingdom and its principalities. Give exactly one of `kingdom_id` and `park_id`.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'A park (players whose home park it is).', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'months', in: 'query', required: false, description: 'Window in months, 1 to 24. Default 6. Not with `weeks`.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 24, example: 6)),
            new OA\Parameter(name: 'weeks', in: 'query', required: false, description: 'Window in weeks, 1 to 104. Not with `months`.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 104, example: 26)),
            new OA\Parameter(name: 'minimum_weeks', in: 'query', required: false, description: 'Fewest distinct weeks attended.', schema: new OA\Schema(type: 'integer', minimum: 0, maximum: 104, default: 0, example: 0)),
            new OA\Parameter(name: 'minimum_days', in: 'query', required: false, description: 'Fewest days attended.', schema: new OA\Schema(type: 'integer', minimum: 0, maximum: 1000, default: 6, example: 6)),
            new OA\Parameter(name: 'minimum_credits', in: 'query', required: false, description: 'Fewest credits earned.', schema: new OA\Schema(type: 'integer', minimum: 0, maximum: 1000, default: 9, example: 9)),
            new OA\Parameter(name: 'monthly_credit_cap', in: 'query', required: false, description: 'Most credits counted per month in the capped totals.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 31, default: 6, example: 6)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The active players.', content: new OA\JsonContent(ref: '#/components/schemas/ReportActivePlayerListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-replaces' => ['Report/GetActivePlayers']]
    )]
    public function listActivePlayers(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $kingdomId = RS::queryId($q, 'kingdom_id');
        $parkId = RS::queryId($q, 'park_id');
        RS::exactlyOne(['kingdom_id' => $kingdomId, 'park_id' => $parkId]);
        if (isset($q['months'], $q['weeks'])) {
            throw RS::invalid('weeks', 'Give only one of `months` and `weeks`.', 'conflict');
        }
        $kingdomId > 0 ? Rep::requireKingdom($ctx, $kingdomId) : Rep::requirePark($ctx, $parkId);
        $params = [
            'kingdom_id' => $kingdomId, 'park_id' => $parkId,
            'months' => isset($q['weeks']) ? 0 : max(1, min(24, (int) ($q['months'] ?? 6))),
            'weeks' => isset($q['weeks']) ? max(1, min(104, (int) $q['weeks'])) : 0,
            'min_weeks' => max(0, min(104, (int) ($q['minimum_weeks'] ?? 0))),
            'min_days' => max(0, min(1000, (int) ($q['minimum_days'] ?? 6))),
            'min_credits' => max(0, min(1000, (int) ($q['minimum_credits'] ?? 9))),
            'cap' => max(1, min(31, (int) ($q['monthly_credit_cap'] ?? 6))),
        ];
        // The domain call takes no viewer; dues and waiver are tier-filtered by the Presenter on each player.
        $rows = RS::runObject($ctx, $params, self::TTL, function () use ($ctx, $params): array {
            $p = RS::payload($ctx->domain(\Report::class)->GetActivePlayers([
                'KingdomId' => $params['kingdom_id'], 'ParkId' => $params['park_id'],
                'PerMonths' => $params['months'] > 0 ? $params['months'] : '', 'PerWeeks' => $params['weeks'] > 0 ? $params['weeks'] : '',
                'MinimumWeeklyAttendance' => $params['min_weeks'], 'MinimumDailyAttendance' => $params['min_days'],
                'MinimumCredits' => $params['min_credits'], 'MonthlyCreditMaximum' => $params['cap'],
                'ReportFromDate' => '', 'DuesPaid' => 1, 'Waivered' => 0, 'UnWaivered' => 0, 'Peerage' => '', 'ByLocalPark' => 0, 'ByKingdom' => 0,
            ]));
            $list = (array) ($p['ActivePlayerSummary'] ?? []);
            self::capRows($list);
            $out = [];
            foreach ($list as $r) {
                $park = (int) $r['ParkId'];
                $kingdom = (int) $r['KingdomId'];
                $out[] = [
                    'player_id' => (int) $r['MundaneId'],
                    'persona' => (string) $r['Persona'],
                    'park_id' => $park > 0 ? $park : null,
                    'park_name' => $park > 0 && trim((string) $r['ParkName']) !== '' ? (string) $r['ParkName'] : null,
                    'kingdom_id' => $kingdom > 0 ? $kingdom : null,
                    'kingdom_name' => $kingdom > 0 && trim((string) $r['KingdomName']) !== '' ? (string) $r['KingdomName'] : null,
                    'total_credits' => (float) $r['TotalCredits'],
                    'total_monthly_credits' => (float) $r['TotalMonthlyCredits'],
                    'weeks_attended' => (int) $r['WeeksAttended'],
                    'local_park_weeks' => (int) $r['LocalParkWeeksAttended'],
                    'park_days_attended' => (int) $r['ParkDaysAttended'],
                    'days_attended' => (int) $r['DaysAttended'],
                    'daily_credits' => (float) $r['DailyCredits'],
                    'rop_limited_credits' => (float) $r['RopLimitedCredits'],
                    'dues_paid' => (int) ($r['DuesPaid'] ?? 0) > 0,
                    'waivered' => (int) ($r['Waivered'] ?? 0) === 1,
                ];
            }
            return $out === [] ? RS::uncached([]) : $out;
        });

        return Result::collection($rows, 'ReportActivePlayer', null, static fn (array $row): Subject => Subject::player((int) $row['player_id']), ['count' => count($rows)]);
    }

    /** @param array<string,mixed> $r a domain summary row */
    private static function summaryRow(array $r, ?int $parkId, ?int $kingdomId, string $name): array
    {
        return [
            'park_id' => $parkId, 'kingdom_id' => $kingdomId, 'name' => $name,
            'new_players' => (int) $r['NewPlayers'], 'returning_players' => (int) $r['ReturningPlayers'],
            'return_percent' => (float) $r['ReturnPct'], 'new_player_visits' => (int) $r['NewPlayerVisits'],
            'average_visits_per_new_player' => (float) $r['AvgVisitsPerNewPlayer'],
        ];
    }

    /** A players report never answers more than MAX_ROWS rows: a wider one asks for a narrower window or scope. */
    private static function capRows(array $rows): void
    {
        if (count($rows) > self::MAX_ROWS) {
            throw RS::invalid('from', 'That window and scope give more than ' . self::MAX_ROWS . ' rows; narrow the window or the scope.', 'too_many_rows');
        }
    }
}
