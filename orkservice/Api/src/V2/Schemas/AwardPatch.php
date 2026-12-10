<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * Body of PATCH /v2/awards/{award_id} (W-26). Attributes only. PATCH merge semantics (standard 2.6). `is_ladder` and
 * `is_title` are deliberately absent: flipping either would silently re-rank or re-label every award already given,
 * so a body that sends one is a 422 (additionalProperties false).
 */
#[OA\Schema(
    schema: 'AwardPatch',
    description: 'Changes to a catalogue award; absent properties are left unchanged. `is_ladder` and `is_title` cannot be changed.',
    additionalProperties: false,
    example: ['deprecated' => true],
    properties: [
        new OA\Property(property: 'name', type: 'string', minLength: 1, maxLength: 100, description: 'Award or title name; unique in the catalogue. The reserved system names (see the operation) cannot be taken, and an award holding one keeps it.', example: 'Order of the Test'),
        new OA\Property(property: 'title_class', type: 'integer', minimum: 0, maximum: 1000, description: 'Cosmetic ordering class of titles; higher sorts first.', example: 10),
        new OA\Property(property: 'peerage', type: 'string', enum: ['none', 'knight', 'squire', 'man_at_arms', 'page', 'lords_page', 'master', 'paragon', 'apprentice', 'kingdom_level_award'], description: 'The peerage the award belongs to, or none. Refused (409) once any kingdom or player holds the award.', example: 'none'),
        new OA\Property(property: 'officer_role', type: 'string', enum: ['none', 'kingdom', 'park', 'principality', 'bod', 'other_officer'], description: 'The kind of office the award marks, or none. Refused (409) once any kingdom or player holds the award.', example: 'none'),
        new OA\Property(property: 'deprecated', type: 'boolean', description: 'Marks the award as deprecated in the catalogue list. Informational only: nothing refuses a deprecated award, kingdoms that offer it keep offering it, and it can still be granted.', example: true),
    ]
)]
final class AwardPatch
{
}
