<?php

/**
 * Non-secret development defaults for the v2 API's HMAC secrets.
 *
 * This is the only place these three literals live. The three config files
 * require it before using the constants as defaults, startup.php loads it with
 * the rest of system/lib/ork3/ (no class, so nothing is instantiated), and
 * orkservice/Api/autoload.php requires it so the DB-free unit suite and the
 * spec build have it without startup.php.
 *
 * ApiKey::pepper_ok(), Cursor and the Idempotency middleware compare against these constants and refuse
 * them outside DEV/TEST, so they must never be used as production values.
 */
defined('ORK_API_DEV_PEPPER') || define('ORK_API_DEV_PEPPER', 'ork-api-dev-pepper-NOT-A-SECRET-0123456789abcdef');
defined('ORK_API_DEV_CURSOR_SECRET') || define('ORK_API_DEV_CURSOR_SECRET', 'ork-api-dev-cursor-secret-NOT-A-SECRET-0123456789abcdef');
defined('ORK_API_DEV_IDEMPOTENCY_SECRET') || define('ORK_API_DEV_IDEMPOTENCY_SECRET', 'ork-api-dev-idempotency-secret-NOT-A-SECRET-0123456789abcdef');
