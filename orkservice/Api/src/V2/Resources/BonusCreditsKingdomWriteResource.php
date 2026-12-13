<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\BonusCreditWriteSupport as B;

/**
 * Bonus credits, a kingdom's settings (catalog section 18, W-22.2): adoptions of Amtgard-wide categories, whether outside
 * credits reach its players, and its granters. Every call goes through an `ApiDataBonusCredits` wrapper with
 * `$ctx->actorId()` that checks the domain's own predicate first and then calls BonusCredit, which checks it again
 * (P3-06 vocabulary):
 *
 *   PUT    /kingdoms/{k}/bonus-credit-adoptions/{c}   set_adoption(actor, k, c, true)    canAppoint || isOrkAdmin -> 204
 *   DELETE /kingdoms/{k}/bonus-credit-adoptions/{c}   set_adoption(actor, k, c, false)   canAppoint || isOrkAdmin -> 204; 409 while its survey's credit is on there (CL-P3D)
 *   PUT    /kingdoms/{k}/bonus-credit-outside-setting set_outside_setting(actor, k, b)   canAppoint || isOrkAdmin -> 200
 *   POST   /kingdoms/{k}/bonus-credit-granters        add_granter(actor, k, player, c)   canAppoint -> 201 (200 when it already applied)
 *   DELETE /kingdoms/{k}/bonus-credit-granters/{g}    remove_granter(actor, k, g)        canAppoint -> 204
 *
 * Policy `domain`, except the granter DELETE: policy `kingdom` (create) on the `bonus_granter` fact with
 * `parent: path.kingdom_id` (P3-05, P3-45d), so a granter id of another kingdom, or none, is 404 and the domain's
 * "Status 0 for an unknown id" never answers 204 for nothing. Kingdom CREATE is exactly `canAppoint`. The admin-write mask
 * (U-P3-2) covers every check here.
 */
final class BonusCreditsKingdomWriteResource extends BonusCreditsMapping
{
    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/bonus-credit-adoptions/{bonus_credit_category_id}',
        operationId: 'setKingdomBonusCreditAdoption',
        summary: 'Adopt an Amtgard-wide bonus credit for a kingdom',
        description: 'Adopts an Amtgard-wide bonus credit category for a kingdom, so its pages (and its principalities\' pages, and their parks\') offer it and its players may '
            . 'receive it. Needs CREATE on the kingdom, or an ORK admin acting for it (with `admin:write`). Only an Amtgard-wide category can be adopted: a kingdom\'s own '
            . 'category, this one\'s or another\'s, is 404, like an unknown id. An archived category cannot be adopted (409). Adopting again changes nothing.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/BonusCreditCategoryId')],
        responses: [
            new OA\Response(response: 204, description: 'The kingdom has adopted the category.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function setAdoption(Request $request, Context $ctx): Result
    {
        return $this->adoption($request, $ctx, true);
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/bonus-credit-adoptions/{bonus_credit_category_id}',
        operationId: 'deleteKingdomBonusCreditAdoption',
        summary: 'Withdraw a kingdom\'s adoption of an Amtgard-wide credit',
        description: 'Withdraws a kingdom\'s adoption of an Amtgard-wide bonus credit category: its pages stop offering it and its players stop receiving it. Credits '
            . 'already granted stay. Needs CREATE on the kingdom, or an ORK admin acting for it (with `admin:write`). Withdrawing an adoption that is not in force '
            . 'changes nothing; a category that is not Amtgard-wide, or unknown, is 404. A survey\'s category cannot be withdrawn while that survey\'s credit is '
            . 'switched on in the kingdom or one of its parks (409): switch it off on the survey first, or the survey would show credit on and grant nothing.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/BonusCreditCategoryId')],
        responses: [
            new OA\Response(response: 204, description: 'The adoption is withdrawn.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function deleteAdoption(Request $request, Context $ctx): Result
    {
        return $this->adoption($request, $ctx, false);
    }

    private function adoption(Request $request, Context $ctx, bool $adopt): Result
    {
        B::done($ctx->domain(\ApiDataBonusCredits::class)->set_adoption(
            $ctx->actorId(),
            (int) $request->params['kingdom_id'],
            (int) $request->params['bonus_credit_category_id'],
            $adopt
        ));
        return Result::noContent();
    }

    #[OA\Put(
        path: '/v2/kingdoms/{kingdom_id}/bonus-credit-outside-setting',
        operationId: 'setKingdomBonusCreditOutsideSetting',
        summary: 'Set whether outside bonus credits reach a kingdom',
        description: 'Says yes or no to other kingdoms\' bonus credits reaching this kingdom\'s players; a principality without its own answer follows it. Turning it off '
            . 'stops new grants only: credits already given stay. Needs CREATE on the kingdom, or an ORK admin acting for it (with `admin:write`). Sending the answer '
            . 'that already applies (by default, by a parent\'s choice or by its own) changes nothing. Returns the setting as `GET` shows it.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BonusOutsideSettingInput')),
        responses: [
            new OA\Response(response: 200, description: 'The setting.', content: new OA\JsonContent(ref: '#/components/schemas/BonusOutsideSettingEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-max-body' => 1024]
    )]
    public function setOutsideSetting(Request $request, Context $ctx): Result
    {
        $r = B::done($ctx->domain(\ApiDataBonusCredits::class)->set_outside_setting(
            $ctx->actorId(),
            (int) $request->params['kingdom_id'],
            (bool) $request->input['body']['accepts_outside']
        ));
        return Result::ok(self::mapOutsideSetting((array) $r['Setting']), 'BonusOutsideSetting', Subject::none());
    }

    #[OA\Post(
        path: '/v2/kingdoms/{kingdom_id}/bonus-credit-granters',
        operationId: 'createKingdomBonusCreditGranter',
        summary: 'Name a bonus credit granter for a kingdom',
        description: 'Names a player who may hand out the kingdom\'s bonus credits, and revoke them, anywhere in the kingdom without holding a kingdom authorization: for '
            . 'every credit, or for one category (the kingdom\'s own, or an Amtgard-wide one it adopted; another kingdom\'s is 422; one an automated source such as a survey owns is 409). A granter cannot define, archive or '
            . 'restore credits, or name other granters. Needs CREATE on the kingdom (an ORK admin with `admin:write` passes). An officer cannot name themself (403): a '
            . 'granter row would outlast their office. A Legend is refused (403). Naming every credit replaces the player\'s per-category rows. An appointment that '
            . 'already applies changes nothing and returns the row that covers it (200). Send an optional `Idempotency-Key` so a retry is a replay.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Optional client-chosen unique key (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true`; a different body under the same key is `422 idempotency_key_reuse`.',
                schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41')
            ),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BonusGranterInput')),
        responses: [
            new OA\Response(response: 200, description: 'The appointment already applied; the row that covers it.', content: new OA\JsonContent(ref: '#/components/schemas/BonusGranterEnvelope')),
            new OA\Response(
                response: 201,
                description: 'The granter was named.',
                headers: [new OA\Header(header: 'Location', description: 'The kingdom\'s granter list.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/BonusGranterEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-max-body' => 1024]
    )]
    public function createGranter(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        $in = (array) $request->input['body'];
        $r = B::done($ctx->domain(\ApiDataBonusCredits::class)->add_granter(
            $ctx->actorId(),
            $kingdomId,
            (int) $in['player_id'],
            (int) ($in['bonus_credit_category_id'] ?? 0)
        ));
        $row = self::mapGranter((array) $r['Granter']);
        return $r['Created']
            ? Result::created($row, 'BonusGranter', "/api/v2/kingdoms/$kingdomId/bonus-credit-granters", Subject::none())
            : Result::ok($row, 'BonusGranter', Subject::none());
    }

    #[OA\Delete(
        path: '/v2/kingdoms/{kingdom_id}/bonus-credit-granters/{granter_id}',
        operationId: 'deleteKingdomBonusCreditGranter',
        summary: 'Remove a kingdom\'s bonus credit granter',
        description: 'Removes one granter row of a kingdom (as listed by `GET …/bonus-credit-granters`): the player can no longer hand out the credits it covered. Credits '
            . 'they already gave stay, and they may still change or revoke those (as the giver). Needs CREATE on the kingdom (an ORK admin with `admin:write` passes). '
            . 'A granter id that is not this kingdom\'s, or unknown, is 404. An ORK admin whose key lacks `admin:write` gets 403 `insufficient_scope`. An existing granter of this kingdom that the caller may not remove is 403, so granter ids can be enumerated.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId'), new OA\Parameter(ref: '#/components/parameters/GranterId')],
        responses: [
            new OA\Response(response: 204, description: 'The granter row is removed.'),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'credits:write',
            'ork-policy' => ['name' => 'kingdom', 'id' => ['fact' => 'bonus_granter', 'id' => 'path.granter_id', 'field' => 'kingdom_id', 'parent' => 'path.kingdom_id'], 'role' => 'create'],
            'ork-cost' => 1,
        ]
    )]
    public function deleteGranter(Request $request, Context $ctx): Result
    {
        B::done($ctx->domain(\ApiDataBonusCredits::class)->remove_granter($ctx->actorId(), (int) $request->params['kingdom_id'], (int) $request->params['granter_id']));
        return Result::noContent();
    }
}
