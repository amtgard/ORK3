<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\RateLimit\Limits;

/**
 * Recap family (catalog section 13, P2-36): the stored "Amtgard Week in Review" and its trend series. Only STORED data is read:
 * `Report::ReadWeeklyRecap`, `ListRecapWeeks`, `ListRecapKingdoms`, `GetWeeklyRecapForKingdom` (DB aggregates over one stored
 * week, cached by the domain per stored week; no third-party fetch) and the three series readers. `GetWeeklyRecap` (Cloudflare
 * and analytics fetch) and the writers are never called. Every route is public like the website's Recap page, costs 5, runs its
 * domain call under the report semaphore, and keeps the result in the server result cache (none of the calls takes a viewer).
 */
final class RecapResource
{
    private const MAX_WEEKS = 260;
    private const TTL = 900;
    private const SERIES = ['traffic', 'signins', 'weekly_active_players'];

    #[OA\Get(
        path: '/v2/recap/weeks',
        operationId: 'listRecapWeeks',
        summary: 'List the weeks that have a stored recap',
        description: 'Returns the Monday and Sunday of each week with a stored recap, newest first, at most 260 weeks (five years). '
            . 'The route is not paginated. Anyone may call it.',
        tags: ['Recap'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The stored weeks.', content: new OA\JsonContent(ref: '#/components/schemas/RecapWeekRefListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-person-level' => false, 'ork-replaces' => ['Report/ListRecapWeeks']]
    )]
    public function weeks(Request $request, Context $ctx): Result
    {
        $rows = $ctx->cached([], self::TTL, fn (): array => $this->guarded($ctx, function () use ($ctx): array {
            $weeks = (array) $ctx->domain(\Report::class)->ListRecapWeeks(self::MAX_WEEKS);
            $out = [];
            foreach ($weeks as $w) {
                $d = self::date($w);
                if ($d !== null) {
                    $out[] = ['week_start' => $d, 'week_end' => gmdate('Y-m-d', strtotime($d . ' UTC') + 6 * 86400)];
                }
            }
            return $out;
        }));
        return Result::collection($rows, 'RecapWeekRef', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/recap/{week_start}',
        operationId: 'getRecap',
        summary: 'Get the stored recap of one week',
        description: 'Returns the stored "Amtgard Week in Review" for the week starting on `week_start` (a Monday): the knighthoods, masterhoods and '
            . 'paragons given, the best-attended events and parks, first-time and returning players, milestone events and the traffic figures the '
            . 'weekly job stored. Nothing is computed for the request. Answers 404 when no recap was stored for that date. Anyone may call it.',
        tags: ['Recap'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/WeekStart')],
        responses: [
            new OA\Response(response: 200, description: 'The stored recap.', content: new OA\JsonContent(ref: '#/components/schemas/RecapWeekEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-person-level' => false, 'ork-replaces' => ['Report/ReadWeeklyRecap']]
    )]
    public function week(Request $request, Context $ctx): Result
    {
        $week = (string) $request->params['week_start'];
        $data = $ctx->cached(['week_start' => $week], self::TTL, fn (): array => $this->guarded($ctx, function () use ($ctx, $week): array {
            $p = $ctx->domain(\Report::class)->ReadWeeklyRecap(['WeekStart' => $week]);
            return is_array($p) ? self::mapRecap($p) : throw self::noWeek();
        }));
        return Result::ok($data, 'RecapWeek');
    }

    #[OA\Get(
        path: '/v2/recap/{week_start}/kingdoms',
        operationId: 'listRecapKingdoms',
        summary: 'List the kingdoms a recap can be scoped to',
        description: 'Returns the active kingdoms and principalities, by name, whose recap can be read for this week. Answers 404 when no recap was '
            . 'stored for the week. Anyone may call it.',
        tags: ['Recap'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/WeekStart')],
        responses: [
            new OA\Response(response: 200, description: 'The kingdoms.', content: new OA\JsonContent(ref: '#/components/schemas/RecapKingdomRefListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-person-level' => false, 'ork-replaces' => ['Report/ListRecapKingdoms']]
    )]
    public function kingdoms(Request $request, Context $ctx): Result
    {
        $week = (string) $request->params['week_start'];
        $rows = $ctx->cached(['week_start' => $week], self::TTL, fn (): array => $this->guarded($ctx, function () use ($ctx, $week): array {
            $report = $ctx->domain(\Report::class);
            if (!is_array($report->ReadWeeklyRecap(['WeekStart' => $week]))) {
                throw self::noWeek();
            }
            return $this->kingdomRefs($report);
        }));
        return Result::collection($rows, 'RecapKingdomRef', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/recap/{week_start}/kingdoms/{kingdom_id}',
        operationId: 'getRecapKingdom',
        summary: 'Get the recap of one kingdom for one week',
        description: 'Returns the week\'s recap scoped to one kingdom (and its counted principalities): peerages, top events and parks, new and '
            . 'returning players and milestone events of that kingdom. The traffic figures and visitor count are the whole site\'s. The first read '
            . 'of a kingdom and week is computed from the database over that one stored week and then kept; answers 404 when no recap was stored for '
            . 'the week or the kingdom is not an active kingdom or principality. Anyone may call it.',
        tags: ['Recap'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/WeekStart'), new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The kingdom recap.', content: new OA\JsonContent(ref: '#/components/schemas/RecapKingdomEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-person-level' => false, 'ork-replaces' => ['Report/GetWeeklyRecapForKingdom']]
    )]
    public function kingdom(Request $request, Context $ctx): Result
    {
        $week = (string) $request->params['week_start'];
        $kingdomId = (int) $request->params['kingdom_id'];
        $data = $ctx->cached(['week_start' => $week, 'kingdom_id' => $kingdomId], self::TTL, fn (): array => $this->guarded($ctx, function () use ($ctx, $week, $kingdomId): array {
            $report = $ctx->domain(\Report::class);
            if (!is_array($report->ReadWeeklyRecap(['WeekStart' => $week]))) {
                throw self::noWeek();
            }
            if (!in_array($kingdomId, array_column($this->kingdomRefs($report), 'kingdom_id'), true)) {
                throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found', 'No active kingdom or principality has this id.');
            }
            $p = $report->GetWeeklyRecapForKingdom(['WeekStart' => $week, 'KingdomId' => $kingdomId]);
            return is_array($p) ? self::mapRecap($p) + ['kingdom_id' => $kingdomId] : throw self::noWeek();
        }));
        return Result::ok($data, 'RecapKingdom');
    }

    #[OA\Get(
        path: '/v2/recap/trends',
        operationId: 'getRecapTrend',
        summary: 'Get a stored trend series',
        description: 'Returns one series behind the website\'s Platform Trends page, oldest first. `traffic`: the headline traffic figures of every stored '
            . 'recap week (a figure is null for a week whose source was unavailable). `signins`: daily sign-ins from the anonymous tally, split into '
            . 'browsers, in-app browsers and community apps. `weekly_active_players`: distinct players with attendance per week across all recorded '
            . 'history (a heavy aggregate the server keeps for a day). A missing or unknown `series` answers 422. Anyone may call it.',
        tags: ['Recap'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(name: 'series', in: 'query', required: true, description: 'Which series to return.', schema: new OA\Schema(type: 'string', enum: ['traffic', 'signins', 'weekly_active_players'], example: 'traffic'))],
        responses: [
            new OA\Response(response: 200, description: 'The series.', content: new OA\JsonContent(ref: '#/components/schemas/TrendSeriesEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 5, 'ork-cache' => self::TTL, 'ork-person-level' => false, 'ork-replaces' => ['Report/GetRecapTrendSeries', 'Report/GetSigninTrendSeries', 'Report/GetWeeklyActivePlayersSeries']]
    )]
    public function trend(Request $request, Context $ctx): Result
    {
        $series = (string) ($request->input['query']['series'] ?? '');
        if (!in_array($series, self::SERIES, true)) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Invalid series', null, [
                ['field' => 'query.series', 'code' => 'invalid', 'message' => 'The series must be traffic, signins or weekly_active_players.'],
            ]);
        }
        $data = $ctx->cached(['series' => $series], self::TTL, fn (): array => $this->guarded($ctx, function () use ($ctx, $series): array {
            $report = $ctx->domain(\Report::class);
            $raw = match ($series) {
                'traffic' => $report->GetRecapTrendSeries(),
                'signins' => $report->GetSigninTrendSeries(),
                default => $report->GetWeeklyActivePlayersSeries(),
            };
            $points = [];
            foreach ((array) $raw as $r) {
                $points[] = self::mapPoint($series, (array) $r);
            }
            return ['series' => $series, 'points' => array_values(array_filter($points))];
        }));
        return Result::ok($data, 'TrendSeries');
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    /** Runs a domain read under the site-wide report semaphore (503 busy when no slot is free). */
    private function guarded(Context $ctx, callable $work): array
    {
        return (array) $ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, $work);
    }

    private static function noWeek(): Problem
    {
        return new Problem(404, ErrorCodes::NOT_FOUND, 'No recap for that week', 'No recap was stored for this week.');
    }

    /** @return list<array{kingdom_id:int,name:string}> */
    private function kingdomRefs(object $report): array
    {
        $out = [];
        foreach ((array) $report->ListRecapKingdoms() as $k) {
            $out[] = ['kingdom_id' => (int) ($k['KingdomId'] ?? 0), 'name' => (string) ($k['Name'] ?? '')];
        }
        return $out;
    }

    /** @param array<string,mixed> $r */
    private static function mapPoint(string $series, array $r): ?array
    {
        $nulls = array_fill_keys(['visitors', 'requests', 'blocked', 'cache_hits', 'bytes', 'requests_global', 'blocked_global', 'browsers', 'in_app', 'apps', 'total', 'players'], null);
        if ($series === 'signins') {
            $d = self::date($r['Day'] ?? null);
            return $d === null ? null : ['date' => $d, 'browsers' => (int) ($r['Browsers'] ?? 0), 'in_app' => (int) ($r['InApp'] ?? 0), 'apps' => (int) ($r['Apps'] ?? 0), 'total' => (int) ($r['Total'] ?? 0)] + $nulls;
        }
        $d = self::date($r['WeekStart'] ?? null);
        if ($d === null) {
            return null;
        }
        if ($series === 'weekly_active_players') {
            return ['players' => (int) ($r['Players'] ?? 0)] + $nulls + ['date' => $d];
        }
        return [
            'date' => $d,
            'browsers' => null, 'in_app' => null, 'apps' => null, 'total' => null, 'players' => null,
            'visitors' => self::num($r['Visitors'] ?? null),
            'requests' => self::num($r['Requests'] ?? null),
            'blocked' => self::num($r['Blocked'] ?? null),
            'cache_hits' => self::num($r['CacheHits'] ?? null),
            'bytes' => self::num($r['Bytes'] ?? null),
            'requests_global' => self::num($r['RequestsGlobal'] ?? null),
            'blocked_global' => self::num($r['BlockedGlobal'] ?? null),
        ];
    }

    /**
     * Maps a stored recap payload (PascalCase, shape varies a little with the age of the week) to the schema.
     *
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    private static function mapRecap(array $p): array
    {
        $new = (array) ($p['NewPlayers'] ?? []);
        $players = array_map(static fn ($r): array => [
            'player_id' => (int) ($r['MundaneId'] ?? 0),
            'persona' => self::text($r['Persona'] ?? null),
            'first_date' => self::date($r['FirstDate'] ?? null),
        ] + self::place((array) $r), array_values((array) ($new['Players'] ?? [])));
        $ps = $p['PlatformStats'] ?? null;
        return [
            'week_start' => (string) self::date($p['WeekStart'] ?? null),
            'week_end' => (string) self::date($p['WeekEnd'] ?? null),
            'knightings' => self::peerages($p['Knightings'] ?? []),
            'masterhoods' => self::peerages($p['Masterhoods'] ?? []),
            'paragons' => self::peerages($p['Paragons'] ?? []),
            'top_events' => array_map(static fn ($r): array => [
                'event_id' => (int) ($r['EventId'] ?? 0),
                'occurrence_id' => (int) ($r['EventCalendarDetailId'] ?? 0),
                'event_name' => self::text($r['EventName'] ?? null),
                'start' => self::dt($r['EventStart'] ?? null),
                'attendance' => (int) ($r['Attendance'] ?? 0),
            ] + self::place((array) $r), array_values((array) ($p['TopEvents'] ?? []))),
            'top_parks' => array_map(static fn ($r): array => [
                'park_id' => (int) ($r['ParkId'] ?? 0),
                'park_name' => self::text($r['ParkName'] ?? null),
                'has_heraldry' => (int) ($r['HasHeraldry'] ?? 0) === 1,
                'kingdom_id' => self::id($r['KingdomId'] ?? null),
                'kingdom_name' => self::text($r['KingdomName'] ?? null),
                'attendance' => (int) ($r['Attendance'] ?? 0),
            ], array_values((array) ($p['TopParks'] ?? []))),
            'new_players' => ['count' => count($players), 'players' => $players],
            'returning_players' => array_map(static fn ($r): array => [
                'player_id' => (int) ($r['MundaneId'] ?? 0),
                'persona' => self::text($r['Persona'] ?? null),
                'return_date' => self::date($r['ReturnDate'] ?? null),
                'last_prior_date' => self::date($r['LastPriorDate'] ?? null),
                'days_away' => (int) ($r['DaysAway'] ?? 0),
            ] + self::place((array) $r), array_values((array) ($p['ReturningPlayers'] ?? []))),
            'milestone_events' => array_map(static fn ($r): array => [
                'event_id' => (int) ($r['EventId'] ?? 0),
                'occurrence_id' => (int) ($r['EventCalendarDetailId'] ?? 0),
                'event_name' => self::text($r['EventName'] ?? null),
                'start' => self::dt($r['EventStart'] ?? null),
                'event_number' => (int) ($r['EventNumber'] ?? 0),
            ] + self::place((array) $r), array_values((array) ($p['MilestoneEvents'] ?? []))),
            'platform_stats' => is_array($ps) ? self::platform($ps) : null,
            'human_users' => is_numeric($p['HumanUsers'] ?? null) ? (int) $p['HumanUsers'] : null,
            'computed_at' => self::dt($p['ComputedAt'] ?? null),
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function peerages(mixed $rows): array
    {
        return array_map(static fn ($r): array => [
            'player_award_id' => (int) ($r['AwardsId'] ?? 0),
            'date' => self::date($r['Date'] ?? null),
            'player_id' => (int) ($r['MundaneId'] ?? 0),
            'persona' => self::text($r['Persona'] ?? null),
            'award_name' => self::text($r['AwardName'] ?? null),
            'peerage' => self::text($r['Peerage'] ?? null),
        ] + self::place((array) $r), array_values((array) $rows));
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function place(array $r): array
    {
        return [
            'park_id' => self::id($r['ParkId'] ?? null),
            'park_name' => self::text($r['ParkName'] ?? null),
            'kingdom_id' => self::id($r['KingdomId'] ?? null),
            'kingdom_name' => self::text($r['KingdomName'] ?? null),
        ];
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private static function platform(array $s): array
    {
        $map = [
            'requests' => 'Requests', 'bytes' => 'Bytes', 'cache_hits' => 'CacheHits', 'cached_bytes' => 'CachedBytes', 'origin_bytes' => 'OriginBytes',
            'requests_us' => 'RequestsUS', 'requests_ca' => 'RequestsCA', 'blocked_or_challenged' => 'BlockedOrChallenged', 'requests_global' => 'RequestsGlobal',
            'bytes_global' => 'BytesGlobal', 'blocked_global' => 'BlockedGlobal', 'origin_requests' => 'OriginRequests', 'cf_page_requests' => 'CfPageRequests',
            'cache_hits_global' => 'CacheHitsGlobal', 'cached_bytes_global' => 'CachedBytesGlobal', 'origin_requests_global' => 'OriginRequestsGlobal',
            'cf_page_requests_global' => 'CfPageRequestsGlobal', 'stats_version' => 'StatsVersion',
        ];
        $out = [];
        foreach ($map as $key => $src) {
            $out[$key] = self::num($s[$src] ?? null);
        }
        $h = $s['TopOtherHost'] ?? null;
        $out['top_other_host'] = is_array($h) && trim((string) ($h['Host'] ?? '')) !== ''
            ? ['host' => (string) $h['Host'], 'requests' => (int) ($h['Requests'] ?? 0), 'stopped' => (int) ($h['Stopped'] ?? 0)]
            : null;
        return $out;
    }

    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    private static function num(mixed $v): int|float|null
    {
        if (!is_numeric($v)) {
            return null;
        }
        return (float) $v == (int) $v ? (int) $v : (float) $v;
    }

    private static function text(mixed $v): ?string
    {
        return is_string($v) && trim($v) !== '' ? $v : null;
    }

    /** A real calendar date as Y-m-d, else null (legacy zero dates). */
    private static function date(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1) {
            return null;
        }
        return $m[1] . '-' . $m[2] . '-' . $m[3];
    }

    /** 'Y-m-d H:i:s' to 'Y-m-d\TH:i:s' (P2-31), null for a zero or malformed value. */
    private static function dt(mixed $v): ?string
    {
        if (!is_string($v) || self::date($v) === null || preg_match('/^\d{4}-\d{2}-\d{2}[ T](\d{2}:\d{2}:\d{2})/', $v, $m) !== 1) {
            return null;
        }
        return substr($v, 0, 10) . 'T' . $m[1];
    }
}
