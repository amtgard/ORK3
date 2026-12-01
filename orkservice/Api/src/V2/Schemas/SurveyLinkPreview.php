<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The public face of a survey share link (GET /surveys/by-slug/{slug}/preview), the fields the website's link card
 * shows a logged-out visitor (catalog: title, audience, credit, close date only). Attributes only. Every property is
 * `public`.
 */
#[OA\Schema(
    schema: 'SurveyLinkPreview',
    description: 'What a survey share link shows anyone: title, audience, whether it earns a bonus credit, and its close date.',
    required: ['title', 'audience', 'offers_credit', 'close_at'],
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Survey title.', example: 'Kingdom Feedback 2026', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'audience', type: 'string', description: 'Who it is for, as the link card words it.', example: 'players of Crystal Groves', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'offers_credit', type: 'boolean', description: 'True when an organization gives a bonus credit toward class levels for answering.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'close_at', type: ['string', 'null'], format: 'local-date-time', description: 'Scheduled close, local to the ORK; null when none.', example: '2026-12-31T23:59:00', x: ['ork-visibility' => 'public']),
    ]
)]
final class SurveyLinkPreview
{
}
