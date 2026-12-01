<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Spec;

use PHPUnit\Framework\TestCase;

/**
 * R-00.1 (P2-09, P2-15, P2-16, P2-28): the eight shared schemas keep their property sets and tiers.
 * Reads the built `generated/schemas.v2.php`, so run `php tools/api-spec/build.php` first.
 */
final class SharedSchemasTest extends TestCase
{
    private const SPEC = [
        'PlayerSummary' => [
            'player_id' => 'public', 'persona' => 'public', 'park_id' => 'public', 'park_name' => 'public',
            'kingdom_id' => 'public', 'kingdom_name' => 'public', 'active' => 'public', 'suspended' => 'public',
            'is_legend' => 'public', 'banned' => 'officer',
        ],
        'ParkSummary' => ['park_id' => 'public', 'name' => 'public', 'abbreviation' => 'public', 'kingdom_id' => 'public', 'kingdom_name' => 'public', 'active' => 'public'],
        'KingdomSummary' => ['kingdom_id' => 'public', 'name' => 'public', 'abbreviation' => 'public', 'parent_kingdom_id' => 'public', 'active' => 'public'],
        'UnitSummary' => ['unit_id' => 'public', 'name' => 'public', 'type' => 'public'],
        'EventSummary' => ['event_id' => 'public', 'name' => 'public', 'kingdom_id' => 'public', 'kingdom_name' => 'public', 'park_id' => 'public', 'park_name' => 'public'],
        'OccurrenceSummary' => ['occurrence_id' => 'public', 'event_id' => 'public', 'event_name' => 'public', 'start' => 'public', 'end' => 'public', 'park_id' => 'public', 'park_name' => 'public'],
        'Officer' => ['role' => 'public', 'player_id' => 'public', 'persona' => 'public', 'given_name' => 'officer', 'surname' => 'officer'],
        'AuthorizationGrant' => [
            'authorization_id' => 'player.self_or_officer', 'role' => 'player.self_or_officer', 'scope_type' => 'player.self_or_officer',
            'scope_id' => 'player.self_or_officer', 'scope_name' => 'player.self_or_officer', 'modified' => 'player.self_or_officer',
        ],
    ];

    /** @var array<string, array<string, mixed>> */
    private static array $schemas;

    public static function setUpBeforeClass(): void
    {
        $file = __DIR__ . '/../../../../orkservice/Api/generated/schemas.v2.php';
        if (!is_file($file)) {
            self::markTestSkipped('run php tools/api-spec/build.php first');
        }
        self::$schemas = require $file;
    }

    /** @return array<string, array{0: string}> */
    public static function names(): array
    {
        return array_map(static fn ($n) => [$n], array_combine(array_keys(self::SPEC), array_keys(self::SPEC)));
    }

    /** @dataProvider names */
    public function testPropertySetAndTiers(string $name): void
    {
        $this->assertArrayHasKey($name, self::$schemas);
        $props = self::$schemas[$name]['properties'];
        $tiers = array_map(static fn ($p) => $p['visibility'], $props);
        $this->assertSame(self::SPEC[$name], $tiers);
    }

    /** @dataProvider names */
    public function testRequiredIsExactlyThePublicProperties(string $name): void
    {
        $public = array_keys(array_filter(self::SPEC[$name], static fn ($t) => $t === 'public'));
        $required = self::$schemas[$name]['required'] ?? [];
        $this->assertSame($public, $required);
    }

    /** @dataProvider names */
    public function testNoForbiddenPropertiesAndIdNamedAfterTheNoun(string $name): void
    {
        $props = array_keys(self::$schemas[$name]['properties']);
        foreach (['id', 'username', 'user_name', 'email', 'draft', 'is_draft', 'status'] as $bad) {
            $this->assertNotContains($bad, $props, "$name must not have $bad");
        }
        $this->assertContains(self::idOf($name), $props);
    }

    private static function idOf(string $name): string
    {
        return [
            'PlayerSummary' => 'player_id', 'ParkSummary' => 'park_id', 'KingdomSummary' => 'kingdom_id', 'UnitSummary' => 'unit_id',
            'EventSummary' => 'event_id', 'OccurrenceSummary' => 'occurrence_id', 'Officer' => 'player_id', 'AuthorizationGrant' => 'authorization_id',
        ][$name];
    }

    public function testAbsentParentsAreNullable(): void
    {
        foreach (['PlayerSummary' => ['park_id', 'park_name', 'kingdom_id', 'kingdom_name'], 'ParkSummary' => ['kingdom_id', 'kingdom_name'], 'EventSummary' => ['kingdom_id', 'kingdom_name', 'park_id', 'park_name']] as $name => $fields) {
            foreach ($fields as $f) {
                $this->assertTrue(self::$schemas[$name]['properties'][$f]['nullable'], "$name.$f");
            }
        }
    }

    public function testOccurrenceTimesAreLocalDateTime(): void
    {
        foreach (['start', 'end'] as $f) {
            $this->assertSame('local-date-time', self::$schemas['OccurrenceSummary']['properties'][$f]['format']);
        }
    }

    /** Production has occurrences with a zero start (R-05 measured 305), which the handler maps to null. */
    public function testOccurrenceStartAndEndAreNullable(): void
    {
        foreach (['start', 'end'] as $f) {
            $this->assertTrue(self::$schemas['OccurrenceSummary']['properties'][$f]['nullable'], "OccurrenceSummary.$f");
            $this->assertContains($f, self::$schemas['OccurrenceSummary']['required'], "OccurrenceSummary.$f stays present");
        }
    }

    public function testOfficerRoleEnum(): void
    {
        $this->assertSame(['monarch', 'regent', 'prime_minister', 'champion', 'gmr'], self::$schemas['Officer']['properties']['role']['enum']);
    }

    public function testUnitTypeEnumIsNullable(): void
    {
        $t = self::$schemas['UnitSummary']['properties']['type'];
        $this->assertSame(['company', 'household', 'event'], $t['enum']);
        $this->assertTrue($t['nullable']);
        $this->assertContains('type', self::$schemas['UnitSummary']['required']);
    }
}
