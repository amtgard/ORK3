<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\BonusCreditWriteSupport as B;

/**
 * Bonus credits, category writes (catalog section 18). Policy `domain`: BonusCredit checks authority itself
 * (`canDefine`: CREATE on the defining kingdom, which ADMIN satisfies and EDIT does not; an ORK admin for an
 * Amtgard-wide category). The admin-write mask covers that check, so a global admin whose only authority is the
 * grant needs a key with `admin:write`. Every call goes through an `ApiDataBonusCredits` wrapper with
 * `$ctx->actorId()`, which answers the standard flat vocabulary:
 *
 *   POST /bonus-credit-categories              create_category(actor, scope, name, description, amount, repeatable)
 *                                              -> 201 (new) or 200 (an archived one of that name restored)
 *   PUT /bonus-credit-categories/{id}/active   set_category_archived(actor, id, !active) -> 200 BonusCreditCategory
 *
 * The source (`source_type`, `source_id`) is never an input, and an archived category a survey owns is never
 * brought back by name (409), so no route re-mints a source's category by hand.
 */
final class BonusCreditsCategoriesWriteResource extends BonusCreditsMapping
{
    #[OA\Post(
        path: '/v2/bonus-credit-categories',
        operationId: 'createBonusCreditCategory',
        summary: 'Create a bonus credit category',
        description: 'Defines a bonus credit category for a kingdom (or principality), or an Amtgard-wide one. Needs CREATE on that kingdom (kingdom EDIT and granters are '
            . 'refused); an Amtgard-wide category needs an ORK admin, with a key that holds `admin:write`. Names are unique per scope: a live name is 409, and the name of an '
            . 'archived category brings that category back (200, `restored: true`) with the description, amount and repeatable flag sent, instead of making a new one (201). '
            . 'An archived category an automated source (a survey) owns is never brought back this way (409). A category made here is always `manual`: what a survey '
            . 'credits is set up by the survey\'s credit switch. Send an optional `Idempotency-Key` so a retry makes no second category. Authority is checked before the kingdom, park or player named is looked up: a caller without authority gets 403 even for one that does not exist, and an ORK admin gets 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(
                name: 'Idempotency-Key',
                in: 'header',
                required: false,
                description: 'Optional client-chosen unique key (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true`; a different body under the same key is `422 idempotency_key_reuse`.',
                schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41')
            ),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditCategoryInput')),
        responses: [
            new OA\Response(response: 200, description: 'An archived category of this name was brought back.', content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditCategoryResultEnvelope')),
            new OA\Response(
                response: 201,
                description: 'The category was made.',
                headers: [new OA\Header(header: 'Location', description: 'The list of the scope\'s categories.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditCategoryResultEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-idempotent' => 'optional', 'ork-max-body' => 4096]
    )]
    public function createCategory(Request $request, Context $ctx): Result
    {
        $in = (array) $request->input['body'];
        $type = (string) $in['scope_type'];
        $hasId = array_key_exists('scope_id', $in);
        if ($type === 'kingdom' && !$hasId) {
            throw Problem::field('body.scope_id', 'required', 'Name the kingdom that defines the credit.');
        }
        if ($type === 'ork' && $hasId) {
            throw Problem::field('body.scope_id', 'conflict', 'An Amtgard-wide credit has no kingdom; leave scope_id out.');
        }
        $scopeId = $type === 'ork' ? 0 : (int) $in['scope_id'];
        $r = B::done($ctx->domain(\ApiDataBonusCredits::class)->create_category(
            $ctx->actorId(),
            $type,
            $scopeId,
            (string) $in['name'],
            (string) ($in['description'] ?? ''),
            (float) ($in['default_credits'] ?? 1),
            (bool) ($in['repeatable'] ?? false)
        ));
        $data = [
            'bonus_credit_category_id' => (int) $r['CategoryId'],
            'restored' => (bool) $r['Restored'],
            'category' => self::mapCategory((array) $r['Category']),
        ];
        if ($data['restored']) {
            return Result::ok($data, 'BonusCreditCategoryResult', Subject::none());
        }
        $location = '/api/v2/bonus-credit-categories?scope_type=' . $type . ($type === 'kingdom' ? '&scope_id=' . $scopeId : '');
        return Result::created($data, 'BonusCreditCategoryResult', $location, Subject::none());
    }

    #[OA\Put(
        path: '/v2/bonus-credit-categories/{bonus_credit_category_id}/active',
        operationId: 'setBonusCreditCategoryActive',
        summary: 'Archive or restore a bonus credit category',
        description: '`active: false` archives the category: it can no longer be granted or adopted, and per-credit granter rows for it go dormant; credits already granted for it stay. '
            . '`active: true` offers it again with its amount and rules as they were, and those granter rows come back to life. Sending the state it already has changes nothing. '
            . 'Needs CREATE on the defining kingdom, or an ORK admin (with `admin:write`) for an Amtgard-wide category. A category an automated source (a survey) owns is the '
            . 'source\'s to archive or restore (409). Returns the category. An unknown id is 404.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/BonusCreditCategoryId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditCategoryActiveInput')),
        responses: [
            new OA\Response(response: 200, description: 'The category.', content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditCategoryEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:write', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function setActive(Request $request, Context $ctx): Result
    {
        $r = B::done($ctx->domain(\ApiDataBonusCredits::class)->set_category_archived($ctx->actorId(), (int) $request->params['bonus_credit_category_id'], !$request->input['body']['active']));
        return Result::ok(self::mapCategory((array) $r['Category']), 'BonusCreditCategory', Subject::none());
    }
}
