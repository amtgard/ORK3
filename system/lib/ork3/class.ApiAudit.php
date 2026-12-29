<?php

/**
 * API v2 audit trail (ork_api_audit, overview 6.6).
 *
 * Ordinary events are one row each. Burst and failure events (BURST_EVENTS) are
 * aggregated per minute per (event, key, IP-or-username bucket) in memcached and
 * flushed as one row whose detail carries a `count`: the first write_event for
 * the same aggregate in a later minute writes the previous minute's row, and
 * bin/api-maintenance.php (through purge_expired) flushes whatever is left.
 *
 * Times are UTC. Redaction uses the one list on Dangeraudit::REDACTED_KEYS.
 */
class ApiAudit extends Ork3
{
    public const BURST_EVENTS = [
        'auth.denied_burst', 'auth.login_failed', 'auth.login_locked', 'auth.login_ip_limited',
        'authz.denied_burst', 'origin.denied', 'key.secret_in_browser',
    ];

    // Longer than the daily maintenance flush with a day of margin, so a burst
    // that is not followed by another write is still there when cron runs.
    private const COUNTER_TTL = 259200;
    private const FLUSH_LOCK_TTL = 120;
    private const INDEX_LOCK_TTL = 5;
    private const DETAIL_MAX = 60000;

    /** @var object|null memcached-like: get, set, add, increment, delete */
    private $store;
    /** @var callable|null returns the current unix time */
    private $clock;
    private bool $storeResolved = false;

    /**
     * @param object|null $store memcached-like store for burst aggregation; default is GhettoCache's Memcached
     * @param callable|null $clock returns the unix time (tests)
     */
    public function __construct($store = null, $clock = null)
    {
        parent::__construct();
        $this->store = $store;
        $this->storeResolved = $store !== null;
        $this->clock = $clock;
    }

    /**
     * Record an event. Never throws.
     *
     * @param array $fields api_key_id, actor_mundane_id, operation, target, status, request_id, ip,
     *                      detail (array), bucket (burst events: IP or username bucket, defaults to ip)
     */
    public function write_event(string $event, array $fields): void
    {
        try {
            $row = $this->normalise($event, $fields);
            if (in_array($row['event'], self::BURST_EVENTS, true)) {
                $store = $this->store();
                if ($store !== null) {
                    $bucket = isset($fields['bucket']) ? (string)$fields['bucket'] : $row['ip'];
                    if ($this->aggregate($store, $row, $bucket)) {
                        return;
                    }
                }
            }
            $this->insert($row, $this->now());
        } catch (\Throwable $e) {
            // swallowed by contract
        }
    }

    /**
     * Newest first.
     *
     * @param array $filters event, key_id, actor_id, request_id, from, to (Y-m-d, inclusive, UTC)
     * @param int $before_id only rows with a smaller id (0 = from the newest)
     * @return array<int,array>
     */
    public function list_events(array $filters, int $limit, int $before_id): array
    {
        $limit = max(1, min(500, $limit));
        $this->db->Clear();
        $parts = [];
        if (isset($filters['event']) && $filters['event'] !== '') {
            $this->db->f_event = (string)$filters['event'];
            $parts[] = 'event = :f_event';
        }
        if (isset($filters['key_id']) && $filters['key_id'] !== '') {
            $this->db->f_key = (int)$filters['key_id'];
            $parts[] = 'api_key_id = :f_key';
        }
        if (isset($filters['actor_id']) && $filters['actor_id'] !== '') {
            $this->db->f_actor = (int)$filters['actor_id'];
            $parts[] = 'actor_mundane_id = :f_actor';
        }
        if (isset($filters['request_id']) && $filters['request_id'] !== '') {
            $this->db->f_request = (string)$filters['request_id'];
            $parts[] = 'request_id = :f_request';
        }
        if (isset($filters['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['from'])) {
            $this->db->f_from = $filters['from'] . ' 00:00:00';
            $parts[] = 'created_at >= :f_from';
        }
        if (isset($filters['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['to'])) {
            $this->db->f_to = $filters['to'] . ' 23:59:59';
            $parts[] = 'created_at <= :f_to';
        }
        if ($before_id > 0) {
            $this->db->f_before = $before_id;
            $parts[] = 'api_audit_id < :f_before';
        }
        $rs = $this->db->DataSet(
            'SELECT api_audit_id, created_at, event, api_key_id, actor_mundane_id, operation, target, status, request_id, ip, detail '
            . 'FROM ' . DB_PREFIX . 'api_audit' . ($parts ? ' WHERE ' . implode(' AND ', $parts) : '')
            . ' ORDER BY api_audit_id DESC LIMIT ' . $limit
        );
        $rows = [];
        while ($rs && $rs->Next()) {
            $detail = json_decode((string)$rs->detail, true);
            $rows[] = [
                'api_audit_id' => (int)$rs->api_audit_id,
                'created_at' => (string)$rs->created_at,
                'event' => (string)$rs->event,
                'api_key_id' => (int)$rs->api_key_id,
                'actor_mundane_id' => (int)$rs->actor_mundane_id,
                'operation' => (string)$rs->operation,
                'target' => (string)$rs->target,
                'status' => (int)$rs->status,
                'request_id' => (string)$rs->request_id,
                'ip' => (string)$rs->ip,
                'detail' => is_array($detail) ? $detail : [],
            ];
        }
        return $rows;
    }

    /**
     * Retention (overview 6.6): flush pending burst aggregates, delete rows older
     * than $days, truncate the ip column to /24 (IPv4) or /48 (IPv6) after
     * $ip_truncate_days. Returns the number of rows deleted.
     */
    public function purge_expired(int $days = 400, int $ip_truncate_days = 90): int
    {
        $this->flush_pending();

        $deleted = 0;
        $cutoff = gmdate('Y-m-d H:i:s', $this->now() - max(1, $days) * 86400);
        for ($guard = 0; $guard < 10000; $guard++) {
            $this->db->Clear();
            $this->db->cutoff = $cutoff;
            $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'api_audit WHERE created_at < :cutoff');
            $n = ($rs && $rs->Next()) ? (int)$rs->n : 0;
            if ($n === 0) {
                break;
            }
            $this->db->Clear();
            $this->db->cutoff = $cutoff;
            $ok = $this->db->ExecuteChecked('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE created_at < :cutoff LIMIT 5000');
            if (!$ok) {
                break;
            }
            $deleted += min($n, 5000);
        }

        $this->truncate_ips(gmdate('Y-m-d H:i:s', $this->now() - max(1, $ip_truncate_days) * 86400));
        return $deleted;
    }

    /**
     * Write the burst aggregates of earlier minutes that no later write_event
     * flushed. Returns the number of rows written.
     */
    public function flush_pending(): int
    {
        $written = 0;
        try {
            $store = $this->store();
            if ($store === null) {
                return 0;
            }
            $minute = intdiv($this->now(), 60);
            $done = [];
            foreach ($this->index($store) as $h) {
                $meta = $this->meta($store, $h);
                if ($meta !== null) {
                    if ($meta['minute'] >= $minute) {
                        continue;
                    }
                    $r = $this->flush_one($store, $h, $meta);
                    if ($r === 'failed') {
                        continue; // meta and counter stay; the next flush retries
                    }
                    if ($r === 'written') {
                        $written++;
                    }
                }
                $done[] = $h;
            }
            if ($done) {
                // Drop the entries, except one a new minute was opened for meanwhile. When the lock is not had, the next flush drops them.
                $this->with_index_lock($store, function () use ($store, $done, $minute): void {
                    $drop = [];
                    foreach ($done as $h) {
                        $now = $this->meta($store, $h);
                        if ($now === null || $now['minute'] < $minute) {
                            $store->delete($this->k('meta.' . $h));
                            $drop[] = $h;
                        }
                    }
                    $store->set($this->k('idx'), json_encode(array_values(array_diff($this->index($store), $drop))), self::COUNTER_TTL);
                });
            }
        } catch (\Throwable $e) {
            // swallowed: maintenance retries on the next run
        }
        return $written;
    }

    // ---- internals ------------------------------------------------------

    private function now(): int
    {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }

    private function store()
    {
        if (!$this->storeResolved) {
            $this->storeResolved = true;
            $mc = null;
            if (isset(Ork3::$Lib) && isset(Ork3::$Lib->ghettocache)) {
                $mc = Ork3::$Lib->ghettocache->memcache ?? null;
            }
            $this->store = $mc;
        }
        $s = $this->store;
        if ($s === null) {
            return null;
        }
        foreach (['get', 'set', 'add', 'increment', 'delete'] as $m) {
            if (!method_exists($s, $m)) {
                return null;
            }
        }
        return $s;
    }

    private function k(string $suffix): string
    {
        $prefix = (isset(Ork3::$Lib) && isset(Ork3::$Lib->ghettocache) && isset(Ork3::$Lib->ghettocache->prefix))
            ? (string)Ork3::$Lib->ghettocache->prefix : 'ork';
        return preg_replace('/[^A-Za-z0-9_.:-]/', '_', $prefix) . '.apiaudit.' . $suffix;
    }

    /** @return array{event:string,api_key_id:int,actor_mundane_id:int,operation:string,target:string,status:int,request_id:string,ip:string,detail:array} */
    private function normalise(string $event, array $fields): array
    {
        $detail = $fields['detail'] ?? [];
        if (!is_array($detail)) {
            $detail = $detail === null || $detail === '' ? [] : ['value' => $detail];
        }
        return [
            'event' => substr($event, 0, 40),
            'api_key_id' => max(0, (int)($fields['api_key_id'] ?? 0)),
            'actor_mundane_id' => max(0, (int)($fields['actor_mundane_id'] ?? 0)),
            'operation' => substr((string)($fields['operation'] ?? ''), 0, 96),
            'target' => substr((string)($fields['target'] ?? ''), 0, 190),
            'status' => max(-32768, min(32767, (int)($fields['status'] ?? 0))),
            'request_id' => substr((string)($fields['request_id'] ?? ''), 0, 26),
            'ip' => substr((string)($fields['ip'] ?? ''), 0, 45),
            'detail' => $this->redact($detail),
        ];
    }

    /** Removes (not masks) every key whose normalised name is on the DangerAudit list. */
    private function redact($value, int $depth = 0)
    {
        if (is_object($value) && !($value instanceof \JsonSerializable)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value) || $depth > 8) {
            return $value;
        }
        $clean = [];
        foreach ($value as $k => $v) {
            $needle = strtolower(str_replace(['_', '-'], '', (string)$k));
            if (in_array($needle, Dangeraudit::REDACTED_KEYS, true)) {
                continue;
            }
            $clean[$k] = (is_array($v) || is_object($v)) ? $this->redact($v, $depth + 1) : $v;
        }
        return $clean;
    }

    protected function insert(array $row, int $at): bool
    {
        $ok = $this->insert_row($row, $at);
        if (!$ok) {
            error_log('ApiAudit: insert failed event=' . $row['event'] . ' request_id=' . $row['request_id']
                . ' key_id=' . $row['api_key_id']);
        }
        return $ok;
    }

    private function insert_row(array $row, int $at): bool
    {
        $json = json_encode($row['detail'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($json) || $json === '' || $json === '[]') {
            $json = '{}';
        }
        if (strlen($json) > self::DETAIL_MAX) {
            $json = '{"truncated":true}';
        }
        $this->db->Clear();
        $this->db->created_at = gmdate('Y-m-d H:i:s', $at);
        $this->db->event = $row['event'];
        $this->db->api_key_id = $row['api_key_id'];
        $this->db->actor_mundane_id = $row['actor_mundane_id'];
        $this->db->operation = $row['operation'];
        $this->db->target = $row['target'];
        $this->db->status = $row['status'];
        $this->db->request_id = $row['request_id'];
        $this->db->ip = $row['ip'];
        $this->db->detail = $json;
        return (bool)$this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'api_audit '
            . '(created_at, event, api_key_id, actor_mundane_id, operation, target, status, request_id, ip, detail) '
            . 'VALUES (:created_at, :event, :api_key_id, :actor_mundane_id, :operation, :target, :status, :request_id, :ip, :detail)'
        );
    }

    /**
     * Count this event in its per-minute aggregate, first flushing the aggregate
     * of an earlier minute. Returns false when the store misbehaves (the caller
     * then writes the row directly).
     */
    private function aggregate($store, array $row, string $bucket): bool
    {
        $minute = intdiv($this->now(), 60);
        $h = sha1($row['event'] . "\0" . $row['api_key_id'] . "\0" . $bucket);

        $meta = $this->meta($store, $h);
        if ($meta !== null && $meta['minute'] < $minute) {
            if ($this->flush_one($store, $h, $meta) === 'failed') {
                return false; // keep the old aggregate; the caller writes this event directly
            }
            $meta = null;
        }
        if ($meta === null) {
            $payload = json_encode(['minute' => $minute, 'row' => $row], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $opened = is_string($payload) && $this->with_index_lock($store, function () use ($store, $h, $payload): bool {
                $index = $this->index($store);
                if (!in_array($h, $index, true)) {
                    $index[] = $h;
                    if ($store->set($this->k('idx'), json_encode($index), self::COUNTER_TTL) === false) {
                        return false;
                    }
                }
                return $store->set($this->k('meta.' . $h), $payload, self::COUNTER_TTL) !== false;
            });
            if (!$opened) {
                return false;
            }
        }

        $ck = $this->k('cnt.' . ($meta['minute'] ?? $minute) . '.' . $h);
        $n = $store->increment($ck, 1);
        if ($n === false) {
            $store->add($ck, 0, self::COUNTER_TTL);
            $n = $store->increment($ck, 1);
        }
        return $n !== false;
    }

    /**
     * Writes the aggregate row once. A short lock (add) keeps two flushers from
     * both inserting; the counter is deleted only after the insert succeeded.
     *
     * @return string 'written' | 'gone' (nothing to write or another flusher has it) | 'failed' (kept for retry)
     */
    private function flush_one($store, string $h, array $meta): string
    {
        $ck = $this->k('cnt.' . $meta['minute'] . '.' . $h);
        $count = $store->get($ck);
        if ($count === false) {
            return 'gone';
        }
        $lock = $this->k('lock.' . $meta['minute'] . '.' . $h);
        if (!$store->add($lock, 1, self::FLUSH_LOCK_TTL)) {
            return 'gone';
        }
        $row = $meta['row'];
        $row['detail'] = is_array($row['detail']) ? $row['detail'] : [];
        $row['detail']['count'] = (int)$count;
        if (!$this->insert($row, $meta['minute'] * 60)) {
            $store->delete($lock);
            return 'failed';
        }
        $store->delete($ck);
        return 'written';
    }

    /**
     * Runs $work as the only writer of the index: two unlocked read-change-writes would lose an entry, and with it a burst.
     * Null when the lock was not free within about 100 ms.
     */
    private function with_index_lock($store, callable $work): mixed
    {
        $lock = $this->k('idxlock');
        for ($i = 0; !$store->add($lock, 1, self::INDEX_LOCK_TTL); $i++) {
            if ($i >= 20) {
                return null;
            }
            usleep(5000);
        }
        try {
            return $work();
        } finally {
            $store->delete($lock);
        }
    }

    private function meta($store, string $h): ?array
    {
        $raw = $store->get($this->k('meta.' . $h));
        if (!is_string($raw)) {
            return null;
        }
        $m = json_decode($raw, true);
        return (is_array($m) && isset($m['minute'], $m['row']) && is_array($m['row'])) ? $m : null;
    }

    /** @return string[] */
    private function index($store): array
    {
        $raw = $store->get($this->k('idx'));
        $list = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    private function truncate_ips(string $cutoff): void
    {
        $last = 0;
        for ($guard = 0; $guard < 100000; $guard++) {
            $this->db->Clear();
            $this->db->cutoff = $cutoff;
            $this->db->last = $last;
            $rs = $this->db->DataSet(
                'SELECT api_audit_id, ip FROM ' . DB_PREFIX . 'api_audit '
                . "WHERE created_at < :cutoff AND ip <> '' AND api_audit_id > :last"
                // Already truncated: x.y.z.0, or at most three groups and '::'.
                . " AND ip NOT REGEXP '^[0-9]+[.][0-9]+[.][0-9]+[.]0$' AND ip NOT REGEXP '^([0-9a-f]+:){1,3}:$'"
                . ' ORDER BY api_audit_id ASC LIMIT 1000'
            );
            $batch = [];
            while ($rs && $rs->Next()) {
                $batch[(int)$rs->api_audit_id] = (string)$rs->ip;
            }
            if (!$batch) {
                return;
            }
            foreach ($batch as $id => $ip) {
                $last = max($last, $id);
                $t = self::truncate_ip($ip);
                if ($t !== $ip) {
                    $this->db->Clear();
                    $this->db->ip = $t;
                    $this->db->id = $id;
                    $this->db->ExecuteChecked('UPDATE ' . DB_PREFIX . 'api_audit SET ip = :ip WHERE api_audit_id = :id');
                }
            }
        }
    }

    /** /24 for IPv4 (and v4-mapped v6), /48 for IPv6; anything unparseable is returned unchanged. */
    private static function truncate_ip(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return $ip;
        }
        if (strlen($bin) === 4) {
            return inet_ntop(substr($bin, 0, 3) . "\0");
        }
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return inet_ntop(substr($bin, 12, 3) . "\0");
        }
        return inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10));
    }
}
