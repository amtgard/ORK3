<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-13 report schema. Attributes only. */
#[OA\Schema(
    schema: 'ReportBeltlineLink',
    description: 'One squire, page, man-at-arms or woman-at-arms award and who gave it.',
    required: ['recipient_id', 'recipient_persona', 'giver_id', 'giver_persona', 'title_name', 'peerage', 'date'],
    properties: [
        new OA\Property(property: 'recipient_id', type: 'integer', format: 'int64', description: 'Player who received the award.', example: 12, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'recipient_persona', type: 'string', description: 'Persona of the recipient.', example: 'Bob the Bold', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'giver_id', type: ['integer', 'null'], format: 'int64', description: 'Player who gave the award. Null when none.', example: 15, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'giver_persona', type: ['string', 'null'], description: 'Persona of the giver. Null when none.', example: 'Sir Alys', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'title_name', type: 'string', description: 'Name of the award.', example: 'Squire to Sir Alys', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'peerage', type: ['string', 'null'], description: 'Peerage of the award: Squire, Man-At-Arms, Page or Lords-Page; null for a custom woman-at-arms title. Null when none.', example: 'Squire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'date', type: ['string', 'null'], format: 'date', description: 'Date the award was given. Null when none.', example: '2022-06-18', x: ['ork-visibility' => 'public']),
    ]
)]
final class ReportBeltlineLink
{
}
