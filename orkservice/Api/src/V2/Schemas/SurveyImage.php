<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * One survey image. Attributes only. Every property is `authenticated`: the routes that return it are decided by their
 * policy (survey.manage, survey.create or a signed-in caller), so the tier only keeps the fields from an anonymous
 * caller. Image URLs are unguessable but public (traceability T-30).
 */
#[OA\Schema(
    schema: 'SurveyImage',
    description: 'An image uploaded to a survey: its public URL, a phone-sized rendition when one exists, and the pixel sizes.',
    properties: [
        new OA\Property(property: 'survey_image_id', type: 'integer', format: 'int64', description: 'Image id.', example: 77, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'url', type: 'string', description: 'Public URL of the image.', example: 'https://ork.amtgard.com/assets/survey/000077-1a2b3c4d5e6f7a8b.jpg', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'small_url', type: ['string', 'null'], description: 'URL of the phone-sized rendition; null when there is none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'width', type: 'integer', description: 'Width in pixels.', example: 1600, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'height', type: 'integer', description: 'Height in pixels.', example: 900, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'small_width', type: ['integer', 'null'], description: 'Width of the phone rendition; null when there is none.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'small_height', type: ['integer', 'null'], description: 'Height of the phone rendition; null when there is none.', example: null, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyImage
{
}
