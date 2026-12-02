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
use Ork\Api\V2\Support\DuesMapping;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Dues writes (catalog section 3, task W-04, ruling P3-27): add a dues record and revoke one. Dues are `ork_dues`, the
 * source of the dues-paid report (`GetDuesPaidList`); the legacy `ork_split` is never touched.
 *
 * Both routes are `dues:write` with policy `player.officer(edit)`: edit authority over the player's home park,
 * cascading to its kingdom (and to ORK admins, who need a secret `admin:write` key on a write, U-P3-2). The domain
 * re-checks the same authority with the actor's token. The revocation's `dues_id` is a fact reference with `parent`,
 * so a record of another player is 404 before the handler runs (P3-13).
 *
 * Per-call status map (P3-06), every call through `ApiDataDues`, which returns the standard FLAT status:
 *   add_dues     Player::AddDues (flat): 0 -> 201 with the re-read record; 3 (`terms` in a kingdom without a dues
 *                period, the wrapper's own check) -> 409; 4 (player has no park) -> 422; 5 (no authority, or a Legend) -> 403.
 *   revoke_dues  Player::RevokeDues (flat): 0 -> 200 with the re-read record; -1 -> 404; 3 (already revoked, the
 *                wrapper's own check) -> 409; 4 -> 422; 5 (no authority, or a Legend a park officer may not edit) -> 403;
 *                `Busy` (another revocation of the row held its lock too long) -> 503 `busy` with `Retry-After`.
 * Domain request keys sent (P3-12): AddDues `Token`, `MundaneId`, `DuesFrom`, `Terms`, `Months`, `DuesPeriodType`
 * (always `month`), `DuesForLife`; RevokeDues `Token`, `DuesId`. No `ParkId`/`KingdomId`: the domain uses the
 * player's own.
 */
final class PlayerDuesWriteResource
{
    private const POLICY = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'];
    private const CHILD_POLICY = [
        'name' => 'player.officer',
        'player' => ['fact' => 'dues', 'id' => 'path.dues_id', 'field' => 'player_id', 'parent' => 'path.player_id'],
        'role' => 'edit',
    ];

    #[OA\Post(
        path: '/v2/players/{player_id}/dues',
        operationId: 'createPlayerDues',
        summary: 'Record a dues payment for a player',
        description: 'Adds a dues record for the player and returns it: paid from `dues_from` for a number of the kingdom\'s dues periods (`terms`), '
            . 'for a number of calendar months (`months`), or for life (`dues_for_life`). The record is stamped with the player\'s own home park '
            . 'and kingdom and attributed to the signed-in officer. Only officers with edit authority over the player\'s home park (or its kingdom) '
            . 'may call it; ORK admins need a secret key with `admin:write`. A Legend has no dues (403). `terms` needs the kingdom\'s dues '
            . 'period: a kingdom without one is 409 (`months` and dues for life do not). The roster report `/reports/rosters/dues-paid` shows the record at once; '
            . 'report figures that include a dues flag (`/reports/active-players`) are cached on the server and may lag by up to 10 minutes.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(ref: '#/components/parameters/IdempotencyKey'),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/PlayerDuesInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The dues record was created.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the new dues record.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/PlayerDuesEntryEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'dues:write', 'ork-policy' => self::POLICY, 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-replaces' => ['Player/AddDues']]
    )]
    public function create(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $in = $request->input['body'];
        $from = (string) $in['dues_from']; // format: date, validated
        if ($from > date('Y-m-d', (int) strtotime('+1 year'))) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'body.dues_from', 'code' => 'maximum', 'message' => 'dues_from may be at most one year in the future.'],
            ]);
        }
        // dues_for_life: false is "not sent", so exactly one of the three bases is chosen.
        $basis = WriteSupport::exactlyOne(
            ['terms' => $in['terms'] ?? null, 'months' => $in['months'] ?? null, 'dues_for_life' => ($in['dues_for_life'] ?? false) === true ? true : null],
            ['terms', 'months', 'dues_for_life']
        );
        $count = $basis === 'dues_for_life' ? 0 : (int) $in[$basis];

        $created = DomainResult::flat($ctx->domain(\ApiDataDues::class)->add_dues(
            $ctx->token(),
            $playerId,
            $from,
            $basis === 'dues_for_life' ? 'life' : $basis,
            $count
        ))->orThrow();
        $duesId = (int) $created->detail(); // Success($dues_id)

        return Result::created(
            DuesMapping::entry($this->reread($ctx, $duesId)),
            'PlayerDuesEntry',
            "/api/v2/players/$playerId/dues/$duesId",
            Subject::player($playerId)
        );
    }

    #[OA\Put(
        path: '/v2/players/{player_id}/dues/{dues_id}/revocation',
        operationId: 'setPlayerDuesRevocation',
        summary: 'Revoke a player\'s dues record',
        description: 'Marks the dues record revoked, dated today and attributed to the signed-in officer, and returns it; a revoked record no longer '
            . 'counts toward the player\'s dues standing. Revoking a record that is already revoked is 409 and leaves the first revocation as it was. '
            . 'Only officers with edit authority over the player\'s home park (or its kingdom) may call it; ORK admins need a secret key with `admin:write`; '
            . 'a Legend\'s dues can only be changed by kingdom officers. A dues id that does not belong to this player is 404.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/DuesId')],
        responses: [
            new OA\Response(response: 200, description: 'The revoked dues record.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerDuesEntryEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'dues:write', 'ork-policy' => self::CHILD_POLICY, 'ork-cost' => 1, 'ork-replaces' => ['Player/RevokeDues']]
    )]
    public function revoke(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $duesId = $request->params['dues_id'];
        $r = $ctx->domain(\ApiDataDues::class)->revoke_dues($ctx->token(), $duesId);
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', 'Another revocation of this record is in progress; retry shortly.', [], [
                'Retry-After' => (string) \ApiDataDues::BUSY_RETRY_AFTER,
            ]);
        }
        DomainResult::flat($r)->orThrow();

        return Result::ok(DuesMapping::entry($this->reread($ctx, $duesId)), 'PlayerDuesEntry', Subject::player($playerId));
    }

    /** The record as stored, read through a bound query (never a cache; P3-14). */
    private function reread(Context $ctx, int $duesId): array
    {
        $row = $duesId > 0 ? $ctx->domain(\ApiDataDues::class)->dues_entry($duesId) : null;
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
        return $row;
    }
}
