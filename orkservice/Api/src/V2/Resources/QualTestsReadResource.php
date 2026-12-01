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
use Ork\Api\V2\Support\QualTestMapping;
use Ork\Api\V2\Support\Values;

/**
 * Qualification tests, read side of the test management routes (catalog section 17): settings, managers, the question
 * bank, one question with its key, and the shared question library. Every route is for a manager of the kingdom (policy
 * qualtest.manage), so every field is tier `authenticated`: the policy is the gate. Two question shapes exist so the
 * answer key cannot leak by a tier mistake: QualQuestionWithKey (here, the question route only) and the key-free
 * QualQuestionBankRow and QualQuestion.
 *
 * Website pages: the manage page (settings, managers), the questions page (bank) and `QualTestAjax::getlibrary`.
 */
final class QualTestsReadResource
{
    /** Hard cap on the bank list. The domain reader has no LIMIT; a kingdom's bank is a few hundred questions at most. */
    private const MAX_QUESTIONS = 1000;

    /** The domain library reader's own LIMIT (QualTest::getLibraryQuestions). */
    private const LIBRARY_CAP = 500;

    private const MANAGE_DOC = 'Only managers of the kingdom may call it: kingdom editors, its Monarch, Regent, Prime Minister and GMR, '
        . 'players named as test managers, and ORK admins.';

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/config',
        operationId: 'getKingdomQualTestConfig',
        summary: 'Get a kingdom\'s qualification test settings',
        description: 'Returns the settings of the kingdom\'s Reeve or Corpora test: how many questions are drawn, the pass mark, how long a '
            . 'pass stays valid, retakes, library sharing, instructions and whether players may see the right answers to questions they '
            . 'missed. A kingdom that never saved settings gets the defaults with `configured` false. ' . self::MANAGE_DOC,
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        responses: [
            new OA\Response(response: 200, description: 'The settings.', content: new OA\JsonContent(ref: '#/components/schemas/QualTestConfigurationEnvelope')),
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
    public function getConfig(Request $request, Context $ctx): Result
    {
        $c = $ctx->domain(\QualTest::class)->getConfig((int) $request->params['kingdom_id'], (string) $request->params['type']);
        return Result::ok([
            'configured' => !empty($c['Configured']),
            'kingdom_id' => (int) $c['KingdomId'],
            'test_type' => (string) $c['TestType'],
            'question_count' => (int) $c['QuestionCount'],
            'pass_percent' => (int) $c['PassPercent'],
            'valid_days' => (int) $c['ValidDays'],
            'valid_until' => Values::date($c['ValidUntil'] ?? null),
            'max_retakes' => (int) $c['MaxRetakes'],
            'share_questions' => !empty($c['ShareQuestions']),
            'instructions' => Values::text($c['Instructions'] ?? null),
            'rules_version' => (string) ($c['RulesVersion'] ?? ''),
            'show_correct_on_incorrect' => !empty($c['ShowCorrectOnIncorrect']),
        ], 'QualTestConfiguration');
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/managers',
        operationId: 'listKingdomQualTestManagers',
        summary: 'List a kingdom\'s qualification test managers',
        description: 'Returns the players the kingdom has named as test managers, by persona. Managers are kingdom-wide: the test type in the '
            . 'path does not change the list. Kingdom editors and the officers who manage tests by their office are not on this list. '
            . self::MANAGE_DOC,
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        responses: [
            new OA\Response(response: 200, description: 'The managers.', content: new OA\JsonContent(ref: '#/components/schemas/QualManagerListEnvelope')),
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
    public function listManagers(Request $request, Context $ctx): Result
    {
        $rows = $ctx->domain(\QualTest::class)->getManagers((int) $request->params['kingdom_id']);
        $items = array_map(static fn (array $m): array => [
            'qual_manager_id' => (int) $m['QualManagerId'],
            'player_id' => (int) $m['MundaneId'],
            'persona' => Values::text($m['Name'] ?? null),
            'park_name' => Values::text($m['Park'] ?? null),
            'added_at' => QualTestMapping::dateTime($m['AddedAt'] ?? null),
        ], $rows);
        return Result::collection($items, 'QualManager', null, static fn (array $i): Subject => Subject::player($i['player_id']), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/questions',
        operationId: 'listKingdomQualTestQuestions',
        summary: 'List a kingdom\'s question bank',
        description: 'Returns every question the kingdom has written or copied for the test type, active first then newest first (at most 1000; '
            . '`meta.count` is the full number and `meta.truncated` says whether the list was cut), with usage counts and whether each question '
            . 'is in the live version, the draft or neither. Rows never carry the answers or the key: read one question for that. '
            . self::MANAGE_DOC,
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        responses: [
            new OA\Response(response: 200, description: 'The bank.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionBankRowListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:manage',
            'ork-policy' => ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'],
            'ork-cost' => 5,
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the bank held more than 1000 questions and the list was cut.', 'example' => false]],
        ]
    )]
    public function listQuestions(Request $request, Context $ctx): Result
    {
        $rows = $ctx->domain(\QualTest::class)->getAllQuestions((int) $request->params['kingdom_id'], (string) $request->params['type']);
        $items = array_map(static fn (array $q): array => [
            'qual_question_id' => (int) $q['QualQuestionId'],
            'question_text' => (string) $q['QuestionText'],
            'answer_mode' => (string) $q['AnswerMode'],
            'status' => (string) $q['Status'],
            'created_at' => QualTestMapping::dateTime($q['CreatedAt'] ?? null),
            'answer_count' => (int) $q['AnswerCount'],
            'correct_count' => (int) $q['CorrectCount'],
            'times_answered' => (int) $q['TimesAnswered'],
            'times_correct' => (int) $q['TimesCorrect'],
            'report_count' => (int) $q['ReportCount'],
            'source_question_id' => Values::id($q['SourceQuestionId'] ?? null),
            'source_kingdom_name' => Values::text($q['SourceKingdom'] ?? null),
            'in_live' => !empty($q['InLive']),
            'in_draft' => !empty($q['InDraft']),
            'unused' => !empty($q['Unused']),
        ], $rows);
        $total = count($items);
        return Result::collection(array_slice($items, 0, self::MAX_QUESTIONS), 'QualQuestionBankRow', null, null, [
            'count' => $total,
            'truncated' => $total > self::MAX_QUESTIONS,
        ]);
    }

    #[OA\Get(
        path: '/v2/qual-questions/{qual_question_id}',
        operationId: 'getQualQuestion',
        summary: 'Get a question with its answer key',
        description: 'Returns one question with every answer option and whether it is correct. Only managers of the kingdom that owns the question '
            . 'may call it; anyone else, and an unknown id, gets 404. ' . self::MANAGE_DOC,
        tags: ['Qualification tests'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualQuestionId')],
        responses: [
            new OA\Response(response: 200, description: 'The question with its key.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionWithKeyEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:manage',
            'ork-policy' => ['name' => 'qualtest.manage', 'kingdom' => ['fact' => 'qual_question', 'id' => 'path.qual_question_id', 'field' => 'kingdom_id']],
            'ork-cost' => 1,
        ]
    )]
    public function getQuestion(Request $request, Context $ctx): Result
    {
        $q = $ctx->domain(\QualTest::class)->getQuestion((int) $request->params['qual_question_id']);
        if ($q === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Question not found');
        }
        return Result::ok(QualTestMapping::questionWithKey($q), 'QualQuestionWithKey');
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/library',
        operationId: 'listKingdomQualTestLibrary',
        summary: 'Browse the Global Question Library',
        description: 'Returns the live Reeve questions other kingdoms share, without their answer keys, minus the ones this kingdom already holds '
            . '(by copy or by identical text), fewest reports first (at most 500; `meta.truncated` says whether the pool was cut). The library '
            . 'exists for the `reeve` test only (`corpora` answers 404) and only for a kingdom that has opted in (otherwise 403). `meta.shared`, '
            . '`already_have` and `available` say why the list is what it is, and `my_rules_version` is the rules edition of the version this '
            . 'kingdom is building, for comparison with each question\'s `rules_version`. ' . self::MANAGE_DOC,
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        responses: [
            new OA\Response(response: 200, description: 'The shared questions.', content: new OA\JsonContent(ref: '#/components/schemas/QualQuestionListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:manage',
            'ork-policy' => ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'],
            'ork-cost' => 5,
            'ork-list-meta' => [
                'shared' => ['type' => 'integer', 'description' => 'Questions other kingdoms share, before the ones this kingdom holds are removed.', 'example' => 40],
                'already_have' => ['type' => 'integer', 'description' => 'Of those, how many this kingdom already holds.', 'example' => 12],
                'available' => ['type' => 'integer', 'description' => 'What is left to copy; the length of `data`.', 'example' => 28],
                'my_rules_version' => ['type' => 'string', 'description' => 'Rules edition of the draft (or live) version this kingdom is building; empty when none.', 'example' => 'Rules of Play 7.0'],
                'truncated' => ['type' => 'boolean', 'description' => 'True when the shared pool reached the 500-question cap.', 'example' => false],
            ],
        ]
    )]
    public function listLibrary(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        if ($request->params['type'] !== 'reeve') {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'The question library exists for the reeve test only');
        }
        $qt = $ctx->domain(\QualTest::class);
        if (empty($qt->getConfig($kingdomId, 'reeve')['ShareQuestions'])) {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Not opted in', 'This kingdom has not opted in to the Global Question Library; turn on question sharing in the test settings first.');
        }
        $stats = null;
        $rows = $qt->getLibraryQuestions($kingdomId, $stats);
        $working = $qt->getDraftSet($kingdomId, 'reeve') ?: $qt->getPublishedSet($kingdomId, 'reeve');
        $items = array_map(static fn (array $q): array => [
            'qual_question_id' => (int) $q['QualQuestionId'],
            'kingdom_id' => (int) $q['KingdomId'],
            'kingdom_name' => (string) $q['KingdomName'],
            'rules_version' => (string) ($q['RulesVersion'] ?? ''),
            'report_count' => (int) $q['ReportCount'],
            'question_text' => (string) $q['QuestionText'],
            'answers' => array_map(static fn (array $a): array => ['answer_text' => (string) $a['AnswerText']], array_values((array) $q['Answers'])),
        ], $rows);
        $shared = (int) ($stats['Shared'] ?? 0);
        return Result::collection($items, 'QualQuestion', null, null, [
            'count' => count($items),
            'shared' => $shared,
            'already_have' => (int) ($stats['AlreadyHave'] ?? 0),
            'available' => (int) ($stats['Available'] ?? count($items)),
            'my_rules_version' => $working ? trim((string) ($working['RulesVersion'] ?? '')) : '',
            'truncated' => $shared >= self::LIBRARY_CAP,
        ]);
    }
}
