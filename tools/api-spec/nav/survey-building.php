<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Survey building',
    'description' => 'For survey owners (officers with `create` authority over the kingdom or park, or ORK admins for an Amtgard-wide survey). [List the scopes you may create surveys for](op:listSurveyScopes) and [the surveys you manage or share](op:listSurveys), then [get a survey as its managers see it](op:getSurvey). '
        . '[Event options](op:listSurveyEventOptions) limit a survey\'s audience to events, and [the activity log](op:listSurveyActivity) records who changed what. '
        . 'To build one, [create a survey](op:createSurvey) (or [clone an existing one](op:cloneSurvey)): it starts as a draft with its first page. [Change its settings](op:updateSurvey) (schedule, audience, how results are shared), then [add questions](op:createSurveyQuestion) to that page and set each prompt and its options (a new question starts with a placeholder prompt; see [Survey pages and questions](op:createSurveyPage) for more pages), '
        . 'then publish it: [open it](op:setSurveyStatus) (status `open`), which checks the whole survey and locks its structure. Results are read in [Survey results and credit](op:getSurveyResults). A draft that has collected nothing can be [deleted](op:deleteSurvey); anything else is archived instead.',
    'operations' => [
        'listSurveyScopes',
        'listSurveys',
        'createSurvey',
        'getSurvey',
        'deleteSurvey',
        'updateSurvey',
        'listSurveyEventOptions',
        'listSurveyActivity',
        'cloneSurvey',
        'setSurveyStatus',
    ],
];
