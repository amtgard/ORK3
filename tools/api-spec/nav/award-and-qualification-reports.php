<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Award and qualification reports',
    'description' => 'Who holds what across a kingdom or park. [Knighthoods, masterhoods, ladder awards and titles](op:listReportsPlayerAwards), [the ladder grid](op:listReportsLadderGrid) and [the beltline explorer](op:getReportsBeltline) cover awards, followed by [class masters and paragons](op:listReportsClassMasters), [custom-named awards](op:listReportsCustomAwards) and [tournaments](op:listReportsTournaments). '
        . 'The qualified lists name [crown-qualified](op:listReportsCrownQualified), [reeve-qualified](op:listReportsReeveQualified) and [corpora-qualified](op:listReportsCorporaQualified) players, and [the voting list](op:listReportsVotingEligible) checks a roster against the voting rules.',
    'operations' => [
        'listReportsPlayerAwards',
        'listReportsLadderGrid',
        'getReportsBeltline',
        'listReportsClassMasters',
        'listReportsCustomAwards',
        'listReportsTournaments',
        'listReportsCrownQualified',
        'listReportsReeveQualified',
        'listReportsCorporaQualified',
        'listReportsVotingEligible',
    ],
];
