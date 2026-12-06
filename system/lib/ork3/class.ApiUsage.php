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

    // ---- needs-attention panel (H-07) -------------------------------------

    public const ATTN_ERROR_5XX_RATE = 0.02;
    public const ATTN_ERROR_4XX_RATE = 0.30;
    /** Rate rules ignore a key with fewer calls than this today (one 404 is not a 100% error rate). */
    public const ATTN_MIN_CALLS = 20;
    public const ATTN_QUOTA_FRACTION = 0.90;
    public const ATTN_EXPIRY_DAYS = 14;
    public const ATTN_UNUSED_DAYS = 90;
    public const ATTN_PENDING_DAYS = 3;
    public const ATTN_GRACE_HOURS = 48;
    public const ATTN_SECRET_IN_BROWSER_DAYS = 30;
    public const ATTN_DENIED_BURST_PER_HOUR = 20;
    public const ATTN_SENSITIVE_MULTIPLE = 10;
    public const ATTN_UPSTREAM_FRACTION = 0.80;

    /**
     * Everything an admin should look at today, one item per finding, most severe first.
     * Item: rule, severity (high|medium|low), key_id (0 when not about a key), key_name,
     * actor_id (0 when not about a player), message, at (UTC time of the cause, or '').
     * "24 hours" for the usage rules is the current UTC day, the grain of ork_api_usage.
     *
     * @param int|null $now unix time (tests); default now
     * @param array $deps test seams: store (get($key)), account_state (fn(int): ?array), is_admin (fn(int): bool)
     * @return array<int,array>
     */
    public function attention_items(?int $now = null, array $deps = []): array
    {
        $now = $now ?? time();
        $items = [];
        $keys = $this->attention_keys();
        $byId = [];
        foreach ($keys as $k) {
            $byId[(int)$k['api_key_id']] = $k;
        }
        $live = array_filter($keys, fn ($k) => in_array($k['status'], ['active', 'suspended'], true));
        $add = function (string $rule, string $sev, int $key_id, int $actor_id, string $msg, string $at = '') use (&$items, $byId) {
            $items[] = [
                'rule' => $rule, 'severity' => $sev, 'key_id' => $key_id,
                'key_name' => $key_id > 0 ? (string)($byId[$key_id]['name'] ?? ('key ' . $key_id)) : '',
                'actor_id' => $actor_id, 'message' => $msg, 'at' => $at,
            ];
        };
        $today = gmdate('Y-m-d', $now);
        $since24 = gmdate('Y-m-d H:i:s', $now - 86400);
        $ts = static fn ($s) => $s === null || $s === '' ? 0 : (int)strtotime($s . ' UTC');

        // Today's usage per key: error rates and daily quota.
        foreach ($this->usage_by_key(['from' => $today, 'to' => $today], 1000) as $u) {
            $id = (int)$u['api_key_id'];
            if ($id <= 0 || !isset($byId[$id]) || $byId[$id]['status'] === 'revoked') {
                continue;
            }
            $calls = (int)$u['calls'];
            if ($calls >= self::ATTN_MIN_CALLS) {
                $r5 = $u['errors_5xx'] / $calls;
                $r4 = $u['errors_4xx'] / $calls;
                if ($r5 > self::ATTN_ERROR_5XX_RATE) {
                    $add('error_rate_5xx', 'high', $id, 0, sprintf('%.1f%% of %d calls today were server errors (5xx); the line is 2%%.', $r5 * 100, $calls));
                }
                if ($r4 > self::ATTN_ERROR_4XX_RATE) {
                    $add('error_rate_4xx', 'medium', $id, 0, sprintf('%.1f%% of %d calls today were client errors (4xx); the line is 30%%.', $r4 * 100, $calls));
                }
            }
            $quota = $this->effective_quota($byId[$id]);
            if ($quota > 0 && $calls >= $quota * self::ATTN_QUOTA_FRACTION) {
                $add('quota_near', $calls >= $quota ? 'high' : 'medium', $id, 0, sprintf('%d of %d daily calls used (%.0f%%).', $calls, $quota, $calls / $quota * 100));
            }
        }

        // Rotation grace first, so a key in grace is not also reported as expiring.
        $successors = [];
        foreach ($keys as $k) {
            if ((int)$k['rotated_from_id'] > 0 && $k['status'] === 'active') {
                $successors[(int)$k['rotated_from_id']] = true;
            }
        }
        $inGrace = [];
        foreach ($live as $k) {
            $exp = $ts($k['expires_at']);
            $id = (int)$k['api_key_id'];
            if ($exp > $now && $exp <= $now + self::ATTN_GRACE_HOURS * 3600 && isset($successors[$id])) {
                $inGrace[$id] = true;
                $add('rotation_grace_ending', 'medium', $id, 0, 'The old key of a rotation stops working ' . $this->human($k['expires_at']) . '; move the integration to its successor.', $k['expires_at']);
            }
        }
        foreach ($keys as $k) {
            $id = (int)$k['api_key_id'];
            if ($k['status'] === 'active') {
                $exp = $ts($k['expires_at']);
                if ($exp > $now && $exp <= $now + self::ATTN_EXPIRY_DAYS * 86400 && !isset($inGrace[$id])) {
                    $add('expiring', 'medium', $id, 0, 'Expires ' . $this->human($k['expires_at']) . '.', $k['expires_at']);
                }
                $ref = $ts($k['last_used_at']) ?: $ts($k['created_at']);
                if ($ref > 0 && $ref < $now - self::ATTN_UNUSED_DAYS * 86400) {
                    $add('unused', 'low', $id, 0, $k['last_used_at'] ? 'Last used ' . $this->human($k['last_used_at']) . '.' : 'Never used since it was issued.', gmdate('Y-m-d H:i:s', $ref));
                }
            }
            if ($k['status'] === 'pending' && $k['acts_as_owner'] && $ts($k['created_at']) < $now - self::ATTN_PENDING_DAYS * 86400) {
                $add('acting_pending', 'medium', $id, (int)$k['owner_mundane_id'], 'Waiting for the owner to confirm since ' . $this->human($k['created_at']) . '; it lapses after 7 days.', $k['created_at']);
            }
        }

        // Acting keys whose owner can no longer stand behind them.
        $facts = null;
        foreach ($live as $k) {
            if (!$k['acts_as_owner']) {
                continue;
            }
            $owner = (int)$k['owner_mundane_id'];
            if (isset($deps['account_state'])) {
                $st = ($deps['account_state'])($owner);
            } else {
                $facts ??= new ApiFacts();
                $st = $facts->account_state($owner);
            }
            $why = '';
            if ($st === null) {
                $why = 'The owner account no longer exists.';
            } elseif (!empty($st['restricted_now'])) {
                $why = 'The owner is restricted (suspended, in the penalty box or a Legend).';
            } elseif (empty($st['active'])) {
                $why = 'The owner account is inactive.';
            } else {
                $adminScope = false;
                foreach ($k['scopes'] as $sc) {
                    if (strpos((string)$sc, 'admin:') === 0) {
                        $adminScope = true;
                    }
                }
                $isAdmin = isset($deps['is_admin']) ? (bool)($deps['is_admin'])($owner)
                    : $owner > 0 && (new AuthorizationGate())->check($owner, AUTH_ADMIN, 0, AUTH_CREATE);
                if ($adminScope && !$isAdmin) {
                    $why = 'The key holds admin scopes but its owner is no longer an ORK admin.';
                }
            }
            if ($why !== '') {
                $add('owner_lost_authority', 'high', (int)$k['api_key_id'], $owner, $why);
            }
        }

        // Audit-driven rules.
        $d = fn (string $sql, array $p) => $this->rows($sql, $p);
        foreach ($d('SELECT api_key_id, COUNT(*) AS n, COALESCE(SUM(GREATEST(1, CAST(COALESCE(JSON_VALUE(detail, \'$.count\'), 1) AS UNSIGNED))), 0) AS hits, MAX(created_at) AS at FROM ' . DB_PREFIX . 'api_audit '
            . 'WHERE event = \'origin.denied\' AND created_at >= :since AND api_key_id > 0 GROUP BY api_key_id', ['since' => $since24]) as $r) {
            $add('origin_denied', 'medium', (int)$r['api_key_id'], 0, (int)$r['hits'] . ' call(s) refused for a disallowed origin in the last 24 hours.', (string)$r['at']);
        }
        $cut = gmdate('Y-m-d H:i:s', $now - self::ATTN_SECRET_IN_BROWSER_DAYS * 86400);
        foreach ($d('SELECT api_key_id, MAX(created_at) AS at FROM ' . DB_PREFIX . 'api_audit WHERE event = \'key.secret_in_browser\' AND created_at >= :since AND api_key_id > 0 GROUP BY api_key_id', ['since' => $cut]) as $r) {
            $id = (int)$r['api_key_id'];
            $rotated = false;
            foreach ($keys as $k) {
                if ((int)$k['rotated_from_id'] === $id && $k['status'] !== 'revoked' && $ts($k['created_at']) >= $ts((string)$r['at'])) {
                    $rotated = true;
                }
            }
            if (isset($byId[$id]) && in_array($byId[$id]['status'], ['active', 'suspended'], true) && !$rotated) {
                $add('secret_in_browser', 'high', $id, 0, 'A secret key was used from a browser. Rotate it.', (string)$r['at']);
            }
        }
        foreach ($d('SELECT api_key_id, detail, MAX(created_at) AS at FROM ' . DB_PREFIX . 'api_audit WHERE event = \'auth.login_failed\' AND created_at >= :since '
            . 'AND detail LIKE \'%"threshold":%\' GROUP BY api_key_id, detail', ['since' => $since24]) as $r) {
            $det = json_decode((string)$r['detail'], true);
            $kind = is_array($det) ? (string)($det['threshold'] ?? '') : '';
            if ($kind === 'key') {
                $add('login_failures_key', 'high', (int)$r['api_key_id'], 0, 'Failed sign-ins through this key passed ' . (int)($det['limit'] ?? 0) . ' in an hour.', (string)$r['at']);
            } elseif ($kind === 'site') {
                $add('login_failures_site', 'high', 0, 0, 'Failed API sign-ins across the whole site passed ' . (int)($det['limit'] ?? 0) . ' in an hour.', (string)$r['at']);
            }
        }
        foreach ($d('SELECT actor_mundane_id, DATE_FORMAT(created_at, \'%Y-%m-%d %H:00\') AS hr, SUM(GREATEST(1, CAST(COALESCE(JSON_VALUE(detail, \'$.count\'), 1) AS UNSIGNED))) AS n FROM ' . DB_PREFIX . 'api_audit '
            . 'WHERE event = \'authz.denied_burst\' AND created_at >= :since AND actor_mundane_id > 0 GROUP BY actor_mundane_id, hr HAVING n > ' . self::ATTN_DENIED_BURST_PER_HOUR
            . ' ORDER BY n DESC', ['since' => $since24]) as $r) {
            $add('denied_burst', 'high', 0, (int)$r['actor_mundane_id'], (int)$r['n'] . ' permission refusals in the hour from ' . $this->human($r['hr']) . ' (id-walking, or a compromised account).', (string)$r['hr']);
        }
        $this->sensitive_reads($now, $since24, $add);

        // Paid upstreams at 80% of the site-wide daily cap.
        $store = $deps['store'] ?? $this->upstream_store();
        if ($store !== null && class_exists('Ork\Api\RateLimit\Limits')) {
            foreach (['geocode' => 'geocoding', 'weather_archive' => 'weather archive'] as $up => $label) {
                $cap = \Ork\Api\RateLimit\Limits::upstreamDailyCap($up);
                try {
                    $used = (int)$store->get('rl:upstream:' . $up . ':d' . gmdate('Ymd', $now));
                } catch (\Throwable $e) {
                    $used = 0;
                }
                if ($cap > 0 && $used >= $cap * self::ATTN_UPSTREAM_FRACTION) {
                    $add('upstream_cap', $used >= $cap ? 'high' : 'medium', 0, 0, sprintf('The %s upstream has used %d of %d calls today (%.0f%%).', $label, $used, $cap, $used / $cap * 100));
                }
            }
        }

        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($items, fn ($a, $b) => [$rank[$a['severity']], $a['rule'], $a['key_id'], $a['actor_id']] <=> [$rank[$b['severity']], $b['rule'], $b['key_id'], $b['actor_id']]);
        return $items;
    }

    /** Actors whose sensitive reads in 24 hours exceed ten times their 30-day daily median (median of days with activity, at least 1). */
    private function sensitive_reads(int $now, string $since24, callable $add): void
    {
        $recent = $this->rows('SELECT actor_mundane_id, COUNT(*) AS n FROM ' . DB_PREFIX . 'api_audit WHERE event = \'request.read_sensitive\' AND created_at >= :since AND actor_mundane_id > 0 '
            . 'GROUP BY actor_mundane_id HAVING n > ' . self::ATTN_SENSITIVE_MULTIPLE, ['since' => $since24]);
        foreach ($recent as $r) {
            $actor = (int)$r['actor_mundane_id'];
            $days = $this->rows('SELECT DATE(created_at) AS d, COUNT(*) AS n FROM ' . DB_PREFIX . 'api_audit WHERE event = \'request.read_sensitive\' AND actor_mundane_id = :a '
                . 'AND created_at >= :from AND created_at < :to GROUP BY d', ['a' => $actor, 'from' => gmdate('Y-m-d H:i:s', $now - 31 * 86400), 'to' => $since24]);
            $counts = array_map(fn ($x) => (int)$x['n'], $days);
            sort($counts);
            $c = count($counts);
            $median = $c === 0 ? 0.0 : ($c % 2 ? (float)$counts[intdiv($c, 2)] : ($counts[$c / 2 - 1] + $counts[$c / 2]) / 2);
            $base = max(1.0, $median);
            if ((int)$r['n'] > self::ATTN_SENSITIVE_MULTIPLE * $base) {
                $add('sensitive_reads', 'high', 0, $actor, sprintf('%d sensitive reads in 24 hours; their usual daily median is %s.', (int)$r['n'], rtrim(rtrim(number_format($median, 1), '0'), '.') ?: '0'));
            }
        }
    }

    /** "Dec 15, 2026 8:10 PM UTC" from a UTC datetime string. */
    private function human(string $utc): string
    {
        $t = strtotime($utc . ' UTC');
        return $t === false ? $utc : gmdate('M j, Y g:i A', $t) . ' UTC';
    }

    private function effective_quota(array $key): int
    {
        if ((int)$key['quota_per_day'] > 0) {
            return (int)$key['quota_per_day'];
        }
        if (!class_exists('Ork\Api\RateLimit\Limits')) {
            return 0;
        }
        return \Ork\Api\RateLimit\Limits::forKeyType((string)$key['key_type'])['day'];
    }

    /** @return array<int,array> every key record (no secrets), paged through ApiKey::list_keys */
    private function attention_keys(): array
    {
        $out = [];
        $after = 0;
        $domain = new ApiKey();
        do {
            $page = $domain->list_keys([], 500, $after);
            foreach ($page as $k) {
                $out[] = $k;
                $after = max($after, (int)$k['api_key_id']);
            }
        } while (count($page) === 500);
        return $out;
    }

    private function upstream_store()
    {
        $mc = (isset(Ork3::$Lib) && isset(Ork3::$Lib->ghettocache)) ? (Ork3::$Lib->ghettocache->memcache ?? null) : null;
        return is_object($mc) && method_exists($mc, 'get') ? $mc : null;
    }

    /** @return array<int,array<string,mixed>> */
    private function rows(string $sql, array $params): array
    {
        $this->db->Clear();
        foreach ($params as $k => $v) {
            $this->db->$k = $v;
        }
        $rs = $this->db->DataSet($sql);
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiUsage query failed: SQLSTATE ' . $err[1]);
        }
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = $rs->CurrentFieldSet();
        }
        return $out;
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
