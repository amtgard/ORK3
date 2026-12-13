<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One line of a finalize answer (W-17.3). Attributes only. Every property is `authenticated`: the route's policy (court.manage) is the gate. */
#[OA\Schema(
    schema: 'CourtFinalizationLine',
    description: 'What finalize did with one line.',
    properties: [
        new OA\Property(property: 'line_id', type: 'integer', format: 'int64', description: 'The court line.', example: 9101, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'recipient_id', type: 'integer', format: 'int64', description: 'The recipient\'s player id.', example: 7002, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'kingdom_award_id', type: 'integer', format: 'int64', description: 'The kingdom award of the line.', example: 412, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'rank', type: 'integer', description: 'The rank of the line.', example: 3, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'result', type: 'string', enum: ['ok', 'noop', 'duplicate', 'skipped', 'error'], description: '`ok`: granted now. `noop`: the line was given by someone else while finalize ran, nothing done. `duplicate`: not granted because the honour is already granted (see `code`), and the line is cancelled. `skipped`: the line was unstaged or skipped by someone else while finalize ran (see `code`), nothing done. `error`: not granted (except a `needs_review` that carries a `player_award_id`); see `code`.', example: 'ok', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'player_award_id', type: ['integer', 'null'], format: 'int64', description: 'The award granted on the player\'s record, for `ok`, and for a `needs_review` whose rank changed while it was committed; null otherwise.', example: 55120, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'code', type: ['string', 'null'], enum: ['same_court', 'ledger', 'unstaged', 'cancelled', 'needs_review', 'busy', 'not_authorized', 'no_giver', 'recommendation_closed', 'recommendation_mismatch', 'not_committable', 'grant_failed', null], description: 'For `duplicate`: `same_court` (an earlier line of this run granted the honour) or `ledger` (the player already holds it on the court\'s date). For `skipped`: `unstaged` or `cancelled`. For `error`: `needs_review` (check the player\'s record and resolve the line on the website: either the line is marked given but no award is linked, and it is never granted again automatically; or, with a `player_award_id`, it was restaged at another rank in the instant it was committed and the award WAS recorded, at the rank shown), `busy` (another grant of the honour was in progress, or the line kept changing), `not_authorized` (the caller may not grant to this recipient: it needs authority over the recipient\'s home park), `no_giver`, `recommendation_closed` (granted or dismissed since it was planned), `recommendation_mismatch` (the line is for another award than its recommendation, or below the recommended rank: committing it would close the recommendation falsely), `not_committable` (the caller cannot commit this line; another manager must) or `grant_failed`. Null for `ok` and `noop`.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'detail', type: ['string', 'null'], description: 'What to do about an `error`; null otherwise.', example: null, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'duplicate_of_line_id', type: ['integer', 'null'], format: 'int64', description: 'For a `same_court` duplicate, the line that granted the honour; null otherwise.', example: null, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class CourtFinalizationLine
{
}
