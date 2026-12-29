<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class V1DeprecationTest extends TestCase
{
    public function testEmptyOrUnreadableDateEmitsNothing(): void
    {
        $this->assertSame([], V1Deprecation::headerLines('Attendance', 'GetClasses', ''));
        $this->assertSame([], V1Deprecation::headerLines('Attendance', 'GetClasses', '   '));
        $this->assertSame([], V1Deprecation::headerLines('Attendance', 'GetClasses', 'not a date'));
    }

    public function testDateFormsAreParsedAsUtc(): void
    {
        $this->assertSame(1800000000, V1Deprecation::timestamp('1800000000'));
        $this->assertSame(gmmktime(0, 0, 0, 3, 1, 2027), V1Deprecation::timestamp('2027-03-01'));
        $this->assertSame(gmmktime(12, 0, 0, 3, 1, 2027), V1Deprecation::timestamp('2027-03-01T12:00:00Z'));
        $this->assertNull(V1Deprecation::timestamp(''));
    }

    public function testDeprecationAndMigrationLinkAreAlwaysFirst(): void
    {
        $lines = V1Deprecation::headerLines('Nope', 'Nothing', '1800000000');
        $this->assertSame('Deprecation: @1800000000', $lines[0]);
        $this->assertMatchesRegularExpression('#^Link: <[^>]*index\.php\?Route=ApiDocs/migration>; rel="deprecation"; type="text/html"$#', $lines[1]);
        $this->assertCount(2, $lines, 'no successor link for an unmapped method');
    }

    public function testNeverEmitsSunset(): void
    {
        foreach (['Attendance/GetClasses', 'Attendance/AddAttendance', 'Nope/Nothing'] as $key) {
            [$c, $m] = explode('/', $key);
            $this->assertStringNotContainsStringIgnoringCase('sunset', implode("\n", V1Deprecation::headerLines($c, $m, '1800000000')));
        }
    }

    public function testSingleSuccessorLinksToTheV2Path(): void
    {
        $lines = V1Deprecation::headerLines('Attendance', 'GetClasses', '1800000000');
        $this->assertCount(3, $lines);
        $this->assertMatchesRegularExpression('#^Link: </api/v2/[^>]+>; rel="successor-version"$#', $lines[2]);
        // Method0 form is the same method.
        $this->assertSame($lines, V1Deprecation::headerLines('Attendance', 'GetClasses0', '1800000000'));
    }

    public function testDynamicPathBecomesATemplate(): void
    {
        $map = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/orkservice/Api/generated/v1-map.json'), true);
        $found = false;
        foreach ($map as $key => $ops) {
            if (count($ops) !== 1) {
                continue;
            }
            [$c, $m] = explode('/', $key, 2);
            $link = V1Deprecation::headerLines($c, $m, '1')[2] ?? '';
            if (str_contains($link, '{')) {
                $this->assertMatchesRegularExpression('#^Link: </api/v2/[A-Za-z0-9/_{}.-]+>; rel="successor-version"$#', $link, $key);
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'at least one single-successor method has a templated path');
    }

    public function testSplitMethodLinksToItsMigrationAnchor(): void
    {
        $lines = V1Deprecation::headerLines('Attendance', 'AddAttendance', '1800000000');
        $this->assertCount(3, $lines);
        $this->assertMatchesRegularExpression('#^Link: <[^>]*Route=ApiDocs/migration\#attendance-addattendance>; rel="successor-version"; type="text/html"$#', $lines[2]);
    }

    public function testEverySingleSuccessorInTheMapResolvesToAPath(): void
    {
        $map = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/orkservice/Api/generated/v1-map.json'), true);
        $missing = [];
        foreach ($map as $key => $ops) {
            if (count($ops) === 1) {
                [$c, $m] = explode('/', $key, 2);
                if (count(V1Deprecation::headerLines($c, $m, '1')) < 3) {
                    $missing[] = $key;
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function testHooksAreRegisteredAndNeverShortCircuit(): void
    {
        V1Hooks::setHooks(null);
        $classes = array_map('get_class', V1Hooks::hooks());
        $this->assertContains('V1Deprecation', $classes);
        $this->assertNull((new V1Deprecation())->before_dispatch('Attendance', 'GetClasses'));
    }
}
