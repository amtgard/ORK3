<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Qualification test versions',
    'description' => 'A version (set) is the fixed list of questions a test draws from. [List a test\'s versions](op:listKingdomQualTestSets) and [start the next one](op:createKingdomQualTestSet), which begins as a copy of the live version\'s questions. '
        . '[Preview a test draw](op:getKingdomQualTestPreview) to see what players would get. Build the draft: [put a question in](op:setQualSetQuestion) or [take one out](op:deleteQualSetQuestion), [rename it or set its rules edition](op:updateQualSet), '
        . 'and [export it as text](op:getQualSetExportTxt) for review. When it is ready, [publish it](op:publishQualSet), which retires the live version, or [discard the draft](op:deleteQualSet).',
    'operations' => [
        'listKingdomQualTestSets',
        'createKingdomQualTestSet',
        'getKingdomQualTestPreview',
        'deleteQualSet',
        'updateQualSet',
        'setQualSetQuestion',
        'deleteQualSetQuestion',
        'publishQualSet',
        'getQualSetExportTxt',
    ],
];
