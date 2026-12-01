<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use PHPUnit\Framework\TestCase;

/** F-27: tools/api-spec/gates.sh fails (exit 1, naming the gate) on one deliberate hit per gate and passes a clean tree. */
final class GatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';

    private string $tree;

    protected function setUp(): void
    {
        $this->tree = sys_get_temp_dir() . '/f27-gates-' . bin2hex(random_bytes(5));
        mkdir($this->tree . '/orkservice/Api/src/V2', 0775, true);
        mkdir($this->tree . '/system/lib/ork3', 0775, true);
        file_put_contents($this->tree . '/orkservice/Api/src/V2/Ok.php', "<?php\n\nfinal class Ok\n{\n}\n");
        file_put_contents($this->tree . '/system/lib/ork3/class.ApiOk.php', "<?php\n\nfinal class ApiOk\n{\n    public function a_b(\$DB)\n    {\n        \$DB->DataSet('SELECT 1 FROM ' . DB_PREFIX . 'x');\n    }\n}\n");
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tree, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->tree);
    }

    /** @return array{0: int, 1: string} */
    private function gates(): array
    {
        if (!is_file('/bin/sh')) {
            $this->markTestSkipped('needs a POSIX sh');
        }
        $env = ['ORK_API_GATES_ROOT' => $this->tree, 'ORK_API_GATES_LINT' => 'host', 'PATH' => (string) getenv('PATH')];
        $p = proc_open(['sh', self::ROOT . '/tools/api-spec/gates.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    public function testCleanTreePasses(): void
    {
        [$code, $out] = $this->gates();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('all passed', $out);
    }

    public function testGate1SqlUnderApiSrc(): void
    {
        file_put_contents($this->tree . '/orkservice/Api/src/V2/Bad.php', "<?php\n\$x = 'SELECT 1';\n");
        [$code, $out] = $this->gates();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL gate 1', $out);
    }

    public function testGate2EscapeShim(): void
    {
        file_put_contents($this->tree . '/system/lib/ork3/class.ApiBad.php', "<?php\nmysql_real_escape_string(\$a);\n");
        [$code, $out] = $this->gates();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL gate 2', $out);
    }

    public function testGate3OutboundFetchAllowedOnlyInGeocodeAndWeather(): void
    {
        file_put_contents($this->tree . '/system/lib/ork3/class.ApiDataGeocode.php', "<?php\n\$c = curl_init('https://fixed.example');\n");
        $this->assertSame(0, $this->gates()[0], 'the two fixed-host classes are exempt');
        file_put_contents($this->tree . '/orkservice/Api/src/V2/Fetch.php', "<?php\n\$d = file_get_contents(\$url);\n");
        [$code, $out] = $this->gates();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL gate 3', $out);
    }

    public function testGate3FlagsDomainClassOutsideTheExemption(): void
    {
        file_put_contents($this->tree . '/system/lib/ork3/class.ApiBad.php', "<?php\n\$f = fopen(\$p, 'r');\n");
        [$code, $out] = $this->gates();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL gate 3', $out);
    }

    public function testGate4SyntaxError(): void
    {
        file_put_contents($this->tree . '/orkservice/Api/src/V2/Broken.php', "<?php\nfunction (\n");
        [$code, $out] = $this->gates();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL gate 4', $out);
    }

    public function testGate5StringBuiltSql(): void
    {
        file_put_contents($this->tree . '/system/lib/ork3/class.ApiBad.php', "<?php\nfinal class ApiBad\n{\n    public function a_b(\$DB, \$n)\n    {\n        \$DB->DataSet('SELECT 1 WHERE n = ' . \$n);\n    }\n}\n");
        [$code, $out] = $this->gates();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAIL gate 5', $out);
    }
}
