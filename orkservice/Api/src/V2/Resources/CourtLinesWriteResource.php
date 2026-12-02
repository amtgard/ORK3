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
use Ork\Api\V2\Support\CourtMapping;
use Ork\Api\V2\Support\CourtReadBack;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Court line writes (catalog section 11, task W-16.2 to W-16.3; rulings P3-39, P3-10, P3-13, P3-16): add, change, delete and set the status
 * of a line, and (W-16.3) its order, tracking and artisans. Staging, skipping, passing to local, bulk staging, prepopulation and finalize
 * are `CourtRunResource` (W-17).
 *
 * Authorization (P3-10): `Court::*` checks NOTHING, so the route's static policy is the whole gate: `court.manage` on the path court,
 * the same rule as `Court::canManage` on the court's own kingdom and park. A line id is proved to belong to the path court by a
 * fact reference (`court_line`, parent `path.court_id`): a line of another court is 404 whoever asks; a refused caller gets 403 for an
 * existing court and 404 for an unknown one (CO-4, a plain path reference). `ApiDataCourts` checks the line against the court again.
 *
 * Versions (P3-16): the line PATCH, DELETE and status carry `If-Match: "rv-<n>"`, the line's `etag` (its `row_version`). The handler
 * compares the header with the line's current version first (428 missing, 412 stale) and passes the number to the domain, which
 * guards the write with it (`updateAward`, `setAwardStatus`); a write that still loses a race is 412 too. `removeAward` takes no
 * version, so the DELETE compares just before the call and the residual race is documented. Every line in a response carries its new
 * `etag` in the body and a single line also in the `ETag` header.
 *
 * Per-call status map (P3-06), every call through `ApiDataCourts`, which returns the standard FLAT status:
 *   add_line          Court::addAward (a bare false or an agenda row): 0 -> 201 with the re-read line (200 when the recommendation or honor
 *                     was already on the court); 3 (complete court) -> 409; 4 (unknown recipient, an award of another kingdom, an unusable
 *                     recommendation, a citation that is a hidden recommendation's text) -> 422.
 *   update_line       Court::updateAward (bool): 0 -> 200; -1 -> 404; 3 -> 409 (a complete court, a given line) or, with `Stale`, 412; 4 -> 422.
 *   set_line_status   Court::setAwardStatus (bool): the same map.
 *   delete_line       Court::removeAward (bool): 0 -> 204; -1 -> 404; 3 (complete court, given line) -> 409.
 * Domain request keys sent (P3-12), built key by key from validated input, never the body: addAward `court_id` and `kingdom_id` (the
 * court's own), `mundane_id`, `kingdomaward_id`, `rank`, `rec_id`, `pass_to_local`, `notes`, `public_comment`, `caller_uid` (the ACTOR);
 * updateAward `Notes`, `PublicComment`, `PublicCommentCleared`, `PassToLocal`, `ScrollMakerId`, `RegaliaMakerId` (only the sent keys) and the
 * expected row version; setAwardStatus the status and the expected row version. A line's status and giver are never reachable through
 * the PATCH, and `staged`/`given` never through the status route (P3-39). None is a fetch-by-URL key.
 */
final class CourtLinesWriteResource
{
    private const COURT_POLICY = ['name' => 'court.manage', 'court' => 'path.court_id'];
    /** The line's own court, proved to be the path court (a line of another court is 404). */
    private const LINE_POLICY = [
        'name' => 'court.manage',
        'court' => ['fact' => 'court_line', 'id' => 'path.line_id', 'field' => 'court_id', 'parent' => 'path.court_id'],
    ];

    /**
     * The artisan's own court, proved to be the path court. That the artisan is credited on the PATH LINE is checked again by
     * `ApiDataCourts::delete_artisan` (an artisan of another line is 404), against the same `line_id` the artisan fact carries (P3-05).
     */
    private const ARTISAN_POLICY = [
        'name' => 'court.manage',
        'court' => ['fact' => 'court_artisan', 'id' => 'path.artisan_id', 'field' => 'court_id', 'parent' => 'path.court_id'],
    ];

    #[OA\Post(
        path: '/v2/courts/{court_id}/lines',
        operationId: 'createCourtLine',
        summary: 'Add a line to a court',
        description: 'Adds one award for one recipient to the end of the court\'s running order and returns it with its `etag`. Give a `recommendation_id` for '
            . 'a recommended award, or leave it out for a walk-on. The award must belong to the court\'s kingdom, the recommendation must be about the '
            . 'recipient and one the caller may see (one 422 answer for both, so a hidden recommendation never shows), and a citation may not be the '
            . 'text of a Monarchy Only recommendation. A recommendation that is already on the court, or the same recipient, award and rank, is not '
            . 'added twice: that live line comes back unchanged with 200, and that 200 ignores the request\'s notes, public comment, pass-to-local and rank. A deleted recommendation is refused like a hidden one. A complete court takes no new lines (409). Allowed for whoever manages courts '
            . 'there; anyone else gets 403 and an unknown court 404. An Idempotency-Key is optional: without one, a retried walk-on adds a second line.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtLineInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The line was added.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new line.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'ETag', description: 'The line\'s version, the `If-Match` value for changing or deleting it.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtLineEnvelope')
            ),
            new OA\Response(
                response: 200,
                description: 'The recommendation (or the same honor) was already on the court: the existing line, unchanged.',
                headers: [new OA\Header(header: 'ETag', description: 'The line\'s version.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtLineEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::COURT_POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-replaces' => ['Court/AddAward']]
    )]
    public function createCourtLine(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $in = $request->input['body'];
        $added = DomainResult::flat($ctx->domain(\ApiDataCourts::class)->add_line($ctx->actorId(), $courtId, [
            'recipient_id' => (int) $in['recipient_id'],
            'kingdom_award_id' => (int) $in['kingdom_award_id'],
            'rank' => (int) ($in['rank'] ?? 0),
            'recommendation_id' => (int) ($in['recommendation_id'] ?? 0),
            'pass_to_local' => ($in['pass_to_local'] ?? false) === true,
            'notes' => (string) ($in['notes'] ?? ''),
            'public_comment' => (string) ($in['public_comment'] ?? ''),
        ]))->orThrow();
        $id = (int) $added->detail();
        $line = CourtReadBack::line($ctx, $courtId, $id);
        if (($added->payload()['AlreadyOnCourt'] ?? false) === true) {
            return Result::ok($line, 'CourtLine', Subject::none())->withEtag($line['etag']);
        }

        return Result::created($line, 'CourtLine', "/api/v2/courts/$courtId/lines/$id", Subject::none())->withEtag($line['etag']);
    }

    #[OA\Patch(
        path: '/v2/courts/{court_id}/lines/{line_id}',
        operationId: 'updateCourtLine',
        summary: 'Update a court line',
        description: 'Changes a line\'s notes, citation, pass-to-local flag or scroll and regalia makers and returns it with its new `etag`; only the '
            . 'properties you send change (`null` clears a maker). `If-Match` is required and carries the line\'s `etag` from its body or an earlier '
            . 'write: when someone else changed the line since, nothing is changed and the answer is 412. The line\'s status and giver are not '
            . 'reachable here (see the status and staging routes). A citation may not be the text of a Monarchy Only recommendation (422), a maker must '
            . 'be a real player (422), and a complete court or a line that was already given cannot be changed (409). Allowed for whoever manages '
            . 'courts there; anyone else gets 403, and an unknown court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId'), new OA\Parameter(ref: '#/components/parameters/IfMatch')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtLinePatchInput')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The line as it now stands.',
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
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['Court/UpdateAward']]
    )]
    public function updateCourtLine(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        $in = $request->input['body'];
        $changes = [];
        foreach (['notes', 'public_comment', 'public_comment_cleared', 'pass_to_local', 'scroll_maker_id', 'regalia_maker_id'] as $k) {
            if (array_key_exists($k, $in)) {
                $changes[$k] = $in[$k];
            }
        }
        if ($changes === []) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body', 'code' => 'required', 'message' => 'Send at least one property to change.'],
            ]);
        }
        $data = $ctx->domain(\ApiDataCourts::class);
        $expected = self::expectedVersion($request, $data, $courtId, $lineId);
        $r = $data->update_line($courtId, $lineId, $changes, $expected);
        self::throwIfStale($r);
        DomainResult::flat($r)->orThrow();
        $line = CourtReadBack::line($ctx, $courtId, $lineId);

        return Result::ok($line, 'CourtLine', Subject::none())->withEtag($line['etag']);
    }

    #[OA\Delete(
        path: '/v2/courts/{court_id}/lines/{line_id}',
        operationId: 'deleteCourtLine',
        summary: 'Remove a line from a court',
        description: 'Removes a line and the artisans credited on it. `If-Match` is required and carries the line\'s `etag`: when someone else changed '
            . 'the line since, nothing is removed and the answer is 412. The version is read just before the removal, which the domain does not check '
            . 'itself, so a change made in that instant can still be lost. A complete court, or a line that was already given, cannot be changed (409). '
            . 'Allowed for whoever manages courts there; anyone else gets 403, and an unknown court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId'), new OA\Parameter(ref: '#/components/parameters/IfMatch')],
        responses: [
            new OA\Response(response: 204, description: 'The line was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 412, ref: '#/components/responses/Problem412'),
            new OA\Response(response: 428, ref: '#/components/responses/Problem428'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['Court/RemoveAward']]
    )]
    public function deleteCourtLine(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        $data = $ctx->domain(\ApiDataCourts::class);
        self::expectedVersion($request, $data, $courtId, $lineId); // 428 / 412 before anything is removed
        DomainResult::flat($data->delete_line($courtId, $lineId))->orThrow();

        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/courts/{court_id}/lines/{line_id}/status',
        operationId: 'setCourtLineStatus',
        summary: 'Set the status of a court line',
        description: 'Sets a line to `planned`, `announced` or `cancelled` and returns it with its new `etag`. `staged` is reached only through staging '
            . '(which captures the giver, rank and citation) and `given` only by finalizing the court, so neither is accepted. `If-Match` is required '
            . 'and carries the line\'s `etag`: when someone else changed the line since, nothing is changed and the answer is 412. A complete court or a '
            . 'line that was already given cannot be changed (409). Allowed for whoever manages courts there; anyone else gets 403, and an unknown court, '
            . 'or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId'), new OA\Parameter(ref: '#/components/parameters/IfMatch')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtLineStatusInput')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The line as it now stands.',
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
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-if-match' => true, 'ork-replaces' => ['Court/SetAwardStatus']]
    )]
    public function setCourtLineStatus(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        $data = $ctx->domain(\ApiDataCourts::class);
        $expected = self::expectedVersion($request, $data, $courtId, $lineId);
        $r = $data->set_line_status($courtId, $lineId, (string) $request->input['body']['status'], $expected);
        self::throwIfStale($r);
        DomainResult::flat($r)->orThrow();
        $line = CourtReadBack::line($ctx, $courtId, $lineId);

        return Result::ok($line, 'CourtLine', Subject::none())->withEtag($line['etag']);
    }

    #[OA\Put(
        path: '/v2/courts/{court_id}/lines/order',
        operationId: 'reorderCourtLines',
        summary: 'Reorder the agenda of a court',
        description: 'Sets the running order of the court, lines and notes together, and returns the court. List the entries top to bottom; they take the '
            . 'positions 10, 20, 30 and so on in that order, and an entry you leave out keeps its place, so list every line and note you want ordered. '
            . 'Every entry must be a line or note of this court and none may repeat (422, and nothing moves). A line that was already given never '
            . 'moves. There is no If-Match: the last order sent wins. A complete court cannot be reordered (409). Allowed for whoever manages courts '
            . 'there; anyone else gets 403 and an unknown court 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtLineOrderInput')),
        responses: [
            new OA\Response(response: 200, description: 'The court with its agenda in the new order.', content: new OA\JsonContent(ref: '#/components/schemas/CourtEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::COURT_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/ReorderAwards']]
    )]
    public function reorderCourtLines(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $entries = [];
        foreach ($request->input['body']['order'] as $e) {
            $entries[] = ['type' => (string) $e['type'], 'id' => (int) $e['id']];
        }
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->reorder_agenda($courtId, $entries))->orThrow();

        return Result::ok(CourtReadBack::court($ctx, $courtId), 'Court', Subject::none());
    }

    #[OA\Put(
        path: '/v2/courts/{court_id}/lines/{line_id}/tracking/{kind}',
        operationId: 'setCourtLineTracking',
        summary: 'Set the scroll or regalia tracking of a line',
        description: 'Sets how far the scroll (`kind` = `scroll`) or the regalia (`kind` = `regalia`) for a line has got: 0 not started, 1 in progress, '
            . '2 done. The value is set exactly as sent, which replaces the website\'s cycling button: a retry cannot move it on a second step. It does '
            . 'not change the line\'s version. A complete court cannot be changed (409). Allowed for whoever manages courts there; anyone else gets 403, '
            . 'and an unknown court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/CourtId'),
            new OA\Parameter(ref: '#/components/parameters/LineId'),
            new OA\Parameter(ref: '#/components/parameters/Kind'),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtLineTrackingInput')),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The line as it now stands.',
                headers: [new OA\Header(header: 'ETag', description: 'The line\'s version (unchanged by tracking).', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtLineEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/UpdateAwardTrackingStatus']]
    )]
    public function setCourtLineTracking(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->set_line_tracking($courtId, $lineId, (string) $request->params['kind'], (int) $request->input['body']['status']))->orThrow();
        $line = CourtReadBack::line($ctx, $courtId, $lineId);

        return Result::ok($line, 'CourtLine', Subject::none())->withEtag($line['etag']);
    }

    #[OA\Post(
        path: '/v2/courts/{court_id}/lines/{line_id}/artisans',
        operationId: 'createCourtLineArtisan',
        summary: 'Credit an artisan on a court line',
        description: 'Credits a player on the line, with what they contributed, and returns the artisan. The player must exist (422), a line credits at '
            . 'most 50 artisans and a complete court cannot be changed (409). The same player may be credited more than once. Crediting an artisan does '
            . 'not change the line\'s version, and there is no If-Match. Allowed for whoever manages courts there; anyone else gets 403, and an unknown '
            . 'court, or a line that is not on this court, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CourtArtisanInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The artisan was credited.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new artisan.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/CourtArtisanEnvelope')
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::LINE_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/AddArtisan']]
    )]
    public function createCourtLineArtisan(Request $request, Context $ctx): Result
    {
        $courtId = $request->params['court_id'];
        $lineId = $request->params['line_id'];
        $in = $request->input['body'];
        $data = $ctx->domain(\ApiDataCourts::class);
        $id = (int) DomainResult::flat($data->add_artisan($courtId, $lineId, (int) $in['player_id'], (string) ($in['contribution'] ?? '')))->orThrow()->detail();
        $a = $data->artisan_view($lineId, $id);
        if ($a === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Artisan not found');
        }

        return Result::created(CourtMapping::mapArtisan($a), 'CourtArtisan', "/api/v2/courts/$courtId/lines/$lineId/artisans/$id", Subject::none());
    }

    #[OA\Delete(
        path: '/v2/courts/{court_id}/lines/{line_id}/artisans/{artisan_id}',
        operationId: 'deleteCourtLineArtisan',
        summary: 'Remove an artisan credit from a court line',
        description: 'Removes one artisan credit from the line. A complete court cannot be changed (409). Allowed for whoever manages courts there; anyone '
            . 'else gets 403, and an unknown court, a line that is not on this court, or an artisan credited on another line, 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/CourtId'), new OA\Parameter(ref: '#/components/parameters/LineId'), new OA\Parameter(ref: '#/components/parameters/ArtisanId')],
        responses: [
            new OA\Response(response: 204, description: 'The artisan credit was removed.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'courts:write', 'ork-policy' => self::ARTISAN_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Court/RemoveArtisan']]
    )]
    public function deleteCourtLineArtisan(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataCourts::class)->delete_artisan($request->params['court_id'], $request->params['line_id'], $request->params['artisan_id']))->orThrow();

        return Result::noContent();
    }

    /**
     * Compares the request's `If-Match` with the line's current version (428 when missing, 412 when stale: P3-16) and returns the
     * version to hand the domain. `If-Match: *` matches any line and is passed as the version just read.
     */
    private static function expectedVersion(Request $request, \ApiDataCourts $data, int $courtId, int $lineId): int
    {
        $line = $data->line_row($courtId, $lineId);
        if ($line === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Court line not found');
        }
        WriteSupport::ifMatch($request, CourtMapping::lineEtag($line['row_version']));

        return WriteSupport::parseRv((string) $request->header('if-match')) ?? $line['row_version'];
    }

    /** A versioned write that lost a race: the domain refused and the line's version had moved. */
    private static function throwIfStale(array $r): void
    {
        if (!empty($r['Stale'])) {
            throw new Problem(412, ErrorCodes::STALE_RESOURCE, 'Stale resource', 'The line changed since you read it; fetch it again and retry.');
        }
    }
}
