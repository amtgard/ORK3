<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: upload, change settings, remove, copy.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Banners',
    'description' => 'Profile banners of players, kingdoms, parks, units and events; the path names the type and id of the owner. Officers with edit authority [upload the image as a file](op:setBanner), '
        . '[change the display settings alone](op:updateBanner), [remove the banner](op:deleteBanner), which puts its settings back to their defaults, '
        . 'or [copy the banner of another owner of the same type](op:copyBanner), for example to reuse an event banner. The API never fetches an image from an address.',
    'operations' => [
        'setBanner',
        'deleteBanner',
        'updateBanner',
        'copyBanner',
    ],
];
