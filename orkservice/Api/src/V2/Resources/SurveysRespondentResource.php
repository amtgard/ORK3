<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\SurveyMapping;
use Ork\Api\V2\Support\Values;

/**
 * Surveys family, read side part 2 (catalog section 16, R-17.2): the public link preview, the respondent definition,
 * eligibility, the caller's available surveys, and the bonus-credit panel.
 *
 * P2-25: `GET /surveys/{survey_id}/definition` never calls SurveyResponse::definitionForRespondent, which writes the
 * start marker (a survey_start row); recording a start is `POST /surveys/{survey_id}/starts` (W-19). The
 * definition is composed from Survey::getRow, SurveyResponse::eligibility and the ApiDataSurveys page, question,
 * option, image and draft readers. SurveyResponse::eligibility and ::availableFor may run SurveyResponse::sweepEditKeys,
 * which wipes the edit links of responses to surveys that are no longer open: lazy, idempotent expiry housekeeping
 * accepted on read paths (P2-25). Nothing here selects `edit_key` or `edit_answers_json`.
 *
 * A draft survey is 404 for anyone who does not manage it, on every route here (the website shows a draft's title to
 * any signed-in visitor of its take link; P2-25 hides it on the public preview, and these routes follow).
 */
final class SurveysRespondentResource
{
    private const MAX_AVAILABLE = 200; // open surveys reaching one player: a handful in production
    private const THANKS_DEFAULT = '<p>Thank you — your response has been recorded.</p>';

    #[OA\Get(
        path: '/v2/surveys/by-slug/{slug}/preview',
        operationId: 'getSurveysBySlugPreview',
        summary: 'Get the public preview of a survey share link',
        description: 'Returns what a survey share link shows anyone, signed in or not (the website\'s link card): the title, who the '
            . 'survey is for, whether answering earns a bonus credit and its scheduled close, both only while it is open. Nothing about the '
            . 'questions. A draft survey, or a slug that names no survey, is 404.',
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/Slug')],
        responses: [
            new OA\Response(response: 200, description: 'The preview.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyLinkPreviewEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 300,
        ]
    )]
    public function getSurveysBySlugPreview(Request $request, Context $ctx): Result
    {
        $survey = $ctx->domain(\Survey::class);
        // Survey::getBySlug strips the slug to [a-z0-9] before it reaches SQL (`preg_replace('/[^a-z0-9]/', '', strtolower($slug))`).
        $row = $survey->getBySlug((string) $request->params['slug']);
        if ($row === null || (string) $row['status'] === 'draft') {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        }
        $type = (string) $row['scope_type'];
        $open = \SurveyLinkPreview::state($row, date('Y-m-d')) === 'open';

        return Result::ok([
            'title' => trim((string) $row['title']) !== '' ? trim((string) $row['title']) : 'Amtgard survey',
            'audience' => \SurveyLinkPreview::audience($type, $survey->scopeName($type, (int) $row['scope_id'])),
            'offers_credit' => $open && (new \SurveyCredit())->hasConfigs((int) $row['survey_id']),
            'close_at' => $open ? Values::dateTime($row['close_at'] ?? null) : null,
        ], 'SurveyLinkPreview');
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/definition',
        operationId: 'getSurveyDefinition',
        summary: 'Get a survey for answering',
        description: 'Returns whether the caller may answer the survey now and, when they may, its pages, questions and options (choices '
            . 'of a question set to randomize in the caller\'s own stable order), the copy and runner options, whether a full-data '
            . 'response would earn them a bonus credit, and their saved draft. When they may not (closed, not open yet, outside the '
            . 'audience, already answered, banned, ...), only the title, who runs it and the reason. The draft is returned only to a signed-in '
            . 'player (a key that acts as its owner gets `draft: null`). A pure read: opening the runner '
            . 'is recorded by `POST /surveys/{survey_id}/starts`. `preview=true` lets a manager see it as a respondent would, whatever '
            . 'the audience rules. A draft survey is 404 for anyone who does not manage it. Like answering, this read is counted under no key and no client and not toward a key\'s daily quota, so usage rows never date the caller\'s answering. With `preview=true`, a caller who does not manage the survey gets 403 for an existing survey, draft included, and 404 for an unknown one.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'preview', in: 'query', required: false, description: 'A manager\'s preview: skip the audience rules and the draft.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The survey for answering.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyDefinitionEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:respond',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-audit' => 'respondent',
        ]
    )]
    public function getSurveyDefinition(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $actor = $ctx->actorId();
        $preview = !empty($request->input['query']['preview']);
        if ($preview) {
            // 404 for an unknown survey, 403 for a caller who may not manage it (the domain's own preview refusal).
            $ctx->authorize(['name' => 'survey.manage', 'survey' => 'path.survey_id']);
        }
        $survey = $ctx->domain(\Survey::class);
        $row = self::visibleRow($survey, $surveyId, $actor);
        $editing = false;
        if ($preview) {
            [$eligible, $reason] = [true, 'preview'];
        } else {
            $e = $ctx->domain(\SurveyResponse::class)->eligibility($row, $actor);
            [$eligible, $reason, $editing] = [(bool) $e['eligible'], (string) $e['reason'], !empty($e['editing'])];
        }
        $type = (string) $row['scope_type'];

        return Result::ok([
            'survey_id' => $surveyId,
            'title' => (string) $row['title'],
            'scope_type' => $type,
            'scope_label' => self::scopeLabel($survey, $row),
            'accent_color' => Values::text($row['accent_color'] ?? null),
            'eligible' => $eligible,
            'reason' => $reason,
            'editing' => $editing,
            'runner' => $eligible ? self::runner($ctx, $survey, $row, $actor, $preview, $editing) : null,
        ], 'SurveyDefinition');
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/eligibility',
        operationId: 'getSurveyEligibility',
        summary: 'Check whether I may answer a survey',
        description: 'Returns whether the caller may answer the survey now and, if not, why: `closed`, `not_open_yet`, `scope` '
            . '(outside its audience), `inactive`, `event_attendance`, `recent_attendance`, `tenure`, `completed` or `banned`. '
            . '`editing` is true when they already answered and may still change that response. A draft survey is 404 for anyone '
            . 'who does not manage it. Like answering, this read is counted under no key and no client and not toward a key\'s daily quota, so usage rows never date the caller\'s answering.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        responses: [
            new OA\Response(response: 200, description: 'The caller\'s eligibility.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyEligibilityEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:respond',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-audit' => 'respondent',
        ]
    )]
    public function getSurveyEligibility(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $actor = $ctx->actorId();
        $row = self::visibleRow($ctx->domain(\Survey::class), $surveyId, $actor);
        $e = $ctx->domain(\SurveyResponse::class)->eligibility($row, $actor);

        return Result::ok([
            'survey_id' => $surveyId,
            'eligible' => (bool) $e['eligible'],
            'reason' => (string) $e['reason'],
            'editing' => !empty($e['editing']),
        ], 'SurveyEligibility');
    }

    #[OA\Get(
        path: '/v2/me/surveys/available',
        operationId: 'listMySurveysAvailable',
        summary: 'List the open surveys I may answer',
        description: 'Returns the open surveys the caller may answer now, soonest close first (undated last): those that reach their '
            . 'home park, kingdom or an event they attended and whose audience rules they meet, plus ones they answered and may '
            . 'still change (`editable`). Each says whether they have a draft and whether a full-data response would earn a bonus '
            . 'credit. At most 200; `meta.truncated` says when the list was cut. Like answering, this read is counted under no key and no client and not toward a key\'s daily quota, so usage rows never date the caller\'s answering.',
        security: [['orkKey' => [], 'bearer' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The available surveys.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyAvailableListEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:respond',
            'ork-policy' => ['name' => 'authenticated'],
            'ork-cost' => 1,
            'ork-audit' => 'respondent',
            'ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut at 200 surveys.', 'example' => false]],
        ]
    )]
    public function listMySurveysAvailable(Request $request, Context $ctx): Result
    {
        $items = array_map(static fn (array $r): array => [
            'survey_id' => (int) $r['survey_id'],
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'scope_type' => (string) $r['scope_type'],
            'scope_id' => SurveyMapping::scopeId($r),
            'scope_label' => (string) $r['scope_label'],
            'close_at' => Values::dateTime($r['close_at'] ?? null),
            'in_progress' => !empty($r['in_progress']),
            'credit_available' => !empty($r['credit_available']),
            'editable' => !empty($r['editable']),
        ], $ctx->domain(\SurveyResponse::class)->availableFor($ctx->actorId()));
        $truncated = count($items) > self::MAX_AVAILABLE;

        return Result::collection(array_slice($items, 0, self::MAX_AVAILABLE), 'SurveyAvailable', null, null, ['count' => min(count($items), self::MAX_AVAILABLE), 'truncated' => $truncated]);
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/credit',
        operationId: 'getSurveyCredit',
        summary: 'Get a survey\'s bonus-credit panel',
        description: 'Returns the survey\'s bonus-credit switches the caller may see, the category it grants in, and the credits owed '
            . 'and held. A manager of the survey sees every switch. An officer with create authority over a kingdom or park the survey '
            . 'reaches names it with `grantor_type` and `grantor_id` and sees, while the survey is open or closed, the switches related '
            . 'to that org, plus `mine`: its own switch, whether they may turn it on or off, and a dry run of turning it on. '
            . 'Anyone else is refused (403). An unknown survey is 404; an existing one, drafts included, is 403 to anyone else.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/SurveyId'),
            new OA\Parameter(name: 'grantor_type', in: 'query', required: false, description: 'The org the caller acts for: `kingdom` or `park`. Give it with `grantor_id`.', schema: new OA\Schema(type: 'string', enum: ['kingdom', 'park'], example: 'park')),
            new OA\Parameter(name: 'grantor_id', in: 'query', required: false, description: 'That kingdom or park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 210)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The credit panel.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyCreditEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'surveys:read',
            'ork-policy' => ['name' => 'domain'],
            'ork-cost' => 1,
        ]
    )]
    public function getSurveyCredit(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $q = $request->input['query'];
        $gType = isset($q['grantor_type']) ? (string) $q['grantor_type'] : null;
        $gId = Values::id($q['grantor_id'] ?? null);
        if (($gType === null) !== ($gId === null)) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $gType === null ? 'query.grantor_type' : 'query.grantor_id', 'message' => 'Give grantor_type and grantor_id together.']]);
        }
        if ($ctx->domain(\Survey::class)->getRow($surveyId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        }
        // SurveyCredit::status decides who may read the panel (`mayView`: a manager, or an officer acting for a grantor the
        // survey reaches while it is open or closed) and which switches they see; the actor is the Principal's, never a request value.
        $r = $ctx->domain(\SurveyCredit::class)->status($ctx->actorId(), $surveyId, $gType === null ? null : ['type' => $gType, 'id' => $gId]);
        $status = (int) ($r['Status'] ?? 1);
        if ($status === 3) {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden');
        }
        if ($status !== 0) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        }

        return Result::ok(self::credit((array) $r['Credit']), 'SurveyCredit');
    }

    /** The survey row; a draft is 404 unless the caller manages it. */
    private static function visibleRow(\Survey $survey, int $surveyId, int $actor): array
    {
        $row = $survey->getRow($surveyId);
        if ($row === null || ((string) $row['status'] === 'draft' && !$survey->canManage($actor, $row))) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        }
        return $row;
    }

    private static function scopeLabel(\Survey $survey, array $row): string
    {
        $type = (string) $row['scope_type'];
        $name = $survey->scopeName($type, (int) $row['scope_id']);
        return $name !== '' ? $name : ucfirst($type);
    }

    /** The answerable content, composed from pure readers (P2-25). */
    private static function runner(Context $ctx, \Survey $survey, array $row, int $actor, bool $preview, bool $editing): array
    {
        $surveyId = (int) $row['survey_id'];
        $data = $ctx->domain(\ApiDataSurveys::class);
        ['images' => $images, 'questions' => $questions] = SurveyMapping::load($data, $survey, $surveyId);
        // The runner's stable per-respondent shuffle (SurveyResponse::definitionForRespondent): same seed, same order.
        $seed = (int) crc32($surveyId . '-' . $actor);
        $order = static fn (array $q, array $mapped): array => !empty(SurveyMapping::settings((string) $q['type'], $q['settings'] ?? null)['randomize'])
            ? \SurveyResponse::shuffleOptions($mapped, $seed ^ (int) $q['question_id'])
            : $mapped;
        $pages = SurveyMapping::pages($data->survey_pages($surveyId), $questions, $images, $survey, $order);

        $credit = new \SurveyCredit();
        $creditAvailable = $editing ? false : ($preview ? $credit->hasConfigs($surveyId) : $credit->creditAvailableFor($row, $actor));
        $draft = null;
        // W-19 fix round 1 (I-1): a draft is the player's own unsent (or edited) answers; a key acting as its owner may
        // not answer (W-19 ruling), so it never reads one back either. Only a Bearer session gets the draft.
        if (!$preview && !empty($row['allow_resume']) && $ctx->principal->actorVia === 'session') {
            $d = $data->survey_draft($surveyId, $actor);
            if ($d !== null) {
                $answers = json_decode($d['answers_json'], true);
                $draft = [
                    'answers_json' => (string) json_encode(is_array($answers) ? (object) $answers : new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'page_index' => $d['page_index'],
                    'started_at' => Values::dateTime($d['started_at']),
                ];
            }
        }
        $welcome = Values::id($row['welcome_image_id'] ?? null);
        $thanks = Values::id($row['thanks_image_id'] ?? null);
        $thanksHtml = $survey->renderMarkdown($row['thanks_md'] ?? null);

        return [
            'slug' => (string) $row['slug'],
            'description' => Values::text($row['description'] ?? null),
            'welcome_html' => $survey->renderMarkdown($row['welcome_md'] ?? null),
            'thanks_html' => $thanksHtml !== '' ? $thanksHtml : self::THANKS_DEFAULT,
            'welcome_image' => $welcome !== null ? ($images[$welcome] ?? null) : null,
            'thanks_image' => $thanks !== null ? ($images[$thanks] ?? null) : null,
            'show_progress' => !empty($row['show_progress']),
            'allow_resume' => !empty($row['allow_resume']),
            'allow_edit' => !empty($row['allow_edit']),
            'data_gate_enabled' => !empty($row['data_gate_enabled']),
            'close_at' => Values::dateTime($row['close_at'] ?? null),
            'manager_label' => $ctx->domain(\SurveyResponse::class)->managerLabel((string) $row['scope_type'], (int) $row['scope_id']),
            'audience_recent_months' => (int) ($row['audience_recent_months'] ?? 0),
            'audience_occurrence_id' => Values::id($row['audience_event_calendardetail_id'] ?? null),
            'credit_available' => $creditAvailable,
            'pages' => $pages,
            'draft' => $draft,
        ];
    }

    private static function credit(array $c): array
    {
        $cat = $c['category'] ?? null;
        $mine = $c['mine'] ?? null;
        return [
            'survey_title' => (string) $c['survey_title'],
            'survey_status' => (string) $c['survey_status'],
            'gate_enabled' => !empty($c['gate_enabled']),
            'category' => is_array($cat) ? [
                'bonus_credit_category_id' => (int) $cat['category_id'],
                'name' => (string) $cat['name'],
                'scope_type' => (string) $cat['scope_type'],
                'scope_name' => (string) $cat['scope_name'],
                'archived' => !empty($cat['archived']),
            ] : null,
            'category_name' => (string) $c['category_name'],
            'configs' => array_map(static fn (array $x): array => [
                'credit_id' => (int) $x['credit_id'],
                'grantor_type' => (string) $x['grantor_type'],
                'grantor_id' => (int) $x['grantor_id'],
                'grantor_name' => (string) $x['grantor_name'],
                'enabled_at' => Values::dateTime($x['enabled_at'] ?? null),
                'disabled_at' => Values::dateTime($x['disabled_at'] ?? null),
                'enabled' => !empty($x['enabled']),
                'granted' => (int) $x['granted'],
            ], (array) ($c['configs'] ?? [])),
            'mine' => is_array($mine) ? [
                'grantor_type' => (string) $mine['grantor_type'],
                'grantor_id' => (int) $mine['grantor_id'],
                'name' => (string) $mine['name'],
                'config_id' => Values::id($mine['config_id'] ?? null),
                'enabled' => !empty($mine['enabled']),
                'can_enable' => !empty($mine['can_enable']),
                'can_disable' => !empty($mine['can_disable']),
                'blocked_reason' => (string) ($mine['blocked_reason'] ?? ''),
                'covered_by' => is_array($mine['covered_by'] ?? null) ? ['credit_id' => (int) $mine['covered_by']['credit_id'], 'name' => (string) $mine['covered_by']['name']] : null,
                'preview' => is_array($mine['preview'] ?? null) ? ['eligible_now' => (int) $mine['preview']['eligible_now'], 'no_notice' => (int) $mine['preview']['no_notice']] : null,
            ] : null,
            'pending' => (int) ($c['pending'] ?? 0),
            'held' => (int) ($c['held'] ?? 0),
        ];
    }
}
