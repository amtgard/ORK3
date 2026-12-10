<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Park day sign-ins',
    'description' => 'The park officer\'s park day (an officer with `edit` authority over the park or its kingdom). The park comes from [the signed-in player](op:getMe) or [a park search](op:listParks), and the classes from [the class list](op:listAttendanceClasses). '
        . 'Pick from [who has attended lately](op:listParkRecentAttendees) (the last 90 days; [search](op:searchAll) for anyone else), then [record each sign-in](op:createAttendance) with the class played: one call per player, each with its own `Idempotency-Key`, usually 1 credit. '
        . '[The day\'s attendance](op:listParkAttendance) and [the field count](op:getParkFieldCount) show who is here; [remove](op:deleteAttendance) or [correct](op:updateAttendance) a mistaken sign-in. Players can also sign themselves in through [a sign-in link](op:createAttendanceLink); sign-ins at an event go through [the occurrence\'s attendance](op:createEventOccurrenceAttendance) (or `occurrence_id` here). '
        . 'History pages step through [the dates with attendance](op:getParkAttendanceDates) and [the dates either side of one](op:getParkAttendanceAdjacentDates), and show [average attendance](op:getParkAttendanceAverages).',
    'operations' => [
        'listParkRecentAttendees',
        'createAttendance',
        'listParkAttendance',
        'getParkFieldCount',
        'deleteAttendance',
        'updateAttendance',
        'getParkAttendanceDates',
        'getParkAttendanceAdjacentDates',
        'getParkAttendanceAverages',
    ],
];
