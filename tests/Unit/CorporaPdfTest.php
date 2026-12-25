<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../system/lib/ork3/class.CorporaOutline.php';
require_once __DIR__ . '/../../system/lib/CorporaPdf.php';

/** The downloadable corpora. Text is compressed and subset, so these read its structure. */
class CorporaPdfTest extends TestCase
{
    private const ABOUT = ['kingdom' => 'Test Kingdom', 'label' => 'v1', 'notes' => ['As of today'], 'draft' => false, 'crest' => null];

    private function pdf(string $source): string
    {
        $pdf = CorporaPdf::render(CorporaOutline::parse($source)['nodes'], self::ABOUT);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        return $pdf;
    }

    private function pages(string $pdf): int
    {
        preg_match_all('~/Type /Page\b(?!s)~', $pdf, $m);
        return count($m[0]);
    }

    public function testArticlesAndSectionsAreBookmarkedAndCitationsAreLinked(): void
    {
        $pdf = $this->pdf("Article I: Members\nSection 1: Joining\n1. Sign up, as I.2.1 says.\nSection 2: Leaving\n1. Tell us.\nArticle II: (Odd) \\ names\nSection 1: One\n1. Text.");
        $this->assertSame(3, $this->pages($pdf), 'cover, contents, text');
        foreach (['Article I: Members', 'Section 2: Leaving', 'Article II: \\(Odd\\) \\\\ names'] as $title) {
            $this->assertStringContainsString('/Title (' . $title . ')', $pdf);
        }
        // Six contents lines and the one citation in the text.
        $this->assertSame(6, substr_count($pdf, '/Subtype /Link'));
    }

    public function testLongTextAndTablesRunOverPages(): void
    {
        $long = trim(str_repeat('word ', 2500));
        $pdf  = $this->pdf("Article I: Long\nSection 1: Table\n1. " . $long . "\n| A | B |\n|---|---|\n| " . $long . " | x |\n| 1 | 2 |\n2. https://example.org/" . str_repeat('a', 900));
        $this->assertGreaterThan(7, $this->pages($pdf));
        $this->assertLessThan(16, $this->pages($pdf));
    }

    public function testNothingIsWrittenBesideTheFonts(): void
    {
        $before = scandir(__DIR__ . '/../../system/lib/tfpdf/font/unifont');
        $this->pdf("Article I: A\nSection 1: B\n1. Łódź → ★ “x”");
        $this->assertSame($before, scandir(__DIR__ . '/../../system/lib/tfpdf/font/unifont'));
    }

    public function testAnOutlineWithNoArticlesStillPrints(): void
    {
        $node = ['cite' => '1', 'marker' => '1', 'style' => 'num', 'depth' => 2, 'kind' => 'item', 'text' => 'Only this.'];
        $this->assertSame(2, $this->pages(CorporaPdf::render([$node], self::ABOUT)));
    }
}
