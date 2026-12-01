<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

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

    /** A zero or malformed domain datetime is null. */
    public static function dateTime(mixed $v): ?string
    {
        return Values::dateTime($v);
    }
}
