<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

/**
 * Plan rule 9: where the build finds vendor/ and node_modules/.bin/redocly.
 * ORK_API_TOOLS_ROOT first, then this checkout, then the main checkout (the git common dir's parent).
 */
final class ToolResolver
{
    /** @return list<string> candidate checkouts, in resolution order */
    public static function roots(string $root): array
    {
        $roots = [];
        $env = getenv('ORK_API_TOOLS_ROOT');
        if (is_string($env) && $env !== '') {
            $roots[] = rtrim($env, '/');
        }
        $roots[] = $root;
        $common = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --path-format=absolute --git-common-dir 2>/dev/null'));
        if ($common !== '') {
            $roots[] = dirname($common);
        }
        return array_values(array_unique($roots));
    }

    /**
     * First existing file `<root>/<relative>` over $roots, or null.
     *
     * @param list<string> $roots
     */
    public static function find(array $roots, string $relative): ?string
    {
        foreach ($roots as $candidate) {
            if (is_file($candidate . '/' . $relative)) {
                return $candidate . '/' . $relative;
            }
        }
        return null;
    }

    /** Path of the redocly binary, or null when no root has one. @param list<string> $roots */
    public static function redocly(array $roots): ?string
    {
        return self::find($roots, 'node_modules/.bin/redocly');
    }
}
