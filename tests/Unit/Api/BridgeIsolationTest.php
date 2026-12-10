<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\TestCase;

/**
 * Pins the v1 JSON bridge whitelist and proves no class.Api*.php public method
 * is callable through it (JsonServer::validate_method refuses lower-case first
 * letters and any name containing an underscore).
 */
final class BridgeIsolationTest extends TestCase
{
    private const WHITELIST = [
        'Administration', 'Attendance', 'Authorization', 'AuthorizationGate', 'Banner', 'Award', 'Calendar',
        'DataSet', 'EraPhoeniceService', 'Event', 'Game', 'Heraldry', 'IdpIntegration', 'Kingdom', 'LiveService',
        'Map', 'Park', 'Player', 'Principality', 'Report', 'SearchService', 'Tournament', 'Treasury', 'Unit',
        'WeatherService',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private static function whitelist(): array
    {
        $src = (string)file_get_contents(self::root() . '/orkservice/Json/index.php');
        self::assertSame(1, preg_match('/new\s+JsonServer\(\s*array\(\s*(.*?)\)\s*\)\s*;/s', $src, $m), 'JsonServer whitelist not found');
        preg_match_all("/'([A-Za-z0-9_]+)'/", $m[1], $names);
        return $names[1];
    }

    /**
     * Public methods of an Api* class file that the bridge would accept
     * (no underscore in the name, in any capitalisation). Empty list = isolated.
     *
     * @return list<string>
     */
    private static function exposed_methods(string $file): array
    {
        if (!class_exists('Ork3', false)) {
            require_once self::root() . '/system/lib/ork3/class.Ork3.php';
        }
        $class = substr(basename($file), strlen('class.'), -strlen('.php'));
        if (!class_exists($class, false)) {
            require_once $file;
        }
        $bad = [];
        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class) {
                continue;
            }
            if (strpos($method->getName(), '_') === false) {
                $bad[] = $method->getName();
            }
        }
        return $bad;
    }

    /** @return list<string> */
    private static function api_class_files(): array
    {
        return glob(self::root() . '/system/lib/ork3/class.Api*.php') ?: [];
    }

    public function testWhitelistIsPinned(): void
    {
        $this->assertCount(25, self::WHITELIST);
        $this->assertSame(self::WHITELIST, self::whitelist());
    }

    public function testNoApiClassIsWhitelisted(): void
    {
        foreach (self::whitelist() as $name) {
            $this->assertStringStartsNotWith('Api', $name);
        }
    }

    public function testNoApiPublicMethodIsCallableThroughTheBridge(): void
    {
        $files = self::api_class_files();
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertSame([], self::exposed_methods($file), basename($file) . ' has public methods the v1 bridge would expose');
        }
    }

    /**
     * V-06: the frozen v1 method list is generated once and never again. A
     * changed hash means it was regenerated or hand-edited; that is a Phase 6/7
     * decision (removing entries), so it requires editing this pin on purpose.
     */
    private const FROZEN_V1_METHODS_SHA256 = 'f53cd2e8e8232d4712cce3154733290a45d9d25350316ccfb73f346586d78db2';

    public function testFrozenV1MethodListIsPinned(): void
    {
        $file = self::root() . '/orkservice/Json/v1-methods.frozen.php';
        $this->assertFileExists($file);
        $this->assertSame(
            self::FROZEN_V1_METHODS_SHA256,
            hash_file('sha256', $file),
            'orkservice/Json/v1-methods.frozen.php changed. It must not be regenerated (new public methods are not v1 endpoints); '
            . 'if entries were removed deliberately (Phase 6/7), update FROZEN_V1_METHODS_SHA256.'
        );
    }

    public function testNegativeFixtureIsRejected(): void
    {
        $file = self::root() . '/tests/fixtures/api-bridge/class.ApiBadExample.php';
        $this->assertSame(['listSecrets'], self::exposed_methods($file));
    }
}
