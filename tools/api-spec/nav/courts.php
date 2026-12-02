<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Courts',
    'description' => 'Planning and running court. [List the courts](op:listCourts) of a kingdom or park and [get a court with its agenda](op:getCourt); while court runs, [its live state](op:getCourtState) keeps several managers in step. '
        . 'The awards and honours on the agenda are its lines, in the Court lines section; [the notes](op:listCourtNotes) hold the court\'s reminders.',
    'operations' => [
        'listCourts',
        'createCourt',
        'getCourt',
        'updateCourt',
        'setCourtStatus',
        'setCourtMode',
        'markCourtPrinted',
        'touchCourtPresence',
        'getCourtState',
        'listCourtNotes',
    ],
];
