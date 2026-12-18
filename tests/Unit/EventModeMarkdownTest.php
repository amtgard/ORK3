<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class EventModeMarkdownTest extends TestCase
{
    public function testScriptIsEscaped(): void
    {
        $html = ork_markdown_safe('<script>alert(1)</script>');
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;script', $html);
    }

    public function testImagesRemoved(): void
    {
        $this->assertStringNotContainsString('<img', ork_markdown_safe('![x](http://example.com/y.png)'));
    }

    public function testLinksOpenInNewTab(): void
    {
        $html = ork_markdown_safe('[a](https://example.com)');
        $this->assertStringContainsString('<a target="_blank" rel="noopener noreferrer" href="https://example.com">', $html);
    }

    public function testJavascriptLinkIsNeutralised(): void
    {
        // Parsedown safe mode keeps the anchor but percent-encodes the scheme, so it is inert.
        $html = ork_markdown_safe('[x](javascript:alert(1))');
        $this->assertStringNotContainsString('href="javascript:', $html);
    }

    public function testNewlineBecomesBr(): void
    {
        $this->assertStringContainsString('<br />', ork_markdown_safe("one\ntwo"));
    }
}
