<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.EventMode.php';

/**
 * EventMode has token-free methods that take a caller-supplied MundaneId. They are
 * safe only while EventMode stays off the JSON gateway, and even then they must not
 * look like service methods (JsonServer::IsExposed / validate_method).
 */
final class EventModeGatewayExposureTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!class_exists('JsonServer')) {
            require_once ORK3_ROOT . '/system/lib/system/class.JsonServer.php';
        }
    }

    public function testEventModeIsNotOnTheJsonWhitelist(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/orkservice/Json/index.php');
        $this->assertSame(1, preg_match('/new JsonServer\(array\((.*?)\)\);/s', $src, $m), 'whitelist not found');
        $this->assertStringNotContainsString("'EventMode'", $m[1]);
        $this->assertStringNotContainsString('"EventMode"', $m[1]);
    }

    public function testNoPublicEventModeMethodIsAServiceMethod(): void
    {
        foreach ((new ReflectionClass(EventMode::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $rm) {
            if ($rm->getDeclaringClass()->getName() !== EventMode::class || $rm->isConstructor()) {
                continue;
            }
            $this->assertFalse(JsonServer::IsExposed(EventMode::class, $rm->getName()), 'EventMode::' . $rm->getName() . ' looks like a service method');
        }
    }

    public function testMundaneIdTakingMethodsAreUnexposable(): void
    {
        // JsonServer::validate_method refuses a name with a lower-case initial or an '_';
        // IsExposed refuses a method whose first parameter is not $request.
        foreach (['active_occurrences_for_player', 'get_viewer_status', 'get_roster', 'bust_personal'] as $name) {
            $rm = new ReflectionMethod(EventMode::class, $name);
            $this->assertTrue($rm->isPublic(), $name);
            $this->assertStringContainsString('_', $rm->getName());
            $this->assertTrue(ctype_lower(substr($rm->getName(), 0, 1)), $name);
            $this->assertNotSame('request', $rm->getParameters()[0]->getName(), "$name: a \$request first parameter reads as a service method");
            $this->assertFalse(JsonServer::IsExposed(EventMode::class, $name), $name);
        }
        foreach (['GetActiveOccurrencesForPlayer', 'GetViewerStatus', 'GetRoster'] as $old) {
            $this->assertFalse(method_exists(EventMode::class, $old), "$old must not come back");
        }
    }
}
