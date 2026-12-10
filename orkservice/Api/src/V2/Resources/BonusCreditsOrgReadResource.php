<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\Exists;

/**
 * Bonus credits, reads II (catalog section 18, task R-19.2): adoptions, a kingdom's outside-credit setting, its granters
 * and a player's credits. Same rule as BonusCreditsReadResource (ruling P2-07): every read goes through an
 * ApiDataBonusCredits wrapper that takes `$ctx->actorId()` and applies the BonusCredit can* predicates the website
 * controller uses; a flat status 5 is 403. The player route is `self_or_officer` (website parity) and `include_revoked`
 * additionally needs player.officer(edit) through `$ctx->authorize`.
 */
final class BonusCreditsOrgReadResource extends BonusCreditsMapping
{
    /** forPlayer() reads at most this many credits (BonusCredit::forPlayer, line 1636). */
    private const PLAYER_CREDITS_CAP = 500;

    #[OA\Get(
        path: '/v2/bonus-credit-categories/{bonus_credit_category_id}/adoptions',
        operationId: 'listBonusCreditCategoryAdoptions',
        summary: 'List the kingdoms that adopted a category',
        description: 'Lists the kingdoms that currently hold an adoption of an Amtgard-wide bonus credit category, by kingdom name; withdrawn adoptions are left out. '
            . 'Only an ORK admin may call it; the key needs `credits:read`, not `admin:read`, as on the website. The id must name an existing category.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/BonusCreditCategoryId')],
        responses: [
            new OA\Response(response: 200, description: 'The adoptions.', content: new OA\JsonContent(ref: '#/components/schemas/BonusAdoptionListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:read', 'ork-policy' => ['name' => 'admin'], 'ork-cost' => 1]
    )]
    public function listAdoptions(Request $request, Context $ctx): Result
    {
        $r = DomainResult::flat($ctx->domain(\ApiDataBonusCredits::class)->read_adoptions($ctx->actorId(), (int) $request->params['bonus_credit_category_id']))->orThrow()->payload();
        $items = array_map(self::mapAdoption(...), array_values((array) ($r['Items'] ?? [])));
        return Result::collection($items, 'BonusAdoption', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/bonus-credit-outside-setting',
        operationId: 'getKingdomBonusCreditOutsideSetting',
        summary: 'Get whether outside bonus credits reach a kingdom',
        description: 'Returns whether other kingdoms\' bonus credits may reach this kingdom\'s players: the kingdom\'s own choice, else the nearest parent\'s, else the default (yes). '
            . 'Callers who may define credits in the kingdom (CREATE on it, or an ORK admin) or hand them out (EDIT on it, or a granter) may call it; everyone else is refused.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The setting.', content: new OA\JsonContent(ref: '#/components/schemas/BonusOutsideSettingEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:read', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function getOutsideSetting(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        $r = DomainResult::flat($ctx->domain(\ApiDataBonusCredits::class)->read_outside_setting($ctx->actorId(), $kingdomId))->orThrow()->payload();
        Exists::kingdom($ctx, $kingdomId); // after the gate: only a caller with authority (an ORK admin, for a missing kingdom) can see this 404
        return Result::ok(self::mapOutsideSetting((array) $r['Setting']), 'BonusOutsideSetting', Subject::none());
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/bonus-credit-granters',
        operationId: 'listKingdomBonusCreditGranters',
        summary: 'List a kingdom\'s bonus credit granters',
        description: 'Lists the players a kingdom has named to hand out its bonus credits without a kingdom authorization, by persona, each for every credit or one category. '
            . 'Only a caller who may appoint granters (CREATE on the kingdom, or an ORK admin) may call it: EDIT officers and granters themselves are refused.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The granters.', content: new OA\JsonContent(ref: '#/components/schemas/BonusGranterListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:read', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function listGranters(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        $r = DomainResult::flat($ctx->domain(\ApiDataBonusCredits::class)->read_granters($ctx->actorId(), $kingdomId))->orThrow()->payload();
        Exists::kingdom($ctx, $kingdomId);
        $items = array_map(self::mapGranter(...), array_values((array) ($r['Items'] ?? [])));
        return Result::collection($items, 'BonusGranter', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/bonus-credits',
        operationId: 'listPlayerBonusCredits',
        summary: 'List a player\'s bonus credits',
        description: 'Lists the bonus credits a player holds (class credits that are not attendance), newest first (at most 500). Only the player themself, or an officer '
            . 'with edit authority over the player\'s home park or kingdom who may also grant credits there, may call it; a granter who holds no officer authorization is refused here though the website shows them. '
            . 'Revoked credits are an officer\'s view: `include_revoked` is refused (403) for the player themself. The list covers every category, also for a caller whose granter row covers only one, as on the website.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(name: 'include_revoked', in: 'query', required: false, description: 'Also list revoked credits. Needs edit authority over the player\'s home park or kingdom and the right to grant credits there.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The credits.', content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:read', 'ork-policy' => ['name' => 'self_or_officer', 'player' => 'path.player_id'], 'ork-cost' => 1, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the player holds 500 or more credits and the list was cut at the 500-credit cap.', 'example' => false]]]
    )]
    public function listPlayerCredits(Request $request, Context $ctx): Result
    {
        $playerId = (int) $request->params['player_id'];
        $revoked = (bool) ($request->input['query']['include_revoked'] ?? false);
        if ($revoked) {
            // Revoked credits are an officer's view, whoever the player is (P2-07): a fact reference, not an id resolved here.
            $ctx->authorize(['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit']);
        }
        $r = DomainResult::flat($ctx->domain(\ApiDataBonusCredits::class)->read_player_credits($ctx->actorId(), $playerId, $revoked))->orThrow()->payload();
        $rows = array_values((array) ($r['Items'] ?? []));
        $items = array_map(self::mapCredit(...), $rows);
        return Result::collection($items, 'BonusCredit', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items), 'truncated' => count($rows) >= self::PLAYER_CREDITS_CAP]);
    }
}
