<?php

declare(strict_types=1);

/*
 * API v2 docs navigation manifest (DOC-IA): the explorer's sections (x-tagGroups) in order, each naming its tag
 * files (tools/api-spec/nav/<slug>.php) in order. Owned by the orchestrator. A task that adds operations edits only
 * the tag file they belong to; a new tag (with at least one operation) is added here too.
 *
 * Order is product order: an integrator's first hour, then people, organisations, park days, events, awards and
 * court, surveys and tests, heraldry, reports and administration. See tools/api-spec/README.md.
 */

return [
    [
        'section' => 'Getting started',
        'tags' => [
            'api-and-sessions',
            'your-account',
            'search-and-discovery',
            'reference-data',
        ],
    ],
    [
        'section' => 'People',
        'tags' => [
            'self-registration',
            'player-profiles',
            'player-accounts',
            'player-conduct',
        ],
    ],
    [
        'section' => 'Kingdoms, parks and units',
        'tags' => [
            'kingdoms',
            'parks',
            'units',
            'officers-and-grants',
        ],
    ],
    [
        'section' => 'Park days and attendance',
        'tags' => [
            'park-day-sign-ins',
            'sign-in-links',
            'dues',
        ],
    ],
    [
        'section' => 'Events and calendar',
        'tags' => [
            'events',
            'event-schedule-and-staff',
            'event-attendees',
            'calendar',
            'weather',
        ],
    ],
    [
        'section' => 'Awards and recognition',
        'tags' => [
            'award-catalogue',
            'recommendations',
            'courts',
            'court-lines',
            'court-records',
            'player-awards',
            'bonus-credits',
        ],
    ],
    [
        'section' => 'Surveys and tests',
        'tags' => [
            'survey-building',
            'survey-pages-and-questions',
            'taking-surveys',
            'survey-results-and-credit',
            'qualification-test-setup',
            'qualification-test-versions',
            'qualification-test-attempts',
        ],
    ],
    [
        'section' => 'Heraldry and banners',
        'tags' => [
            'heraldry',
            'banners',
        ],
    ],
    [
        'section' => 'Reports and insights',
        'tags' => [
            'recap-and-trends',
            'attendance-reports',
            'award-and-qualification-reports',
            'explorers',
        ],
    ],
    [
        'section' => 'Administration',
        'tags' => [
            'admin-dashboard',
            'api-usage-and-audit',
        ],
    ],
    [
        'section' => 'Integrations',
        'tags' => [
            'identity-provider',
        ],
    ],
];
