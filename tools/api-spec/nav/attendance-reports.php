<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Attendance reports',
    'description' => 'Attendance over time, for kingdom and park officers. Start with [attendance by day or week](op:listReportsAttendanceSummary), or distinct players [per month](op:listReportsMonthlyChart) or [over a window](op:getReportsDistinctPlayerStats). '
        . '[Park attendance by period](op:getReportsParkAttendance) and a kingdom\'s [weekly](op:listReportsKingdomParkAverages), [monthly](op:listReportsKingdomParkMonthlyAverages) and [extended](op:getReportsKingdomExtendedParkAverages) park averages compare parks; [top parks](op:listReportsTopParks) and [active kingdoms](op:listReportsActiveKingdoms) rank them. '
        . '[Active players](op:listReportsActivePlayers), [new players and how many return](op:getReportsNewPlayerAttendance), [players whose active flag disagrees with their attendance](op:listReportsPlayerStatusReconciliation), [event attendance](op:listReportsEventAttendance) and [class (guild) attendance](op:listReportsGuilds) complete the set.',
    'operations' => [
        'listReportsAttendanceSummary',
        'listReportsMonthlyChart',
        'getReportsDistinctPlayerStats',
        'getReportsParkAttendance',
        'listReportsKingdomParkAverages',
        'listReportsKingdomParkMonthlyAverages',
        'getReportsKingdomExtendedParkAverages',
        'listReportsTopParks',
        'listReportsActiveKingdoms',
        'listReportsActivePlayers',
        'getReportsNewPlayerAttendance',
        'listReportsPlayerStatusReconciliation',
        'listReportsEventAttendance',
        'listReportsGuilds',
    ],
];
