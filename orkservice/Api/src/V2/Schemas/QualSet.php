<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * A test version. Manager routes only. Attributes only.
 */
#[OA\Schema(
    schema: 'QualSet',
    description: 'One version (question set) of a kingdom\'s qualification test.',
    properties: [
        new OA\Property(property: 'qual_set_id', type: 'integer', format: 'int64', description: 'Set id.', example: 41, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'name', type: 'string', description: 'The version\'s name, such as "Version 3".', example: 'Version 3', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rules_version', type: 'string', description: 'Edition of the rules the version is built on; empty when none.', example: 'Rules of Play 7.0', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'status', type: 'string', description: 'The published version is the live test; there is at most one draft; retired versions are history.', enum: ['draft', 'published', 'retired'], example: 'published', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'member_count', type: 'integer', description: 'Active questions in the version: what a draw can reach.', example: 48, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'total_count', type: 'integer', description: 'All questions the version contained, archived ones included.', example: 50, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the version was created; null when unrecorded.', example: '2026-04-02T10:00:00', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'published_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the version went live; null for a draft.', example: '2026-04-03T10:00:00', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class QualSet
{
}
