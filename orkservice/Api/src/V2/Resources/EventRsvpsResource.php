<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\EventMapping as M;
use Ork\Api\V2\Support\EventPageData;

/**
 * Events family, part 4 (catalog section 7; task R-05.4, ruling P2-18): an occurrence's named RSVP list and its dietary
 * summary. Both are staff-only (event.cap, which also 404s an occurrence that is not the event's) and both domain
 * methods re-check the same capability with the caller's token. Both are lists of people, so each row's Subject is its
 * player (P2-16); an anonymous dietary row has no player and uses Subject::none().
 */
final class EventRsvpsResource
{
    /** No LIMIT in the domain readers; the largest occurrence in the production copy has 54 RSVPs (P2-33). */
    private const MAX_ROWS = 1000;

    private const DIETS = ['DietVegetarian' => 'vegetarian', 'DietVegan' => 'vegan', 'DietHalal' => 'halal', 'DietKosher' => 'kosher', 'DietKeto' => 'keto', 'DietPaleo' => 'paleo'];
    private const RESTRICTIONS = [
        'RestrictDairy' => 'dairy', 'RestrictEggs' => 'eggs', 'RestrictFish' => 'fish', 'RestrictHoney' => 'honey',
        'RestrictPoultry' => 'poultry', 'RestrictBeef' => 'beef', 'RestrictPork' => 'pork', 'RestrictShellfish' => 'shellfish',
    ];
    private const ALLERGENS = [
        'AllergenMilk' => 'milk', 'AllergenEggs' => 'eggs', 'AllergenFish' => 'fish', 'AllergenShellfish' => 'shellfish',
        'AllergenTreenuts' => 'treenuts', 'AllergenPeanuts' => 'peanuts', 'AllergenWheat' => 'wheat', 'AllergenSoy' => 'soy',
        'AllergenSesame' => 'sesame', 'AllergenGarlic' => 'garlic', 'AllergenGluten' => 'gluten', 'AllergenOnion' => 'onion',
        'AllergenMushroom' => 'mushroom', 'AllergenCorn' => 'corn', 'AllergenCoconut' => 'coconut', 'AllergenCocoa' => 'cocoa',
        'AllergenNightshades' => 'nightshades',
    ];

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/rsvps',
        operationId: 'listEventOccurrenceRsvps',
        summary: 'List who RSVPed to an occurrence',
        description: 'Returns the players who answered the occurrence\'s RSVP, going first and then by persona (at most 1000; '
            . '`meta.count` is the full number), with their waiver flag, home park and kingdom and last class, for check-in. '
            . 'Only the event\'s managers and staff with the attendance flag (and admins) may call it.',
        tags: ['Events'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The RSVPs.', content: new OA\JsonContent(ref: '#/components/schemas/EventRsvpListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'events:write',
            'ork-policy' => ['any' => [
                ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'manage'],
                ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'attendance'],
            ]],
            'ork-cost' => 1,
            'ork-replaces' => ['Event/GetRsvpList'],
        ]
    )]
    public function listRsvps(Request $request, Context $ctx): Result
    {
        // GetRsvpList: FLAT on refusal, NESTED on success (_rsvpOkResponse); re-checks manage or attendance itself.
        $r = EventPageData::mixed($ctx->domain(\Event::class)->GetRsvpList([
            'Token' => $ctx->token(),
            'EventCalendarDetailId' => $request->params['occurrence_id'],
        ]))->orThrow();
        $rows = array_map(static fn (array $x): array => [
            'player_id' => (int) $x['MundaneId'],
            'persona' => (string) ($x['Persona'] ?? ''),
            'is_legend' => !empty($x['IsLegend']),
            'status' => ($x['Status'] ?? '') === 'interested' ? 'interested' : 'going',
            'waivered' => !empty($x['Waivered']),
            'park_id' => M::id($x['ParkId'] ?? null),
            'park_abbreviation' => M::text($x['ParkAbbr'] ?? null),
            'kingdom_id' => M::id($x['KingdomId'] ?? null),
            'kingdom_abbreviation' => M::text($x['KingdomAbbr'] ?? null),
            'last_class_id' => M::id($x['LastClassId'] ?? null),
            'last_class_name' => M::text($x['LastClassName'] ?? null),
        ], (array) ($r->payload()['RsvpPlayers'] ?? []));
        return Result::collection(
            array_slice($rows, 0, self::MAX_ROWS),
            'EventRsvp',
            null,
            static fn (array $row): Subject => Subject::player($row['player_id']),
            ['count' => count($rows)]
        );
    }

    #[OA\Get(
        path: '/v2/events/{event_id}/occurrences/{occurrence_id}/dietary-summary',
        operationId: 'listEventOccurrenceDietarySummary',
        summary: 'List the dietary needs of an occurrence\'s attendees',
        description: 'Returns one row per player who is going to or has signed in at the occurrence, by persona (at most 1000; '
            . '`meta.count` is the full number), with their recorded diets, foods avoided and allergies. Rows of players who '
            . 'chose to stay anonymous, or recorded nothing, carry no player id or persona. Only feast staff, the event\'s '
            . 'managers and admins may call it.',
        tags: ['Events'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/EventId'), new OA\Parameter(ref: '#/components/parameters/OccurrenceId')],
        responses: [
            new OA\Response(response: 200, description: 'The dietary rows.', content: new OA\JsonContent(ref: '#/components/schemas/EventDietarySummaryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'events:write',
            'ork-policy' => ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => 'feast'],
            'ork-cost' => 1,
        ]
    )]
    public function listDietary(Request $request, Context $ctx): Result
    {
        // GetDietarySummaryForOccurrence: FLAT on refusal (BadToken, NoAuthorization), NESTED on success; re-checks feast.
        $r = EventPageData::mixed($ctx->domain(\EventPlanning::class)->GetDietarySummaryForOccurrence([
            'Token' => $ctx->token(),
            'EventCalendarDetailId' => $request->params['occurrence_id'],
        ]))->orThrow();
        $rows = array_map(static function (array $x): array {
            $anonymous = (int) ($x['IsAnonymous'] ?? 1) !== 0;
            $flags = static fn (array $map): array => array_values(array_filter(
                array_map(static fn (string $k, string $v): ?string => (int) ($x[$k] ?? 0) === 1 ? $v : null, array_keys($map), $map),
                static fn (?string $v): bool => $v !== null
            ));
            return [
                // Anonymous rows lose their identity (P2-18), here and never later.
                'player_id' => $anonymous ? null : (int) $x['MundaneId'],
                'persona' => $anonymous ? null : (string) ($x['Persona'] ?? ''),
                'anonymous' => $anonymous,
                'checked_in' => !empty($x['CheckedIn']),
                'has_preferences' => !empty($x['HasPrefs']),
                'no_restrictions' => !empty($x['NoRestrictions']),
                'diets' => $flags(self::DIETS),
                'restrictions' => $flags(self::RESTRICTIONS),
                'allergens' => $flags(self::ALLERGENS),
            ];
        }, (array) ($r->payload()['Items'] ?? []));
        return Result::collection(
            array_slice($rows, 0, self::MAX_ROWS),
            'EventDietarySummary',
            null,
            static fn (array $row): Subject => $row['player_id'] === null ? Subject::none() : Subject::player($row['player_id']),
            ['count' => count($rows)]
        );
    }
}
