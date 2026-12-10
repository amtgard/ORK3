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
use Ork\Api\V2\Support\SurveyResultsMapping;

/**
 * Surveys family, read side part 3 (catalog section 16, R-17.3): results, the results kingdom filter, response rows and
 * the CSV export.
 *
 * P2-26: anonymity is consent-based (`data_gate_enabled` plus each response's stored `consent`). Results go through
 * Survey::resultsAccess and then SurveyReport::resultsFor with the access it returned (a manager's full view, or a
 * shared lens one org level down with small-cell suppression and no verbatim text); results never carry identity.
 * Respondent identity appears only on the survey.manage routes (rows, export) and only for responses whose stored
 * consent is `full` while the survey's data gate is on now (H03-1 ruling: a gate switched off after consent hides the
 * respondent; the website still follows the stored consent alone), for every caller, admins included; partial rows follow SurveyReport::partialVisibility.
 *
 * Audit (P2-37): rows and export pass the Principal's actor to SurveyReport::rows / csvStream / analysisStream, which
 * write the survey's own `rows_view` / `export` activity row (any view that can carry identity or demographics); the
 * export's operation id keeps `Export`, so the API's sensitive-read audit tags it too. SurveyReport::resultsFor and
 * ::csvStream run SurveyResponse::sweepEditKeys (lazy, idempotent edit-link expiry, accepted on read paths, P2-25).
 */
final class SurveyResultsResource
{
    private const DEFAULT_LIMIT = 50;

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/results',
        operationId: 'getSurveyResults',
        summary: 'Get a survey\'s results',
        description: 'Returns the survey\'s summary (responses, starts, completion, consent split, per day) and, per answerable question, '
            . 'its aggregate (choice counts, scale distributions, NPS, matrix, ranking and pairwise standings, number histograms, '
            . 'date periods, and for managers the free-text answers), optionally split by a single-choice question. Managers of the '
            . 'survey read every response through the filters. An officer of a kingdom (for an Amtgard-wide survey) or park (for a '
            . 'kingdom survey) the survey reaches reads a shared view when the owner shares results, naming that org with '
            . '`context_type` and `context_id`: counts only, their own players unless shared with all, no date, consent or cross-tab '
            . 'filters, and any group under 5 people suppressed. No respondent identity in any view.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'context_type', in: 'query', required: false, description: 'For a shared view: the org the caller reads as, `kingdom` or `park`. Give it with `context_id`.', schema: new OA\Schema(type: 'string', enum: ['kingdom', 'park'], example: 'park')),
            new OA\Parameter(name: 'context_id', in: 'query', required: false, description: 'That kingdom or park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 210)),
            new OA\Parameter(name: 'kingdom_ids', in: 'query', required: false, description: 'Only responses from these kingdoms (comma-separated, at most 50).', style: 'form', explode: false, schema: new OA\Schema(type: 'array', maxItems: 50, items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [14])),
            new OA\Parameter(name: 'consent', in: 'query', required: false, description: 'Only responses of this consent level.', schema: new OA\Schema(type: 'string', enum: ['any', 'full', 'partial', 'anonymous'], default: 'any', example: 'any')),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'Only responses submitted on or after this day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Only responses submitted on or before this day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'crosstab_question_id', in: 'query', required: false, description: 'Split each question by the answer to this single-choice, dropdown or yes/no question.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 301)),
            new OA\Parameter(name: 'include_test', in: 'query', required: false, description: 'Also count managers\' test responses.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The results.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyResultsEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'survey.results', 'survey' => 'path.survey_id', 'context_type' => 'query.context_type', 'context_id' => 'query.context_id'],
            'ork-cost' => 5,
        ]
    )]
    public function getSurveyResults(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $q = $request->input['query'];
        $access = self::access($ctx, $surveyId, $q);
        $out = $ctx->domain(\SurveyReport::class)->resultsFor($surveyId, SurveyResultsMapping::filters($q, true), $access);

        return Result::ok(SurveyResultsMapping::results($surveyId, $out, $access), 'SurveyResults');
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/results/kingdoms',
        operationId: 'listSurveyResultsKingdoms',
        summary: 'List the kingdoms a survey\'s results can be filtered by',
        description: 'Returns the kingdoms present in the survey\'s responses with how many responses each one-kingdom view holds, for '
            . 'the results kingdom filter. A kingdom whose only responses are a handful of partial-consent ones is left out, so the '
            . 'list neither names nor sizes a small group. A shared viewer gets only the kingdoms they may pick (small-cell and '
            . 'complementary suppression); under a kingdom or park lens the filter is fixed and the list is empty. Same access as '
            . '`/surveys/{survey_id}/results`.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'context_type', in: 'query', required: false, description: 'For a shared view: the org the caller reads as, `kingdom` or `park`. Give it with `context_id`.', schema: new OA\Schema(type: 'string', enum: ['kingdom', 'park'], example: 'kingdom')),
            new OA\Parameter(name: 'context_id', in: 'query', required: false, description: 'That kingdom or park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 14)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The kingdoms.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyResultKingdomListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'survey.results', 'survey' => 'path.survey_id', 'context_type' => 'query.context_type', 'context_id' => 'query.context_id'],
            'ork-cost' => 1,
        ]
    )]
    public function listSurveyResultsKingdoms(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $access = self::access($ctx, $surveyId, $request->input['query']);
        $lens = (array) ($access['lens'] ?? []);
        $items = [];
        // The website's results page (controller Survey::results): a kingdom or park lens fixes the filter.
        if (empty($lens['kingdom_ids']) && empty($lens['park_id'])) {
            $report = $ctx->domain(\SurveyReport::class);
            $choices = ($access['level'] ?? '') === 'shared' ? $report->sharedKingdomChoices($surveyId, $lens) : null;
            foreach ($report->kingdomsPresent($surveyId) as $k) {
                $id = (int) $k['kingdom_id'];
                if ($choices !== null && !isset($choices[$id])) {
                    continue;
                }
                $items[] = ['kingdom_id' => $id, 'name' => (string) $k['name'], 'count' => $choices !== null ? (int) $choices[$id] : (int) $k['count']];
            }
        }

        return Result::collection($items, 'SurveyResultKingdom', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/responses',
        operationId: 'listSurveyResponses',
        summary: 'List a survey\'s responses',
        description: 'Returns the survey\'s responses one page at a time, each with its answers as display text. A response shows who '
            . 'answered, the exact time and the years played only when the respondent chose full ORK data and the survey\'s data gate '
            . 'is on now (a full response stored before a manager switched the gate off is shown like an anonymous one until the gate '
            . 'is switched back on), for every caller, admins included; a partial response shows its kingdom and a years-played band only when at least 5 partial responses share '
            . 'them; an anonymous one shows neither. Rows come in a keyed order that does not follow submission order, and the '
            . 'database id is never shown. `meta.count` is the number of responses the filters match. For the survey\'s managers; '
            . 'every view that can carry identity is written to the survey\'s activity log. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'kingdom_ids', in: 'query', required: false, description: 'Only responses from these kingdoms (comma-separated, at most 50).', style: 'form', explode: false, schema: new OA\Schema(type: 'array', maxItems: 50, items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [14])),
            new OA\Parameter(name: 'consent', in: 'query', required: false, description: 'Only responses of this consent level.', schema: new OA\Schema(type: 'string', enum: ['any', 'full', 'partial', 'anonymous'], default: 'any', example: 'any')),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'Only responses submitted on or after this day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Only responses submitted on or before this day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'include_test', in: 'query', required: false, description: 'Also list managers\' test responses.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of responses.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyResponseRowListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'survey.manage', 'survey' => 'path.survey_id'],
            'ork-cost' => 5,
            'ork-list-meta' => ['partial_cell_rule' => ['type' => 'boolean', 'description' => 'True when a kingdom filter leaves out partial-consent responses from kingdoms with fewer than 5 of them.', 'example' => false]],
        ]
    )]
    public function listSurveyResponses(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $q = $request->input['query'];
        $limit = (int) ($q['limit'] ?? self::DEFAULT_LIMIT);
        $filters = SurveyResultsMapping::filters($q, false);
        $key = ['survey_id' => $surveyId] + $filters;
        // SurveyReport pages by offset over its keyed privacy order (it never exposes or orders by the response id), so
        // the cursor holds the offset after the last row returned, and nothing else.
        $offset = 0;
        if (isset($q['cursor'])) {
            $pos = Cursor::decode((string) $q['cursor'], 'listSurveyResponses', $key);
            if (!is_int($pos['o'] ?? null) || $pos['o'] < 0) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $offset = $pos['o'];
        }
        $page = $ctx->domain(\SurveyReport::class)->rows($surveyId, $filters, $offset, $limit, $ctx->actorId(), true);
        $gateOn = self::gateOn($ctx, $surveyId);
        $items = array_map(static fn (array $r): array => SurveyResultsMapping::row($r, $gateOn), (array) $page['rows']);
        $total = (int) $page['total'];
        $after = $offset + count($items);
        $next = $items !== [] && $after < $total ? Cursor::encode(['o' => $after], 'listSurveyResponses', $key) : null;

        return Result::collection($items, 'SurveyResponseRow', $next, null, ['count' => $total, 'partial_cell_rule' => !empty($page['partial_cell_rule'])]);
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/export.csv',
        operationId: 'getSurveyExportCsv',
        summary: 'Export a survey\'s responses as CSV',
        description: 'Streams the survey\'s responses as a UTF-8 CSV file (with a byte-order mark, CRLF lines). `format=raw` (default): '
            . 'one row per response with its answers as display text, the same masking as `/surveys/{survey_id}/responses` (identity '
            . 'only for full consent while the data gate is on). `format=analysis`: one coded column per datum, for statistics software. `format=codebook`: the '
            . 'analysis columns explained (structure only, no responses). Cells a spreadsheet would read as a formula are prefixed '
            . 'with `\'`. For the survey\'s managers; every export that can carry identity is written to the survey\'s activity log '
            . 'and to the API audit. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'format', in: 'query', required: false, description: 'File layout.', schema: new OA\Schema(type: 'string', enum: ['raw', 'analysis', 'codebook'], default: 'raw', example: 'raw')),
            new OA\Parameter(name: 'kingdom_ids', in: 'query', required: false, description: 'Only responses from these kingdoms (comma-separated, at most 50).', style: 'form', explode: false, schema: new OA\Schema(type: 'array', maxItems: 50, items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295), example: [14])),
            new OA\Parameter(name: 'consent', in: 'query', required: false, description: 'Only responses of this consent level.', schema: new OA\Schema(type: 'string', enum: ['any', 'full', 'partial', 'anonymous'], default: 'any', example: 'any')),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'Only responses submitted on or after this day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-01')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Only responses submitted on or before this day.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-30')),
            new OA\Parameter(name: 'include_test', in: 'query', required: false, description: 'Also export managers\' test responses.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The CSV file.', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string'))),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'survey.manage', 'survey' => 'path.survey_id'],
            'ork-cost' => 25,
            'ork-stream' => true,
        ]
    )]
    public function getSurveyExportCsv(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $q = $request->input['query'];
        $format = (string) ($q['format'] ?? 'raw');
        $filters = SurveyResultsMapping::filters($q, false);
        $actor = $ctx->actorId();
        $report = $ctx->domain(\SurveyReport::class);
        $name = 'survey-' . $surveyId . ($format !== 'raw' ? '-' . $format : '') . '.csv';

        return Result::stream('text/csv; charset=utf-8', static function () use ($report, $surveyId, $filters, $format, $actor): void {
            $emit = static function (string $chunk): void {
                echo SurveyResultsMapping::escapeCsvChunk($chunk);
            };
            try {
                if ($format === 'codebook') {
                    $emit($report->codebookCsv($surveyId));
                } elseif ($format === 'analysis') {
                    $report->analysisStream($surveyId, $filters, $emit, $actor, true);
                } else {
                    $report->csvStream($surveyId, $filters, $emit, $actor, true);
                }
            } catch (\Throwable $e) {
                error_log('API survey export failed for survey ' . $surveyId . ': ' . $e->getMessage());
                echo "\"ERROR - export incomplete. Re-run the export.\"\r\n";
            }
        }, $name);
    }

    /** Whether the survey's data gate is on now (H03-1: identity needs the stored consent AND the gate). */
    private static function gateOn(Context $ctx, int $surveyId): bool
    {
        $row = $ctx->domain(\Survey::class)->getRow($surveyId);
        return $row !== null && (int) ($row['data_gate_enabled'] ?? 0) === 1;
    }

    /**
     * Survey::resultsAccess for the caller (the policy already allowed it, so null here means the row changed between).
     *
     * @return array{level:string,lens:array,label:string,org_name:string}
     */
    private static function access(Context $ctx, int $surveyId, array $q): array
    {
        $type = isset($q['context_type']) ? (string) $q['context_type'] : null;
        $id = isset($q['context_id']) ? (int) $q['context_id'] : null;
        if (($type === null) !== ($id === null)) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $type === null ? 'query.context_type' : 'query.context_id', 'message' => 'Give context_type and context_id together.']]);
        }
        $survey = $ctx->domain(\Survey::class);
        $row = $survey->getRow($surveyId) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        return $survey->resultsAccess($ctx->actorId(), $row, $type === null ? null : ['type' => $type, 'id' => $id])
            ?? throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden');
    }
}
