<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Shared pieces of the survey write routes (W-18): the `survey.manage` policy nodes, the status check of an
 * `ApiDataSurveys` write result and the read-back of a survey.
 *
 * The Survey structure writers check no authority (P3-41a): the policy on the route is the whole gate. A route on
 * `/surveys/{survey_id}` names the survey in the path (a refused caller of an existing survey gets 403, an unknown id 404);
 * a page, question or image id is resolved to its survey through a PARENTLESS fact (404 on any refusal, CO-4 and G-05).
 */
final class SurveyWriteSupport
{
    /** survey.manage on the survey named in the path. */
    public const MANAGE_SURVEY = ['name' => 'survey.manage', 'survey' => 'path.survey_id'];

    /** survey.manage on the survey a page, question or image id belongs to: a PARENTLESS fact, so a refusal is 404 (CO-4). */
    public const MANAGE_PAGE = ['name' => 'survey.manage', 'survey' => ['fact' => 'survey_page', 'id' => 'path.survey_page_id', 'field' => 'survey_id']];
    public const MANAGE_QUESTION = ['name' => 'survey.manage', 'survey' => ['fact' => 'survey_question', 'id' => 'path.survey_question_id', 'field' => 'survey_id']];
    public const MANAGE_IMAGE = ['name' => 'survey.manage', 'survey' => ['fact' => 'survey_image', 'id' => 'path.survey_image_id', 'field' => 'survey_id']];

    /**
     * The show-if pair of a PATCH body as the domain's keys: absent when neither property was sent; otherwise both must be
     * sent, both null (clears the condition) or both ids.
     *
     * @param array<string,mixed> $in
     * @return array{ShowIfQuestionId?:int,ShowIfOptionId?:int}
     * @throws Problem 422
     */
    public static function showIf(array $in): array
    {
        $q = array_key_exists('show_if_question_id', $in);
        $o = array_key_exists('show_if_option_id', $in);
        if (!$q && !$o) {
            return [];
        }
        if ($q !== $o) {
            throw self::invalid('body.' . ($q ? 'show_if_option_id' : 'show_if_question_id'), 'required', 'Send show_if_question_id and show_if_option_id together.');
        }
        if (($in['show_if_question_id'] === null) !== ($in['show_if_option_id'] === null)) {
            throw self::invalid('body.show_if_option_id', 'invalid', 'Send both show-if properties as ids, or both as null to remove the condition.');
        }

        return ['ShowIfQuestionId' => (int) ($in['show_if_question_id'] ?? 0), 'ShowIfOptionId' => (int) ($in['show_if_option_id'] ?? 0)];
    }

    /**
     * A write wrapper's standard flat result as its payload; the refusal as a Problem. A 4 that names a body `Field`, or the
     * `Errors` of an opening, becomes a 422 with `errors[]`; every other status goes through DomainResult::orThrow (the
     * wrapper has already turned the Survey domain's own vocabulary, where 3 means "not authorized", into the standard one).
     * `Busy` (a survey lock not granted in time) is 503 `busy` with Retry-After, the API's one answer to lock contention.
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed> the domain's success payload (`SurveyId`, `Page`, `Count`, ...)
     */
    public static function done(array $r): array
    {
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', DomainResult::sanitise((string) ($r['Detail'] ?? '')) . ' Retry shortly.', [], [
                'Retry-After' => (string) \ApiDataSurveys::BUSY_RETRY_AFTER,
            ]);
        }
        $res = DomainResult::flat($r);
        if (!$res->isOk() && (int) ($r['Status'] ?? 0) === 4) {
            $errors = [];
            if (isset($r['Field'])) {
                $errors[] = ['field' => (string) $r['Field'], 'code' => 'invalid', 'message' => DomainResult::sanitise((string) ($r['Error'] ?? ''))];
            }
            foreach ((array) ($r['Errors'] ?? []) as $key => $message) {
                $errors[] = [
                    'field' => is_int($key) || ctype_digit((string) $key) ? 'survey_questions.' . $key : 'survey_pages.' . substr((string) $key, strlen('page_')),
                    'code' => 'invalid',
                    'message' => DomainResult::sanitise((string) $message),
                ];
            }
            if ($errors !== []) {
                throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', DomainResult::sanitise((string) ($r['Error'] ?? '')), $errors);
            }
        }

        return (array) $res->orThrow()->payload();
    }

    /** The survey as `GET /surveys/{survey_id}` presents it (the same mapper, a fresh read). @return array<string,mixed> */
    public static function present(Context $ctx, int $surveyId): array
    {
        $survey = $ctx->domain(\Survey::class);
        $d = $survey->get($surveyId);
        if ((int) ($d['Status'] ?? 1) !== 0) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey not found');
        }
        $row = $d['Survey'];

        return SurveyMapping::detail($d, $survey->scopeName((string) $row['scope_type'], (int) $row['scope_id']), $survey);
    }

    /**
     * Every page of the survey with its questions, exactly as `GET /surveys/{survey_id}` nests them (the same mapper, a fresh
     * bound read: never a cached domain getter, P3-14).
     *
     * @return list<array<string,mixed>>
     */
    public static function pages(Context $ctx, int $surveyId): array
    {
        $survey = $ctx->domain(\Survey::class);
        $data = $ctx->domain(\ApiDataSurveys::class);
        ['images' => $images, 'questions' => $questions] = SurveyMapping::load($data, $survey, $surveyId);

        return SurveyMapping::pages($data->survey_pages($surveyId), $questions, $images, $survey);
    }

    /** One page as the survey's page list shows it. @return array<string,mixed> */
    public static function page(Context $ctx, int $surveyId, int $pageId): array
    {
        foreach (self::pages($ctx, $surveyId) as $p) {
            if ($p['survey_page_id'] === $pageId) {
                return $p;
            }
        }
        throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey page not found');
    }

    /** One question as the survey's page list nests it. @return array<string,mixed> */
    public static function question(Context $ctx, int $surveyId, int $questionId): array
    {
        foreach (self::pages($ctx, $surveyId) as $p) {
            foreach ($p['questions'] as $q) {
                if ($q['survey_question_id'] === $questionId) {
                    return $q;
                }
            }
        }
        throw new Problem(404, ErrorCodes::NOT_FOUND, 'Survey question not found');
    }

    /** Where a flat `SurveyQuestionSettings` key lives in the domain's settings, by question type (rating, number and date share `min`/`max`). */
    private static function settingsKey(string $type, string $key): string
    {
        $rename = match ($type) {
            'rating' => ['scale_min' => 'min', 'scale_max' => 'max'],
            'number' => ['number_min' => 'min', 'number_max' => 'max'],
            'date' => ['date_min' => 'min', 'date_max' => 'max'],
            default => [],
        };

        return $rename[$key] ?? $key;
    }

    /**
     * The settings a question PATCH leaves the question with: the stored settings (or the new type's defaults when the type
     * changes) with the keys sent laid over them, in the domain's own key names. A key the resulting type does not use is a 422 on
     * `body.settings.<key>`; the values themselves are validated by the wrapper (the domain's `SurveyTypes::validateSettings`).
     *
     * @param array<string,mixed> $sent the flat `SurveyQuestionSettings` keys of the body
     * @param mixed $stored the question's stored settings (JSON text)
     * @return array<string,mixed>
     * @throws Problem 422
     */
    public static function settings(string $type, bool $retyped, mixed $stored, array $sent): array
    {
        $defaults = \SurveyTypes::defaultSettings($type);
        $base = $retyped ? $defaults : (\SurveyTypes::validateSettings($type, is_array($stored) || is_string($stored) ? $stored : null)['settings'] ?? $defaults);
        foreach ($sent as $key => $value) {
            $target = self::settingsKey($type, (string) $key);
            if (!array_key_exists($target, $defaults)) {
                throw self::invalid('body.settings.' . $key, 'not_applicable', 'This setting does not apply to a ' . $type . ' question.');
            }
            $base[$target] = $value;
        }

        return $base;
    }

    /** Deepest blockquote or list nesting the API accepts in survey Markdown (Parsedown's memory grows quadratically with it). */
    public const MAX_MARKDOWN_NESTING = 8;

    /**
     * The deepest blockquote or list nesting of a Markdown text, read line by line from each line's leading markers
     * (`>`, `-`, `*`, `+`, `1.`, `1)`; the indent of a list item adds a level per two columns). Linear in the text.
     */
    public static function markdownNesting(string $md): int
    {
        $max = 0;
        foreach (preg_split('/\r\n|\r|\n/', $md) ?: [] as $line) {
            if (preg_match('/^(?:[ \t]*(?:>|(?:[-*+]|\d{1,9}[.)])(?=\s)))+/', $line, $m) !== 1) {
                continue;
            }
            $depth = (int) preg_match_all('/>|[-*+]|\d{1,9}[.)]/', $m[0]);
            if (preg_match('/^[ \t]*/', $line, $ws) === 1) {
                $depth += intdiv(strlen(str_replace("\t", '    ', $ws[0])), 2);
            }
            $max = max($max, $depth);
        }

        return $max;
    }

    /**
     * Refuses Markdown nested deeper than MAX_MARKDOWN_NESTING (422 on `$field`): the renderer's memory use is quadratic in the
     * nesting, so a few kilobytes of `> > > ...` can exhaust a worker. Run before any stored Markdown field or preview is accepted;
     * a null or empty text passes.
     *
     * @throws Problem 422
     */
    public static function requireShallowMarkdown(string $field, ?string $md): void
    {
        if ($md !== null && $md !== '' && self::markdownNesting($md) > self::MAX_MARKDOWN_NESTING) {
            throw self::invalid($field, 'too_deeply_nested', 'Blockquotes and lists may be nested at most ' . self::MAX_MARKDOWN_NESTING . ' levels deep.');
        }
    }

    /** A 422 on one body field. */
    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }
}
