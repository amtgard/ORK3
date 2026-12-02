<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Taking surveys',
    'description' => 'For respondents. [List the open surveys the caller may answer](op:listMySurveysAvailable), or start from a share link\'s [public preview](op:getSurveysBySlugPreview). '
        . '[Check eligibility](op:getSurveyEligibility), then [get the survey for answering](op:getSurveyDefinition).',
    'operations' => [
        'listMySurveysAvailable',
        'getSurveysBySlugPreview',
        'getSurveyEligibility',
        'getSurveyDefinition',
    ],
];
