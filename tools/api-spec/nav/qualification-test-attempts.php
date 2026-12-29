<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Qualification test attempts',
    'description' => 'Taking a test, and the results. A player [starts a kingdom\'s test](op:createKingdomQualTestAttempt), which serves the questions they must answer; '
        . 'where the kingdom allows it they may [check an answer](op:createQualOpenAttemptCheck) as they go, then [submit every answer](op:createQualOpenAttemptAnswer) once, '
        . 'and [report a question](op:createQualQuestionReport) that seems wrong. A player sees [their qualification standing](op:listPlayerQualResults) and [their attempts](op:listPlayerQualAttempts) in a kingdom, and [one attempt with its answers](op:getQualAttempt). '
        . 'Managers read [the kingdom\'s results report](op:listKingdomQualTestResults), and can [reset every player\'s retakes](op:deleteKingdomQualTestRetakes) or [one player\'s](op:deleteKingdomQualTestRetake).',
    'operations' => [
        'createKingdomQualTestAttempt',
        'createQualOpenAttemptCheck',
        'createQualOpenAttemptAnswer',
        'listPlayerQualResults',
        'listPlayerQualAttempts',
        'getQualAttempt',
        'listKingdomQualTestResults',
        'deleteKingdomQualTestRetakes',
        'deleteKingdomQualTestRetake',
    ],
];
