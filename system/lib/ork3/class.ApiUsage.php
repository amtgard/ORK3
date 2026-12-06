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

    // ---- v1 usage and readiness (V-10) ----------------------------------------------------
    // Information for the ORK-admin retirement dashboard. It measures; it never schedules
    // anything (decision U2: v1 is deprecated, with no Sunset date). v1 rows are
    // ork_api_usage rows with api_version = 1; v2 rows have api_version = 2.

    /** First-party client label written by V1ClientLabel. Telemetry only: a non-browser client can forge it. */
    public const V1_FIRST_PARTY = 'ORK-Web';

    /** Named consumers (Phase 7 criteria) and the client-label pattern that identifies each. */
    public const V1_CONSUMERS = [
        'mORK' => '/^mork/i',
        'jsork' => '/jsork/i',
        'Listmancer' => '/listmancer/i',
        'BlackspireWaiver' => '/blackspire/i',
        'IdP' => '/idp/i',
        'felfrost.ca' => '/felfrost/i',
    ];

    /** Method or operation names that start a write; everything else counts as a read. An estimate. */
    private const V1_WRITE_PREFIX = '/^(?:add|create|update|set|remove|delete|move|merge|transfer|revoke|reset|save|submit|approve|reject|grant|cancel|close|import|upload|rename|assign|register|restore|ban|unban|send|stage|unstage|skip|pass|reorder|finalize|mark|copy|apply|reconcile|prepopulate|bulk|claim|destroy|replace|toggle|publish|unpublish|resume|suspend|rotate|issue|vote|rsvp|post|put|patch|clone|lock|unlock|retire|attach|detach|link|unlink|undo|activate|deactivate|enable|disable|accept|decline|confirm|complete|enroll|withdraw|waive|record|invite|change|begin|useattendancelink)(?![a-z])/';

    /** Percentage targets and window lengths of the Phase 7 criteria (plan 02-phase-7, section 2). */
    public const V1_TARGETS = [
        'keyed_pct' => 95.0, 'keyed_days' => 14, 'unkeyed_max_pct' => 5.0,
        'mutations_max_pct' => 1.0, 'mutations_days' => 30,
        'v2_pct' => 99.0, 'v2_days' => 30,
        'third_party_max_pct' => 1.0, 'third_party_days' => 30,
        'web_zero_days' => 14,
    ];

    /**
     * v1 traffic over the last $days UTC days (today included).
     *
     * @param int|null $now unix time, for tests
     * @param array<string,list<string>>|null $map v1 Class/Method => successor operation ids; null reads generated/v1-map.json
     * @return array{days:int,from:string,to:string,totals:array,by_client:array,by_key:array,party:array,consumers:array,no_successor:array}
     */
    public function v1_readiness(int $days, ?array $map = null, ?int $now = null): array
    {
        $days = max(1, min(366, $days));
        $now = $now ?? time();
        [$from, $to] = [gmdate('Y-m-d', $now - ($days - 1) * 86400), gmdate('Y-m-d', $now)];
        $map = $this->v1_successors($map);

        $v1 = $v2 = 0;
        $clients = [];
        $keys = [];
        $consumers = [];
        foreach (array_keys(self::V1_CONSUMERS) as $name) {
            $consumers[$name] = ['name' => $name, 'v1_calls' => 0, 'v2_calls' => 0, 'v1_keyed_calls' => 0];
        }
        foreach ($this->v1_rows('api_version, client, api_key_id', $from, $to) as $r) {
            $calls = (int)$r['calls'];
            $name = $this->v1_consumer_of((string)$r['client']);
            if ((int)$r['api_version'] === 2) {
                $v2 += $calls;
                if ($name !== null) {
                    $consumers[$name]['v2_calls'] += $calls;
                }
                continue;
            }
            if ((int)$r['api_version'] !== 1) {
                continue;
            }
            $v1 += $calls;
            $c = (string)$r['client'];
            $kid = (int)$r['api_key_id'];
            $clients[$c] ??= ['client' => $c, 'calls' => 0, 'errors' => 0, 'keyed_calls' => 0, 'first_party' => $c === self::V1_FIRST_PARTY, 'consumer' => $name];
            $clients[$c]['calls'] += $calls;
            $clients[$c]['errors'] += (int)$r['errors_4xx'] + (int)$r['errors_5xx'] + (int)$r['limited_429'];
            $keys[$kid] ??= ['api_key_id' => $kid, 'calls' => 0, 'errors' => 0];
            $keys[$kid]['calls'] += $calls;
            $keys[$kid]['errors'] += (int)$r['errors_4xx'] + (int)$r['errors_5xx'] + (int)$r['limited_429'];
            if ($kid > 0) {
                $clients[$c]['keyed_calls'] += $calls;
                if ($name !== null) {
                    $consumers[$name]['v1_keyed_calls'] += $calls;
                }
            }
            if ($name !== null) {
                $consumers[$name]['v1_calls'] += $calls;
            }
        }
        $first = $third = 0;
        foreach ($clients as $c) {
            $c['first_party'] ? $first += $c['calls'] : $third += $c['calls'];
        }
        $all = $v1 + $v2;
        $by_client = array_values($clients);
        usort($by_client, static fn ($a, $b) => $b['calls'] <=> $a['calls'] ?: strcmp($a['client'], $b['client']));
        foreach ($by_client as &$c) {
            $c['share_of_v1'] = self::v1_pct($c['calls'], $v1);
            $c['share_of_total'] = self::v1_pct($c['calls'], $all);
        }
        unset($c);
        $by_key = array_values($keys);
        usort($by_key, static fn ($a, $b) => $b['calls'] <=> $a['calls'] ?: $a['api_key_id'] <=> $b['api_key_id']);
        foreach ($by_key as &$k) {
            $k['share_of_v1'] = self::v1_pct($k['calls'], $v1);
            $k['share_of_total'] = self::v1_pct($k['calls'], $all);
        }
        unset($k);
        foreach ($consumers as &$c) {
            $c['v2_percent'] = self::v1_pct($c['v2_calls'], $c['v1_calls'] + $c['v2_calls']);
            $c['keyed_percent'] = self::v1_pct($c['v1_keyed_calls'], $c['v1_calls']);
        }
        unset($c);

        $no_successor = [];
        foreach ($this->v1_endpoint_rows(1, $from, $to) as $e) {
            $ep = (string)$e['endpoint'];
            if (empty($map[strtolower($ep)])) {
                $no_successor[] = ['endpoint' => $ep, 'calls' => (int)$e['calls'], 'mutating' => self::v1_is_write($ep)];
            }
        }
        usort($no_successor, static fn ($a, $b) => $b['calls'] <=> $a['calls'] ?: strcmp($a['endpoint'], $b['endpoint']));

        return [
            'days' => $days, 'from' => $from, 'to' => $to,
            'totals' => ['v1' => $v1, 'v2' => $v2, 'all' => $all, 'v1_share' => self::v1_pct($v1, $all)],
            'by_client' => $by_client,
            'by_key' => $by_key,
            'party' => [
                'first_party' => $first, 'third_party' => $third,
                'first_party_share_of_v1' => self::v1_pct($first, $v1), 'third_party_share_of_v1' => self::v1_pct($third, $v1),
                'third_party_share_of_total' => self::v1_pct($third, $all),
            ],
            'consumers' => array_values($consumers),
            'no_successor' => $no_successor,
        ];
    }

    /**
     * Each Phase 7 retirement criterion with its current measurement. Information only: nothing here
     * schedules a stage, and "met" says only whether the number is on the right side of the plan's threshold.
     *
     * @return array<int,array{id:string,stage:string,label:string,target:string,value:?string,met:?bool,detail:array}>
     */
    public function v1_criteria(?array $map = null, ?int $now = null): array
    {
        $T = self::V1_TARGETS;
        $now = $now ?? time();
        $map = $this->v1_successors($map);
        $to = gmdate('Y-m-d', $now);
        $win = static fn (int $d): string => gmdate('Y-m-d', $now - ($d - 1) * 86400);

        // Keyed (14 days)
        $r14 = $this->v1_readiness($T['keyed_days'], $map, $now);
        $keyed_detail = [];
        $keyed_ok = true;
        foreach ($r14['consumers'] as $c) {
            $has = $c['v1_calls'] > 0;
            $keyed_detail[] = ['label' => $c['name'], 'value' => $has ? $c['keyed_percent'] . '% of ' . $c['v1_calls'] . ' v1 calls' : 'no v1 calls'];
            if ($has && $c['keyed_percent'] < $T['keyed_pct']) {
                $keyed_ok = false;
            }
        }
        $unkeyed = 0;
        foreach ($r14['by_client'] as $c) {
            if (!$c['first_party']) {
                $unkeyed += $c['calls'] - $c['keyed_calls'];
            }
        }
        $unkeyed_pct = self::v1_pct($unkeyed, $r14['totals']['v1']);

        // 30 days: mutations, consumers on v2
        $r30 = $this->v1_readiness($T['v2_days'], $map, $now);
        $v1_mut = $v2_mut = 0;
        foreach ($this->v1_endpoint_rows(1, $win($T['mutations_days']), $to) as $e) {
            if (self::v1_is_write((string)$e['endpoint'])) {
                $v1_mut += (int)$e['calls'];
            }
        }
        foreach ($this->v1_endpoint_rows(2, $win($T['mutations_days']), $to) as $e) {
            if (self::v1_is_write((string)$e['endpoint'])) {
                $v2_mut += (int)$e['calls'];
            }
        }
        $mut_pct = self::v1_pct($v1_mut, $v1_mut + $v2_mut);
        $v2_detail = [];
        $v2_ok = true;
        foreach ($r30['consumers'] as $c) {
            $has = ($c['v1_calls'] + $c['v2_calls']) > 0;
            $v2_detail[] = ['label' => $c['name'], 'value' => $has ? $c['v2_percent'] . '% of ' . ($c['v1_calls'] + $c['v2_calls']) . ' calls' : 'no calls'];
            if ($has && $c['v2_percent'] < $T['v2_pct']) {
                $v2_ok = false;
            }
        }

        // 90 days: methods without a successor
        $r90 = $this->v1_readiness(90, $map, $now);
        $orphans = $r90['no_successor'];
        $orphan_writes = array_values(array_filter($orphans, static fn ($o) => $o['mutating']));

        // Daily streaks
        $since = $this->v1_first_day();
        $daily = $this->v1_daily($win(90), $to);
        $third_streak = $web_streak = 0;
        $third_open = $web_open = true;
        for ($i = 0, $t = strtotime($to . ' UTC'); $i < 90; $i++, $t -= 86400) {
            $day = gmdate('Y-m-d', $t);
            if ($since === null || $day < $since) {
                break;
            }
            $d = $daily[$day] ?? ['web' => 0, 'third' => 0, 'all' => 0];
            if ($third_open) {
                if ($d['all'] == 0 || $d['third'] / $d['all'] * 100 < $T['third_party_max_pct']) {
                    $third_streak++;
                } else {
                    $third_open = false;
                }
            }
            if ($web_open) {
                if ($d['web'] === 0) {
                    $web_streak++;
                } else {
                    $web_open = false;
                }
            }
        }

        $item = static fn (string $id, string $stage, string $label, string $target, ?string $value, ?bool $met, array $detail = []): array
            => ['id' => $id, 'stage' => $stage, 'label' => $label, 'target' => $target, 'value' => $value, 'met' => $met, 'detail' => $detail];
        return [
            $item('keyed_consumers', 'Keyed', 'Named consumers send a key on their v1 calls', 'at least ' . $T['keyed_pct'] . '% for ' . $T['keyed_days'] . ' days, each', $keyed_ok ? 'all at target' : 'some below target', $keyed_ok, $keyed_detail),
            $item('keyed_unkeyed', 'Keyed', 'Unkeyed non-browser traffic, share of v1 calls', 'under ' . $T['unkeyed_max_pct'] . '%', $unkeyed_pct . '% (' . $unkeyed . ' of ' . $r14['totals']['v1'] . ' calls, last ' . $T['keyed_days'] . ' days)', $unkeyed_pct < $T['unkeyed_max_pct']),
            $item('keyed_outreach', 'Keyed', 'The outreach notice went out at least 60 days earlier', '60 days', 'Not recorded here', null),
            $item('ro_mutations', 'Read-only', 'v1 mutating calls, share of all API mutations (estimated from method names)', 'under ' . $T['mutations_max_pct'] . '% for ' . $T['mutations_days'] . ' days', $mut_pct . '% (' . $v1_mut . ' v1 of ' . ($v1_mut + $v2_mut) . ', ' . $T['mutations_days'] . '-day total)', $mut_pct < $T['mutations_max_pct']),
            $item('ro_orphans', 'Read-only', 'v1 mutating methods with traffic in 90 days and no v2 successor', '0', (string)count($orphan_writes), count($orphan_writes) === 0, array_map(static fn ($o) => ['label' => $o['endpoint'], 'value' => $o['calls'] . ' calls'], array_slice($orphan_writes, 0, 10))),
            $item('sunset_orphans', 'Sunset', 'v1 methods with traffic in 90 days and no v2 successor', '0', (string)count($orphans), count($orphans) === 0, array_map(static fn ($o) => ['label' => $o['endpoint'], 'value' => $o['calls'] . ' calls'], array_slice($orphans, 0, 10))),
            $item('sunset_consumers', 'Sunset', 'Named consumers make their calls on v2', 'at least ' . $T['v2_pct'] . '% for ' . $T['v2_days'] . ' days, each', $v2_ok ? 'all at target' : 'some below target', $v2_ok, $v2_detail),
            $item('sunset_third_party', 'Sunset', 'Third-party v1 traffic, share of total API calls', 'under ' . $T['third_party_max_pct'] . '% for ' . $T['third_party_days'] . ' consecutive days', $r30['party']['third_party_share_of_total'] . '% over the last ' . $T['third_party_days'] . ' days; ' . $third_streak . ' day(s) in a row under the line' . ($since === null ? ' (no v1 usage recorded yet)' : ''), $third_streak >= $T['third_party_days']),
            $item('sunset_first_party', 'Sunset', 'First-party v1 traffic (ORK-Web) is zero', $T['web_zero_days'] . ' days in a row', $web_streak . ' day(s) with none in a row' . ($since === null ? ' (no v1 usage recorded yet)' : ''), $web_streak >= $T['web_zero_days']),
            $item('sunset_mork', 'Sunset', 'Old mORK versions on v1 are below an agreed share of sessions', 'agreed share', 'Needs app-version data; not measured here', null),
            $item('sunset_brownouts', 'Sunset', 'Brown-outs run without an unresolved consumer escalation', 'at least 3', 'Not recorded here', null),
        ];
    }

    /** Day the oldest v1 usage row was recorded (Y-m-d), or null when there is none. */
    private function v1_first_day(): ?string
    {
        $rows = $this->v1_query('SELECT MIN(day) AS d FROM ' . DB_PREFIX . 'api_usage WHERE api_version = 1', []);
        return !empty($rows[0]['d']) ? (string)$rows[0]['d'] : null;
    }

    /** @return array<string,array{web:int,third:int,all:int}> per UTC day */
    private function v1_daily(string $from, string $to): array
    {
        $rows = $this->v1_query(
            'SELECT day, api_version, (client = :web) AS web, SUM(calls) AS calls FROM ' . DB_PREFIX . 'api_usage '
            . 'WHERE day >= :from AND day <= :to GROUP BY day, api_version, web',
            ['web' => self::V1_FIRST_PARTY, 'from' => $from, 'to' => $to]
        );
        $out = [];
        foreach ($rows as $r) {
            $d = (string)$r['day'];
            $out[$d] ??= ['web' => 0, 'third' => 0, 'all' => 0];
            $n = (int)$r['calls'];
            $out[$d]['all'] += $n;
            if ((int)$r['api_version'] === 1) {
                (int)$r['web'] === 1 ? $out[$d]['web'] += $n : $out[$d]['third'] += $n;
            }
        }
        return $out;
    }

    /** Calls grouped by the given columns, over the day range, for api_version 1 and 2. */
    private function v1_rows(string $group, string $from, string $to): array
    {
        return $this->v1_query(
            'SELECT ' . $group . ', COALESCE(SUM(calls),0) AS calls, COALESCE(SUM(errors_4xx),0) AS errors_4xx, '
            . 'COALESCE(SUM(errors_5xx),0) AS errors_5xx, COALESCE(SUM(limited_429),0) AS limited_429 FROM ' . DB_PREFIX . 'api_usage '
            . 'WHERE day >= :from AND day <= :to AND api_version IN (1, 2) GROUP BY ' . $group,
            ['from' => $from, 'to' => $to]
        );
    }

    private function v1_endpoint_rows(int $version, string $from, string $to): array
    {
        return $this->v1_query(
            'SELECT endpoint, COALESCE(SUM(calls),0) AS calls FROM ' . DB_PREFIX . 'api_usage '
            . 'WHERE day >= :from AND day <= :to AND api_version = :v GROUP BY endpoint',
            ['from' => $from, 'to' => $to, 'v' => $version]
        );
    }

    /** One bound read: Clear, bind, DataSet, collect rows as arrays. */
    private function v1_query(string $sql, array $params): array
    {
        $this->db->Clear();
        foreach ($params as $k => $v) {
            $this->db->{$k} = $v;
        }
        $rs = $this->db->DataSet($sql);
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = (array)$rs->CurrentFieldSet();
        }
        return $out;
    }

    private static function v1_pct(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 2) : 0.0;
    }

    private static function v1_is_write(string $endpoint): bool
    {
        $m = strpos($endpoint, '/') !== false ? substr($endpoint, strrpos($endpoint, '/') + 1) : $endpoint;
        return preg_match(self::V1_WRITE_PREFIX, lcfirst($m)) === 1;
    }

    private function v1_consumer_of(string $client): ?string
    {
        foreach (self::V1_CONSUMERS as $name => $re) {
            if (preg_match($re, $client)) {
                return $name;
            }
        }
        return null;
    }

    /** @return array<string,list<string>> lower-cased Class/Method => successor operation ids */
    private function v1_successors(?array $map): array
    {
        if ($map === null) {
            // A fixed local file (the generated successor map), never a caller-supplied target.
            $data = is_file(dirname(__DIR__, 3) . '/orkservice/Api/generated/v1-map.json')
                ? json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/orkservice/Api/generated/v1-map.json'), true) : null;
            $map = is_array($data) ? $data : [];
        }
        $out = [];
        foreach ($map as $k => $v) {
            $out[strtolower((string)$k)] = array_values((array)$v);
        }
        return $out;
    }
}
