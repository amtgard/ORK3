<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One recent sign-in for the live ticker. The player is never named. Attributes only (R-07). All properties are public: the website shows them to a logged-out visitor. */
#[OA\Schema(
    schema: 'LiveSignin',
    description: 'One recent sign-in for the live ticker. The player is never named.',
    required: ['entered_at', 'park_id', 'park_name', 'park_title', 'event_id', 'occurrence_id', 'event_name', 'first_ever', 'self_service', 'online'],
    properties: [

        new OA\Property(property: 'entered_at', type: 'string', format: 'date-time', description: 'When the sign-in was entered.', example: '2026-12-01T20:04:11Z', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_id', type: ['integer', 'null'], format: 'int64', description: 'Park of the sign-in; null for an event sign-in.', example: 7, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_name', type: ['string', 'null'], description: 'Park name; null when none.', example: 'Dragonspire', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'park_title', type: ['string', 'null'], description: 'Park title (Barony, Shire and so on); null when none.', example: 'Barony', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_id', type: ['integer', 'null'], format: 'int64', description: 'Event of the sign-in; null for a park sign-in.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'occurrence_id', type: ['integer', 'null'], format: 'int64', description: 'Event occurrence of the sign-in; null when none.', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'event_name', type: ['string', 'null'], description: 'Event name; null for a park sign-in, and for an event that is not published (a draft).', example: null, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'first_ever', type: 'boolean', description: 'True when this is the player\'s first sign-in ever.', example: false, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'self_service', type: 'boolean', description: 'True when the player signed themself in through a sign-in link or self-registration.', example: true, x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'online', type: 'boolean', description: 'True for an online sign-in.', example: false, x: ['ork-visibility' => 'public']),
    ]
)]
final class LiveSignin
{
}
