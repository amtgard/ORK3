<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A scope the caller may create surveys for (Survey::manageableScopes). Attributes only. Every property is
 * `authenticated`: the routes that return it are decided by their policy (survey.manage, survey.create or a signed-in
 * caller), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyScope',
    description: 'A scope the caller may create surveys for: all of Amtgard, a kingdom or a park.',
    properties: [
        new OA\Property(property: 'scope_type', type: 'string', description: 'Scope type.', example: 'park', enum: ['ork', 'kingdom', 'park'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'scope_id', type: ['integer', 'null'], format: 'int64', description: 'The kingdom or park; null for all of Amtgard.', example: 210, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Name of the kingdom or park, or "All of Amtgard".', example: 'Dragonspire', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_id', type: ['integer', 'null'], format: 'int64', description: 'For a park: its kingdom; null otherwise.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_name', type: ['string', 'null'], description: 'For a park: its kingdom\'s name; null otherwise.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyScope
{
}
