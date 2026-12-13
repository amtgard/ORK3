<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Qualification test setup',
    'description' => 'For a kingdom\'s Reeve and Corpora test managers. Check [the test settings](op:getKingdomQualTestConfig) and [save them](op:setKingdomQualTestConfig), and see [who manages the test](op:listKingdomQualTestManagers); '
        . '[name a manager](op:setKingdomQualTestManager) or [remove one](op:deleteKingdomQualTestManager). '
        . 'The question bank holds [the kingdom\'s questions](op:listKingdomQualTestQuestions): [write a new one](op:createKingdomQualTestQuestion), [import many](op:createKingdomQualTestQuestionImport), [archive or restore several](op:updateKingdomQualTestQuestionStatuses), '
        . '[read one with its answer key](op:getQualQuestion), [edit it](op:updateQualQuestion), [duplicate it](op:createQualQuestionDuplicate) or [reset its success rate](op:createQualQuestionStatsReset). '
        . 'The bank also draws on [the Global Question Library](op:listKingdomQualTestLibrary), from which you can [copy a question](op:createKingdomQualTestLibraryCopy); [reports on a question](op:listQualQuestionReports) flag the ones players found wrong (a player [files one](op:createQualQuestionReport) on a question they were asked), and you can [clear them](op:deleteQualQuestionReports) once it is fixed.',
    'operations' => [
        'getKingdomQualTestConfig',
        'setKingdomQualTestConfig',
        'listKingdomQualTestManagers',
        'setKingdomQualTestManager',
        'deleteKingdomQualTestManager',
        'listKingdomQualTestQuestions',
        'createKingdomQualTestQuestion',
        'updateKingdomQualTestQuestionStatuses',
        'createKingdomQualTestQuestionImport',
        'getQualQuestion',
        'updateQualQuestion',
        'createQualQuestionDuplicate',
        'createQualQuestionStatsReset',
        'listKingdomQualTestLibrary',
        'createKingdomQualTestLibraryCopy',
        'listQualQuestionReports',
        'createQualQuestionReport',
        'deleteQualQuestionReports',
    ],
];
