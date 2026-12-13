<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ScheduleCategory',
    description: 'A category an event schedule item can carry, with the colours and icon the website draws it in.',
    required: ['name', 'key', 'tag', 'icon', 'color', 'background', 'color_dark', 'background_dark', 'bold', 'aliases', 'keywords', 'keyword_rank'],
    properties: [
        new OA\Property(property: 'name', type: 'string', description: 'Category name, as stored on a schedule item.', example: 'Feast and Food', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'key', type: 'string', description: 'Keyboard shortcut of the category in the schedule editor.', example: '6', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'tag', type: 'string', description: 'The hashtag the schedule entry grammar writes for this category.', example: 'feast', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'icon', type: 'string', description: 'Font Awesome icon class.', example: 'fa-utensils', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'color', type: 'string', description: 'Text and accent colour (light theme), hex.', example: '#e65100', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'background', type: 'string', description: 'Background colour (light theme), hex.', example: '#fff3e0', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'color_dark', type: 'string', description: 'Text and accent colour (dark theme), hex.', example: '#ffb74d', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'background_dark', type: 'string', description: 'Background colour (dark theme), hex.', example: '#3a2410', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'bold', type: 'string', description: 'Solid fill colour behind white text, hex.', example: '#bf4d00', x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'aliases', type: 'array', items: new OA\Items(type: 'string'), description: 'Other names the entry grammar accepts for this category.', example: ['feast', 'food'], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'keywords', type: 'array', items: new OA\Items(type: 'string'), description: 'Title words that suggest this category.', example: ['feast', 'dinner'], x: ['ork-visibility' => 'public']),
        new OA\Property(property: 'keyword_rank', type: 'integer', description: 'Order in which categories are tried when guessing from a title; lower is tried first.', example: 2, x: ['ork-visibility' => 'public']),
    ]
)]
final class ScheduleCategory
{
}
