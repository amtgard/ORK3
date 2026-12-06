<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Your account',
    'description' => 'The signed-in player\'s own corner. [Get the signed-in player](op:getMe) first: it names their home park and kingdom and the key\'s scopes. '
        . '[List my grants](op:listMyAuthorizations) or [check one authority](op:createMyAuthorizationCheck) before showing officer tools. '
        . 'Players keep their [email address](op:setMyEmail) and [dietary preferences](op:getPlayerDietaryPreferences) current here, see their [dues notice](op:getMyDuesNotice) and read [their notifications](op:listMyNotifications) (`meta.unread` counts the unread ones), then [mark them all read](op:markMyNotificationsRead) or dismiss [one](op:deleteMyNotification) or [all](op:deleteMyNotifications). There is no way to mark a single notification read.',
    'operations' => [
        'getMe',
        'listMyAuthorizations',
        'createMyAuthorizationCheck',
        'setMyEmail',
        'getPlayerDietaryPreferences',
        'setPlayerDietaryPreferences',
        'getMyDuesNotice',
        'listMyNotifications',
        'deleteMyNotifications',
        'markMyNotificationsRead',
        'deleteMyNotification',
    ],
];
