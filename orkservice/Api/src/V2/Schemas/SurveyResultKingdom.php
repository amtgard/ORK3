<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A kingdom filter choice for survey results (SurveyReport::kingdomsPresent, or sharedKingdomChoices for a shared
 * view). Attributes only. Every property is `authenticated`: the routes that return it are decided by their policy
 * (survey.results or survey.manage), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyResultKingdom',
    description: 'A kingdom the caller may filter a survey\'s results by, with how many responses that view holds.',
    properties: [
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'Kingdom id.', example: 14, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'Kingdom name.', example: 'Crystal Groves', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'count', type: 'integer', description: 'Responses that one-kingdom view counts.', example: 22, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyResultKingdom
{
}
