<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Self-registration',
    'description' => 'New players joining the ORK. Before a sign-up or a username change, [check whether a username is free](op:getUsernameAvailability); '
        . 'the check is rationed per address and per player, because it says whether an account exists.',
    'operations' => [
        'getUsernameAvailability',
    ],
];
