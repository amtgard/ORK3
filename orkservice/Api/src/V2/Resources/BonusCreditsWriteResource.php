<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\BonusCreditWriteSupport as B;
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\WriteSupport;

/**
 * Bonus credits, grants (catalog section 18, W-22.3). Policy `domain`: BonusCredit decides who may grant, change and
 * revoke (canGrantFrom on the host page; mayChange: the officers over the player's own park, the defining kingdom's
 * people for a credit that crossed kingdoms, or the giver). Every call goes through an `ApiDataBonusCredits` wrapper with
 * `$ctx->actorId()` (P3-06 vocabulary):
 *
 *   POST   /players/{p}/bonus-credits  grant_credit(actor, p, category, class, credits?, date?, note, host?)  -> 201
 *   PATCH  /bonus-credits/{id}         update_credit(actor, id, class?, credits?)                           -> 200
 *   DELETE /bonus-credits/{id}?note=   revoke_credit(actor, id, note)                                       -> 204
 *
 * Grants and amount changes of one category for one player are serialised by a named lock in the wrapper, so two API
 * grants cannot both pass the once-only allowance check (RT-22, closed for API callers). Kept looseness, recorded in
 * H-02: a grant from a park page may go to any player of the credit's kingdom family (RT-21), and the giver may change or
 * revoke their credit for as long as it lives (RT-25). The admin-write mask (U-P3-2) covers every authority check here.
 *
 * Categories an automated source owns are system-only here (fix round 1): grant and PATCH answer 409, revoke stays an
 * officer's correction. The wrapper checks authority before any state, so a refused caller gets 403 for a live, revoked or
 * archived target alike, and PATCH never raises a credit of an archived category (409).
 *
 * `authority_covered` does not apply (ruling W-22): a bonus credit is a class credit like an attendance row, not a
 * player's standing, identity or account, and the domain already limits who may take one away to the player's own park
 * officers, the defining kingdom's people and the giver (the same rule the website applies).
 */
final class BonusCreditsWriteResource extends BonusCreditsMapping
{
    #[OA\Post(
        path: '/v2/players/{player_id}/bonus-credits',
        operationId: 'createPlayerBonusCredit',
        summary: 'Grant a bonus credit to a player',
        description: 'Grants a player a bonus credit for a category: class credit that is not attendance and counts toward their class levels. Name the page the grant '
            . 'is made from with `scope_type` and `scope_id` (as the website does), or neither for the player\'s home park. Whoever may sign players in there may '
            . 'grant the credits that page offers (EDIT on the park or kingdom; a kingdom\'s granters too), to a player of the category\'s kingdom family, '
            . 'whichever park they call home; a player of another kingdom only when that kingdom accepts outside credits (`PUT …/bonus-credit-outside-setting`); '
            . 'an Amtgard-wide credit only where the player\'s kingdom adopted it (403 otherwise). A once-only category caps the player\'s live total at its amount '
            . '(409 when nothing is left; 422 for more than is left); a repeatable one caps each grant. The date is not in the future. Legends are refused. '
            . 'A category an automated source owns (a survey\'s) is granted only by that source (409). An officer may grant to themself, as on the website. '
            . 'The giver is the caller. `Idempotency-Key` is required: a retry with the same key replays the first answer and grants nothing more. Authority is checked before the kingdom, park or player named is looked up: a caller without authority gets 403 even for one that does not exist, and an ORK admin gets 404. Two API grants of one category to one player are serialised, but a grant made on the website at the same moment can still over-grant a once-only category.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditGrantInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The credit was granted.',
                headers: [
                    new OA\Header(header: 'Location', description: 'The player\'s bonus credits.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response is a replay of an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditChangeEnvelope')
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
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-max-body' => 2048]
    )]
    public function grant(Request $request, Context $ctx): Result
    {
        $playerId = (int) $request->params['player_id'];
        $in = (array) $request->input['body'];
        $host = WriteSupport::bothOrNeither($in, ['scope_type', 'scope_id']);
        Exists::player($ctx, $playerId); // existence is public; a missing player is 404 before any domain text
        $r = B::done($ctx->domain(\ApiDataBonusCredits::class)->grant_credit(
            $ctx->actorId(),
            $playerId,
            (int) $in['bonus_credit_category_id'],
            (int) $in['class_id'],
            array_key_exists('credits', $in) ? (float) $in['credits'] : null,
            array_key_exists('date', $in) ? (string) $in['date'] : null,
            (string) ($in['note'] ?? ''),
            $host ? (string) $in['scope_type'] : '',
            $host ? (int) $in['scope_id'] : 0
        ));
        return Result::created(self::change($r, true), 'BonusCreditChange', "/api/v2/players/$playerId/bonus-credits", Subject::player($playerId));
    }

    #[OA\Patch(
        path: '/v2/bonus-credits/{bonus_credit_id}',
        operationId: 'updateBonusCredit',
        summary: 'Change a bonus credit\'s class or amount',
        description: 'Changes the class or the amount of a live bonus credit; its date, note, category and player stay (a credit for something else is a new grant). '
            . 'The officers over the player\'s own park (and their kingdom\'s), a kingdom granter whose row covers the category, the defining kingdom\'s people for a '
            . 'credit that went to another kingdom\'s player, and whoever gave it (for as long as it lives) may change it. The amount stays within the category\'s '
            . 'allowance with this credit\'s own amount not counted (422). A revoked credit is 409, so is a credit of a category an automated source (a survey) owns, and a raise of a credit whose category is archived (lowering it or changing its class is allowed). '
            . 'A caller without authority gets 403 whatever the credit\'s state. An absent property is unchanged; nothing new answers `changed: false`. Authority is checked before the kingdom, park or player named is looked up: a caller without authority gets 403 even for one that does not exist, and an ORK admin gets 404. Moving a credit to another class changes the player\'s class levels, and with them award and voting eligibility; the giver may do this for as long as the credit lives. A change made on the website at the same moment can still take a once-only category past its allowance.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/BonusCreditId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditPatchInput')),
        responses: [
            new OA\Response(response: 200, description: 'The credit.', content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditChangeEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-max-body' => 1024]
    )]
    public function update(Request $request, Context $ctx): Result
    {
        $in = (array) $request->input['body'];
        $r = B::done($ctx->domain(\ApiDataBonusCredits::class)->update_credit(
            $ctx->actorId(),
            (int) $request->params['bonus_credit_id'],
            array_key_exists('class_id', $in) ? (int) $in['class_id'] : null,
            array_key_exists('credits', $in) ? (float) $in['credits'] : null
        ));
        return Result::ok(self::change($r, (bool) $r['Changed']), 'BonusCreditChange', Subject::player((int) $r['Credit']['MundaneId']));
    }

    #[OA\Delete(
        path: '/v2/bonus-credits/{bonus_credit_id}',
        operationId: 'deleteBonusCredit',
        summary: 'Revoke a bonus credit',
        description: 'Revokes a bonus credit: it stops counting toward the player\'s class levels and frees its share of a once-only allowance. The row stays, with who '
            . 'revoked it, when and the `note`, in the officers\' view of the player\'s credits. The same people who may change it may revoke it (the player\'s own park '
            . 'officers, a covering granter, the defining kingdom\'s people for a credit that crossed kingdoms, and the giver for as long as it lives). A Legend\'s '
            . 'credit only by those who may manage the Legend. Revoking a revoked credit changes nothing. A credit an automated source (a survey) gave may be revoked too, as an officer\'s correction. Authority is checked before the kingdom, park or player named is looked up: a caller without authority gets 403 even for one that does not exist, and an ORK admin gets 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BonusCreditId'),
            new OA\Parameter(name: 'note', in: 'query', required: false, description: 'Why it is revoked, kept with the credit.', schema: new OA\Schema(type: 'string', maxLength: 200, example: 'Entered twice.')),
        ],
        responses: [
            new OA\Response(response: 204, description: 'The credit is revoked.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function revoke(Request $request, Context $ctx): Result
    {
        B::done($ctx->domain(\ApiDataBonusCredits::class)->revoke_credit(
            $ctx->actorId(),
            (int) $request->params['bonus_credit_id'],
            (string) ($request->input['query']['note'] ?? '')
        ));
        return Result::noContent();
    }

    /** @param array<string,mixed> $r */
    private static function change(array $r, bool $changed): array
    {
        return [
            'bonus_credit_id' => (int) $r['BonusCreditId'],
            'changed' => $changed,
            'remaining' => isset($r['Remaining']) ? (float) $r['Remaining'] : null,
            'credit' => self::mapCredit((array) $r['Credit']),
        ];
    }
}
