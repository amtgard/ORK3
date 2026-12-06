<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Recommendations',
    'description' => 'Award recommendations, from any player to the crown. [List recommendations](op:listRecommendations) for a kingdom, park or player (grouped by player, award and rank), [count the live ones](op:getRecommendationsCount), and check [existing recommendations for the same award](op:listRecommendationsPeers). '
        . '[Get one recommendation](op:getRecommendation) with [its seconds](op:listRecommendationSeconds). '
        . 'Any signed-in player can [recommend](op:createRecommendation) another for an award of that player\'s kingdom (or its parent kingdom), [second](op:createRecommendationSecond) someone else\'s recommendation, [change or withdraw that second](op:deleteRecommendationSecond), and, as its recommender, [change the reason](op:updateRecommendation). '
        . 'Officers triage: [snooze until the next reign](op:setRecommendationSnooze) (or [wake it](op:deleteRecommendationSnooze)), [make it Monarchy Only](op:setRecommendationVisibility), [pass it to the player\'s park](op:passRecommendationToLocal), [dismiss](op:deleteRecommendation) it (its recommender and the player may too) and [restore](op:restoreRecommendation) a dismissed one, one at a time or [many at once](op:createRecommendationBatch). '
        . 'They review [dismissed recommendations](op:listRecommendationsDeleted) and [export the list as CSV](op:getRecommendationsExportCsv) when planning court. '
        . 'A recommendation is closed as granted when the award is granted from it ([grant an award](op:createPlayerAward) with any `recommendation_id` of the group: the whole group closes), when a court line drawn from it is finalized ([finalize the court](op:finalizeCourt)), or, after a grant that did not name it, by [closing the recommendations the grant fulfilled](op:createRecommendationClusterResolution). '
        . 'A grant closes the live recommendations for that player, award and rank made on or before the grant\'s date that the granting officer can see; newer ones, and Monarchy Only ones above the officer\'s level, stay open. A closed recommendation leaves the live list and answers 404 to [a read](op:getRecommendation); the grant\'s `recommendations_resolved` names what it closed. '
        . 'A recommendation you may not see (Monarchy Only above your level, or in a kingdom that keeps recommendations private) answers 404 to every operation.',
    'operations' => [
        'listRecommendations',
        'createRecommendation',
        'getRecommendationsCount',
        'listRecommendationsPeers',
        'getRecommendation',
        'deleteRecommendation',
        'updateRecommendation',
        'setRecommendationSnooze',
        'deleteRecommendationSnooze',
        'setRecommendationVisibility',
        'passRecommendationToLocal',
        'listRecommendationSeconds',
        'createRecommendationSecond',
        'deleteRecommendationSecond',
        'updateRecommendationSecond',
        'listRecommendationsDeleted',
        'restoreRecommendation',
        'getRecommendationsExportCsv',
        'createRecommendationBatch',
        'createRecommendationClusterResolution',
    ],
];
