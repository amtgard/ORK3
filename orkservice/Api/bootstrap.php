<?php

/**
 * Full runtime bootstrap for the v2 API front controller.
 *
 * Installs no error or exception handler (index.php owns those) and never
 * starts a session.
 */

declare(strict_types=1);

require_once __DIR__ . '/autoload.php';
require_once dirname(__DIR__, 2) . '/startup.php';
require_once dirname(__DIR__) . '/Common.definitions.php';
