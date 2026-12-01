<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\AdminReleaseMapping;
use Ork\Api\V2\Support\AdminSupport as Adm;
use Ork\Api\V2\Support\ReportSupport as RS;
use Ork\Api\V2\Support\Values;

/**
 * Admin reads, part 1 (catalog section 19, R-21.1 and R-21.2): the v2 API audit log, the danger audit log and its
 * method list, the dashboard stats and release utilization. Policy `admin` on scope `admin:read` everywhere.
 */
final class AdminReadResource
{
    private const SECURITY = [['orkKey' => [], 'bearer' => []]];

    #[OA\Get(
        path: '/v2/admin/api-audit',
        operationId: 'listAdminApiAudit',
        summary: 'List the v2 API audit log',
        description: 'Returns audit rows the v2 API wrote (writes, sensitive reads, key and session events), newest first, one page at a time with `cursor`. '
            . 'Filter by event name, key (its 12-character public prefix), the player the call acted as, request id, or a UTC day range. '
            . 'Redaction is best effort over legacy text: before they are stored and again in this answer, any JSON key whose name contains token, secret, password, salt, hash, session, cookie, csrf, authorization, otp or pin is replaced by [redacted], as are text values that start with ork_sk_ or ork_pk_ or hold a 32 to 64 character hex run inside a URL or query string. Keys are named by prefix, never by hash. '
            . 'The caller address is shown (shortened after 90 days). For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(name: 'event', in: 'query', required: false, description: 'Only rows of this event name.', schema: new OA\Schema(type: 'string', maxLength: 40, example: 'request.write')),
            new OA\Parameter(name: 'key_prefix', in: 'query', required: false, description: 'Only rows made with the key of this 12-character public prefix.', schema: new OA\Schema(type: 'string', maxLength: 12, minLength: 12, pattern: '^[A-Za-z0-9]{12}$', example: 'a1B2c3D4e5F6')),
            new OA\Parameter(name: 'actor_player_id', in: 'query', required: false, description: 'Only rows made on behalf of this player.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 4412)),
            new OA\Parameter(name: 'request_id', in: 'query', required: false, description: 'Only rows of this request id.', schema: new OA\Schema(type: 'string', maxLength: 26, example: '01JD5K3Q8M7Z0W2X4B6N8P1R3T')),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First UTC day, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last UTC day, YYYY-MM-DD.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of audit rows.', content: new OA\JsonContent(ref: '#/components/schemas/AdminApiAuditEventListEnvelope')),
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
    public function apiAudit(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $limit = (int) ($q['limit'] ?? 50);
        $from = Values::date($q['from'] ?? null);
        $to = Values::date($q['to'] ?? null);
        if (isset($q['from']) && $from === null) {
            throw RS::invalid('from', '`from` must be a real date (YYYY-MM-DD).', 'format');
        }
        if (isset($q['to']) && $to === null) {
            throw RS::invalid('to', '`to` must be a real date (YYYY-MM-DD).', 'format');
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw RS::invalid('from', '`from` must not be after `to`.', 'range');
        }
        $prefix = Values::text($q['key_prefix'] ?? null);
        $keyId = $prefix === null ? null : Adm::keyByPrefix($ctx, $prefix)['api_key_id'];
        $filters = [
            'event' => Values::text($q['event'] ?? null),
            'key_prefix' => $prefix,
            'actor_player_id' => Values::id($q['actor_player_id'] ?? null),
            'request_id' => Values::text($q['request_id'] ?? null),
            'from' => $from,
            'to' => $to,
        ];
        $before = isset($q['cursor']) ? Adm::cursorId((string) $q['cursor'], 'listAdminApiAudit', $filters) : 0;
        $domain = array_filter([
            'event' => $filters['event'],
            'key_id' => $keyId,
            'actor_id' => $filters['actor_player_id'],
            'request_id' => $filters['request_id'],
            'from' => $from,
            'to' => $to,
        ], static fn ($v): bool => $v !== null);
        // One row more than asked: it only says whether another page exists; the cursor is built from the last row returned.
        $rows = $ctx->domain(\ApiAudit::class)->list_events($domain, $limit + 1, $before);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $items = array_map(static fn (array $r): array => [
            'api_audit_id' => (int) $r['api_audit_id'],
            'created_at' => Adm::utc($r['created_at']),
            'event' => (string) $r['event'],
            'key_prefix' => Adm::keyLabel($ctx, (int) $r['api_key_id'])['prefix'],
            'actor_player_id' => Values::id($r['actor_mundane_id']),
            'operation' => Values::text($r['operation']),
            'target' => Values::text($r['target']),
            'status' => (int) $r['status'],
            'request_id' => Values::text($r['request_id']),
            'ip' => Values::text($r['ip']),
            'detail' => Adm::redactedJson(json_encode($r['detail'])),
        ], $rows);
        $last = $items === [] ? null : $items[count($items) - 1]['api_audit_id'];
        $next = $more && $last !== null ? Cursor::encode(['id' => $last], 'listAdminApiAudit', $filters) : null;

        return Result::collection($items, 'AdminApiAuditEvent', $next, static fn (): Subject => Subject::none());
    }

    #[OA\Get(
        path: '/v2/admin/audit-log',
        operationId: 'listAdminAuditLog',
        summary: 'List the danger audit log',
        description: 'Returns the danger audit log, newest first: each sensitive change made through the website or the JSON service, who made it, and the record before and after. '
            . 'Filter by a day range (`from` to `to`, at most 366 days; default the last 7 days), method name, the player who made the change, or one record (`entity_type` with `entity_id`). '
            . 'Pages are by position, so pass the same filters and the same `limit` with `cursor`; a change made between two page requests can shift a row to the neighbouring page. '
            . 'Redaction is best effort over legacy text: any JSON key whose name contains token, secret, password, salt, hash, session, cookie, csrf, authorization, otp or pin is replaced by [redacted], as are text values that start with ork_sk_ or ork_pk_ or hold a 32 to 64 character hex run inside a URL or query string. Each JSON text is cut at 8000 characters. For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'First day, YYYY-MM-DD. Default six days before `to`.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-24')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Last day, YYYY-MM-DD. Default today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'method', in: 'query', required: false, description: 'Only changes made by this method, as listed by `/admin/audit-log/methods`. An unknown name matches nothing.', schema: new OA\Schema(type: 'string', maxLength: 100, example: 'Player/SetBan')),
            new OA\Parameter(name: 'by_player_id', in: 'query', required: false, description: 'Only changes made by this player.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 77)),
            new OA\Parameter(name: 'entity_id', in: 'query', required: false, description: 'Only changes to the record with this id; name its kind with `entity_type`.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 4412)),
            new OA\Parameter(name: 'entity_type', in: 'query', required: false, description: 'The kind of record `entity_id` names. Needs `entity_id`.', schema: new OA\Schema(type: 'string', enum: ['player', 'park', 'kingdom', 'event', 'unit'], example: 'player')),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of audit rows.', content: new OA\JsonContent(ref: '#/components/schemas/AdminAuditLogEntryListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5]
    )]
    public function auditLog(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $limit = (int) ($q['limit'] ?? 50);
        $to = isset($q['to']) ? (string) $q['to'] : date('Y-m-d');
        $from = isset($q['from']) ? (string) $q['from'] : date('Y-m-d', (int) strtotime($to . ' -6 days'));
        [$from, $to] = RS::range(['from' => $from, 'to' => $to], true);
        $type = isset($q['entity_type']) ? (string) $q['entity_type'] : null;
        $entityId = Values::id($q['entity_id'] ?? null);
        if ($type !== null && $entityId === null) {
            throw RS::invalid('entity_type', '`entity_type` needs `entity_id`.', 'required');
        }
        $method = Values::text($q['method'] ?? null);
        $byPlayer = Values::id($q['by_player_id'] ?? null);
        $filters = ['from' => $from, 'to' => $to, 'method' => $method, 'by_player_id' => $byPlayer, 'entity_id' => $entityId, 'entity_type' => $type, 'limit' => $limit];
        $offset = 0;
        if (isset($q['cursor'])) {
            $offset = Adm::cursorOffset((string) $q['cursor'], 'listAdminAuditLog', $filters);
            if ($offset % $limit !== 0) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Cursor does not match this request.');
            }
        }
        // The method name is free text, bound in the legacy class only after DangerAudit::ListAuditLog checks it with
        // `in_array($methodFilter, $allowedMethods, true)` against the distinct method_call values (an unknown name
        // becomes `AND 1=0`); the entity type is one of five fixed words, the rest are integers or validated dates.
        $r = $ctx->domain(\Dangeraudit::class)->ListAuditLog(array_filter([
            'Start' => $from,
            'End' => $to,
            'MethodCall' => $method,
            'ByWhomId' => $byPlayer,
            'EntityId' => $entityId,
            'EntityType' => $type === null ? null : ucfirst($type),
            'Page' => intdiv($offset, $limit) + 1,
            'PerPage' => $limit,
        ], static fn ($v): bool => $v !== null));
        $items = array_map(static fn (array $row): array => [
            'danger_audit_id' => (int) $row['Id'],
            'method_call' => (string) $row['MethodCall'],
            'entity' => Values::text($row['Entity']),
            'entity_id' => Values::id($row['EntityId']),
            'by_player_id' => Values::id($row['ByWhomId']),
            'by_persona' => Values::text($row['ByWhomPersona']),
            'modified_at' => Values::dateTime($row['ModifiedAt']),
            'parameters' => Adm::redactedJson($row['Parameters']),
            'prior_state' => Adm::redactedJson($row['PriorState']),
            'post_state' => Adm::redactedJson($row['PostState']),
        ], array_values((array) $r['rows']));
        $next = $offset + $limit < (int) $r['total'] ? Cursor::encode(['offset' => $offset + $limit], 'listAdminAuditLog', $filters) : null;

        return Result::collection($items, 'AdminAuditLogEntry', $next, static fn (): Subject => Subject::none());
    }

    #[OA\Get(
        path: '/v2/admin/audit-log/methods',
        operationId: 'listAdminAuditLogMethods',
        summary: 'List the methods in the danger audit log',
        description: 'Returns the distinct method names that have at least one row in the danger audit log, alphabetically, one page at a time with `cursor`. '
            . 'Use a name as the `method` filter of `/admin/audit-log`. The list is shared and kept for ten minutes. For admins only (a key needs the `admin:read` scope). Charged 5.',
        tags: ['Admin'],
        security: self::SECURITY,
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of method names.', content: new OA\JsonContent(ref: '#/components/schemas/AdminAuditMethodListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 5]
    )]
    public function auditMethods(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $limit = (int) ($q['limit'] ?? 50);
        $offset = isset($q['cursor']) ? Adm::cursorOffset((string) $q['cursor'], 'listAdminAuditLogMethods', []) : 0;
        $all = RS::runObject($ctx, [], 600, static fn (): array => ['methods' => array_values(array_filter(array_map('strval', $ctx->domain(\Dangeraudit::class)->ListAuditMethods()), static fn (string $m): bool => $m !== ''))])['methods'];
        $page = array_slice($all, $offset, $limit);
        $next = $offset + $limit < count($all) ? Cursor::encode(['offset' => $offset + $limit], 'listAdminAuditLogMethods', []) : null;

        return Result::collection(array_map(static fn (string $m): array => ['method_call' => $m], $page), 'AdminAuditMethod', $next, static fn (): Subject => Subject::none());
    }

    #[OA\Get(
        path: '/v2/admin/dashboard-stats',
        operationId: 'getAdminDashboardStats',
        summary: 'Get the admin dashboard figures',
        description: 'Returns the figures behind the admin dashboard: year-over-year counts of awards, sign-ins, players and recommendations, and the prior-period attendance of each kingdom. '
            . 'The counts scan a year or two of attendance, so the answer is computed once and kept for an hour (`as_of` says when). Charged 25. '
            . 'Needs a signed-in admin session (a Bearer token), because the figures are computed under that admin\'s authority; a key that acts as its owner without a session is refused. '
            . 'For admins only (a key needs the `admin:read` scope).',
        tags: ['Admin'],
        security: self::SECURITY,
        responses: [
            new OA\Response(response: 200, description: 'The dashboard figures.', content: new OA\JsonContent(ref: '#/components/schemas/AdminDashboardStatsEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 25]
    )]
    public function dashboardStats(Request $request, Context $ctx): Result
    {
        // GetAdminDashboardStats checks global-admin AUTH_CREATE for the Token it is given. The route policy has already
        // admitted only an admin, so the cached figures are the same for every caller; the token is read here, outside
        // the cached closure, and only to satisfy that check on a miss.
        $token = $ctx->token();
        if ($token === '') {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', 'The dashboard figures need a signed-in admin session (a Bearer token).');
        }
        $data = RS::runObject($ctx, [], 3600, function () use ($ctx, $token): array {
            $r = (array) $ctx->domain(\Report::class)->GetAdminDashboardStats($token);
            if (isset($r['Status'])) {
                DomainResult::flat($r)->orThrow();
                throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
            }
            $t = (array) ($r['TrendStats'] ?? []);
            $counts = static function (mixed $m): array {
                $out = [];
                foreach ((array) $m as $kingdom => $n) {
                    $out[] = ['kingdom_id' => (int) $kingdom, 'count' => (int) $n];
                }
                usort($out, static fn (array $a, array $b): int => $a['kingdom_id'] <=> $b['kingdom_id']);

                return $out;
            };

            return [
                'trend' => [
                    'awards_year_to_date' => (int) ($t['awards_cur'] ?? 0),
                    'awards_prior_year_to_date' => (int) ($t['awards_prev'] ?? 0),
                    'attendance_year_to_date' => (int) ($t['att_cur'] ?? 0),
                    'attendance_prior_year_to_date' => (int) ($t['att_prev'] ?? 0),
                    'players_last_12_months' => (int) ($t['players_cur'] ?? 0),
                    'players_prior_12_months' => (int) ($t['players_prev'] ?? 0),
                    'recommendations_year_to_date' => (int) ($t['recs_cur'] ?? 0),
                    'recommendations_prior_year_to_date' => (int) ($t['recs_prev'] ?? 0),
                ],
                'prior_weekly' => $counts($r['PrevWeekly'] ?? []),
                'prior_monthly' => $counts($r['PrevMonthly'] ?? []),
                'as_of' => gmdate('Y-m-d\TH:i:s\Z', (int) ($r['AsOf'] ?? time())),
            ];
        });

        return Result::ok($data, 'AdminDashboardStats', Subject::none());
    }

    #[OA\Get(
        path: '/v2/admin/release-utilization',
        operationId: 'getAdminReleaseUtilization',
        summary: 'Get adoption of recent ORK releases',
        description: 'Returns how much each feature of the recent ORK releases is used: newest release first, each feature with headline numbers, charts and example links, '
            . 'and the denominators the percentages use. The figures are expensive to compute, so they are computed once and kept for an hour (`generated_at` says when). '
            . 'Charged 25. For admins only (a key needs the `admin:read` scope).',
        tags: ['Admin'],
        security: self::SECURITY,
        responses: [
            new OA\Response(response: 200, description: 'The release utilization.', content: new OA\JsonContent(ref: '#/components/schemas/AdminReleaseUtilizationEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'admin:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 25, 'ork-replaces' => ['Report/ReleaseFeatureUtilization']]
    )]
    public function releaseUtilization(Request $request, Context $ctx): Result
    {
        $data = RS::runObject($ctx, [], 3600, static fn (): array => AdminReleaseMapping::map((array) $ctx->domain(\Report::class)->ReleaseFeatureUtilization()));

        return Result::ok($data, 'AdminReleaseUtilization', Subject::none());
    }
}
