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
use Ork\Api\V2\Support\ExplorerSupport as ES;

/**
 * Award Explorer (catalog section 13, R-20.2): the registry and a query, one row per award grant. Award data is public,
 * but the explorer is members-only on the website (`AwardExplorer::Authorize`: a crawler would walk 397k rows through
 * it), so a signed-in caller is required; there is no scope and no officer-only data. No export (P2-24).
 *
 * Limits as the Population Explorer: the domain's single-flight lock (429 with `Retry-After`), 10 s statement timeout
 * (503 `timeout`) and 5000-row page cap, plus the site-wide explorer semaphore (503 `busy`) and the per-caller daily
 * allowance shared with the Population Explorer (P2-01d).
 *
 * The one free-text input, `search`, reaches the domain's `_searchClause`, which whitelists it before it is used:
 * `preg_replace('/[^\p{L}\p{N} \'\-\.]/u', '', $search)`, capped at 64 characters, then `str_replace("'", "''", $s)`
 * (`class.AwardExplorer.php`, `_searchClause`).
 */
final class ExplorersAwardsResource
{
    private const REGISTRY_TTL = 600;
    /** Column types (the domain's column definitions carry none); any other column is text. */
    private const TYPES = ['date' => 'date', 'entered_at' => 'date', 'rank' => 'number', 'revoked' => 'bool'];

    #[OA\Get(
        path: '/v2/reports/awards/registry',
        operationId: 'getReportsAwardsRegistry',
        summary: 'Get the Award Explorer criteria, columns and options',
        description: 'Returns what an Award Explorer filter may use: the criteria with their operators and notes, the columns (with the defaults), and the named '
            . 'catalog awards (with their picker group), kingdoms, parks and peerage classes. For any signed-in caller. Cached on the server for 10 minutes.',
        tags: ['Explorers'],
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The registry.', content: new OA\JsonContent(ref: '#/components/schemas/ExplorerRegistryEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'explorers:run', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function awardsRegistry(Request $request, Context $ctx): Result
    {
        $data = $ctx->cached([], self::REGISTRY_TTL, static function () use ($ctx): array {
            $reg = (array) $ctx->domain(\AwardExplorer::class)->Registry();
            $criteria = [];
            foreach ((array) ($reg['criteria'] ?? []) as $key => $d) {
                $criteria[] = ES::criterion((string) $key, (array) $d, false);
            }
            $options = [];
            $opts = (array) ($reg['options'] ?? []);
            foreach (['award', 'kingdom', 'park', 'peerage'] as $set) {
                foreach ((array) ($opts[$set] ?? []) as $o) {
                    $award = $set === 'award';
                    $options[] = ES::option($set, (string) $o['id'], (string) $o['name'], null, $award ? (string) ($o['group'] ?? '') : null, $award ? !empty($o['ladder']) : null);
                }
            }
            if ($criteria === [] || $options === []) {
                // A failed option read degrades to empty lists in the domain: answer, but never cache it.
                throw new Problem(503, ErrorCodes::UNAVAILABLE, 'Award options unavailable', 'The award lists could not be read; retry shortly.', [], ['Retry-After' => '30']);
            }

            return ['explorer' => 'awards', 'scope_type' => null, 'scope_id' => null, 'officer' => false, 'criteria' => $criteria, 'columns' => self::columns($reg), 'options' => $options];
        });

        return Result::ok($data, 'ExplorerRegistry', Subject::none());
    }

    #[OA\Post(
        path: '/v2/reports/awards/query',
        operationId: 'queryReportsAwards',
        summary: 'Run an Award Explorer query',
        description: 'Returns one page of award grants matching the filter, newest first (grants with no recorded date last), one row per grant with the columns asked for. '
            . 'Revoked grants and grants stripped from a player are left out unless asked for. Pages by `limit` (at most 5000) and `offset`: `truncated` and `next_offset` '
            . 'say when more follow; `total` is counted only with `with_total`. For any signed-in caller. Charged 25 and counted against the per-caller daily explorer '
            . 'allowance (300 a day, shared with the Population Explorer; 429 when spent). One run per caller at a time (429 with `Retry-After`); each database statement is limited to 10 seconds '
            . '(503 `timeout`); 503 `busy` when every explorer slot of the site is in use. Recorded in the audit log.',
        tags: ['Explorers'],
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ExplorerAwardQuery')),
        responses: [
            new OA\Response(response: 200, description: 'The matching grants.', content: new OA\JsonContent(ref: '#/components/schemas/ExplorerResultEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'explorers:run', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 25]
    )]
    public function awardsQuery(Request $request, Context $ctx): Result
    {
        $b = $request->input['body'];
        $built = ES::tree(array_values((array) ($b['criteria'] ?? [])));
        $limit = (int) ($b['limit'] ?? 200);
        $offset = (int) ($b['offset'] ?? 0);
        // The column labels come from the domain's registry; they change only with a deploy (the cache key carries the build).
        $labels = $ctx->cached(['columns' => 'awards'], 3600, static fn (): array => self::columns((array) $ctx->domain(\AwardExplorer::class)->Registry()));
        ES::charge($ctx);
        $r = ES::guard($ctx, fn (): array => (array) $ctx->domain(\AwardExplorer::class)->Run([
            'Token' => $ctx->token(),
            'Tree' => $built['tree'],
            'Columns' => array_values((array) ($b['columns'] ?? [])),
            'Search' => (string) ($b['search'] ?? ''),
            'IncludeRevoked' => !empty($b['include_revoked']),
            'IncludeStripped' => !empty($b['include_stripped']),
            'Limit' => $limit,
            'Offset' => $offset,
            'WithTotal' => !empty($b['with_total']),
        ]));
        if (!ES::ok($r)) {
            throw ES::failure($r, $built['paths']);
        }
        $byKey = array_column($labels, null, 'key');
        $columns = [];
        foreach ((array) ($r['Columns'] ?? []) as $key) {
            $columns[] = ['key' => (string) $key, 'label' => (string) ($byKey[$key]['label'] ?? $key), 'type' => self::TYPES[$key] ?? 'text'];
        }
        $rows = [];
        foreach ((array) ($r['Rows'] ?? []) as $row) {
            $cells = [];
            foreach ($columns as $c) {
                $cells[] = ES::cell($row[$c['key']] ?? null, $c['type']);
            }
            $player = (int) ($row['recipient_id'] ?? 0);
            $rows[] = ['player_id' => $player > 0 ? $player : null, 'player_award_id' => (int) $row['AwardsId'], 'cells' => $cells];
        }
        $more = !empty($r['HasMore']);

        return Result::ok([
            'columns' => $columns,
            'rows' => $rows,
            'total' => isset($r['Total']) ? (int) $r['Total'] : null,
            'scope_total' => null,
            'truncated' => $more,
            'next_offset' => $more ? $offset + count($rows) : null,
            'elapsed_ms' => (int) ($r['ElapsedMs'] ?? 0),
        ], 'ExplorerResult', Subject::none());
    }

    /** @param array<string,mixed> $reg @return list<array<string,mixed>> */
    private static function columns(array $reg): array
    {
        $out = [];
        foreach ((array) ($reg['columns'] ?? []) as $key => $d) {
            $out[] = ['key' => (string) $key, 'label' => (string) $d['label'], 'group' => (string) $d['group'], 'type' => self::TYPES[$key] ?? 'text', 'default' => !empty($d['default'])];
        }

        return $out;
    }
}
