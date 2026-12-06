<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).
// H-15: 4 operations, below the usual 5 on purpose: the newcomer's keyless sign-up is its own entry point (a QR code at a
// park day) and readers look for it by name; folding it into Player accounts would hide it among officer tools.

return [
    'name' => 'Self-registration',
    'description' => 'New players joining the ORK. The officer: at a park day, an officer with `create` authority over the park [creates a self-registration link](op:createParkSelfRegistrationLink) and shows it, usually as a QR code of your app\'s link or of the website\'s sign-up page; it lives 15 minutes and registers one player, so ask for a new link after each sign-up. '
        . 'The newcomer\'s app, with no account (these two calls need no key either): [read which park the link joins](op:getSelfRegistrationLink), [create the account](op:createSelfRegistration), then [sign in](op:createSession) with your app\'s key as usual and the username the sign-up returns (a taken name gets a short suffix, so a newcomer cannot check a name first). '
        . 'Sign-ups are limited per public address, so every device behind a park\'s shared Wi-Fi or a phone carrier\'s gateway counts together: at a busy park day, sign newcomers up from more than one network, or spread them over the hour. '
        . 'A signed-in player changing their username can [check whether a name is free](op:getUsernameAvailability) beforehand; that check is rationed per address and per player, because it says whether an account exists.',
    'operations' => [
        'getUsernameAvailability',
        'createParkSelfRegistrationLink',
        'getSelfRegistrationLink',
        'createSelfRegistration',
    ],
];
