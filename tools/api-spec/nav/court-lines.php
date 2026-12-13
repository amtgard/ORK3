<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'Court lines',
    'description' => 'The agenda of a court (see [Courts](op:getCourt) for the court itself), line by line. A line goes `planned`, optionally `announced` (called at court), `staged` (recorded as given) and `given` when the court is finalized, or `cancelled`. [List the lines](op:listCourtLines) of a court and [add one](op:createCourtLine) for a recipient and an award, with or without a recommendation behind it (one call per line; adding a recommendation already on the court returns its line with 200), or [copy what the last court left ungiven](op:createCourtPrepopulation), then [set the running order](op:reorderCourtLines). '
        . 'Every line carries its version as `etag`: send it as `If-Match` when you [change the line](op:updateCourtLine), [set its status](op:setCourtLineStatus) or [remove it](op:deleteCourtLine), and a 412 means someone else changed it first. '
        . 'While court runs, [stage each line](op:stageCourtLine) as it is given (who conferred it, the rank and the citation), [undo a stage](op:deleteCourtLineStage), [skip a line](op:skipCourtLine) that was not given, or [pass a recommendation down](op:passCourtLineToLocal) to the recipient\'s home park. A court planned ahead can [stage every planned line at once](op:bulkStageCourtLines) under its Monarch; staged lines reach the players\' records only when the court is finalized. '
        . 'Alongside the court itself, [track the scroll and regalia](op:setCourtLineTracking) as they are made and [credit the artisans](op:createCourtLineArtisan) who made them; none of those need an `If-Match`.',
    'operations' => [
        'listCourtLines',
        'createCourtLine',
        'createCourtPrepopulation',
        'reorderCourtLines',
        'deleteCourtLine',
        'updateCourtLine',
        'setCourtLineStatus',
        'stageCourtLine',
        'deleteCourtLineStage',
        'skipCourtLine',
        'passCourtLineToLocal',
        'bulkStageCourtLines',
        'setCourtLineTracking',
        'createCourtLineArtisan',
        'deleteCourtLineArtisan',
    ],
];
