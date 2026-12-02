<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Court lines',
    'description' => 'The agenda of a court, line by line. [List the lines](op:listCourtLines) of a court and [add one](op:createCourtLine) for a recipient and an award, with or without a recommendation behind it, then [set the running order](op:reorderCourtLines). '
        . 'Every line carries its version as `etag`: send it as `If-Match` when you [change the line](op:updateCourtLine), [set its status](op:setCourtLineStatus) or [remove it](op:deleteCourtLine), and a 412 means someone else changed it first. '
        . 'Alongside the court itself, [track the scroll and regalia](op:setCourtLineTracking) as they are made and [credit the artisans](op:createCourtLineArtisan) who made them; none of those need an `If-Match`.',
    'operations' => [
        'listCourtLines',
        'createCourtLine',
        'reorderCourtLines',
        'deleteCourtLine',
        'updateCourtLine',
        'setCourtLineStatus',
        'setCourtLineTracking',
        'createCourtLineArtisan',
        'deleteCourtLineArtisan',
    ],
];
