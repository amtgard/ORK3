<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Calendar',
    'description' => 'Everything on the calendar in one feed. [List calendar entries in a date range](op:listCalendar), or [a kingdom\'s](op:listKingdomCalendar) or [a park\'s](op:listParkCalendar) calendar, and [get a calendar item](op:getCalendarItem). '
        . 'Officers with create authority [add a calendar item](op:createCalendarItem) to a park or kingdom calendar, [change it](op:updateCalendarItem) and [delete it](op:deleteCalendarItem). '
        . 'Calendar apps subscribe to [a kingdom\'s ICS feed](op:getKingdomEventsIcs). '
        . 'The Era Phoenice calendar gives [today](op:getEraPhoeniceToday), [any date](op:getEraPhoeniceDate) and [the Amtgard holidays](op:listEraPhoeniceHolidays).',
    'operations' => [
        'listCalendar',
        'listKingdomCalendar',
        'listParkCalendar',
        'createCalendarItem',
        'getCalendarItem',
        'deleteCalendarItem',
        'updateCalendarItem',
        'getKingdomEventsIcs',
        'getEraPhoeniceToday',
        'getEraPhoeniceDate',
        'listEraPhoeniceHolidays',
    ],
];
