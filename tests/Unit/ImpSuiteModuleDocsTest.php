<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP suite module guides: the Planner, Print Studio, Press Kit and Brand
 * help files resolve as their own help topics with the right titles, state
 * the rules each module owns, carry no markup Parsedown's safe mode would
 * have to strip, and end with the line pointing at the suite overview.
 */
final class ImpSuiteModuleDocsTest extends TestCase
{
    private const KEYS = ['planner', 'print', 'press', 'brand'];

    private static function md(string $key): string
    {
        return (string) file_get_contents(DIR_BASENAME . 'docs/imp-' . $key . '-guide.md');
    }

    public function testEveryModuleGuideResolvesWithItsTitle(): void
    {
        foreach (['planner' => 'Help with Planner', 'print' => 'Help with Flyers', 'press' => 'Help with Press', 'brand' => 'Help with Brand'] as $key => $title) {
            $d = ImpSuite::helpDoc($key);
            $this->assertNotNull($d, $key);
            $this->assertSame($title, $d['title']);
            $this->assertSame($key, ImpSuite::helpKeyFor($key));
        }
    }

    public function testGuidesStateTheRulesTheyOwn(): void
    {
        $this->assertStringContainsString('never needs your account password', self::md('planner'));
        $this->assertStringContainsString('Photo: ', self::md('print'));
        $this->assertStringContainsString('Press Use', self::md('press'));
        foreach (self::KEYS as $k) {
            $this->assertStringNotContainsString('<script', self::md($k));
        }
    }

    public function testEachGuideCoversTheSpecificsItsInterfaceNames(): void
    {
        $want = [
            'planner' => ['in-app', 'The ORK never posts by itself', 'Connecting a channel', 'Post now', 'Mark posted', 'calendar link', 'Private'],
            'print'   => ['At home or the office', 'At a print shop', 'Test this code', 'Ready to print?', 'Photos may never show anyone under 18.'],
            'press'   => ['Public', 'Players', 'Marketing team', 'Download with credit on it', 'Stop news media using it'],
            'brand'   => ['your own value wins; nothing is ever forced on you', 'Public brand page', 'This is not a photograph of people.'],
        ];
        foreach ($want as $k => $strings) {
            $md = self::md($k);
            foreach ($strings as $s) {
                $this->assertStringContainsString($s, $md, $k . ': ' . $s);
            }
        }
    }

    public function testEachGuideHasTheSectionsEveryGuideOwes(): void
    {
        foreach (self::KEYS as $k) {
            $md = self::md($k);
            $this->assertMatchesRegularExpression('/^# /m', $md, $k . ': a top heading');
            $this->assertMatchesRegularExpression('/^## What officers can do/m', $md, $k . ': officers section');
            $this->assertMatchesRegularExpression('/^## Photos, credit and removed photos/m', $md, $k . ': photos section');
        }
    }

    public function testEachGuideEndsWithTheOverviewLine(): void
    {
        foreach (self::KEYS as $k) {
            $lines = preg_split('/\R/', rtrim(self::md($k)));
            $this->assertStringContainsString('who can do what and how to turn Marketing on', (string) end($lines), $k);
        }
    }
}
