<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Recap and trends',
    'description' => 'The game at a glance. [Live attendance counts](op:getLiveStats) and [the latest sign-ins](op:listLiveRecent) show today. '
        . 'The stored weekly recap has [its weeks](op:listRecapWeeks), [one week](op:getRecap), [the kingdoms it covers](op:listRecapKingdoms), [one kingdom\'s week](op:getRecapKingdom) and [trend series](op:getRecapTrend). '
        . 'The State of Amtgard report starts from [its kingdoms and date span](op:getReportsStateOfAmtgardBootstrap) and loads [one section](op:getReportsStateOfAmtgard) at a time.',
    'operations' => [
        'getLiveStats',
        'listLiveRecent',
        'listRecapWeeks',
        'getRecap',
        'listRecapKingdoms',
        'getRecapKingdom',
        'getRecapTrend',
        'getReportsStateOfAmtgardBootstrap',
        'getReportsStateOfAmtgard',
    ],
];
