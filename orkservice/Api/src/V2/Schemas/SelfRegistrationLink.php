<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** A park's self-registration link, as its creating officer receives it (W-23.2). The link_token is a capability secret. Attributes only. */
#[OA\Schema(
    schema: 'SelfRegistrationLink',
    description: 'A self-registration link of a park. The `link_token` is a secret: whoever holds it may create one account in the park until the link expires.',
    required: ['park_id', 'expires_at'],
    properties: [
        new OA\Property(property: 'link_token', type: 'string', description: 'The secret of the link: 48 hexadecimal characters, for the path of GET /v2/self-registration-links/{link_token} and its registrations. Returned only here; keep it out of logs and analytics.', example: '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a6978', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'park_id', type: 'integer', format: 'int64', description: 'The park new players join through the link.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', description: 'When the link stops working (UTC), 15 minutes after it was made.', example: '2026-12-02T03:15:00Z', x: ['ork-visibility' => 'public']),
    ]
)]
final class SelfRegistrationLink
{
}
