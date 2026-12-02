<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: upload, change settings, remove, copy; one entity's methods together.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Banners',
    'description' => 'Profile banners of players, kingdoms, parks, units and events. Officers with edit authority upload the image as a file ([player](op:setPlayerBanner), [kingdom](op:setKingdomBanner), [park](op:setParkBanner), [unit](op:setUnitBanner), [event](op:setEventBanner)); '
        . 'the same path changes the display settings alone ([player](op:updatePlayerBanner), [kingdom](op:updateKingdomBanner), [park](op:updateParkBanner), [unit](op:updateUnitBanner), [event](op:updateEventBanner)). The API never fetches an image from an address.',
    'operations' => [
        'setPlayerBanner',
        'updatePlayerBanner',
        'setKingdomBanner',
        'updateKingdomBanner',
        'setParkBanner',
        'updateParkBanner',
        'setUnitBanner',
        'updateUnitBanner',
        'setEventBanner',
        'updateEventBanner',
    ],
];
