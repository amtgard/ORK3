<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\AdminSupport as Adm;
use Ork\Api\V2\Support\ReportSupport as RS;
use Ork\Api\V2\Support\Values;

/**
 * Admin usage reads (catalog section 19, R-21.1): v2 call counters, the per-key view, the older v1 tally and the
 * community-app versions. Every route is policy `admin` on scope `admin:read` (G-17: a key without `admin:read` never
 * reaches the handler). Nothing here shows a key hash or secret: keys are named by their public 12-character prefix.
 */
final class AdminUsageResource
{
    private const DEFAULT_GROUPS = 20;
    private const MAX_VERSIONS = 200;

    private const SECURITY = [['orkKey' => [], 'bearer' => []]];

    #[OA\Get(
        path: '/v2/admin/api-usage',
        operationId: 'getAdminApiUsage',
        summary: 'Get v2 API usage over a window',
        description: 'Returns how much the v2 API was used between two UTC days: the totals (calls, errors, rate-limited calls, timing bands), '
            . 'then the busiest endpoints, client labels and application keys. Keys are named by their public prefix; hashes and secrets are never shown. '
            . 'The window is `from` to `to`, at most 366 days, and defaults to the year ending today. For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First UTC day counted, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last UTC day counted, YYYY-MM-DD. Default today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'api_version', in: 'query', required: false, description: 'Count only this API version.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 9, example: 2)),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most rows in each of the endpoint, client and key lists.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20, example: 20)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The usage.', content: new OA\JsonContent(ref: '#/components/schemas/AdminApiUsageEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5]
    )]
    public function usage(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$from, $to] = RS::range($q, false);
        $limit = (int) ($q['limit'] ?? self::DEFAULT_GROUPS);
        $filters = ['from' => $from, 'to' => $to];
        $version = Values::id($q['api_version'] ?? null);
        if ($version !== null) {
            $filters['api_version'] = $version;
        }
        $usage = $ctx->domain(\ApiUsage::class);
        $keys = [];
        foreach ($usage->usage_by_key($filters, $limit) as $row) {
            $label = Adm::keyLabel($ctx, (int) $row['api_key_id']);
            $keys[] = ['key_prefix' => $label['prefix'], 'key_name' => $label['name'], 'usage' => self::totals($row)];
        }

        return Result::ok([
            'from' => $from,
            'to' => $to,
            'api_version' => $version,
            'totals' => self::totals($usage->usage_summary($filters)),
            'endpoints' => array_map(static fn (array $r): array => ['endpoint' => (string) $r['endpoint'], 'usage' => self::totals($r)], $usage->usage_by_endpoint($filters, $limit)),
            'clients' => array_map(static fn (array $r): array => ['client' => (string) $r['client'], 'usage' => self::totals($r)], $usage->usage_by_client($filters, $limit)),
            'keys' => $keys,
        ], 'AdminApiUsage', Subject::none());
    }

    #[OA\Get(
        path: '/v2/admin/api-usage/keys/{key_prefix}',
        operationId: 'getAdminApiUsageKey',
        summary: 'Get v2 API usage of one key',
        description: 'Returns the usage of one application key over a UTC window: the key\'s public details (prefix, name, type, environment, status), '
            . 'its totals, and the endpoints and client labels it was used for. The key is named by its 12-character public prefix; hashes and secrets are never shown. '
            . 'The window is `from` to `to`, at most 366 days, and defaults to the year ending today. For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KeyPrefix'),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First UTC day counted, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last UTC day counted, YYYY-MM-DD. Default today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, description: 'Most rows in each of the endpoint and client lists.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20, example: 20)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The key\'s usage.', content: new OA\JsonContent(ref: '#/components/schemas/AdminApiUsageKeyEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5]
    )]
    public function usageKey(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $key = Adm::keyByPrefix($ctx, (string) $request->params['key_prefix']);
        [$from, $to] = RS::range($q, false);
        $limit = (int) ($q['limit'] ?? self::DEFAULT_GROUPS);
        $filters = ['from' => $from, 'to' => $to, 'key_id' => $key['api_key_id']];
        $usage = $ctx->domain(\ApiUsage::class);

        return Result::ok([
            'key_prefix' => $key['key_prefix'],
            'name' => $key['name'],
            'key_type' => $key['key_type'],
            'environment' => $key['environment'],
            'status' => $key['status'],
            'from' => $from,
            'to' => $to,
            'totals' => self::totals($usage->usage_summary($filters)),
            'endpoints' => array_map(static fn (array $r): array => ['endpoint' => (string) $r['endpoint'], 'usage' => self::totals($r)], $usage->usage_by_endpoint($filters, $limit)),
            'clients' => array_map(static fn (array $r): array => ['client' => (string) $r['client'], 'usage' => self::totals($r)], $usage->usage_by_client($filters, $limit)),
        ], 'AdminApiUsageKey', Subject::none());
    }

    #[OA\Get(
        path: '/v2/admin/api-usage/v1',
        operationId: 'getAdminApiUsageV1',
        summary: 'Get usage of the older JSON service (v1)',
        description: 'Returns how much the older JSON service (v1) was called over the last `days` days: the busiest clients (at most 15) and the endpoints '
            . 'that cost the most total time (at most 10). Aggregate counts only, no player or key identity. The counters come from the v1 tally, not from the v2 usage counters of `/admin/api-usage`. '
            . 'The domain keeps the answer for 30 minutes. For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(name: 'days', in: 'query', required: false, description: 'How many days back to sum.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 90, default: 7, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The v1 usage.', content: new OA\JsonContent(ref: '#/components/schemas/AdminApiUsageV1Envelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5, 'ork-replaces' => ['Report/GetApiUsage']]
    )]
    public function usageV1(Request $request, Context $ctx): Result
    {
        $days = max(1, min(90, (int) ($request->input['query']['days'] ?? 7)));
        $r = (array) $ctx->domain(\Report::class)->GetApiUsage($days);

        return Result::ok([
            'days' => $days,
            'clients' => array_map(static fn (array $c): array => [
                'client' => (string) $c['Client'],
                'calls' => (int) $c['Calls'],
                'endpoints' => (int) $c['Endpoints'],
                'total_ms' => (int) $c['TotalMs'],
            ], array_values((array) ($r['Clients'] ?? []))),
            'endpoints' => array_map(static fn (array $e): array => [
                'endpoint' => (string) $e['Endpoint'],
                'calls' => (int) $e['Calls'],
                'total_ms' => (int) $e['TotalMs'],
                'avg_ms' => (float) $e['AvgMs'],
            ], array_values((array) ($r['Endpoints'] ?? []))),
        ], 'AdminApiUsageV1', Subject::none());
    }

    #[OA\Get(
        path: '/v2/admin/app-versions',
        operationId: 'listAdminAppVersions',
        summary: 'List community-app versions in use',
        description: 'Returns, for each community-app version string (mORK and jsork builds) that has unexpired sessions, how many sessions and how many distinct players use it, '
            . 'busiest first. This is the rollout picture for app developers; counts only, no player is named. At most 200 versions: `meta.truncated` says when more existed. '
            . 'The domain keeps the answer for 30 minutes. For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        responses: [
            new OA\Response(response: 200, description: 'The versions.', content: new OA\JsonContent(ref: '#/components/schemas/AdminAppVersionListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: [
            'ork-scope' => 'admin:read',
            'ork-policy' => ['name' => 'admin'],
            'ork-cost' => 5,
            'ork-replaces' => ['Report/GetCommunityAppVersions'],
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when more than 200 versions had sessions and the list was cut.', 'example' => false]],
        ]
    )]
    public function appVersions(Request $request, Context $ctx): Result
    {
        $rows = array_values((array) $ctx->domain(\Report::class)->GetCommunityAppVersions());
        $truncated = count($rows) > self::MAX_VERSIONS;
        $items = array_map(static fn (array $r): array => [
            'client' => (string) $r['Client'],
            'sessions' => (int) $r['Sessions'],
            'players' => (int) $r['Players'],
        ], $truncated ? array_slice($rows, 0, self::MAX_VERSIONS) : $rows);

        return Result::collection($items, 'AdminAppVersion', null, static fn (): Subject => Subject::none(), ['count' => count($items), 'truncated' => $truncated]);
    }

    /**
     * One row of ApiUsage counters as AdminApiUsageTotals.
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function totals(array $r): array
    {
        $b = (array) ($r['buckets'] ?? []);

        return [
            'calls' => (int) $r['calls'],
            'errors_4xx' => (int) $r['errors_4xx'],
            'errors_5xx' => (int) $r['errors_5xx'],
            'limited_429' => (int) $r['limited_429'],
            'total_ms' => (int) $r['ms_total'],
            'max_ms' => (int) $r['ms_max'],
            'avg_ms' => (float) $r['avg_ms'],
            'buckets' => [
                'lt100' => (int) ($b['lt100'] ?? 0),
                'lt300' => (int) ($b['lt300'] ?? 0),
                'lt1000' => (int) ($b['lt1000'] ?? 0),
                'lt3000' => (int) ($b['lt3000'] ?? 0),
                'ge3000' => (int) ($b['ge3000'] ?? 0),
            ],
        ];
    }
}
