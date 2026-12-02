<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Recommendations',
    'description' => 'Award recommendations, from any player to the crown. [List recommendations](op:listRecommendations) for a kingdom, park or player, [count the live ones](op:getRecommendationsCount), and check [existing recommendations for the same award](op:listRecommendationsPeers). '
        . '[Get one recommendation](op:getRecommendation) with [its seconds](op:listRecommendationSeconds). '
        . 'Officers review [dismissed recommendations](op:listRecommendationsDeleted) and [export the list as CSV](op:getRecommendationsExportCsv) when planning court.',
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
