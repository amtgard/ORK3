<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Court records',
    'description' => 'After court: make sure what was given is recorded. [Courts with grants marked but never finalized](op:listStalledCourts) and [published courts with nothing recorded](op:listUnrecordedCourts) are the follow-up lists. '
        . '[Completed courts](op:listCourtReports) and [a court\'s report](op:getCourtReport) show what was given.',
    'operations' => [
        'listStalledCourts',
        'listUnrecordedCourts',
        'listCourtReports',
        'getCourtReport',
    ],
];
