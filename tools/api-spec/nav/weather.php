<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Weather',
    'description' => 'Forecasts for park days and events, from the ORK weather cache. [The day\'s rundown](op:getWeatherSummary), [the parks playing on a day](op:listWeatherPlay) and [upcoming events](op:listWeatherUpcomingEvents) come with their forecasts. '
        . '[A park\'s forecast](op:getParkWeather) serves the park page; [the observed weather at a park or place on a past date](op:getWeatherArchive), [severities of several dates](op:listWeatherSeverities) and [cache freshness](op:getWeatherFreshness) complete the set.',
    'operations' => [
        'getWeatherSummary',
        'listWeatherPlay',
        'listWeatherUpcomingEvents',
        'getParkWeather',
        'getWeatherArchive',
        'listWeatherSeverities',
        'getWeatherFreshness',
    ],
];
