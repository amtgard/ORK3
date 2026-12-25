<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Press Kit pure text rules (ImpPressText): word counts, slugs and download
 * names, plain-text bodies, the release as plain text, and the live / blocked
 * item predicates. No DB.
 */
final class ImpPressPureTest extends TestCase
{
    public function testConstants(): void
    {
        $this->assertSame(40, ImpPressText::CAPTION_MAX_WORDS);
        $this->assertSame(160, ImpPressText::TITLE_MAX);
        $this->assertSame(240, ImpPressText::SUMMARY_MAX);
        $this->assertSame(
            'Amtgard is a live-action roleplaying and battle game, founded in 1983, in which players fight with safely padded weapons, play fantasy classes, and practice arts, crafts and service to their community.',
            ImpPressText::AMTGARD_SENTENCE
        );
    }

    public function testWordCount(): void
    {
        $this->assertSame(0, ImpPressText::wordCount(''));
        $this->assertSame(0, ImpPressText::wordCount("   \n\t "));
        $this->assertSame(2, ImpPressText::wordCount('  two   words '));
        $this->assertSame(2, ImpPressText::wordCount("  two\n words "));
        $this->assertSame(3, ImpPressText::wordCount("one\n\ntwo\tthree"));
        $this->assertSame(3, ImpPressText::wordCount('Ñandú café señor'));
    }

    public function testSlug(): void
    {
        $this->assertSame('file', ImpPressText::slug('!!!'));
        $this->assertSame('file', ImpPressText::slug(''));
        $this->assertSame('cafe-nandu-strasse', ImpPressText::slug('Café Ñandú Straße'));
        $this->assertSame('a-b-c', ImpPressText::slug('  A & B -- C!! '));
        $this->assertSame('fact-sheet-2026', ImpPressText::slug('Fact Sheet (2026)'));
        $this->assertSame(str_repeat('a', 60), ImpPressText::slug(str_repeat('a', 80)));
        $this->assertSame('abc', ImpPressText::slug('abc-def', 4));            // no trailing dash after the cap
        $this->assertSame('ab', ImpPressText::slug('ab cd', 2));
    }

    public function testDownloadNames(): void
    {
        $this->assertSame('barony-of-ambient-forest-fact-sheet-v2.pdf', ImpPressText::downloadName('Barony of Ambient Forest', 'Fact Sheet', 2, 'pdf'));
        $this->assertSame('ambient-forest-shield-wall-photo-by-jo-smith-hires.jpg', ImpPressText::photoDownloadName('Ambient Forest', 'Shield wall', 'Jo Smith', 'hires'));
        $this->assertSame('ambient-forest-shield-wall-web.jpg', ImpPressText::photoDownloadName('Ambient Forest', 'Shield wall', '', 'web'));
        $this->assertSame('ambient-forest-shield-wall-web.jpg', ImpPressText::photoDownloadName('Ambient Forest', 'Shield wall', '   ', 'web'));
        $this->assertSame('file', ImpPressText::slug('!!!'));
        $this->assertSame('kingdom-logo-v1.png', ImpPressText::downloadName('Kingdom', 'Logo', 1, '.PNG'));
    }

    public function testParagraphs(): void
    {
        $this->assertSame([], ImpPressText::paragraphs(''));
        $this->assertSame(['One', "Two\nlines", 'Three'], ImpPressText::paragraphs("One\r\n\r\nTwo\nlines\n \n\n\nThree\n"));
    }

    public function testDateHuman(): void
    {
        $this->assertSame('December 7, 2026', ImpPressText::dateHuman('2026-12-07'));
        $this->assertSame('February 29, 2028', ImpPressText::dateHuman('2028-02-29'));
        foreach (['', '2026-02-30', '2026-13-01', '12/07/2026', '2026-12-07 10:00:00', 'x'] as $bad) {
            $this->assertSame('', ImpPressText::dateHuman($bad), $bad);
        }
    }

    public function testDecodeBody(): void
    {
        $this->assertSame([], ImpPressText::decodeBody(''));
        $this->assertSame([], ImpPressText::decodeBody('{not json'));
        $this->assertSame([], ImpPressText::decodeBody('"a string"'));
        $this->assertSame(['body' => 'x'], ImpPressText::decodeBody('{"body":"x"}'));
    }

    public function testNormalizeBodyHasNoAboutTypeAndCapsAPhotoCaptionAt40Words(): void
    {
        $r = ImpPressText::normalizeBody('about', ['one' => 'x', 'short' => 'y', 'long' => 'z']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('Unknown item type.', $r['Error']);
        $this->assertSame(1, ImpPressText::normalizeBody('bogus', [])['Status']);

        $forty = implode(' ', array_fill(0, 40, 'word'));
        $ok = ImpPressText::normalizeBody('photo', ['caption' => "  $forty \r\n"]);
        $this->assertSame(0, $ok['Status']);
        $this->assertSame(['caption' => $forty], $ok['Body']);
        $this->assertSame([], $ok['Warnings']);

        $r = ImpPressText::normalizeBody('photo', ['caption' => $forty . ' more']);
        $this->assertSame(1, $r['Status']);
        $this->assertStringContainsString('40 words', $r['Error']);
        $this->assertSame(1, ImpPressText::normalizeBody('photo', ['caption' => '   '])['Status']);
        $this->assertSame(1, ImpPressText::normalizeBody('photo', ['caption' => str_repeat('a', 601)])['Status']);
    }

    public function testNormalizeStatementAndFactsheet(): void
    {
        $r = ImpPressText::normalizeBody('statement', ['body' => " We are sad.\r\n\r\nMore. "]);
        $this->assertSame(0, $r['Status']);
        $this->assertSame(['body' => "We are sad.\n\nMore."], $r['Body']);
        $this->assertSame(1, ImpPressText::normalizeBody('statement', ['body' => ''])['Status']);
        $this->assertSame(1, ImpPressText::normalizeBody('statement', ['body' => str_repeat('a', 4001)])['Status']);
        $this->assertSame(0, ImpPressText::normalizeBody('statement', ['body' => str_repeat('é', 4000)])['Status']);

        // facts in posted input are ignored (only approveFacts writes them)
        $f = ImpPressText::normalizeBody('factsheet', ['body' => 'Facts.', 'facts' => ['as_of' => '2026-01-01', 'lines' => [['key' => 'x', 'text' => 'forged']]]]);
        $this->assertSame(0, $f['Status']);
        $this->assertSame(['body' => 'Facts.', 'facts' => null], $f['Body']);
        $this->assertSame(0, ImpPressText::normalizeBody('factsheet', [])['Status']);
        $this->assertSame(1, ImpPressText::normalizeBody('factsheet', ['body' => str_repeat('a', 6001)])['Status']);
        // a non-string value never reaches the body
        $this->assertSame(['body' => '', 'facts' => null], ImpPressText::normalizeBody('factsheet', ['body' => ['x']])['Body']);
    }

    public function testNormalizeRelease(): void
    {
        $in = [
            'headline' => ' Ambient Forest hosts the spring war ',
            'subhead'  => 'Three days of battle',
            'city'     => 'Austin',
            'date'     => '2026-12-07',
            'body'     => "First.\r\n\r\nSecond.",
            'quotes'   => [['text' => ' Come play. ', 'who' => 'Jo Smith, Monarch'], ['text' => '', 'who' => ''], 'junk'],
        ];
        $r = ImpPressText::normalizeBody('release', $in);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame([
            'headline' => 'Ambient Forest hosts the spring war',
            'subhead'  => 'Three days of battle',
            'city'     => 'Austin',
            'date'     => '2026-12-07',
            'body'     => "First.\n\nSecond.",
            'quotes'   => [['text' => 'Come play.', 'who' => 'Jo Smith, Monarch']],
        ], $r['Body']);

        $bad = [
            ['headline' => ''],
            ['headline' => str_repeat('h', 161)],
            ['subhead' => str_repeat('s', 241)],
            ['city' => str_repeat('c', 81)],
            ['date' => ''],
            ['date' => '2026-02-30'],
            ['body' => ''],
            ['body' => str_repeat('b', 8001)],
            ['quotes' => array_fill(0, 4, ['text' => 'q', 'who' => 'w'])],
            ['quotes' => [['text' => str_repeat('q', 601), 'who' => 'w']]],
            ['quotes' => [['text' => 'q', 'who' => str_repeat('w', 161)]]],
            ['quotes' => [['text' => '', 'who' => 'Nobody said it']]],
        ];
        foreach ($bad as $i => $patch) {
            $r = ImpPressText::normalizeBody('release', array_merge($in, $patch));
            $this->assertSame(1, $r['Status'], "case $i");
            $this->assertNotSame('', $r['Error'], "case $i");
        }
    }

    public function testNormalizeBodyStripsControlCharactersButKeepsNewlines(): void
    {
        $r = ImpPressText::normalizeBody('statement', ['body' => "a\x00b\x07c\nd\te"]);
        $this->assertSame("abc\nd\te", $r['Body']['body']);
    }

    public function testDocumentAndGraphicHaveAnEmptyBody(): void
    {
        foreach (['document', 'graphic'] as $t) {
            $r = ImpPressText::normalizeBody($t, ['anything' => 'x']);
            $this->assertSame(0, $r['Status']);
            $this->assertSame([], $r['Body']);
        }
    }

    public function testReleasePlain(): void
    {
        $release = [
            'headline' => 'Ambient Forest hosts the spring war',
            'subhead'  => 'Three days of battle',
            'city'     => 'Austin',
            'date'     => '2026-12-07',
            'body'     => "First paragraph.\n\nSecond paragraph.",
            'quotes'   => [['text' => 'Come play.', 'who' => 'Jo Smith'], ['text' => 'Bring water.', 'who' => '']],
        ];
        $contact = ['Name' => 'Press Officer', 'Email' => 'press@example.org', 'Phone' => '555-0100'];
        $expected = "Ambient Forest hosts the spring war\n"
            . "Three days of battle\n"
            . "\n"
            . "AUSTIN — December 7, 2026 — First paragraph.\n"
            . "\n"
            . "Second paragraph.\n"
            . "\n"
            . "\"Come play.\" — Jo Smith\n"
            . "\n"
            . "\"Bring water.\"\n"
            . "\n"
            . "About\n"
            . "Ambient Forest is a park of Amtgard.\n"
            . "\n"
            . "Media contact: Press Officer, press@example.org, 555-0100\n"
            . "\n"
            . '###';
        $this->assertSame($expected, ImpPressText::releasePlain($release, 'Ambient Forest is a park of Amtgard.', $contact));

        // No subhead, city, quotes, about or contact; ### is still the last line.
        $bare = ImpPressText::releasePlain(['headline' => 'H', 'date' => '2026-12-07', 'body' => 'Only.'], '', []);
        $this->assertSame("H\n\nDecember 7, 2026 — Only.\n\n###", $bare);
        $noPhone = ImpPressText::releasePlain(['headline' => 'H', 'date' => '2026-12-07', 'body' => 'B'], '', ['Name' => 'N', 'Email' => 'e@x.org', 'Phone' => '']);
        $this->assertStringContainsString("Media contact: N, e@x.org\n\n###", $noPhone);
    }

    public function testEffectiveStateBranchesAndBoundaries(): void
    {
        $live = ['status' => 'live', 'publish_at' => null, 'show_until' => '2026-12-07'];
        $this->assertSame('live', ImpPressText::effectiveState($live, '2026-12-07', '2026-12-07 09:00:00'));        // show_until = today is still live
        $this->assertSame('expired', ImpPressText::effectiveState($live, '2026-12-08', '2026-12-08 09:00:00'));
        $this->assertSame('scheduled', ImpPressText::effectiveState(['status' => 'live', 'publish_at' => '2026-12-09 08:00:00', 'show_until' => null], '2026-12-07', '2026-12-07 09:00:00'));
        foreach (['deleted', 'archived', 'draft'] as $s) {
            $this->assertSame($s, ImpPressText::effectiveState(['status' => $s, 'publish_at' => null, 'show_until' => null], '2026-12-07', '2026-12-07 09:00:00'));
        }
        // publish_at = now is live
        $this->assertSame('live', ImpPressText::effectiveState(['status' => 'live', 'publish_at' => '2026-12-07 09:00:00', 'show_until' => null], '2026-12-07', '2026-12-07 09:00:00'));
        // '' and missing keys read as "not set"
        $this->assertSame('live', ImpPressText::effectiveState(['status' => 'live', 'publish_at' => '', 'show_until' => ''], '2026-12-07', '2026-12-07 09:00:00'));
        $this->assertSame('live', ImpPressText::effectiveState(['status' => 'live'], '2026-12-07', '2026-12-07 09:00:00'));
        // expired wins over scheduled
        $this->assertSame('expired', ImpPressText::effectiveState(['status' => 'live', 'publish_at' => '2026-12-09 08:00:00', 'show_until' => '2026-12-01'], '2026-12-07', '2026-12-07 09:00:00'));
        // an unknown status is never live
        $this->assertSame('draft', ImpPressText::effectiveState(['status' => 'weird'], '2026-12-07', '2026-12-07 09:00:00'));
    }

    public function testSqlLiveAndSqlUnblockedUseTheGivenAlias(): void
    {
        $this->assertStringContainsString("x.status = 'live'", ImpPressText::sqlLive('x'));
        $this->assertStringContainsString('imp_photo_press', ImpPressText::sqlUnblocked('x'));
        $this->assertSame(
            "i.status = 'live' AND (i.publish_at IS NULL OR i.publish_at <= UTC_TIMESTAMP()) AND (i.show_until IS NULL OR i.show_until >= '" . date('Y-m-d') . "')",
            ImpPressText::sqlLive()
        );
        $u = ImpPressText::sqlUnblocked('it');
        $this->assertStringContainsString('it.imp_photo_id', $u);
        $this->assertStringContainsString('it.imp_press_item_id', $u);
        $this->assertStringContainsString('it.current_version', $u);
        $this->assertStringContainsString(DB_PREFIX . 'imp_press_version_photo', $u);
        $this->assertStringNotContainsString(' i.', $u);
        // a hostile alias cannot inject SQL
        $this->assertStringNotContainsString(';', ImpPressText::sqlLive('i; DROP TABLE x'));
        $this->assertStringContainsString('ab.imp_press_item_id', ImpPressText::sqlUnblocked('a b'));
        $this->assertStringContainsString("i.status = 'live'", ImpPressText::sqlLive(''));
    }
    public function testQuotableRoundsDownToANumberAPersonWouldSay(): void
    {
        $cases = [
            [0, 'fewer than 10'], [9, 'fewer than 10'], [10, 'about 10'], [11, 'more than 10'], [47, 'more than 40'],
            [99, 'more than 90'], [100, 'more than 50'], [350, 'more than 300'], [351, 'more than 350'],
            [999, 'more than 950'], [1000, 'more than 900'], [1234, 'more than 1,200'], [12345, 'more than 12,000'],
            [-3, 'fewer than 10'],
        ];
        foreach ($cases as [$n, $s]) {
            $this->assertSame($s, ImpPressText::quotable($n), (string) $n);
        }
    }

    public function testFactLinesPerKindDropMissingAndZeroAndEndWithFounded(): void
    {
        $counts = ['parks' => 23, 'players' => 351, 'parkdays' => 7, 'events' => 47];
        $this->assertSame([
            ['key' => 'parks', 'text' => 'more than 20 parks'],
            ['key' => 'players', 'text' => 'more than 350 players in the last 12 months'],
            ['key' => 'parkdays', 'text' => '7 park days every week'],
            ['key' => 'events', 'text' => 'more than 40 events in the last 12 months'],
            ['key' => 'founded', 'text' => 'Amtgard was founded in 1983'],
        ], ImpPressText::factLines($counts, 'kingdom'));

        // A park has no parks line; one park day reads in the singular; zero and missing keys make no line.
        $this->assertSame([
            ['key' => 'players', 'text' => 'more than 40 players in the last 12 months'],
            ['key' => 'parkdays', 'text' => '1 park day every week'],
            ['key' => 'founded', 'text' => 'Amtgard was founded in 1983'],
        ], ImpPressText::factLines(['parks' => 1, 'players' => 47, 'parkdays' => 1, 'events' => 0], 'park'));

        // Exact park days below 10 and at 10 or more.
        $this->assertSame('12 park days every week', ImpPressText::factLines(['parkdays' => 12], 'kingdom')[0]['text']);

        // Amtgard: parks and players only.
        $this->assertSame(
            ['parks', 'players', 'founded'],
            array_column(ImpPressText::factLines(['parks' => 600, 'players' => 12345, 'parkdays' => 900, 'events' => 400], 'amtgard'), 'key')
        );

        // Nothing counted still leaves the founded line, last.
        $this->assertSame([['key' => 'founded', 'text' => 'Amtgard was founded in 1983']], ImpPressText::factLines([], 'park'));
        $this->assertSame([['key' => 'founded', 'text' => 'Amtgard was founded in 1983']], ImpPressText::factLines(['players' => -4, 'events' => '0'], 'kingdom'));
        // An unknown kind reads as a park.
        $this->assertSame(['founded'], array_column(ImpPressText::factLines(['parks' => 50], 'nonsense'), 'key'));
    }

    public function testReleaseEmailUsesTheHeadlineAndAddsThePressLink(): void
    {
        $plain = "Big News\n\nBODY\n\n###";
        $this->assertSame(
            ['Subject' => 'Big News', 'Body' => $plain . "\n\nPress kit: https://ork.example/ImpPress/kit/k12"],
            ImpPressText::releaseEmail(['headline' => '  Big News '], $plain, 'https://ork.example/ImpPress/kit/k12')
        );
        $this->assertSame(['Subject' => 'Big News', 'Body' => $plain], ImpPressText::releaseEmail(['headline' => 'Big News'], $plain, ''));
        $this->assertSame(['Subject' => 'Big News', 'Body' => $plain], ImpPressText::releaseEmail(['headline' => 'Big News'], $plain, '   '));
        // A subject is one line.
        $this->assertSame('Line one line two', ImpPressText::releaseEmail(['headline' => "Line one\r\nline two"], 'x', '')['Subject']);
        $this->assertSame('', ImpPressText::releaseEmail([], 'x', '')['Subject']);

        // The whole round trip with releasePlain: the link follows the "###" line.
        $body = ImpPressText::releaseEmail(['headline' => 'H'], ImpPressText::releasePlain(['headline' => 'H', 'body' => 'P'], '', []), 'u')['Body'];
        $this->assertStringEndsWith("###\n\nPress kit: u", $body);
    }
}
