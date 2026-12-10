<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * F-30 G-01: every key-page controller must set a template path that View can resolve under
 * template/default/ (the theme directory); a bare name silently falls back to default.tpl and
 * renders an empty page. Static: reads each controller's source, no DB.
 */
final class KeyControllerTemplatePathTest extends TestCase
{
    /** @return array<string, array{string, list<string>}> */
    public static function controllers(): array
    {
        return [
            'AdminApi' => ['controller.AdminApi.php', ['AdminApi_keys.tpl', 'AdminApi_usage.tpl', 'AdminApi_v1.tpl']],
            'ApiKeyOwner' => ['controller.ApiKeyOwner.php', ['ApiKeyOwner_index.tpl']],
            'ApiDocs' => ['controller.ApiDocs.php', ['ApiDocs_index.tpl', 'ApiDocs_legacy.tpl', 'ApiDocs_migration.tpl']],
        ];
    }

    /**
     * @dataProvider controllers
     * @param list<string> $names
     */
    public function testTemplatePathsResolveThroughView(string $file, array $names): void
    {
        $src = (string)file_get_contents(DIR_UI . 'controller/' . $file);
        $this->assertGreaterThanOrEqual(1, preg_match_all('/\$this->template\s*=\s*([^;]+);/', $src, $m), "$file sets a template");
        foreach ($names as $name) {
            // One literal assignment per page (AdminApi: keys, usage and v1); ApiDocs has a single composed one.
            $expr = $m[1][0];
            foreach ($m[1] as $candidate) {
                if (str_contains($candidate, $name)) {
                    $expr = $candidate;
                }
            }
            // ApiDocs composes the path from a parameter; substitute it.
            $path = str_contains($expr, '$template')
                ? str_replace("' . \$template", $name . "'", $expr)
                : $expr;
            $this->assertSame(1, preg_match("/^'([^']+)'$/", trim($path), $mm), "$file path is a literal for $name: $path");
            $theme = rtrim(DIR_UI, '/') . '/template/default/';
            $this->assertFileExists($theme . $mm[1], "$file template resolves under the default theme dir");
            $this->assertStringContainsString($name, $mm[1]);
        }
    }
}
