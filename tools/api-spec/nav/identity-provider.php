<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).
// H-15: 2 operations, below the usual 5 on purpose: the only integration-only surface (its own secret key scope,
// `idp:integration`, no actor), read by one integrator; it does not belong in any player-facing tag.

return [
    'name' => 'Identity provider',
    'description' => 'For the Amtgard identity provider, with its own secret key (`idp:integration`) and no actor. A player links their sign-in account to their ORK record by proving their mailbox: '
        . '[mail a claim code](op:createIdpClaim) to the address on the player\'s record, then [check the code](op:verifyIdpClaim), which links the account to the player. '
        . 'Neither step tells whether a player, an address or a code exists. '
        . 'The key belongs to an ORK admin and works only while its owner is still an admin and not restricted, and only from its allowed IP ranges, each a /16 or narrower (IPv4) or a /48 or narrower (IPv6).',
    'operations' => [
        'createIdpClaim',
        'verifyIdpClaim',
    ],
];
