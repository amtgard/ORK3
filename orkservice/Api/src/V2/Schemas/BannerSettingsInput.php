<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/{players,parks,kingdoms,units,events}/{id}/banner. Attributes only. No `required` list: a PATCH
 * changes only the settings it names, and the handler answers 422 when it names none (the domain would turn every
 * missing key into 0 or 50, so the wrapper merges, P3-11).
 */
#[OA\Schema(
    schema: 'BannerSettingsInput',
    description: 'Banner display settings to change. Settings not sent keep their value. At least one is required.',
    additionalProperties: false,
    example: ['show_logo' => true, 'vignette' => false, 'offset_x' => 40, 'offset_y' => 30],
    properties: [
        new OA\Property(property: 'show_logo', type: 'boolean', description: 'Draw the heraldry over the banner.'),
        new OA\Property(property: 'vignette', type: 'boolean', description: 'Darken the banner edges.'),
        new OA\Property(property: 'offset_x', type: 'integer', minimum: 0, maximum: 100, description: 'Horizontal position of the visible part of the image, as a percentage.'),
        new OA\Property(property: 'offset_y', type: 'integer', minimum: 0, maximum: 100, description: 'Vertical position of the visible part of the image, as a percentage.'),
    ]
)]
final class BannerSettingsInput
{
}
