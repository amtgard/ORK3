<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of POST /v2/reports/awards/query (R-20.2, P2-24). Attributes only. A request schema: the filter is the same flat
 * `criteria` node list as `ExplorerQuery`, every rule value is a string, and there is no identity field.
 */
#[OA\Schema(
    schema: 'ExplorerAwardQuery',
    description: 'An Award Explorer run: the filter as a flat node list over every award grant, the columns, an optional text search, and one page of the result.',
    additionalProperties: false,
    example: [
        'criteria' => [
            ['node_id' => 1, 'parent_id' => null, 'kind' => 'leaf', 'field' => 'months_ago', 'operator' => 'is', 'values' => ['1'], 'months' => 12],
            ['node_id' => 2, 'parent_id' => null, 'kind' => 'leaf', 'field' => 'peerage', 'operator' => 'in', 'values' => ['Knight', 'Paragon']],
        ],
        'columns' => ['date', 'recipient', 'award_name', 'given_by'],
        'search' => '',
        'include_revoked' => false,
        'include_stripped' => false,
        'limit' => 200,
        'offset' => 0,
        'with_total' => true,
    ],
    properties: [
        new OA\Property(
            property: 'criteria',
            type: 'array',
            maxItems: 80,
            description: 'The filter as a flat list of nodes (at most 40 rules and 6 levels of groups; values for the award peerage rule are peerage names such as `Knight`). Each node names its parent by `parent_id`; nodes with a null parent are the top level, combined with AND when there are several. An empty list matches everyone in the scope.',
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
        new OA\Property(property: 'columns', type: 'array', maxItems: 13, uniqueItems: true, items: new OA\Items(type: 'string', enum: ['date', 'recipient', 'recipient_park', 'recipient_kingdom', 'award_name', 'rank', 'given_by', 'park', 'kingdom', 'award_type', 'note', 'revoked', 'entered_at']), description: 'Columns to return; they come back in the registry\'s order whatever the order here. None means the default columns.', example: ['date', 'recipient', 'award_name']),
        new OA\Property(property: 'search', type: 'string', maxLength: 64, description: 'Text the recipient persona or the award name must contain. Only letters, digits, spaces, apostrophes, hyphens and dots are used; anything else is dropped.', example: 'Rose'),
        new OA\Property(property: 'include_revoked', type: 'boolean', default: false, description: 'True also returns revoked grants.', example: false),
        new OA\Property(property: 'include_stripped', type: 'boolean', default: false, description: 'True also returns grants stripped from a player.', example: false),
        new OA\Property(property: 'limit', type: 'integer', minimum: 1, maximum: 5000, default: 200, description: 'Most rows to return.', example: 200),
        new OA\Property(property: 'offset', type: 'integer', minimum: 0, maximum: 10000000, default: 0, description: 'Rows to skip (the previous page\'s `next_offset`).', example: 0),
        new OA\Property(property: 'with_total', type: 'boolean', default: false, description: 'True also counts every match (`total`); the count is the expensive half of a run, so ask only when needed.', example: false),
    ]
)]
final class ExplorerAwardQuery
{
}
