<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * The `If-Match` flow of a versioned court line write (P3-16), shared by `CourtLinesWriteResource` (W-16: PATCH, DELETE, status) and
 * `CourtRunResource` (W-17: stage, unstage, skip). Moved verbatim out of `CourtLinesWriteResource` when W-17 needed it, so there is one
 * copy (J-7).
 */
final class CourtLineVersion
{
    /**
     * Compares the request's `If-Match` with the line's current version (428 when missing, 412 when stale: P3-16) and returns the
     * version to hand the domain. `If-Match: *` matches any line and is passed as the version just read.
     */
    public static function expected(Request $request, \ApiDataCourts $data, int $courtId, int $lineId): int
    {
        $line = $data->line_row($courtId, $lineId);
        if ($line === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Court line not found');
        }
        WriteSupport::ifMatch($request, CourtMapping::lineEtag($line['row_version']));

        return WriteSupport::parseRv((string) $request->header('if-match')) ?? $line['row_version'];
    }

    /** A versioned write that lost a race: the domain refused and the line's version had moved. */
    public static function throwIfStale(array $r): void
    {
        if (!empty($r['Stale'])) {
            throw new Problem(412, ErrorCodes::STALE_RESOURCE, 'Stale resource', 'The line changed since you read it; fetch it again and retry.');
        }
    }
}
