<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Env;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    private string|false $env;
    private array $server;

    protected function setUp(): void
    {
        $this->env = getenv('ENVIRONMENT');
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        putenv($this->env === false ? 'ENVIRONMENT' : 'ENVIRONMENT=' . $this->env);
        $_SERVER = $this->server;
        unset($_ENV['ENVIRONMENT']);
    }

    public function testDevAndTestAreLenient(): void
    {
        foreach (['DEV', 'TEST'] as $v) {
            putenv('ENVIRONMENT=' . $v);
            $this->assertTrue(Env::isDevOrTest(), $v);
        }
    }

    public function testEverythingElseIsNot(): void
    {
        foreach (['PROD', 'STAGING', 'test', ''] as $v) {
            putenv('ENVIRONMENT=' . $v);
            $this->assertFalse(Env::isDevOrTest(), var_export($v, true));
        }
        putenv('ENVIRONMENT');
        $this->assertFalse(Env::isDevOrTest());
    }

    public function testServerEnvAndConstantAreNeverRead(): void
    {
        putenv('ENVIRONMENT=PROD');
        $_SERVER['ENVIRONMENT'] = 'TEST';
        $_ENV['ENVIRONMENT'] = 'TEST';
        $this->assertFalse(Env::isDevOrTest());
        $this->assertSame('PROD', Env::name());
    }
}
