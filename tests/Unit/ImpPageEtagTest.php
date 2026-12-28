<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/imp_page.php';

/** ImpPage's ETag helpers behind every Marketing file route (Imp/file, ImpPress/photo, ...). */
final class ImpPageEtagTest extends TestCase
{
    private object $page;

    protected function setUp(): void
    {
        $this->page = new class () {
            use ImpPage;

            public function tag(string $path, string $extra = ''): string
            {
                return $this->fileEtag($path, $extra);
            }

            public function has(string $etag): bool
            {
                return $this->browserHas($etag);
            }
        };
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_IF_NONE_MATCH']);
    }

    public function testTheTagFollowsTheFileAndWhatWasBuiltFromIt(): void
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'impetag');
        try {
            file_put_contents($f, 'one');
            $a = $this->page->tag($f);
            $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $a);
            $this->assertSame($a, $this->page->tag($f));
            $this->assertNotSame($a, $this->page->tag($f, 'new credit line'));
            $this->assertStringNotContainsString(basename($f), $a, 'the stored name never leaks');
            file_put_contents($f, 'longer');
            clearstatcache();
            $this->assertNotSame($a, $this->page->tag($f));
        } finally {
            unlink($f);
        }
    }

    public function testBrowserHas(): void
    {
        $this->assertFalse($this->page->has('"a"'), 'no header');
        foreach (['"a"' => true, 'W/"a"' => true, '"b", W/"a"' => true, '"b"' => false, 'a' => false, '' => false, '*' => false] as $sent => $expect) {
            $_SERVER['HTTP_IF_NONE_MATCH'] = (string) $sent;
            $this->assertSame($expect, $this->page->has('"a"'), (string) $sent);
        }
    }
}
