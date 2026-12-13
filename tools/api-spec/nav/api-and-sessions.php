<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'API and sessions',
    'description' => 'Start here. [Check that the API is up](op:ping), read [the API root](op:getApiRoot) for the version and links, and fetch [the OpenAPI document](op:getOpenApiDocument) to generate a client. '
        . 'Every call sends an application key in `X-Ork-Key` (keys, acting keys and scopes are explained in the introduction; an ORK administrator issues them on the website, never through the API); to act for a player, [sign in](op:createSession) and send the token as `Authorization: Bearer <token>`. '
        . 'Long-lived clients [rotate the token](op:rotateCurrentSession) and [sign out](op:deleteCurrentSession) when done; a player can [list their live sessions](op:listMySessions) and [sign out of every one](op:deleteMySessions).',
    'operations' => [
        'ping',
        'getApiRoot',
        'getOpenApiDocument',
        'createSession',
        'rotateCurrentSession',
        'deleteCurrentSession',
        'listMySessions',
        'deleteMySessions',
    ],
];
