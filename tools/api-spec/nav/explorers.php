<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Explorers',
    'description' => 'Build your own report. The Population Explorer starts from [its criteria, columns and options for a scope](op:getReportsPopulationRegistry), [runs a query](op:queryReportsPopulation) and [exports it as a spreadsheet](op:createReportsPopulationExport). '
        . 'The Award Explorer works the same way: [the registry](op:getReportsAwardsRegistry), then [a query](op:queryReportsAwards).',
    'operations' => [
        'getReportsPopulationRegistry',
        'queryReportsPopulation',
        'createReportsPopulationExport',
        'getReportsAwardsRegistry',
        'queryReportsAwards',
    ],
];
