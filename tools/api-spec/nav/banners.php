<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: upload, change settings, remove, copy; one entity's methods together.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Banners',
    'description' => 'Profile banners of players, kingdoms, parks, units and events. Officers with edit authority upload the image as a file ([player](op:setPlayerBanner), [kingdom](op:setKingdomBanner), [park](op:setParkBanner), [unit](op:setUnitBanner), [event](op:setEventBanner)); '
        . 'the same path changes the display settings alone ([player](op:updatePlayerBanner), [kingdom](op:updateKingdomBanner), [park](op:updateParkBanner), [unit](op:updateUnitBanner), [event](op:updateEventBanner)). '
        . 'Officers remove a banner, which puts its settings back to their defaults ([player](op:deletePlayerBanner), [kingdom](op:deleteKingdomBanner), [park](op:deleteParkBanner), [unit](op:deleteUnitBanner), [event](op:deleteEventBanner)), '
        . 'or copy another one\'s banner onto it, for example to reuse an event banner ([player](op:copyPlayerBanner), [kingdom](op:copyKingdomBanner), [park](op:copyParkBanner), [unit](op:copyUnitBanner), [event](op:copyEventBanner)). The API never fetches an image from an address.',
    'operations' => [
        'setPlayerBanner',
        'deletePlayerBanner',
        'updatePlayerBanner',
        'copyPlayerBanner',
        'setKingdomBanner',
        'deleteKingdomBanner',
        'updateKingdomBanner',
        'copyKingdomBanner',
        'setParkBanner',
        'deleteParkBanner',
        'updateParkBanner',
        'copyParkBanner',
        'setUnitBanner',
        'deleteUnitBanner',
        'updateUnitBanner',
        'copyUnitBanner',
        'setEventBanner',
        'deleteEventBanner',
        'updateEventBanner',
        'copyEventBanner',
    ],
];
