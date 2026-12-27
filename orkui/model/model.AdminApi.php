<?php

/**
 * Model for the ORK-Admin API key pages. The only place the controller reaches
 * ApiKey, ApiUsage, ApiAudit and the owner notifications; no SQL and no authorisation
 * decisions here (the controller gates every action on ORK admin).
 *
 * Domain failures keep ApiKey's shape: ['ok' => false, 'error' => code, 'detail' => text, 'field'?].
 * Key material (the 'key' entry) is returned once by issue and by rotating an ordinary key,
 * and is never audited, logged or put in a notification.
 */
class Model_AdminApi extends Model
{
    /** Fields an admin may set when issuing or requesting a key. */
    private const SPEC_FIELDS = [
        'name', 'description', 'owner_mundane_id', 'contact_email', 'key_type', 'environment',
        'scopes', 'allowed_origins', 'allowed_ips', 'rate_per_minute', 'quota_per_day', 'expires_at',
    ];
    /** Fields update_key accepts. */
    private const CHANGE_FIELDS = [
        'name', 'description', 'contact_email', 'scopes', 'allowed_origins', 'allowed_ips',
        'rate_per_minute', 'quota_per_day', 'expires_at',
    ];
    public const DEFAULT_GRACE_DAYS = 7;

    // ---- reads ------------------------------------------------------------

    /**
     * @param array $filters status, owner_id, key_type, environment, acts_as_owner, q
     * @return array<int,array> records without key material, each with owner_persona and calls_today
     */
    public function list_keys(array $filters, int $limit, int $after_id): array
    {
        $rows = $this->keys()->list_keys($filters, $limit, $after_id);
        $personas = [];
        $usage = new ApiUsage();
        foreach ($rows as &$r) {
            $oid = (int)$r['owner_mundane_id'];
            if (!isset($personas[$oid])) {
                $personas[$oid] = (new Player())->GetPersona($oid);
            }
            $r['owner_persona'] = $personas[$oid];
            $r['calls_today'] = $usage->calls_today((int)$r['api_key_id']);
            unset($r['secret_hash']);
        }
        unset($r);
        return $rows;
    }

    public function find_key(int $id): ?array
    {
        $r = $this->keys()->find_by_id($id);
        if ($r !== null) {
            unset($r['secret_hash']);
        }
        return $r;
    }

    /** @return array<int,array> newest first */
    public function audit_events(array $filters, int $limit, int $before_id): array
    {
        return (new ApiAudit())->list_events($filters, $limit, $before_id);
    }

    /** @return array{summary:array,by_endpoint:array} usage of one key (or all keys when $key_id is 0) */
    public function usage_for_key(int $key_id, string $from, string $to): array
    {
        $f = [];
        if ($key_id > 0) {
            $f['key_id'] = $key_id;
        }
        if ($from !== '') {
            $f['from'] = $from;
        }
        if ($to !== '') {
            $f['to'] = $to;
        }
        $u = new ApiUsage();
        return ['summary' => $u->usage_summary($f), 'by_endpoint' => $u->usage_by_endpoint($f, 20)];
    }

    // ---- usage dashboards ---------------------------------------------

    /** Range presets of the usage page, in days; 1 is the current UTC day. */
    public const USAGE_RANGES = [1, 7, 30, 90];

    /**
     * Site-wide usage over the last $days UTC days.
     *
     * @return array{days:int,from:string,to:string,summary:array,versions:array,daily:array,by_key:array,by_endpoint:array}
     */
    public function usage_overview(int $days, ?int $now = null): array
    {
        $days = $this->usage_days($days);
        [$from, $to] = $this->usage_window($days, $now);
        $u = new ApiUsage();
        $f = ['from' => $from, 'to' => $to];
        $versions = [];
        foreach ([1, 2] as $v) {
            $versions[$v] = $this->with_latency($u->usage_summary($f + ['api_version' => $v]));
        }
        $by_key = [];
        $meta = $this->key_names();
        foreach ($u->usage_by_key($f, 500) as $row) {
            $id = (int)$row['api_key_id'];
            $row = $this->with_latency($row);
            $row['key_name'] = $id === 0 ? '' : ($meta[$id]['name'] ?? ('key ' . $id));
            $row['key_prefix'] = $meta[$id]['key_prefix'] ?? '';
            $by_key[] = $row;
        }
        $by_endpoint = array_map(fn ($r) => $this->with_latency($r), $u->usage_by_endpoint($f, 300));
        return [
            'days' => $days, 'from' => $from, 'to' => $to,
            'summary' => $this->with_latency($u->usage_summary($f)),
            'versions' => $versions,
            'daily' => $this->usage_daily($u, $f, $from, $to),
            'by_key' => $by_key,
            'by_endpoint' => $by_endpoint,
        ];
    }

    /**
     * One key's usage: totals, daily series, top endpoints, last seen and client, and today's quota use.
     *
     * @return array|null null when the key does not exist
     */
    public function usage_key_detail(int $key_id, int $days, ?int $now = null): ?array
    {
        $rec = $this->find_key($key_id);
        if ($rec === null) {
            return null;
        }
        $days = $this->usage_days($days);
        [$from, $to] = $this->usage_window($days, $now);
        $u = new ApiUsage();
        $f = ['from' => $from, 'to' => $to, 'key_id' => $key_id];
        $quota = (int)$rec['quota_per_day'];
        if ($quota <= 0 && class_exists('Ork\Api\RateLimit\Limits')) {
            $quota = \Ork\Api\RateLimit\Limits::forKeyType((string)$rec['key_type'])['day'];
        }
        $today = $u->calls_today($key_id);
        return [
            'days' => $days, 'from' => $from, 'to' => $to,
            'key' => [
                'api_key_id' => $key_id, 'name' => $rec['name'], 'key_prefix' => $rec['key_prefix'], 'key_type' => $rec['key_type'],
                'status' => $rec['status'], 'last_used_at' => $rec['last_used_at'], 'last_client' => $rec['last_client'],
            ],
            'quota' => ['per_day' => $quota, 'calls_today' => $today, 'percent' => $quota > 0 ? round($today / $quota * 100, 1) : 0.0],
            'summary' => $this->with_latency($u->usage_summary($f)),
            'versions' => [2 => $this->with_latency($u->usage_summary($f + ['api_version' => 2]))],
            'daily' => $this->usage_daily($u, $f, $from, $to),
            'by_endpoint' => array_map(fn ($r) => $this->with_latency($r), $u->usage_by_endpoint($f, 100)),
            'by_client' => array_map(fn ($r) => $this->with_latency($r), $u->usage_by_client($f, 20)),
        ];
    }

    /** @return array<int,array> the needs-attention panel (ApiUsage::attention_items) */
    public function attention_items(): array
    {
        $items = (new ApiUsage())->attention_items();
        $players = [];
        foreach ($items as &$i) {
            $a = (int)$i['actor_id'];
            if ($a > 0) {
                $players[$a] ??= (string)(new Player())->GetPersona($a);
                $i['actor_persona'] = $players[$a];
            }
        }
        unset($i);
        return $items;
    }

    /**
     * Approximate p50 and p95 in ms from the latency buckets (<100, <300, <1000, <3000, 3000+):
     * the quantile is placed linearly inside its bucket; the open top bucket ends at the slowest
     * call seen (ms_max). Null when there are no calls.
     */
    public static function latency_percentile(array $buckets, int $ms_max, float $q): ?int
    {
        $edges = [0, 100, 300, 1000, 3000, max(3000, $ms_max)];
        $counts = [(int)$buckets['lt100'], (int)$buckets['lt300'], (int)$buckets['lt1000'], (int)$buckets['lt3000'], (int)$buckets['ge3000']];
        $total = array_sum($counts);
        if ($total <= 0) {
            return null;
        }
        $target = $q * $total;
        $seen = 0;
        foreach ($counts as $i => $n) {
            if ($n > 0 && $seen + $n >= $target) {
                return (int)round($edges[$i] + ($edges[$i + 1] - $edges[$i]) * (($target - $seen) / $n));
            }
            $seen += $n;
        }
        return $ms_max;
    }

    private function with_latency(array $row): array
    {
        $row['p50_ms'] = self::latency_percentile($row['buckets'], (int)$row['ms_max'], 0.50);
        $row['p95_ms'] = self::latency_percentile($row['buckets'], (int)$row['ms_max'], 0.95);
        return $row;
    }

    private function usage_days(int $days): int
    {
        return in_array($days, self::USAGE_RANGES, true) ? $days : 7;
    }

    /** @return array{0:string,1:string} first and last UTC day, inclusive */
    private function usage_window(int $days, ?int $now): array
    {
        $now = $now ?? time();
        return [gmdate('Y-m-d', $now - ($days - 1) * 86400), gmdate('Y-m-d', $now)];
    }

    /** @return array<int,array{day:string,calls:int,errors_4xx:int,errors_5xx:int,limited_429:int}> one entry per UTC day, zeros included */
    private function usage_daily(ApiUsage $u, array $filters, string $from, string $to): array
    {
        $byDay = array_column($u->usage_by_day(['from' => $from, 'to' => $to] + $filters), null, 'day');
        $zero = ['calls' => 0, 'errors_4xx' => 0, 'errors_5xx' => 0, 'limited_429' => 0];
        $out = [];
        for ($t = strtotime($from . ' UTC'), $end = strtotime($to . ' UTC'); $t <= $end; $t += 86400) {
            $day = gmdate('Y-m-d', $t);
            $out[] = ['day' => $day] + array_intersect_key($byDay[$day] ?? $zero, $zero);
        }
        return $out;
    }

    /** @return array<int,array{name:string,key_prefix:string}> */
    private function key_names(): array
    {
        $out = [];
        $after = 0;
        do {
            $page = $this->keys()->list_keys([], 500, $after);
            foreach ($page as $k) {
                $out[(int)$k['api_key_id']] = ['name' => (string)$k['name'], 'key_prefix' => (string)$k['key_prefix']];
                $after = max($after, (int)$k['api_key_id']);
            }
        } while (count($page) === 500);
        return $out;
    }

    /** Global player search for the owner picker (spec 5.5: a deliberate global search). */
    public function owner_search(string $q, int $caller_id): array
    {
        $this->load_search();
        return (new Model_Search())->scoped_player_search([
            'Query' => $q,
            'Scope' => 'global',
            'CallerUserId' => $caller_id,
            'Limit' => 20,
            'Format' => 'admin',
        ]);
    }

    // ---- input shaping ----------------------------------------------------

    /** Keeps only the settable spec fields; list fields accept an array or a newline/comma separated string. */
    public function shape_spec(array $in): array
    {
        $spec = [];
        foreach (self::SPEC_FIELDS as $f) {
            if (array_key_exists($f, $in)) {
                $spec[$f] = $this->coerce($f, $in[$f]);
            }
        }
        return $spec;
    }

    public function shape_changes(array $in): array
    {
        $c = [];
        foreach (self::CHANGE_FIELDS as $f) {
            if (array_key_exists($f, $in)) {
                $c[$f] = $this->coerce($f, $in[$f]);
            }
        }
        return $c;
    }

    /** True when the change adds scopes, origins or IPs, lifts a restriction (a list emptied), extends the expiry or raises a limit. */
    public function update_widens(int $id, array $changes): bool
    {
        $cur = $this->keys()->find_by_id($id);
        if ($cur === null) {
            return false;
        }
        foreach (['scopes', 'allowed_origins', 'allowed_ips'] as $f) {
            if (!array_key_exists($f, $changes)) {
                continue;
            }
            $new = array_map('strval', (array)$changes[$f]);
            $old = array_map('strval', (array)$cur[$f]);
            if (array_diff($new, $old)) {
                return true;
            }
            if ($f !== 'scopes' && $old && !$new) {
                return true;
            }
        }
        foreach (['rate_per_minute', 'quota_per_day'] as $f) {
            // 0 is the default limit, which may be above or below a set one: moving to or from it counts as raising.
            $new = (int)($changes[$f] ?? $cur[$f]);
            $old = (int)$cur[$f];
            if ($new !== $old && ($new === 0 || $old === 0 || $new > $old)) {
                return true;
            }
        }
        if (array_key_exists('expires_at', $changes) && $cur['expires_at'] !== null) {
            $new = $changes['expires_at'] === null ? false : strtotime((string)$changes['expires_at'] . ' UTC');
            return $new === false || $new > strtotime($cur['expires_at'] . ' UTC');
        }
        return false;
    }

    // ---- mutations (each returns the ApiKey result, plus 'notified' when an owner notice was sent) ----

    public function issue(array $spec, int $actor_id): array
    {
        $r = $this->keys()->issue_key($spec, $actor_id);
        if (!empty($r['ok'])) {
            $rec = $r['record'];
            $this->notify(
                (int)$rec['owner_mundane_id'],
                'api_key_issued',
                'An ORK admin issued the API key "' . $rec['name'] . '" (' . $rec['key_prefix'] . ') for you.',
                $this->link()
            );
        }
        return $this->redact($r);
    }

    /** Creates a pending acting-key request. No key material exists or is returned. */
    public function request(array $spec, int $actor_id): array
    {
        $spec['acts_as_owner'] = true;
        $r = $this->keys()->request_owner_key($spec, $actor_id);   // ApiKey notifies the owner
        unset($r['key']);
        return $this->redact($r);
    }

    public function update(int $id, array $changes, int $actor_id): array
    {
        return $this->redact($this->keys()->update_key($id, $changes, $actor_id));
    }

    public function rotate(int $id, int $grace_days, int $actor_id): array
    {
        $r = $this->keys()->rotate_key($id, $grace_days, $actor_id);
        // An acting key's owner is notified by ApiKey; an ordinary key's here.
        if (!empty($r['ok']) && empty($r['record']['acts_as_owner'])) {
            $rec = $r['record'];
            $this->notify(
                (int)$rec['owner_mundane_id'],
                'api_key_rotated',
                'An ORK admin rotated your API key "' . $rec['name'] . '". The old key keeps working for ' . $grace_days . ' day(s).',
                $this->link()
            );
        }
        return $this->redact($r);
    }

    public function set_status(int $id, string $status, string $reason, int $actor_id): array
    {
        $r = $this->keys()->set_status($id, $status, $reason, $actor_id);
        if (!empty($r['ok']) && $status === 'revoked' && empty($r['record']['acts_as_owner'])) {   // acting keys: ApiKey notifies
            $rec = $r['record'];
            $this->notify(
                (int)$rec['owner_mundane_id'],
                'api_key_revoked',
                'An ORK admin revoked your API key "' . $rec['name'] . '" (' . $rec['key_prefix'] . ').',
                $this->link()
            );
        }
        return $this->redact($r);
    }

    // ---- internals --------------------------------------------------------

    private function keys(): ApiKey
    {
        require_once DIR_SERVICE . 'Api/autoload.php';
        return new ApiKey();
    }

    private function load_search(): void
    {
        require_once DIR_MODEL . 'model.Search.php';
    }

    private function link(): string
    {
        return (defined('UIR') ? UIR : 'index.php?Route=') . 'ApiKeyOwner';
    }

    private function notify(int $owner_id, string $type, string $message, string $link): void
    {
        (new Notification())->Add($owner_id, $type, mb_substr($message, 0, 400), $link);
    }

    /** The secret hash never leaves the model. */
    private function redact(array $r): array
    {
        foreach (['record', 'previous'] as $k) {
            if (isset($r[$k]) && is_array($r[$k])) {
                unset($r[$k]['secret_hash']);
            }
        }
        return $r;
    }

    private function coerce(string $field, $value)
    {
        if (in_array($field, ['scopes', 'allowed_origins', 'allowed_ips'], true)) {
            if (is_string($value)) {
                $value = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
            }
            return is_array($value) ? array_values($value) : $value;
        }
        if ($field === 'expires_at' && ($value === '' || $value === null)) {
            return null;
        }
        if ($field === 'owner_mundane_id' || $field === 'rate_per_minute' || $field === 'quota_per_day') {
            return is_numeric($value) ? (int)$value : $value;
        }
        return is_string($value) ? $value : (is_scalar($value) ? (string)$value : $value);
    }

    // ---- v1 usage and readiness dashboard -------------------------------------------

    /** Windows shown side by side on the v1 page, in days. */
    public const V1_WINDOWS = [30, 90];

    /**
     * v1 traffic over 30 and 90 days plus every Phase 7 criterion with its current number.
     * Measurements only: nothing here schedules a retirement stage (decision U2).
     *
     * @return array{windows:array<int,array>,criteria:array,consumers_note:string}
     */
    public function v1_dashboard(?int $now = null): array
    {
        $u = new ApiUsage();
        $windows = [];
        $names = [];
        foreach (self::V1_WINDOWS as $d) {
            $w = $u->v1_readiness($d, null, $now);
            foreach ($w['by_key'] as &$k) {
                $id = (int)$k['api_key_id'];
                if ($id > 0 && !isset($names[$id])) {
                    $rec = $this->find_key($id);
                    $names[$id] = $rec === null ? ['name' => 'key ' . $id, 'key_prefix' => ''] : ['name' => (string)$rec['name'], 'key_prefix' => (string)$rec['key_prefix']];
                }
                $k['key_name'] = $id > 0 ? $names[$id]['name'] : '';
                $k['key_prefix'] = $id > 0 ? $names[$id]['key_prefix'] : '';
            }
            unset($k);
            $windows[$d] = $w;
        }
        return [
            'windows' => $windows,
            'criteria' => $u->v1_criteria(null, $now),
            'consumers_note' => 'Consumers are matched by the client label a call carries. A v2 call that sends no X-ORK-Client header is not attributed to anyone.',
        ];
    }
}
