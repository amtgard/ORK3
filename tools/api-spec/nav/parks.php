<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Parks',
    'description' => 'Parks and their park days. [Search parks](op:listParks), [get one](op:getPark) and its [player roster](op:listParkPlayers). '
        . 'Park officers keep the [details](op:updatePark) and [recurring park days](op:listParkDays) current; a sign-in screen asks [which kinds of park day fall on a date](op:getParkDayType). '
        . 'Kingdom officers [retire or restore a park](op:setParkActive); ORK admins [create](op:createPark), [transfer](op:createParkTransfer) and [merge](op:createParkMerge) parks.',
    'operations' => [
        'listParks',
        'createPark',
        'getPark',
        'updatePark',
        'listParkPlayers',
        'listParkDays',
        'createParkDay',
        'deleteParkDay',
        'updateParkDay',
        'getParkDayType',
        'setParkActive',
        'createParkTransfer',
        'createParkMerge',
    ],
];
