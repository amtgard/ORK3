<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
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
            . 'Only the event\'s managers and staff with the attendance flag (and admins) may call it. An occurrence that is not this event\'s is 404, even for a caller who would be refused, and so is a draft event the caller may not see.',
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
            'ork-replaces' => ['Event/GetRsvpList', 'Event/GetRsvpStatus'],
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
        description: 'Returns, by persona, one row per player who is going to or has signed in at the occurrence and recorded '
            . 'dietary preferences without asking to stay anonymous (at most 1000; `meta.count` is the full number): diets, '
            . 'foods avoided and allergies with their severity. Anonymous attendees are never listed: `meta.anonymous` counts '
            . 'them (`count`, `no_restrictions`, and per-name counts in `diets`, `restrictions` and `allergens` (each '
            . '`{mild, severe}`)), and `meta.no_preferences` counts attendees who recorded nothing. Counts in small groups '
            . 'can point to a person; this data is for meal planning only. Only the event\'s '
            . 'managers, staff with the feast flag and admins may call it. An occurrence that is not this event\'s is 404, even for a caller who would be refused, and so is a draft event the caller may not see.',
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
            'ork-list-meta' => [
                'anonymous' => [
                    'type' => 'object',
                    'description' => 'Counts for attendees who recorded preferences but asked to stay anonymous; they are never listed by name.',
                    'example' => ['count' => 2, 'no_restrictions' => 0, 'diets' => ['Vegetarian' => 1], 'restrictions' => ['Gluten' => 0], 'allergens' => ['Peanuts' => ['mild' => 0, 'severe' => 1]]],
                    'properties' => [
                        'count' => ['type' => 'integer', 'description' => 'Number of anonymous attendees with recorded preferences.', 'example' => 2],
                        'no_restrictions' => ['type' => 'integer', 'description' => 'How many of them marked that they have no restrictions.', 'example' => 0],
                        'diets' => ['type' => 'object', 'description' => 'Per diet name, how many anonymous attendees follow it.', 'example' => ['Vegetarian' => 1], 'additionalProperties' => ['type' => 'integer']],
                        'restrictions' => ['type' => 'object', 'description' => 'Per food avoided, how many anonymous attendees avoid it.', 'example' => ['Gluten' => 0], 'additionalProperties' => ['type' => 'integer']],
                        'allergens' => [
                            'type' => 'object',
                            'description' => 'Per allergen name, the anonymous attendees with a mild and a severe allergy.',
                            'example' => ['Peanuts' => ['mild' => 0, 'severe' => 1]],
                            'additionalProperties' => [
                                'type' => 'object',
                                'properties' => [
                                    'mild' => ['type' => 'integer', 'description' => 'Attendees with a mild allergy.', 'example' => 0],
                                    'severe' => ['type' => 'integer', 'description' => 'Attendees with a severe allergy.', 'example' => 1],
                                ],
                            ],
                        ],
                    ],
                ],
                'no_preferences' => ['type' => 'integer', 'description' => 'Attendees who recorded no dietary preferences at all.', 'example' => 3],
            ],
        ]
    )]
    public function listDietary(Request $request, Context $ctx): Result
    {
        $eventId = $request->params['event_id'];
        $occurrenceId = $request->params['occurrence_id'];
        // I2 (R-05 fix round 1): the website shows the dietary summary to its CanManageFeast set only: event authority or
        // staff `manage` (CanManageEventDetail 'manage') or the staff `feast` flag on this occurrence. The policy's
        // event.cap(feast) also admits schedule-only staff (EventPlanning maps schedule to feast), so they are refused
        // here; they can see the occurrence anyway, so a 403 reveals nothing.
        $actor = $ctx->actorId();
        if (!\Ork3::$Lib->eventplanning->CanManageEventDetail($actor, $eventId, $occurrenceId, 'manage')
            && !$ctx->domain(\ApiDataEvents::class)->staff_caps($eventId, $occurrenceId, $actor)['CanFeast']) {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden');
        }
        // GetDietarySummaryForOccurrence: FLAT on refusal (BadToken, NoAuthorization), NESTED on success; re-checks feast.
        $r = EventPageData::mixed($ctx->domain(\EventPlanning::class)->GetDietarySummaryForOccurrence([
            'Token' => $ctx->token(),
            'EventCalendarDetailId' => $occurrenceId,
        ]))->orThrow();

        // I1: only named rows (preferences recorded, not anonymous) are listed; everyone else is a count in meta.
        $named = [];
        $anon = [
            'count' => 0,
            'no_restrictions' => 0,
            'diets' => array_fill_keys(array_values(self::DIETS), 0),
            'restrictions' => array_fill_keys(array_values(self::RESTRICTIONS), 0),
            'allergens' => array_fill_keys(array_values(self::ALLERGENS), ['mild' => 0, 'severe' => 0]),
        ];
        $noPreferences = 0;
        foreach ((array) ($r->payload()['Items'] ?? []) as $x) {
            if (empty($x['HasPrefs'])) {
                $noPreferences++;
                continue;
            }
            $diets = self::on($x, self::DIETS);
            $restrictions = self::on($x, self::RESTRICTIONS);
            $allergens = [];
            foreach (self::ALLERGENS as $key => $name) {
                $level = (int) ($x[$key] ?? 0); // 0 none, 1 mild, 2 (or more) severe
                if ($level >= 1) {
                    $allergens[] = ['name' => $name, 'severity' => $level >= 2 ? 'severe' : 'mild'];
                }
            }
            if ((int) ($x['IsAnonymous'] ?? 1) !== 0) {
                $anon['count']++;
                $anon['no_restrictions'] += !empty($x['NoRestrictions']) ? 1 : 0;
                foreach ($diets as $d) {
                    $anon['diets'][$d]++;
                }
                foreach ($restrictions as $d) {
                    $anon['restrictions'][$d]++;
                }
                foreach ($allergens as $al) {
                    $anon['allergens'][$al['name']][$al['severity']]++;
                }
                continue;
            }
            $named[] = [
                'player_id' => (int) $x['MundaneId'],
                'persona' => (string) ($x['Persona'] ?? ''),
                'checked_in' => !empty($x['CheckedIn']),
                'no_restrictions' => !empty($x['NoRestrictions']),
                'diets' => $diets,
                'restrictions' => $restrictions,
                'allergens' => $allergens,
            ];
        }
        return Result::collection(
            array_slice($named, 0, self::MAX_ROWS),
            'EventDietarySummary',
            null,
            static fn (array $row): Subject => Subject::player($row['player_id']),
            ['count' => count($named), 'anonymous' => $anon, 'no_preferences' => $noPreferences]
        );
    }

    /** @param array<string,string> $map domain flag => name; the names whose flag is 1 or more, in map order */
    private static function on(array $x, array $map): array
    {
        $out = [];
        foreach ($map as $key => $name) {
            if ((int) ($x[$key] ?? 0) >= 1) {
                $out[] = $name;
            }
        }
        return $out;
    }
}
