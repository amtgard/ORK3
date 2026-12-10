<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\SurveyMapping;
use Ork\Api\V2\Support\Values;

/**
 * Surveys family, read side part 1 (catalog section 16, R-17.1): the survey list, one survey as its managers see it,
 * the scopes the caller may create surveys for, the builder's event picker and the activity log.
 *
 * Every route is for survey managers or officers (policies survey.manage and survey.create, or a signed-in caller for
 * the lists that the domain itself narrows to what the caller manages), so every field is tier `authenticated`. None of
 * these routes reads a response, so none carries respondent identity (P2-26). They are pure reads.
 */
final class SurveysReadResource
{
    /** Hard caps on one response; the domain readers have no LIMIT. Production holds a few dozen surveys. */
    private const MAX_SURVEYS = 1000;
    /** An ORK admin's scope list is every active kingdom and park (well under 2000 in production). */
    private const MAX_SCOPES = 2000;
    private const DEFAULT_LIMIT = 50;

    #[OA\Get(
        path: '/v2/surveys',
        operationId: 'listSurveys',
        summary: 'List the surveys I manage or that are shared with me',
        description: 'Without a scope: every survey the caller may manage (their kingdoms\', their principalities\' and their parks\'; '
            . 'every survey for an ORK admin), newest first. With `scope_type` and `scope_id`: the survey list of that kingdom or park page, '
            . 'which also holds the Amtgard-wide and kingdom surveys that reach it (open or closed ones only), marked `access: shared`, '
            . 'with whether the caller may read their results; the caller must be able to create surveys there (kingdom or park officers '
            . 'with create authority, ORK admins). `scope_type=ork` lists the Amtgard-wide surveys (ORK admins). At most 1000 rows; '
            . '`meta.truncated` says when the list was cut.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'scope_type', in: 'query', required: false, description: 'List one scope\'s page: `ork`, `kingdom` or `park`.', schema: new OA\Schema(type: 'string', enum: ['ork', 'kingdom', 'park'], example: 'kingdom')),
            new OA\Parameter(name: 'scope_id', in: 'query', required: false, description: 'The kingdom or park; required with `kingdom` or `park`, absent with `ork`.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 14)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The surveys.', content: new OA\JsonContent(ref: '#/components/schemas/SurveySummaryListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut at 1000 rows.', 'example' => false]],
        ]
    )]
    public function listSurveys(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $type = isset($q['scope_type']) ? (string) $q['scope_type'] : null;
        $id = Values::id($q['scope_id'] ?? null);
        if ($type === null && $id !== null) {
            throw self::invalid('query.scope_type', 'Give scope_type with scope_id.');
        }
        if ($type !== null && $type !== 'ork' && $id === null) {
            throw self::invalid('query.scope_id', 'A kingdom or park scope needs scope_id.');
        }
        if ($type === 'ork' && $id !== null) {
            throw self::invalid('query.scope_id', 'The ork scope takes no scope_id.');
        }
        $actor = $ctx->actorId();
        $survey = $ctx->domain(\Survey::class);
        $items = [];
        if ($type === null || $type === 'ork') {
            if ($type === 'ork') {
                $ctx->authorize(['name' => 'survey.create', 'scope_type' => 'ork', 'scope_id' => 0]);
            }
            foreach ($survey->listManageable($actor, $type) as $r) {
                $items[] = SurveyMapping::summary($r, 'manage', true, null);
            }
        } else {
            // survey.create on the named org: 404 for an unknown kingdom or park, 403 for a caller without create authority.
            $ctx->authorize(['name' => 'survey.create', 'scope_type' => 'query.scope_type', 'scope_id' => 'query.scope_id']);
            $list = $survey->listForScope($actor, $type, $id);
            foreach (['ork', 'kingdom', 'park'] as $section) {
                foreach ($list['Rows'][$section] ?? [] as $r) {
                    $manage = ($r['Access'] ?? '') === 'manage';
                    $items[] = SurveyMapping::summary($r, $manage ? 'manage' : 'shared', !empty($r['CanResults']), $r['ResultsOpensAt'] ?? null);
                }
            }
        }
        $truncated = count($items) > self::MAX_SURVEYS;

        return Result::collection(array_slice($items, 0, self::MAX_SURVEYS), 'SurveySummary', null, null, ['count' => min(count($items), self::MAX_SURVEYS), 'truncated' => $truncated]);
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}',
        operationId: 'getSurvey',
        summary: 'Get a survey as its managers see it',
        description: 'Returns one survey with every setting (schedule, audience rules, privacy, sharing, runner options), its pages in '
            . 'order with their questions, options and type settings, and its images. Markdown fields come with their rendered HTML. '
            . 'For the survey\'s managers: officers with create authority over its kingdom or park, and ORK admins. No response data. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        responses: [
            new OA\Response(response: 200, description: 'The survey.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'survey.manage', 'survey' => 'path.survey_id'],
            'ork-cost' => 1,
        ]
    )]
    public function getSurvey(Request $request, Context $ctx): Result
    {
        $survey = $ctx->domain(\Survey::class);
        $d = $survey->get((int) $request->params['survey_id']);
        if ((int) ($d['Status'] ?? 1) !== 0) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        }
        $row = $d['Survey'];
        $name = $survey->scopeName((string) $row['scope_type'], (int) $row['scope_id']);

        return Result::ok(SurveyMapping::detail($d, $name, $survey), 'Survey');
    }

    #[OA\Get(
        path: '/v2/survey-scopes',
        operationId: 'listSurveyScopes',
        summary: 'List the scopes I may create surveys for',
        description: 'Returns every scope the caller may create a survey for: all of Amtgard (ORK admins), each kingdom or '
            . 'principality where they hold create authority, and each park under those or held directly, parks with their kingdom. '
            . 'Empty for a caller who is no such officer. Any signed-in caller may ask. At most 2000 rows; `meta.truncated` says when '
            . 'the list was cut.',
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The scopes.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyScopeListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut at 2000 rows.', 'example' => false]],
        ]
    )]
    public function listSurveyScopes(Request $request, Context $ctx): Result
    {
        $items = [];
        foreach ($ctx->domain(\Survey::class)->manageableScopes($ctx->actorId()) as $s) {
            $isPark = (string) $s['scope_type'] === 'park';
            $items[] = [
                'scope_type' => (string) $s['scope_type'],
                'scope_id' => SurveyMapping::scopeId($s),
                'name' => (string) $s['name'],
                'kingdom_id' => $isPark ? Values::id($s['kingdom_id'] ?? null) : null,
                'kingdom_name' => $isPark ? Values::text($s['kingdom'] ?? null) : null,
            ];
        }
        $truncated = count($items) > self::MAX_SCOPES;

        return Result::collection(array_slice($items, 0, self::MAX_SCOPES), 'SurveyScope', null, null, ['count' => min(count($items), self::MAX_SCOPES), 'truncated' => $truncated]);
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/event-options',
        operationId: 'listSurveyEventOptions',
        summary: 'List the events a survey\'s audience can be limited to',
        description: 'Returns the published event occurrences in the survey\'s scope (any event for an Amtgard-wide survey; the '
            . 'kingdom\'s and its principalities\' events; the park\'s events) that start between 12 months ago and 6 months ahead, '
            . 'newest first, at most 100, plus the occurrence the survey is already limited to. Draft events are never offered. '
            . 'For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        responses: [
            new OA\Response(response: 200, description: 'The event occurrences.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyEventOptionListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'survey.manage', 'survey' => 'path.survey_id'],
            'ork-cost' => 1,
        ]
    )]
    public function listSurveyEventOptions(Request $request, Context $ctx): Result
    {
        $survey = $ctx->domain(\Survey::class);
        $row = $survey->getRow((int) $request->params['survey_id']) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        $items = array_map(static fn (array $o): array => [
            'occurrence_id' => (int) $o['event_calendardetail_id'],
            'label' => (string) $o['label'],
        ], $survey->eventOptions($row));

        return Result::collection($items, 'SurveyEventOption', null, null, ['count' => count($items)]);
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/activity',
        operationId: 'listSurveyActivity',
        summary: 'List a survey\'s activity log',
        description: 'Returns the survey\'s activity log, newest first, one page at a time: who created, edited, opened or closed, '
            . 'cloned, viewed the response rows of, exported, cleared or changed the bonus credits of the survey, and when, with the '
            . 'changed fields or the filters as JSON text. Repeated edits and row views by the same person within 15 minutes are one '
            . 'entry. For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(ref: '#/components/parameters/Limit'),
            new OA\Parameter(ref: '#/components/parameters/Cursor'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One page of the log.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyActivityListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'survey.manage', 'survey' => 'path.survey_id'],
            'ork-cost' => 1,
        ]
    )]
    public function listSurveyActivity(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $query = $request->input['query'];
        $limit = (int) ($query['limit'] ?? self::DEFAULT_LIMIT);
        $filters = ['survey_id' => $surveyId];
        $after = null;
        if (isset($query['cursor'])) {
            $pos = Cursor::decode((string) $query['cursor'], 'listSurveyActivity', $filters);
            if (!is_int($pos['id'] ?? null)) {
                throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'Malformed cursor.');
            }
            $after = ['id' => $pos['id']];
        }
        try {
            $page = $ctx->domain(\ApiDataSurveys::class)->activity_page($surveyId, $limit, $after);
        } catch (\InvalidArgumentException $e) {
            throw new Problem(400, ErrorCodes::INVALID_CURSOR, 'Invalid cursor', 'The cursor no longer matches a log entry.');
        }
        $items = array_map(static fn (array $r): array => [
            'activity_id' => (int) $r['activity_id'],
            'action' => (string) $r['action'],
            'player_id' => (int) $r['mundane_id'],
            'persona' => Values::text($r['persona'] ?? null),
            'detail' => Values::text($r['detail'] ?? null),
            'created_at' => Values::dateTime($r['created_at'] ?? null),
        ], $page['items']);
        $next = $page['next'] === null ? null : Cursor::encode($page['next'], 'listSurveyActivity', $filters);

        return Result::collection($items, 'SurveyActivity', $next);
    }

    private static function invalid(string $field, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'message' => $message]]);
    }
}
