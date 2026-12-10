<?php

/**
 * v1 frozen method list (API v2 Phase 5, V-06): from the freeze onward, a new
 * public method on a whitelisted bridge class is not a v1 endpoint.
 *
 * The list lives in orkservice/Json/v1-methods.frozen.php, generated once by
 * tools/api-spec/freeze-v1.php from compute(): for each class whitelisted in
 * orkservice/Json/index.php, every public method (inherited and static ones
 * included) that passes the bridge's name rule (nameRuleAllows(), a copy of
 * JsonServer::validate_method + valid_method), lower-cased as "class/method".
 * On the day it is generated the list holds everything callable, so nothing
 * that worked stops working. Removing entries is Phase 6/7 work.
 *
 * before_dispatch() runs from JsonServer::call_endpoint after the bridge has
 * already applied its name rule and found the method, with the trailing "0"
 * (Method0 form) already stripped. It refuses a call only when all of these
 * hold, and lets everything else through untouched:
 *   - the class (case-insensitive, as PHP resolves it) was whitelisted at the
 *     freeze. Other classes are left to the bridge, which answers them with
 *     its own RESTRICTED_CLASS error (or a test probe class it whitelists);
 *   - "class/method" lower-cased is not in the frozen list;
 *   - the method is public. A private or protected method is not callable
 *     today either (the bridge fails with a fatal error), and that failure is
 *     left exactly as it is.
 * The refusal is byte-for-byte the envelope the bridge sends for a method that
 * does not exist: ClassCode 3, "Class <class> or method <method> does not
 * exist; ", where <method> is the name as the caller sent it (with its "0").
 *
 * JSONService actions (Search/Player, Weather/..., Live/..., EraPhoenice/...)
 * are out of scope: each action is registered explicitly in a
 * .registration.php file, so a new public method never becomes an action on
 * its own. Their action prefixes are not bridge class names, so the class
 * check above lets them through (V1FrozenMethodsTest asserts no prefix ever
 * collides with a frozen class).
 *
 * Fails open: if the frozen file is missing or malformed, every call goes
 * through as before (and V1Hooks also treats a throwing hook as "continue").
 */
class V1FrozenMethods
{
    /** ClassCode and text of JsonServer's NO_CLASS error. */
    private const NO_CLASS = 3;

    /** @var array{classes: array<string,true>, methods: array<string,true>}|null|false */
    private static $cache = null;

    /** @var array{classes: array<string,true>, methods: array<string,true>}|null */
    private ?array $frozen = null;

    /**
     * @param array{classes: list<string>, methods: list<string>}|null $frozen the list to enforce (tests);
     *        null reads orkservice/Json/v1-methods.frozen.php
     */
    public function __construct(?array $frozen = null)
    {
        if ($frozen !== null) {
            $this->frozen = self::index($frozen);
        }
    }

    public static function path(): string
    {
        $base = defined('DIR_SERVICE') ? DIR_SERVICE : dirname(__DIR__, 3) . '/orkservice/';
        return $base . 'Json/v1-methods.frozen.php';
    }

    public function before_dispatch(string $class, string $method): ?array
    {
        $frozen = $this->frozen ?? self::load();
        if ($frozen === null) {
            return null;
        }
        $c = strtolower($class);
        if (!isset($frozen['classes'][$c])) {
            return null;
        }
        if (isset($frozen['methods'][$c . '/' . strtolower($method)])) {
            return null;
        }
        try {
            if (!(new ReflectionMethod($class, $method))->isPublic()) {
                return null;
            }
        } catch (Throwable $e) {
            return null;
        }
        $asSent = self::methodAsSent($class, $method);
        return [
            'Result' => null,
            'Status' => false,
            'Code' => Errors::CLASS_ERROR,
            'ClassCode' => self::NO_CLASS,
            'ErrorMessage' => "Class $class or method $asSent does not exist; ",
            'Trace' => null,
        ];
    }

    /**
     * The bridge's name rule: JsonServer::validate_method (no lower-case first
     * letter, no "_", not __construct) plus run_call's valid_method (no
     * leading "_"). Kept identical on purpose; the freeze is defined by it.
     */
    public static function nameRuleAllows(string $method): bool
    {
        if (ctype_lower(substr($method, 0, 1))) {
            return false;
        }
        if (strpos($method, '_') !== false) {
            return false;
        }
        if ($method === '__construct' || substr($method, 0, 1) === '_') {
            return false;
        }
        return true;
    }

    /**
     * Today's callable set for the given whitelist. Classes that are not
     * loaded are listed in 'classes' with no methods (calls to them are a
     * fatal error today; if one appears later, nothing on it is callable).
     *
     * @param list<string> $whitelist
     * @return array{classes: list<string>, methods: list<string>}
     */
    public static function compute(array $whitelist): array
    {
        $classes = [];
        $methods = [];
        foreach ($whitelist as $class) {
            $classes[] = strtolower($class);
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if (self::nameRuleAllows($m->getName())) {
                    $methods[] = strtolower($class . '/' . $m->getName());
                }
            }
        }
        $classes = array_values(array_unique($classes));
        $methods = array_values(array_unique($methods));
        sort($classes, SORT_STRING);
        sort($methods, SORT_STRING);
        return ['classes' => $classes, 'methods' => $methods];
    }

    /**
     * The JsonServer whitelist, parsed from the source of orkservice/Json/index.php.
     *
     * @return list<string>
     */
    public static function parseWhitelist(string $indexSource): array
    {
        if (!preg_match('/new\s+JsonServer\(\s*array\(\s*(.*?)\)\s*\)\s*;/s', $indexSource, $m)) {
            throw new RuntimeException('JsonServer whitelist not found in orkservice/Json/index.php');
        }
        preg_match_all("/'([A-Za-z0-9_]+)'/", $m[1], $names);
        return $names[1];
    }

    /**
     * The frozen file's content. Deterministic (no date), so a dry run of the
     * generator can be compared byte for byte.
     *
     * @param array{classes: list<string>, methods: list<string>} $list
     */
    public static function render(array $list): string
    {
        $out = "<?php\n\n"
            . "/*\n"
            . " * v1 frozen method list (API v2 Phase 5, V-06). GENERATED ONCE by\n"
            . " * tools/api-spec/freeze-v1.php; do not edit by hand and do not regenerate.\n"
            . " * A bridge call is allowed only if strtolower(\"Class/Method\") is listed\n"
            . " * here (see system/lib/system/class.V1FrozenMethods.php). Removing entries\n"
            . " * is Phase 6/7 work. The file's hash is pinned in BridgeIsolationTest.\n"
            . " */\n\n"
            . "return [\n    'classes' => [\n";
        foreach ($list['classes'] as $c) {
            $out .= '        ' . var_export($c, true) . ",\n";
        }
        $out .= "    ],\n    'methods' => [\n";
        foreach ($list['methods'] as $m) {
            $out .= '        ' . var_export($m, true) . ",\n";
        }
        return $out . "    ],\n];\n";
    }

    /** Clear the cached frozen file (tests). */
    public static function reset(): void
    {
        self::$cache = null;
    }

    /** @return array{classes: array<string,true>, methods: array<string,true>}|null */
    private static function load(): ?array
    {
        if (self::$cache === null) {
            self::$cache = false;
            $file = self::path();
            if (is_file($file)) {
                $list = include $file;
                if (is_array($list) && is_array($list['classes'] ?? null) && is_array($list['methods'] ?? null)) {
                    self::$cache = self::index($list);
                }
            }
        }
        return self::$cache === false ? null : self::$cache;
    }

    /**
     * @param array{classes: list<string>, methods: list<string>} $list
     * @return array{classes: array<string,true>, methods: array<string,true>}
     */
    private static function index(array $list): array
    {
        return [
            'classes' => array_fill_keys(array_map('strtolower', $list['classes'] ?? []), true),
            'methods' => array_fill_keys(array_map('strtolower', $list['methods'] ?? []), true),
        ];
    }

    /**
     * The method name as the caller sent it: the bridge strips one trailing
     * "0" (Method0 form) before the hooks run, but names the method as sent in
     * its NO_CLASS text. Recovered from the request's `call`, which the bridge
     * splits the same way (index.php maps no routes).
     */
    private static function methodAsSent(string $class, string $method): string
    {
        try {
            $call = (isset(Ork3::$Lib) && isset(Ork3::$Lib->Request) && isset(Ork3::$Lib->Request->call))
                ? Ork3::$Lib->Request->call
                : null;
            if (!is_string($call)) {
                return $method;
            }
            $parts = explode('/', trim($call));
            if (count($parts) !== 2 || $parts[0] !== $class) {
                return $method;
            }
            $stripped = substr($parts[1], -1) == '0' ? substr($parts[1], 0, -1) : $parts[1];
            return $stripped === $method ? $parts[1] : $method;
        } catch (Throwable $e) {
            return $method;
        }
    }
}
