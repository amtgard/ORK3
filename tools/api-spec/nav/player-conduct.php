<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Player conduct',
    'description' => 'Officer notes and discipline. Officers [read the notes on a player](op:listPlayerNotes) and [add one](op:createPlayerNote); notes are never public. '
        . 'A kingdom officer [suspends a player, or changes or lifts a suspension](op:setPlayerSuspension); an ORK admin [bans an account or lifts the ban](op:setPlayerBan).',
    'operations' => [
        'listPlayerNotes',
        'createPlayerNote',
        'deletePlayerNotes',
        'deletePlayerNote',
        'updatePlayerNote',
        'setPlayerSuspension',
        'setPlayerBan',
    ],
];
