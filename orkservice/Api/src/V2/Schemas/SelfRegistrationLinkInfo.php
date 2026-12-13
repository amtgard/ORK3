<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Where a self-registration link creates an account, by its token (W-23.2). Never carries the token. Attributes only. */
#[OA\Schema(
    schema: 'SelfRegistrationLinkInfo',
    description: 'The park and kingdom a self-registration link creates an account in, and when the link expires. Never carries the token itself.',
    required: ['park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'expires_at'],
    properties: [
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'The park the new player joins.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: 'string', description: 'Name of that park.', example: 'Mists of Avalon', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_id', type: 'integer', format: 'int64', description: 'The park\'s kingdom, which becomes the new player\'s home kingdom.', example: 3, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'kingdom_name', type: 'string', description: 'Name of that kingdom.', example: 'Kingdom of the Wetlands', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', description: 'When the link stops working (UTC).', example: '2026-12-02T03:15:00Z', x: ['ork-visibility' => 'public']),
    ]
)]
final class SelfRegistrationLinkInfo
{
}
