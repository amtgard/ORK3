<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Heraldry',
    'description' => 'Heraldry of players, kingdoms, parks, units and events. Each read says whether heraldry exists and gives its URL: [player](op:getPlayerHeraldry), [kingdom](op:getKingdomHeraldry), [park](op:getParkHeraldry), [unit](op:getUnitHeraldry), [event](op:getEventHeraldry). '
        . '[The heraldry list](op:listReportsHeraldry) returns many at once.',
    'operations' => [
        'getPlayerHeraldry',
        'getKingdomHeraldry',
        'getParkHeraldry',
        'getUnitHeraldry',
        'getEventHeraldry',
        'listReportsHeraldry',
    ],
];
