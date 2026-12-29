<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Player profiles',
    'description' => 'A player\'s profile and history. [Search players by persona](op:listPlayers) and [get a profile](op:getPlayer); a park officer [creates a player](op:createPlayer) for a newcomer, and the player or an officer [changes the profile](op:updatePlayer), [uploads the profile photo](op:setPlayerImage) or [removes it](op:deletePlayerImage). '
        . 'The history lives in [classes and credits](op:listPlayerClasses), [attendance](op:listPlayerAttendance), [voting eligibility](op:getPlayerVotingEligibility), [offices held](op:listPlayerOfficerRoles) and [grants held](op:listPlayerAuthorizations). '
        . 'Players add their own [milestones](op:listPlayerMilestones) to the timeline. Real names and emails follow the website\'s rules.',
    'operations' => [
        'listPlayers',
        'createPlayer',
        'getPlayer',
        'updatePlayer',
        'setPlayerImage',
        'deletePlayerImage',
        'listPlayerClasses',
        'setPlayerClassesReconciledCredits',
        'listPlayerAttendance',
        'getPlayerVotingEligibility',
        'listPlayerOfficerRoles',
        'listPlayerAuthorizations',
        'listPlayerMilestones',
        'createPlayerMilestone',
        'deletePlayerMilestone',
        'updatePlayerMilestone',
    ],
];
