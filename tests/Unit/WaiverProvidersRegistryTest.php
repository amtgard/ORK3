<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'waiver/WaiverProviders.php';
require_once dirname(__DIR__) . '/Support/FakeWaiverProvider.php';

final class WaiverProvidersRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        WaiverProviders::reset();
    }

    protected function tearDown(): void
    {
        WaiverProviders::reset();
    }

    public function testGetReturnsTheRightTypes(): void
    {
        $this->assertInstanceOf(LinkProvider::class, WaiverProviders::get('link'));
        $this->assertInstanceOf(SmartWaiverProvider::class, WaiverProviders::get('smartwaiver'));
        $this->assertNull(WaiverProviders::get('manual'));
        $this->assertNull(WaiverProviders::get('none'));
        $this->assertNull(WaiverProviders::get('bogus'));
    }

    public function testOverrideWinsAndResetClears(): void
    {
        $fake = new FakeWaiverProvider('smartwaiver');
        WaiverProviders::override('smartwaiver', $fake);
        $this->assertSame($fake, WaiverProviders::get('smartwaiver'));
        WaiverProviders::override('smartwaiver', null);
        $this->assertInstanceOf(SmartWaiverProvider::class, WaiverProviders::get('smartwaiver'));
        WaiverProviders::override('link', $fake);
        WaiverProviders::reset();
        $this->assertInstanceOf(LinkProvider::class, WaiverProviders::get('link'));
    }

    public function testModesReportHasProvider(): void
    {
        $modes = WaiverProviders::modes();
        $this->assertSame(['none', 'manual', 'link', 'smartwaiver'], array_column($modes, 'Id'));
        $this->assertSame([false, false, true, true], array_column($modes, 'HasProvider'));
    }
}
