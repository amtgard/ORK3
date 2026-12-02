<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Park day sign-ins',
    'description' => 'The park officer\'s park day. Pick from [who has attended lately](op:listParkRecentAttendees), then [record each sign-in](op:createAttendance) with the class played. '
        . '[The day\'s attendance](op:listParkAttendance) and [the field count](op:getParkFieldCount) show who is here; [remove](op:deleteAttendance) or [correct](op:updateAttendance) a mistaken sign-in. '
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
