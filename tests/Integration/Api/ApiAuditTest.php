<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** In-memory stand-in for Memcached with the five methods ApiAudit uses. */
class ApiAuditArrayStore
{
    public array $d = [];
    public function get($k)
    {
        return $this->d[$k] ?? false;
    }
    public function set($k, $v, $ttl = 0)
    {
        $this->d[$k] = $v;
        return true;
    }
    public function add($k, $v, $ttl = 0)
    {
        if (isset($this->d[$k])) {
            return false;
        } $this->d[$k] = $v;
        return true;
    }
    public function increment($k, $by = 1)
    {
        if (!isset($this->d[$k])) {
            return false;
        } $this->d[$k] += $by;
        return $this->d[$k];
    }
    public function delete($k)
    {
        if (!isset($this->d[$k])) {
            return false;
        } unset($this->d[$k]);
        return true;
    }
}

/** Store whose entries expire by a clock, like memcached. */
final class ApiAuditExpiringStore
{
    public array $d = [];
    public array $ttl = [];
    public $clock;
    public function __construct(callable $clock)
    {
        $this->clock = $clock;
    }
    private function live($k): bool
    {
        if (isset($this->d[$k]) && $this->ttl[$k] > 0 && ($this->clock)() >= $this->ttl[$k]) {
            unset($this->d[$k], $this->ttl[$k]);
        }
        return isset($this->d[$k]);
    }
    public function get($k)
    {
        return $this->live($k) ? $this->d[$k] : false;
    }
    public function set($k, $v, $ttl = 0)
    {
        $this->d[$k] = $v;
        $this->ttl[$k] = $ttl > 0 ? ($this->clock)() + $ttl : 0;
        return true;
    }
    public function add($k, $v, $ttl = 0)
    {
        if ($this->live($k)) {
            return false;
        } return $this->set($k, $v, $ttl);
    }
    public function increment($k, $by = 1)
    {
        if (!$this->live($k)) {
            return false;
        } $this->d[$k] += $by;
        return $this->d[$k];
    }
    public function delete($k)
    {
        if (!$this->live($k)) {
            return false;
        } unset($this->d[$k], $this->ttl[$k]);
        return true;
    }
}

/** ApiAudit whose next $fail inserts fail. */
final class ApiAuditFailingInsert extends ApiAudit
{
    public int $fail = 0;
    protected function insert(array $row, int $at): bool
    {
        if ($this->fail > 0) {
            $this->fail--;
            return false;
        }
        return parent::insert($row, $at);
    }
}

final class ApiAuditTest extends TestCase
{
    private string $marker;
    private $db;
    private int $now;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        global $DB;
        $this->db = $DB;
        $this->marker = 'f12-' . bin2hex(random_bytes(6));
        $this->now = 1800000000 - (1800000000 % 60) + 5;
    }

    protected function tearDown(): void
    {
        if (isset($this->marker, $this->db)) {
            $this->db->Clear();
            $this->db->m = $this->marker . '%';
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE operation LIKE :m');
        }
    }

    private function audit(?ApiAuditArrayStore $store = null): ApiAudit
    {
        return new ApiAudit($store ?? new ApiAuditArrayStore(), fn () => $this->now);
    }

    public function testRedactsCredentialKeysFromDetail(): void
    {
        $this->audit()->write_event('request.write', [
            'operation' => $this->marker, 'api_key_id' => 7, 'status' => 201,
            'detail' => [
                'Authorization' => 'Bearer abc', 'X-Ork-Key' => 'ork_sk_live_x', 'secret_hash' => 'ff',
                'Idempotency-Key' => 'k1', 'current_password' => 'pw', 'keep' => 'yes',
                'nested' => ['Token' => 't', 'ok' => 1],
            ],
        ]);
        $rows = (new ApiAudit())->list_events(['event' => 'request.write', 'key_id' => 7], 50, 0);
        $row = null;
        foreach ($rows as $r) {
            if ($r['operation'] === $this->marker) {
                $row = $r;
            }
        }
        $this->assertNotNull($row);
        $this->assertSame(['keep' => 'yes', 'nested' => ['ok' => 1]], $row['detail']);
        $this->assertSame(201, $row['status']);
        $this->assertSame(7, $row['api_key_id']);
        $this->assertIsInt($row['api_audit_id']);
    }

    public function testBurstAggregatedPerMinuteAndFlushedByLaterMinute(): void
    {
        $store = new ApiAuditArrayStore();
        $audit = $this->audit($store);
        $f = ['operation' => $this->marker, 'api_key_id' => 9, 'ip' => '203.0.113.9'];
        for ($i = 0; $i < 3; $i++) {
            $audit->write_event('auth.denied_burst', $f);
        }
        $this->assertCount(0, $this->rows('auth.denied_burst'), 'nothing written within the minute');

        $this->now += 61;
        $audit->write_event('auth.denied_burst', $f);
        $rows = $this->rows('auth.denied_burst');
        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]['detail']['count']);

        // a different bucket is a different aggregate
        $audit->write_event('auth.denied_burst', ['ip' => '198.51.100.1'] + $f);
        $this->now += 61;
        $this->assertSame(2, $audit->flush_pending());
        $rows = $this->rows('auth.denied_burst');
        $this->assertCount(3, $rows);
        $this->assertSame(0, $audit->flush_pending());
    }

    public function testABurstOpenedDuringAFlushIsNotLost(): void
    {
        $store = new class () extends ApiAuditArrayStore {
            public $onFlush = null;

            public function add($k, $v, $ttl = 0)
            {
                $ok = parent::add($k, $v, $ttl);
                if ($ok && str_contains($k, '.lock.') && $this->onFlush !== null) {
                    [$f, $this->onFlush] = [$this->onFlush, null];
                    $f(); // another request, while this flush is writing its row
                }
                return $ok;
            }
        };
        $f = ['operation' => $this->marker, 'api_key_id' => 12, 'ip' => '203.0.113.12'];
        $audit = $this->audit($store);
        $audit->write_event('auth.login_failed', $f);
        $this->now += 61;
        $store->onFlush = fn () => $this->audit($store)->write_event('auth.login_failed', ['ip' => '198.51.100.12'] + $f);
        $this->assertSame(1, $audit->flush_pending());
        $this->now += 61;
        $this->assertSame(1, $audit->flush_pending());
        $this->assertCount(2, $this->rows('auth.login_failed'));
    }

    public function testBurstWithNoFollowUpSurvivesUntilDailyFlush(): void
    {
        $store = new ApiAuditExpiringStore(fn () => $this->now);
        $audit = new ApiAudit($store, fn () => $this->now);
        $f = ['operation' => $this->marker, 'api_key_id' => 11, 'ip' => '203.0.113.11'];
        $audit->write_event('authz.denied_burst', $f);
        $audit->write_event('authz.denied_burst', $f);

        $this->now += 23 * 3600; // well past the old one-hour TTL, before the daily cron
        $this->assertSame(1, $audit->flush_pending());
        $rows = $this->rows('authz.denied_burst');
        $this->assertCount(1, $rows);
        $this->assertSame(2, $rows[0]['detail']['count']);
    }

    public function testFailedInsertKeepsAggregateForNextFlush(): void
    {
        $store = new ApiAuditArrayStore();
        $audit = new ApiAuditFailingInsert($store, fn () => $this->now);
        $f = ['operation' => $this->marker, 'api_key_id' => 12, 'ip' => '203.0.113.12'];
        $audit->write_event('auth.login_failed', $f);
        $audit->write_event('auth.login_failed', $f);
        $audit->write_event('auth.login_failed', $f);

        $this->now += 61;
        $audit->fail = 1;
        $this->assertSame(0, $audit->flush_pending(), 'insert failed, nothing written');
        $this->assertCount(0, $this->rows('auth.login_failed'));

        $this->assertSame(1, $audit->flush_pending(), 'retry writes it');
        $rows = $this->rows('auth.login_failed');
        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]['detail']['count']);
    }

    public function testFailedFlushOnLaterMinuteWriteDoesNotLoseEvents(): void
    {
        $store = new ApiAuditArrayStore();
        $audit = new ApiAuditFailingInsert($store, fn () => $this->now);
        $f = ['operation' => $this->marker, 'api_key_id' => 13, 'ip' => '203.0.113.13'];
        $audit->write_event('origin.denied', $f);
        $audit->write_event('origin.denied', $f);
        $this->now += 61;
        $audit->fail = 1; // the flush of the old minute fails; the new event is then written directly
        $audit->write_event('origin.denied', $f);
        $this->assertCount(1, $this->rows('origin.denied'));
        $this->assertSame(1, $audit->flush_pending());
        $counts = array_map(fn ($r) => $r['detail']['count'] ?? 1, $this->rows('origin.denied'));
        sort($counts);
        $this->assertSame([1, 2], $counts);
    }

    public function testNoStoreFallsBackToDirectRow(): void
    {
        $audit = new ApiAudit(new \stdClass(), fn () => $this->now);
        $audit->write_event('origin.denied', ['operation' => $this->marker]);
        $this->assertCount(1, $this->rows('origin.denied'));
    }

    public function testWriteEventNeverThrows(): void
    {
        $audit = $this->audit();
        $audit->write_event(str_repeat('e', 100), ['detail' => "\xff\xfe", 'status' => 99999999, 'operation' => $this->marker]);
        $this->assertTrue(true);
    }

    public function testPurgeExpiredDeletesOldAndTruncatesIps(): void
    {
        $now = time();
        $old = gmdate('Y-m-d H:i:s', $now - 401 * 86400);
        $mid = gmdate('Y-m-d H:i:s', $now - 100 * 86400);
        $new = gmdate('Y-m-d H:i:s', $now - 10 * 86400);
        $this->raw($old, '198.51.100.77', 'old');
        $this->raw($mid, '198.51.100.77', 'mid4');
        $this->raw($mid, '2001:db8:abcd:1234:5678::9', 'mid6');
        $this->raw($new, '198.51.100.77', 'new');

        $deleted = (new ApiAudit())->purge_expired(400, 90);
        $this->assertGreaterThanOrEqual(1, $deleted);

        $by = [];
        foreach ($this->opRows() as $r) {
            $by[substr($r['operation'], strlen($this->marker))] = $r;
        }
        $this->assertArrayNotHasKey('old', $by);
        $this->assertSame('198.51.100.0', $by['mid4']['ip']);
        $this->assertSame('2001:db8:abcd::', $by['mid6']['ip']);
        $this->assertSame('198.51.100.77', $by['new']['ip']);
    }

    private function rows(string $event): array
    {
        return array_values(array_filter(
            (new ApiAudit())->list_events(['event' => $event], 100, 0),
            fn ($r) => $r['operation'] === $this->marker
        ));
    }

    private function opRows(): array
    {
        $out = [];
        foreach (['request.write'] as $e) {
            foreach ((new ApiAudit())->list_events(['event' => $e], 500, 0) as $r) {
                if (str_starts_with($r['operation'], $this->marker)) {
                    $out[] = $r;
                }
            }
        }
        return $out;
    }

    private function raw(string $at, string $ip, string $suffix): void
    {
        $this->db->Clear();
        $this->db->at = $at;
        $this->db->ip = $ip;
        $this->db->op = $this->marker . $suffix;
        $this->db->ExecuteChecked('INSERT INTO ' . DB_PREFIX . "api_audit (created_at, event, operation, ip, detail) VALUES (:at, 'request.write', :op, :ip, '{}')");
    }
}
