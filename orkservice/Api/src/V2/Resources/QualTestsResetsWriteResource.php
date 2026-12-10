<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\QualTestMapping;
use Ork\Api\V2\Support\WriteSupport;

/**
 * The qualification test clears (catalog section 17, task W-20, ruling P3-43): clear the reports on a question, reset every player's retakes,
 * reset one player's retakes. Each removes records that cannot be recovered, so each requires `?confirm=true` (P3-17) and is audited by the
 * kernel's `request.write` row (the manager, or the owner of an acting key).
 *
 * `QualTest` checks no authority, so the policy is the whole gate. This also fixes the website's confused deputy on `clearreports` and
 * `getreports`, which authorize on a kingdom id the caller supplies and then act on any question id: here the kingdom of a question comes
 * from the question's own row (a parentless fact, so every refusal on `/qual-questions/...` is 404), and the retake routes use the kingdom
 * in the path (a plain path reference: a refused caller gets 403).
 *
 * Per-call status map (P3-06):
 *   clear_reports         QualTest::clearReports (always true): 0 -> 204; -1 (wrapper: unknown question) -> 404.
 *   reset_all_retakes     QualTest::resetAllRetakes (void): 0 -> 204.
 *   reset_player_retakes  QualTest::resetPlayerRetakes (void): 0 -> 204; -1 (wrapper: the player is unknown or their home kingdom is outside the
 *                         test kingdom's family) -> 404.
 * Domain request keys sent (P3-12): clearReports `question_id`; resetAllRetakes `kingdom_id`, `test_type` (path); resetPlayerRetakes `player_id`
 * (path), `kingdom_id`, `test_type` (path).
 */
final class QualTestsResetsWriteResource
{
    private const KINGDOM_POLICY = ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'];
    private const QUESTION_POLICY = ['name' => 'qualtest.manage', 'kingdom' => ['fact' => 'qual_question', 'id' => 'path.qual_question_id', 'field' => 'kingdom_id']];

    private const MANAGE_DOC = 'A kingdom\'s test managers are its editors, its Monarch, Regent, Prime Minister and GMR, the players named as '
        . 'test managers, and ORK admins; only they may call it.';

    #[OA\Delete(
        path: '/v2/qual-questions/{qual_question_id}/reports',
        operationId: 'deleteQualQuestionReports',
        summary: 'Clear the reports on a question',
        description: 'Deletes every player report filed against the question (after you have fixed or archived it). The reports cannot be recovered, so `?confirm=true` is required '
            . '(422 without it). Clearing a question with no reports is fine. Only managers of the kingdom that owns the question may call it; anyone else, and an unknown id, '
            . 'gets 404. ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/QualQuestionId'), new OA\Parameter(ref: '#/components/parameters/Confirm')],
        responses: [
            new OA\Response(response: 204, description: 'The reports were cleared.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::QUESTION_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/clearReports']]
    )]
    public function clearReports(Request $request, Context $ctx): Result
    {
        WriteSupport::requireConfirm($request);
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->clear_reports($request->params['qual_question_id']));

        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/retakes',
        operationId: 'deleteKingdomQualTestRetakes',
        summary: 'Reset every player\'s retakes',
        description: 'Zeroes the retake counter of every player for this kingdom\'s test, so everyone may retake up to the limit again. The counters cannot be recovered, so '
            . '`?confirm=true` is required (422 without it). It touches only this kingdom\'s counters for this test type, and never a player\'s attempts or results. '
            . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/Confirm')],
        responses: [
            new OA\Response(response: 204, description: 'The counters were reset.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::KINGDOM_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/resetAllRetakes']]
    )]
    public function resetAll(Request $request, Context $ctx): Result
    {
        WriteSupport::requireConfirm($request);
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->reset_all_retakes($request->params['kingdom_id'], (string) $request->params['type']));

        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/qual-tests/{type}/retakes/{player_id}',
        operationId: 'deleteKingdomQualTestRetake',
        summary: 'Reset one player\'s retakes',
        description: 'Zeroes one player\'s retake counter for this kingdom\'s test. The player\'s home kingdom must be this kingdom or share its family (its parent kingdom, or a '
            . 'principality of the same kingdom); a player of an unrelated kingdom, and an unknown player, are both 404. A player with no counter is fine. The counter cannot be '
            . 'recovered, so `?confirm=true` is required (422 without it). ' . self::MANAGE_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/Type'), new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/Confirm')],
        responses: [
            new OA\Response(response: 204, description: 'The counter was reset.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'qualtests:manage', 'ork-policy' => self::KINGDOM_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['QualTest/resetPlayerRetakes']]
    )]
    public function resetPlayer(Request $request, Context $ctx): Result
    {
        WriteSupport::requireConfirm($request);
        QualTestMapping::result($ctx->domain(\ApiDataQualTests::class)->reset_player_retakes($request->params['kingdom_id'], (string) $request->params['type'], $request->params['player_id']));

        return Result::noContent();
    }
}
