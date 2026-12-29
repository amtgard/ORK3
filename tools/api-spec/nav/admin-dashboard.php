<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Admin dashboard',
    'description' => 'For ORK admins. [The dashboard figures](op:getAdminDashboardStats) and [the adoption of recent releases](op:getAdminReleaseUtilization) give the overview. '
        . '[Park activity](op:listAdminReportParkActivity), [inactive parks](op:listAdminReportInactiveParks), [inactive kingdoms](op:listAdminReportInactiveKingdoms) and [new-player figures by kingdom](op:listAdminReportNewPlayerAttendanceByKingdom) show where help is needed.',
    'operations' => [
        'getAdminDashboardStats',
        'getAdminReleaseUtilization',
        'listAdminReportParkActivity',
        'listAdminReportInactiveParks',
        'listAdminReportInactiveKingdoms',
        'listAdminReportNewPlayerAttendanceByKingdom',
    ],
];
