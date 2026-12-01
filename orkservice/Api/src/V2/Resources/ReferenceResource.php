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

/**
 * Reference data that changes rarely (catalog section 1): class lists, level thresholds, pronouns, pride flags,
 * schedule categories, voting rules, survey question types and the award catalogue. Every route is public and
 * cached; nothing here depends on the viewer, so there is no Subject and the HTTP cache headers do the caching.
 */
final class ReferenceResource
{
    #[OA\Get(
        path: '/v2/reference/attendance-classes',
        operationId: 'listAttendanceClasses',
        summary: 'List the classes a player can sign in as',
        description: 'Returns the classes offered at sign-in (Archer, Healer, Monk and so on). Retired classes are left out unless '
            . '`include_inactive` is true. Anyone may call it, with or without a key. The list changes rarely and is cached for an hour.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'include_inactive', in: 'query', required: false, description: 'Also list retired classes.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The classes, in id order.', content: new OA\JsonContent(ref: '#/components/schemas/AttendanceClassListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 3600, 'ork-person-level' => false, 'ork-replaces' => ['Attendance/GetClasses']]
    )]
    public function listAttendanceClasses(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'] ?? [];
        // GetClasses returns ['Status' => Success(), 'Classes' => [...]]: a NESTED status. `Active` is read with
        // is_numeric(), so it is always passed (null means "all").
        $active = ($query['include_inactive'] ?? false) === true ? null : 1;
        $payload = DomainResult::nested($ctx->domain(\Attendance::class)->GetClasses(['Active' => $active]))->orThrow()->payload();
        $items = array_map(static fn (array $c): array => [
            'class_id' => (int) $c['ClassId'],
            'name' => (string) $c['Name'],
            'active' => (int) $c['Active'] === 1,
        ], array_values((array) ($payload['Classes'] ?? [])));
        return Result::collection($items, 'AttendanceClass', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/reference/class-levels',
        operationId: 'listClassLevels',
        summary: 'List the class level thresholds',
        description: 'Returns the six class levels and the total credits in one class a player needs to reach each. A player\'s level in a class '
            . 'is the highest level whose threshold their credits meet. Anyone may call it, with or without a key. The list is fixed and is cached for a day.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The levels, lowest first.', content: new OA\JsonContent(ref: '#/components/schemas/ClassLevelListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 86400, 'ork-person-level' => false]
    )]
    public function listClassLevels(Request $request, Context $ctx): Result
    {
        // ClassLevel::THRESHOLDS[n] is the credits needed to go from level n+1 to n+2, so level 1 needs none.
        $items = [['level' => 1, 'credits_required' => 0]];
        foreach (\ClassLevel::THRESHOLDS as $i => $credits) {
            $items[] = ['level' => $i + 2, 'credits_required' => (int) $credits];
        }
        return Result::collection($items, 'ClassLevel', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/reference/pronouns',
        operationId: 'listPronouns',
        summary: 'List the pronoun sets',
        description: 'Returns every pronoun set a player can choose, in id order, with the forms the profile page shows. A set may leave a form blank. '
            . 'Anyone may call it, with or without a key. The list changes rarely and is cached for a day.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The pronoun sets.', content: new OA\JsonContent(ref: '#/components/schemas/PronounListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 86400, 'ork-person-level' => false]
    )]
    public function listPronouns(Request $request, Context $ctx): Result
    {
        // New query: Pronoun::GetPronounList is not called (it builds SQL from a caller-supplied id list).
        $items = array_map(static fn (array $r): array => [
            'pronoun_id' => (int) $r['pronoun_id'],
            'subject' => self::text($r['subject'] ?? null),
            'object' => self::text($r['object'] ?? null),
            'possessive' => self::text($r['possessive'] ?? null),
            'possessive_pronoun' => self::text($r['possessivepronoun'] ?? null),
            'reflexive' => self::text($r['reflexive'] ?? null),
        ], $ctx->domain(\ApiDataReference::class)->pronoun_list());
        return Result::collection($items, 'Pronoun', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/reference/pride-flags',
        operationId: 'listPrideFlags',
        summary: 'List the pride flag gradients',
        description: 'Returns the pride flags a player can choose for the Amtpride nameplate on their profile: the preset key stored on the profile, '
            . 'the flag name and its ordered colour stops. Anyone may call it, with or without a key. The list is fixed between releases and is cached for a day.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The flags, in display order.', content: new OA\JsonContent(ref: '#/components/schemas/PrideFlagListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 86400, 'ork-person-level' => false]
    )]
    public function listPrideFlags(Request $request, Context $ctx): Result
    {
        // pride_gradients.php is a plain `return [...]` file beside the domain classes (constant path, gate 3).
        $flags = require __DIR__ . '/../../../../../system/lib/ork3/pride_gradients.php';
        $items = [];
        foreach ((array) $flags as $key => $flag) {
            $items[] = ['key' => (string) $key, 'name' => (string) $flag['name'], 'colors' => array_values(array_map('strval', (array) $flag['colors']))];
        }
        return Result::collection($items, 'PrideFlag', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/reference/schedule-categories',
        operationId: 'listScheduleCategories',
        summary: 'List the event schedule categories',
        description: 'Returns the categories an event schedule item can carry (Tournament, Feast and Food, Court and so on) with the icon and the light and dark '
            . 'colours the website draws them in, the entry-grammar tag and aliases, and the title keywords used to guess a category. In display order. '
            . 'Anyone may call it, with or without a key. The list changes rarely and is cached for a day.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The categories, in display order.', content: new OA\JsonContent(ref: '#/components/schemas/ScheduleCategoryListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 86400, 'ork-person-level' => false]
    )]
    public function listScheduleCategories(Request $request, Context $ctx): Result
    {
        $items = [];
        foreach (\EventPlanning::ScheduleCategories() as $name => $c) {
            $items[] = [
                'name' => (string) $name,
                'key' => (string) $c['key'],
                'tag' => (string) $c['tag'],
                'icon' => (string) $c['icon'],
                'color' => (string) $c['color'],
                'background' => (string) $c['bg'],
                'color_dark' => (string) $c['colorDark'],
                'background_dark' => (string) $c['bgDark'],
                'bold' => (string) $c['bold'],
                'aliases' => array_values(array_map('strval', (array) $c['aliases'])),
                'keywords' => array_values(array_map('strval', (array) $c['keywords'])),
                'keyword_rank' => (int) $c['keywordRank'],
            ];
        }
        return Result::collection($items, 'ScheduleCategory', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/reference/voting-rules',
        operationId: 'listVotingRules',
        summary: 'List the stored voting rules of every kingdom',
        description: 'Returns the voting-eligibility rule set the ORK stores for each kingdom that has one, in kingdom id order. A kingdom not listed has no '
            . 'stored rules and the generic defaults apply. These are the rules the voting eligibility report applies. Anyone may call it, with or without a key. '
            . 'The rules change with a release and are cached for an hour.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'One rule set per kingdom that has one.', content: new OA\JsonContent(ref: '#/components/schemas/VotingRuleSetListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 3600, 'ork-person-level' => false]
    )]
    public function listVotingRules(Request $request, Context $ctx): Result
    {
        $all = \VotingRules::allRules();
        ksort($all);
        $items = [];
        foreach ($all as $kingdomId => $rules) {
            $items[] = self::mapVotingRules((int) $kingdomId, (array) $rules);
        }
        return Result::collection($items, 'VotingRuleSet', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/voting-rules',
        operationId: 'getKingdomVotingRules',
        summary: 'Get a kingdom\'s voting rules',
        description: 'Returns the voting-eligibility rule set stored for one kingdom or principality. A kingdom that exists but has no stored rules answers 404 '
            . '(the generic defaults apply to it); so does an unknown id. Anyone may call it, with or without a key. The rules change with a release and are cached for an hour.',
        tags: ['Kingdoms'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The kingdom\'s rule set.', content: new OA\JsonContent(ref: '#/components/schemas/VotingRuleSetEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 3600, 'ork-person-level' => false]
    )]
    public function getKingdomVotingRules(Request $request, Context $ctx): Result
    {
        $kingdomId = $request->params['kingdom_id'];
        // Public policy has no fact reference, so the handler answers its own 404 (README step 4).
        if ($ctx->domain(\ApiFacts::class)->kingdom_scope($kingdomId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        $rules = \VotingRules::rulesForKingdom($kingdomId);
        if ($rules === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'No voting rules', 'This kingdom has no stored voting rule set; the generic defaults apply.');
        }
        return Result::ok(self::mapVotingRules($kingdomId, $rules), 'VotingRuleSet');
    }

    #[OA\Get(
        path: '/v2/reference/survey-question-types',
        operationId: 'listSurveyQuestionTypes',
        summary: 'List the survey question types',
        description: 'Returns the question types the survey builder offers, in palette order: whether respondents answer them, whether a later question may '
            . 'depend on their answer, and the kinds of option each owns. Anyone may call it, with or without a key. The list changes with a release and is cached for an hour.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The question types, in palette order.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyQuestionTypeListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 3600, 'ork-person-level' => false]
    )]
    public function listSurveyQuestionTypes(Request $request, Context $ctx): Result
    {
        $items = [];
        foreach (\SurveyTypes::TYPES as $type) {
            $items[] = [
                'type' => $type,
                'answerable' => in_array($type, \SurveyTypes::ANSWERABLE, true),
                'show_if_source' => in_array($type, \SurveyTypes::SHOW_IF_SOURCES, true),
                'option_roles' => array_values(\SurveyTypes::OPTION_ROLES[$type] ?? []),
            ];
        }
        return Result::collection($items, 'SurveyQuestionType', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/awards',
        operationId: 'listAwards',
        summary: 'List the global award catalogue',
        description: 'Returns every award and title in the global catalogue that kingdoms draw their own award lists from: name, whether it is a ladder award or a '
            . 'title, its title class, peerage and the office it marks. Ladder awards come last, then titles, then by name. Filter with `is_ladder` and `is_title`. '
            . 'Deprecated awards are included and flagged. A kingdom\'s own list is under the kingdom. Anyone may call it, with or without a key. It is cached for an hour.',
        tags: ['Reference'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'is_ladder', in: 'query', required: false, description: 'Only ladder awards (true) or only non-ladder awards (false).', schema: new OA\Schema(type: 'boolean', example: true)),
            new OA\Parameter(name: 'is_title', in: 'query', required: false, description: 'Only titles (true) or only non-titles (false).', schema: new OA\Schema(type: 'boolean', example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The awards.', content: new OA\JsonContent(ref: '#/components/schemas/AwardListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 3600, 'ork-person-level' => false, 'ork-replaces' => ['Award/GetAwardList']]
    )]
    public function listAwards(Request $request, Context $ctx): Result
    {
        $query = $request->input['query'] ?? [];
        // New query: Award::GetAwardList is not called (its SQL references variables it never sets).
        $rows = $ctx->domain(\ApiDataReference::class)->award_catalog(
            isset($query['is_ladder']) ? (bool) $query['is_ladder'] : null,
            isset($query['is_title']) ? (bool) $query['is_title'] : null
        );
        $items = array_map(static fn (array $a): array => [
            'award_id' => (int) $a['award_id'],
            'name' => (string) $a['name'],
            'is_ladder' => (int) $a['is_ladder'] === 1,
            'is_title' => (int) $a['is_title'] === 1,
            'title_class' => (int) $a['title_class'],
            'peerage' => str_replace('-', '_', strtolower((string) $a['peerage'])),
            'officer_role' => str_replace('-', '_', strtolower((string) $a['officer_role'])),
            'deprecated' => (int) $a['deprecate'] === 1,
        ], $rows);
        return Result::collection($items, 'Award', null, null, ['count' => count($items)]);
    }

    /**
     * One stored rule set. A key the set does not use is 0 / false, which is how Report::GetVotingEligible reads it
     * (isset ? (int) : 0, !empty); the two string modes default as the report does.
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function mapVotingRules(int $kingdomId, array $r): array
    {
        $int = static fn (string $k): int => (int) ($r[$k] ?? 0);
        $bool = static fn (string $k): bool => !empty($r[$k]);
        return [
            'kingdom_id' => $kingdomId,
            'attendance_required' => $int('AttendanceRequired'),
            'months_window' => $int('MonthsWindow'),
            'min_membership_months' => $int('MinMembershipMonths'),
            'attendance_mode' => in_array($r['AttendanceMode'] ?? null, ['count', 'days', 'weeks'], true) ? (string) $r['AttendanceMode'] : 'weeks',
            'province_mode' => $bool('ProvinceMode'),
            'week_offset' => $int('WeekOffset'),
            'kingdom_event_bonus' => $bool('KingdomEventBonus'),
            'active_knight_threshold' => $int('ActiveKnightThreshold'),
            'active_member_threshold' => $int('ActiveMemberThreshold'),
            'all_kingdoms' => $bool('AllKingdoms'),
            'days_window' => $int('DaysWindow'),
            'min_age' => $int('MinAge'),
            'max_credits_per_event' => $int('MaxCreditsPerEvent'),
            'max_outside_kingdom_credits' => $int('MaxOutsideKingdomCredits'),
            'week_snap' => $bool('WeekSnap'),
            'membership_mode' => ($r['MembershipMode'] ?? null) === 'first_attendance' ? 'first_attendance' : 'park_member_since',
            'show_event_count' => $bool('ShowEventCount'),
            'exclude_events' => $bool('ExcludeEvents'),
            'waiver_age_months' => $int('WaiverAgeMonths'),
            'min_distinct_months' => $int('MinDistinctMonths'),
            'home_park_only' => $bool('HomeParkOnly'),
            'dues_home_park_only' => $bool('DuesHomeParkOnly'),
            'office_counts_as_dues' => $bool('OfficeCountsAsDues'),
            'require_kingdom_event' => $bool('RequireKingdomEvent'),
        ];
    }

    /** Legacy text column to string, or null when blank. */
    private static function text(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }
}
