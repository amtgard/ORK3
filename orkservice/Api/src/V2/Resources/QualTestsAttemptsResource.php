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
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\QualTestMapping;
use Ork\Api\V2\Support\Values;

/**
 * Qualification tests, attempts and results (catalog section 17): one attempt with its snapshot, a player's standing and
 * attempt history in one kingdom, and the kingdom's results report.
 *
 * Attempt detail follows the website rule (QualTestAjax::attemptdetail): the legacy reader checks nothing itself, the
 * route policy (qualtest.attempt: the owner or a manager) is the gate, and then a caller who is NOT a manager of the
 * attempt's kingdom gets no key on the questions they missed unless the kingdom's test settings (qual_config
 * `show_correct_on_incorrect`, not ork_configuration; P2-27) allow it. A manager always sees everything.
 *
 * The player routes take a required `kingdom_id` (P2-27): the results reader covers one kingdom, and the manager branch of
 * the policy must name the kingdom it manages.
 */
final class QualTestsAttemptsResource
{
    /** The domain readers' own LIMITs (QualTest::getPlayerAttempts, getTestResults). */
    private const ATTEMPTS_CAP = 500;
    private const RESULTS_CAP = 2000;

    /** Seconds the manager report is reused: the figures are identical for every manager and cost a six-month attendance count. */
    private const REPORT_TTL = 60;

    private const MANAGE_DOC = 'Only managers of the kingdom may call it: kingdom editors, its Monarch, Regent, Prime Minister and GMR, '
        . 'players named as test managers, and ORK admins.';

    private const PLAYER_POLICY = ['any' => [
        ['name' => 'self', 'player' => 'path.player_id'],
        ['name' => 'qualtest.manage', 'kingdom' => 'query.kingdom_id'],
    ]];

    #[OA\Get(
        path: '/v2/qual-attempts/{qual_attempt_id}',
        operationId: 'getQualAttempt',
        summary: 'Get one test attempt with its answers',
        description: 'Returns an attempt as it was taken: every question and option as shown, which options the player picked and whether each '
            . 'question was answered correctly. The player who took the attempt, and managers of its kingdom, may call it; anyone else '
            . 'gets 403. A manager sees the answer key (`options[].is_correct`) throughout. The player who took the attempt sees it only on '
            . 'questions they answered correctly, unless the kingdom\'s test settings allow showing the correct answers on missed questions '
            . '(`show_correct_on_incorrect`); where it is withheld `is_correct` is null and `answers_withheld` is true. A manager who took '
            . 'the attempt is still a manager.',
        tags: ['Qualification tests'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualAttemptId')],
        responses: [
            new OA\Response(response: 200, description: 'The attempt.', content: new OA\JsonContent(ref: '#/components/schemas/QualAttemptDetailEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:take',
            'ork-policy' => ['name' => 'qualtest.attempt', 'attempt' => 'path.qual_attempt_id'],
            'ork-cost' => 1,
        ]
    )]
    public function getAttempt(Request $request, Context $ctx): Result
    {
        $qt = $ctx->domain(\QualTest::class);
        $d = $qt->getAttemptDetail((int) $request->params['qual_attempt_id']);
        if ($d === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Attempt not found');
        }
        $kingdomId = (int) $d['KingdomId'];
        // The same check qualtest.attempt made for the manager branch, asked directly: refusing through authorize() would write a
        // denial audit row every time a taker reviews their own attempt.
        $isManager = (bool) $qt->canManage($ctx->actorId(), $kingdomId);
        $withhold = !$isManager && empty($qt->getConfig($kingdomId, (string) $d['TestType'])['ShowCorrectOnIncorrect']);

        $questions = [];
        foreach ((array) $d['Questions'] as $q) {
            // Withheld only on a missed question; the per-question verdict and what the player picked stay.
            $hide = $withhold && empty($q['Correct']);
            $questions[] = [
                'qual_question_id' => Values::id($q['QuestionId'] ?? null),
                'question_text' => (string) $q['QuestionText'],
                'answer_mode' => (string) $q['AnswerMode'],
                'correct' => !empty($q['Correct']),
                'archived' => !empty($q['Archived']),
                'not_in_live_set' => !empty($q['NotInLiveSet']),
                'options' => array_map(static fn (array $o): array => [
                    'answer_text' => (string) $o['AnswerText'],
                    'is_correct' => $hide ? null : !empty($o['IsCorrect']),
                    'was_selected' => !empty($o['WasSelected']),
                ], array_values((array) $q['Options'])),
            ];
        }
        return Result::ok(self::header($d) + [
            'player_id' => (int) $d['PlayerId'],
            'answers_withheld' => $withhold,
            'questions' => $questions,
        ], 'QualAttemptDetail');
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/qual-results',
        operationId: 'listPlayerQualResults',
        summary: 'List a player\'s qualification standing in a kingdom',
        description: 'Returns, per test type, the player\'s current passing result in the kingdom named by `kingdom_id` (score, when they passed, '
            . 'when it lapses, whether it has) and the retakes they have used. A test type the player has only retakes for appears with no '
            . 'result and `expired` true; one they have never touched is absent. The player themself, and managers of that kingdom, may call it; '
            . 'anyone else gets 403.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: true, description: 'The kingdom whose tests to read.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 14)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The standing.', content: new OA\JsonContent(ref: '#/components/schemas/QualResultListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:take',
            'ork-policy' => self::PLAYER_POLICY,
            'ork-cost' => 1,
        ]
    )]
    public function listPlayerResults(Request $request, Context $ctx): Result
    {
        $playerId = (int) $request->params['player_id'];
        $kingdomId = (int) $request->input['query']['kingdom_id'];
        Exists::player($ctx, $playerId);
        Exists::kingdom($ctx, $kingdomId);
        $rows = (array) $ctx->domain(\QualTest::class)->getPlayerResults($playerId, $kingdomId);
        ksort($rows); // corpora, reeve: a stable order
        $items = array_map(static fn (array $r): array => [
            'test_type' => (string) $r['TestType'],
            'qual_result_id' => Values::id($r['QualResultId'] ?? null),
            'score_percent' => (int) $r['ScorePercent'],
            'passed_at' => QualTestMapping::dateTime($r['PassedAt'] ?? null),
            'expires_at' => QualTestMapping::dateTime($r['ExpiresAt'] ?? null),
            'expired' => !empty($r['Expired']),
            'retake_count' => (int) $r['RetakeCount'],
        ], array_values($rows));
        return Result::collection($items, 'QualResult', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/qual-attempts',
        operationId: 'listPlayerQualAttempts',
        summary: 'List a player\'s test attempts in a kingdom',
        description: 'Returns the player\'s attempts at the kingdom\'s tests, newest first (at most 500; `meta.truncated` says whether the history '
            . 'was cut): the header of each, without the questions (read one attempt for those). Optionally only one test type. The player '
            . 'themself, and managers of that kingdom, may call it; anyone else gets 403.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: true, description: 'The kingdom whose tests to read.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 14)),
            new OA\Parameter(name: 'test_type', in: 'query', required: false, description: 'Only this test type.', schema: new OA\Schema(type: 'string', enum: ['reeve', 'corpora'], example: 'reeve')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The attempts.', content: new OA\JsonContent(ref: '#/components/schemas/QualAttemptListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'qualtests:take',
            'ork-policy' => self::PLAYER_POLICY,
            'ork-cost' => 1,
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the player had more attempts than the 500-row cap and the oldest were cut.', 'example' => false]],
        ]
    )]
    public function listPlayerAttempts(Request $request, Context $ctx): Result
    {
        $playerId = (int) $request->params['player_id'];
        $query = $request->input['query'];
        $kingdomId = (int) $query['kingdom_id'];
        Exists::player($ctx, $playerId);
        Exists::kingdom($ctx, $kingdomId);
        $type = isset($query['test_type']) ? (string) $query['test_type'] : null;
        $rows = (array) $ctx->domain(\QualTest::class)->getPlayerAttempts($playerId, $kingdomId, $type);
        $items = array_map([self::class, 'header'], $rows);
        return Result::collection($items, 'QualAttempt', null, static fn (): Subject => Subject::player($playerId), [
            'count' => count($items),
            'truncated' => count($items) >= self::ATTEMPTS_CAP,
        ]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/results',
        operationId: 'listKingdomQualTestResults',
        summary: 'Get a kingdom\'s test results report',
        description: 'Returns one row per player who has taken the test: their most recent attempt (pass or fail), newest first (at most 2000; '
            . '`meta.truncated` says whether the list was cut), and, while they hold a passing result, when it lapses. `meta` carries the '
            . 'report header figures: players currently qualified, players who signed in during the last six months, the six-month pass rate '
            . 'and its attempt count, and active and reported questions. The result is reused for 60 seconds. ' . self::MANAGE_DOC,
        tags: ['Kingdoms'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        responses: [
            new OA\Response(response: 200, description: 'The report.', content: new OA\JsonContent(ref: '#/components/schemas/QualKingdomResultListEnvelope')),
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
                'active_qualified' => ['type' => 'integer', 'description' => 'Players of the kingdom who currently hold a passing result.', 'example' => 120],
                'active_players' => ['type' => 'integer', 'description' => 'Players of the kingdom who signed in during the last six months.', 'example' => 410],
                'pass_rate_6mo' => ['type' => 'integer', 'description' => 'Percent of the last six months\' attempts that passed.', 'example' => 74],
                'pass_rate_6mo_total' => ['type' => 'integer', 'description' => 'Attempts in the last six months.', 'example' => 63],
                'active_questions' => ['type' => 'integer', 'description' => 'Active questions in the kingdom\'s bank for this test.', 'example' => 48],
                'flagged_questions' => ['type' => 'integer', 'description' => 'Active questions that have at least one player report.', 'example' => 2],
                'truncated' => ['type' => 'boolean', 'description' => 'True when more players than the 2000-row cap had attempts and the list was cut.', 'example' => false],
            ],
        ]
    )]
    public function listResults(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        $type = (string) $request->params['type'];
        // Authorized above (the policy), so every manager may share the entry; nothing in it depends on the caller.
        $report = $ctx->cached(['kingdom_id' => $kingdomId, 'type' => $type], self::REPORT_TTL, static function () use ($ctx, $kingdomId, $type): array {
            $qt = $ctx->domain(\QualTest::class);
            return ['rows' => $qt->getTestResults($kingdomId, $type), 'stats' => $qt->getTestReportStats($kingdomId, $type)];
        });
        $items = array_map(static fn (array $r): array => [
            'player_id' => (int) $r['MundaneId'],
            'persona' => Values::text($r['Persona'] ?? null),
            'park_id' => Values::id($r['ParkId'] ?? null),
            'park_name' => Values::text($r['ParkName'] ?? null),
            'score_percent' => (int) $r['ScorePercent'],
            'pass_percent' => (int) $r['PassPercent'],
            'passed' => !empty($r['Passed']),
            'last_attempt_at' => QualTestMapping::dateTime($r['PassedAt'] ?? null),
            'expires_at' => QualTestMapping::dateTime($r['ExpiresAt'] ?? null),
        ], (array) $report['rows']);
        $s = (array) $report['stats'];
        return Result::collection($items, 'QualKingdomResult', null, static fn (array $i): Subject => Subject::player($i['player_id']), [
            'count' => count($items),
            'active_qualified' => (int) $s['ActiveQualified'],
            'active_players' => (int) $s['ActivePlayers'],
            'pass_rate_6mo' => (int) $s['PassRate6Mo'],
            'pass_rate_6mo_total' => (int) $s['PassRate6MoTotal'],
            'active_questions' => (int) $s['ActiveQuestions'],
            'flagged_questions' => (int) $s['FlaggedQuestions'],
            'truncated' => count($items) >= self::RESULTS_CAP,
        ]);
    }

    /** The attempt header fields shared by the history rows and the detail. */
    private static function header(array $a): array
    {
        return [
            'qual_attempt_id' => (int) $a['QualAttemptId'],
            'kingdom_id' => (int) $a['KingdomId'],
            'test_type' => (string) $a['TestType'],
            'score_percent' => (int) $a['ScorePercent'],
            'pass_percent' => (int) $a['PassPercent'],
            'rules_version' => (string) ($a['RulesVersion'] ?? ''),
            'set_name' => (string) ($a['SetName'] ?? ''),
            'passed' => !empty($a['Passed']),
            'taken_at' => QualTestMapping::dateTime($a['TakenAt'] ?? null),
        ];
    }
}
