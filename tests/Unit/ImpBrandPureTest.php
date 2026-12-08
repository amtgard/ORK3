<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Pure (DB-free) Brand Guidelines statics: hashtag and URL cleaning, the
 * default account links and the colour facts shared with ImpBrandCore.
 */
final class ImpBrandPureTest extends TestCase
{
    public function testCleanHashtag(): void
    {
        $this->assertSame('AmbientForest', ImpBrand::cleanHashtag('#AmbientForest'));
        $this->assertSame('Amtgard_2026', ImpBrand::cleanHashtag('  Amtgard_2026 '));
        $this->assertSame(str_repeat('a', 60), ImpBrand::cleanHashtag(str_repeat('a', 60)));
        foreach (['two words', 'bang!', str_repeat('a', 61), 'ñandú', '', '#', '##double'] as $bad) {
            $this->assertNull(ImpBrand::cleanHashtag($bad), $bad);
        }
    }

    public function testCleanUrlRefusesHttpWhenHttpsOnlyAndAnyMarkup(): void
    {
        $this->assertSame('', ImpBrand::cleanUrl('http://example.org', true));
        $this->assertSame('http://example.org', ImpBrand::cleanUrl('http://example.org', false));
        $this->assertSame('', ImpBrand::cleanUrl('https://example.org/"><script>', true));
        $this->assertSame('', ImpBrand::cleanUrl("https://example.org/it's", true));
        $this->assertSame('', ImpBrand::cleanUrl('https://example.org/a`b', true));
        $this->assertSame('', ImpBrand::cleanUrl('https://example.org/a b', true));
        $this->assertSame('', ImpBrand::cleanUrl('javascript:alert(1)', false));
        $this->assertSame('', ImpBrand::cleanUrl('ftp://example.org', false));
        $this->assertSame('', ImpBrand::cleanUrl('', false));
        $this->assertSame('https://example.org/a', ImpBrand::cleanUrl(' https://example.org/a ', true));
    }

    public function testCleanUrlCapsAt255(): void
    {
        $base = 'https://example.org/';
        $ok = $base . str_repeat('a', 255 - strlen($base));
        $this->assertSame($ok, ImpBrand::cleanUrl($ok, true));
        $this->assertSame('', ImpBrand::cleanUrl($ok . 'a', true));
    }

    public function testDefaultHandleUrl(): void
    {
        $this->assertSame('https://www.facebook.com/ambientforest', ImpBrand::defaultHandleUrl('facebook', 'ambientforest'));
        $this->assertSame('https://www.instagram.com/ambient.forest', ImpBrand::defaultHandleUrl('instagram', '@ambient.forest'));
        $this->assertSame('https://www.tiktok.com/@af', ImpBrand::defaultHandleUrl('tiktok', 'af'));
        $this->assertSame('https://x.com/af', ImpBrand::defaultHandleUrl('x', 'af'));
        $this->assertSame('https://www.youtube.com/@af', ImpBrand::defaultHandleUrl('youtube', 'af'));
        $this->assertSame('https://bsky.app/profile/af.bsky.social', ImpBrand::defaultHandleUrl('bluesky', 'af.bsky.social'));
        $this->assertSame('https://www.threads.net/@af', ImpBrand::defaultHandleUrl('threads', 'af'));
        $this->assertSame('', ImpBrand::defaultHandleUrl('discord', 'af'));
        $this->assertSame('', ImpBrand::defaultHandleUrl('myspace', 'af'));
        $this->assertSame('', ImpBrand::defaultHandleUrl('instagram', ''));
        $this->assertSame('', ImpBrand::defaultHandleUrl('instagram', 'bad handle'));
    }

    public function testColorFactsMatchTheSharedFixture(): void
    {
        $rows = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/imp-brand-colors.json'), true);
        $this->assertIsArray($rows);
        $this->assertGreaterThanOrEqual(12, count($rows));
        $sawHard = false;
        foreach ($rows as $row) {
            $facts = ImpBrand::colorFacts($row['hex']);
            $rgb = $facts['rgb'];
            unset($facts['rgb']);
            $this->assertSame(
                ['text' => $row['text'], 'contrast' => (float) $row['contrast'], 'metal' => $row['metal'], 'hard' => $row['hard']],
                $facts,
                $row['hex']
            );
            $this->assertSame(
                [hexdec(substr($row['hex'], 1, 2)), hexdec(substr($row['hex'], 3, 2)), hexdec(substr($row['hex'], 5, 2))],
                $rgb
            );
            $sawHard = $sawHard || $row['hard'];
        }
        $this->assertTrue($sawHard, 'the fixture holds at least one hard colour');
    }

    public function testColorFactsAcceptsUpperCase(): void
    {
        $this->assertSame(ImpBrand::colorFacts('#5e2d79'), ImpBrand::colorFacts('#5E2D79'));
    }

    public function testConstants(): void
    {
        $this->assertSame(1, ImpBrand::CONTRACT);
        $this->assertSame('#14285a', ImpBrand::FLOOR_HEX);
        $this->assertCount(34, ImpBrand::FONT_KEYS);
        $this->assertSame('open-sans', ImpBrand::FONT_KEYS[0]);
        $this->assertCount(15, ImpBrand::ELEMENTS);
        $this->assertSame(['palette', 'fill', 'font_title', 'font_body', 'taglines', 'primary_mark'], ImpBrand::RESETTABLE);
        $this->assertSame(['none' => 0.0, 'small' => 0.10, 'medium' => 0.20, 'large' => 0.33], ImpBrand::CLEAR_SPACE);
        $this->assertCount(4, ImpBrand::STARTER_RULES);
        $this->assertFalse(defined('ImpBrand::SUITE_MODULE'), 'Plan Ruling P2: no SUITE_MODULE yet');
    }
}
