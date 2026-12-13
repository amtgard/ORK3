<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Player awards',
    'description' => 'Awards on a player\'s record. [List a player\'s awards](op:listPlayerAwards); officers with `create` authority over the player\'s park or kingdom [grant an award](op:createPlayerAward) (with `recommendation_id` to close the recommendation behind it), and [delete](op:deletePlayerAward) or [change](op:updatePlayerAward) a record. Awards given at a court reach the record when [the court is finalized](op:finalizeCourt). '
        . '[Revoke an award](op:setPlayerAwardRevocation) or [reactivate it](op:deletePlayerAwardRevocation), or [revoke every award a player holds](op:createPlayerAwardRevocations); [revoked awards](op:listPlayerRevokedAwards) stay listed. '
        . 'Historical ladder awards with no giver on record are tidied with [the award reconciliation data](op:getPlayerAwardReconciliation), which suggests a rank for each, and [reconcile one record](op:setPlayerAwardReconciliation) (this has nothing to do with courts); [ladder progress](op:listPlayerLadderProgress) and [the beltline](op:getPlayerBeltline) summarise the record.',
    'operations' => [
        'listPlayerAwards',
        'createPlayerAward',
        'deletePlayerAward',
        'updatePlayerAward',
        'setPlayerAwardRevocation',
        'deletePlayerAwardRevocation',
        'createPlayerAwardRevocations',
        'listPlayerRevokedAwards',
        'getPlayerAwardReconciliation',
        'setPlayerAwardReconciliation',
        'listPlayerLadderProgress',
        'getPlayerBeltline',
    ],
];
