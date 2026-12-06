<?php

/**
 * API v2 usage counters: one row per (UTC day, API version, key, client,
 * endpoint) in ork_api_usage, upserted per request. Day boundaries are UTC,
 * the same as the rate limiter's day windows (F-09).
 *
 * Counter semantics: every call counts in `calls`; a 429 counts in
 * `limited_429` only, other 4xx in `errors_4xx`, 5xx in `errors_5xx`.
 */
class ApiUsage extends Ork3
{
    public const ENDPOINT_MAX = 96;
    public const CLIENT_MAX = 40;

    /**
     * Upsert one request into today's bucket. Swallows every error: usage
     * accounting must never fail a request.
     */
    public function record_call(int $api_version, int $key_id, string $client, string $endpoint, int $status, int $ms): void
    {
        try {
            $endpoint = substr(preg_replace('/[^A-Za-z0-9_.\/:-]/', '', $endpoint) ?? '', 0, self::ENDPOINT_MAX);
            $client = (string)ork_session_client_label($client);
            if (function_exists('mb_substr')) {
                $client = mb_substr($client, 0, self::CLIENT_MAX, 'UTF-8');
            } else {
                $client = substr($client, 0, self::CLIENT_MAX);
            }
            $ms = max(0, $ms);
            $is429 = $status === 429 ? 1 : 0;
            $is4xx = ($status >= 400 && $status < 500 && !$is429) ? 1 : 0;
            $is5xx = ($status >= 500 && $status < 600) ? 1 : 0;

            $this->db->Clear();
            $this->db->day = gmdate('Y-m-d');
            $this->db->api_version = max(0, min(255, $api_version));
            $this->db->api_key_id = max(0, $key_id);
            $this->db->client = $client;
            $this->db->endpoint = $endpoint;
            $this->db->e4 = $is4xx;
            $this->db->e5 = $is5xx;
            $this->db->l429 = $is429;
            $this->db->ms = $ms;
            $this->db->msmax = min($ms, 4294967295);
            $this->db->b1 = $ms < 100 ? 1 : 0;
            $this->db->b2 = ($ms >= 100 && $ms < 300) ? 1 : 0;
            $this->db->b3 = ($ms >= 300 && $ms < 1000) ? 1 : 0;
            $this->db->b4 = ($ms >= 1000 && $ms < 3000) ? 1 : 0;
            $this->db->b5 = $ms >= 3000 ? 1 : 0;
            $ok = $this->db->ExecuteChecked(
                'INSERT INTO ' . DB_PREFIX . 'api_usage '
                . '(day, api_version, api_key_id, client, endpoint, calls, errors_4xx, errors_5xx, limited_429, '
                . 'ms_total, ms_max, b_lt100, b_lt300, b_lt1000, b_lt3000, b_ge3000) '
                . 'VALUES (:day, :api_version, :api_key_id, :client, :endpoint, 1, :e4, :e5, :l429, '
                . ':ms, :msmax, :b1, :b2, :b3, :b4, :b5) '
                . 'ON DUPLICATE KEY UPDATE calls = calls + 1, '
                . 'errors_4xx = errors_4xx + VALUES(errors_4xx), errors_5xx = errors_5xx + VALUES(errors_5xx), '
                . 'limited_429 = limited_429 + VALUES(limited_429), ms_total = ms_total + VALUES(ms_total), '
                . 'ms_max = GREATEST(ms_max, VALUES(ms_max)), b_lt100 = b_lt100 + VALUES(b_lt100), '
                . 'b_lt300 = b_lt300 + VALUES(b_lt300), b_lt1000 = b_lt1000 + VALUES(b_lt1000), '
                . 'b_lt3000 = b_lt3000 + VALUES(b_lt3000), b_ge3000 = b_ge3000 + VALUES(b_ge3000)'
            );
            if (!$ok) {
                error_log('ApiUsage: record_call failed version=' . $api_version . ' key_id=' . $key_id);
            }
        } catch (\Throwable $e) {
            // swallowed by contract
        }
    }

    /** Calls recorded for the key since 00:00 UTC today (all versions, clients and endpoints). */
    public function calls_today(int $key_id): int
    {
        $this->db->Clear();
        $this->db->day = gmdate('Y-m-d');
        $this->db->api_key_id = max(0, $key_id);
        $rs = $this->db->DataSet(
            'SELECT COALESCE(SUM(calls), 0) AS n FROM ' . DB_PREFIX . 'api_usage WHERE day = :day AND api_key_id = :api_key_id'
        );
        return ($rs && $rs->Next()) ? (int)$rs->n : 0;
    }

    /**
     * Totals over the filtered rows.
     *
     * @param array $filters from/to (Y-m-d, inclusive), api_version, key_id, client, endpoint
     * @return array{calls:int,errors_4xx:int,errors_5xx:int,limited_429:int,ms_total:int,ms_max:int,avg_ms:float,buckets:array<string,int>}
     */
    public function usage_summary(array $filters): array
    {
        $out = [
            'calls' => 0, 'errors_4xx' => 0, 'errors_5xx' => 0, 'limited_429' => 0,
            'ms_total' => 0, 'ms_max' => 0, 'avg_ms' => 0.0,
            'buckets' => ['lt100' => 0, 'lt300' => 0, 'lt1000' => 0, 'lt3000' => 0, 'ge3000' => 0],
        ];
        $this->db->Clear();
        $where = $this->where($filters);
        $rs = $this->db->DataSet('SELECT ' . $this->aggregates() . ' FROM ' . DB_PREFIX . 'api_usage' . $where);
        if ($rs && $rs->Next()) {
            $row = $this->typed($rs);
            unset($row['group_value']);
            $out = array_merge($out, $row);
        }
        return $out;
    }

    /** @return array<int,array> rows grouped by endpoint, busiest first */
    public function usage_by_endpoint(array $filters, int $limit): array
    {
        return $this->grouped('endpoint', $filters, $limit);
    }

    /** @return array<int,array> rows grouped by api_key_id, busiest first */
    public function usage_by_key(array $filters, int $limit): array
    {
        return $this->grouped('api_key_id', $filters, $limit);
    }

    /** @return array<int,array> rows grouped by client label, busiest first */
    public function usage_by_client(array $filters, int $limit): array
    {
        return $this->grouped('client', $filters, $limit);
    }

    /**
     * Distinct v1 endpoint names ("Class/Method") with any recorded call in the last $days days,
     * from the v1 rows of ork_api_usage and from the older ork_api_tally. Names only: no counts,
     * clients or keys leave this method (the v1 reference page lists methods, not volumes).
     * Returns an empty list when neither table can be read.
     *
     * @return list<string>
     */
    public function v1_traffic_endpoints(int $days = 90): array
    {
        $days = max(1, min(365, $days));
        $names = [];
        $queries = [
            'SELECT DISTINCT endpoint FROM ' . DB_PREFIX . 'api_usage WHERE api_version = 1 AND day >= DATE_SUB(CURDATE(), INTERVAL ' . (int)$days . ' DAY)',
            'SELECT DISTINCT endpoint FROM ' . DB_PREFIX . 'api_tally WHERE day >= DATE_SUB(CURDATE(), INTERVAL ' . (int)$days . ' DAY)',
        ];
        foreach ($queries as $sql) {
            try {
                $this->db->Clear();
                $rs = $this->db->DataSet($sql);
                while ($rs && $rs->Next()) {
                    $name = (string)$rs->endpoint;
                    if ($name !== '' && strpos($name, '/') !== false) {
                        $names[$name] = true;
                    }
                }
            } catch (\Throwable $e) {
                // a missing table must not take the page down
            }
        }
        return array_keys($names);
    }

    private function aggregates(): string
    {
        return 'COALESCE(SUM(calls),0) AS calls, COALESCE(SUM(errors_4xx),0) AS errors_4xx, '
            . 'COALESCE(SUM(errors_5xx),0) AS errors_5xx, COALESCE(SUM(limited_429),0) AS limited_429, '
            . 'COALESCE(SUM(ms_total),0) AS ms_total, COALESCE(MAX(ms_max),0) AS ms_max, '
            . 'COALESCE(SUM(b_lt100),0) AS b_lt100, COALESCE(SUM(b_lt300),0) AS b_lt300, '
            . 'COALESCE(SUM(b_lt1000),0) AS b_lt1000, COALESCE(SUM(b_lt3000),0) AS b_lt3000, '
            . 'COALESCE(SUM(b_ge3000),0) AS b_ge3000';
    }

    private function typed($rs): array
    {
        $calls = (int)$rs->calls;
        $ms_total = (int)$rs->ms_total;
        return [
            'calls' => $calls,
            'errors_4xx' => (int)$rs->errors_4xx,
            'errors_5xx' => (int)$rs->errors_5xx,
            'limited_429' => (int)$rs->limited_429,
            'ms_total' => $ms_total,
            'ms_max' => (int)$rs->ms_max,
            'avg_ms' => $calls > 0 ? round($ms_total / $calls, 1) : 0.0,
            'buckets' => [
                'lt100' => (int)$rs->b_lt100, 'lt300' => (int)$rs->b_lt300, 'lt1000' => (int)$rs->b_lt1000,
                'lt3000' => (int)$rs->b_lt3000, 'ge3000' => (int)$rs->b_ge3000,
            ],
        ];
    }

    private function grouped(string $column, array $filters, int $limit): array
    {
        $limit = max(1, min(1000, $limit));
        $this->db->Clear();
        $where = $this->where($filters);
        $rs = $this->db->DataSet(
            'SELECT ' . $column . ' AS group_value, ' . $this->aggregates() . ' FROM ' . DB_PREFIX . 'api_usage'
            . $where . ' GROUP BY ' . $column . ' ORDER BY calls DESC, ' . $column . ' ASC LIMIT ' . $limit
        );
        $rows = [];
        while ($rs && $rs->Next()) {
            $row = $this->typed($rs);
            $key = $column === 'api_key_id' ? 'api_key_id' : $column;
            $row = [$key => $column === 'api_key_id' ? (int)$rs->group_value : (string)$rs->group_value] + $row;
            $rows[] = $row;
        }
        return $rows;
    }

    /** Builds a WHERE clause and binds its values on $this->db (callers Clear() first). */
    private function where(array $filters): string
    {
        $parts = [];
        foreach (['from' => '>=', 'to' => '<='] as $name => $op) {
            $v = isset($filters[$name]) ? (string)$filters[$name] : '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $this->db->{'f_' . $name} = $v;
                $parts[] = 'day ' . $op . ' :f_' . $name;
            }
        }
        if (isset($filters['api_version']) && $filters['api_version'] !== '') {
            $this->db->f_version = (int)$filters['api_version'];
            $parts[] = 'api_version = :f_version';
        }
        if (isset($filters['key_id']) && $filters['key_id'] !== '') {
            $this->db->f_key = (int)$filters['key_id'];
            $parts[] = 'api_key_id = :f_key';
        }
        if (isset($filters['client']) && $filters['client'] !== '') {
            $this->db->f_client = (string)$filters['client'];
            $parts[] = 'client = :f_client';
        }
        if (isset($filters['endpoint']) && $filters['endpoint'] !== '') {
            $this->db->f_endpoint = (string)$filters['endpoint'];
            $parts[] = 'endpoint = :f_endpoint';
        }
        return $parts ? ' WHERE ' . implode(' AND ', $parts) : '';
    }
}
