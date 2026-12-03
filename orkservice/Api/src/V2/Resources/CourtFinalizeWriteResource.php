<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * Finalizing a court (catalog section 11, task W-17.3; rulings P3-40, P3-10): every staged line is granted on the player's record, the
 * honours' recommendation clusters are closed, and the court is completed. The whole sequence is `ApiDataCourts::finalize_court` (plan
 * section 4 item 7: no orchestration in a handler); this handler validates, calls it once and presents the outcome.
 *
 * Authorization (P3-10): `Court::*` checks NOTHING, so `court.manage` on the path court is the gate for the route (403 to a refused
 * caller for an existing court, 404 for an unknown one, CO-4). Each grant is also made with the caller's token through
 * `Player::AddAward`, which authorizes on the RECIPIENT's home park: a recipient outside the caller's authority is a per-line `error`
 * (`not_authorized`), never a 403 for the whole court (website parity, P3-40b).
 *
 * Idempotency is required (catalog). A replay with the same key returns the stored answer; a run with a new key is safe too, because
 * each line is claimed atomically and only lines still staged are tried, and a run on a completed court is 409 with nothing written.
 *
 * Per-call status map (P3-06): finalize_court (FLAT; partial success is Status 0): 0 -> 200 `CourtFinalization`; -1 -> 404; 3 (a draft
 * court, a court dated after today, or a court already complete) -> 409; `Busy` (another finalize of this court held its lock past the wait) -> 503 with
 * Retry-After. Inside it, per line: Court::commitStagedAward (`ok`, `noop`, `duplicate`, `error` with the domain's text, mapped to a
 * fixed code and message, never echoed), ApiDataRecommendations::close_granted_cluster (W-15's close path, under the honour lock; a failure or open members is a cluster warning),
 * Court::setCourtFinalized (void).
 * Domain request keys sent (P3-12), all server-derived: commitStagedAward the line id with `Token` (the caller's), `Row` (the domain's
 * own staged read) and `EventId` (the court's occurrence's event); AddAward (inside commitStagedAward) takes every field from the line
 * and the court; close_granted_cluster the actor, `Token`, the committed line's recipient, kingdom award and rank, and the new award's date (DeleteAwardRecommendation `Token`, `RecommendationsId`, `Granted` = 1 per member); setCourtFinalized
 * the court id and the ACTOR. The only input is `skip_remaining`. None is a fetch-by-URL key.
 */
final class CourtFinalizeWriteResource
{
    private const COURT_POLICY = ['name' => 'court.manage', 'court' => 'path.court_id'];

    #[OA\Post(
        path: '/v2/courts/{court_id}/finalize',
        operationId: 'finalizeCourt',
        summary: 'Finalize a court',
        description: 'The last step of a court: grants every staged line on the recipients\' records (dated the court\'s date, given by the giver each '
            . 'line names), closes the honour\'s other open recommendations made on or before the court\'s date that the caller can see (newer ones stay open), and completes the court. Set `skip_remaining` to cancel the '
            . 'lines still planned or announced first. The answer lists each line with `ok`, `noop`, `duplicate`, `skipped` (unstaged by someone else meanwhile) or `error`. Partial success is normal and '
            . 'still 200: when any line is `error`, `completed` is false, the court stays published and the failed lines stay staged, so fix or skip them '
            . 'and finalize again; only lines still staged are tried, so a line is never granted twice. Each grant is made as the caller, and needs '
            . 'authority over the recipient\'s home park: a recipient outside it is a per-line `not_authorized` error, not a 403. The same honour twice in '
            . 'one run, or already on the player\'s record for the court\'s date, is granted once and the extra line cancelled (`duplicate`). A line marked '
            . 'given with no award linked is reported `needs_review` and never granted again. A finalize waits for a grant of the same honour made at the '
            . 'same moment, so the two never both grant it. An Idempotency-Key is required. The court must be published and dated today or earlier (a draft, a court '
            . 'dated after today, or a court already complete, is 409). Allowed for whoever manages courts there; anyone else gets 403 and an unknown court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(ref: '#/components/schemas/CourtFinalizeInput')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The court was finalized, completely or in part (see `completed`).',
                headers: [new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true']))],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtFinalizationEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::COURT_POLICY, 'ork-cost' => 25, 'ork-idempotent' => 'required', 'ork-replaces' => ['Court/FinalizeCourt']]
    )]
    public function finalizeCourt(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $body = $request->input['body'] ?? [];
        $skip = is_array($body) && ($body['skip_remaining'] ?? false) === true;
        $r = $ctx->domain(\ApiDataCourts::class)->finalize_court($courtId, $ctx->actorId(), $ctx->token(), $skip);
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'This court is being finalized by another request; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataAwards::BUSY_RETRY_AFTER,
            ]);
        }
        $d = DomainResult::flat($r)->orThrow()->detail();

        return Result::ok([
            'court_id' => $courtId,
            'completed' => (bool) $d['completed'],
            'status' => $d['completed'] ? 'complete' : 'published',
            'committed' => (int) $d['committed'],
            'cancelled' => (int) $d['cancelled'],
            'lines' => $d['lines'],
            'cluster_warnings' => $d['cluster_warnings'],
        ], 'CourtFinalization', Subject::none());
    }
}
