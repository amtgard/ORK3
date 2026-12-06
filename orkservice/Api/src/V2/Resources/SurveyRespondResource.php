<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\SurveyWriteSupport;
use Ork\Api\V2\Support\Values;

/**
 * Surveys family, respondent writes (catalog section 16, W-19.1): record a start, save a draft, send a response, and read
 * or change the caller's own response (`…/responses/mine`, carry-over CO-1).
 *
 * The respondent is always the caller (`$ctx->actorId()`, P3-10): no body or query value names a player, and an unknown
 * property is a 422. SurveyResponse decides eligibility, consent and anonymity; every call goes through an
 * `ApiDataSurveys` wrapper that answers the standard flat vocabulary (P3-06):
 *
 *   POST /surveys/{id}/starts              eligibility, then ApiDataSurveys::record_start (the start marker) -> 200 SurveyEligibility
 *   PUT  /surveys/{id}/draft               SurveyResponse::draftSave(id, actor, answers, page, editing)      -> 200 SurveyDraftSave
 *   POST /surveys/{id}/responses           SurveyResponse::submit(id, actor, answers, consent, duration, false, notice)
 *                                          (a caller who already answered: 409, never an edit)               -> 201 SurveySubmission
 *   GET  /surveys/{id}/responses/mine      SurveyResponse::editableResponse(row, actor)                      -> 200 SurveyMyResponse
 *   PUT  /surveys/{id}/responses/mine      SurveyResponse::submit on its edit path (submitEdit)              -> 200 SurveySubmission
 * Statuses: an ineligible caller is 409 when the survey's state is the reason (closed, not open yet, already answered)
 * and 403 otherwise (outside the audience, banned, ...); a draft is 404 to anyone who does not manage it (the respondent
 * reads' rule); unknown survey 404; answers the survey cannot take 422 with one `errors[]` entry per question; a submit or
 * an edit that waits out the respondent's own other submission (the per-respondent lock) 503 `busy` with Retry-After, never
 * stored under the Idempotency-Key (Phase 3 gate F-3).
 *
 * Ruling (W-19): answering is the player's own act, like sitting a qualification test, so a key that acts as its owner
 * may not start, draft, send, read back or change a response (403). Only a Bearer session answers.
 *
 * Fix rounds 1 and 2 (C-1): start, draft, submit and edit carry `x-ork-audit: respondent`, so only a 403 or a 5xx writes a
 * `request.write` audit row, and the idempotency record keeps no body, key, player or survey and is purged hourly (CL-P3C); an exact, actor-named
 * timestamp per submission (or per refused first attempt) would order the anonymous, day-stamped responses.
 *
 * No route here can tie answers to a player beyond what the respondent chose: no body carries the response id, the
 * consent stored is the domain's (`effectiveConsent`), and the caller's own answers are found by the caller alone.
 * The website's per-session "available surveys" memo (Controller::bust_survey_banner_cache) lives in the website
 * session of the viewer; an API request has no such session to clear, so there is nothing to bust here.
 */
final class SurveyRespondResource
{
    /** Said on every respondent route (CL-P3C round 2): what answering leaves behind, and the quota exemption. */
    private const RESPONDENT_DOC = 'Answering leaves no trail tied to the player: a success writes no audit row, the usage counters record the call '
        . 'under no key and no client, the key\'s last-used time and client label are not updated, and an Idempotency-Key record keeps no body (a refusal only its problem type), key, player or survey and is purged within about an hour. '
        . 'So answering does not count toward a key\'s daily quota (the per-minute limits still apply).';

    /** The answers text may reach SurveyResponse::MAX_DRAFT_BYTES, and JSON escaping can double it in the body. */
    private const MAX_BODY = 600000;

    #[OA\Post(
        path: '/v2/surveys/{survey_id}/starts',
        operationId: 'createSurveyStart',
        summary: 'Record that the caller started a survey',
        description: 'Records that the caller opened the survey to answer it, as the website does when its runner loads: the completion rate counts '
            . 'these starts. Call it once before showing the questions; a repeat records nothing more. Returns the caller\'s eligibility. '
            . 'Refusals: 409 when the survey is closed, not open yet or already answered; 403 when the caller is outside its audience; '
            . 'a draft survey is 404 to anyone who does not manage it. Only a signed-in player answers: a key that acts as its owner is 403.' . ' ' . self::RESPONDENT_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        responses: [
            new OA\Response(response: 200, description: 'The start was recorded.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyEligibilityEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:respond', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-audit' => 'respondent']
    )]
    public function createSurveyStart(Request $request, Context $ctx): Result
    {
        self::session($ctx);
        $surveyId = (int) $request->params['survey_id'];
        $e = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->start_response($ctx->actorId(), $surveyId))['Eligibility'];

        return Result::ok(['survey_id' => $surveyId, 'eligible' => (bool) $e['eligible'], 'reason' => (string) $e['reason'], 'editing' => (bool) $e['editing']], 'SurveyEligibility');
    }

    #[OA\Put(
        path: '/v2/surveys/{survey_id}/draft',
        operationId: 'setSurveyDraft',
        summary: 'Save the caller\'s unsent answers',
        description: 'Saves the caller\'s answers so far and the page they are on, replacing their earlier draft, so they can resume later; returns the draft '
            . 'as stored. The answers are checked only on submit. A survey that does not keep drafts stores nothing and answers `saved: false`. '
            . 'While changing a response already sent, send `editing: true`. Refusals: 409 when the survey is closed or not open yet, '
            . '403 when the caller is outside its audience, 422 for answers that are not a JSON object of the survey\'s question ids; a draft survey is 404 '
            . 'to anyone who does not manage it. Only a signed-in player answers: a key that acts as its owner is 403.' . ' ' . self::RESPONDENT_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyDraftInput')),
        responses: [
            new OA\Response(response: 200, description: 'The draft.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyDraftSaveEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:respond', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-max-body' => self::MAX_BODY, 'ork-audit' => 'respondent']
    )]
    public function setSurveyDraft(Request $request, Context $ctx): Result
    {
        self::session($ctx);
        $surveyId = (int) $request->params['survey_id'];
        $in = $request->input['body'];
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->save_draft(
            $ctx->actorId(),
            $surveyId,
            self::answers((string) $in['answers_json']),
            (int) ($in['page_index'] ?? 0),
            !empty($in['editing'])
        ));
        $d = $r['Draft'] ?? null;

        return Result::ok([
            'saved' => (bool) $r['Saved'],
            'draft' => is_array($d) ? [
                'answers_json' => self::answersJson(json_decode((string) $d['answers_json'], true)),
                'page_index' => (int) $d['page_index'],
                'started_at' => Values::dateTime($d['started_at']),
            ] : null,
        ], 'SurveyDraftSave');
    }

    #[OA\Post(
        path: '/v2/surveys/{survey_id}/responses',
        operationId: 'createSurveyResponse',
        summary: 'Send the caller\'s response to a survey',
        description: 'Sends the caller\'s answers. The respondent is always the caller; nobody answers for anyone else. `consent` is the data-gate choice and decides what '
            . 'is stored with the answers: `full` links them to the caller\'s ORK record, `partial` keeps only their kingdom and a years-played band, `anonymous` '
            . 'neither, and with the survey\'s data gate off every response is anonymous; the response says what was stored and never carries an id that could '
            . 'tie the answers to the caller. A bonus credit is given only for a `full` response sent with `credit_notice_acknowledged` (the client showed the credit '
            . 'line before the choice). The saved draft is removed. One response per player: a caller who already answered gets 409 (to change answers where '
            . 'the survey allows it, use `PUT /surveys/{survey_id}/responses/mine`). Other refusals: 409 when the survey is closed or not open yet, 403 outside '
            . 'its audience, 422 with one `errors[]` entry per question for answers the survey cannot take; a draft survey is 404 to anyone who does not manage it. '
            . 'An `Idempotency-Key` is required, so a retry never sends twice. While another submission of the caller\'s to this survey is still running, '
            . '503 `busy` with `Retry-After`: send the same request with the same key again (a busy answer is never stored for the key). Only a signed-in player answers: a key that acts as its owner is 403. '
            . 'The Location header names the caller\'s own response, readable while it may still be changed.' . ' ' . self::RESPONDENT_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId'), new OA\Parameter(ref: '#/components/parameters/IdempotencyKey')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyResponseInput')),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The response was stored.',
                headers: [
                    new OA\Header(header: 'Location', description: 'Path of the caller\'s own response.', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Idempotent-Replayed', description: 'The string `true`, present only when this response replays an earlier request with the same Idempotency-Key.', schema: new OA\Schema(type: 'string', enum: ['true'])),
                ],
                content: new OA\JsonContent(ref: '#/components/schemas/SurveySubmissionEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'surveys:respond', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-idempotent' => 'required', 'ork-max-body' => self::MAX_BODY, 'ork-audit' => 'respondent']
    )]
    public function createSurveyResponse(Request $request, Context $ctx): Result
    {
        self::session($ctx);
        $surveyId = (int) $request->params['survey_id'];
        $in = $request->input['body'];
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->submit_response(
            $ctx->actorId(),
            $surveyId,
            self::answers((string) $in['answers_json']),
            (string) $in['consent'],
            (int) ($in['duration_seconds'] ?? 0),
            !empty($in['credit_notice_acknowledged'])
        ));

        return Result::created(self::submission($surveyId, $r), 'SurveySubmission', "/api/v2/surveys/$surveyId/responses/mine");
    }

    #[OA\Get(
        path: '/v2/surveys/{survey_id}/responses/mine',
        operationId: 'getSurveyResponsesMine',
        summary: 'Get the caller\'s own sent answers',
        description: 'Returns the answers the caller sent and the consent stored with them, to prefill a change. Only while the caller may still change the '
            . 'response: the survey allows editing and is open, and the response was sent while editing was on. Otherwise, or when the caller has not '
            . 'answered, 404. The response is found by the caller alone; there is no way to name another player\'s. Closing the survey ends editing and '
            . 'removes the kept answers. Only a signed-in player reads it: a key that acts as its owner is 403. Like answering, this read is counted under no key and no client and not toward a key\'s daily quota, so usage rows never date the caller\'s answering.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        responses: [
            new OA\Response(response: 200, description: 'The caller\'s sent answers.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyMyResponseEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:respond', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-audit' => 'respondent']
    )]
    public function getSurveyResponsesMine(Request $request, Context $ctx): Result
    {
        self::session($ctx);
        $surveyId = (int) $request->params['survey_id'];
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->my_response($ctx->actorId(), $surveyId));

        return Result::ok([
            'survey_id' => $surveyId,
            'consent' => (string) $r['Consent'],
            'answers_json' => self::answersJson($r['Answers']),
        ], 'SurveyMyResponse');
    }

    #[OA\Put(
        path: '/v2/surveys/{survey_id}/responses/mine',
        operationId: 'replaceSurveyResponsesMine',
        summary: 'Change the caller\'s sent answers',
        description: 'Replaces every answer of the caller\'s response with the new set, where the survey allows changing answers, until it closes. The consent, '
            . 'what is stored about the caller and the time first sent stay as they were, and a change never earns a bonus credit. 409 when the caller has no '
            . 'response they may still change (never answered, sent before editing was on, or the survey has closed): a change never creates a first response. '
            . '422 with one `errors[]` entry per question for answers the survey cannot take; a draft survey is 404 to anyone who does not manage it. While another '
            . 'submission of the caller\'s to this survey is still running, 503 `busy` with `Retry-After`. Only a signed-in '
            . 'player answers: a key that acts as its owner is 403.' . ' ' . self::RESPONDENT_DOC,
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyResponseEditInput')),
        responses: [
            new OA\Response(response: 200, description: 'The response was changed.', content: new OA\JsonContent(ref: '#/components/schemas/SurveySubmissionEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'surveys:respond', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-max-body' => self::MAX_BODY, 'ork-audit' => 'respondent']
    )]
    public function replaceSurveyResponsesMine(Request $request, Context $ctx): Result
    {
        self::session($ctx);
        $surveyId = (int) $request->params['survey_id'];
        $r = SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->edit_response(
            $ctx->actorId(),
            $surveyId,
            self::answers((string) $request->input['body']['answers_json'])
        ));

        return Result::ok(self::submission($surveyId, $r), 'SurveySubmission');
    }

    /** Answering is the player's own act: only a Bearer session (fails closed for any other actor source). */
    private static function session(Context $ctx): void
    {
        if ($ctx->principal->actorVia !== 'session') {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', 'Answering a survey is the player\'s own act: sign in and use a session, not a key that acts as its owner.');
        }
    }

    /**
     * The answers text as the domain's map (question id => value). Not a JSON object: 422 on `body.answers_json`; the keys
     * are checked against the survey's questions in the wrapper.
     *
     * @return array<int|string,mixed>
     */
    private static function answers(string $json): array
    {
        $a = json_decode($json, true, 64);
        if (!is_array($a) || ($a !== [] && array_is_list($a))) {
            throw SurveyWriteSupport::invalid('body.answers_json', 'invalid', 'answers_json must be a JSON object keyed by survey_question_id.');
        }
        return $a;
    }

    /** An answer map as the JSON object text the API carries. */
    private static function answersJson(mixed $answers): string
    {
        return (string) json_encode(is_array($answers) ? (object) $answers : new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function submission(int $surveyId, array $r): array
    {
        $credit = (string) ($r['Credit'] ?? 'none');
        return [
            'survey_id' => $surveyId,
            'consent' => (string) $r['Consent'],
            'credit' => in_array($credit, ['granted', 'pending'], true) ? $credit : 'none',
            'edited' => !empty($r['Edited']),
            'editable' => !empty($r['Editable']),
            'thanks_html' => (string) ($r['ThanksHtml'] ?? ''),
        ];
    }
}
