<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ApiUsageTest extends TestCase
{
    private int $keyId;
    private ApiUsage $usage;
    private $db;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->keyId = random_int(900000000, 999999999);
        $this->usage = new ApiUsage();
        global $DB;
        $this->db = $DB;
    }

    protected function tearDown(): void
    {
        if (isset($this->keyId, $this->db)) {
            $this->db->Clear();
            $this->db->k = $this->keyId;
            $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'api_usage WHERE api_key_id = :k');
            // testRecordCallSwallowsErrors clamps its key to 0 and writes an empty endpoint
            $this->db->Clear();
            $this->db->ExecuteChecked("DELETE FROM " . DB_PREFIX . "api_usage WHERE api_key_id = 0 AND endpoint = ''");
        }
    }

    public function testTwoCallsOneRowCallsIsTwo(): void
    {
        $this->usage->record_call(2, $this->keyId, 'curl/8.0', '/v2/ping', 200, 20);
        (new ApiUsage())->record_call(2, $this->keyId, 'curl/8.0', '/v2/ping', 200, 450);

        $this->db->Clear();
        $this->db->k = $this->keyId;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS rows_n, SUM(calls) AS calls, MAX(ms_max) AS ms_max, SUM(ms_total) AS ms_total, '
            . 'SUM(b_lt100) AS b1, SUM(b_lt1000) AS b3 FROM ' . DB_PREFIX . 'api_usage WHERE api_key_id = :k');
        $this->assertTrue($rs->Next());
        $this->assertSame(1, (int)$rs->rows_n);
        $this->assertSame(2, (int)$rs->calls);
        $this->assertSame(450, (int)$rs->ms_max);
        $this->assertSame(470, (int)$rs->ms_total);
        $this->assertSame(1, (int)$rs->b1);
        $this->assertSame(1, (int)$rs->b3);
        $this->assertSame(2, $this->usage->calls_today($this->keyId));
    }

    public function testStatusClassesAndSanitising(): void
    {
        $this->usage->record_call(2, $this->keyId, 'jsork', '/v2/a b<script>/' . str_repeat('x', 200), 404, 5);
        $this->usage->record_call(2, $this->keyId, 'jsork', '/v2/ok', 429, 5);
        $this->usage->record_call(2, $this->keyId, 'jsork', '/v2/ok', 503, 3500);

        $summary = $this->usage->usage_summary(['key_id' => $this->keyId]);
        $this->assertSame(3, $summary['calls']);
        $this->assertSame(1, $summary['errors_4xx']);
        $this->assertSame(1, $summary['errors_5xx']);
        $this->assertSame(1, $summary['limited_429']);
        $this->assertSame(1, $summary['buckets']['ge3000']);
        $this->assertSame(3500, $summary['ms_max']);
        $this->assertIsFloat($summary['avg_ms']);

        $rows = $this->usage->usage_by_endpoint(['key_id' => $this->keyId], 10);
        $this->assertCount(2, $rows);
        $this->assertSame('/v2/ok', $rows[0]['endpoint']);
        $this->assertSame(2, $rows[0]['calls']);
        foreach ($rows as $r) {
            $this->assertMatchesRegularExpression('#^[A-Za-z0-9_./:-]{1,96}$#', $r['endpoint']);
        }
    }

    public function testGroupingReaders(): void
    {
        $this->usage->record_call(2, $this->keyId, 'jsork', '/v2/ok', 200, 5);
        $this->usage->record_call(1, $this->keyId, 'curl/8.0', '/v2/ok', 200, 5);

        $byKey = $this->usage->usage_by_key(['key_id' => $this->keyId], 5);
        $this->assertCount(1, $byKey);
        $this->assertSame($this->keyId, $byKey[0]['api_key_id']);
        $this->assertSame(2, $byKey[0]['calls']);

        $byClient = $this->usage->usage_by_client(['key_id' => $this->keyId], 5);
        $this->assertCount(2, $byClient);
        $this->assertIsString($byClient[0]['client']);

        $v1 = $this->usage->usage_summary(['key_id' => $this->keyId, 'api_version' => 1]);
        $this->assertSame(1, $v1['calls']);
        $none = $this->usage->usage_summary(['key_id' => $this->keyId, 'from' => '2000-01-01', 'to' => '2000-01-02']);
        $this->assertSame(0, $none['calls']);
    }

    public function testRecordCallSwallowsErrors(): void
    {
        $this->usage->record_call(2, -5, str_repeat("\xff", 500), '', 0, -10);
        $this->assertTrue(true);
    }
}
