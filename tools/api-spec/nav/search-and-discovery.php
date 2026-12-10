<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Search and discovery',
    'description' => 'How people find their way in. [Search players, parks, kingdoms and units](op:searchAll) by name, or [search places](op:searchLocations) for a location picker. '
        . 'A newcomer\'s app [finds park days near a point](op:listParksNearby), shows [every active park on a map](op:listMapParks) and lists [upcoming events nearby](op:listEventsNearby). '
        . 'Officers compare neighbours with [the parks closest to a park](op:listReportsClosestParks) and [the distances between a kingdom\'s parks](op:getReportsParkDistanceMatrix). '
        . 'A location picker [finds the coordinates of an address](op:getGeocode); lookups are rationed per player and cached.',
    'operations' => [
        'searchAll',
        'searchLocations',
        'listParksNearby',
        'listMapParks',
        'listEventsNearby',
        'listReportsClosestParks',
        'getReportsParkDistanceMatrix',
        'getGeocode',
    ],
];
