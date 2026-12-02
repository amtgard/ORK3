<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Events',
    'description' => 'Events and their occurrences (each date an event runs). [List events](op:listEvents), or a [kingdom\'s](op:listKingdomEvents) or [park\'s](op:listParkEvents) events, and [get one](op:getEvent). '
        . 'Planning a new event starts from [past events to copy](op:listEventsCopySources) or [a kingdom\'s events as templates](op:listKingdomEventTemplates). '
        . '[Create an event](op:createEvent) (optionally copying an earlier one), [rename it](op:updateEvent), [publish or hide it](op:setEventStatus) as a draft, or [delete it](op:deleteEvent) once it has no occurrences. '
        . '[List an event\'s occurrences](op:listEventOccurrences) and [get one with its page details](op:getEventOccurrence), or [by its id alone](op:getOccurrence). Event times are local to the event, without an offset.',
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
        'getEventOccurrence',
        'getOccurrence',
    ],
];
