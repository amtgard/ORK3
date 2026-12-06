<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Support/V1Harness.php';

/** Bridge-callable probe for the usage tests; never touches data. */
final class V1UsageProbe
{
    public function Ok()
    {
        return ['Answer' => 42];
    }

    public function Fails()
    {
        return ['Status' => ['Status' => 5, 'Error' => 'nope', 'Detail' => null]];
    }
}

/**
 * V-02: v1 calls land in ork_api_usage (version 1) beside the untouched
 * ork_api_tally write; hooks run in order and can never change a response.
 */
final class V1UsageRecordingTest extends TestCase
{
    private string $client;
    private array $opts;
    private $db;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        global $DB;
        $this->db = $DB;
        $this->client = 'v1u' . bin2hex(random_bytes(6));
        $this->opts = [
            'whitelist' => [...V1Harness::whitelist(), 'V1UsageProbe'],
            'server' => ['HTTP_X_ORK_CLIENT' => $this->client],
        ];
        V1Hooks::setHooks(null);
        V1Hooks::resetContext();
    }

    protected function tearDown(): void
    {
        V1Hooks::setHooks(null);
        V1Hooks::resetContext();
        if (isset($this->db, $this->client)) {
            foreach (['api_usage', 'api_tally'] as $table) {
                $this->db->Clear();
                $this->db->c = $this->client;
                $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . $table . ' WHERE client = :c');
            }
        }
    }

    /** @return array{calls:int,e4:int,rows:int} */
    private function usage(string $endpoint): array
    {
        $this->db->Clear();
        $this->db->c = $this->client;
        $this->db->e = $endpoint;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS rows_n, COALESCE(SUM(calls),0) AS calls, COALESCE(SUM(errors_4xx),0) AS e4 FROM '
            . DB_PREFIX . 'api_usage WHERE client = :c AND endpoint = :e AND api_version = 1 AND api_key_id = 0');
        $this->assertTrue($rs->Next());
        return ['rows' => (int)$rs->rows_n, 'calls' => (int)$rs->calls, 'e4' => (int)$rs->e4];
    }

    private function tally(string $endpoint): int
    {
        $this->db->Clear();
        $this->db->c = $this->client;
        $this->db->e = $endpoint;
        $rs = $this->db->DataSet('SELECT COALESCE(SUM(calls),0) AS calls FROM ' . DB_PREFIX . 'api_tally WHERE client = :c AND endpoint = :e');
        $this->assertTrue($rs->Next());
        return (int)$rs->calls;
    }

    public function testBridgeCallWritesOneRowInEachTable(): void
    {
        $r = V1Harness::bridge(['call' => 'V1UsageProbe/Ok'], $this->opts);
        $this->assertNull($r['threw']);
        $this->assertSame(42, $r['json']['Result']['Answer'] ?? $r['json']['Answer'] ?? null);
        $this->assertSame(['rows' => 1, 'calls' => 1, 'e4' => 0], $this->usage('V1UsageProbe/Ok'));
        $this->assertSame(1, $this->tally('V1UsageProbe/Ok'));
    }

    public function testDomainFailureIsRecordedAsClientError(): void
    {
        V1Harness::bridge(['call' => 'V1UsageProbe/Fails'], $this->opts);
        $this->assertSame(['rows' => 1, 'calls' => 1, 'e4' => 1], $this->usage('V1UsageProbe/Fails'));
    }

    public function testBridgeErrorIsRecordedAsClientError(): void
    {
        // Missing required argument: dispatched, answered with a bridge error envelope.
        $r = V1Harness::bridge(['call' => 'Kingdom/GetKingdomDetails'], $this->opts);
        $this->assertSame(0, $r['json']['ClassCode']);
        $this->assertSame(['rows' => 1, 'calls' => 1, 'e4' => 1], $this->usage('Kingdom/GetKingdomDetails'));
    }

    public function testRejectedCallsAreNotRecorded(): void
    {
        // Unknown method: refused before dispatch, like the ork_api_tally write.
        V1Harness::bridge(['call' => 'Kingdom/NoSuchMethodV1u'], $this->opts);
        $this->assertSame(0, $this->usage('Kingdom/NoSuchMethodV1u')['rows']);
    }

    public function testOutcomeClassification(): void
    {
        $this->assertSame(200, V1Hooks::outcomeOf(['Result' => 1, 'Status' => true, 'Code' => 0]));
        $this->assertSame(200, V1Hooks::outcomeOf(['Status' => 0, 'Code' => 1]));
        $this->assertSame(200, V1Hooks::outcomeOf(['Status' => ['Status' => 0], 'Code' => 0]));
        $this->assertSame(400, V1Hooks::outcomeOf(['Status' => ['Status' => 5], 'Code' => 0]));
        $this->assertSame(400, V1Hooks::outcomeOf(['Status' => 5, 'Code' => 0]));
        $this->assertSame(400, V1Hooks::outcomeOf(['Status' => false, 'Code' => 1]));
        $this->assertSame(400, V1Hooks::outcomeOf(['Status' => false, 'Code' => Errors::CLASS_ERROR, 'ClassCode' => 1]));
        $this->assertSame(200, V1Hooks::outcomeOf('scalar'));
    }

    public function testRecordingFailureNeverChangesTheResponse(): void
    {
        $baseline = V1Harness::bridge(['call' => 'V1UsageProbe/Ok'], $this->opts);
        $boom = new class () {
            public function after_dispatch(string $c, string $m, float $s, int $o): void
            {
                throw new RuntimeException('recording exploded');
            }
        };
        V1Hooks::setHooks([$boom]);
        $r = V1Harness::bridge(['call' => 'V1UsageProbe/Ok'], $this->opts);
        $this->assertNull($r['threw']);
        $this->assertSame($baseline['body'], $r['body']);

        // The real hook with no usable database layer also stays silent.
        $badKey = new class () {
            public function before_dispatch(string $c, string $m): ?array
            {
                throw new Error('before exploded');
            }
        };
        V1Hooks::setHooks([$badKey, new V1UsageHook()]);
        $r = V1Harness::bridge(['call' => 'V1UsageProbe/Ok'], $this->opts);
        $this->assertNull($r['threw']);
        $this->assertSame($baseline['body'], $r['body']);
    }

    public function testHooksRunInRegistrationOrderAndFirstEnvelopeWins(): void
    {
        $log = new ArrayObject();
        $mk = static function (string $name, ?array $short) use ($log) {
            return new class ($name, $short, $log) {
                public function __construct(private string $n, private ?array $short, private ArrayObject $log)
                {
                }
                public function before_dispatch(string $c, string $m): ?array
                {
                    $this->log[] = "before:{$this->n}:$c/$m";
                    return $this->short;
                }
                public function after_dispatch(string $c, string $m, float $s, int $o): void
                {
                    $this->log[] = "after:{$this->n}:$o";
                }
            };
        };
        V1Hooks::setHooks([$mk('a', null), $mk('b', null)]);
        V1Harness::bridge(['call' => 'V1UsageProbe/Ok'], $this->opts);
        $this->assertSame(
            ['before:a:V1UsageProbe/Ok', 'before:b:V1UsageProbe/Ok', 'after:a:200', 'after:b:200'],
            $log->getArrayCopy()
        );

        $log->exchangeArray([]);
        $tallyBefore = $this->tally('V1UsageProbe/Ok');
        $envelope = ['Result' => null, 'Status' => false, 'Code' => 2, 'ClassCode' => 7, 'ErrorMessage' => 'Invalid API key'];
        V1Hooks::setHooks([$mk('a', $envelope), $mk('b', ['Status' => false])]);
        $r = V1Harness::bridge(['call' => 'V1UsageProbe/Ok'], $this->opts);
        $this->assertSame(7, $r['json']['ClassCode']);
        $this->assertSame(['before:a:V1UsageProbe/Ok', 'after:a:400', 'after:b:400'], $log->getArrayCopy());
        // A short-circuited call never ran the method, so no tally row.
        $this->assertSame($tallyBefore, $this->tally('V1UsageProbe/Ok'));
    }

    public function testRegisterAppendsAfterExistingHooks(): void
    {
        $extra = new class () {
        };
        V1Hooks::register($extra);
        $hooks = V1Hooks::hooks();
        $this->assertNotEmpty(array_filter($hooks, static fn (object $h): bool => $h instanceof V1UsageHook));
        $this->assertSame($extra, $hooks[count($hooks) - 1]);
    }

    public function testKeyIdFromContextIsRecorded(): void
    {
        $keyId = random_int(900000000, 999999999);
        $setter = new class ($keyId) {
            public function __construct(private int $id)
            {
            }
            public function before_dispatch(string $c, string $m): ?array
            {
                V1Hooks::setContext('key_id', $this->id);
                return null;
            }
        };
        V1Hooks::setHooks([$setter, new V1UsageHook()]);
        try {
            V1Harness::bridge(['call' => 'V1UsageProbe/Ok'], $this->opts);
            $this->db->Clear();
            $this->db->k = $keyId;
            $this->db->c = $this->client;
            $rs = $this->db->DataSet('SELECT COALESCE(SUM(calls),0) AS n FROM ' . DB_PREFIX . 'api_usage WHERE api_key_id = :k AND client = :c');
            $this->assertTrue($rs->Next());
            $this->assertSame(1, (int)$rs->n);
        } finally {
            $this->db->Clear();
            $this->db->k = $keyId;
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE api_key_id = :k');
        }
    }

    public function testJsonServiceActionIsRecordedAsClassSlashMethod(): void
    {
        $prev = $_SERVER['HTTP_X_ORK_CLIENT'] ?? null;
        $_SERVER['HTTP_X_ORK_CLIENT'] = $this->client;
        try {
            $r = V1Harness::service('Search', ['Action' => 'Search/Unit', 'name' => 'zz' . $this->client]);
        } finally {
            if ($prev === null) {
                unset($_SERVER['HTTP_X_ORK_CLIENT']);
            } else {
                $_SERVER['HTTP_X_ORK_CLIENT'] = $prev;
            }
        }
        $this->assertNull($r['threw']);
        $this->assertSame(['rows' => 1, 'calls' => 1, 'e4' => 0], $this->usage('Search/Unit'));
    }
}
