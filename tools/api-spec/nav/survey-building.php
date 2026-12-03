<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Survey building',
    'description' => 'For survey owners. [List the scopes you may create surveys for](op:listSurveyScopes) and [the surveys you manage or share](op:listSurveys), then [get a survey as its managers see it](op:getSurvey). '
        . '[Event options](op:listSurveyEventOptions) limit a survey\'s audience to events, and [the activity log](op:listSurveyActivity) records who changed what. '
        . 'To build one, [create a survey](op:createSurvey) (or [clone an existing one](op:cloneSurvey)), [change its settings](op:updateSurvey), add its pages and questions (see Survey pages and questions), '
        . 'then [open it](op:setSurveyStatus). A draft that has collected nothing can be [deleted](op:deleteSurvey); anything else is archived instead.',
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
