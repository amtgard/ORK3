<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Court lines',
    'description' => 'The agenda of a court, line by line. [List the lines](op:listCourtLines) of a court and [add one](op:createCourtLine) for a recipient and an award, with or without a recommendation behind it. '
        . 'Every line carries its version as `etag`: send it as `If-Match` when you [change the line](op:updateCourtLine), [set its status](op:setCourtLineStatus) or [remove it](op:deleteCourtLine), and a 412 means someone else changed it first.',
    'operations' => [
        'listCourtLines',
        'createCourtLine',
        'deleteCourtLine',
        'updateCourtLine',
        'setCourtLineStatus',
    ],
];
