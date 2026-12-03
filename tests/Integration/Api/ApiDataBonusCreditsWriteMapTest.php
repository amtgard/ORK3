<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * W-22: the status map of the bonus-credit write wrappers (P3-06). BonusCredit answers 1 = bad request and 3 = not
 * authorized; `ApiDataBonusCredits::write_code` turns a refusal into the standard flat vocabulary. The drift test reads
 * every refusal text BonusCredit writes, so a new or reworded message fails here instead of turning into a silent 500
 * (or a 409 into a 422).
 */
final class ApiDataBonusCreditsWriteMapTest extends TestCase
{
    /** Status-1 texts of BonusCredit methods no route calls (the survey source paths stay internal, catalog section 18). */
    private const NOT_ROUTED = [
        'A source credit belongs to a Kingdom or to Amtgard.',
        'Could not find a free name for the credit.',
        'Credit category not found.',
        'The player has no home Kingdom.',
        'The player\'s Kingdom has not adopted this Amtgard-wide credit.',
        'The player\'s Kingdom does not accept bonus credits from other Kingdoms.',
        'That date is not usable.',
        'The player already holds this credit.',
    ];

    public function testNotAuthorizedIsAlways403AndFaultsAre500(): void
    {
        $this->assertSame([5, null], ApiDataBonusCredits::write_code(3, 'Only Kingdom officers with CREATE authority can set up credits.'));
        $this->assertSame([5, null], ApiDataBonusCredits::write_code(3, 'This player is a Legend and can no longer be changed this way.'));
        $this->assertSame([1, null], ApiDataBonusCredits::write_code(1, 'Could not save the credit.'));
        $this->assertSame([1, null], ApiDataBonusCredits::write_code(1, 'Something new.'), 'an unknown text is a server fault');
        $this->assertSame([1, null], ApiDataBonusCredits::write_code(2, 'Choose what the credit is for.'), 'only 1 and 3 are the domain\'s refusals');
        $this->assertSame([1, null], ApiDataBonusCredits::write_code(1, 'Bad credit source.'), 'the wrapper never sends a source');
    }

    public function testOverridesWinForTheirCall(): void
    {
        $this->assertSame([-1, null], ApiDataBonusCredits::write_code(1, 'That Kingdom does not exist.'));
        $this->assertSame([4, 'body.scope_id'], ApiDataBonusCredits::write_code(1, 'That Kingdom does not exist.', ['That Kingdom does not exist.' => [4, 'body.scope_id']]));
        $this->assertSame([4, 'body.player_id'], ApiDataBonusCredits::write_code(1, 'Player not found.', ['Player not found.' => [4, 'body.player_id']]));
    }

    public function testRunTimeTexts(): void
    {
        $cases = [
            'Sir Test already has the full 2 credits for “Once”.' => [3, null],
            'Default credits must be between 0.25 and 10, in quarters.' => [4, 'body.default_credits'],
            'Credits must be between 0.25 and 1.5, in quarters.' => [4, 'body.credits'],
            'A single grant of “Repeat” can be at most 1.' => [4, 'body.credits'],
            'Sir Test has 1 of 2 for “Once” already; only 1 left to give.' => [4, 'body.credits'],
            'Sir Test has 1 of 2 for “Once” in other grants; this one can be at most 1.' => [4, 'body.credits'],
        ];
        foreach ($cases as $text => $code) {
            $this->assertSame($code, ApiDataBonusCredits::write_code(1, $text), $text);
        }
    }

    public function testEveryBonusCreditRefusalIsClassified(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/system/lib/ork3/class.BonusCredit.php');
        $q = '\'((?:[^\'\\\\]|\\\\.)*)\'';
        $unq = static fn (array $m): array => array_map(static fn (string $t): string => str_replace("\\'", "'", $t), $m);
        preg_match_all('/->fail\(\s*' . $q . '\s*\)/', $src, $literal);
        $texts = array_values(array_unique($unq($literal[1])));
        $this->assertGreaterThan(30, count($texts), 'the scan found the messages');
        foreach ($texts as $text) {
            if (str_starts_with($text, 'Could not ') || in_array($text, self::NOT_ROUTED, true)) {
                continue;
            }
            $this->assertArrayHasKey($text, ApiDataBonusCredits::WRITE_TEXTS, "BonusCredit message not classified (add it to ApiDataBonusCredits::WRITE_TEXTS): $text");
            $this->assertSame(ApiDataBonusCredits::WRITE_TEXTS[$text], ApiDataBonusCredits::write_code(1, $text), $text);
        }
        foreach (array_keys(ApiDataBonusCredits::WRITE_TEXTS) as $text) {
            $this->assertContains($text, $texts, "WRITE_TEXTS names a text BonusCredit no longer writes: $text");
        }
        // Texts built at run time: each `->fail(` whose argument is not a single literal must match one pattern. The
        // scan counts them, so a new one fails here until it is classified.
        preg_match_all('/->fail\((?!\s*' . $q . '\s*\))/', $src, $dynamic);
        $this->assertCount(6, $dynamic[0], 'a run-time BonusCredit message was added or removed: classify it in WRITE_PATTERNS and testRunTimeTexts');
    }
}
