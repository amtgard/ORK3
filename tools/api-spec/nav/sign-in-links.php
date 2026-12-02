<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Sign-in links',
    'description' => 'Let players sign themselves in. An officer [creates a sign-in link](op:createAttendanceLink) for a park, kingdom or event (a kingdom or park event; an old player- or unit-owned event takes none) and shares it, often as a QR code; officers [list the active links](op:listAttendanceLinks) and [revoke one](op:deleteAttendanceLink) when done. '
        . 'The player\'s app [reads what the link is for](op:getAttendanceLinkByToken), suggests [their last class](op:getMyLastAttendanceClass), [signs them in](op:createAttendanceLinkSignIn) and [shows the sign-in](op:getMyAttendanceLinkSignIn). '
        . 'A player can [change the class](op:updateMyAttendance) on their own sign-in.',
    'operations' => [
        'listAttendanceLinks',
        'createAttendanceLink',
        'deleteAttendanceLink',
        'getAttendanceLinkByToken',
        'getMyLastAttendanceClass',
        'createAttendanceLinkSignIn',
        'getMyAttendanceLinkSignIn',
        'updateMyAttendance',
    ],
];
