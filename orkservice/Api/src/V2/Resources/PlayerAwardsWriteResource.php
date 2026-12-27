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
use Ork\Api\V2\Support\EventVisibility;
use Ork\Api\V2\Support\PlayerAwardMapping;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Player award writes (catalog section 3, task W-03): grant, change, delete, revoke and reactivate, revoke all
 * (`?confirm=true`, P3-17), and reconcile a historical award. Every route is policy `player.officer` on the path player
 * (role `create`, as the domain checks, except revoke-all and reconcile which the domain gates on `edit`); a
 * `player_award_id` that is not the path player's is 404 through the `award_row` fact (reactivation through its owner_id). The domain re-checks authority with the actor's token, including the
 * Legend rule (403).
 *
 * Status shapes (P3-06): everything goes through ApiDataAwards, which answers the standard FLAT status. The legacy
 * Player::AddAward is FLAT with the new id in `AwardId`; reading it as nested (`Status['Status']`) once made a
 * successful grant look failed and the officer granted it again.
 */
final class PlayerAwardsWriteResource
{
    private const OFFICER_CREATE = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'create'];
    private const OFFICER_EDIT = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'];
    /** An award id under the path player: 404 unless the award row is held by that player (P3 item 7). */
    private const AWARD_CREATE = [
        'name' => 'player.officer',
        'player' => ['fact' => 'award_row', 'id' => 'path.player_award_id', 'field' => 'player_id', 'parent' => 'path.player_id'],
        'role' => 'create',
    ];
    /**
     * Reactivation (CL-P3A, W-03 C-1): a revoked award is held by nobody, so it is tied to the path player through the fact's
     * owner_id (the holder, else stripped_from). An award held by the path player passes here and is 409 in the wrapper.
     */
    private const AWARD_OWNER_CREATE = [
        'name' => 'player.officer',
        'player' => ['fact' => 'award_row', 'id' => 'path.player_award_id', 'field' => 'owner_id', 'parent' => 'path.player_id'],
        'role' => 'create',
    ];
    /**
     * RT-45 (H-13 R-1, accepted as website parity, W-03 ruling): ApiDataAwards revoke, revoke-all, delete and update do not
     * call authority_covered, unlike the player edit and moderation writes.
     */
    private const RT45 = ' As on the website, the player\'s own grants and offices are not weighed here: a park officer may take away '
        . 'or change the awards of a player with more authority than theirs (a Monarch homed in their park, for example), although '
        . 'they may not edit or deactivate that player.';
    private const AWARD_EDIT = [
        'name' => 'player.officer',
        'player' => ['fact' => 'award_row', 'id' => 'path.player_award_id', 'field' => 'player_id', 'parent' => 'path.player_id'],
        'role' => 'edit',
    ];

    #[OA\Post(
        path: '/v2/players/{player_id}/awards',
        operationId: 'createPlayerAward',
        summary: 'Grant an award to a player',
        description: 'Records an award or title for the player and returns the new record with what the grant did besides. The award must '
            . 'belong to the player\'s kingdom (or a principality of the same kingdom); an `event_id` must be an event the caller may see, '
            . 'from any kingdom, and sent alone it also records the park and kingdom that host it. The record is entered by the signed-in officer; `given_by_id` names who gave it. With `recommendation_id`, '
            . 'the same call does what the website\'s grant from the Recommendations Manager does: a Monarchy Only recommendation\'s reason is '
            . 'never saved as the note, open court lines for the honor on courts the caller manages are marked given or cancelled '
            . '(`court_action`) and linked to the new record, and the recommendation is closed as granted together with the others for the same '
            . 'player, award and rank that the caller may see and that were made on or before the grant\'s date (their authors are notified; '
            . '`cluster_warning` counts the visible ones left open, never one the caller may not see). A grant from a recommendation must be for '
            . 'the recommended award, at its rank or higher (422); a recommendation the caller may not see (Monarchy Only, or a kingdom that keeps recommendations private and over '
            . 'which the caller has no create authority) is 422 on `recommendation_id` as for an unknown id; one that is '
            . 'already granted or dismissed, or a ladder award or title the player already holds at that rank, is 409 (`already_awarded` on the field). '
            . 'Grants of the same award and rank to the same player are serialised: two officers working the same backlog cannot grant it '
            . 'twice, and a grant that waits too long for another is 503 with Retry-After. Without a recommendation, if the player already '
            . 'has the same ladder award or title at the same rank on the same date the grant is still saved and `duplicate_warning` says so. '
            . 'Only officers with create authority over the player\'s home park (or its kingdom) and ORK admins may call this; a Legend\'s '
            . 'awards only kingdom officers and admins (403). Idempotency-Key is required: a retry with the same key replays the first '
            . 'response and never grants twice. Pass any `recommendation_id` of a group that `GET /v2/recommendations` returns: the group\'s other recommendations for that award and rank are closed with it. `given_by_id` is the player who conferred the award, usually the Monarch (`GET /v2/kingdoms/{kingdom_id}/officers`).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardGrantInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The award was granted.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new award record.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/PlayerAwardGrantEnvelope')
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
        x: [
            'ork-scope' => 'awards:write',
            'ork-policy' => self::OFFICER_CREATE,
            'ork-cost' => 1,
            'ork-idempotent' => 'required',
            'ork-replaces' => ['Player/AddAward'],
        ]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $in = $request->input['body'];
        self::onePlace($in);
        self::visibleEvent($ctx, $in);
        $recId = (int) ($in['recommendation_id'] ?? 0);
        if (isset($in['court_action']) && $recId <= 0) {
            throw self::fieldProblem('court_action', 'invalid', 'court_action applies only to a grant from a recommendation (recommendation_id).');
        }

        $r = $ctx->domain(\ApiDataAwards::class)->grant_with_reconciliation([
            'recipient_id' => $playerId,
            'kingdom_award_id' => (int) $in['kingdom_award_id'],
            'rank' => (int) ($in['rank'] ?? 0),
            'date' => (string) $in['date'],
            'given_by_id' => (int) $in['given_by_id'],
            'note' => (string) ($in['note'] ?? ''),
            'park_id' => (int) ($in['park_id'] ?? 0),
            'kingdom_id' => (int) ($in['kingdom_id'] ?? 0),
            'event_id' => (int) ($in['event_id'] ?? 0),
            'recommendation_id' => $recId,
            'court_action' => (string) ($in['court_action'] ?? 'leave'),
        ], $ctx->actorId(), $ctx->token());
        $awardId = (int) self::unwrap($r)->payload()['AwardId'];

        // Built only from what the wrapper read inside its transaction: nothing after the commit may fail this request,
        // or the idempotency record would be dropped and a retry would grant again.
        return Result::created([
            'award' => PlayerAwardMapping::mapAward($r['Row']),
            'duplicate_warning' => isset($r['DuplicateDate'])
                ? 'This player already had this award recorded on ' . $r['DuplicateDate'] . '. The grant was saved; revoke one of them if it is a duplicate.'
                : null,
            'note_withheld' => (bool) $r['NoteWithheld'],
            'court_action' => $recId > 0 ? (($in['court_action'] ?? 'leave') === 'remove' ? 'remove' : 'leave') : null,
            'court_lines' => (int) $r['CourtLines'],
            'court_warning' => $r['CourtWarning'],
            'recommendations_resolved' => (int) $r['ClusterResolved'],
            'cluster_warning' => $r['ClusterWarning'],
        ], 'PlayerAwardGrant', "/api/v2/players/$playerId/awards/$awardId", Subject::player($playerId));
    }

    #[OA\Patch(
        path: '/v2/players/{player_id}/awards/{player_award_id}',
        operationId: 'updatePlayerAward',
        summary: 'Change an award record',
        description: 'Changes the properties sent and leaves the others as they are (`note: null` clears the note); returns the record. '
            . 'The place is one group: sending `park_id`, `kingdom_id` or `event_id` replaces the whole place with what was sent, and an '
            . 'award at an event also takes the park and kingdom that host it. The award itself is not changed here. Only officers with create authority over the '
            . 'player\'s home park (or its kingdom) and ORK admins may call this; a Legend\'s awards only kingdom officers and admins (403). '
            . 'An award id that is not this player\'s is 404. Two concurrent changes to the same record: the last one wins.' . self::RT45,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/PlayerAwardId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardUpdateInput')),
        responses: [
            new OA\Response(response: 200, description: 'The changed award record.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerAwardEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::AWARD_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Player/UpdateAward']]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $awardId = $request->params['player_award_id'];
        $in = $request->input['body'];
        self::onePlace($in);
        self::visibleEvent($ctx, $in);
        self::unwrap($ctx->domain(\ApiDataAwards::class)->update_award($awardId, $in, $ctx->token()));
        return Result::ok(PlayerAwardMapping::mapAward(self::row($ctx, $awardId)), 'PlayerAward', Subject::player($playerId));
    }

    #[OA\Delete(
        path: '/v2/players/{player_id}/awards/{player_award_id}',
        operationId: 'deletePlayerAward',
        summary: 'Delete an award record',
        description: 'Deletes the award record outright (recorded in the ORK audit trail with its content). To take an award away from a '
            . 'player and keep the record, revoke it instead. Only officers with create authority over the player\'s home park (or its '
            . 'kingdom) and ORK admins may call this; a Legend\'s awards only kingdom officers and admins (403). An award id that is not '
            . 'this player\'s is 404.' . self::RT45,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/PlayerAwardId')],
        responses: [
            new OA\Response(response: 204, description: 'The award record was deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::AWARD_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Player/RemoveAward']]
    )]
    public function delete(Request $request, Context $ctx): Result
    {
        self::unwrap($ctx->domain(\ApiDataAwards::class)->remove_award($request->params['player_award_id'], $ctx->token()));
        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/awards/{player_award_id}/reconciliation',
        operationId: 'setPlayerAwardReconciliation',
        summary: 'Reconcile a historical award record',
        description: 'Corrects a historical award record (the reconciliation page: GET /v2/players/{player_id}/awards/reconciliation lists '
            . 'the ones that still need it): the award, rank, giver, note and place. Properties not sent keep their stored value '
            . '(`note: null` clears the note); the date is never changed. A new `kingdom_award_id` must belong to the player\'s kingdom (or '
            . 'a principality of the same kingdom) and clears a custom name. The record is marked as entered by the signed-in officer. '
            . 'Returns the record. Only officers with edit authority over the player\'s home park (or its kingdom) and ORK admins may call '
            . 'this; a Legend\'s awards only kingdom officers and admins (403). An award id that is not this player\'s is 404. Two '
            . 'concurrent changes to the same record: the last one wins.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/PlayerAwardId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardReconciliationInput')),
        responses: [
            new OA\Response(response: 200, description: 'The reconciled award record.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerAwardEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::AWARD_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Player/ReconcileAward']]
    )]
    public function reconcile(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $awardId = $request->params['player_award_id'];
        $in = $request->input['body'];
        self::onePlace($in);
        self::visibleEvent($ctx, $in);
        self::unwrap($ctx->domain(\ApiDataAwards::class)->reconcile_award($awardId, $in, $ctx->token()));
        return Result::ok(PlayerAwardMapping::mapAward(self::row($ctx, $awardId)), 'PlayerAward', Subject::player($playerId));
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/awards/{player_award_id}/revocation',
        operationId: 'setPlayerAwardRevocation',
        summary: 'Revoke an award from a player',
        description: 'Takes the award away from the player and keeps the record, with the reason, among the player\'s revoked awards '
            . '(GET /v2/players/{player_id}/awards/revoked). It no longer appears on the player\'s awards. Undo it with DELETE on the same '
            . 'path. Only officers with create authority over the player\'s home park (or its kingdom) and ORK admins may call this; a '
            . 'Legend\'s awards only kingdom officers and admins (403). An award id that is not one this player holds is 404.' . self::RT45,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/PlayerAwardId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardRevocationInput')),
        responses: [
            new OA\Response(response: 204, description: 'The award was revoked.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::AWARD_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Player/RevokeAward']]
    )]
    public function setRevocation(Request $request, Context $ctx): Result
    {
        $reason = trim((string) $request->input['body']['revocation']);
        DomainResult::flat($ctx->domain(\ApiDataAwards::class)->revoke_award($request->params['player_award_id'], $reason, $ctx->token()))->orThrow();
        return Result::noContent();
    }

    #[OA\Delete(
        path: '/v2/players/{player_id}/awards/{player_award_id}/revocation',
        operationId: 'deletePlayerAwardRevocation',
        summary: 'Reactivate a revoked award',
        description: 'Gives a revoked award back to the player it was taken from and clears the revocation reason and date. The id is one '
            . 'of the player\'s revoked awards (GET /v2/players/{player_id}/awards/revoked): an award that was never this player\'s is 404, '
            . 'one they hold that is not revoked is 409. Only officers with create authority over the player\'s home park (or its kingdom) '
            . 'and ORK admins may call this; a Legend\'s awards only kingdom officers and admins (403).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/PlayerAwardId')],
        responses: [
            new OA\Response(response: 204, description: 'The award was given back.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        // The award_row fact's owner_id ties a revoked award to the player it was stripped from; ApiDataAwards::reactivate_award
        // still re-reads the row (404 unless revoked from this player, 409 if held and not revoked).
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::AWARD_OWNER_CREATE, 'ork-cost' => 1, 'ork-replaces' => ['Player/ReactivateAward']]
    )]
    public function deleteRevocation(Request $request, Context $ctx): Result
    {
        DomainResult::flat($ctx->domain(\ApiDataAwards::class)->reactivate_award(
            $request->params['player_award_id'],
            $request->params['player_id'],
            $ctx->token()
        ))->orThrow();
        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/players/{player_id}/awards/revocations',
        operationId: 'createPlayerAwardRevocations',
        summary: 'Revoke every award a player holds',
        description: 'Takes every award and title the player holds away from them, all with the same reason, in one transaction; the '
            . 'records stay among the player\'s revoked awards. Returns how many were revoked (0 when the player held none). Because one '
            . 'call strips a whole record, `?confirm=true` is required (422 without it). Only officers with edit authority over the '
            . 'player\'s home park (or its kingdom) and ORK admins may call this; a Legend\'s awards only kingdom officers and admins (403).'
            . self::RT45,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/Confirm')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/AwardRevocationInput')),
        responses: [
            new OA\Response(response: 200, description: 'The awards were revoked.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerAwardRevocationsEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'awards:write', 'ork-policy' => self::OFFICER_EDIT, 'ork-cost' => 1, 'ork-replaces' => ['Player/RevokeAllAwards']]
    )]
    public function revokeAll(Request $request, Context $ctx): Result
    {
        WriteSupport::requireConfirm($request);
        $playerId = $request->params['player_id'];
        $reason = trim((string) $request->input['body']['revocation']);
        $r = $ctx->domain(\ApiDataAwards::class)->revoke_all_awards($playerId, $reason, $ctx->token());
        DomainResult::flat($r)->orThrow();
        return Result::ok(['revoked' => (int) $r['Revoked']], 'PlayerAwardRevocations', Subject::player($playerId));
    }

    /**
     * An ApiDataAwards result as a DomainResult, or the Problem it stands for. A 422 that names its input becomes a
     * field error on `body.<field>`; a 409 that names its input and a code (`already_awarded`) carries it as a field error;
     * `Busy` (the honor's lock was not granted in time) is 503 `busy` with Retry-After; everything else maps through
     * the standard flat vocabulary (3 -> 409, 5 -> 403).
     */
    private static function unwrap(array $r): DomainResult
    {
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'Another grant of this award to this player is in progress; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataAwards::BUSY_RETRY_AFTER,
            ]);
        }
        $status = (int) ($r['Status'] ?? 1);
        if ($status === 4 && isset($r['Field'])) {
            throw self::fieldProblem((string) $r['Field'], 'invalid', DomainResult::sanitise((string) ($r['Detail'] ?? '')));
        }
        if ($status === 3 && isset($r['Field'], $r['Code'])) {
            $detail = DomainResult::sanitise((string) ($r['Detail'] ?? ''));
            throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', $detail, [
                ['field' => 'body.' . $r['Field'], 'code' => (string) $r['Code'], 'message' => $detail],
            ]);
        }
        return DomainResult::flat($r)->orThrow();
    }

    /**
     * An event_id in the body must be an event the caller may see (P3-26 M4): an unknown event and a draft they may not
     * see get the same 422. An event of any kingdom is accepted (awards given at inter-kingdom events are normal).
     */
    private static function visibleEvent(Context $ctx, array $in): void
    {
        $eventId = (int) ($in['event_id'] ?? 0);
        if ($eventId > 0 && !EventVisibility::canView($ctx, $eventId)) {
            throw self::fieldProblem('event_id', 'invalid', 'No such event.');
        }
    }

    /** park_id and kingdom_id are alternatives (P3 item 7): a park's kingdom is derived from the park. */
    private static function onePlace(array $in): void
    {
        if (isset($in['park_id'], $in['kingdom_id'])) {
            throw self::fieldProblem('kingdom_id', 'conflict', 'Give park_id or kingdom_id, not both: a park\'s kingdom is taken from the park.');
        }
    }

    /** The award row, re-read after the write through a bound query (P3-14). */
    private static function row(Context $ctx, int $awardId): array
    {
        $row = $ctx->domain(\ApiDataAwards::class)->award_row($awardId);
        if ($row === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Award not found');
        }
        return $row;
    }

    private static function fieldProblem(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => 'body.' . $field, 'code' => $code, 'message' => $message],
        ]);
    }
}
