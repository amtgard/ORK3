<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Player accounts',
    'description' => 'Account care by park and kingdom officers. When a player changes home park, [move them](op:movePlayer); when they lose their login, [set their username or password](op:setPlayerCredentials). '
        . '[Mark a player active or inactive](op:setPlayerActive), [restrict their real name](op:setPlayerRestriction), and keep waivers current with [a player\'s waiver](op:setPlayerWaiver) or a reset for [a whole park](op:resetParkWaivers) or [a whole kingdom](op:resetKingdomWaivers). '
        . 'Duplicate records are [merged](op:mergePlayer) last.',
    'operations' => [
        'movePlayer',
        'setPlayerCredentials',
        'setPlayerActive',
        'setPlayerRestriction',
        'setPlayerWaiver',
        'resetParkWaivers',
        'resetKingdomWaivers',
        'mergePlayer',
    ],
];
