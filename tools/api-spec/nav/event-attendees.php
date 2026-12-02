<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Event attendees',
    'description' => 'Who is coming and who came. A player sees [their upcoming RSVPs](op:listMyRsvps); organisers [list who RSVPed](op:listEventOccurrenceRsvps), [count RSVPs for several occurrences](op:listOccurrencesRsvpCounts) and plan the feast from [the dietary summary](op:listEventOccurrenceDietarySummary). '
        . 'After the event, [the occurrence\'s attendance](op:listEventOccurrenceAttendance) shows who signed in.',
    'operations' => [
        'listMyRsvps',
        'listEventOccurrenceRsvps',
        'listOccurrencesRsvpCounts',
        'listEventOccurrenceDietarySummary',
        'listEventOccurrenceAttendance',
    ],
];
