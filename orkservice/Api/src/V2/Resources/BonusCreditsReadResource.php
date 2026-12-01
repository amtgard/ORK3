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
use Ork\Api\V2\Support\Exists;
use Ork\Api\V2\Support\Values;

/**
 * Bonus credits, reads (catalog section 18, task R-19). The BonusCredit readers take no actor and check nothing, so
 * EVERY read here goes through an ApiDataBonusCredits wrapper that takes `$ctx->actorId()` and applies the same
 * BonusCredit can* predicates as controller.BonusCreditAjax.php (ruling P2-07); the policy is `domain` (or `admin` /
 * `self_or_officer` where the catalog says so) and the wrapper's flat status 5 becomes 403. Nothing a request supplies
 * is ever used as the viewer.
 */
final class BonusCreditsReadResource
{
    private const SCOPE_TYPES = ['ork', 'kingdom', 'park'];

    #[OA\Get(
        path: '/v2/bonus-credit-categories',
        operationId: 'listBonusCreditCategories',
        summary: 'List the bonus credit categories of an org',
        description: 'Lists the bonus credit categories the caller may see for an Amtgard-wide, kingdom or park scope, in name order, live ones first. '
            . '`ork` needs an ORK admin. A kingdom list needs authority to define credits there (CREATE on the kingdom) or to hand them out (EDIT on the kingdom, or a granter row); '
            . 'a granter without EDIT sees only the categories their rows cover. A park list needs authority to grant at the park and is the categories its kingdom offers that the caller may grant. '
            . '`archived` adds archived categories, for callers who may define them only; anyone else gets the live list.',
        tags: ['Bonus credits'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: true, description: 'Which scope to list: `ork` (Amtgard-wide), `kingdom` or `park`.', schema: new OA\Schema(type: 'string', enum: ['ork', 'kingdom', 'park'], example: 'kingdom')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: false, description: 'The kingdom or park id. Required for `kingdom` and `park`; ignored for `ork`.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
            new OA\Parameter(name: 'archived', in: 'query', required: false, description: 'Also list archived categories. Honoured only for callers who may define credits in the scope.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The categories.', content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditCategoryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:read', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function listCategories(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'] ?? [];
        $type = (string) ($q['scope_type'] ?? '');
        $scopeId = Values::id($q['scope_id'] ?? null);
        if (!in_array($type, self::SCOPE_TYPES, true) || ($type !== 'ork' && $scopeId === null)) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'a scope is required', null, [
                ['field' => 'query.scope_id', 'code' => 'required', 'message' => 'Name a scope_id for a kingdom or park scope.'],
            ]);
        }
        $r = DomainResult::flat($ctx->domain(\ApiDataBonusCredits::class)->read_categories($ctx->actorId(), $type, $type === 'ork' ? 0 : (int) $scopeId, (bool) ($q['archived'] ?? false)))->orThrow()->payload();
        // The actor passed the wrapper's gate: now a scope that does not exist (only an ORK admin can reach here with one) is a plain 404.
        if ($type === 'kingdom') {
            Exists::kingdom($ctx, (int) $scopeId);
        } elseif ($type === 'park') {
            Exists::park($ctx, (int) $scopeId);
        }
        $items = array_map(self::mapCategory(...), array_values((array) ($r['Items'] ?? [])));
        return Result::collection($items, 'BonusCreditCategory', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/bonus-credit-categories/{bonus_credit_category_id}/credits',
        operationId: 'listBonusCreditCategoryCredits',
        summary: 'List who holds a bonus credit category',
        description: 'Lists the live credits granted for a category, newest first (at most 200). With `park_id` it is that park\'s players plus whatever the caller gave to visitors, '
            . 'for a caller who may grant at the park where the category is offered; with `kingdom_id` it is the kingdom\'s own players (every holder, for a category the kingdom defined), '
            . 'for a caller who may grant in the kingdom where the category is offered. With neither, the caller must be able to define the category in its own scope. Revoked credits are not listed.',
        tags: ['Bonus credits'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BonusCreditCategoryId'),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'List as a park host: this park\'s players. Wins over `kingdom_id`.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'List as a kingdom host: this kingdom\'s players.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The credits.', content: new OA\JsonContent(ref: '#/components/schemas/BonusCreditListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:read', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1, 'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when more than 200 credits were held and the list was cut.', 'example' => false]]]
    )]
    public function listCategoryCredits(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'] ?? [];
        $cap = \ApiDataBonusCredits::CATEGORY_CREDITS_CAP;
        $r = DomainResult::flat($ctx->domain(\ApiDataBonusCredits::class)->read_category_credits(
            $ctx->actorId(),
            (int) $request->params['bonus_credit_category_id'],
            (int) ($q['park_id'] ?? 0),
            (int) ($q['kingdom_id'] ?? 0)
        ))->orThrow()->payload();
        $rows = array_values((array) ($r['Items'] ?? []));
        $truncated = count($rows) > $cap;
        $items = array_map(self::mapCredit(...), array_slice($rows, 0, $cap));
        return Result::collection($items, 'BonusCredit', null, static fn (array $row): Subject => Subject::player((int) $row['player_id']), ['count' => count($items), 'truncated' => $truncated]);
    }

    #[OA\Get(
        path: '/v2/bonus-credit-categories/{bonus_credit_category_id}/allowance',
        operationId: 'getBonusCreditCategoryAllowance',
        summary: 'Get a player\'s remaining allowance for a category',
        description: 'Returns how much of a bonus credit category a player may still be granted: the allowance, what they hold, and what remains (null for a repeatable category). '
            . 'Name the park or kingdom the grant is made from with `scope_type` and `scope_id`: the category must be offered there and the caller must be able to grant from there. '
            . 'Without them the caller must be able to grant for the category\'s defining kingdom, or at the player\'s home park. It changes nothing.',
        tags: ['Bonus credits'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/BonusCreditCategoryId'),
            new OA\Parameter(name: 'player_id', in: 'query', required: true, description: 'The player the grant would be for.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12)),
            new OA\Parameter(name: 'scope_type', in: 'query', required: false, description: 'The page the grant is made from: `park` or `kingdom`. Send with `scope_id`.', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom'], example: 'park')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: false, description: 'The park or kingdom the grant is made from. Send with `scope_type`.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The allowance.', content: new OA\JsonContent(ref: '#/components/schemas/BonusAllowanceEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'credits:read', 'ork-policy' => ['name' => 'domain'], 'ork-cost' => 1]
    )]
    public function getCategoryAllowance(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'] ?? [];
        $type = (string) ($q['scope_type'] ?? '');
        $hostId = (int) ($q['scope_id'] ?? 0);
        if (($type === '') !== ($hostId < 1)) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'scope_type and scope_id go together', null, [
                ['field' => 'query.scope_id', 'code' => 'required', 'message' => 'Send scope_type and scope_id together, or neither.'],
            ]);
        }
        $playerId = (int) $q['player_id'];
        $r = DomainResult::flat($ctx->domain(\ApiDataBonusCredits::class)->read_allowance(
            $ctx->actorId(),
            (int) $request->params['bonus_credit_category_id'],
            $playerId,
            $type,
            $hostId
        ))->orThrow()->payload();
        Exists::player($ctx, $playerId); // after the gate: a caller with no authority never learns whether the player exists
        $a = (array) ($r['Allowance'] ?? []);
        return Result::ok([
            'allowance' => (float) ($a['Allowance'] ?? 0),
            'held' => (float) ($a['Held'] ?? 0),
            'remaining' => isset($a['Remaining']) ? (float) $a['Remaining'] : null,
            'repeatable' => (bool) ($a['Repeatable'] ?? false),
        ], 'BonusAllowance', Subject::none());
    }

    /** @param array<string,mixed> $c */
    private static function mapCategory(array $c): array
    {
        return [
            'bonus_credit_category_id' => (int) $c['CategoryId'],
            'scope_type' => (string) $c['ScopeType'],
            'scope_id' => Values::id($c['ScopeId'] ?? null),
            'scope_name' => (string) ($c['ScopeName'] ?? ''),
            'name' => (string) $c['Name'],
            'description' => (string) ($c['Description'] ?? ''),
            'default_credits' => (float) $c['DefaultCredits'],
            'repeatable' => (bool) $c['Repeatable'],
            'source_type' => (string) ($c['SourceType'] ?? ''),
            'source_id' => Values::id($c['SourceId'] ?? null),
            'granted_count' => (int) ($c['Granted'] ?? 0),
            'adoption_count' => (int) ($c['Adoptions'] ?? 0),
            'created_by' => Values::id($c['CreatedBy'] ?? null),
            'created_at' => Values::dateTime($c['CreatedAt'] ?? null),
            'archived_at' => Values::dateTime($c['ArchivedAt'] ?? null),
        ];
    }

    /** @param array<string,mixed> $c */
    private static function mapCredit(array $c): array
    {
        return [
            'bonus_credit_id' => (int) $c['BonusCreditId'],
            'player_id' => (int) $c['MundaneId'],
            'persona' => Values::text($c['Persona'] ?? null),
            'player_kingdom_id' => Values::id($c['PlayerKingdomId'] ?? null),
            'player_kingdom_name' => Values::text($c['PlayerKingdomName'] ?? null),
            'player_kingdom_abbr' => Values::text($c['PlayerKingdomAbbr'] ?? null),
            'class_id' => (int) $c['ClassId'],
            'class_name' => Values::text($c['ClassName'] ?? null),
            'credits' => (float) $c['Credits'],
            'date' => Values::date($c['Date'] ?? null),
            'bonus_credit_category_id' => (int) $c['CategoryId'],
            'category_name' => (string) ($c['CategoryName'] ?? ''),
            'scope_type' => (string) $c['ScopeType'],
            'scope_id' => Values::id($c['ScopeId'] ?? null),
            'scope_name' => (string) ($c['ScopeName'] ?? ''),
            'source_type' => (string) ($c['SourceType'] ?? ''),
            'source_id' => Values::id($c['SourceId'] ?? null),
            'note' => Values::text($c['Note'] ?? null),
            'granted_by' => Values::id($c['GrantedBy'] ?? null),
            'granted_by_persona' => Values::text($c['GrantedByPersona'] ?? null),
            'granted_at' => Values::dateTime($c['GrantedAt'] ?? null),
            'revoked_by' => Values::id($c['RevokedBy'] ?? null),
            'revoked_by_persona' => Values::text($c['RevokedByPersona'] ?? null),
            'revoked_at' => Values::dateTime($c['RevokedAt'] ?? null),
            'revoke_note' => Values::text($c['RevokeNote'] ?? null),
        ];
    }
}
