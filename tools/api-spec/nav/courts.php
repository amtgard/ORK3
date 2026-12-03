<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Courts',
    'description' => 'Planning and running court. [List the courts](op:listCourts) of a kingdom or park, [create one](op:createCourt) and [get it with its agenda](op:getCourt); [change its details](op:updateCourt), then [publish it](op:setCourtStatus) when it is ready and [set its mode](op:setCourtMode) to plan ahead or run it live. '
        . 'While court runs, [announce that you are viewing it](op:touchCourtPresence) so several managers see each other, and poll [its live state](op:getCourtState). [Mark it printed](op:markCourtPrinted) when the packet goes to paper. '
        . 'The awards and honours on the agenda are its lines, in the Court lines section; [the notes](op:listCourtNotes) hold the court\'s reminders and share its running order: [add one](op:createCourtNote), [change it](op:updateCourtNote) or [remove it](op:deleteCourtNote). When court is over, [finalize it](op:finalizeCourt): every staged line is granted on the players\' records and the court is completed; a complete court is never changed again.',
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
        'createCourtNote',
        'deleteCourtNote',
        'updateCourtNote',
        'finalizeCourt',
    ],
];
