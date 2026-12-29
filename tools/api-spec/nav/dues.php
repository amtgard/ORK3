<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Dues',
    'description' => 'Dues paid to a park or kingdom. Check [where a player stands](op:getPlayerDuesStanding) and [their dues records](op:listPlayerDues), [record a payment](op:createPlayerDues), and [revoke a record](op:setPlayerDuesRevocation) entered in error. '
        . '[The dues-paid roster](op:listReportsRostersDuesPaid) lists everyone paid up in a park or kingdom.',
    'operations' => [
        'getPlayerDuesStanding',
        'listPlayerDues',
        'createPlayerDues',
        'setPlayerDuesRevocation',
        'listReportsRostersDuesPaid',
    ],
];
