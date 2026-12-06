<?php

/**
 * Model for the ORK-Admin API key pages (F-22). The only place the controller reaches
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

    /** True when the change adds scopes, origins or IPs, or lifts a restriction (a list emptied). */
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
        $r = $this->keys()->request_owner_key($spec, $actor_id);   // ApiKey notifies the owner (F-30 G-03)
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
        // An acting key's owner is notified by ApiKey (F-30 G-03); an ordinary key's here.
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

    // ---- v1 usage and readiness dashboard (V-10) -------------------------------------------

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
