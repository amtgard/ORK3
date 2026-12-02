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

    public static function manageVia(string $fact, string $idParam): array
    {
        return ['name' => 'survey.manage', 'survey' => ['fact' => $fact, 'id' => 'path.' . $idParam, 'field' => 'survey_id']];
    }

    /**
     * A write wrapper's standard flat result as its payload; the refusal as a Problem. A 4 that names a body `Field`, or the
     * `Errors` of an opening, becomes a 422 with `errors[]`; every other status goes through DomainResult::orThrow (the
     * wrapper has already turned the Survey domain's own vocabulary, where 3 means "not authorized", into the standard one).
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed> the domain's success payload (`SurveyId`, `Page`, `Count`, ...)
     */
    public static function done(array $r): array
    {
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

    /** A 422 on one body field. */
    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }
}
