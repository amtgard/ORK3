<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Player awards',
    'description' => 'Awards on a player\'s record. [List a player\'s awards](op:listPlayerAwards); officers [grant an award](op:createPlayerAward), and [delete](op:deletePlayerAward) or [change](op:updatePlayerAward) a record. '
        . '[Revoke an award](op:setPlayerAwardRevocation) or [reactivate it](op:deletePlayerAwardRevocation), or [revoke every award a player holds](op:createPlayerAwardRevocations); [revoked awards](op:listPlayerRevokedAwards) stay listed. '
        . 'Historical records are tidied with [the reconciliation data](op:getPlayerAwardReconciliation) and [reconcile](op:setPlayerAwardReconciliation); [ladder progress](op:listPlayerLadderProgress) and [the beltline](op:getPlayerBeltline) summarise the record.',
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
