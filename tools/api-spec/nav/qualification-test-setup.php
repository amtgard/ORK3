<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Qualification test setup',
    'description' => 'For a kingdom\'s Reeve and Corpora test managers. Check [the test settings](op:getKingdomQualTestConfig) and [who manages the test](op:listKingdomQualTestManagers). '
        . 'The question bank holds [the kingdom\'s questions](op:listKingdomQualTestQuestions), [each with its answer key](op:getQualQuestion), and draws on [the Global Question Library](op:listKingdomQualTestLibrary); [reports on a question](op:listQualQuestionReports) flag the ones players found wrong.',
    'operations' => [
        'getKingdomQualTestConfig',
        'listKingdomQualTestManagers',
        'listKingdomQualTestQuestions',
        'getQualQuestion',
        'listKingdomQualTestLibrary',
        'listQualQuestionReports',
    ],
];
