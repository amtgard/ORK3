<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Survey pages and questions',
    'description' => 'The structure of a draft survey, for its managers. A survey is pages of questions: [add a page](op:createSurveyPage), [put the pages in order](op:setSurveyPageOrder), '
        . '[change a page](op:updateSurveyPage) or [delete it](op:deleteSurveyPage). Fill a page with questions: [add a question](op:createSurveyQuestion) of one of [the question types](op:listSurveyQuestionTypes), [reorder them](op:setSurveyQuestionOrder), '
        . '[change one](op:updateSurveyQuestion), [move it to another page](op:moveSurveyQuestion), [duplicate it](op:duplicateSurveyQuestion) or [delete it](op:deleteSurveyQuestion); '
        . '[replace its options](op:setSurveyQuestionOptions) and [upload images](op:createSurveyImage) (or [delete one](op:deleteSurveyImage)) to illustrate them, and [preview the Markdown](op:previewSurveyMarkdown) of any copy. Once a survey has been opened its structure is locked (409) and only wording can change.',
    'operations' => [
        'createSurveyPage',
        'setSurveyPageOrder',
        'deleteSurveyPage',
        'updateSurveyPage',
        'createSurveyQuestion',
        'setSurveyQuestionOrder',
        'deleteSurveyQuestion',
        'updateSurveyQuestion',
        'duplicateSurveyQuestion',
        'moveSurveyQuestion',
        'setSurveyQuestionOptions',
        'createSurveyImage',
        'deleteSurveyImage',
        'previewSurveyMarkdown',
    ],
];
