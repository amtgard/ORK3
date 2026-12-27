<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\CourtLineVersion;
use Ork\Api\V2\Support\CourtReadBack;

/**
 * Running court, line by line (catalog section 11, tasks W-17.1 and W-17.2; rulings P3-40, P3-16, P3-10): stage a line (who gave it,
 * rank and citation), undo the stage, skip it, or pass a recommendation-backed line to the recipient's local park; stage every planned
 * line at once, and copy what the last completed court left ungiven. Finalize is `CourtFinalizeWriteResource`.
 *
 * Authorization (P3-10): `Court::*` checks NOTHING, so the route's static policy is the whole gate: `court.manage` on the line's own
 * court, proved to be the path court by the `court_line` fact (a line of another court is 404 whoever asks; a refused caller gets 403
 * for an existing court and 404 for an unknown one, CO-4). The one exception is pass to local, where the recommendation's own rule
 * (`SetRecommendationPassedToLocal`: kingdom create over the RECIPIENT's kingdom) also applies, so the stricter of the two stands (P3-20).
 *
 * Versions (P3-16): stage, unstage and skip carry `If-Match: "rv-<n>"`; the handler compares first (428 missing, 412 stale) and passes
 * the number to the domain (`stageAward`, `unstageAward`, `skipAward` check it in the same statement that writes), and a write that still loses a race
 * is 412 too. Pass to local takes no `If-Match` (catalog). Each answer carries the line's new `etag`.
 *
 * Per-call status map (P3-06), every call through `ApiDataCourts`, which returns the standard FLAT status:
 *   stage_line          Court::stageAward (bool, versioned): 0 -> 200 line; -1 -> 404; 3 (complete or draft court; a line already staged,
 *                       given or skipped; a recommendation granted or dismissed since) -> 409, with `Stale` -> 412; 4 (unknown giver, a
 *                       Legend giver at a court held today or later, a hidden recommendation's text as the citation) -> 422.
 *   unstage_line        Court::unstageAward (bool, versioned): 0 -> 200 line; -1 -> 404; 3 (not staged, complete or draft court) -> 409,
 *                       with `Stale` -> 412.
 *   skip_line           Court::skipAward (bool, versioned): 0 -> 200 line; -1 -> 404; 3 (given, complete or draft court) -> 409, `Stale` -> 412.
 *   bulk_stage          Court::getCourtGiverOptions, bulkStagePlanned (count), countStagedAwards: 0 -> 200 outcome; -1 -> 404; 3 (complete
 *                       or draft court, no default giver, a Legend default giver at a court held today or later) -> 409.
 *   prepopulate_court   Court::getUngrantedFromLastCourt, getCourtAwardKeys, addAward per row (agenda row or false): 0 -> 200 outcome;
 *                       -1 -> 404; 3 (complete or draft court) -> 409. A refused row is counted as skipped, never an error.
 *   pass_line_to_local  Player::SetRecommendationPassedToLocal (FLAT: 0; 5 refused; 4 hidden or unknown recommendation, answered 5) then
 *                       Court::removeAward (bool): 0 -> 204; -1 -> 404; 3 (walk-on, staged, given or skipped line, closed recommendation,
 *                       complete court) -> 409; 5 -> 403.
 * Domain request keys sent (P3-12), built from validated input, never the body: stageAward line id, `given_by_mundane_id`,
 * `public_comment` (the line's own when none is sent), `rank` (the line's own when none is sent) and the expected row version;
 * unstageAward and skipAward the line id and the expected row version; SetRecommendationPassedToLocal `Token` (the caller's),
 * `RecommendationsId` (read from the line, never the body) and `Passed` = 1 (fixed); bulkStagePlanned the court id and the court's default
 * giver (server-derived); addAward the court id and its own kingdom, the recipient, award, rank, recommendation, pass-to-local, notes
 * and citation of the last court's line (server-read), `enrich` = false and `caller_uid` = the ACTOR. None is a fetch-by-URL key.
 */
final class CourtRunResource
{
    private const COURT_POLICY = ['name' => 'court.manage', 'court' => 'path.court_id'];

    /** The line's own court, proved to be the path court (a line of another court is 404). */
    private const LINE_POLICY = [
        'name' => 'court.manage',
        'court' => ['fact' => 'court_line', 'id' => 'path.line_id', 'field' => 'court_id', 'parent' => 'path.court_id'],
    ];

    #[OA\Post(
        path: '/v2/courts/{court_id}/lines/{line_id}/stage',
        operationId: 'stageCourtLine',
        summary: 'Stage a court line (record who gave it)',
        description: 'Records that the award on this line was given at court: who conferred it (`given_by_id`), the rank and the citation, and marks the line '
            . '`staged`. Nothing reaches the player\'s record yet: finalizing the court commits every staged line. Leave `rank` or `public_comment` out to '
            . 'keep the line\'s own. `If-Match` is required and carries the line\'s `etag`: when someone else changed the line since, nothing is changed and '
            . 'the answer is 412. The court must be published; a complete court, a draft, and a line that is already staged, given or skipped are 409, as is '
            . 'a line whose recommendation was granted or dismissed since it was planned. The giver must be a real player, a Legend only at a court held '
            . 'before today, and the citation may not be the text of a Monarchy Only recommendation (422). Allowed for whoever manages courts there; '
            . 'anyone else gets 403, and an unknown court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId'), new OA\Parameter(ref: '#/components/parameters/IfMatch')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtLineStageInput')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The line, now staged.',
                headers: [new OA\Header(header: 'ETag', description: 'The line\'s new version.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtLineEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 412, ref: '#/components/responses/Problem412'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 428, ref: '#/components/responses/Problem428'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['Court/StageAward']]
    )]
    public function stageCourtLine(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        $in = $request->input['body'];
        $data = $ctx->domain(\ApiDataCourts::class);
        $expected = CourtLineVersion::expected($request, $data, $courtId, $lineId);
        $r = $data->stage_line($ctx->actorId(), $courtId, $lineId, [
            'given_by_id' => (int) $in['given_by_id'],
            'rank' => array_key_exists('rank', $in) ? (int) $in['rank'] : null,
            'public_comment' => array_key_exists('public_comment', $in) ? (string) $in['public_comment'] : null,
        ], $expected);

        return self::answer($ctx, $r, $courtId, $lineId);
    }

    #[OA\Delete(
        path: '/v2/courts/{court_id}/lines/{line_id}/stage',
        operationId: 'deleteCourtLineStage',
        summary: 'Unstage a court line',
        description: 'Undoes a stage before the court is finalized: the line goes back to `planned` and the giver it captured is cleared; its public comment stays. '
            . '`If-Match` is required and carries the line\'s `etag`: when someone else changed the line since, nothing is changed and the answer is 412. '
            . 'Only a staged line can be unstaged (409 otherwise), and the court must be published (a complete court or a draft is 409). Allowed for whoever '
            . 'manages courts there; anyone else gets 403, and an unknown court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId'), new OA\Parameter(ref: '#/components/parameters/IfMatch')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The line, planned again.',
                headers: [new OA\Header(header: 'ETag', description: 'The line\'s new version.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtLineEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 412, ref: '#/components/responses/Problem412'),
            new OA\Response(response: 428, ref: '#/components/responses/Problem428'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['Court/UnstageAward']]
    )]
    public function deleteCourtLineStage(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        $data = $ctx->domain(\ApiDataCourts::class);
        $expected = CourtLineVersion::expected($request, $data, $courtId, $lineId);

        return self::answer($ctx, $data->unstage_line($courtId, $lineId, $expected), $courtId, $lineId);
    }

    #[OA\Post(
        path: '/v2/courts/{court_id}/lines/{line_id}/skip',
        operationId: 'skipCourtLine',
        summary: 'Skip a court line',
        description: 'Marks the line `cancelled`: it was not given at this court and is not committed when the court is finalized. A staged line can be '
            . 'skipped too. `If-Match` is required and carries the line\'s `etag`: when someone else changed the line since, nothing is changed and the '
            . 'answer is 412. A line that was already given cannot be skipped, and the court must be published (a complete court or a draft is 409). '
            . 'Allowed for whoever manages courts there; anyone else gets 403, and an unknown court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId'), new OA\Parameter(ref: '#/components/parameters/IfMatch')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The line, now skipped.',
                headers: [new OA\Header(header: 'ETag', description: 'The line\'s new version.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtLineEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 412, ref: '#/components/responses/Problem412'),
            new OA\Response(response: 428, ref: '#/components/responses/Problem428'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['Court/SkipAward']]
    )]
    public function skipCourtLine(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        $data = $ctx->domain(\ApiDataCourts::class);
        $expected = CourtLineVersion::expected($request, $data, $courtId, $lineId);

        return self::answer($ctx, $data->skip_line($courtId, $lineId, $expected), $courtId, $lineId);
    }

    #[OA\Post(
        path: '/v2/courts/{court_id}/lines/{line_id}/pass-to-local',
        operationId: 'passCourtLineToLocal',
        summary: 'Pass a court line to the local park',
        description: 'Hands a recommendation-backed line down to the recipient\'s home park: the recommendation is marked passed to local (its park\'s '
            . 'officers are notified and can now see it) and the line is removed from this court. The recommendation\'s own rule applies on top of '
            . 'managing the court: only an officer with create authority over the recipient\'s kingdom may pass it (403 otherwise, also for a '
            . 'recommendation the caller may not see). A walk-on, a line that is already staged, given or skipped, and a line whose recommendation was '
            . 'granted or dismissed are 409, and nothing is written. A complete court is 409; a draft court may pass lines. There is no If-Match. '
            . 'Allowed for whoever manages courts there; anyone else gets 403, and an unknown court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId')],
        responses: [
            new OA\Response(response: 204, description: 'The recommendation was passed to the local park and the line removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/PassAwardToLocal']]
    )]
    public function passCourtLineToLocal(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->pass_line_to_local($ctx->actorId(), $request->params['court_id'], $request->params['line_id'], $ctx->token()))->orThrow();

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/courts/{court_id}/staging/bulk',
        operationId: 'bulkStageCourtLines',
        summary: 'Stage every planned line of a court',
        description: 'Stages every `planned` line at once, as the website\'s "record grants" does in plan mode, crediting the court\'s default giver (its '
            . 'Monarch: the park\'s for a park court, else the kingdom\'s) on each line that has no giver yet; ranks and citations stay as planned and '
            . '`announced` lines are left alone. Answers with the counts and every line of the court with its new `etag`. Running it again stages only '
            . 'lines planned since. The court must be published (a complete court or a draft is 409), and a court with no Monarch to credit, or whose '
            . 'Monarch is a Legend at a court held today or later, is 409: stage those lines one by one. Allowed for whoever manages courts there; anyone '
            . 'else gets 403 and an unknown court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The lines were staged.', content: new OA\JsonContent(ref: '#/components/schemas/CourtBulkStagingEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::COURT_POLICY, 'ork-cost' => 5, 'ork-replaces' => ['Court/BulkStagePlanned']]
    )]
    public function bulkStageCourtLines(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $d = DomainResult::flat($ctx->domain(\ApiDataCourts::class)->bulk_stage($courtId))->orThrow()->detail();

        return Result::ok([
            'staged' => (int) $d['staged'],
            'staged_count' => (int) $d['staged_count'],
            'given_by_id' => (int) $d['given_by_id'],
            'lines' => CourtReadBack::court($ctx, $courtId)['lines'],
        ], 'CourtBulkStaging', Subject::none());
    }

    #[OA\Post(
        path: '/v2/courts/{court_id}/prepopulations',
        operationId: 'createCourtPrepopulation',
        summary: 'Copy the last court\'s ungiven lines onto a court',
        description: 'Copies onto this court, as `planned` lines, what the last completed court at the same level (the same kingdom, and the same park or '
            . 'none) left ungiven and the recipient still does not hold. A line already on this court (the same recipient, award and rank) is left alone, '
            . 'so running it again adds nothing new. A line whose recommendation was granted or dismissed since, or is a Monarchy Only recommendation the '
            . 'caller may not see, is skipped and counted. Answers with the counts and every line of the court. The court must be published (a complete '
            . 'court or a draft is 409). Allowed for whoever manages courts there; anyone else gets 403 and an unknown court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        responses: [
            new OA\Response(response: 200, description: 'The lines were copied.', content: new OA\JsonContent(ref: '#/components/schemas/CourtPrepopulationEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::COURT_POLICY, 'ork-cost' => 5, 'ork-replaces' => ['Court/PrepopulateFromLastCourt']]
    )]
    public function createCourtPrepopulation(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $d = DomainResult::flat($ctx->domain(\ApiDataCourts::class)->prepopulate_court($ctx->actorId(), $courtId))->orThrow()->detail();

        return Result::ok([
            'added' => (int) $d['added'],
            'skipped' => (int) $d['skipped'],
            'lines' => CourtReadBack::court($ctx, $courtId)['lines'],
        ], 'CourtPrepopulation', Subject::none());
    }

    /** A versioned line write's answer: 412 when it lost a race, the standard map otherwise, then the line re-read with its new `etag`. */
    private static function answer(Context $ctx, array $r, int $courtId, int $lineId): Result
    {
        CourtLineVersion::throwIfStale($r);
        DomainResult::flat($r)->orThrow();
        $line = CourtReadBack::line($ctx, $courtId, $lineId);

        return Result::ok($line, 'CourtLine', Subject::none())->withEtag($line['etag']);
    }
}
