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
            'ScopeCheck', 'InputValidation', 'Preconditions', 'IdempotencyReplay', 'PolicyCheck', 'Idempotency', 'CacheHeaders', 'Present',
        ], $short);
    }

    public function testPersonLevelNeedsAKeyPolicyAndTheDeclaredFlag(): void
    {
        $p = new PersonLevel();
        $key = ['name' => 'key'];
        $this->assertTrue($p->isPersonLevel(['policy' => $key, 'person_level' => true]));
        $this->assertFalse($p->isPersonLevel(['policy' => $key, 'person_level' => false]));
        $this->assertTrue($p->isPersonLevel(['policy' => $key]), 'a key route without the flag fails closed');
        $this->assertTrue($p->isPersonLevel(['policy' => ['any' => [['name' => 'admin'], ['all' => [$key]]]], 'person_level' => true]));
        $this->assertFalse($p->isPersonLevel(['policy' => ['name' => 'public'], 'person_level' => true]));
        $this->assertFalse($p->isPersonLevel(['policy' => ['name' => 'self', 'player' => 'path.player_id'], 'person_level' => true]));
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
