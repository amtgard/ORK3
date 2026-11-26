<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use PHPUnit\Framework\TestCase;

/** F-27: tools/api-spec/check-rapidoc.sh compares the template comment, the integrity attribute and the vendored file. */
final class RapidocCheckTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    private string $tree;
    private string $dir;

    protected function setUp(): void
    {
        if (!is_file('/usr/bin/openssl') && trim((string) shell_exec('command -v openssl')) === '') {
            $this->markTestSkipped('needs openssl');
        }
        $this->tree = sys_get_temp_dir() . '/f27-rapidoc-' . bin2hex(random_bytes(5));
        $this->dir = $this->tree . '/orkui/template/revised-frontend';
        mkdir($this->dir . '/script/vendor', 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tree, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->tree);
    }

    private function check(): int
    {
        $p = proc_open(['sh', self::ROOT . '/tools/api-spec/check-rapidoc.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ORK_RAPIDOC_ROOT' => $this->tree, 'PATH' => (string) getenv('PATH')]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        return proc_close($p);
    }

    private function sri(): string
    {
        return 'sha384-' . base64_encode(hash_file('sha384', $this->dir . '/script/vendor/rapidoc-12.3.0-min.js', true));
    }

    private function template(string $comment, string $integrity): void
    {
        file_put_contents($this->dir . '/ApiDocs_index.tpl', ($comment !== '' ? "<!-- rapidoc-sha384: $comment -->\n" : '') . "<script src=\"x.js\" integrity=\"$integrity\"></script>\n");
    }

    public function testPassesWithNoFilesYet(): void
    {
        $this->assertSame(0, $this->check());
    }

    public function testPassesWhenAllThreeAgreeAndFailsOnEachDifference(): void
    {
        file_put_contents($this->dir . '/script/vendor/rapidoc-12.3.0-min.js', 'console.log(1);');
        $sri = $this->sri();
        $this->template($sri, $sri);
        $this->assertSame(0, $this->check());

        $this->template('', $sri);
        $this->assertSame(1, $this->check(), 'vendored file without the comment');

        $this->template($sri, 'sha384-AAAA');
        $this->assertSame(1, $this->check(), 'integrity attribute differs');

        $this->template($sri, $sri);
        file_put_contents($this->dir . '/script/vendor/rapidoc-12.3.0-min.js', 'tampered');
        $this->assertSame(1, $this->check(), 'tampered vendored file');
    }

    public function testVendoredFileWithoutTemplateFails(): void
    {
        file_put_contents($this->dir . '/script/vendor/rapidoc-12.3.0-min.js', 'x');
        $this->assertSame(1, $this->check());
    }
}
