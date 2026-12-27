<?php

/**
 * API v2 application keys (ork_api_key, overview 5.1, 5.2 and 5.5).
 *
 * Key format: ork_{pk|sk}_{live|test}_{prefix12}_{secret32}, base62 parts from
 * random_bytes. Only HMAC-SHA256(pepper, full key) is stored; the plaintext key
 * is returned once, by issue_key / rotate_key / confirm_owner_key, and is never
 * logged, audited or part of a record. Every secret comparison is hash_equals.
 *
 * Acting keys (acts_as_owner) exist first as an inactive 'pending' request
 * created by an admin (request_owner_key: no secret, no key material returned);
 * the secret is generated when the owning player confirms (confirm_owner_key)
 * and is shown only to that player. The caller verifies the owner's password
 * before calling confirm_owner_key.
 *
 * Errors are returned, not thrown: ['ok' => false, 'error' => <code>, 'detail' => <text>]
 * with codes validation_failed (plus 'field'), not_found, forbidden, conflict,
 * owner_restricted, pepper_unavailable. Times are UTC.
 */
class ApiKey extends Ork3
{
    /** The identity provider's scope: an ORK admin owns such a key, and it always carries allowed IP ranges. */
    public const IDP_SCOPE = 'idp:integration';
    /** Widest allowed range of an idp:integration key: a /16 for IPv4, a /48 site for IPv6. */
    public const IDP_MIN_PREFIX_V4 = 16;
    public const IDP_MIN_PREFIX_V6 = 48;

    private const BASE62 = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const KEY_RE = '/^ork_(pk|sk)_(live|test)_([0-9A-Za-z]{12})_([0-9A-Za-z]{32})\z/';
    // Not an address: KeyAuthenticator::ipInCidr never matches it (inet_pton fails), and validate_spec refuses it.
    public const DENY_ALL_RANGE = 'deny-all';
    private const TOUCH_INTERVAL = 60;
    private const PENDING_DAYS = 7;
    public const ACTING_MAX_DAYS = 365;
    private const COLUMNS = 'api_key_id, key_prefix, key_type, environment, secret_hash, hash_version, name, description, '
        . 'owner_mundane_id, contact_email, scopes, acts_as_owner, allowed_origins, allowed_ips, rate_per_minute, '
        . 'quota_per_day, status, owner_confirmed_at, expires_at, rotated_from_id, rotation_grace_days, created_by, '
        . 'created_at, revoked_by, revoked_at, status_reason, last_used_at, last_client';
    private const UPDATABLE = [
        'name', 'description', 'contact_email', 'scopes', 'allowed_origins', 'allowed_ips',
        'rate_per_minute', 'quota_per_day', 'expires_at',
    ];

    /** @var array<string,mixed>|null test-only configuration overrides (see override_config_) */
    private static $cfg_override = null;

    /** @var callable|null returns the unix time */
    private $clock;
    /** @var callable|null fn(int $player_id): bool, true when the player is an ORK admin */
    private $admin_check;
    /** @var ApiAudit|null */
    private $audit;
    /** @var ApiFacts|null */
    private $facts;

    /**
     * No I/O. All arguments are optional collaborators for tests.
     *
     * @param callable|null $clock returns the unix time
     * @param callable|null $admin_check fn(int $player_id): bool; default is AuthorizationGate::check(AUTH_ADMIN)
     */
    public function __construct($clock = null, $admin_check = null, ?ApiAudit $audit = null, ?ApiFacts $facts = null)
    {
        parent::__construct();
        $this->clock = $clock;
        $this->admin_check = $admin_check;
        $this->audit = $audit;
        $this->facts = $facts;
    }

    // ---- format, hashing, pepper ----------------------------------------

    /** @return array{type:string,env:string,prefix:string}|null type is publishable|secret */
    public static function parse_key(string $presented): ?array
    {
        if (strlen($presented) > 80 || !preg_match(self::KEY_RE, $presented, $m)) {
            return null;
        }
        return ['type' => $m[1] === 'pk' ? 'publishable' : 'secret', 'env' => $m[2], 'prefix' => $m[3]];
    }

    /**
     * HMAC-SHA256 hex of the full key. $version selects the pepper: the current
     * version uses ORK_API_KEY_PEPPER, one less uses ORK_API_KEY_PEPPER_PREVIOUS.
     *
     * @throws \InvalidArgumentException for any other version, or a missing previous pepper
     */
    public static function hash_key(string $presented, int $version = ORK_API_KEY_PEPPER_VERSION): string
    {
        $current = (int)self::cfg('version');
        if ($version === $current) {
            $pepper = (string)self::cfg('pepper');
        } elseif ($version === $current - 1 && self::previous_pepper() !== '') {
            $pepper = self::previous_pepper();
        } else {
            throw new \InvalidArgumentException('No pepper for hash version ' . $version);
        }
        return hash_hmac('sha256', $presented, $pepper);
    }

    /** False outside DEV/TEST when the pepper is empty, under 32 bytes or the dev default. */
    public static function pepper_ok(): bool
    {
        $env = (string)self::cfg('environment');
        if ($env === 'DEV' || $env === 'TEST') {
            return true;
        }
        $pepper = (string)self::cfg('pepper');
        return strlen($pepper) >= 32 && !hash_equals((string)self::cfg('dev_pepper'), $pepper);
    }

    /**
     * The previous pepper, or '' when none is usable: outside DEV/TEST it gets the same length and
     * dev-default test as the current pepper, and a bad value is treated as absent.
     */
    private static function previous_pepper(): string
    {
        $prev = (string)self::cfg('previous');
        $env = (string)self::cfg('environment');
        if ($prev === '' || $env === 'DEV' || $env === 'TEST') {
            return $prev;
        }
        return strlen($prev) >= 32 && !hash_equals((string)self::cfg('dev_pepper'), $prev) ? $prev : '';
    }

    /**
     * The one place the key format is composed. $prefix is given only when the prefix is already
     * fixed (confirming an acting-key request); it must be 12 base62 characters.
     *
     * @return array{key:string,prefix:string}
     */
    public static function generate_key(string $type, string $env, ?string $prefix = null): array
    {
        if (!in_array($type, ['publishable', 'secret'], true) || !in_array($env, ['live', 'test'], true)) {
            throw new \InvalidArgumentException('Bad key type or environment');
        }
        if ($prefix !== null && !preg_match('/^[0-9A-Za-z]{12}\z/', $prefix)) {
            throw new \InvalidArgumentException('Bad key prefix');
        }
        $prefix = $prefix ?? self::random_base62(12);
        return [
            'key' => 'ork_' . ($type === 'publishable' ? 'pk' : 'sk') . '_' . $env . '_' . $prefix . '_' . self::random_base62(32),
            'prefix' => $prefix,
        ];
    }

    /**
     * Test seam: override config values (environment, pepper, version, previous, dev_pepper).
     * Refused unless the real environment is TEST. Pass null to restore the constants.
     */
    public static function override_config_(?array $values): void
    {
        if (getenv('ENVIRONMENT') !== 'TEST') {
            throw new \LogicException('override_config_ is for tests only');
        }
        self::$cfg_override = $values;
    }

    // ---- issue and verify -------------------------------------------------

    /** @return array{ok:bool,error?:string,detail?:string,field?:string,key?:string,record?:array} */
    public function issue_key(array $spec, int $actor_id): array
    {
        if (!empty($spec['acts_as_owner'])) {
            return $this->fail('validation_failed', 'Acting keys go through request_owner_key', 'acts_as_owner');
        }
        if (!self::pepper_ok()) {
            return $this->fail('pepper_unavailable', 'API key pepper is not configured');
        }
        $v = $this->validate_spec($spec, false);
        if (isset($v['error'])) {
            return $v;
        }
        $s = $v['spec'];
        $made = $this->insert_new($s, 'active', $actor_id, 0, 0, true);
        if (!$made['ok']) {
            return $made;
        }
        $record = $made['record'];
        $this->write_audit('key.issued', $record['api_key_id'], $actor_id, null, $record);
        return ['ok' => true, 'key' => $made['key'], 'record' => $record];
    }

    /** @return array record with computed 'state' (active|suspended|revoked|expired), or null */
    public function verify_key(string $presented): ?array
    {
        if (!self::pepper_ok()) {
            return null;
        }
        $parsed = self::parse_key($presented);
        if ($parsed === null) {
            return null;
        }
        $row = $this->load_row('key_prefix = :p', ['p' => $parsed['prefix']]);
        if ($row === null || (string)$row['secret_hash'] === '' || $row['key_type'] !== $parsed['type'] || $row['environment'] !== $parsed['env']) {
            return null;
        }
        $current = (int)self::cfg('version');
        $version = (int)$row['hash_version'];
        if ($version !== $current && !($version === $current - 1 && self::previous_pepper() !== '')) {
            return null;
        }
        $expected = self::hash_key($presented, $version);
        if (!hash_equals((string)$row['secret_hash'], $expected)) {
            return null;
        }
        if ($row['status'] === 'pending') {
            return null;
        }
        if ($version !== $current) {
            $this->exec(
                'UPDATE ' . DB_PREFIX . 'api_key SET secret_hash = :h, hash_version = :v WHERE api_key_id = :id AND secret_hash = :old',
                ['h' => self::hash_key($presented, $current), 'v' => $current, 'id' => (int)$row['api_key_id'], 'old' => $expected]
            );
        }
        $record = $this->to_record($row);
        $record['state'] = $this->compute_state($row);
        return $record;
    }

    public function find_by_id(int $id): ?array
    {
        $row = $this->load_row('api_key_id = :id', ['id' => $id]);
        return $row === null ? null : $this->to_record($row);
    }

    public function find_by_prefix(string $prefix): ?array
    {
        $row = $this->load_row('key_prefix = :p', ['p' => $prefix]);
        return $row === null ? null : $this->to_record($row);
    }

    /**
     * Ascending by id.
     *
     * @param array $filters status, owner_id, key_type, environment, acts_as_owner (bool), q (name or prefix contains)
     * @return array<int,array> records (no key material)
     */
    public function list_keys(array $filters, int $limit, int $after_id): array
    {
        $limit = max(1, min(500, $limit));
        $parts = [];
        $p = [];
        foreach (['status' => 'status', 'key_type' => 'key_type', 'environment' => 'environment'] as $f => $col) {
            if (isset($filters[$f]) && $filters[$f] !== '') {
                $parts[] = $col . ' = :f_' . $f;
                $p['f_' . $f] = (string)$filters[$f];
            }
        }
        if (isset($filters['owner_id']) && $filters['owner_id'] !== '') {
            $parts[] = 'owner_mundane_id = :f_owner';
            $p['f_owner'] = (int)$filters['owner_id'];
        }
        if (isset($filters['acts_as_owner']) && $filters['acts_as_owner'] !== '') {
            $parts[] = 'acts_as_owner = :f_acts';
            $p['f_acts'] = $filters['acts_as_owner'] ? 1 : 0;
        }
        if (isset($filters['q']) && trim((string)$filters['q']) !== '') {
            $parts[] = '(name LIKE :f_q OR key_prefix LIKE :f_q)';
            $p['f_q'] = '%' . addcslashes(trim((string)$filters['q']), '%_\\') . '%';
        }
        if ($after_id > 0) {
            $parts[] = 'api_key_id > :f_after';
            $p['f_after'] = $after_id;
        }
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM ' . DB_PREFIX . 'api_key' . ($parts ? ' WHERE ' . implode(' AND ', $parts) : '')
            . ' ORDER BY api_key_id ASC LIMIT ' . $limit,
            $p
        );
        $out = [];
        foreach ($rows as $row) {
            $r = $this->to_record($row);
            $r['state'] = $this->compute_state($row);
            $out[] = $r;
        }
        return $out;
    }

    /** At most one write per key per 60 s. */
    public function touch_last_used(int $id, string $client): void
    {
        $now = $this->now();
        $this->exec(
            'UPDATE ' . DB_PREFIX . 'api_key SET last_used_at = :now, last_client = :client '
            . 'WHERE api_key_id = :id AND (last_used_at IS NULL OR last_used_at <= :cut)',
            [
                'now' => gmdate('Y-m-d H:i:s', $now),
                'client' => substr($client, 0, 40),
                'id' => $id,
                'cut' => gmdate('Y-m-d H:i:s', $now - self::TOUCH_INTERVAL),
            ]
        );
    }

    // ---- acting keys ------------------------------------------------------

    /** Creates a 'pending' acts_as_owner row. No key material is generated or returned. */
    public function request_owner_key(array $spec, int $actor_id): array
    {
        return $this->create_request($spec, $actor_id, 0, 0);
    }

    /** Owner only; generates the secret and returns it once. The caller has verified the owner's password. */
    public function confirm_owner_key(int $id, int $owner_id): array
    {
        if (!self::pepper_ok()) {
            return $this->fail('pepper_unavailable', 'API key pepper is not configured');
        }
        $row = $this->load_row('api_key_id = :id', ['id' => $id]);
        if ($row === null || (int)$row['acts_as_owner'] !== 1) {
            return $this->fail('not_found', 'No such request');
        }
        if ($owner_id <= 0 || $owner_id !== (int)$row['owner_mundane_id']) {
            return $this->fail('forbidden', 'Only the key owner can confirm');
        }
        if ($row['status'] !== 'pending') {
            return $this->fail('conflict', 'The request is not pending');
        }
        if ($this->ts($row['created_at']) <= $this->now() - self::PENDING_DAYS * 86400) {
            return $this->fail('conflict', 'The request has lapsed');
        }
        if ($row['expires_at'] !== null && $this->ts($row['expires_at']) <= $this->now()) {
            return $this->fail('conflict', 'The expiry requested for this key has passed');
        }
        $state = $this->facts()->account_state($owner_id);
        if ($state === null || !empty($state['restricted_now'])) {
            return $this->fail('owner_restricted', 'The owner account is restricted');
        }

        $key = self::generate_key('secret', (string)$row['environment'], (string)$row['key_prefix'])['key'];
        $current = (int)self::cfg('version');
        $hash = self::hash_key($key, $current);
        $nowS = gmdate('Y-m-d H:i:s', $this->now());
        // Activation of the successor and the predecessor's grace commit or roll back together.
        $this->db->BeginTrans();
        $n = $this->write(
            'UPDATE ' . DB_PREFIX . 'api_key SET secret_hash = :h, hash_version = :v, status = \'active\', owner_confirmed_at = :now '
            . 'WHERE api_key_id = :id AND status = \'pending\' AND secret_hash = \'\'',
            ['h' => $hash, 'v' => $current, 'now' => $nowS, 'id' => $id]
        );
        if ($n !== 1) {
            $this->db->RollbackTrans();
            return $this->write_failed($n, 'The request was changed concurrently');
        }
        $grace = null;
        $pred = (int)$row['rotated_from_id'];
        if ($pred > 0) {
            $grace = $this->start_predecessor_grace($pred, (int)$row['rotation_grace_days']);
            if (!$grace['ok']) {
                $this->db->RollbackTrans();
                return $this->write_failed($grace['n'], 'The predecessor key could not be updated');
            }
        }
        if (!$this->db->CommitTrans()) {
            return $this->fail('internal_error', 'The confirmation could not be saved');
        }
        $after = $this->load_row('api_key_id = :id', ['id' => $id]);
        if ($after === null || $after['status'] !== 'active' || !hash_equals((string)$after['secret_hash'], $hash)) {
            return $this->fail('conflict', 'The request was changed concurrently');
        }
        $record = $this->to_record($after);
        $extra = [];
        if ($grace !== null) {
            $extra['predecessor'] = ['id' => $pred, 'changed' => $grace['changed']];
            if ($grace['changed']) {
                $extra['predecessor']['expires_at'] = $grace['expires_at'];
                $this->write_audit('key.updated', $pred, $owner_id, $grace['before'], $this->find_by_id($pred), ['reason' => 'successor confirmed']);
            }
        }
        $this->write_audit('key.owner_confirmed', $id, $owner_id, $this->to_record($row), $record, $extra);
        $this->notices()->notify_owner_('activated', $record);
        return ['ok' => true, 'key' => $key, 'record' => $record];
    }

    /** Owner only: revokes a pending request. */
    public function decline_owner_key(int $id, int $owner_id, string $reason): array
    {
        $row = $this->load_row('api_key_id = :id', ['id' => $id]);
        if ($row === null || (int)$row['acts_as_owner'] !== 1) {
            return $this->fail('not_found', 'No such request');
        }
        if ($owner_id <= 0 || $owner_id !== (int)$row['owner_mundane_id']) {
            return $this->fail('forbidden', 'Only the key owner can decline');
        }
        if ($row['status'] !== 'pending') {
            return $this->fail('conflict', 'The request is not pending');
        }
        $reason = substr(trim($reason) === '' ? 'declined by owner' : trim($reason), 0, 255);
        $n = $this->write(
            'UPDATE ' . DB_PREFIX . 'api_key SET status = \'revoked\', revoked_by = :by, revoked_at = :now, status_reason = :r '
            . 'WHERE api_key_id = :id AND status = \'pending\'',
            ['by' => $owner_id, 'now' => gmdate('Y-m-d H:i:s', $this->now()), 'r' => $reason, 'id' => $id]
        );
        if ($n !== 1) {
            return $this->write_failed($n, 'The request is no longer pending');
        }
        $after = $this->find_by_id($id);
        $this->write_audit('key.owner_declined', $id, $owner_id, $this->to_record($row), $after, ['reason' => $reason]);
        return ['ok' => true, 'record' => $after];
    }

    /** Revokes pending requests older than $days; returns how many. */
    public function expire_pending_requests(int $days = 7): int
    {
        $cut = gmdate('Y-m-d H:i:s', $this->now() - max(0, $days) * 86400);
        $rows = $this->rows(
            'SELECT ' . self::COLUMNS . ' FROM ' . DB_PREFIX . 'api_key WHERE status = \'pending\' AND created_at < :cut',
            ['cut' => $cut]
        );
        $n = 0;
        foreach ($rows as $row) {
            $id = (int)$row['api_key_id'];
            $changed = $this->write(
                'UPDATE ' . DB_PREFIX . 'api_key SET status = \'revoked\', revoked_by = 0, revoked_at = :now, status_reason = \'request_expired\' '
                . 'WHERE api_key_id = :id AND status = \'pending\'',
                ['now' => gmdate('Y-m-d H:i:s', $this->now()), 'id' => $id]
            );
            if ($changed === 1) {
                $n++;
                $after = $this->find_by_id($id);
                $this->write_audit('key.request_expired', $id, 0, $this->to_record($row), $after);
                $this->notices()->notify_owner_('expired', $after ?? $this->to_record($row));
            }
        }
        return $n;
    }

    /**
     * Pending, active and suspended acting keys of a player (a suspended key stays visible so
     * the owner can withdraw consent), without key material, each with
     * created_by and created_by_persona (the requesting admin) and the computed state.
     */
    public function list_owner_keys(int $owner_id): array
    {
        $rows = $this->rows(
            'SELECT ' . $this->prefixed_columns('k') . ', m.persona AS requester_persona FROM ' . DB_PREFIX . 'api_key k '
            . 'LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = k.created_by '
            . 'WHERE k.owner_mundane_id = :o AND k.acts_as_owner = 1 AND k.status IN (\'pending\', \'active\', \'suspended\') '
            . 'ORDER BY k.api_key_id ASC',
            ['o' => $owner_id]
        );
        $out = [];
        foreach ($rows as $row) {
            $r = $this->to_record($row);
            $r['state'] = $this->compute_state($row);
            $r['created_by'] = (int)$row['created_by'];
            $r['created_by_persona'] = (string)($row['requester_persona'] ?? '');
            $out[] = $r;
        }
        return $out;
    }

    // ---- administration ---------------------------------------------------

    /**
     * Metadata, scopes, origins, IP ranges, rates and expiry. Acting keys (pending or
     * active) accept only narrowing changes. Never type, environment, owner or status.
     */
    public function update_key(int $id, array $changes, int $actor_id): array
    {
        $row = $this->load_row('api_key_id = :id', ['id' => $id]);
        if ($row === null) {
            return $this->fail('not_found', 'No such key');
        }
        if ($row['status'] === 'revoked') {
            return $this->fail('conflict', 'A revoked key cannot be changed');
        }
        foreach (array_keys($changes) as $f) {
            if (!in_array($f, self::UPDATABLE, true)) {
                return $this->fail('validation_failed', 'Field cannot be updated: ' . $f, (string)$f);
            }
        }
        $before = $this->to_record($row);
        $merged = $before;
        foreach ($changes as $f => $val) {
            $merged[$f] = $val;
        }
        $v = $this->validate_spec($merged + ['key_type' => $before['key_type']], (bool)$before['acts_as_owner'], $before);
        if (isset($v['error'])) {
            return $v;
        }
        $new = $v['spec'];
        $set = [];
        $p = ['id' => $id];
        foreach (self::UPDATABLE as $f) {
            if (!array_key_exists($f, $changes)) {
                continue;
            }
            $old = $before[$f];
            $val = $new[$f];
            if ($old === $val) {
                continue;
            }
            if ($before['acts_as_owner']) {
                $why = $this->widening($f, $old, $val);
                if ($why !== null) {
                    return $this->fail('validation_failed', 'An acting key only accepts narrowing changes: ' . $why, $f);
                }
            }
            $set[] = $f . ' = :c_' . $f;
            $p['c_' . $f] = in_array($f, ['scopes', 'allowed_origins', 'allowed_ips'], true) ? json_encode($val) : $val;
        }
        if (!$set) {
            return ['ok' => true, 'record' => $before];
        }
        // Guard on the stored values the narrowing was validated against, so a concurrent edit is a
        // conflict instead of a lost update (one edit can no longer re-add what another removed).
        $p['g_scopes'] = (string)$row['scopes'];
        $p['g_ips'] = (string)$row['allowed_ips'];
        $p['g_origins'] = (string)$row['allowed_origins'];
        $p['g_expires'] = $row['expires_at'];
        $n = $this->write(
            'UPDATE ' . DB_PREFIX . 'api_key SET ' . implode(', ', $set) . ' WHERE api_key_id = :id AND status <> \'revoked\' '
            . 'AND scopes = :g_scopes AND allowed_ips = :g_ips AND allowed_origins = :g_origins AND expires_at <=> :g_expires',
            $p
        );
        if ($n < 1) {
            return $this->write_failed($n, 'The key was changed concurrently');
        }
        $after = $this->find_by_id($id);
        $this->write_audit('key.updated', $id, $actor_id, $before, $after);
        return ['ok' => true, 'record' => $after];
    }

    /**
     * No ownership check: a caller acting for an owner verifies owner_mundane_id === actor first.
     * pending -> revoked; active <-> suspended; active|suspended -> revoked. Revoked is final.
     */
    public function set_status(int $id, string $status, string $reason, int $actor_id): array
    {
        if (!in_array($status, ['active', 'suspended', 'revoked'], true)) {
            return $this->fail('validation_failed', 'Status must be active, suspended or revoked', 'status');
        }
        $row = $this->load_row('api_key_id = :id', ['id' => $id]);
        if ($row === null) {
            return $this->fail('not_found', 'No such key');
        }
        $from = (string)$row['status'];
        $ok = ($from === 'pending' && $status === 'revoked')
            || ($from === 'active' && in_array($status, ['suspended', 'revoked'], true))
            || ($from === 'suspended' && in_array($status, ['active', 'revoked'], true));
        if (!$ok) {
            return $this->fail('conflict', 'Cannot change status from ' . $from . ' to ' . $status);
        }
        $reason = substr(trim($reason), 0, 255);
        $before = $this->to_record($row);
        if ($status === 'revoked') {
            $n = $this->write(
                'UPDATE ' . DB_PREFIX . 'api_key SET status = \'revoked\', revoked_by = :by, revoked_at = :now, status_reason = :r '
                . 'WHERE api_key_id = :id AND status = :from',
                ['by' => $actor_id, 'now' => gmdate('Y-m-d H:i:s', $this->now()), 'r' => $reason, 'id' => $id, 'from' => $from]
            );
        } else {
            $n = $this->write(
                'UPDATE ' . DB_PREFIX . 'api_key SET status = :s, status_reason = :r WHERE api_key_id = :id AND status = :from',
                ['s' => $status, 'r' => $reason, 'id' => $id, 'from' => $from]
            );
        }
        if ($n !== 1) {
            return $this->write_failed($n, 'The key status changed concurrently');
        }
        $after = $this->find_by_id($id);
        $event = $status === 'revoked' ? 'key.revoked' : ($status === 'suspended' ? 'key.suspended' : 'key.resumed');
        $extra = ['reason' => $reason];
        if ($status === 'revoked') {
            $extra['revoked_by_role'] = $actor_id === (int)$row['owner_mundane_id'] ? 'owner' : 'admin';
        }
        $this->write_audit($event, $id, $actor_id, $before, $after, $extra);
        $this->notices()->notify_owner_(
            $status === 'revoked' ? 'revoked' : ($status === 'suspended' ? 'suspended' : 'resumed'),
            $after ?? $before,
            ['actor_id' => $actor_id]
        );
        return ['ok' => true, 'record' => $after];
    }

    /**
     * Rotation. An ordinary key: a successor with the same settings (key returned once) is created
     * at once and the old key's expiry becomes now + grace (or its own, if earlier); it cannot be
     * rotated again, since its own expiry is no longer the one a successor should copy. An acting key:
     * the successor is a new pending request carrying the grace days; the old key stays active
     * until the owner confirms the successor, then expires after the grace.
     */
    public function rotate_key(int $id, int $grace_days, int $actor_id): array
    {
        if ($grace_days < 0 || $grace_days > 30) {
            return $this->fail('validation_failed', 'Grace must be 0 to 30 days', 'grace_days');
        }
        if (!self::pepper_ok()) {
            return $this->fail('pepper_unavailable', 'API key pepper is not configured');
        }
        $row = $this->load_row('api_key_id = :id', ['id' => $id]);
        if ($row === null) {
            return $this->fail('not_found', 'No such key');
        }
        if ($row['status'] !== 'active') {
            return $this->fail('conflict', 'Only an active key can be rotated');
        }
        $old = $this->to_record($row);
        $spec = [
            'name' => $old['name'], 'description' => $old['description'], 'owner_mundane_id' => $old['owner_mundane_id'],
            'contact_email' => $old['contact_email'], 'key_type' => $old['key_type'], 'environment' => $old['environment'],
            'scopes' => $old['scopes'], 'allowed_origins' => $old['allowed_origins'], 'allowed_ips' => $old['allowed_ips'],
            'rate_per_minute' => $old['rate_per_minute'], 'quota_per_day' => $old['quota_per_day'],
            'expires_at' => $old['expires_at'],
        ];
        if ($old['acts_as_owner']) {
            // The owner has PENDING_DAYS to confirm, so an expiry inside that window would hand them a dead key.
            if ($old['expires_at'] === null || $this->ts($old['expires_at']) <= $this->now() + self::PENDING_DAYS * 86400) {
                $spec['expires_at'] = gmdate('Y-m-d H:i:s', $this->now() + self::ACTING_MAX_DAYS * 86400);
            }
            // The "already pending" check and the insert run under a row lock on the old key, so a
            // double-submitted rotate cannot create two pending successors.
            $this->db->BeginTrans();
            try {
                $locked = $this->rows(
                    'SELECT api_key_id FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = :id AND status = \'active\' FOR UPDATE',
                    ['id' => $id]
                );
                if (!$locked) {
                    $this->db->RollbackTrans();
                    return $this->fail('conflict', 'Only an active key can be rotated');
                }
                $pending = $this->rows(
                    'SELECT api_key_id FROM ' . DB_PREFIX . 'api_key WHERE rotated_from_id = :id AND status = \'pending\'',
                    ['id' => $id]
                );
                if ($pending) {
                    $this->db->RollbackTrans();
                    return $this->fail('conflict', 'A rotation of this key is already awaiting the owner');
                }
                $r = $this->create_request($spec, $actor_id, $id, $grace_days, true);
                if (!$r['ok']) {
                    $this->db->RollbackTrans();
                    return $r;
                }
            } catch (\Throwable $e) {
                $this->db->RollbackTrans();   // e.g. a lock-wait timeout: nothing half-done survives
                throw $e;
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail('internal_error', 'The rotation could not be saved');
            }
            $this->write_audit('key.requested', $r['record']['api_key_id'], $actor_id, null, $r['record']);
            if ($r['ok']) {
                $this->write_audit('key.rotated', $id, $actor_id, $old, $r['record'], ['successor_id' => $r['record']['api_key_id'], 'grace_days' => $grace_days]);
                $this->notices()->notify_owner_('rotated', $r['record']);
            }
            return $r;
        }

        if ($old['expires_at'] !== null && $this->ts($old['expires_at']) <= $this->now()) {
            return $this->fail('conflict', 'An expired key cannot be rotated; issue a new one');
        }
        $v = $this->validate_spec($spec, false);
        if (isset($v['error'])) {
            return $v;
        }
        // The successor and the old key's grace commit or roll back together, under a lock on the old key, so a rotate sent
        // twice cannot leave two live successors.
        $this->db->BeginTrans();
        try {
            $locked = $this->rows(
                'SELECT api_key_id FROM ' . DB_PREFIX . 'api_key WHERE api_key_id = :id AND status = \'active\' FOR UPDATE',
                ['id' => $id]
            );
            $earlier = $this->rows(
                'SELECT api_key_id FROM ' . DB_PREFIX . 'api_key WHERE rotated_from_id = :id LIMIT 1',
                ['id' => $id]
            );
        } catch (\Throwable $e) {
            $this->db->RollbackTrans();
            throw $e;
        }
        if (!$locked || $earlier) {
            $this->db->RollbackTrans();
            return $this->fail('conflict', !$locked ? 'Only an active key can be rotated' : 'This key was already rotated; rotate its successor, or issue a new key');
        }
        $made = $this->insert_new($v['spec'], 'active', $actor_id, $id, 0, true);
        if (!$made['ok']) {
            $this->db->RollbackTrans();
            return $made;
        }
        $graceEnd = $this->now() + $grace_days * 86400;
        $newExpiry = ($old['expires_at'] !== null && $this->ts($old['expires_at']) < $graceEnd)
            ? $old['expires_at'] : gmdate('Y-m-d H:i:s', $graceEnd);
        if ($newExpiry !== $old['expires_at']) {
            $n = $this->write(
                'UPDATE ' . DB_PREFIX . 'api_key SET expires_at = :e WHERE api_key_id = :id AND status = \'active\'',
                ['e' => $newExpiry, 'id' => $id]
            );
            if ($n !== 1) {
                $this->db->RollbackTrans();
                return $this->write_failed($n, 'The old key was changed concurrently');
            }
        }
        if (!$this->db->CommitTrans()) {
            return $this->fail('internal_error', 'The rotation could not be saved');
        }
        $prev = $this->find_by_id($id);
        $this->write_audit('key.rotated', $id, $actor_id, $old, $prev, ['successor_id' => $made['record']['api_key_id'], 'grace_days' => $grace_days]);
        return ['ok' => true, 'key' => $made['key'], 'record' => $made['record'], 'previous' => $prev];
    }

    /**
     * Follows a player merge: the merged-away player's keys move to the survivor. A key whose power comes from its
     * owner (it acts as them, or holds a scope that works only while they are an ORK admin) is revoked first, because
     * the survivor never agreed to it.
     */
    public function merge_owner(int $from_id, int $to_id, int $actor_id): void
    {
        foreach ($this->rows('SELECT ' . self::COLUMNS . ' FROM ' . DB_PREFIX . 'api_key WHERE owner_mundane_id = :o', ['o' => $from_id]) as $row) {
            $id = (int)$row['api_key_id'];
            $scopes = json_decode((string)$row['scopes'], true);
            $personal = (int)$row['acts_as_owner'] === 1
                || array_filter(is_array($scopes) ? $scopes : [], static fn ($s): bool => is_string($s) && self::is_admin_scope($s)) !== [];
            if ($personal && $row['status'] !== 'revoked'
                && !$this->set_status($id, 'revoked', 'owner merged into another player', $actor_id)['ok']) {
                throw new \RuntimeException('ApiKey::merge_owner could not revoke key ' . $id);
            }
            $before = $this->find_by_id($id);
            if ($this->write('UPDATE ' . DB_PREFIX . 'api_key SET owner_mundane_id = :o WHERE api_key_id = :id', ['o' => $to_id, 'id' => $id]) !== 1) {
                throw new \RuntimeException('ApiKey::merge_owner could not move key ' . $id);
            }
            $this->write_audit('key.updated', $id, $actor_id, $before, $this->find_by_id($id), ['reason' => 'owner merged']);
        }
    }

    // ---- internals --------------------------------------------------------

    /** A scope that works only while the key's owner is an ORK admin. */
    private static function is_admin_scope(string $scope): bool
    {
        return strpos($scope, 'admin:') === 0 || $scope === self::IDP_SCOPE;
    }

    /** @param bool $defer_audit the caller owns a transaction: it audits (key.requested) after commit */
    private function create_request(array $spec, int $actor_id, int $rotated_from, int $grace, bool $defer_audit = false): array
    {
        $spec['acts_as_owner'] = true;
        if (!self::pepper_ok()) {
            return $this->fail('pepper_unavailable', 'API key pepper is not configured');
        }
        $v = $this->validate_spec($spec, true);
        if (isset($v['error'])) {
            return $v;
        }
        $made = $this->insert_new($v['spec'], 'pending', $actor_id, $rotated_from, $grace, false);
        if (!$made['ok']) {
            return $made;
        }
        if ($defer_audit) {
            return ['ok' => true, 'record' => $made['record']];
        }
        $this->write_audit('key.requested', $made['record']['api_key_id'], $actor_id, null, $made['record']);
        if ($rotated_from <= 0) {
            $this->notices()->notify_owner_('requested', $made['record']);
        }
        return ['ok' => true, 'record' => $made['record']];
    }

    /**
     * Sets the predecessor's expiry to now + grace (never later than it already is). Runs inside the
     * caller's transaction and writes no audit row: the caller audits after commit.
     *
     * @return array{ok:bool,n:int,changed:bool,expires_at?:string,before?:array}
     */
    private function start_predecessor_grace(int $pred_id, int $grace_days): array
    {
        $row = $this->load_row('api_key_id = :id', ['id' => $pred_id]);
        if ($row === null || $row['status'] === 'revoked') {
            return ['ok' => true, 'n' => 0, 'changed' => false];
        }
        $end = $this->now() + $grace_days * 86400;
        if ($row['expires_at'] !== null && $this->ts($row['expires_at']) <= $end) {
            return ['ok' => true, 'n' => 0, 'changed' => false];
        }
        $e = gmdate('Y-m-d H:i:s', $end);
        $n = $this->write(
            'UPDATE ' . DB_PREFIX . 'api_key SET expires_at = :e WHERE api_key_id = :id AND status <> \'revoked\'',
            ['e' => $e, 'id' => $pred_id]
        );
        return ['ok' => $n === 1, 'n' => $n, 'changed' => $n === 1, 'expires_at' => $e, 'before' => $this->to_record($row)];
    }

    /**
     * Validates and normalises a key spec. $existing is the current record on update
     * (the owner is then not re-checked for restriction).
     *
     * @return array{spec:array}|array{ok:false,error:string,detail:string,field?:string}
     */
    private function validate_spec(array $spec, bool $acting, ?array $existing = null): array
    {
        $bad = fn (string $field, string $detail) => $this->fail('validation_failed', $detail, $field);

        $name = trim((string)($spec['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            return $bad('name', 'Name is required (100 characters at most)');
        }
        $description = (string)($spec['description'] ?? '');
        if (mb_strlen($description) > 500) {
            return $bad('description', 'Description is 500 characters at most');
        }
        $email = trim((string)($spec['contact_email'] ?? ''));
        if ($email !== '' && (strlen($email) > 165 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            return $bad('contact_email', 'Contact email is not valid');
        }
        $type = (string)($spec['key_type'] ?? '');
        if (!in_array($type, ['publishable', 'secret'], true)) {
            return $bad('key_type', 'key_type must be publishable or secret');
        }
        $env = (string)($spec['environment'] ?? 'live');
        if (!in_array($env, ['live', 'test'], true)) {
            return $bad('environment', 'environment must be live or test');
        }

        $scopes = $spec['scopes'] ?? [];
        if (!is_array($scopes)) {
            return $bad('scopes', 'Scopes must be a list');
        }
        $clean = [];
        foreach ($scopes as $sc) {
            if (!is_string($sc) || $sc === '') {
                return $bad('scopes', 'Scopes must be strings');
            }
            if ($sc === 'public') {
                return $bad('scopes', '"public" is implicit and cannot be stored');
            }
            if (!in_array($sc, \Ork\Api\Auth\Scopes::ALL, true)) {
                return $bad('scopes', 'Unknown scope: ' . $sc);
            }
            if ($type === 'publishable' && in_array($sc, \Ork\Api\Auth\Scopes::PUBLISHABLE_FORBIDDEN, true)) {
                return $bad('scopes', 'A publishable key cannot hold ' . $sc);
            }
            if ($acting && in_array($sc, \Ork\Api\Auth\Scopes::ACTS_AS_OWNER_FORBIDDEN, true)) {
                return $bad('scopes', 'An acting key cannot hold ' . $sc);
            }
            $clean[$sc] = $sc;
        }
        $scopes = array_values($clean);

        $origins = [];
        foreach ((array)($spec['allowed_origins'] ?? []) as $o) {
            $o = is_string($o) ? strtolower(trim($o)) : '';
            if ($o === '' || strlen($o) > 255 || !preg_match('#^https?://[^\s/]+$#', $o)) {
                return $bad('allowed_origins', 'Origins look like https://host[:port]');
            }
            $origins[$o] = $o;
        }
        $origins = array_values($origins);

        $ips = [];
        foreach ((array)($spec['allowed_ips'] ?? []) as $ip) {
            $n = is_string($ip) ? self::normalise_cidr(trim($ip)) : null;
            if ($n === null) {
                return $bad('allowed_ips', 'Allowed IPs are addresses or CIDR ranges');
            }
            $ips[$n] = $n;
        }
        $ips = array_values($ips);

        $rate = $spec['rate_per_minute'] ?? 0;
        $quota = $spec['quota_per_day'] ?? 0;
        if (!is_numeric($rate) || (int)$rate < 0 || (int)$rate != $rate || !is_numeric($quota) || (int)$quota < 0 || (int)$quota != $quota) {
            return $bad('rate_per_minute', 'Rate and quota are non-negative integers');
        }

        $expires = $this->normalise_time($spec['expires_at'] ?? null);
        if ($expires === false) {
            return $bad('expires_at', 'expires_at is not a valid time');
        }
        $unchanged = $existing !== null && $expires === $existing['expires_at'];
        if (!$unchanged && $expires !== null && $this->ts($expires) <= $this->now()) {
            return $bad('expires_at', 'expires_at must be in the future');
        }

        if ($acting) {
            if ($type !== 'secret') {
                return $bad('key_type', 'An acting key must be a secret key');
            }
            if (!$ips) {
                return $bad('allowed_ips', 'An acting key needs at least one allowed IP range');
            }
            if ($expires === null || (!$unchanged && $this->ts($expires) > $this->now() + self::ACTING_MAX_DAYS * 86400)) {
                return $bad('expires_at', 'An acting key needs an expiry within ' . self::ACTING_MAX_DAYS . ' days');
            }
        }

        $owner = (int)($spec['owner_mundane_id'] ?? 0);
        if ($existing === null) {
            $state = $owner > 0 ? $this->facts()->account_state($owner) : null;
            if ($state === null) {
                return $bad('owner_mundane_id', 'The owner does not exist');
            }
            if (!empty($state['restricted_now'])) {
                return $this->fail('owner_restricted', 'The owner account is restricted', 'owner_mundane_id');
            }
        } else {
            $owner = (int)$existing['owner_mundane_id'];
        }
        foreach ($scopes as $sc) {
            // Idp:integration links players to identity-provider accounts, so it is held like an admin scope.
            if (self::is_admin_scope($sc)) {
                $isNew = $existing === null || !in_array($sc, $existing['scopes'], true);
                if ($isNew && !$this->is_admin($owner)) {
                    return $bad('scopes', 'Only an ORK admin can own a key with ' . $sc);
                }
            }
        }
        if (in_array(self::IDP_SCOPE, $scopes, true)) {
            // The identity provider calls from known servers: the key works only from them (W-24 gate note).
            if (!$ips) {
                return $bad('allowed_ips', 'A key with ' . self::IDP_SCOPE . ' needs at least one allowed IP range');
            }
            // A range that covers a large part of the internet (0.0.0.0/0, ::/0, a /8) meets "has a
            // range" while defeating it. Every range must be at least as narrow as a /16 (IPv4) or a /48 (IPv6 site).
            foreach ($ips as $cidr) {
                [$addr, $prefix] = explode('/', $cidr, 2);
                $min = strpos($addr, ':') !== false ? self::IDP_MIN_PREFIX_V6 : self::IDP_MIN_PREFIX_V4;
                if ((int)$prefix < $min) {
                    return $bad('allowed_ips', 'A key with ' . self::IDP_SCOPE . ' allows IPv4 ranges of /' . self::IDP_MIN_PREFIX_V4
                        . ' or narrower and IPv6 ranges of /' . self::IDP_MIN_PREFIX_V6 . ' or narrower');
                }
            }
        }

        return ['spec' => [
            'name' => $name, 'description' => $description, 'contact_email' => $email,
            'key_type' => $type, 'environment' => $env, 'owner_mundane_id' => $owner,
            'scopes' => $scopes, 'allowed_origins' => $origins, 'allowed_ips' => $ips,
            'rate_per_minute' => (int)$rate, 'quota_per_day' => (int)$quota,
            'expires_at' => $expires, 'acts_as_owner' => $acting,
        ]];
    }

    /** Why a change widens an acting key, or null when it only narrows. */
    private function widening(string $field, $old, $new): ?string
    {
        switch ($field) {
            case 'scopes':
                $extra = array_diff($new, $old);
                return $extra ? 'adds ' . implode(',', $extra) : null;
            case 'allowed_ips':
                if (!$new) {
                    return 'removes the IP restriction';
                }
                return array_diff($new, $old) ? 'adds IP ranges' : null;
            case 'allowed_origins':
                if (!$new && $old) {
                    return 'removes the origin restriction';
                }
                return ($old && array_diff($new, $old)) ? 'adds origins' : null;
            case 'expires_at':
                if ($new === null || ($old !== null && $this->ts($new) > $this->ts($old))) {
                    return 'extends the expiry';
                }
                return null;
        }
        return null;
    }

    /** @return array{ok:true,key?:string,record:array}|array{ok:false,error:string,detail:string} */
    private function insert_new(array $s, string $status, int $actor_id, int $rotated_from, int $grace, bool $with_secret): array
    {
        $version = (int)self::cfg('version');
        $now = gmdate('Y-m-d H:i:s', $this->now());
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $gen = self::generate_key($s['key_type'], $s['environment']);
            if ($this->load_row('key_prefix = :p', ['p' => $gen['prefix']]) !== null) {
                continue;
            }
            $hash = $with_secret ? self::hash_key($gen['key'], $version) : '';
            $inserted = $this->write(
                'INSERT INTO ' . DB_PREFIX . 'api_key (key_prefix, key_type, environment, secret_hash, hash_version, name, description, '
                . 'owner_mundane_id, contact_email, scopes, acts_as_owner, allowed_origins, allowed_ips, rate_per_minute, quota_per_day, '
                . 'status, expires_at, rotated_from_id, rotation_grace_days, created_by, created_at, status_reason, last_client) VALUES '
                . '(:prefix, :type, :env, :hash, :ver, :name, :descr, :owner, :email, :scopes, :acts, :origins, :ips, :rate, :quota, '
                . ':status, :expires, :rot, :grace, :by, :now, \'\', \'\')',
                [
                    'prefix' => $gen['prefix'], 'type' => $s['key_type'], 'env' => $s['environment'], 'hash' => $hash, 'ver' => $version,
                    'name' => $s['name'], 'descr' => $s['description'], 'owner' => $s['owner_mundane_id'], 'email' => $s['contact_email'],
                    'scopes' => json_encode($s['scopes']), 'acts' => $s['acts_as_owner'] ? 1 : 0,
                    'origins' => json_encode($s['allowed_origins']), 'ips' => json_encode($s['allowed_ips']),
                    'rate' => $s['rate_per_minute'], 'quota' => $s['quota_per_day'], 'status' => $status,
                    'expires' => $s['expires_at'], 'rot' => $rotated_from, 'grace' => $grace, 'by' => $actor_id, 'now' => $now,
                ]
            );
            if ($inserted !== 1) {
                continue; // duplicate prefix or a failed insert: try another prefix
            }
            $row = $this->load_row('key_prefix = :p', ['p' => $gen['prefix']]);
            if ($row === null) {
                continue;
            }
            if ((int)$row['created_by'] !== $actor_id || $row['created_at'] !== $now || $row['name'] !== $s['name']) {
                continue; // someone else's row won the prefix; try another
            }
            $out = ['ok' => true, 'record' => $this->to_record($row)];
            if ($with_secret) {
                $out['key'] = $gen['key'];
            }
            return $out;
        }
        return $this->fail('conflict', 'Could not store the key');
    }

    private function compute_state(array $row): string
    {
        if ($row['status'] === 'revoked') {
            return 'revoked';
        }
        if ($row['status'] === 'suspended') {
            return 'suspended';
        }
        if ($row['status'] === 'pending') {
            return 'pending';
        }
        if ($row['expires_at'] !== null && $this->ts($row['expires_at']) <= $this->now()) {
            return 'expired';
        }
        return 'active';
    }

    /** The record shape: typed, JSON columns decoded, never secret_hash. */
    private function to_record(array $row): array
    {
        $arr = function ($v) {
            $d = json_decode((string)$v, true);
            return is_array($d) ? array_values($d) : [];
        };
        // An allow-list that does not decode is deny-all (a never-matching range), not "any address".
        $ips = function ($v) use ($arr) {
            $d = json_decode((string)$v, true);
            return is_array($d) ? array_values($d) : [self::DENY_ALL_RANGE];
        };
        $time = fn ($v) => ($v === null || $v === '' || strpos((string)$v, '0000-00-00') === 0) ? null : (string)$v;
        return [
            'api_key_id' => (int)$row['api_key_id'],
            'key_prefix' => (string)$row['key_prefix'],
            'key_type' => (string)$row['key_type'],
            'environment' => (string)$row['environment'],
            'hash_version' => (int)$row['hash_version'],
            'name' => (string)$row['name'],
            'description' => (string)$row['description'],
            'owner_mundane_id' => (int)$row['owner_mundane_id'],
            'contact_email' => (string)$row['contact_email'],
            'scopes' => $arr($row['scopes']),
            'acts_as_owner' => (int)$row['acts_as_owner'] === 1,
            'allowed_origins' => $arr($row['allowed_origins']),
            'allowed_ips' => $ips($row['allowed_ips']),
            'rate_per_minute' => (int)$row['rate_per_minute'],
            'quota_per_day' => (int)$row['quota_per_day'],
            'status' => (string)$row['status'],
            'owner_confirmed_at' => $time($row['owner_confirmed_at']),
            'expires_at' => $time($row['expires_at']),
            'rotated_from_id' => (int)$row['rotated_from_id'],
            'rotation_grace_days' => (int)$row['rotation_grace_days'],
            'created_by' => (int)$row['created_by'],
            'created_at' => (string)$row['created_at'],
            'revoked_by' => (int)$row['revoked_by'],
            'revoked_at' => $time($row['revoked_at']),
            'status_reason' => (string)$row['status_reason'],
            'last_used_at' => $time($row['last_used_at']),
            'last_client' => (string)$row['last_client'],
        ];
    }

    private function prefixed_columns(string $alias): string
    {
        // sql-gate: ok - self::COLUMNS is a class constant; $alias is always a literal at the call sites
        return implode(', ', array_map(fn ($c) => $alias . '.' . trim($c), explode(',', self::COLUMNS)));
    }

    private function load_row(string $where, array $params): ?array
    {
        $rows = $this->rows('SELECT ' . self::COLUMNS . ' FROM ' . DB_PREFIX . 'api_key WHERE ' . $where . ' LIMIT 1', $params);
        return $rows[0] ?? null;
    }

    /** @return array<int,array> */
    private function rows(string $sql, array $params): array
    {
        $this->db->Clear();
        foreach ($params as $k => $v) {
            $this->db->$k = $v;
        }
        $rs = $this->db->DataSet($sql);
        return ApiDb::rows_of($rs, 'ApiKey query');
    }

    /** Bound-parameter write. A null parameter is written as SQL NULL (yapo drops null values). */
    private function exec(string $sql, array $params): bool
    {
        $this->db->Clear();
        foreach ($params as $k => $v) {
            if ($v === null) {
                $sql = preg_replace('/:' . preg_quote($k, '/') . '\b/', 'NULL', $sql);
                continue;
            }
            $this->db->$k = $v;
        }
        return (bool)$this->db->ExecuteChecked($sql);
    }

    /**
     * Bound-parameter write returning the number of rows it changed, or -1 when the statement failed.
     * Protected so tests can inject a failure or a competing write.
     */
    protected function write(string $sql, array $params): int
    {
        if (!$this->exec($sql, $params)) {
            return -1;
        }
        $rows = $this->rows('SELECT ROW_COUNT() AS n', []);
        return $rows ? (int)$rows[0]['n'] : -1;
    }

    private function write_failed(int $n, string $conflict): array
    {
        return $n < 0 ? $this->fail('internal_error', 'The change could not be saved') : $this->fail('conflict', $conflict);
    }

    private function write_audit(string $event, int $key_id, int $actor_id, ?array $before, ?array $after, array $extra = []): void
    {
        $detail = $extra;
        if ($before !== null) {
            $detail['before'] = $before;
        }
        if ($after !== null) {
            $detail['after'] = $after;
        }
        ($this->audit ?? new ApiAudit())->write_event($event, [
            'api_key_id' => $key_id,
            'actor_mundane_id' => $actor_id,
            'target' => 'api_key:' . $key_id,
            'detail' => $detail,
        ]);
    }

    private function notices(): ApiKeyNotices
    {
        return new ApiKeyNotices();
    }

    private function facts(): ApiFacts
    {
        // a fresh instance per call: ApiFacts memoises, and restriction must be read live
        return $this->facts ?? new ApiFacts();
    }

    private function is_admin(int $player_id): bool
    {
        if ($this->admin_check !== null) {
            return (bool)($this->admin_check)($player_id);
        }
        return $player_id > 0 && (new AuthorizationGate())->check($player_id, AUTH_ADMIN, 0, AUTH_CREATE);
    }

    private function fail(string $error, string $detail, string $field = ''): array
    {
        $r = ['ok' => false, 'error' => $error, 'detail' => $detail];
        if ($field !== '') {
            $r['field'] = $field;
        }
        return $r;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }

    private function ts($s): int
    {
        return (int)strtotime((string)$s . ' UTC');
    }

    /** @return string|null|false Y-m-d H:i:s UTC, null for none, false when unparseable */
    private function normalise_time($v)
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable((string)$v, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function normalise_cidr(string $v): ?string
    {
        $parts = explode('/', $v);
        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $max = strpos($parts[0], ':') !== false ? 128 : 32;
        if (isset($parts[1])) {
            if (!ctype_digit($parts[1]) || (int)$parts[1] > $max) {
                return null;
            }
            return strtolower($parts[0]) . '/' . (int)$parts[1];
        }
        return strtolower($parts[0]) . '/' . $max;
    }

    private static function random_base62(int $len): string
    {
        $out = '';
        while (strlen($out) < $len) {
            foreach (str_split(random_bytes($len * 2)) as $b) {
                $n = ord($b);
                if ($n < 248) { // 248 = 62 * 4: unbiased
                    $out .= self::BASE62[$n % 62];
                    if (strlen($out) === $len) {
                        break;
                    }
                }
            }
        }
        return $out;
    }

    private static function cfg(string $name)
    {
        if (self::$cfg_override !== null && array_key_exists($name, self::$cfg_override)) {
            return self::$cfg_override[$name];
        }
        switch ($name) {
            case 'environment':
                return (string)getenv('ENVIRONMENT');
            case 'pepper':
                return defined('ORK_API_KEY_PEPPER') ? ORK_API_KEY_PEPPER : '';
            case 'previous':
                return defined('ORK_API_KEY_PEPPER_PREVIOUS') ? ORK_API_KEY_PEPPER_PREVIOUS : '';
            case 'version':
                return defined('ORK_API_KEY_PEPPER_VERSION') ? ORK_API_KEY_PEPPER_VERSION : 1;
            case 'dev_pepper':
                return defined('ORK_API_DEV_PEPPER') ? ORK_API_DEV_PEPPER : '';
        }
        return null;
    }
}
