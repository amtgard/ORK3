<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Kingdoms',
    'description' => 'Kingdoms and principalities. [List kingdoms](op:listKingdoms), [get one](op:getKingdom), then its [principalities](op:listKingdomPrincipalities), [parks](op:listKingdomParks) and [player roster](op:listKingdomPlayers). '
        . 'The Monarch and Prime Minister keep the kingdom current: [details](op:updateKingdom), [configuration](op:updateKingdomConfiguration), [park titles](op:replaceKingdomParkTitles), [voting rules](op:getKingdomVotingRules) and whether [award recommendations are shown](op:setKingdomRecommendationVisibility). '
        . 'ORK admins [create a kingdom](op:createKingdom), [set its parent](op:setKingdomParent) and [retire or restore it](op:setKingdomActive).',
    'operations' => [
        'listKingdoms',
        'createKingdom',
        'getKingdom',
        'updateKingdom',
        'listKingdomPrincipalities',
        'listKingdomParks',
        'listKingdomPlayers',
        'listKingdomConfiguration',
        'updateKingdomConfiguration',
        'listKingdomParkTitles',
        'replaceKingdomParkTitles',
        'getKingdomVotingRules',
        'setKingdomRecommendationVisibility',
        'setKingdomParent',
        'setKingdomActive',
    ],
];
