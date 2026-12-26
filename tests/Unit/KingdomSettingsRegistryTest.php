<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Every setting a kingdom is created with can be saved: one unknown key refuses the whole form. */
final class KingdomSettingsRegistryTest extends TestCase
{
    public function testEverySeededSettingCanBeSaved(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/system/lib/ork3/class.Kingdom.php');
        preg_match_all("/CFG_KINGDOM,\\s*'\\w+',\\s*\\\$this->kingdom->kingdom_id,\\s*'(\\w+)'/", $source, $seeded);
        self::assertContains('AveragePeriod', $seeded[1]);
        self::assertContains('CountOnlineAttendance', $seeded[1]);
        foreach ($seeded[1] as $key) {
            self::assertTrue(ConfigRegistry::Exists($key), "$key is missing from ConfigRegistry");
        }
        self::assertSame('0', ConfigRegistry::Validate('CountOnlineAttendance', '0')['value']);
        self::assertSame('1', ConfigRegistry::Validate('CountOnlineAttendance', '1')['value']);
    }
}
