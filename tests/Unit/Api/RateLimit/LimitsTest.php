<?php

declare(strict_types=1);

use Ork\Api\RateLimit\Limits;
use PHPUnit\Framework\TestCase;

/** Limits constants added for Phase 3 (W-00.2, P3-08). */
final class LimitsTest extends TestCase
{
    public function testGeocodeHasAPerActorDailyCap(): void
    {
        $this->assertSame(20, Limits::GEOCODE_PER_ACTOR_DAY, 'W-23: 20 geocode lookups per actor per day');
    }
}
