<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** The dues expiry notice of the signed-in player (GET /me/dues-notice). Attributes only. */
#[OA\Schema(
    schema: 'DuesNotice',
    description: 'Where the signed-in player stands on dues, the same classification as the website\'s dues banner: `expiring` in the 30 days before the dues-until date, `lapsed` in the 30 days after it, otherwise `none`.',
    properties: [
        new OA\Property(property: 'state', type: 'string', enum: ['expiring', 'lapsed', 'none'], description: 'Notice state. `none` for a lifetime member, a player with no dues on file, or dues outside the notice window.', example: 'expiring', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'days', type: ['integer', 'null'], description: 'Days until the dues end (0 is today) when `expiring`, or days since they ended (1 is yesterday) when `lapsed`; null when `none`.', example: 12, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'dues_until', type: ['string', 'null'], format: 'date', description: 'The furthest non-revoked dues-until date; null when the player has no dues on file.', example: '2026-12-13', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'for_life', type: 'boolean', description: 'True when the player holds a non-revoked lifetime dues record.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'message', type: ['string', 'null'], description: 'The sentence the website shows; null when `none`.', example: 'Your dues expire in 12 days (Dec 13).', x: ['ork-visibility' => 'self']),
    ]
)]
final class DuesNotice
{
}
