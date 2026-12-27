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

/**
 * Qualification test management writes, the kingdom-level part (catalog section 17, task W-20, ruling P3-43): the test
 * settings, the managers, and the player-facing counters a manager resets (retakes, question reports).
 *
 * `QualTest` checks no authority, so the policy is the whole gate and every route here uses `qualtest.manage` on the kingdom
 * in the path (a plain path reference: a refused caller gets 403, an unknown kingdom 404). Every write goes through
 * `ApiDataQualTests`, which returns the standard flat status (the domain returns bare `true`/`false`/`0`).
 *
 * Per-call status map (P3-06):
 *   save_config     QualTest::saveConfig (always true): 0 -> 200 with the re-read settings; 4 (sharing on the corpora test) -> 422.
 *   add_manager     QualTest::addManager (a no-op for an existing manager; false for a Legend): 0 -> 200 with the manager row; -1 (wrapper: no such
 *                   player) -> 404; 4 (a Legend) -> 422.
 *   remove_manager  QualTest::removeManager (always true): 0 -> 204; -1 (wrapper: not on the list) -> 404.
 * Domain request keys sent (P3-12): saveConfig `kingdom_id`, `test_type` (path), `question_count`, `pass_percent`, `valid_days`,
 * `valid_until`, `max_retakes`, `share_questions`, `instructions`, `show_correct_on_incorrect`, and the stored `rules_version`
 * (never an input: the version owns it); addManager `kingdom_id` (path), `mundane_id` (path).
 */
final class QualTestsManageWriteResource
{
    private const POLICY = ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'];

    private const MANAGE_DOC = 'A kingdom\'s test managers are its editors, its Monarch, Regent, Prime Minister and GMR, the players named as '
        . 'test managers, and ORK admins; only they may call it.';

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/config',
        operationId: 'setKingdomQualTestConfig',
        summary: 'Save a kingdom\'s qualification test settings',
        description: 'Replaces the settings of the kingdom\'s Reeve or Corpora test and returns them: how many questions a test draws, the pass mark, '
            . 'how long a pass stays valid (a number of days, or a fixed date), retakes, library sharing (Reeve only; `true` on the Corpora test is 422), '
            . 'the instructions, and whether players may see the right answers to questions they missed. Optional properties you leave out take their '
            . 'defaults, as the website\'s settings form does. The rules edition belongs to the test version and is not set here: publishing a version '
            . 'writes it down. Turning a test on for players is a separate switch, `QualTestReeveEnabled` or `QualTestCorporaEnabled` in the kingdom '
            . 'configuration. While a version is live, raising the number drawn above its active questions is 409 and changes nothing (players '
            . 'would get no test); lowering it, or keeping the number it has, is never refused. A test with no live version may be set up freely. '
            . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/QualTestConfigurationInput')),
        responses: [
            new OA\Response(response: 200, description: 'The settings as saved.', content: new OA\JsonContent(ref: '#/components/schemas/QualTestConfigurationEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/saveConfig']]
    )]
    public function setConfig(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $type = (string) $request->params['type'];
        $in = $request->input['body'];
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->save_config($kingdomId, $type, [
            'question_count' => $in['question_count'],
            'pass_percent' => $in['pass_percent'],
            'valid_days' => $in['valid_days'],
            'valid_until' => $in['valid_until'] ?? null,
            'max_retakes' => $in['max_retakes'] ?? 0,
            'share_questions' => ($in['share_questions'] ?? false) === true,
            'instructions' => isset($in['instructions']) ? trim((string) $in['instructions']) : null,
            'show_correct_on_incorrect' => ($in['show_correct_on_incorrect'] ?? false) === true,
        ]));

        return Result::ok(QualTestMapping::configuration($ctx->domain(\QualTest::class)->getConfig($kingdomId, $type)), 'QualTestConfiguration');
    }

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/managers/{player_id}',
        operationId: 'setKingdomQualTestManager',
        summary: 'Name a player as a test manager',
        description: 'Names the player a manager of the kingdom\'s qualification tests and returns the manager row. Managers are kingdom-wide: the test type '
            . 'in the path does not change who is named, and naming a player who already manages is a no-op that returns the same row. The player may '
            . 'belong to any kingdom. An unknown player is 404, and a Legend cannot be named (422). A manager may manage the questions, versions, '
            . 'settings, reports and retakes of this kingdom\'s tests, and read their answer keys, so name only people you trust with them. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The manager.', content: new OA\JsonContent(ref: '#/components/schemas/QualManagerEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/addManager']]
    )]
    public function setManager(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $playerId = $request->params['player_id'];
        $data = $ctx->domain(\ApiDataQualTests::class);
        QualTestMapping::result($data->add_manager($kingdomId, $playerId));
        $row = $data->manager_row($kingdomId, $playerId);
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::ok(QualTestMapping::manager($row), 'QualManager', Subject::player($playerId));
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/managers/{player_id}',
        operationId: 'deleteKingdomQualTestManager',
        summary: 'Remove a test manager',
        description: 'Takes the player off the kingdom\'s list of qualification test managers. Managers are kingdom-wide: the test type in the path does not '
            . 'change the list. Officers and kingdom editors who manage tests by their office are not on the list and keep that authority. A player who is '
            . 'not on the list, or was already removed, is 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 204, description: 'The manager was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/removeManager']]
    )]
    public function deleteManager(Request $request, Context $ctx): Result
    {
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->remove_manager($request->params['kingdom_id'], $request->params['player_id']));

        return Result::noContent();
    }
}
