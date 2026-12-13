<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/** The ORK_API_V2_ENABLED kill switch (plan 3.12): off answers 503 unavailable for every request. */
final class KillSwitch
{
    private static ?bool $override = null;

    public static function enabled(): bool
    {
        if (self::$override !== null) {
            return self::$override;
        }
        if (!defined('ORK_API_V2_ENABLED')) {
            return true;
        }
        return (int) constant('ORK_API_V2_ENABLED') === 1;
    }

    /** Tests force the switch; null restores the constant. */
    public static function force(?bool $enabled): void
    {
        self::$override = $enabled;
    }
}
