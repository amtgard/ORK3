<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of PUT /v2/surveys/{survey_id}/pages/order (W-18.2). Attributes only. */
#[OA\Schema(
    schema: 'SurveyPageOrder',
    description: 'The survey\'s pages in their new order: every page of the survey, each once.',
    required: ['survey_page_ids'],
    additionalProperties: false,
    example: ['survey_page_ids' => [88, 90, 89]],
    properties: [
        new OA\Property(property: 'survey_page_ids', type: 'array', minItems: 1, maxItems: 1000, uniqueItems: true, description: 'The `survey_page_id` of every page of the survey in the order they should have. A page left out, repeated or belonging to another survey is 422.', example: [88, 90, 89], items: new OA\Items(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295)),
    ]
)]
final class SurveyPageOrder
{
}
