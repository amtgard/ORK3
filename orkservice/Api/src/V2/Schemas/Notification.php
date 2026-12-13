<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One in-app notification of the signed-in player (GET /me/notifications). Attributes only. */
#[OA\Schema(
    schema: 'Notification',
    description: 'An in-app notice for the signed-in player, such as a recommendation granted. Always the caller\'s own.',
    properties: [
        new OA\Property(property: 'notification_id', type: 'integer', format: 'int64', description: 'Notification id.', example: 881, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'type', type: 'string', description: 'Kind of notice, a short machine label.', example: 'recommendation_granted', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'message', type: 'string', description: 'The text shown to the player.', example: 'Your recommendation for Bob the Bold was granted.', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'link', type: ['string', 'null'], description: 'Website path the notice points to; null when it has none.', example: '/orkui/index.php?Route=Player/profile/12', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'read', type: 'boolean', description: 'True once the notice has been marked read.', example: false, x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'read_at', type: ['string', 'null'], format: 'local-date-time', description: 'When it was marked read, wall-clock; null while unread.', example: '2026-11-25T08:30:00', x: ['ork-visibility' => 'self']),
        new OA\Property(property: 'created_at', type: ['string', 'null'], format: 'local-date-time', description: 'When the notice was created, wall-clock.', example: '2026-11-24T19:05:00', x: ['ork-visibility' => 'self']),
    ]
)]
final class Notification
{
}
