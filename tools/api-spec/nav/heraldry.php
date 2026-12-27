<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Heraldry',
    'description' => 'Heraldry of players, kingdoms, parks, units and events; the path names the type and id of the owner. [The read](op:getHeraldry) says whether heraldry exists and gives its URL, and '
        . '[the heraldry list](op:listReportsHeraldry) returns many at once. Officers with edit authority [upload an image as a file](op:setHeraldry) and [remove it](op:deleteHeraldry); the API never fetches an image from an address.',
    'operations' => [
        'getHeraldry',
        'setHeraldry',
        'deleteHeraldry',
        'listReportsHeraldry',
    ],
];
