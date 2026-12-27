<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Domain-row to schema-field mapping shared by the qualification test read resources (R-18). Pure functions: no I/O.
 * Input normalisers are the shared Values helpers; this class only adds what is specific to the QualTest rows.
 */
final class QualTestMapping
{
    /** One question WITH its key, from QualTest::getQuestion (or a preview row: pass the known fields as $extra). */
    public static function questionWithKey(array $q): array
    {
        return [
            'qual_question_id' => (int) $q['QualQuestionId'],
            'kingdom_id' => (int) $q['KingdomId'],
            'test_type' => (string) $q['TestType'],
            'question_text' => (string) $q['QuestionText'],
            'answer_mode' => (string) $q['AnswerMode'],
            'status' => (string) $q['Status'],
            'answers' => array_map(static fn (array $a): array => [
                'qual_answer_id' => Values::id($a['QualAnswerId'] ?? null),
                'answer_text' => (string) $a['AnswerText'],
                'is_correct' => !empty($a['IsCorrect']),
            ], array_values((array) ($q['Answers'] ?? []))),
        ];
    }

    /** The settings of one test, from QualTest::getConfig (moved verbatim from QualTestsReadResource::getConfig, P3-14). */
    public static function configuration(array $c): array
    {
        return [
            'configured' => !empty($c['Configured']),
            'kingdom_id' => (int) $c['KingdomId'],
            'test_type' => (string) $c['TestType'],
            'question_count' => (int) $c['QuestionCount'],
            'pass_percent' => (int) $c['PassPercent'],
            'valid_days' => (int) $c['ValidDays'],
            'valid_until' => Values::date($c['ValidUntil'] ?? null),
            'max_retakes' => (int) $c['MaxRetakes'],
            'share_questions' => !empty($c['ShareQuestions']),
            'instructions' => Values::text($c['Instructions'] ?? null),
            'rules_version' => (string) ($c['RulesVersion'] ?? ''),
            'show_correct_on_incorrect' => !empty($c['ShowCorrectOnIncorrect']),
        ];
    }

    /** One manager, from a QualTest::getManagers row (moved verbatim from QualTestsReadResource::listManagers). */
    public static function manager(array $m): array
    {
        return [
            'qual_manager_id' => (int) $m['QualManagerId'],
            'player_id' => (int) $m['MundaneId'],
            'persona' => Values::text($m['Name'] ?? null),
            'park_name' => Values::text($m['Park'] ?? null),
            'added_at' => Values::utc($m['AddedAt'] ?? null),
        ];
    }

    /** One version, from a QualTest::getSets row (moved verbatim from QualTestsSetsResource::listSets). */
    public static function set(array $s): array
    {
        return [
            'qual_set_id' => (int) $s['SetId'],
            'name' => (string) $s['Name'],
            'rules_version' => (string) ($s['RulesVersion'] ?? ''),
            'status' => (string) $s['Status'],
            'member_count' => (int) $s['MemberCount'],
            'total_count' => (int) $s['TotalCount'],
            'created_at' => Values::utc($s['CreatedAt'] ?? null),
            'published_at' => Values::utc($s['PublishedAt'] ?? null),
        ];
    }

    /**
     * An `ApiDataQualTests` write result as a DomainResult, or the Problem it stands for. Status 4 with a `Detail` that names its
     * input (`['field' => 'body.answers', 'message' => ...]`) is a 422 carrying that field error; every other status maps through
     * the standard flat vocabulary (-1 404, 3 409, 4 422, 5 403, with its message when it has one); `Busy` is a 503. Never `from`, `select`, `insert`, `update` or `where` followed
     * by a space in a message: DomainResult drops such text as SQL.
     *
     * @param array{Status:int,Error:string,Detail:mixed} $r
     */
    public static function result(array $r): DomainResult
    {
        if (!empty($r['Busy'])) {
            throw new Problem(503, ErrorCodes::BUSY, 'Busy', DomainResult::sanitise((string) ($r['Error'] ?? '')) . ' Retry shortly.', [], ['Retry-After' => '2']);
        }
        $d = $r['Detail'] ?? null;
        if ((int) ($r['Status'] ?? 1) === 4 && is_array($d) && isset($d['field'], $d['message'])) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => (string) $d['field'], 'code' => 'invalid', 'message' => (string) $d['message']],
            ]);
        }
        if ((int) ($r['Status'] ?? 1) === 5 && trim((string) ($r['Error'] ?? '')) !== '') {
            throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', DomainResult::sanitise((string) $r['Error']));
        }
        return DomainResult::flat($r)->orThrow();
    }
}
