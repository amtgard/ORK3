<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Taking surveys',
    'description' => 'For respondents. [List the open surveys the caller may answer](op:listMySurveysAvailable), or start from a share link\'s [public preview](op:getSurveysBySlugPreview). '
        . '[Check eligibility](op:getSurveyEligibility), then [get the survey for answering](op:getSurveyDefinition). '
        . '[Record the start](op:createSurveyStart) when the questions are shown, [save a draft](op:setSurveyDraft) to resume later, and '
        . '[send the response](op:createSurveyResponse) with the data-gate choice (an Idempotency-Key is required). Where the survey allows it, '
        . '[read back](op:getSurveyResponsesMine) and [change](op:replaceSurveyResponsesMine) the answers until it closes. '
        . 'Only a signed-in player answers: a key that acts as its owner cannot.',
    'operations' => [
        'listMySurveysAvailable',
        'getSurveysBySlugPreview',
        'getSurveyEligibility',
        'getSurveyDefinition',
        'createSurveyStart',
        'setSurveyDraft',
        'createSurveyResponse',
        'getSurveyResponsesMine',
        'replaceSurveyResponsesMine',
    ],
];
