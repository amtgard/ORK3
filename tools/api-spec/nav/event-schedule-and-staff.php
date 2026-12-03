<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Event schedule and staff',
    'description' => 'The organiser\'s view of one occurrence. [The schedule](op:listEventOccurrenceSchedule) lists what happens when: [add an item](op:createEventOccurrenceScheduleItem), then [change it](op:updateEventOccurrenceScheduleItem) or [delete it](op:deleteEventOccurrenceScheduleItem), each guarded by the item\'s `etag` in `If-Match`. '
        . 'Many changes at once go in [a batch](op:createEventOccurrenceScheduleBatch), applied all or none. [Schedules of other occurrences](op:listEventOccurrenceScheduleCopySources) can be [copied in](op:createEventOccurrenceScheduleCopy), and [the embed view](op:getEventEmbed) puts a schedule on another site. '
        . '[The staff list](op:listEventOccurrenceStaff) names who runs the occurrence: [add a staff member](op:createEventOccurrenceStaff) with the capabilities they need, or [remove one](op:deleteEventOccurrenceStaff).',
    'operations' => [
        'listEventOccurrenceSchedule',
        'createEventOccurrenceScheduleItem',
        'deleteEventOccurrenceScheduleItem',
        'updateEventOccurrenceScheduleItem',
        'createEventOccurrenceScheduleBatch',
        'listEventOccurrenceScheduleCopySources',
        'createEventOccurrenceScheduleCopy',
        'getEventEmbed',
        'listEventOccurrenceStaff',
        'createEventOccurrenceStaff',
        'deleteEventOccurrenceStaff',
    ],
];
