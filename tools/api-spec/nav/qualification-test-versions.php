<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Qualification test versions',
    'description' => 'A version (set) is the fixed list of questions a test draws from. [List a test\'s versions](op:listKingdomQualTestSets), [preview a test draw](op:getKingdomQualTestPreview) and [export a version as text](op:getQualSetExportTxt) for review.',
    'operations' => [
        'listKingdomQualTestSets',
        'getKingdomQualTestPreview',
        'getQualSetExportTxt',
    ],
];
