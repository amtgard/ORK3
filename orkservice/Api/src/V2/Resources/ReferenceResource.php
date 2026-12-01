<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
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

    /** Legacy text column to string, or null when blank. */
    private static function text(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }
}
