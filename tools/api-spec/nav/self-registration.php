<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Self-registration',
    'description' => 'New players joining the ORK. At a park day an officer [creates a self-registration link](op:createParkSelfRegistrationLink) for the park '
        . 'and shows it, usually as a QR code; it lives 15 minutes and registers one player. The newcomer\'s app, with no account and no key needed, '
        . '[reads which park the link joins](op:getSelfRegistrationLink) and [creates the account](op:createSelfRegistration), then signs in with POST /v2/sessions. '
        . 'A newcomer cannot check a username first: a taken name gets a short suffix, so show the username the sign-up returns. '
        . 'A signed-in player changing their username can [check whether a name is free](op:getUsernameAvailability) beforehand; '
        . 'the check is rationed per address and per player, because it says whether an account exists. '
        . 'Both per-address limits count every device behind one public address together (a park\'s shared Wi-Fi or a phone carrier\'s gateway): '
        . 'at a busy park day, sign newcomers up from more than one network, or spread them over the hour.',
    'operations' => [
        'getUsernameAvailability',
        'createParkSelfRegistrationLink',
        'getSelfRegistrationLink',
        'createSelfRegistration',
    ],
];
