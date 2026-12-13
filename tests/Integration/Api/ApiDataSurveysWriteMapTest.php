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
            'could not save is a database fault (500)' => [['Status' => 1, 'Error' => 'Could not save the survey.'], 1, []],
            'could not create is a database fault (500)' => [['Status' => 1, 'Error' => 'Could not create the survey.'], 1, []],
            'could not copy is a database fault (500)' => [['Status' => 1, 'Error' => 'Could not copy the survey images.'], 1, []],
            'could not generate a link is a fault (500)' => [['Status' => 1, 'Error' => 'Could not generate a share link. Please try again.'], 1, []],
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

    /** Every state message the wrapper treats as a conflict is a 409, and a stored prefix still matches a longer sentence. */
    public function testEveryConflictPrefixIs409(): void
    {
        $prefixes = (new \ReflectionClassConstant(ApiDataSurveys::class, 'CONFLICT_PREFIXES'))->getValue();
        $this->assertNotEmpty($prefixes);
        foreach ($prefixes as $prefix) {
            $r = $this->wrapper(['Status' => 1, 'Error' => $prefix . ' and more.'])->delete_survey(7, 1);
            $this->assertSame(3, $r['Status'], $prefix);
        }
    }

    public function testACouldNotFailureIsLoggedAndIsA500NotA422(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'w18log');
        $old = ini_set('error_log', $log);
        try {
            $r = $this->wrapper(['Status' => 1, 'Error' => 'Could not save the survey.'])->delete_survey(7, 1);
        } finally {
            ini_set('error_log', (string) $old);
        }
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString('Could not save the survey.', (string) file_get_contents($log));
        @unlink($log);
    }

    /**
     * The Survey domain can only say what went wrong in text, so ApiDataSurveys::std() classifies by text. This pins every
     * literal `fail('...')` / `abort('...')` message of class.Survey.php to a class: a reworded or new message is not in the
     * table and fails here, instead of silently becoming a 422. (Messages built with a leading constant are covered by
     * testEveryConflictPrefixIs409; ones built from a variable have no literal to pin.)
     */
    public function testEveryDomainMessageIsClassified(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/system/lib/ork3/class.Survey.php');
        preg_match_all('/\$this->(?:fail|abort)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $src, $m);
        $literals = array_values(array_unique(array_map(static fn (string $t): string => str_replace("\\'", "'", $t), $m[1])));
        $this->assertGreaterThan(40, count($literals), 'the scan found the messages');
        $conflict = [
            'Scope is fixed once a survey has opened. Clone it to run it elsewhere.', 'Only a draft survey can be deleted. Archive this one instead.',
            'This survey has responses and cannot be deleted. Archive it instead.', 'The closing date has passed; change or clear it before opening.',
            'This survey has a bonus credit set up for its current org. Turn that off before moving it.',
            'This survey gives bonus credits, which need respondents to be able to choose Any ORK Data.', 'A survey needs at least one page.',
        ];
        $notFound = ['Survey not found.', 'Page not found.', 'Question not found.', 'Image not found.'];
        $invalid = [
            'Choose a valid scope for this survey.', 'Give the survey a title.', 'That image does not belong to this survey.', 'That is not a valid date and time.',
            'The kingdom audience list is not valid.', 'Minimum tenure must be between 0 and 1200 months.', 'Recent attendance must be between 0 and 120 months.',
            "Choose an event run by this survey's ", 'Choose who may see the results.', 'A park survey has no level below it to share results with.',
            'Choose when shared results open.', 'Accent colour must look like #rrggbb.', 'That org does not exist.', 'That is not a valid survey status.',
            'That is not a question type.', 'That page does not belong to this survey.', 'A question needs a prompt.', 'That option does not belong to this question.',
            'A yes/no question keeps exactly two options; the labels are editable.', 'A yes/no question cannot have an "other" option.',
            'A pairwise question cannot have an "other" option.', 'An option role is required.', 'Column value for "', 'This question needs at least ', 'This question type has no ',
            'No file was uploaded.', 'That image is too large (max 2 MB).', 'Only JPEG and PNG images are supported.', 'That image could not be read.',
            'That image has too many pixels (max ', 'Those question settings are not valid.', '“',
        ];
        $internal = static fn (string $t): bool => str_starts_with($t, 'Could not ');
        $table = [];
        foreach ($conflict as $t) {
            $table[$t] = 3;
        }
        foreach ($notFound as $t) {
            $table[$t] = -1;
        }
        foreach ($invalid as $t) {
            $table[$t] = 4;
        }
        foreach ($literals as $lit) {
            $want = $internal($lit) ? 1 : ($table[$lit] ?? null);
            $this->assertNotNull($want, "Survey domain message not classified (add it to ApiDataSurveys::CONFLICT_PREFIXES, or to this table as invalid): $lit");
            $got = $this->wrapper(['Status' => 1, 'Error' => $lit])->delete_survey(7, 1)['Status'];
            $this->assertSame($want, $got, $lit);
        }
    }
}
