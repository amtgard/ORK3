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
use Ork\Api\V2\Support\SurveyWriteSupport;
use Ork\Api\V2\Support\UploadReader;

/**
 * Surveys family, write side part 4 (catalog section 16, W-18): the options of a question, the survey's images and the Markdown
 * preview. Authority as in the other structure resources (P3-41a): the writers check none, so `survey.manage` (the path survey,
 * or a PARENTLESS question or image fact, 404 on any refusal) is the whole gate; the preview is policy `authenticated` and
 * touches no survey (P3-41g).
 *
 * Per-call map (through `ApiDataSurveys`, standard flat vocabulary):
 *   PUT    /survey-questions/{id}/options/{option_role}   Survey::optionSet(question, role, options)
 *   POST   /surveys/{id}/images                           Survey::imageAdd(survey, actor, tmpPath, '')
 *   DELETE /survey-images/{id}                            Survey::imageDelete(image)
 *   POST   /survey-markdown-previews                      Survey::renderMarkdown(markdown)   (pure)
 *
 * Image upload (P3-41f): `Survey::imageAdd` requires `is_uploaded_file()` outside the CLI, so the route is a POST multipart and
 * uses `UploadReader::validateOnly` (part, size at most 2,000,000 bytes, sniffed JPEG/PNG type and decode checks, 413/415/422),
 * then hands the domain PHP's own upload path; the domain sniffs again and re-encodes through GD (EXIF and GPS are dropped,
 * the longest edge is clamped, a phone rendition is written). The client's file name and type are never used and no address is
 * ever fetched.
 */
final class SurveyStructureMediaWriteResource
{
    #[OA\Put(
        path: '/v2/survey-questions/{survey_question_id}/options/{option_role}',
        operationId: 'setSurveyQuestionOptions',
        summary: 'Replace a question\'s options of one role',
        description: 'Replaces the whole list of the question\'s options of that role (`choice` for single, multi, dropdown, yes/no, ranking and pairwise questions; `row` and `column` for a matrix) with the list sent, in that order, '
            . 'and returns the new list. An entry with an `option_id` keeps that option (so existing answers stay attached), one without is new, and an existing option left out is deleted together with any show-if condition waiting on it. '
            . 'A role the question\'s type does not have is 422 naming `path.option_role`; an empty label or an option of another question is 422 naming `body.options[<index>].<field>`. After the survey has opened only wording can change: '
            . 'the same options in the same order with new labels; anything else is 409. A question of a survey the caller does not manage answers 404. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyQuestionId'), new OA\Parameter(ref: '#/components/parameters/OptionRole')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyOptionsInput')),
        responses: [
            new OA\Response(response: 200, description: 'The options of that role after the change.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyOptionListEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_QUESTION, 'ork-cost' => 1]
    )]
    public function setOptions(Request $request, Context $ctx): Result
    {
        $id = (int) $request->params['survey_question_id'];
        $role = (string) $request->params['option_role'];
        $data = $ctx->domain(\ApiDataSurveys::class);
        $q = $data->question_row($id) ?? throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey question not found');
        $options = [];
        foreach ((array) $request->input['body']['options'] as $o) {
            $entry = ['option_id' => (int) ($o['option_id'] ?? 0), 'label' => (string) $o['label'], 'is_other' => (bool) ($o['is_other'] ?? false), 'is_exclusive' => (bool) ($o['is_exclusive'] ?? false)];
            if (array_key_exists('value_num', $o) && $o['value_num'] !== null) {
                $entry['value_num'] = (float) $o['value_num'];
            }
            $options[] = $entry;
        }
        SurveyWriteSupport::done($data->set_options($ctx->actorId(), $id, $role, $options));
        $items = array_values(array_filter(
            SurveyWriteSupport::question($ctx, (int) $q['survey_id'], $id)['options'],
            static fn (array $o): bool => $o['role'] === $role
        ));

        return Result::collection($items, 'SurveyOption', null, null, ['count' => count($items)]);
    }

    #[OA\Post(
        path: '/v2/surveys/{survey_id}/images',
        operationId: 'createSurveyImage',
        summary: 'Upload an image to a survey',
        description: 'Adds an illustration to the survey and returns it. Send `multipart/form-data` with one part named `file`: a JPEG or PNG of at most 2,000,000 bytes (a larger file is 413, any other type, SVG included, is 415). '
            . 'The server checks the real type, re-encodes the picture (EXIF and GPS metadata are dropped and the longest edge is clamped to 1600 pixels) and writes a phone-sized copy beside it; the API takes no image address, only an uploaded file. '
            . 'Use the returned `survey_image_id` as a question\'s `survey_image_id`, or as the survey\'s `welcome_image_id` or `thanks_image_id`, or write its `url` in Markdown. A survey holds at most 40 images and 40 MB of images (409), '
            . 'and images nothing uses are swept when it is full. Images can be added after the survey has opened. For the survey\'s managers. A caller who does not manage the survey gets 403 for an existing survey, drafts included, and 404 for an unknown id.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyId')],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['file'], additionalProperties: false, properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary', description: 'The image: a JPEG or PNG file of at most 2,000,000 bytes. Its type is read from the bytes, not from the name or the part type.'),
        ]))),
        responses: [
            new OA\Response(
                response: 201,
                description: 'The image was stored.',
                headers: [new OA\Header(header: 'Location', description: 'Path of the new image.', schema: new OA\Schema(type: 'string'))],
                content: new OA\JsonContent(ref: '#/components/schemas/SurveyImageEnvelope')
            ),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 409, ref: '#/components/responses/Problem409'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 415, ref: '#/components/responses/Problem415'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_SURVEY, 'ork-cost' => 5, 'ork-max-body' => UploadReader::MAX_BODY[UploadReader::SURVEY_IMAGE]]
    )]
    public function createImage(Request $request, Context $ctx): Result
    {
        $surveyId = (int) $request->params['survey_id'];
        $data = $ctx->domain(\ApiDataSurveys::class);
        // One upload slot for the checks and the domain's re-encode (H-13 F-6).
        $r = UploadReader::withSlot(static function () use ($request, $ctx, $data, $surveyId): array {
            $upload = UploadReader::validateOnly($request, UploadReader::SURVEY_IMAGE);
            return SurveyWriteSupport::done($data->add_image($ctx->actorId(), $surveyId, $upload['path']));
        });
        $id = (int) ($r['ImageId'] ?? 0);
        $row = $id > 0 ? $data->image_row($id) : null;
        if ($row === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }

        return Result::created(SurveyMapping::image($row, $ctx->domain(\Survey::class)), 'SurveyImage', "/api/v2/survey-images/$id");
    }

    #[OA\Delete(
        path: '/v2/survey-images/{survey_image_id}',
        operationId: 'deleteSurveyImage',
        summary: 'Delete a survey image',
        description: 'Deletes the image and its files and clears every reference to it: a question\'s image, the survey\'s welcome and thank-you images. A link to the image written in Markdown is not rewritten and stops showing. '
            . 'Allowed after the survey has opened. An image of a survey the caller does not manage answers 404. For the survey\'s managers.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/SurveyImageId')],
        responses: [
            new OA\Response(response: 204, description: 'The image is deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => SurveyWriteSupport::MANAGE_IMAGE, 'ork-cost' => 1]
    )]
    public function deleteImage(Request $request, Context $ctx): Result
    {
        SurveyWriteSupport::done($ctx->domain(\ApiDataSurveys::class)->delete_image($ctx->actorId(), (int) $request->params['survey_image_id']));

        return Result::noContent();
    }

    #[OA\Post(
        path: '/v2/survey-markdown-previews',
        operationId: 'previewSurveyMarkdown',
        summary: 'Preview survey Markdown as HTML',
        description: 'Renders survey copy (a welcome text, a question\'s help text and so on) exactly as respondents will see it and returns the HTML. Raw HTML in the Markdown is escaped, and an image is kept only when it is one uploaded to a survey '
            . '(any other image shows as its alt text, so survey copy cannot load anything from another site). It changes nothing and reads no survey, so any signed-in caller may use it; the request body is at most 64 KiB (413 beyond that), the text at most 20,000 characters, and blockquotes and lists may be nested at most 8 levels (422 beyond that).',
        security: [['orkKey' => [], 'bearer' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/SurveyMarkdownInput')),
        responses: [
            new OA\Response(response: 200, description: 'The rendered HTML.', content: new OA\JsonContent(ref: '#/components/schemas/SurveyMarkdownPreviewEnvelope')),
            new OA\Response(response: 400, ref: '#/components/responses/Problem400'),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 413, ref: '#/components/responses/Problem413'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'surveys:write', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1]
    )]
    public function previewMarkdown(Request $request, Context $ctx): Result
    {
        $md = (string) $request->input['body']['markdown'];
        SurveyWriteSupport::requireShallowMarkdown('body.markdown', $md);

        return Result::ok(['html' => $ctx->domain(\Survey::class)->renderMarkdown($md)], 'SurveyMarkdownPreview');
    }
}
