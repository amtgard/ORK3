<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\ReportSupport as RS;
use Ork\Api\V2\Support\Values;

/**
 * State of Amtgard (catalog section 13, R-20.2): the page bootstrap and its eight sections. Members-only on the website
 * (`Admin/stateofamtgard` and its AJAX sections ask only for a login), so a signed-in caller is required. Aggregates
 * only: no section names a player.
 *
 * The domain caches every section itself for 30 minutes keyed by its inputs only (no viewer, P2-34); the route adds
 * the server result cache and the report semaphore (`ReportSupport::runObject`). The window is at most 12 months in
 * every environment (the website lifts the cap in DEV; the API does not).
 */
final class StateOfAmtgardResource
{
    private const TTL = 1800;
    private const RANGE_MONTHS = 12;
    private const SECTIONS = ['kingdoms', 'classes', 'parks', 'players', 'cohorts', 'longevity', 'retention', 'awards'];

    #[OA\Get(
        path: '/v2/reports/state-of-amtgard/bootstrap',
        operationId: 'getReportsStateOfAmtgardBootstrap',
        summary: 'Get the State of Amtgard report\'s kingdoms and date span',
        description: 'Returns what the State of Amtgard report needs before any section: the active kingdoms to filter by, the first and last sign-in dates on record, '
            . 'and the longest window a section accepts (12 months). For any signed-in caller. Charged 5; cached on the server for 30 minutes.',
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The bootstrap.', content: new OA\JsonContent(ref: '#/components/schemas/StateOfAmtgardBootstrapEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5]
    )]
    public function bootstrap(Request $request, Context $ctx): Result
    {
        $data = RS::runObject($ctx, [], self::TTL, static function () use ($ctx): array {
            $b = (array) $ctx->domain(\StateOfAmtgard::class)->GetPageBootstrap();
            $kingdoms = array_map(static fn (array $k): array => ['kingdom_id' => (int) $k['kingdom_id'], 'kingdom_name' => (string) $k['kingdom_name']], array_values((array) ($b['Kingdoms'] ?? [])));
            $out = ['kingdoms' => $kingdoms, 'min_date' => Values::date($b['MinDate'] ?? null), 'max_date' => Values::date($b['MaxDate'] ?? null), 'range_limit_months' => self::RANGE_MONTHS];
            if ($kingdoms === []) {
                RS::uncached($out); // no kingdoms and a failed read look the same
            }

            return $out;
        });

        return Result::ok($data, 'StateOfAmtgardBootstrap', Subject::none());
    }

    #[OA\Get(
        path: '/v2/reports/state-of-amtgard/{section}',
        operationId: 'getReportsStateOfAmtgard',
        summary: 'Get one section of the State of Amtgard report',
        description: 'Returns one section of the State of Amtgard report for a window of at most 12 months (default: this calendar year), optionally limited to some '
            . 'kingdoms and to in-person or online sign-ins: sign-ins per kingdom or class, park analysis, player statistics, cohorts, longevity, new-player retention '
            . '(a fixed mature cohort that ignores the window) or peerage grants. Aggregates only. For any signed-in caller. Charged 5; cached on the server for 30 minutes.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/Section'),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First day of the window (default 1 January of this year).', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-01-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last day of the window (default 31 December of this year); at most 12 months after `from`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'kingdom_ids', in: 'query', required: false, description: 'Limit the section to these kingdoms (comma-separated); all active kingdoms when absent.', style: 'form', explode: false, schema: new OA\Schema(type: 'array', maxItems: 60, items: new OA\Items(type: 'integer', minimum: 1, maximum: 4294967295), example: [3, 12])),
            new OA\Parameter(name: 'attendance_type', in: 'query', required: false, description: 'Which sign-ins count: all, in-person only or online only (award grants ignore it).', schema: new OA\Schema(type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', example: 'all')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The section.', content: new OA\JsonContent(ref: '#/components/schemas/StateOfAmtgardSectionEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'reports:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5]
    )]
    public function section(Request $request, Context $ctx): Result
    {
        $section = (string) $request->params['section'];
        $q = $request->input['query'];
        $soa = $ctx->domain(\StateOfAmtgard::class);
        $v = (array) $soa->ValidateDateRange((string) ($q['from'] ?? ''), (string) ($q['to'] ?? ''), 'PRODUCTION');
        if (empty($v['ok'])) {
            $from = (string) ($q['from'] ?? '');
            $to = (string) ($q['to'] ?? '');
            throw $from !== '' && $to !== '' && $from > $to
                ? RS::invalid('from', '`from` must not be after `to`.', 'range')
                : RS::invalid('to', 'The window may cover at most ' . self::RANGE_MONTHS . ' months; narrow `from` and `to`.', 'range');
        }
        $ids = array_values(array_unique(array_map('intval', (array) ($q['kingdom_ids'] ?? []))));
        sort($ids);
        $type = RS::type($q);
        $params = ['section' => $section, 'from' => (string) $v['start'], 'to' => (string) $v['end'], 'kingdom_ids' => $ids, 'attendance_type' => $type];
        $data = RS::runObject($ctx, $params, self::TTL, static function () use ($soa, $params): array {
            $raw = (array) $soa->DispatchChartSection($params['section'], $params['from'], $params['to'], $params['kingdom_ids'], $params['attendance_type']);

            return self::map($params, (array) ($raw[$params['section']] ?? []));
        });

        return Result::ok($data, 'StateOfAmtgardSection', Subject::none());
    }

    /** @param array<string,mixed> $p @param array<mixed> $s @return array<string,mixed> */
    private static function map(array $p, array $s): array
    {
        $out = $p + ['kingdoms' => [], 'classes' => [], 'parks' => null, 'players' => null, 'cohorts' => null, 'longevity' => [], 'retention' => null, 'awards' => null];
        switch ($p['section']) {
            case 'kingdoms':
                $out['kingdoms'] = self::rows($s, static fn (array $r): array => [
                    'kingdom_id' => (int) $r['kingdom_id'], 'kingdom_name' => (string) $r['kingdom_name'], 'sign_in_count' => (int) $r['sign_in_count'],
                    'percentage' => (float) $r['percentage'], 'rank' => (int) $r['rank'], 'prior_period_count' => self::whole($r['prior_period_count'] ?? null),
                    'yoy_change' => self::whole($r['yoy_change'] ?? null), 'yoy_pct_change' => self::num($r['yoy_pct_change'] ?? null),
                ]);
                break;
            case 'classes':
                $out['classes'] = self::rows($s, static fn (array $r): array => [
                    'class_id' => (int) $r['class_id'], 'class_name' => (string) $r['class_name'], 'sign_in_count' => (int) $r['sign_in_count'],
                    'percentage' => (float) $r['percentage'], 'rank' => (int) $r['rank'], 'inflated_note' => !empty($r['inflated_note']),
                ]);
                break;
            case 'parks':
                $out['parks'] = self::parks($s);
                break;
            case 'players':
                $out['players'] = self::players($s);
                break;
            case 'cohorts':
                $out['cohorts'] = [
                    'new_players' => (int) ($s['new_players'] ?? 0), 'returning_players' => (int) ($s['returning_players'] ?? 0),
                    'churned_players' => (int) ($s['churned_players'] ?? 0), 'one_time_visitors' => (int) ($s['one_time_visitors'] ?? 0),
                ];
                break;
            case 'longevity':
                $out['longevity'] = self::rows($s, static fn (array $r): array => ['label' => (string) $r['label'], 'count' => (int) $r['count']]);
                break;
            case 'retention':
                $h = (array) ($s['headline'] ?? []);
                $j = (array) ($s['realjoiners'] ?? []);
                $out['retention'] = [
                    'cutoff' => (string) Values::date($s['cutoff'] ?? null), 'ref_end' => (string) Values::date($s['ref_end'] ?? null), 'cohort' => (int) ($h['cohort'] ?? 0),
                    'mean_signins' => self::num($h['mean_signins'] ?? null), 'median_signins' => self::num($h['median_signins'] ?? null),
                    'pct_one_and_done' => self::num($h['pct_one_and_done'] ?? null), 'pct_ge2_visits' => self::num($h['pct_ge2_visits'] ?? null),
                    'pct_realjoin' => self::num($h['pct_realjoin'] ?? null), 'pct_ge6_visits' => self::num($h['pct_ge6_visits'] ?? null),
                    'real_joiners' => (int) ($j['n'] ?? 0), 'active_1yr' => self::num($j['active_1yr'] ?? null), 'active_2yr' => self::num($j['active_2yr'] ?? null),
                    'mean_active_months' => self::num($j['mean_active_months'] ?? null), 'mean_tenure_months' => self::num($j['mean_tenure_months'] ?? null),
                    'median_active_months' => self::num($j['median_active_months'] ?? null), 'median_tenure_months' => self::num($j['median_tenure_months'] ?? null),
                ];
                break;
            case 'awards':
                $count = static fn (array $r): array => ['award_id' => (int) $r['award_id'], 'name' => (string) $r['name'], 'count' => (int) $r['count']];
                $t = (array) ($s['totals'] ?? []);
                $out['awards'] = [
                    'knights' => self::rows($s['knights'] ?? [], $count), 'masters' => self::rows($s['masters'] ?? [], $count), 'paragons' => self::rows($s['paragons'] ?? [], $count),
                    'total_knights' => (int) ($t['knights'] ?? 0), 'total_masters' => (int) ($t['masters'] ?? 0), 'total_paragons' => (int) ($t['paragons'] ?? 0),
                    'top_kingdoms' => self::rows($s['top_kingdoms'] ?? [], static fn (array $r): array => [
                        'kingdom_id' => (int) $r['kingdom_id'], 'kingdom_name' => (string) $r['kingdom_name'], 'knights' => (int) $r['knights'],
                        'masters' => (int) $r['masters'], 'paragons' => (int) $r['paragons'], 'total' => (int) $r['total'],
                    ]),
                    'ten_year_trend' => self::rows($s['ten_year_trend'] ?? [], static fn (array $r): array => [
                        'year' => (int) $r['year'], 'knights' => (int) $r['knights'], 'masters' => (int) $r['masters'], 'paragons' => (int) $r['paragons'],
                    ]),
                ];
                break;
        }

        return $out;
    }

    /** @param array<mixed> $s @return array<string,mixed> */
    private static function parks(array $s): array
    {
        $ref = static fn (array $r): array => ['park_id' => (int) $r['park_id'], 'park_name' => (string) $r['park_name'], 'kingdom_name' => (string) $r['kingdom_name']];
        $byKingdom = static fn (array $r): array => ['kingdom_name' => (string) $r['kingdom_name'], 'count' => (int) $r['count']];

        return [
            'total_active' => (int) ($s['total_active'] ?? 0),
            'avg_per_kingdom' => (float) ($s['avg_per_kingdom'] ?? 0),
            'new_parks' => self::rows($s['new_parks'] ?? [], $ref),
            'new_parks_count' => (int) ($s['new_parks_count'] ?? 0),
            'new_by_kingdom' => self::rows($s['new_by_kingdom'] ?? [], $byKingdom),
            'lost_parks' => self::rows($s['lost_parks'] ?? [], $ref),
            'lost_parks_count' => (int) ($s['lost_parks_count'] ?? 0),
            'lost_by_kingdom' => self::rows($s['lost_by_kingdom'] ?? [], $byKingdom),
            'downward_trend_parks' => self::rows($s['downward_trend_parks'] ?? [], static fn (array $r): array => [
                'park_name' => (string) $r['park_name'], 'kingdom_name' => (string) $r['kingdom_name'], 'last_year_count' => (int) $r['last_year_count'],
                'spearman_r' => (float) $r['spearman_r'],
                'trend_years' => self::rows($r['trend_years'] ?? [], static fn (array $y): array => ['year' => (int) $y['year'], 'count' => (int) $y['count']]),
            ]),
            'parks_by_kingdom' => self::rows($s['parks_by_kingdom'] ?? [], static fn (array $r): array => [
                'kingdom_id' => (int) $r['kingdom_id'], 'kingdom_name' => (string) $r['kingdom_name'], 'active_parks' => (int) $r['active_parks'],
                'retired_parks' => (int) $r['retired_parks'],
                // The domain formats the ratio with number_format(), or 'Undefined' when no park is retired.
                'active_per_retired' => is_numeric(str_replace(',', '', (string) $r['ratio'])) ? (float) str_replace(',', '', (string) $r['ratio']) : null,
                'sign_ins_per_park' => self::num($r['sign_ins_per_park'] ?? null),
            ]),
            'top_parks' => self::rows($s['top_parks'] ?? [], static fn (array $r): array => [
                'park_id' => (int) $r['park_id'], 'park_name' => (string) $r['park_name'], 'kingdom_name' => (string) $r['kingdom_name'], 'sign_in_count' => (int) $r['sign_in_count'],
            ]),
        ];
    }

    /** @param array<mixed> $s @return array<string,mixed> */
    private static function players(array $s): array
    {
        $ten = (array) ($s['ten_year'] ?? []);
        $year = static fn (string $key): \Closure => static fn (array $r): array => ['year' => (int) $r['year'], 'count' => (int) $r[$key]];

        return [
            'all' => self::stats($s, (int) ($s['total_players'] ?? 0), false),
            'regular' => self::stats((array) ($s['normal_players'] ?? []), (int) ($s['normal_players']['count'] ?? 0), false),
            'trend_by_year' => self::rows($s['trend_by_year'] ?? [], $year('sign_ins')),
            'trend_regular_by_year' => self::rows($s['trend_normal_by_year'] ?? [], $year('normal_players')),
            'ten_year' => self::stats($ten, (int) ($ten['total_players'] ?? 0), true),
            'ten_year_regular' => self::stats((array) ($ten['normal_players'] ?? []), (int) ($ten['normal_players']['count'] ?? 0), true),
        ];
    }

    /** @param array<mixed> $s @return array<string,mixed> */
    private static function stats(array $s, int $players, bool $lifespan): array
    {
        return [
            'players' => $players,
            'total_sign_ins' => (int) ($s['total_sign_ins'] ?? 0),
            'avg_sign_ins' => (float) ($s['avg_sign_ins'] ?? 0),
            'std_dev_sign_ins' => (float) ($s['std_dev_sign_ins'] ?? 0),
            'min_sign_ins' => (int) ($s['min_sign_ins'] ?? 0),
            'max_sign_ins' => (int) ($s['max_sign_ins'] ?? 0),
            'avg_credits' => (float) ($s['avg_credits'] ?? 0),
            'avg_credits_per_week' => (float) ($s['avg_credits_per_week'] ?? 0),
            'avg_lifespan_years' => $lifespan ? self::num($s['avg_lifespan_years'] ?? null) : null,
        ];
    }

    /** @param mixed $list @param callable(array):array $map @return list<array<string,mixed>> */
    private static function rows(mixed $list, callable $map): array
    {
        return array_values(array_map($map, array_values(array_filter((array) $list, 'is_array'))));
    }

    private static function num(mixed $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    private static function whole(mixed $v): ?int
    {
        return is_numeric($v) ? (int) $v : null;
    }
}
