<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).
// H-15: the former "Court records" tag (4 operations: the follow-up lists and court reports) joined this one, as the
// last step of the same workflow.

return [
    'name' => 'Courts',
    'description' => 'Planning, running and recording court, for whoever manages courts in a kingdom or park (its editors, and its Monarch, Regent and Prime Minister). '
        . 'A court goes draft, then published, then complete. [List the courts](op:listCourts) of a kingdom or park, [create one](op:createCourt) as a draft (give it a `court_date`: only a court dated today or earlier can be finalized) and [get it with its agenda](op:getCourt); [change its details](op:updateCourt). '
        . 'Build the agenda in [Court lines](op:listCourtLines): one [line](op:createCourtLine) per award, with the recommendation behind it (one call per recommendation, naming any one id of a recommendation group: finalizing closes the rest; there is no bulk add), or [copy what the last court left ungiven](op:createCourtPrepopulation). '
        . '[Publish it](op:setCourtStatus) when it is ready and [set its mode](op:setCourtMode): `plan` while the agenda is prepared ahead (a planned court can then [stage every planned line at once](op:bulkStageCourtLines) under its Monarch), `run` to record it live, line by line (the mode guides the workflow; staging works in either mode once the court is published). '
        . 'While court runs, [announce that you are viewing it](op:touchCourtPresence) so several managers see each other, poll [its live state](op:getCourtState), and [stage each line](op:stageCourtLine) as it is given. [Mark it printed](op:markCourtPrinted) when the packet goes to paper. '
        . '[The notes](op:listCourtNotes) hold the court\'s reminders and share its running order: [add one](op:createCourtNote), [change it](op:updateCourtNote) or [remove it](op:deleteCourtNote). '
        . 'When court is over, [finalize it](op:finalizeCourt): every staged line is granted on the players\' records, the recommendations behind them are closed as granted, and the court is completed; a complete court is never changed again. '
        . 'Afterwards, the follow-up lists show [courts with lines staged but never finalized](op:listStalledCourts) and [published courts with nothing recorded](op:listUnrecordedCourts); [completed courts](op:listCourtReports) and [a court\'s report](op:getCourtReport) show what was given. A court is fully recorded when finalizing answers `completed: true` and no line of it is still `planned`, `announced` or `staged`.',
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
        'listStalledCourts',
        'listUnrecordedCourts',
        'listCourtReports',
        'getCourtReport',
    ],
];
