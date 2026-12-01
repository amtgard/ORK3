<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\QualTestMapping;
use Ork\Api\V2\Support\Values;

/**
 * Qualification tests, versions and question reports (catalog section 17): the test versions (sets), a version as an
 * import-format text file, a preview draw, and the reports on a question. Every route is for a manager of the kingdom
 * that owns the object (qualtest.manage; an id in the path is resolved to its kingdom by a fact reference, so a refusal
 * answers 404 and never reveals the row). Fields are tier `authenticated`: the policy is the gate.
 *
 * Website pages: the questions page (versions, preview), `QualTest::export` and `QualTestAjax::getreports`.
 */
final class QualTestsSetsResource
{
    /** A question rarely has more than a handful of reports; the domain reader has no LIMIT. */
    private const MAX_REPORTERS = 500;

    private const MANAGE_DOC = 'Only managers of the kingdom may call it: kingdom editors, its Monarch, Regent, Prime Minister and GMR, '
        . 'players named as test managers, and ORK admins.';

    private const QUESTION_KINGDOM = ['fact' => 'qual_question', 'id' => 'path.qual_question_id', 'field' => 'kingdom_id'];

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/sets',
        operationId: 'listKingdomQualTestSets',
        summary: 'List a test\'s versions',
        description: 'Returns the versions (question sets) of the kingdom\'s test: the published one first, then the draft, then retired ones '
            . 'newest first. `member_count` is the active questions a draw can reach; `total_count` is everything the version contained. '
            . self::MANAGE_DOC,
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        responses: [
            new OA\Response(response: 200, description: 'The versions.', content: new OA\JsonContent(ref: '#/components/schemas/QualSetListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:manage',
            'ork-policy' => ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'],
            'ork-cost' => 1,
        ]
    )]
    public function listSets(Request $request, Context $ctx): Result
    {
        $rows = $ctx->domain(\QualTest::class)->getSets((int) $request->params['kingdom_id'], (string) $request->params['type']);
        $items = array_map(static fn (array $s): array => [
            'qual_set_id' => (int) $s['SetId'],
            'name' => (string) $s['Name'],
            'rules_version' => (string) ($s['RulesVersion'] ?? ''),
            'status' => (string) $s['Status'],
            'member_count' => (int) $s['MemberCount'],
            'total_count' => (int) $s['TotalCount'],
            'created_at' => QualTestMapping::dateTime($s['CreatedAt'] ?? null),
            'published_at' => QualTestMapping::dateTime($s['PublishedAt'] ?? null),
        ], $rows);
        return Result::collection($items, 'QualSet', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/qual-sets/{qual_set_id}/export.txt',
        operationId: 'getQualSetExportTxt',
        summary: 'Export a test version as text',
        description: 'Streams one version as the plain-text format the question importer reads: a blank line between questions, the question on its '
            . 'own line, then one line per answer with a leading `*` on the correct ones, and a `[multi]` line before a multiple-answer question. '
            . 'Archived questions are left out, so re-importing the file does not bring them back. The file carries the answer key, so only '
            . 'managers of the version\'s kingdom (taken from the version itself) may call it; anyone else, and an unknown id, gets 404. '
            . 'Every call is recorded in the audit log.',
        tags: ['Qualification tests'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualSetId')],
        responses: [
            new OA\Response(response: 200, description: 'The text file.', content: new OA\MediaType(mediaType: 'text/plain', schema: new OA\Schema(type: 'string'))),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:manage',
            'ork-policy' => ['name' => 'qualtest.manage', 'kingdom' => ['fact' => 'qual_set', 'id' => 'path.qual_set_id', 'field' => 'kingdom_id']],
            'ork-cost' => 5,
            'ork-stream' => true,
        ]
    )]
    public function exportSet(Request $request, Context $ctx): Result
    {
        $qt = $ctx->domain(\QualTest::class);
        $setId = (int) $request->params['qual_set_id'];
        $set = $qt->getSetById($setId);
        if ($set === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Version not found');
        }
        $lines = [];
        foreach ($qt->getSetQuestions($setId) as $q) {
            if (!empty($q['Archived'])) {
                continue;
            }
            if (($q['AnswerMode'] ?? 'single') === 'multi') {
                $lines[] = '[multi]';
            }
            $lines[] = (string) $q['QuestionText'];
            foreach ($q['Answers'] as $a) {
                $lines[] = (!empty($a['IsCorrect']) ? '*' : '') . $a['AnswerText'];
            }
            $lines[] = '';
        }
        $name = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $qt->getKingdomName((int) $set['KingdomId']) . '-' . $set['TestType'] . '-' . $set['Name']), '-'));
        $text = implode("\n", $lines);
        return Result::stream('text/plain; charset=utf-8', static function () use ($text): void {
            echo $text;
        }, ($name !== '' ? $name : 'qual-set-' . $setId) . '.txt');
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/preview',
        operationId: 'getKingdomQualTestPreview',
        summary: 'Preview a test draw',
        description: 'Draws the number of random questions the test asks, from the version being built (the draft, or the live version when there is '
            . 'no draft), or from the version named by `qual_set_id`, which must belong to this kingdom and test type. Each question carries its '
            . 'answer key. Questions and answer order are random on every call. A version with fewer active questions than the test draws '
            . 'answers 409; a kingdom with no version at all, or a version of another kingdom or test type, answers 404. Nothing is recorded. '
            . self::MANAGE_DOC,
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(ref: '#/components/parameters/Type'),
            new OA\Parameter(name: 'qual_set_id', in: 'query', required: false, description: 'Preview this version instead of the working one.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 41)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The draw.', content: new OA\JsonContent(ref: '#/components/schemas/QualTestPreviewEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:manage',
            'ork-policy' => ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'],
            'ork-cost' => 5,
        ]
    )]
    public function preview(Request $request, Context $ctx): Result
    {
        $qt = $ctx->domain(\QualTest::class);
        $kingdomId = (int) $request->params['kingdom_id'];
        $type = (string) $request->params['type'];
        $want = Values::id($request->input['query']['qual_set_id'] ?? null);
        if ($want !== null) {
            $working = $qt->getSetById($want);
            // Must be THIS kingdom's set for THIS test, or a hand-made id would preview another kingdom's bank.
            if ($working === null || (int) $working['KingdomId'] !== $kingdomId || $working['TestType'] !== $type) {
                throw new Problem(404, ErrorCodes::NOT_FOUND, 'Version not found');
            }
        } else {
            $working = $qt->getDraftSet($kingdomId, $type) ?: $qt->getPublishedSet($kingdomId, $type);
            if ($working === null) {
                throw new Problem(404, ErrorCodes::NOT_FOUND, 'This test has no version to preview yet');
            }
        }
        $config = $qt->getConfig($kingdomId, $type);
        $need = max(1, (int) $config['QuestionCount']);
        $rows = $qt->getQuestionsForPreview($kingdomId, $type, $need, (int) $working['SetId']);
        if ($rows === null) {
            $have = (int) $working['MemberCount'];
            throw new Problem(409, ErrorCodes::CONFLICT, 'Not enough questions', '"' . $working['Name'] . '" has ' . $have . ' active question' . ($have === 1 ? '' : 's')
                . ' but the test draws ' . $need . '. Add ' . max(0, $need - $have) . ' more to preview it.');
        }
        $questions = array_map(static fn (array $q): array => QualTestMapping::questionWithKey($q + [
            'KingdomId' => $kingdomId, 'TestType' => $type, 'Status' => 'active', // the draw only holds active questions
        ]), $rows);
        return Result::ok([
            'qual_set_id' => (int) $working['SetId'],
            'set_name' => (string) $working['Name'],
            'set_status' => (string) $working['Status'],
            'rules_version' => (string) ($working['RulesVersion'] ?? ''),
            'pass_percent' => (int) $config['PassPercent'],
            'question_count' => count($questions),
            'questions' => $questions,
        ], 'QualTestPreview');
    }

    #[OA\Get(
        path: '/v2/qual-questions/{qual_question_id}/reports',
        operationId: 'listQualQuestionReports',
        summary: 'List the reports on a question',
        description: 'Returns how many reports the question has by reason, and who filed each (persona and note), newest first (at most 500; '
            . '`counts.total` is the full number). Only managers of the kingdom that owns the question may call it; anyone else, and an '
            . 'unknown id, gets 404. ' . self::MANAGE_DOC,
        tags: ['Qualification tests'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualQuestionId')],
        responses: [
            new OA\Response(response: 200, description: 'The reports.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionReportsEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:manage',
            'ork-policy' => ['name' => 'qualtest.manage', 'kingdom' => self::QUESTION_KINGDOM],
            'ork-cost' => 1,
        ]
    )]
    public function listQuestionReports(Request $request, Context $ctx): Result
    {
        $qt = $ctx->domain(\QualTest::class);
        $id = (int) $request->params['qual_question_id'];
        $counts = $qt->getReportCounts($id);
        $reporters = array_map(static fn (array $r): array => [
            'qual_report_id' => (int) $r['ReportId'],
            'player_id' => Values::id($r['PlayerId'] ?? null),
            'persona' => Values::text($r['Persona'] ?? null),
            'reason' => (string) $r['Reason'],
            'comment' => (string) ($r['Comment'] ?? ''),
            'created_at' => QualTestMapping::dateTime($r['CreatedAt'] ?? null),
        ], array_slice($qt->getReportDetails($id), 0, self::MAX_REPORTERS));
        return Result::ok([
            'counts' => [
                'total' => (int) $counts['total'],
                'wording' => (int) $counts['wording'],
                'correct' => (int) $counts['correct'],
                'outdated' => (int) $counts['outdated'],
                'other' => (int) $counts['other'],
            ],
            'reporters' => $reporters,
        ], 'QualQuestionReports');
    }
}
