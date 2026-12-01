<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\V2\Support\OfficerRoles;

/**
 * Kingdoms family, part 2 (catalog section 4): park titles, officers, the award catalogue and the award picker
 * groups. Part 1 is KingdomsResource. Every route is public; the officer list widens with an actor (real names).
 */
final class KingdomsCatalogueResource
{
    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/park-titles',
        operationId: 'listKingdomParkTitles',
        summary: 'List a kingdom\'s park titles',
        description: 'Returns the park titles the kingdom awards its parks (Shire, Barony and so on) with the attendance each needs, '
            . 'highest class first. The list is empty when the kingdom defines none. Anyone may call it, with or without a key.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The park titles.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomParkTitleListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetKingdomParkTitles'],
        ]
    )]
    public function listParkTitles(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $this->requireKingdom($ctx, $kingdomId);
        $payload = DomainResult::nested($ctx->domain(\Kingdom::class)->GetKingdomParkTitles(['KingdomId' => $kingdomId]))->orThrow()->payload();
        $titles = (array) ($payload['ParkTitles'] ?? []);
        // The domain's "class desc" ordering is not applied by its reader; highest class first is part of the contract.
        usort($titles, static fn (array $a, array $b): int => [(int) $b['Class'], (string) $a['Title']] <=> [(int) $a['Class'], (string) $b['Title']]);
        $items = array_map(static fn (array $t): array => [
            'park_title_id' => (int) $t['ParkTitleId'],
            'title' => (string) $t['Title'],
            'class' => (int) $t['Class'],
            'minimum_attendance' => (int) $t['MinimumAttendance'],
            'minimum_cutoff' => (int) $t['MinimumCutoff'],
            'period' => (string) $t['Period'],
            'period_length' => (int) $t['Length'],
        ], $titles);

        return Result::collection($items, 'KingdomParkTitle', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/officers',
        operationId: 'listKingdomOfficers',
        summary: 'List a kingdom\'s officers',
        description: 'Returns who holds each kingdom office (monarch, regent, prime minister, champion, GMR), in that order; a vacant office '
            . 'is not listed. Anyone may see the office and the officer\'s persona. Real given name and surname are shown only to '
            . 'officers with edit authority over the kingdom and to admins. There is no email and never a username.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The officers.', content: new OA\JsonContent(ref: '#/components/schemas/OfficerListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-actor-adds' => 'the real given name and surname of each officer, when the caller has edit authority over the kingdom',
            'ork-replaces' => ['Kingdom/GetOfficers'],
        ]
    )]
    public function listOfficers(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $this->requireKingdom($ctx, $kingdomId);

        // GetOfficers answers status 4 with an empty Officers list when the kingdom has none (P2-32): an empty list,
        // since the kingdom exists. The token lets the domain include the names for an officer; the Presenter then
        // applies the officer tier again, so nothing depends on the domain alone.
        $r = $ctx->domain(\Kingdom::class)->GetOfficers(['KingdomId' => $kingdomId, 'Token' => $ctx->token()]);
        $rows = (array) ($r['Officers'] ?? []);
        if ($rows === [] && (int) ($r['Status']['Status'] ?? 1) === 4) {
            return Result::collection([], 'Officer', null, null, ['count' => 0]);
        }
        $rows = (array) (DomainResult::nested($r)->orThrow()->payload()['Officers'] ?? []);

        $items = [];
        foreach ($rows as $o) {
            $playerId = (int) ($o['MundaneId'] ?? 0);
            $role = OfficerRoles::map($o['OfficerRole'] ?? null);
            if ($role === null || $playerId <= 0) {
                continue; // an office outside the five shared roles, or a row whose holder is gone
            }
            $items[] = [
                'role' => $role,
                'player_id' => $playerId,
                'persona' => (string) ($o['Persona'] ?? ''),
                'given_name' => self::text($o['GivenName'] ?? null),
                'surname' => self::text($o['Surname'] ?? null),
            ];
        }

        // The officer tier of the real names is edit authority over the kingdom, so the Subject is the kingdom.
        return Result::collection($items, 'Officer', null, static fn (): Subject => Subject::kingdom($kingdomId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/awards',
        operationId: 'listKingdomAwards',
        summary: 'List a kingdom\'s award catalogue',
        description: 'Returns every award the kingdom offers under its own names in the order the website lists them: plain awards, then titles '
            . '(highest class first), then ladders, each by name (at most 1000; a kingdom has about 150). `is_ladder` and `is_title` narrow the list. Anyone may call it, with or without a key.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/KingdomId'),
            new OA\Parameter(name: 'is_ladder', in: 'query', required: false, description: 'True keeps only ladder awards, false only the others.', schema: new OA\Schema(type: 'boolean', example: true)),
            new OA\Parameter(name: 'is_title', in: 'query', required: false, description: 'True keeps only title awards, false only the others.', schema: new OA\Schema(type: 'boolean', example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The awards.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomAwardListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Kingdom/GetAwardList'],
        ]
    )]
    public function listAwards(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $this->requireKingdom($ctx, $kingdomId);
        $query = $request->input['query'];
        $items = $ctx->domain(\ApiDataKingdoms::class)->kingdom_award_list(
            $kingdomId,
            isset($query['is_ladder']) ? (bool) $query['is_ladder'] : null,
            isset($query['is_title']) ? (bool) $query['is_title'] : null
        );

        return Result::collection($items, 'KingdomAward', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/award-options',
        operationId: 'listKingdomAwardOptions',
        summary: 'List a kingdom\'s awards grouped for a picker',
        description: 'Returns the kingdom\'s awards grouped the way the award pickers show them (ladder awards, knighthoods, masterhoods, '
            . 'paragons, noble titles, associate titles, other), each group ordered by name, with the custom awards as a last group marked '
            . '`standalone`. Data only, no markup. The list is empty when the kingdom has no awards. Anyone may call it, with or without a key.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The award groups.', content: new OA\JsonContent(ref: '#/components/schemas/KingdomAwardOptionGroupListEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
            'ork-replaces' => ['Award/GetAwardOptionGroups'],
        ]
    )]
    public function listAwardOptions(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        $this->requireKingdom($ctx, $kingdomId);

        // GetAwardOptionGroups reads the kingdom's awards through Kingdom::GetAwardList, which answers status 4 when it
        // has none (P2-32): empty groups after the existence check, not an error. A read only; no side effect.
        $r = $ctx->domain(\Award::class)->GetAwardOptionGroups(['KingdomId' => $kingdomId]);
        if ((int) ($r['Status']['Status'] ?? 1) === 4 && ($r['Groups'] ?? []) === [] && ($r['StandaloneOptions'] ?? []) === []) {
            return Result::collection([], 'KingdomAwardOptionGroup', null, null, ['count' => 0]);
        }
        $payload = DomainResult::nested($r)->orThrow()->payload();
        $pseudo = array_map('intval', (array) ($payload['PseudoLadderIds'] ?? []));

        $groups = [];
        foreach ((array) ($payload['Groups'] ?? []) as $g) {
            $groups[] = ['label' => (string) $g['Label'], 'standalone' => false, 'items' => self::mapAwards((array) $g['Items'], $pseudo)];
        }
        $custom = (array) ($payload['StandaloneOptions'] ?? []);
        if ($custom !== []) {
            $groups[] = ['label' => 'Custom', 'standalone' => true, 'items' => self::mapAwards($custom, $pseudo)];
        }

        return Result::collection($groups, 'KingdomAwardOptionGroup', null, null, ['count' => count($groups)]);
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** A public route with a path id answers its own 404 (a public policy has no fact reference to do it). */
    private function requireKingdom(Context $ctx, int $kingdomId): void
    {
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
    }

    /**
     * Domain award rows (PascalCase, as Kingdom::GetAwardList returns them) to KingdomAward.
     *
     * @param list<int> $pseudoLadderIds kingdom original ladders, which the catalogue does not mark
     */
    private static function mapAwards(array $awards, array $pseudoLadderIds): array
    {
        $out = [];
        foreach ($awards as $a) {
            $awardId = (int) ($a['AwardId'] ?? 0);
            $role = (string) ($a['OfficerRole'] ?? 'none');
            $peerage = (string) ($a['Peerage'] ?? 'None');
            $out[] = [
                'kingdom_award_id' => (int) $a['KingdomAwardId'],
                'name' => (string) $a['KingdomAwardName'],
                'award_id' => $awardId > 0 ? $awardId : null,
                'award_name' => self::text($a['AwardName'] ?? null),
                'reign_limit' => (int) ($a['ReignLimit'] ?? 0),
                'month_limit' => (int) ($a['MonthLimit'] ?? 0),
                'is_ladder' => (int) ($a['IsLadder'] ?? 0) === 1 || in_array((int) $a['KingdomAwardId'], $pseudoLadderIds, true),
                'is_title' => (int) ($a['IsTitle'] ?? 0) === 1,
                'title_class' => (int) ($a['TitleClass'] ?? 0),
                'officer_role' => in_array($role, ['', 'none'], true) ? null : $role,
                'peerage' => in_array($peerage, ['', 'None'], true) ? null : $peerage,
            ];
        }
        return $out;
    }

    /** A legacy text column: '' means "none". */
    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }
}
