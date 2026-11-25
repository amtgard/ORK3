<?php

declare(strict_types=1);

use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\PersonLevel;
use Ork\Api\RateLimit\ArrayStore;
use PHPUnit\Framework\TestCase;

/** DB-free: the assembled onion equals plan 3.10, and the person-level route rule. */
final class KernelFactoryTest extends TestCase
{
    public function testMiddlewareOrderIsPlan310(): void
    {
        $short = array_map(
            static fn ($m) => substr((string) strrchr(get_class($m), '\\'), 1),
            KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()])
        );
        $this->assertSame([
            'RequestId', 'UsageRecorder', 'WriteAudit', 'EndActorSession', 'SecurityHeaders', 'Cors', 'ErrorBoundary',
            'CredentialsInQuery', 'BodyCap', 'RouteMatch', 'BodyLimits', 'AuthFailGuard', 'KeyAuth', 'BearerAuth', 'RateLimit',
            'ScopeCheck', 'InputValidation', 'Preconditions', 'PolicyCheck', 'Idempotency', 'CacheHeaders', 'Present',
        ], $short);
    }

    public function testPersonLevelDetection(): void
    {
        $schemas = [
            'Player' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'visibility' => 'public'], 'email' => ['type' => 'string', 'visibility' => 'player.email']]],
            'Park' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'visibility' => 'public']]],
        ];
        $p = new PersonLevel($schemas);
        $this->assertTrue($p->isPersonLevel(['id' => 'a', 'params' => ['properties' => ['player_id' => []]], 'policy' => ['name' => 'public']]));
        $this->assertTrue($p->isPersonLevel(['id' => 'b', 'policy' => ['any' => [['name' => 'admin'], ['name' => 'self', 'player' => 'path.x']]]]));
        $this->assertTrue($p->isPersonLevel(['id' => 'c', 'policy' => ['name' => 'key'], 'response' => ['schema' => 'Player', 'collection' => true]]));
        $this->assertFalse($p->isPersonLevel(['id' => 'd', 'policy' => ['name' => 'key'], 'response' => ['schema' => 'Park']]));
        $this->assertFalse($p->isPersonLevel(['id' => 'e', 'policy' => ['name' => 'public'], 'response' => ['schema' => null]]));
        $this->assertFalse($p->isPersonLevel(null));
    }

    /** OPTIONS is answered by index.php from autoload.php alone: startup.php, bootstrap.php and the DB never load. */
    public function testOptionsAnsweredWithoutLoadingStartup(): void
    {
        $index = dirname(__DIR__, 4) . '/orkservice/Api/index.php';
        $code = '$_SERVER["REQUEST_METHOD"]="OPTIONS"; register_shutdown_function(function(){ echo "\n" . json_encode(array_map("basename", get_included_files())); }); require ' . var_export($index, true) . ';';
        $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['ENVIRONMENT' => 'TEST', 'PATH' => (string) getenv('PATH')]);
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        $included = json_decode(trim((string) strrchr($out, "\n")), true);
        $this->assertIsArray($included, $out);
        $this->assertContains('autoload.php', $included);
        $this->assertContains('Cors.php', $included);
        foreach (['startup.php', 'bootstrap.php', 'class.Ork3.php'] as $loaded) {
            $this->assertNotContains($loaded, $included);
        }
    }
}
