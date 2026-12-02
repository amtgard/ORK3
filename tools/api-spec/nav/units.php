<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Units',
    'description' => 'Companies, households and other units. [List and search units](op:listUnits) or see [the recent activity of several](op:listUnitsActivity), then [get a unit](op:getUnit) and [its members](op:listUnitMembers). '
        . '[The largest units](op:listReportsUnitSummary) ranks them by size. Any signed-in player can [create a unit](op:createUnit); its managers keep the [details](op:updateUnit) current, '
        . '[convert it between household and company](op:setUnitType) and [retire it](op:retireUnit), and an officer can [restore it](op:restoreUnit).',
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
        'listReportsUnitSummary',
    ],
];
