<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Officers and grants',
    'description' => 'Who may act for a kingdom or park. A kingdom [lists its officers](op:listKingdomOfficers), [seats an officer](op:setKingdomOfficer) and [vacates an office](op:vacateKingdomOfficer); a park does the same with [its officers](op:listParkOfficers). '
        . 'Seating a monarch, regent or prime minister moves that office\'s `create` grant with it. Other grants are managed directly: '
        . '[list who holds grants over a kingdom](op:listKingdomAuthorizations), [grant `edit` or `create`](op:createKingdomAuthorization) to a player, and '
        . '[revoke a grant](op:deleteKingdomAuthorization); parks have [the same three calls](op:listParkAuthorizations). Each needs `create` over the scope, '
        . 'and a grant that backs an office is revoked by vacating the office. '
        . '[The officer directory](op:listReportsOfficerDirectory) lists officers across kingdoms and parks, and [the grants roster](op:listReportsRostersAuthorizations) shows every authorization grant over a park, kingdom, event or unit.',
    'operations' => [
        'listKingdomOfficers',
        'setKingdomOfficer',
        'vacateKingdomOfficer',
        'listKingdomAuthorizations',
        'createKingdomAuthorization',
        'deleteKingdomAuthorization',
        'listParkOfficers',
        'setParkOfficer',
        'vacateParkOfficer',
        'listParkAuthorizations',
        'createParkAuthorization',
        'deleteParkAuthorization',
        'listReportsOfficerDirectory',
        'listReportsRostersAuthorizations',
    ],
];
