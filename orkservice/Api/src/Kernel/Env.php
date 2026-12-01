<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/**
 * One reader for the deployment environment (F-30 G-15). It reads getenv('ENVIRONMENT') only, the same source
 * startup.php uses, so a stray constant, $_SERVER or $_ENV entry can never make a production process lenient.
 */
final class Env
{
    private function __construct()
    {
    }

    /** The raw ENVIRONMENT value; '' when unset. */
    public static function name(): string
    {
        $env = getenv('ENVIRONMENT');
        return $env === false ? '' : $env;
    }

    /** True only for DEV or TEST. Anything else, including unset, is treated as production. */
    public static function isDevOrTest(): bool
    {
        $env = self::name();
        return $env === 'DEV' || $env === 'TEST';
    }
}
