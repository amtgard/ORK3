<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Award catalogue',
    'description' => 'What can be given. [The global award catalogue](op:listAwards) lists every award; each kingdom keeps [its own catalogue](op:listKingdomAwards) of the awards it gives. '
        . 'The Monarch and Prime Minister [add](op:createKingdomAward), [remove](op:deleteKingdomAward) and [change](op:updateKingdomAward) kingdom awards. The ORK administrators [add](op:createAward), [remove](op:deleteAward) and [change](op:updateAward) awards in the global catalogue. Award pickers use [the kingdom\'s awards, grouped](op:listKingdomAwardOptions).',
    'operations' => [
        'listAwards',
        'createAward',
        'deleteAward',
        'updateAward',
        'listKingdomAwards',
        'createKingdomAward',
        'deleteKingdomAward',
        'updateKingdomAward',
        'listKingdomAwardOptions',
    ],
];
