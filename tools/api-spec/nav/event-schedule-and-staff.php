<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Event schedule and staff',
    'description' => 'The organiser\'s view of one occurrence (create the event and the occurrence first, in [Events](op:createEventOccurrence)). [The schedule](op:listEventOccurrenceSchedule) lists what happens when, in the event\'s local time: [add an item](op:createEventOccurrenceScheduleItem) (categories come from [the category list](op:listScheduleCategories)), then [change it](op:updateEventOccurrenceScheduleItem) or [delete it](op:deleteEventOccurrenceScheduleItem), each guarded by the item\'s `etag` in `If-Match`. '
        . 'Many changes at once go in [a batch](op:createEventOccurrenceScheduleBatch), applied all or none. [Schedules of other occurrences](op:listEventOccurrenceScheduleCopySources) can be [copied in](op:createEventOccurrenceScheduleCopy), and [the embed view](op:getEventEmbed) puts a schedule on another site. '
        . '[The staff list](op:listEventOccurrenceStaff) names who runs the occurrence: [add a staff member](op:createEventOccurrenceStaff) with the capabilities they need (`can_manage`, `can_attendance`, `can_schedule`, `can_feast`; their role is only a title), or [remove one](op:deleteEventOccurrenceStaff).',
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
