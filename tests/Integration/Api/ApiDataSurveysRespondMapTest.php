<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * W-19.1: the status map of the respondent wrappers (P3-06). SurveyResponse answers 1 = bad request (with a `Reason` for
 * an ineligible caller) and 3 = not authorized; `ApiDataSurveys::respond_code` turns a refusal into the standard flat
 * vocabulary. The drift test reads every refusal text SurveyResponse writes, so a new or reworded message fails here
 * instead of turning into a 500 (or a 409 into a 422) unnoticed.
 */
final class ApiDataSurveysRespondMapTest extends TestCase
{
    public function testAnIneligibleCallersReasonDecides(): void
    {
        foreach (['closed', 'not_open_yet', 'completed'] as $reason) {
            $this->assertSame(3, ApiDataSurveys::respond_code('This survey is not available to you.', $reason), $reason);
        }
        foreach (['scope', 'inactive', 'event_attendance', 'recent_attendance', 'tenure', 'banned'] as $reason) {
            $this->assertSame(5, ApiDataSurveys::respond_code('This survey is closed.', $reason), $reason);
        }
    }

    public function testTextsWithoutAReason(): void
    {
        $this->assertSame(3, ApiDataSurveys::respond_code('You have already completed this survey.', null), 'the participation lock is the duplicate guard: 409');
        $this->assertSame(-1, ApiDataSurveys::respond_code('Survey not found.', null));
        $this->assertSame(4, ApiDataSurveys::respond_code('Some answers need attention.', null));
        $this->assertSame(1, ApiDataSurveys::respond_code('Your response could not be saved.', null));
        $this->assertSame(1, ApiDataSurveys::respond_code('Something new.', null), 'an unknown text is a server fault');
    }

    public function testEveryRespondentDomainMessageIsClassified(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/system/lib/ork3/class.SurveyResponse.php');
        $q = '\'((?:[^\'\\\\]|\\\\.)*)\'';
        preg_match_all('/\'Error\'\s*=>\s*' . $q . '/', $src, $a);
        preg_match_all('/->rollback\(\s*' . $q . '/', $src, $b);
        preg_match('/function reasonMessage\(.*?\n    \}/s', $src, $fn);
        preg_match_all('/return\s+' . $q . ';/', $fn[0] ?? '', $c);
        $literals = array_values(array_unique(array_filter(
            array_map(static fn (string $t): string => str_replace("\\'", "'", $t), array_merge($a[1], $b[1], $c[1])),
            static fn (string $t): bool => $t !== ''
        )));
        $this->assertGreaterThan(12, count($literals), 'the scan found the messages');
        foreach ($literals as $lit) {
            $this->assertArrayHasKey($lit, ApiDataSurveys::RESPOND_TEXTS, "SurveyResponse message not classified (add it to ApiDataSurveys::RESPOND_TEXTS): $lit");
            $this->assertSame(ApiDataSurveys::RESPOND_TEXTS[$lit], ApiDataSurveys::respond_code($lit, null), $lit);
        }
        // The state texts are 409, the audience texts 403 (reasonMessage is the source of both).
        $this->assertSame(3, ApiDataSurveys::RESPOND_TEXTS['This survey is closed.']);
        $this->assertSame(5, ApiDataSurveys::RESPOND_TEXTS['This survey is open to players who have been playing longer.']);
    }

    /** W-19.2: every SurveyCredit refusal text is classified; "Could not ..." texts are server faults. */
    public function testEveryCreditDomainMessageIsClassified(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/system/lib/ork3/class.SurveyCredit.php');
        $q = '\'((?:[^\'\\\\]|\\\\.)*)\'';
        $unq = static fn (array $m): array => array_map(static fn (string $t): string => str_replace("\\'", "'", $t), $m);
        preg_match_all('/->fail\(\s*' . $q . '\s*\)/', $src, $fails);
        preg_match_all('/->denied\(\s*' . $q . '\s*\)/', $src, $denied);
        preg_match('/function enableProblem\(.*?\n    \}/s', $src, $fn);
        preg_match_all('/return\s+' . $q . ';/', $fn[0] ?? '', $problems);
        $failTexts = array_values(array_unique(array_merge($unq($fails[1]), array_filter($unq($problems[1]), static fn (string $t): bool => $t !== ''))));
        $this->assertGreaterThan(8, count($failTexts), 'the scan found the messages');
        foreach ($failTexts as $lit) {
            if (str_starts_with($lit, 'Could not ')) {
                $this->assertSame(1, ApiDataSurveys::credit_code(1, $lit), $lit);
                continue;
            }
            $this->assertArrayHasKey($lit, ApiDataSurveys::CREDIT_TEXTS, "SurveyCredit message not classified (add it to ApiDataSurveys::CREDIT_TEXTS): $lit");
            $this->assertSame(ApiDataSurveys::CREDIT_TEXTS[$lit], ApiDataSurveys::credit_code(1, $lit), $lit);
        }
        $this->assertNotEmpty($denied[1]);
        foreach ($unq($denied[1]) as $lit) {
            $this->assertSame(5, ApiDataSurveys::credit_code(3, $lit), $lit);
        }
        $this->assertSame(1, ApiDataSurveys::credit_code(1, 'That Kingdom does not exist.'), 'a category set-up fault is a 500');
        $this->assertSame(4, ApiDataSurveys::credit_code(1, 'That organization cannot give credits for this survey.'));
        $this->assertSame(-1, ApiDataSurveys::credit_code(1, 'Credits are not on for this organization.'));
    }
}
