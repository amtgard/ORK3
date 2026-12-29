<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * An event occurrence offered by the builder's audience picker (Survey::eventOptions). Attributes only. Every property
 * is `authenticated`: the routes that return it are decided by their policy (survey.manage, survey.create or a
 * signed-in caller), so the tier only keeps the fields from an anonymous caller.
 */
#[OA\Schema(
    schema: 'SurveyEventOption',
    description: 'An event occurrence a survey\'s audience can be limited to ("attended this event").',
    properties: [
        new OA\Property(property: 'occurrence_id', type: 'integer', format: 'int64', description: 'Event occurrence id.', example: 3301, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'label', type: 'string', description: 'Event name and start date.', example: 'Midwinter Coronation — January 10, 2027', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyEventOption
{
}
