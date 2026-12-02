<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Heraldry',
    'description' => 'Heraldry of players, kingdoms, parks, units and events. Each read says whether heraldry exists and gives its URL: [player](op:getPlayerHeraldry), [kingdom](op:getKingdomHeraldry), [park](op:getParkHeraldry), [unit](op:getUnitHeraldry), [event](op:getEventHeraldry). '
        . 'Officers with edit authority upload an image as a file ([player](op:setPlayerHeraldry), [kingdom](op:setKingdomHeraldry), [park](op:setParkHeraldry), [unit](op:setUnitHeraldry), [event](op:setEventHeraldry)) and remove it ([player](op:deletePlayerHeraldry), [kingdom](op:deleteKingdomHeraldry), [park](op:deleteParkHeraldry), [unit](op:deleteUnitHeraldry), [event](op:deleteEventHeraldry)); the API never fetches an image from an address. '
        . 'A player\'s profile photo is uploaded the same way ([upload](op:setPlayerImage), [remove](op:deletePlayerImage)). '
        . '[The heraldry list](op:listReportsHeraldry) returns many at once.',
    'operations' => [
        'getPlayerHeraldry',
        'setPlayerHeraldry',
        'deletePlayerHeraldry',
        'setPlayerImage',
        'deletePlayerImage',
        'getKingdomHeraldry',
        'setKingdomHeraldry',
        'deleteKingdomHeraldry',
        'getParkHeraldry',
        'setParkHeraldry',
        'deleteParkHeraldry',
        'getUnitHeraldry',
        'setUnitHeraldry',
        'deleteUnitHeraldry',
        'getEventHeraldry',
        'setEventHeraldry',
        'deleteEventHeraldry',
        'listReportsHeraldry',
    ],
];
