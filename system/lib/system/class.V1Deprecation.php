<?php

/**
 * v1 deprecation headers (API v2 Phase 5, V-05).
 *
 * When ORK_API_V1_DEPRECATION_DATE is set (a unix time, or any date strtotime
 * reads, taken as UTC) every dispatched v1 call, bridge or JSONService,
 * carries
 *
 *     Deprecation: @<unix time>                       (RFC 9745 structured date)
 *     Link: <.../orkui/index.php?Route=ApiDocs/migration>; rel="deprecation"; type="text/html"
 *
 * and, from generated/v1-map.json, one successor link: when the called method
 * has exactly one v2 operation, `rel="successor-version"` to its path
 * (/api/v2/...); when it has several (a method split across v2 routes) the
 * successor link goes to that method's anchor on the migration page
 * (#class-method, lower case).
 *
 * Decision U2: no Sunset header, and no Sunset constant is read, here or
 * anywhere in v1. Headers only: this class never writes to the body. When the
 * constant is empty or unparseable it does nothing at all.
 *
 * Headers go out from before_dispatch (nothing has been echoed yet, and
 * JSONService echoes before its after seam). after_dispatch is a fallback that
 * only fires if before_dispatch did not run and output has not started. Calls
 * that never reach dispatch (discovery, unknown methods) carry no headers.
 */
class V1Deprecation
{
    private bool $sent = false;

    /** @var array<string,list<string>>|null */
    private static ?array $map = null;

    /** @var array<string,string>|null operationId => path template */
    private static ?array $paths = null;

    public function before_dispatch(string $class, string $method): ?array
    {
        $this->send($class, $method);
        return null;
    }

    public function after_dispatch(string $class, string $method, float $seconds, int $outcome): void
    {
        $this->send($class, $method);
    }

    private function send(string $class, string $method): void
    {
        if ($this->sent) {
            return;
        }
        $this->sent = true;
        if (headers_sent()) {
            return;
        }
        $lines = self::headerLines($class, $method);
        if ($lines === []) {
            return;
        }
        // One Link field with comma-separated values (RFC 8288), so a proxy
        // that folds or drops repeated fields cannot lose the deprecation link.
        $links = [];
        foreach ($lines as $line) {
            if (strncasecmp($line, 'Link: ', 6) === 0) {
                $links[] = substr($line, 6);
            } else {
                header($line);
            }
        }
        if ($links !== []) {
            header('Link: ' . implode(', ', $links), false);
        }
        // Cross-origin browser clients (mORK's WebView) can read only exposed
        // headers; nginx answers preflights but adds nothing to PHP responses.
        header('Access-Control-Expose-Headers: Deprecation, Link');
    }

    /**
     * The header lines for one call, or [] when deprecation is off. The first
     * line is the Deprecation header; the rest are Link headers.
     *
     * @return list<string>
     */
    public static function headerLines(string $class, string $method, ?string $configured = null): array
    {
        try {
            $at = self::timestamp($configured ?? (defined('ORK_API_V1_DEPRECATION_DATE') ? (string)ORK_API_V1_DEPRECATION_DATE : ''));
            if ($at === null) {
                return [];
            }
            $migration = self::migrationUrl();
            $lines = [
                'Deprecation: @' . $at,
                'Link: <' . $migration . '>; rel="deprecation"; type="text/html"',
            ];
            $key = $class . '/' . (substr($method, -1) === '0' ? substr($method, 0, -1) : $method);
            $ops = self::map()[$key] ?? [];
            if (count($ops) === 1) {
                $path = self::paths()[$ops[0]] ?? null;
                if ($path !== null) {
                    $lines[] = 'Link: <' . '/api' . $path . '>; rel="successor-version"';
                }
            } elseif (count($ops) > 1) {
                $anchor = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $key));
                $lines[] = 'Link: <' . $migration . '#' . $anchor . '>; rel="successor-version"; type="text/html"';
            }
            return $lines;
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Unix time for the configured value, or null when empty or unreadable. */
    public static function timestamp(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int)$value;
        }
        $t = strtotime($value . (preg_match('/[+-]\d\d:?\d\d$|Z$|UTC$/i', $value) ? '' : ' UTC'));
        return $t === false ? null : $t;
    }

    private static function migrationUrl(): string
    {
        $ui = defined('HTTP_UI') ? (string)HTTP_UI : '/orkui/';
        return rtrim($ui, '/') . '/index.php?Route=ApiDocs/migration';
    }

    /** @return array<string,list<string>> */
    private static function map(): array
    {
        if (self::$map === null) {
            $file = dirname(__DIR__, 3) . '/orkservice/Api/generated/v1-map.json';
            $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
            self::$map = is_array($data) ? $data : [];
        }
        return self::$map;
    }

    /**
     * operationId => path template (/v2/...), rebuilt from the generated route
     * table: static keys are literal, dynamic entries are regexes whose
     * capture groups become {param}.
     *
     * @return array<string,string>
     */
    private static function paths(): array
    {
        if (self::$paths !== null) {
            return self::$paths;
        }
        $paths = [];
        $file = dirname(__DIR__, 3) . '/orkservice/Api/generated/routes.v2.php';
        $table = is_file($file) ? include $file : null;
        if (is_array($table)) {
            $ops = $table['ops'] ?? [];
            foreach ($table['static'] ?? [] as $key => $idx) {
                $id = $ops[$idx]['id'] ?? null;
                if ($id !== null && !isset($paths[$id])) {
                    $paths[$id] = substr($key, strpos($key, ' ') + 1);
                }
            }
            foreach ($table['dynamic'] ?? [] as $entries) {
                foreach ($entries as [$regex, $names, $idx]) {
                    $id = $ops[$idx]['id'] ?? null;
                    if ($id === null || isset($paths[$id])) {
                        continue;
                    }
                    $re = substr($regex, 2, -3);
                    $n = 0;
                    $re = preg_replace_callback(
                        '/\((?:[^()]|\([^()]*\))*\)/',
                        static function () use (&$n, $names): string {
                            return '{' . ($names[$n++] ?? 'id') . '}';
                        },
                        $re
                    );
                    $paths[$id] = stripslashes((string)$re);
                }
            }
        }
        return self::$paths = $paths;
    }
}
