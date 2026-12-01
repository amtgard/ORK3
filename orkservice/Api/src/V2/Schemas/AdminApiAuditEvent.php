<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminApiAuditEvent',
    description: 'One row of the v2 API audit log. Credentials are redacted before they are stored and again here.',
    properties: [
        new OA\Property(property: 'api_audit_id', type: 'integer', format: 'int64', description: 'Row id; newest rows have the largest id.', example: 91234, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'When the row was written (UTC).', example: '2026-11-30T14:05:09Z', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'event', type: 'string', description: 'The event name.', example: 'request.write', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'key_prefix', type: ['string', 'null'], description: 'Public prefix of the key used. Null when the call had no key.', example: 'a1B2c3D4e5F6', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'actor_player_id', type: ['integer', 'null'], format: 'int64', description: 'The player the call acted as. Null when none.', example: 4412, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'operation', type: ['string', 'null'], description: 'The operation id. Null when none.', example: 'putPlayerBan', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'target', type: ['string', 'null'], description: 'What the call touched. Null when none.', example: 'player:4412', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'status', type: 'integer', format: 'int64', description: 'The HTTP status answered.', example: 200, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'request_id', type: ['string', 'null'], description: 'The request id the response carried. Null when none.', example: '01JD5K3Q8M7Z0W2X4B6N8P1R3T', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'ip', type: ['string', 'null'], description: 'The caller\'s address (shortened after 90 days). Null when none.', example: '203.0.113.0', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'detail', type: ['string', 'null'], description: 'Extra detail as JSON text, with credentials redacted (best effort). Null when none.', example: '{"scope":"admin:write"}', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminApiAuditEvent
{
}
