<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Self-registration',
    'description' => 'New players joining the ORK. Before a sign-up or a username change, [check whether a username is free](op:getUsernameAvailability); '
        . 'the check is rationed per address and per player, because it says whether an account exists. '
        . 'At a park day an officer [creates a self-registration link](op:createParkSelfRegistrationLink) for the park and shows it, usually as a QR code; '
        . 'it lives 15 minutes and registers one player. The newcomer\'s app, with no account and no key needed, [reads which park the link joins](op:getSelfRegistrationLink) '
        . 'and [creates the account](op:createSelfRegistration), then signs in with POST /v2/sessions.',
    'operations' => [
        'getUsernameAvailability',
        'createParkSelfRegistrationLink',
        'getSelfRegistrationLink',
        'createSelfRegistration',
    ],
];
