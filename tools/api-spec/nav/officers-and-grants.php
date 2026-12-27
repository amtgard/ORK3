<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Officers and grants',
    'description' => 'Who may act for a kingdom, park, event or unit. A park or kingdom [lists its officers](op:listOfficers), [seats an officer](op:setOfficer) and [vacates an office](op:vacateOfficer). '
        . 'Seating a monarch, regent or prime minister moves that office\'s `create` grant with it. Other grants are managed directly, over a kingdom, park, event or unit: '
        . '[list who holds grants](op:listAuthorizations), [grant `edit` or `create`](op:createAuthorization) to a player, and [revoke a grant](op:deleteAuthorization). Each needs `create` over the scope, '
        . 'a grant that backs an office is revoked by vacating the office, and a unit grant also puts the player on the unit\'s roster. '
        . '[The officer directory](op:listReportsOfficerDirectory) lists officers across kingdoms and parks, and [the grants roster](op:listReportsRostersAuthorizations) shows every authorization grant over a park, kingdom, event or unit. '
        . 'ORK admins also [list the global admins](op:listAdminGlobalAdmins); granting and revoking global admin is done in the Admin UI only.',
    'operations' => [
        'listOfficers',
        'setOfficer',
        'vacateOfficer',
        'listAuthorizations',
        'createAuthorization',
        'deleteAuthorization',
        'listReportsOfficerDirectory',
        'listReportsRostersAuthorizations',
        'listAdminGlobalAdmins',
    ],
];
