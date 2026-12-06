<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Events',
    'description' => 'Events and their occurrences (each date an event runs). [List events](op:listEvents), or a [kingdom\'s](op:listKingdomEvents) or [park\'s](op:listParkEvents) events, and [get one](op:getEvent). '
        . 'Planning a new event starts from [past events to copy](op:listEventsCopySources) or [a kingdom\'s events as templates](op:listKingdomEventTemplates). '
        . '[Create an event](op:createEvent) for a kingdom or a park (needs `create` authority over it; optionally copying an earlier one). It is published at once unless you send `status: draft`: send `draft` while you add the occurrence, schedule and staff, then publish it. A new event has no date until you [add an occurrence](op:createEventOccurrence) with its dates, fees and links (or copy one); its schedule and staff follow in [Event schedule and staff](op:listEventOccurrenceSchedule). '
        . '[Rename the event](op:updateEvent), [publish or hide it](op:setEventStatus) as a draft, or [delete it](op:deleteEvent) once it has no occurrences. '
        . '[List an event\'s occurrences](op:listEventOccurrences), [get one with its page details](op:getEventOccurrence), '
        . '[change it](op:updateEventOccurrence), [make it the current one](op:setEventOccurrenceCurrent) or [delete it](op:deleteEventOccurrence) while it has no RSVPs or attendance; an occurrence can also be [read by its id alone](op:getOccurrence). Event times are local to the event, without an offset.',
    'operations' => [
        'listEvents',
        'createEvent',
        'listKingdomEvents',
        'listParkEvents',
        'listEventsCopySources',
        'listKingdomEventTemplates',
        'getEvent',
        'deleteEvent',
        'updateEvent',
        'setEventStatus',
        'listEventOccurrences',
        'createEventOccurrence',
        'getEventOccurrence',
        'deleteEventOccurrence',
        'updateEventOccurrence',
        'setEventOccurrenceCurrent',
        'getOccurrence',
    ],
];
