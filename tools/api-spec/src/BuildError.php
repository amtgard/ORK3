<?php

declare(strict_types=1);

namespace Ork\ApiSpec;

/** A build failure with a message meant for the person running the build. */
final class BuildError extends \RuntimeException
{
}
