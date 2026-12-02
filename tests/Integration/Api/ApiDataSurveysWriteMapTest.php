<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * W-18: the status map of the `ApiDataSurveys` write wrappers (P3-06). The Survey domain answers 1 = bad request and
 * 3 = NOT authorized; the wrapper turns every result into the standard flat vocabulary. A stub domain (through the
 * wrapper's `survey_domain` seam) returns canned results, so no row is touched.
 */
final class ApiDataSurveysWriteMapTest extends TestCase
{
    /** A wrapper whose Survey domain answers $result to every call. */
    private function wrapper(array $result): ApiDataSurveys
    {
        $domain = new class ($result) extends Survey {
            public function __construct(private array $result)
            {
            }

            public function create(int $uid, string $scopeType, int $scopeId, string $title): array
            {
                return $this->result;
            }

            public function delete(int $surveyId): array
            {
                return $this->result;
            }
        };

        return new class ($domain) extends ApiDataSurveys {
            public function __construct(private Survey $stub)
            {
            }

            protected function survey_domain(int $actor): Survey
            {
                return $this->stub;
            }
        };
    }

    public static function map(): array
    {
        return [
            'ok keeps the payload' => [['Status' => 0, 'Error' => '', 'SurveyId' => 9], 0, ['SurveyId' => 9]],
            'denied is 403' => [['Status' => 3, 'Error' => 'You do not have permission to create a survey for that org.'], 5, []],
            'bad request is 422' => [['Status' => 1, 'Error' => 'Give the survey a title.'], 4, []],
            'locked structure is 409' => [['Status' => 1, 'Error' => Survey::LOCKED_ERROR], 3, []],
            'only a draft can be deleted is 409' => [['Status' => 1, 'Error' => 'Only a draft survey can be deleted. Archive this one instead.'], 3, []],
            'responses block a delete is 409' => [['Status' => 1, 'Error' => 'This survey has responses and cannot be deleted. Archive it instead.'], 3, []],
            'image budget is 409' => [['Status' => 1, 'Error' => 'This survey already has 40 images. Remove one you no longer use before adding another.'], 3, []],
            'not found is 404' => [['Status' => 1, 'Error' => 'Survey not found.'], -1, []],
            'page not found is 404' => [['Status' => 1, 'Error' => 'Page not found.'], -1, []],
            'an unknown status stays a server fault' => [['Status' => 2, 'Error' => 'boom'], 1, []],
            'a malformed result is a server fault' => [[], 1, []],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('map')]
    public function testTheDomainResultBecomesTheStandardVocabulary(array $domain, int $status, array $payload): void
    {
        $r = $this->wrapper($domain)->create_survey(7, 'kingdom', 1, 'x');
        $this->assertSame($status, $r['Status']);
        foreach ($payload as $k => $v) {
            $this->assertSame($v, $r[$k]);
        }
        $this->assertSame($status, $this->wrapper($domain)->delete_survey(7, 1)['Status']);
    }
}
