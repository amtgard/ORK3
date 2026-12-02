<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Units',
    'description' => 'Companies, households and other units. [List and search units](op:listUnits) or see [the recent activity of several](op:listUnitsActivity), then [get a unit](op:getUnit) and [its members](op:listUnitMembers). '
        . '[The largest units](op:listReportsUnitSummary) ranks them by size.',
    'operations' => [
        'listUnits',
        'listUnitsActivity',
        'getUnit',
        'listUnitMembers',
        'listReportsUnitSummary',
    ],
];
