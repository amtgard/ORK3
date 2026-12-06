<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminReleaseLinkTile',
    description: 'A titled list of links that give examples of a release feature in use.',
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Tile title.', example: 'Kingdoms with the Reeve\'s Test enabled', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'items', type: 'array', description: 'The links.', items: new OA\Items(ref: '#/components/schemas/AdminReleaseLink'), maxItems: 5000, example: [], x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminReleaseLinkTile
{
}
