<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/reports/population/query and /exports (R-20, P2-24). Attributes only. A request schema: the
 * filter is a flat `criteria` node list (the compiler rejects a recursive schema), every rule value is a string, and
 * there is no identity field (who runs it is the actor).
 */
#[OA\Schema(
    schema: 'ExplorerQuery',
    description: 'A Population Explorer run: the kingdom or park to look in, the filter as a flat node list, the columns to return and which sign-ins count.',
    required: ['scope_type', 'scope_id'],
    additionalProperties: false,
    example: [
        'scope_type' => 'park',
        'scope_id' => 7,
        'criteria' => [
            ['node_id' => 1, 'parent_id' => null, 'kind' => 'group', 'op' => 'and'],
            ['node_id' => 2, 'parent_id' => 1, 'kind' => 'leaf', 'field' => 'signins_last_n_months', 'operator' => 'gte', 'values' => ['3'], 'months' => 6],
            ['node_id' => 3, 'parent_id' => 1, 'kind' => 'leaf', 'field' => 'knighthood', 'operator' => 'has_none', 'values' => ['17', '18']],
        ],
        'columns' => ['persona', 'home_park', 'last_signin', 'total_signins'],
        'attendance_type' => 'all',
    ],
    properties: [
        new OA\Property(property: 'scope_type', type: 'string', enum: ['kingdom', 'park'], description: 'Whether `scope_id` is a kingdom or a park. Only players of that kingdom (with its counted principalities) or park are ever matched.'),
        new OA\Property(property: 'scope_id', type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, description: 'The kingdom or park id.'),
        new OA\Property(
            property: 'criteria',
            type: 'array',
            maxItems: 80,
            description: 'The filter as a flat list of nodes (at most 40 rules and 6 levels of groups). Each node names its parent by `parent_id`; nodes with a null parent are the top level, combined with AND when there are several. An empty list matches everyone in the scope.',
            items: new OA\Items(
                type: 'object',
                required: ['node_id', 'kind'],
                additionalProperties: false,
                properties: [
                    new OA\Property(property: 'node_id', type: 'integer', minimum: 1, maximum: 100000, description: 'Id of the node, unique within the list.', example: 2),
                    new OA\Property(property: 'parent_id', type: ['integer', 'null'], minimum: 1, maximum: 100000, description: 'node_id of the group this node belongs to; null or absent for the top level.', example: 1),
                    new OA\Property(property: 'kind', type: 'string', enum: ['group', 'leaf'], description: '`group` combines its children; `leaf` is one rule.', example: 'leaf'),
                    new OA\Property(property: 'op', type: 'string', enum: ['and', 'or'], description: 'Groups only: how the children combine.', example: 'and'),
                    new OA\Property(property: 'field', type: 'string', pattern: '^[a-z][a-z0-9_]{0,39}$', maxLength: 40, description: 'Rules only: the criterion key, from the registry.', example: 'signins_last_n_months'),
                    new OA\Property(property: 'operator', type: 'string', enum: ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'between', 'is', 'is_not', 'in', 'not_in', 'has_any', 'has_all', 'has_none'], description: 'Rules only: one of the criterion\'s `operators` in the registry.', example: 'gte'),
                    new OA\Property(property: 'values', type: 'array', maxItems: 100, items: new OA\Items(type: 'string', maxLength: 64), description: 'Rules only: the value(s) as strings: one value, two for `between`, a list for `in`, `not_in`, `has_any`, `has_all` and `has_none`. Ids as digits, dates as YYYY-MM-DD, flags as `yes` or `no`.', example: ['3']),
                    new OA\Property(property: 'months', type: 'integer', minimum: 1, maximum: 600, description: 'Rules on a criterion whose registry entry has `takes_months`: the window in months.', example: 6),
                ]
            )
        ),
        new OA\Property(property: 'columns', type: 'array', maxItems: 19, uniqueItems: true, items: new OA\Items(type: 'string', enum: ['persona', 'home_park', 'home_kingdom', 'last_signin', 'last_signin_park', 'last_class', 'signins_6m', 'total_signins', 'player_since', 'dues_paid', 'dues_through', 'waivered', 'active', 'knighthoods', 'masterhoods', 'paragons', 'award_count', 'reeve_qualified', 'corpora_qualified']), description: 'Columns to return, in this order after `persona` (always first). `dues_paid`, `dues_through` and `waivered` are for officers of the scope only.'),
        new OA\Property(property: 'attendance_type', type: 'string', enum: ['all', 'in_person', 'online'], default: 'all', description: 'Which sign-ins every sign-in rule and column counts.'),
    ]
)]
final class ExplorerQuery
{
}
