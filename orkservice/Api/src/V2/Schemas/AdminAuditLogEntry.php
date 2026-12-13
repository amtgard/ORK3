<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminAuditLogEntry',
    description: 'One row of the danger audit log: a sensitive change made through the website or the JSON service. Credentials are redacted before they are stored and again here.',
    properties: [
        new OA\Property(property: 'danger_audit_id', type: 'integer', format: 'int64', description: 'Row id.', example: 642001, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'method_call', type: 'string', description: 'The domain method that was called.', example: 'Player/SetBan', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'entity', type: ['string', 'null'], description: 'The kind of record changed (Player, Park, Kingdom, Event, Unit and so on). Null when none.', example: 'Player', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'entity_id', type: ['integer', 'null'], format: 'int64', description: 'Id of the record changed. Null when none.', example: 4412, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'by_player_id', type: ['integer', 'null'], format: 'int64', description: 'The player who made the change. Null when unknown.', example: 77, x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'by_persona', type: ['string', 'null'], description: 'Persona of that player. Null when unknown.', example: 'Sir Example', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'modified_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the change was made (server wall-clock time, no offset). Null when none.', example: '2026-11-30T14:05:09', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'parameters', type: ['string', 'null'], description: 'The call\'s parameters as JSON text, credentials redacted (best effort), cut at 8000 characters; a cut text may not be valid JSON. Null when empty.', example: '{"mundane_id":4412}', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'prior_state', type: ['string', 'null'], description: 'The record before the change, as JSON text, credentials redacted (best effort), cut at 8000 characters; a cut text may not be valid JSON. Null when empty.', example: '{"active":1}', x: ['ork-visibility' => 'admin']),
        new OA\Property(property: 'post_state', type: ['string', 'null'], description: 'The record after the change, as JSON text, credentials redacted (best effort), cut at 8000 characters; a cut text may not be valid JSON. Null when empty.', example: '{"active":0}', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminAuditLogEntry
{
}
