<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

// tests/bootstrap.php also loads this file in child processes without PHPUnit (admin_api_endpoint_driver.php).
if (!class_exists(TestCase::class)) {
    return;
}

/**
 * For API test classes that extend TestCase directly and open their own PDO / *Fixture connections in setUp.
 * PHPUnit keeps every test object alive until the run ends, so a PDO held in a property stays connected and
 * a whole-suite run exhausts the server's max_connections. The #[After] hook runs once tearDown (and its
 * cleanup() calls) is done and drops every PDO and fixture the test object holds, which closes the connection.
 * Classes extending ApiTestCase do not need this: its tearDown already does the same.
 */
trait ApiReleasesConnections
{
    #[After]
    protected function releaseApiConnections(): void
    {
        foreach (array_keys(get_object_vars($this)) as $name) {
            $value = $this->$name ?? null;
            if ($value instanceof PDO || (is_object($value) && str_ends_with($value::class, 'Fixture'))) {
                unset($this->$name);
            }
        }
    }
}
