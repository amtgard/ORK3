<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;

/**
 * Players read II, the sensitive reads (catalog section 3, task R-09): revoked awards, reconciliation, officer
 * roles, beltline, grants, dues and dietary preferences. Every route is `players:sensitive` (the reconciliation
 * read needs `awards:write`) and every policy is decided before the handler runs: `self_or_officer`, `self`, or
 * `player.officer(edit)`. Fields carry the named rule `player.self_or_officer` (or `self`), so the Presenter agrees
 * with the policy.
 *
 * Several domain methods also gate on the Token themselves; the token is always passed, and a refusal they answer
 * is mapped through DomainResult.
 */
final class PlayerPrivateResource
{
    private const DIET_FLAGS = [
        'DietVegetarian' => 'diet_vegetarian',
        'DietVegan' => 'diet_vegan',
        'DietHalal' => 'diet_halal',
        'DietKosher' => 'diet_kosher',
        'DietKeto' => 'diet_keto',
        'DietPaleo' => 'diet_paleo',
        'RestrictDairy' => 'restrict_dairy',
        'RestrictEggs' => 'restrict_eggs',
        'RestrictFish' => 'restrict_fish',
        'RestrictHoney' => 'restrict_honey',
        'RestrictPoultry' => 'restrict_poultry',
        'RestrictBeef' => 'restrict_beef',
        'RestrictPork' => 'restrict_pork',
        'RestrictShellfish' => 'restrict_shellfish',
    ];

    private const ALLERGENS = [
        'AllergenMilk' => 'allergen_milk',
        'AllergenEggs' => 'allergen_eggs',
        'AllergenFish' => 'allergen_fish',
        'AllergenShellfish' => 'allergen_shellfish',
        'AllergenTreenuts' => 'allergen_treenuts',
        'AllergenPeanuts' => 'allergen_peanuts',
        'AllergenWheat' => 'allergen_wheat',
        'AllergenSoy' => 'allergen_soy',
        'AllergenSesame' => 'allergen_sesame',
        'AllergenGarlic' => 'allergen_garlic',
        'AllergenGluten' => 'allergen_gluten',
        'AllergenOnion' => 'allergen_onion',
        'AllergenMushroom' => 'allergen_mushroom',
        'AllergenCorn' => 'allergen_corn',
        'AllergenCoconut' => 'allergen_coconut',
        'AllergenCocoa' => 'allergen_cocoa',
        'AllergenNightshades' => 'allergen_nightshades',
    ];

    private const SELF_OR_OFFICER = ['name' => 'self_or_officer', 'player' => 'path.player_id'];

    #[OA\Get(
        path: '/v2/players/{player_id}/awards/revoked',
        operationId: 'listPlayerRevokedAwards',
        summary: 'List awards stripped from a player',
        description: 'Returns the awards and titles that were revoked from the player, newest revocation first, each marked as an award or a title '
            . 'or office, including legacy records flagged revoked that the player still holds. Only officers with edit authority over the '
            . 'player\'s home park or kingdom, and ORK admins, may call it: the website shows revocations to officers only, not to the player.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The revoked awards.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerRevokedAwardListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'], 'ork-cost' => 1, 'ork-replaces' => ['Player/GetRevokedAwardsForPlayer']]
    )]
    public function listRevokedAwards(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // The domain gates on the Token itself: a refusal is a FLAT status array, success is two bare lists (no Status).
        $r = $ctx->domain(\Player::class)->GetRevokedAwardsForPlayer(['MundaneId' => $playerId, 'Token' => $ctx->token()]);
        if (isset($r['Status'])) {
            DomainResult::flat($r)->orThrow();
        }
        $items = [];
        foreach (['RevokedAwards' => 'award', 'RevokedTitles' => 'title'] as $key => $kind) {
            foreach ((array) ($r[$key] ?? []) as $a) {
                $rank = (int) ($a['Rank'] ?? 0);
                $items[] = [
                    'player_award_id' => (int) $a['AwardsId'],
                    'award_name' => (string) $a['AwardName'],
                    'kind' => $kind,
                    'rank' => $rank > 0 ? $rank : null,
                    'date' => self::text($a['Date'] ?? null),
                    'revoked_at' => self::text($a['RevokedAt'] ?? null),
                    'revocation' => self::text($a['Revocation'] ?? null),
                    'revoked_by' => self::text($a['RevokedBy'] ?? null),
                ];
            }
        }
        // Legacy rows flagged revoked but still held (mundane_id = player): the officer view lists them too.
        $have = array_column($items, 'player_award_id');
        foreach ($ctx->domain(\ApiDataPlayerRecords::class)->revoked_held_awards($playerId) as $a) {
            if (in_array((int) $a['awards_id'], $have, true)) {
                continue;
            }
            $rank = (int) ($a['rank'] ?? 0);
            $items[] = [
                'player_award_id' => (int) $a['awards_id'],
                'award_name' => (string) $a['award_name'],
                'kind' => (int) $a['is_title'] === 1 ? 'title' : 'award',
                'rank' => $rank > 0 ? $rank : null,
                'date' => self::text($a['date'] ?? null),
                'revoked_at' => self::text($a['revoked_at'] ?? null),
                'revocation' => self::text($a['revocation'] ?? null),
                'revoked_by' => self::text($a['revoked_by'] ?? null),
            ];
        }
        usort($items, static fn (array $a, array $b): int => [(string) $b['revoked_at'], $b['player_award_id']] <=> [(string) $a['revoked_at'], $a['player_award_id']]);
        return Result::collection($items, 'PlayerRevokedAward', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/awards/reconciliation',
        operationId: 'getPlayerAwardReconciliation',
        summary: 'Get the award reconciliation page data',
        description: 'Returns the historical ladder awards (those with no giver on record) that still need a rank, with the rank the reconciliation page '
            . 'suggests for each. Only officers with edit authority over the player\'s home park or kingdom, and ORK admins, may call it. It changes nothing.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The reconciliation data.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerAwardReconciliationEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'awards:write', 'ork-policy' => ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'], 'ork-cost' => 1, 'ork-replaces' => ['Player/GetReconcilePageData']]
    )]
    public function getReconciliation(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $scope = $ctx->playerScope($playerId);
        // FLAT and pure: the DTO is the result's Detail (P2-41). It has no viewer input.
        $d = DomainResult::flat($ctx->domain(\Player::class)->GetReconcilePageData([
            'MundaneId' => $playerId,
            'KingdomId' => (int) ($scope['kingdom_id'] ?? 0),
        ]))->orThrow()->detail();
        $d = is_array($d) ? $d : [];
        $suggestions = (array) ($d['RankSuggestions'] ?? []);
        $rows = [];
        foreach ((array) ($d['HistoricalAwards'] ?? []) as $a) {
            $name = self::text($a['CustomAwardName'] ?? null) ?? self::text($a['KingdomAwardName'] ?? null) ?? (string) ($a['Name'] ?? '');
            $rank = (int) ($a['Rank'] ?? 0);
            $rows[] = [
                'player_award_id' => (int) $a['AwardsId'],
                'award_id' => (int) $a['AwardId'],
                'name' => $name,
                'rank' => $rank > 0 ? $rank : null,
                'date' => self::text($a['Date'] ?? null),
                'suggested_rank' => (int) ($suggestions[$a['AwardsId']] ?? 0),
            ];
        }
        $summary = (array) ($d['Summary'] ?? []);
        return Result::ok([
            'historical_awards' => $rows,
            'award_type_count' => (int) ($summary['AwardTypeCount'] ?? 0),
            'total_count' => (int) ($summary['TotalCount'] ?? 0),
            'has_historical_ladder' => (bool) ($d['HasHistoricalLadder'] ?? false),
        ], 'PlayerAwardReconciliation', Subject::player($playerId));
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/officer-roles',
        operationId: 'listPlayerOfficerRoles',
        summary: 'List the offices a player holds',
        description: 'Returns the park and kingdom offices the player currently holds, with the name of the park or kingdom, in the order the profile page shows '
            . 'them. Only the player themself, officers with edit authority over their home park or kingdom, and ORK admins may call it.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The offices.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerOfficerRoleListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::SELF_OR_OFFICER, 'ork-cost' => 1, 'ork-replaces' => ['Player/GetOfficerRoles']]
    )]
    public function listOfficerRoles(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // The domain gates on the Token itself: a refusal is a FLAT status array, success a bare list.
        $r = $ctx->domain(\Player::class)->GetOfficerRoles(['MundaneId' => $playerId, 'Token' => $ctx->token()]);
        if (isset($r['Status'])) {
            DomainResult::flat($r)->orThrow();
            $r = [];
        }
        $items = array_map(static fn (array $o): array => [
            'role' => (string) $o['role'],
            'entity_type' => (string) $o['entity_type'],
            'entity_name' => self::text($o['entity_name'] ?? null),
        ], array_values((array) $r));
        return Result::collection($items, 'PlayerOfficerRole', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/beltline',
        operationId: 'getPlayerBeltline',
        summary: 'Get a player\'s beltline',
        description: 'Returns who the player is a squire, page or person-at-arms to (peers), whom they have taken as such (associates) and the titles and peerages they hold. '
            . 'Only the player themself, officers with edit authority over their home park or kingdom, and ORK admins may call it; the website shows everyone else nothing.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The beltline.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerBeltlineEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::SELF_OR_OFFICER, 'ork-cost' => 1, 'ork-replaces' => ['Player/GetBeltlineForPlayer']]
    )]
    public function getBeltline(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // ViewerMundaneId is the actor, never a request value (P2-10): the domain would otherwise trust a client-supplied viewer.
        $r = $ctx->domain(\Player::class)->GetBeltlineForPlayer(['MundaneId' => $playerId, 'ViewerMundaneId' => $ctx->actorId(), 'Token' => $ctx->token()]);
        if (isset($r['Status'])) {
            DomainResult::flat($r)->orThrow();
            $r = [];
        }
        $link = static fn (array $l, string $idKey): array => [
            'player_id' => (int) $l[$idKey],
            'persona' => (string) $l['Persona'],
            'title_name' => (string) $l['TitleName'],
            'peerage' => self::slug($l['Peerage'] ?? null),
            'date' => self::text($l['Date'] ?? null),
        ];
        return Result::ok([
            'peers' => array_map(static fn (array $l): array => $link($l, 'PeerId'), array_values((array) ($r['Peers'] ?? []))),
            'associates' => array_map(static fn (array $l): array => $link($l, 'RecipientId'), array_values((array) ($r['Associates'] ?? []))),
            'titles' => array_map(static fn (array $t): array => [
                'title_name' => (string) $t['TitleName'],
                'officer_role' => self::slug($t['OfficerRole'] ?? null),
                'peerage' => self::slug($t['Peerage'] ?? null),
                'is_title' => (int) ($t['IsTitle'] ?? 0) === 1,
            ], array_values((array) ($r['Titles'] ?? []))),
        ], 'PlayerBeltline', Subject::player($playerId));
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/authorizations',
        operationId: 'listPlayerAuthorizations',
        summary: 'List the grants a player holds',
        description: 'Lists the officer and staff grants the player holds, each with the name of the park, kingdom, event or unit it applies to (at most 500). '
            . 'Only the player themself, officers with edit authority over their home park or kingdom, and ORK admins may call it.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The grants.', content: new OA\JsonContent(ref: '#/components/schemas/AuthorizationGrantListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::SELF_OR_OFFICER, 'ork-cost' => 1, 'ork-replaces' => ['Authorization/GetAuthorizations']]
    )]
    public function listAuthorizations(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $items = $ctx->domain(\ApiDataPlayerRecords::class)->authorization_list($playerId);
        return Result::collection($items, 'AuthorizationGrant', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/dues',
        operationId: 'listPlayerDues',
        summary: 'List a player\'s dues records',
        description: 'Returns the player\'s dues records, newest first (at most 200): the kingdom and park paid to, the paid period and whether it is for life. Revoked records are '
            . 'left out unless `include_revoked` is true. A Legend has no dues: the website hides them for everyone, and so does this list. Only the player themself, officers '
            . 'with edit authority over their home park or kingdom, and ORK admins may call it.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/PlayerId'),
            new OA\Parameter(name: 'include_revoked', in: 'query', required: false, description: 'Also list revoked dues records.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The dues records.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerDuesEntryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::SELF_OR_OFFICER, 'ork-cost' => 1, 'ork-replaces' => ['Player/GetDues']]
    )]
    public function listDues(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        $rows = [];
        if (!self::isLegend($ctx, $playerId)) { // the profile hides dues for a Legend, for every viewer
            $rows = $ctx->domain(\ApiDataPlayerRecords::class)->dues_list($playerId, (bool) ($request->input['query']['include_revoked'] ?? false));
        }
        $items = array_map(static fn (array $d): array => [
            'dues_id' => (int) $d['dues_id'],
            'kingdom_id' => self::id($d['kingdom_id'] ?? null),
            'kingdom_name' => self::text($d['kingdom_name'] ?? null),
            'park_id' => self::id($d['park_id'] ?? null),
            'park_name' => self::text($d['park_name'] ?? null),
            'dues_from' => self::text($d['dues_from'] ?? null), // the Presenter turns a zero date into null
            'dues_until' => (int) $d['dues_for_life'] === 1 ? null : self::text($d['dues_until'] ?? null),
            'terms' => (int) $d['terms'],
            'dues_for_life' => (int) $d['dues_for_life'] === 1,
            'revoked' => (int) $d['revoked'] === 1,
            'revoked_on' => self::text($d['revoked_on'] ?? null),
            'created_on' => self::text($d['created_on'] ?? null),
        ], $rows);
        return Result::collection($items, 'PlayerDuesEntry', null, static fn (): Subject => Subject::player($playerId), ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/dues/standing',
        operationId: 'getPlayerDuesStanding',
        summary: 'Get where a player stands on dues',
        description: 'Returns the furthest paid-until date among the player\'s non-revoked dues, whether a lifetime record exists, and whether dues are paid today. '
            . 'A Legend has no dues standing. Only the player themself, officers with edit authority over their home park or kingdom, and ORK admins may call it.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The standing.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerDuesStandingEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => self::SELF_OR_OFFICER, 'ork-cost' => 1, 'ork-replaces' => ['Player/GetDuesStanding']]
    )]
    public function getDuesStanding(Request $request, Context $ctx): Result
    {
        $playerId = $request->params['player_id'];
        // RAW: ['DuesUntil' => string ('' when none), 'DuesForLife' => int]; the method takes the player id, no viewer.
        $s = ['DuesUntil' => '', 'DuesForLife' => 0];
        if (!self::isLegend($ctx, $playerId)) {
            $s = (array) DomainResult::raw($ctx->domain(\Player::class)->GetDuesStanding($playerId))->payload();
        }
        $until = self::text($s['DuesUntil'] ?? null);
        $until = $until !== null && !str_starts_with($until, '0000-00-00') ? substr($until, 0, 10) : null;
        $forLife = (int) ($s['DuesForLife'] ?? 0) === 1;
        return Result::ok([
            'dues_until' => $until,
            'dues_for_life' => $forLife,
            'paid' => $forLife || ($until !== null && $until >= date('Y-m-d')),
        ], 'PlayerDuesStanding', Subject::player($playerId));
    }

    #[OA\Get(
        path: '/v2/players/{player_id}/dietary-preferences',
        operationId: 'getPlayerDietaryPreferences',
        summary: 'Get my dietary preferences',
        description: 'Returns the dietary flags and allergy severities the signed-in player saved for event feasts, including whether they let organisers count them '
            . 'without their name. A player who never saved any gets the defaults (anonymous, no flags). Only the player themself may call it: nobody else, officers '
            . 'and admins included, can read another player\'s preferences here.',
        tags: ['Players'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/PlayerId')],
        responses: [
            new OA\Response(response: 200, description: 'The preferences.', content: new OA\JsonContent(ref: '#/components/schemas/PlayerDietaryPreferencesEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'players:sensitive', 'ork-policy' => ['name' => 'self', 'player' => 'path.player_id'], 'ork-cost' => 1, 'ork-replaces' => ['Player/GetDietaryPreferences']]
    )]
    public function getDietaryPreferences(Request $request, Context $ctx): Result
    {
        // RAW and ungated in the domain, so the policy (self) is the only gate; the id passed is the actor's, never a request value.
        $row = DomainResult::raw($ctx->domain(\Player::class)->GetDietaryPreferences($ctx->actorId()))->orThrow()->payload();
        $out = ['is_anonymous' => (int) ($row['IsAnonymous'] ?? 1) === 1, 'no_restrictions' => (int) ($row['NoRestrictions'] ?? 0) === 1];
        // An explicit allow-list: a column added to the domain row later is never emitted until it is declared here and in the schema.
        foreach (self::DIET_FLAGS as $domainKey => $apiKey) {
            $out[$apiKey] = (int) ($row[$domainKey] ?? 0) === 1;
        }
        foreach (self::ALLERGENS as $domainKey => $apiKey) {
            $out[$apiKey] = ['none', 'mild', 'severe'][max(0, min(2, (int) ($row[$domainKey] ?? 0)))];
        }
        return Result::ok($out, 'PlayerDietaryPreferences', Subject::player($ctx->actorId()));
    }

    private static function isLegend(Context $ctx, int $playerId): bool
    {
        return (bool) ($ctx->playerScope($playerId)['is_legend'] ?? false);
    }

    private static function id(mixed $v): ?int
    {
        return is_numeric($v) && (int) $v > 0 ? (int) $v : null;
    }

    private static function slug(mixed $v): string
    {
        $s = str_replace('-', '_', strtolower(trim((string) $v)));
        return in_array($s, ['none', 'knight', 'squire', 'man_at_arms', 'page', 'lords_page', 'master', 'paragon', 'apprentice', 'kingdom_level_award', 'kingdom', 'park', 'principality', 'bod', 'other_officer'], true) ? $s : 'none';
    }

    private static function text(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = (string) $v;
        return trim($s) === '' ? null : $s;
    }
}
