<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Survey results and credit',
    'description' => 'After the responses come in. [Get the results](op:getSurveyResults), filtered by [kingdom](op:listSurveyResultsKingdoms) and other lenses; [the responses](op:listSurveyResponses) and [the CSV export](op:getSurveyExportCsv) give the rows, naming respondents only where they consented; [deleting the responses](op:deleteSurveyResponses) clears them all and needs `?confirm=true`. '
        . '[The credit panel](op:getSurveyCredit) shows the bonus credit a survey grants. An officer of an org the survey reaches '
        . '[turns its credit on](op:setSurveyCredit) (the survey\'s own category is made in the owning kingdom) or [off](op:deleteSurveyCredit), '
        . 'and [posts the credits still owed](op:createSurveyCreditReconciliation).',
    'operations' => [
        'listSurveyResponses',
        'deleteSurveyResponses',
        'getSurveyResults',
        'listSurveyResultsKingdoms',
        'getSurveyExportCsv',
        'getSurveyCredit',
        'setSurveyCredit',
        'deleteSurveyCredit',
        'createSurveyCreditReconciliation',
    ],
];
