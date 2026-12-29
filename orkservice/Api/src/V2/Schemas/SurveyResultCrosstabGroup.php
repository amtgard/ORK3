<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A cross-tab group. Attributes only. Every property is `authenticated`: the routes that return it are decided by
 * their policy (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultCrosstabGroup',
    description: 'The answers of the respondents who chose one option of the cross-tab question.',
    properties: [
        new OA\Property(property: 'option_id', type: 'integer', format: 'int64', description: 'The option.', example: 902, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Its text.', example: 'Dragonspire', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'n', type: ['integer', 'null'], description: 'Answers in the group; null when suppressed.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'suppressed', type: 'boolean', description: 'True when the group is too small to show, or withheld so that the others cannot be subtracted from the total.', example: false, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'agg', description: 'The group\'s aggregate (no free text); null when suppressed.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyResultAggregate'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultCrosstabGroup
{
}
