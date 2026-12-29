<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Reference data',
    'description' => 'Lists that change rarely, for pickers and labels. They are public and cached: fetch them once and keep them. '
        . '[Attendance classes](op:listAttendanceClasses) and [class level thresholds](op:listClassLevels) drive sign-ins and class displays; [pronouns](op:listPronouns) and [pride flags](op:listPrideFlags) feed profile pickers. '
        . '[Voting rules](op:listVotingRules), [schedule categories](op:listScheduleCategories) and [survey question types](op:listSurveyQuestionTypes) serve the voting, event and survey tools.',
    'operations' => [
        'listAttendanceClasses',
        'listClassLevels',
        'listPronouns',
        'listPrideFlags',
        'listVotingRules',
        'listScheduleCategories',
        'listSurveyQuestionTypes',
    ],
];
