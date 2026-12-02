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
}
