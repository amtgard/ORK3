<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Text size is its own property: the heading level sets the document outline
 * (what search engines read), `size` sets how big it looks.
 */
final class CmsTextSizeTest extends TestCase
{
    private static function renderHeading(array $blockFields): string
    {
        ob_start();
        include __DIR__ . '/../../orkui/template/default/frontdoor/blocks/heading.tpl';
        return (string) ob_get_clean();
    }

    public function testSizeChangesTheLookButNotTheTag(): void
    {
        $html = self::renderHeading(['text' => 'Join', 'level' => 2, 'size' => 'sm']);

        $this->assertStringContainsString('<h2 class="fdb-heading fdb-heading-2 fdb-size-sm">', $html);
    }

    public function testBlocksSavedWithoutASizeKeepTheirLevelSize(): void
    {
        $html = self::renderHeading(['text' => 'Join', 'level' => 3]);

        $this->assertStringContainsString('<h3 class="fdb-heading fdb-heading-3">', $html);
    }

    public function testUnknownSizeIsIgnored(): void
    {
        $html = self::renderHeading(['text' => 'Join', 'size' => 'x" onclick="alert(1)']);

        $this->assertStringContainsString('<h2 class="fdb-heading fdb-heading-2">', $html);
    }

    public function testRichTextSizeSpanSurvivesSaving(): void
    {
        $html = '<p><span class="fdb-text-lg">Big words</span></p>';

        $this->assertSame($html, CmsSanitizer::Clean($html));
    }
}
