<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Units',
    'description' => 'Companies, households and other units. [List and search units](op:listUnits) or see [the recent activity of several](op:listUnitsActivity), then [get a unit](op:getUnit). '
        . '[The largest units](op:listReportsUnitSummary) ranks them by size. Any signed-in player can [create a unit](op:createUnit) and becomes its manager. '
        . 'A unit\'s managers are the players who hold a `create` grant over it ([its grants](op:listUnitAuthorizations), in Officers and grants); a member\'s role (`captain`, `lord`, `organizer`, `owner`, `member`) and title are roster labels and grant nothing, though a leader may claim a unit that has no manager. Reads without a Bearer token are cached for up to 5 minutes, so re-read with your token after a change. '
        . 'Managers keep the [details](op:updateUnit) current, [convert it between household and company](op:setUnitType) and [retire it](op:retireUnit); an officer of its members\' park or kingdom can [restore it](op:restoreUnit). '
        . 'The roster starts with [the members](op:listUnitMembers): managers [add a member](op:createUnitMember), [change a role or retire a member](op:updateUnitMember) (`active: false` keeps the membership as history) and [remove one](op:deleteUnitMember) (a hard delete that leaves no history). Members cannot add or remove themselves through the API. '
        . 'A leader can [claim a unit that has no manager](op:createUnitClaim), a manager can [hand it to another player](op:setUnitOwner), and a manager of two units can [merge one into the other](op:createUnitMerge).',
    'operations' => [
        'listUnits',
        'createUnit',
        'listUnitsActivity',
        'getUnit',
        'updateUnit',
        'setUnitType',
        'retireUnit',
        'restoreUnit',
        'listUnitMembers',
        'createUnitMember',
        'deleteUnitMember',
        'updateUnitMember',
        'createUnitClaim',
        'setUnitOwner',
        'createUnitMerge',
        'listReportsUnitSummary',
    ],
];
