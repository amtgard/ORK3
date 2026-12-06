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
use Ork\Api\V2\Support\Exists;

/**
 * Population Explorer (catalog section 13, R-20.1): the registry, a query and the .xlsx export. Any signed-in caller
 * may explore any kingdom or park (website parity, `PopulationExplorer::AuthorizeScope`); the scope clause is the
 * domain's and wraps the whole filter, so no filter widens it.
 *
 * Officer data (P2-14): the domain restricts only the `suspended` and `banned` criteria. Dues and waiver status are
 * officer data in the catalog, so `dues_paid`, `dues_through` and `waivered` are refused here as criteria (a filter is
 * an oracle) and as columns unless the caller is an officer of the scope (`PopulationExplorer::IsScopeOfficer`), and
 * the registry leaves them out for everyone else.
 *
 * Limits: the domain's single-flight lock (one run per caller; a second is 429 with `Retry-After`), 10 s statement
 * timeout (503 `timeout`) and 5000-row cap are kept; the site-wide explorer semaphore (4 slots, 503 `busy`) and the
 * per-caller daily allowance (`Limits::EXPLORER_PER_ACTOR_DAY`, shared by query and export) are added (P2-01).
 */
final class ExplorersResource
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private const REGISTRY_TTL = 300;

    #[OA\Get(
        path: '/v2/reports/population/registry',
        operationId: 'getReportsPopulationRegistry',
        summary: 'Get the Population Explorer criteria, columns and options for a scope',
        description: 'Returns what a Population Explorer filter may use in one kingdom or park: the criteria with their operators and notes, '
            . 'the columns, and the named classes, awards, parks and kingdoms (with the scope\'s ladder ranks). For any signed-in caller. '
            . 'The officer-only criteria and columns (dues, waiver, suspended, banned) are listed only to officers of the scope and ORK admins (`officer`). '
            . 'Cached on the server for 5 minutes. Any existing kingdom or park may be named, not only the caller\'s own; only the officer-only data is gated.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'Whether `scope_id` is a kingdom or a park.', schema: new OA\Schema(type: 'string', enum: ['kingdom', 'park'], example: 'park')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: true, description: 'The kingdom or park id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The registry.', content: new OA\JsonContent(ref: '#/components/schemas/ExplorerRegistryEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'explorers:run', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function populationRegistry(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        [$type, $id] = $this->scope((string) $q['scope_type'], (int) $q['scope_id'], $ctx);
        $officer = $this->isOfficer($ctx, $type, $id);
        $data = $ctx->cached(['scope_type' => $type, 'scope_id' => $id, 'officer' => $officer], self::REGISTRY_TTL, function () use ($ctx, $type, $id, $officer): array {
            try {
                $reg = (array) $ctx->domain(\PopulationExplorer::class)->PublicRegistry(ucfirst($type), $id, $officer);
            } catch (\RuntimeException $e) {
                error_log('ORK API population registry: ' . $e->getMessage());
                throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
            }

            return self::mapRegistry($reg, $type, $id, $officer);
        });

        return Result::ok($data, 'ExplorerRegistry', Subject::none());
    }

    #[OA\Post(
        path: '/v2/reports/population/query',
        operationId: 'queryReportsPopulation',
        summary: 'Run a Population Explorer query',
        description: 'Returns the players of one kingdom or park that match the filter, one row per player sorted by persona, with the columns asked for '
            . '(at most 5000 rows: `truncated`; `total` counts every match and `scope_total` every player in the scope). For any signed-in caller; '
            . 'dues, waiver, suspended and banned rules and columns are refused (422 `restricted`) unless the caller is an officer of the scope. '
            . 'Charged 25 and counted against a per-caller daily allowance shared with the export (300 a day; 429 when spent). One run per caller at a time: '
            . 'a second while the first is running is 429 with `Retry-After`. Each database statement is limited to 10 seconds (503 `timeout`); when every explorer slot '
            . 'of the site is busy the answer is 503 `busy`. Recorded in the audit log. Any existing kingdom or park may be named, not only the caller\'s own; only the officer-only data is gated.',
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ExplorerQuery')),
        responses: [
            new OA\Response(response: 200, description: 'The matching players.', content: new OA\JsonContent(ref: '#/components/schemas/ExplorerResultEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'explorers:run', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 25]
    )]
    public function populationQuery(Request $request, Context $ctx): Result
    {
        [$domainRequest, $paths] = $this->prepare($request, $ctx);
        $r = ES::guard($ctx, fn (): array => (array) $ctx->domain(\PopulationExplorer::class)->Run($domainRequest));
        if (!ES::ok($r)) {
            throw ES::failure($r, $paths);
        }

        return Result::ok(self::mapResult($r), 'ExplorerResult', Subject::none());
    }

    #[OA\Post(
        path: '/v2/reports/population/exports',
        operationId: 'createReportsPopulationExport',
        summary: 'Export a Population Explorer query as a spreadsheet',
        description: 'Runs the same query as `queryReportsPopulation` and streams the result as an .xlsx file (the website\'s export: one sheet, the column labels as a header row, '
            . 'flags as Yes/No, a closing note when the 5000-row cap cut it). Same access, refusals and limits as the query, and the same daily allowance. '
            . 'Text cells are written as text, so nothing in them is evaluated as a formula. Recorded in the audit log.',
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ExplorerQuery')),
        responses: [
            new OA\Response(response: 200, description: 'The spreadsheet.', content: new OA\MediaType(mediaType: self::XLSX, schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'explorers:run', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 25, 'ork-stream' => true]
    )]
    public function populationExport(Request $request, Context $ctx): Result
    {
        [$domainRequest, $paths] = $this->prepare($request, $ctx);
        $r = ES::guard($ctx, fn (): array => (array) $ctx->domain(\PopulationExplorer::class)->BuildExport($domainRequest));
        $path = is_string($r['Path'] ?? null) ? $r['Path'] : '';
        if ($path !== '') {
            // However the request ends (an exception before the stream runs, a client abort), the temp file goes.
            register_shutdown_function(static function () use ($path): void {
                if (is_file($path)) {
                    @unlink($path);
                }
            });
        }
        if (!ES::ok($r) || $path === '' || !is_file($path)) {
            if ($path !== '') {
                @unlink($path);
            }
            throw ES::ok($r) ? new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error') : ES::failure($r, $paths);
        }
        $name = (string) ($r['Filename'] ?? 'population-explorer.xlsx');

        return Result::stream(self::XLSX, static function () use ($path): void {
            try {
                readfile($path);
            } finally {
                @unlink($path);
            }
        }, $name);
    }

    /**
     * The checks every population run shares, in order: the scope exists (404), the filter tree is well formed
     * (422 on the node), officer-only rules and columns are refused for others (422 `restricted`), then one unit of
     * the daily allowance is spent. Returns the domain request and the tree-path map.
     *
     * @return array{0: array<string,mixed>, 1: array<string,int>}
     */
    private function prepare(Request $request, Context $ctx): array
    {
        $b = $request->input['body'];
        [$type, $id] = $this->scope((string) $b['scope_type'], (int) $b['scope_id'], $ctx);
        $nodes = array_values((array) ($b['criteria'] ?? []));
        $built = ES::tree($nodes);
        $columns = array_values((array) ($b['columns'] ?? []));
        $this->refuseOfficerData($ctx, $type, $id, $nodes, $columns);
        ES::charge($ctx);

        return [[
            'Token' => $ctx->token(),
            'ScopeType' => ucfirst($type),
            'ScopeId' => $id,
            'Tree' => $built['tree'],
            'Columns' => $columns,
            'AttendanceType' => (string) ($b['attendance_type'] ?? 'all'),
        ], $built['paths']];
    }

    /** @return array{0:string,1:int} */
    private function scope(string $type, int $id, Context $ctx): array
    {
        $type === 'park' ? Exists::park($ctx, $id) : Exists::kingdom($ctx, $id);

        return [$type, $id];
    }

    private function isOfficer(Context $ctx, string $type, int $id): bool
    {
        return (bool) $ctx->domain(\PopulationExplorer::class)->IsScopeOfficer($ctx->token(), ucfirst($type), $id);
    }

    /** @param list<array<string,mixed>> $nodes @param list<string> $columns */
    private function refuseOfficerData(Context $ctx, string $type, int $id, array $nodes, array $columns): void
    {
        $rules = array_filter(ES::fields($nodes), static fn (string $f): bool => in_array($f, ES::OFFICER_CRITERIA, true));
        $cols = array_values(array_intersect($columns, ES::OFFICER_COLUMNS));
        if (($rules === [] && $cols === []) || $this->isOfficer($ctx, $type, $id)) {
            return;
        }
        $message = 'Dues, waiver, suspended and banned data are for officers of this kingdom or park only.';
        if ($rules !== []) {
            throw ES::invalid('criteria[' . array_key_first($rules) . '].field', $message, 'restricted');
        }
        throw ES::invalid('columns[' . array_search($cols[0], $columns, true) . ']', $message, 'restricted');
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function mapResult(array $r): array
    {
        $columns = array_map(static fn (array $c): array => ['key' => (string) $c['id'], 'label' => (string) $c['label'], 'type' => (string) $c['type']], (array) ($r['Columns'] ?? []));
        $rows = [];
        foreach ((array) ($r['Rows'] ?? []) as $row) {
            $cells = [];
            foreach ($columns as $c) {
                $cells[] = ES::cell($row[$c['key']] ?? null, $c['type']);
            }
            $rows[] = ['player_id' => (int) $row['MundaneId'], 'player_award_id' => null, 'cells' => $cells];
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
            'total' => (int) ($r['Total'] ?? 0),
            'scope_total' => (int) ($r['ScopeTotal'] ?? 0),
            'truncated' => !empty($r['Truncated']),
            'next_offset' => null,
            'elapsed_ms' => (int) ($r['ElapsedMs'] ?? 0),
        ];
    }

    /** @param array<string,mixed> $reg @return array<string,mixed> */
    private static function mapRegistry(array $reg, string $type, int $id, bool $officer): array
    {
        $criteria = [];
        foreach ((array) ($reg['criteria'] ?? []) as $key => $d) {
            if (!$officer && in_array($key, ES::OFFICER_CRITERIA, true)) {
                continue;
            }
            $criteria[] = ES::criterion((string) $key, (array) $d, in_array($key, ES::OFFICER_CRITERIA, true));
        }
        $columns = [];
        foreach ((array) ($reg['columns'] ?? []) as $key => $d) {
            if (!$officer && in_array($key, ES::OFFICER_COLUMNS, true)) {
                continue;
            }
            $columns[] = ['key' => (string) $key, 'label' => (string) $d['label'], 'group' => (string) $d['group'], 'type' => (string) $d['type'], 'default' => !empty($d['default'])];
        }
        $options = [];
        $opts = (array) ($reg['options'] ?? []);
        foreach (['class', 'award', 'park', 'kingdom'] as $set) {
            foreach ((array) ($opts[$set] ?? []) as $o) {
                $options[] = ES::option($set, (string) $o[0], (string) $o[1], $set === 'award' ? (string) ($o[2] ?? '') : null);
            }
        }

        return ['explorer' => 'population', 'scope_type' => $type, 'scope_id' => $id, 'officer' => $officer, 'criteria' => $criteria, 'columns' => $columns, 'options' => $options];
    }
}
