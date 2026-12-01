<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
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
            . 'Credentials are redacted before they are stored and again in this answer; keys are named by prefix, never by hash. '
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
}
