<?php

require_once __DIR__ . '/waiver/WaiverProvider.php';
require_once __DIR__ . '/waiver/SignedWaiver.php';
require_once __DIR__ . '/waiver/WaiverProviders.php';
require_once __DIR__ . '/waiver/WaiverProviderExtras.php';

/**
 * Digital waivers: the domain class.
 *
 * A kingdom picks a waiver mode (none | manual | link | smartwaiver | waiverforever). Every
 * signing event is a row in ork_waiver; ork_waiver_config holds the kingdom's
 * settings (secrets sodium-encrypted by SecretBox); ork_waiver_intent ties a
 * provider waiver back to the ORK player who started signing.
 *
 * ork_mundane.waivered and ork_mundane.waiver_expires are the pair every report
 * reads, through activeSql()/activeExpr()/isActive() so no job has to flip a bit
 * at expiry. recompute() (and the set-based expireWaivers()) are their ONLY
 * writers: waivered = 1 exactly when the player has an `active` row for their
 * CURRENT kingdom whose expires_on is NULL or today-or-later (PHP date, never
 * CURDATE()), and waiver_expires is that row's expires_on.
 *
 * Methods that can refuse return ['Status' => 0, ...] on success or
 * ['Status' => 1|3, 'Error' => string] (1 invalid or not possible, 3 not
 * authorized). Methods marked "trusted" do no authorization (the caller already
 * did) and are not exposed through Model_Waiver.
 *
 * startup.php instantiates every class in this directory with no arguments, so
 * this class is all-static. It is never added to orkservice/Json/index.php: its
 * methods take a caller uid, not a token.
 */
final class Waiver
{
    public const MODES = ['none', 'manual', 'link', 'smartwaiver', 'waiverforever'];
    public const INGEST_VIAS = ['webhook', 'poll', 'sweep', 'sync'];      // anything else is stored as 'poll'
    public const SYNC_KINGDOM_COOLDOWN = 300;                             // seconds since last_sync_at
    public const MSG_SYNC_COOLDOWN = 'This kingdom was synced a few minutes ago. Please try again shortly.';
    public const MSG_NOT_PULL = 'This kingdom does not use a waiver provider that ORK can check.';
    public const TOKEN_TTL_SELF = 2592000;        // 30 days
    public const TOKEN_TTL_OFFICER = 86400;       // 24 h
    public const PREFILL_TTL = 86400;
    public const INTENT_REUSE_MIN_SECONDS = 600;
    public const INTENT_COOLDOWN_SECONDS = 60;
    public const MSG_PROVIDER_DOWN = "We couldn't reach the waiver provider — please try again in a minute.";
    public const MSG_COOLDOWN = 'Please wait a minute and try again.';
    public const MSG_NO_SECRET_KEY = 'The ORK administrator must set WAIVER_SECRET_KEY before a provider can be connected.';

    private const VIAS = ['profile', 'selfreg', 'qr_player', 'qr_static'];

    // ------------------------------------------------------------------
    // Flag predicate (pure): the one definition of "waivered" for readers
    // ------------------------------------------------------------------

    private static function predicateToday(?string $today): string
    {
        $today = $today ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) {
            throw new InvalidArgumentException('today must be Y-m-d');
        }
        return $today;
    }

    private static function predicateAlias(string $alias): string
    {
        if ($alias === '') {
            return '';
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            throw new InvalidArgumentException('invalid SQL alias');
        }
        return $alias . '.';
    }

    /** SQL: the player is waivered today (flag set and not past waiver_expires). */
    public static function activeSql(string $alias = 'm', ?string $today = null): string
    {
        $a = self::predicateAlias($alias);
        $t = self::predicateToday($today);
        return "({$a}waivered = 1 AND ({$a}waiver_expires IS NULL OR {$a}waiver_expires >= '{$t}'))";
    }

    public static function inactiveSql(string $alias = 'm', ?string $today = null): string
    {
        return '(NOT ' . self::activeSql($alias, $today) . ')';
    }

    /** SQL value 1/0, for `... AS waivered`. */
    public static function activeExpr(string $alias = 'm', ?string $today = null): string
    {
        return '(CASE WHEN ' . self::activeSql($alias, $today) . ' THEN 1 ELSE 0 END)';
    }

    /** The same rule for rows already in PHP. NULL or '' expiry means it never expires. */
    public static function isActive(mixed $waivered, mixed $waiverExpires, ?string $today = null): bool
    {
        $t = self::predicateToday($today);
        if ((int) $waivered !== 1) {
            return false;
        }
        return $waiverExpires === null || $waiverExpires === '' || substr((string) $waiverExpires, 0, 10) >= $t;
    }

    /** CLI-safe absolute UI route (UIR is undefined outside a web request). */
    public static function uiRoute(string $route): string
    {
        return HTTP_UI_REMOTE . 'index.php?Route=' . $route;
    }

    // ------------------------------------------------------------------
    // Small database helpers (SQL stays in this class)
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $binds name => value, bound as :name
     * @return list<array<string,mixed>>
     */
    private static function rows(string $sql, array $binds = []): array
    {
        global $DB;
        $DB->Clear();
        foreach ($binds as $k => $v) {
            $DB->$k = $v;
        }
        $rs = $DB->DataSet($sql);
        if (!$rs || !in_array($rs->__ERROR[0][1], ['00000', null], true)) {
            throw new RuntimeException('waiver read failed');
        }
        $out = [];
        while ($rs->Next()) {
            $out[] = $rs->CurrentFieldSet();
        }
        $DB->Clear();
        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function row(string $sql, array $binds = []): ?array
    {
        $r = self::rows($sql, $binds);
        return $r[0] ?? null;
    }

    private static function scalar(string $sql, array $binds = []): int
    {
        $r = self::row($sql, $binds);
        return $r === null ? 0 : (int) array_values($r)[0];
    }

    /** Run a write; throws on failure so callers can roll back. */
    private static function write(string $sql, array $binds = []): void
    {
        global $DB;
        $DB->Clear();
        foreach ($binds as $k => $v) {
            $DB->$k = $v;
        }
        $ok = $DB->ExecuteChecked($sql);
        $DB->Clear();
        if (!$ok) {
            throw new RuntimeException('waiver write failed');
        }
    }

    private static function insertId(): int
    {
        global $DB;
        return (int) $DB->GetLastInsertId();
    }

    private static function begin(): void
    {
        global $DB;
        $DB->Clear();
        $DB->Execute('START TRANSACTION');
    }

    private static function commit(): void
    {
        global $DB;
        $DB->Clear();
        $DB->Execute('COMMIT');
    }

    private static function rollback(): void
    {
        global $DB;
        $DB->Clear();
        $DB->Execute('ROLLBACK');
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** @param list<int> $ids */
    private static function intList(array $ids): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        return $ids ? implode(',', $ids) : '0';
    }

    // ------------------------------------------------------------------
    // Config
    // ------------------------------------------------------------------

    public static function canConfigure(int $uid, int $kingdomId): bool
    {
        if ($uid <= 0 || $kingdomId <= 0) {
            return false;
        }
        $auth = Ork3::$Lib->authorization;
        return (bool) $auth->HasAuthority($uid, AUTH_KINGDOM, $kingdomId, AUTH_EDIT)
            || (bool) $auth->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /** @return array<string,mixed>|null the kingdom's own config row */
    private static function cfgRow(int $kingdomId): ?array
    {
        return self::row('SELECT * FROM ' . DB_PREFIX . 'waiver_config WHERE kingdom_id = ' . (int) $kingdomId);
    }

    /** The kingdom whose config row applies: itself, else its parent (principalities, D1). */
    private static function ownerKingdomId(int $kingdomId): int
    {
        if (self::cfgRow($kingdomId) !== null) {
            return $kingdomId;
        }
        $k = self::row('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $kingdomId);
        $parent = (int) ($k['parent_kingdom_id'] ?? 0);
        if ($parent > 0 && $parent !== $kingdomId && self::cfgRow($parent) !== null) {
            return $parent;
        }
        return $kingdomId;
    }

    /** @return list<string> schema keys of type secret for a provider */
    private static function secretKeys(?WaiverProvider $p): array
    {
        $keys = [];
        if ($p !== null) {
            foreach ($p->settingsSchema() as $f) {
                if (($f['Type'] ?? '') === 'secret') {
                    $keys[] = $f['Key'];
                }
            }
        }
        return $keys;
    }

    /** @return array<string,string> decrypted secrets from a config row */
    private static function loadSecrets(?array $row, int $ownerKid): array
    {
        if ($row === null || (string) ($row['secrets_enc'] ?? '') === '') {
            return [];
        }
        $plain = SecretBox::decrypt((string) $row['secrets_enc'], 'kingdom:' . $ownerKid);
        $arr = $plain === null ? null : json_decode($plain, true);
        return is_array($arr) ? array_map('strval', $arr) : [];
    }

    /** @return array<string,mixed> */
    private static function loadSettings(?array $row): array
    {
        if ($row === null || (string) ($row['settings_json'] ?? '') === '') {
            return [];
        }
        $arr = json_decode((string) $row['settings_json'], true);
        return is_array($arr) ? $arr : [];
    }

    /** @return array<string,mixed> non-secret provider bookkeeping (provider_meta_json) */
    private static function loadMeta(?array $row): array
    {
        if ($row === null || (string) ($row['provider_meta_json'] ?? '') === '') {
            return [];
        }
        $arr = json_decode((string) $row['provider_meta_json'], true);
        return is_array($arr) ? $arr : [];
    }

    /** Best effort: merge $patch into provider_meta_json['webhook']; $replaceKeys replaces whole keys, others are merged. */
    private static function updateWebhookMeta(int $ownerKid, array $patch): void
    {
        try {
            $row = self::cfgRow($ownerKid);
            if ($row === null) {
                return;
            }
            $meta = self::loadMeta($row);
            $meta['webhook'] = array_merge((array) ($meta['webhook'] ?? []), $patch);
            self::write(
                'UPDATE ' . DB_PREFIX . 'waiver_config SET provider_meta_json = :m WHERE kingdom_id = :kid',
                ['m' => json_encode($meta), 'kid' => $ownerKid]
            );
        } catch (Throwable $e) {
            // best effort
        }
    }

    private static function webhookUrlFor(string $mode, int $kingdomId, int $nonce): string
    {
        return self::uiRoute('Waiver/webhook/' . $mode . '/' . $kingdomId . '/' . self::webhookToken($mode, $kingdomId, $nonce));
    }

    private static function urlHash(string $url): string
    {
        return substr(hash('sha256', $url), 0, 12);
    }

    /** Generic readiness (spec §15.3): a provider, the SecretBox key when it has secret fields, required fields set, no validation errors. */
    private static function isReady(?WaiverProvider $provider, array $settings, array $secrets): bool
    {
        if ($provider === null) {
            return false;
        }
        $secretKeys = self::secretKeys($provider);
        if ($secretKeys && !SecretBox::isConfigured()) {
            return false;
        }
        foreach ($provider->settingsSchema() as $f) {
            if (empty($f['Required'])) {
                continue;
            }
            $v = ($f['Type'] ?? '') === 'secret' ? ($secrets[$f['Key']] ?? '') : ($settings[$f['Key']] ?? '');
            if (trim((string) $v) === '') {
                return false;
            }
        }
        try {
            return !$provider->validateSettings($settings, $secrets);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Resolved config (principality falls back to its parent). Never contains secrets.
     *
     * WarnDays is always WaiverNotice::WARN_DAYS. Webhook is
     * {Subscriptions:list<{Id,Event,TemplateId,Current:bool}>, LastAt:?string, LastSignature:?string,
     *  CanInstall:bool, HasSecret:bool, Stale:bool}.
     *
     * @return array{KingdomId:int, OwnerKingdomId:int, Inherited:bool, HasRow:bool, Mode:string, ExpireDays:?int, WarnDays:int,
     *   ParkMovePolicy:string, Instructions:string, Settings:array<string,mixed>, SecretMasks:array<string,string>,
     *   WebhookUrl:?string, LastSyncAt:?string, LastError:?string, LastErrorAt:?string, LegacyDatedAt:?string,
     *   SecretKeyConfigured:bool, ProviderLabel:string, Ready:bool, Webhook:array}
     */
    public static function getConfig(int $kingdomId): array
    {
        $owner = self::ownerKingdomId($kingdomId);
        $row = self::cfgRow($owner);
        $cfg = [
            'KingdomId' => $kingdomId, 'OwnerKingdomId' => $owner, 'Inherited' => $owner !== $kingdomId,
            'HasRow' => $row !== null, 'Mode' => 'none', 'ExpireDays' => 365, 'WarnDays' => WaiverNotice::WARN_DAYS,
            'ParkMovePolicy' => 'keep', 'Instructions' => '', 'Settings' => [], 'SecretMasks' => [],
            'WebhookUrl' => null, 'LastSyncAt' => null, 'LastError' => null, 'LastErrorAt' => null,
            'LegacyDatedAt' => null, 'SecretKeyConfigured' => SecretBox::isConfigured(),
            'ProviderLabel' => 'None', 'Ready' => false,
            'Webhook' => ['Subscriptions' => [], 'LastAt' => null, 'LastSignature' => null, 'CanInstall' => false, 'HasSecret' => false, 'Stale' => false],
        ];
        if ($row === null) {
            return $cfg;
        }
        $mode = in_array($row['mode'], self::MODES, true) ? (string) $row['mode'] : 'none';
        $settings = self::loadSettings($row);
        $secrets = self::loadSecrets($row, $owner);
        $provider = in_array($mode, WaiverProviders::PROVIDER_MODES, true) ? WaiverProviders::get($mode) : null;

        $masks = [];
        foreach (self::secretKeys($provider) as $k) {
            if (($secrets[$k] ?? '') !== '') {
                $masks[$k] = SecretBox::mask($secrets[$k]);
            }
        }
        $ready = self::isReady($provider, $settings, $secrets);
        $modeLabels = array_column(WaiverProviders::modes(), 'Label', 'Id');
        $webhook = null;
        if (in_array($mode, WaiverProviders::PULL_MODES, true) && SecretBox::isConfigured()) {
            $webhook = self::webhookUrlFor($mode, $owner, (int) $row['webhook_nonce']);
        }
        $meta = self::loadMeta($row)['webhook'] ?? [];
        $subs = [];
        $stale = false;
        $curHash = $webhook !== null ? self::urlHash($webhook) : null;
        foreach ((array) ($meta['subscriptions'] ?? []) as $s) {
            if (!is_array($s) || !isset($s['Id'])) {
                continue;
            }
            $current = $mode === 'waiverforever' && $curHash !== null
                && (string) ($s['Hash'] ?? '') === $curHash
                && (string) ($s['TemplateId'] ?? '') === trim((string) ($settings['template_id'] ?? ''));
            $stale = $stale || !$current;
            $subs[] = ['Id' => (string) $s['Id'], 'Event' => (string) ($s['Event'] ?? ''), 'TemplateId' => (string) ($s['TemplateId'] ?? ''), 'Current' => $current];
        }
        $sig = $meta['last_signature'] ?? null;
        $webhookInfo = [
            'Subscriptions' => $subs,
            'LastAt' => isset($meta['last_at']) ? (string) $meta['last_at'] : null,
            'LastSignature' => in_array($sig, ['verified', 'failed', 'unchecked'], true) ? $sig : null,
            'CanInstall' => $ready && $provider instanceof WaiverWebhookInstaller,
            'HasSecret' => isset($masks['webhook_secret']),
            'Stale' => $stale,
        ];
        return array_merge($cfg, [
            'Mode' => $mode,
            'ExpireDays' => $row['expire_days'] === null ? null : (int) $row['expire_days'],
            'WarnDays' => WaiverNotice::WARN_DAYS,
            'Webhook' => $webhookInfo,
            'ParkMovePolicy' => $row['park_move_policy'] === 'clear' ? 'clear' : 'keep',
            'Instructions' => (string) $row['instructions'],
            'Settings' => $settings,
            'SecretMasks' => $masks,
            'WebhookUrl' => $webhook,
            'LastSyncAt' => $row['last_sync_at'] !== null ? (string) $row['last_sync_at'] : null,
            'LastError' => $row['last_error'] !== null ? (string) $row['last_error'] : null,
            'LastErrorAt' => $row['last_error_at'] !== null ? (string) $row['last_error_at'] : null,
            'LegacyDatedAt' => $row['legacy_dated_at'] !== null ? (string) $row['legacy_dated_at'] : null,
            'ProviderLabel' => $provider !== null ? $provider->label() : (string) ($modeLabels[$mode] ?? $mode),
            'Ready' => $ready,
        ]);
    }

    /**
     * Normalise save/test input against the provider schema.
     *
     * @return array{Error?:string, Mode?:string, ExpireDays?:?int, ParkMovePolicy?:string,
     *   Instructions?:string, Settings?:array, Secrets?:array, SecretsChanged?:list<string>, Provider?:?WaiverProvider}
     */
    private static function parseInput(int $kingdomId, array $in): array
    {
        $row = self::cfgRow($kingdomId);
        $mode = (string) ($in['Mode'] ?? ($row['mode'] ?? 'none'));
        if (!in_array($mode, self::MODES, true)) {
            return ['Error' => 'Unknown waiver mode.'];
        }
        if (array_key_exists('ExpireDays', $in)) {
            $d = $in['ExpireDays'];
            if ($d === null || $d === '') {
                $expire = null;
            } elseif (is_numeric($d) && (int) $d == $d && (int) $d >= 1 && (int) $d <= 3650) {
                $expire = (int) $d;
            } else {
                return ['Error' => 'Expiry must be between 1 and 3650 days, or never.'];
            }
        } else {
            $expire = $row === null ? 365 : ($row['expire_days'] === null ? null : (int) $row['expire_days']);
        }
        // WarnDays input is accepted and ignored: the warning window is the fixed WaiverNotice::WARN_DAYS.
        $policy = (string) ($in['ParkMovePolicy'] ?? ($row['park_move_policy'] ?? 'keep'));
        if (!in_array($policy, ['keep', 'clear'], true)) {
            return ['Error' => 'Unknown park move policy.'];
        }
        $instr = array_key_exists('Instructions', $in) ? (string) $in['Instructions'] : (string) ($row['instructions'] ?? '');
        $instr = trim(strip_tags($instr));
        if (function_exists('mb_substr')) {
            $instr = mb_substr($instr, 0, 1000);
        } else {
            $instr = substr($instr, 0, 1000);
        }

        $stored = self::loadSettings($row);
        $storedSecrets = self::loadSecrets($row, $kingdomId);
        $provider = in_array($mode, WaiverProviders::PROVIDER_MODES, true) ? WaiverProviders::get($mode) : null;
        $settings = $stored;
        $secrets = $storedSecrets;
        $changed = [];
        if (in_array($mode, WaiverProviders::PROVIDER_MODES, true)) {
            if ($provider === null) {
                return ['Error' => 'That waiver provider is not available.'];
            }
            $inSettings = is_array($in['Settings'] ?? null) ? $in['Settings'] : [];
            $settings = [];
            $secrets = [];
            foreach ($provider->settingsSchema() as $f) {
                $key = $f['Key'];
                $type = $f['Type'];
                $have = array_key_exists($key, $inSettings);
                if ($type === 'secret') {
                    $val = $have ? trim((string) $inSettings[$key]) : '';
                    if ($val !== '') {
                        $secrets[$key] = $val;
                        if (($storedSecrets[$key] ?? '') !== $val) {
                            $changed[] = $key;
                        }
                    } elseif (($storedSecrets[$key] ?? '') !== '') {
                        $secrets[$key] = $storedSecrets[$key];
                    }
                    continue;
                }
                if ($have) {
                    $val = $inSettings[$key];
                } elseif (array_key_exists($key, $stored)) {
                    $val = $stored[$key];
                } else {
                    $val = $f['Default'] ?? ($type === 'bool' ? false : '');
                }
                if ($type === 'bool') {
                    $settings[$key] = filter_var($val, FILTER_VALIDATE_BOOLEAN);
                } else {
                    $settings[$key] = trim((string) $val);
                }
            }
            if (self::secretKeys($provider) && !SecretBox::isConfigured()) {
                return ['Error' => self::MSG_NO_SECRET_KEY];
            }
            if ($secrets && !SecretBox::isConfigured()) {
                return ['Error' => self::MSG_NO_SECRET_KEY];
            }
            $errors = $provider->validateSettings($settings, $secrets);
            if ($errors) {
                return ['Error' => implode(' ', $errors)];
            }
        }
        return [
            'Mode' => $mode, 'ExpireDays' => $expire, 'ParkMovePolicy' => $policy,
            'Instructions' => $instr, 'Settings' => $settings, 'Secrets' => $secrets,
            'SecretsChanged' => $changed, 'Provider' => $provider,
        ];
    }

    /** Public state for audit rows: no secrets, no masks, no webhook URL. */
    private static function auditView(array $cfg): array
    {
        unset($cfg['SecretMasks'], $cfg['WebhookUrl'], $cfg['LastError'], $cfg['LastErrorAt']);
        return $cfg;
    }

    /** @return array{Status:int, Error?:string, Config?:array, LegacyDated?:int} */
    public static function saveConfig(int $uid, int $kingdomId, array $in): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to change this kingdom\'s waiver settings.'];
        }
        if (self::row('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $kingdomId) === null) {
            return ['Status' => 1, 'Error' => 'Unknown kingdom.'];
        }
        $p = self::parseInput($kingdomId, $in);
        if (isset($p['Error'])) {
            return ['Status' => 1, 'Error' => $p['Error']];
        }
        $existing = self::cfgRow($kingdomId);
        $prior = self::auditView(self::getConfig($kingdomId));
        $now = self::now();

        $settings = $p['Settings'];
        $secrets = $p['Secrets'];
        if (!in_array($p['Mode'], WaiverProviders::PROVIDER_MODES, true)) {
            // none / manual: keep whatever provider settings were stored.
            $settings = self::loadSettings($existing);
            $secrets = self::loadSecrets($existing, $kingdomId);
        }
        $secretsEnc = null;
        if ($secrets) {
            if (!SecretBox::isConfigured()) {
                return ['Status' => 1, 'Error' => self::MSG_NO_SECRET_KEY];
            }
            $secretsEnc = SecretBox::encrypt(json_encode($secrets), 'kingdom:' . $kingdomId);
        }
        $legacyDated = 0;
        try {
            self::begin();
            $binds = [
                'kid' => $kingdomId, 'mode' => $p['Mode'], 'exp' => $p['ExpireDays'],
                'policy' => $p['ParkMovePolicy'], 'instr' => $p['Instructions'],
                'settings' => $settings ? json_encode($settings) : null, 'secrets' => $secretsEnc,
                'uid' => $uid, 'now' => $now,
            ];
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver_config (kingdom_id, mode, expire_days, park_move_policy, instructions,'
                . ' settings_json, secrets_enc, updated_by, created_at, updated_at)'
                . ' VALUES (:kid, :mode, :exp, :policy, :instr, :settings, :secrets, :uid, :now, :now)'
                . ' ON DUPLICATE KEY UPDATE mode = VALUES(mode), expire_days = VALUES(expire_days),'
                . ' park_move_policy = VALUES(park_move_policy), instructions = VALUES(instructions),'
                . ' settings_json = VALUES(settings_json), secrets_enc = VALUES(secrets_enc),'
                . ' updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                $binds
            );
            // D2: first time expiry is on for a real mode, date the undated active rows from today.
            $already = $existing !== null && $existing['legacy_dated_at'] !== null;
            if ($p['Mode'] !== 'none' && $p['ExpireDays'] !== null && !$already) {
                $until = date('Y-m-d', strtotime('+' . (int) $p['ExpireDays'] . ' days', strtotime(date('Y-m-d'))));
                $legacyDated = self::scalar(
                    'SELECT COUNT(*) FROM ' . DB_PREFIX . "waiver WHERE kingdom_id = :kid AND status = 'active' AND expires_on IS NULL",
                    ['kid' => $kingdomId]
                );
                // The players affected, read before their rows get a date.
                $datedMids = array_map('intval', array_column(self::rows(
                    'SELECT DISTINCT mundane_id FROM ' . DB_PREFIX . "waiver WHERE kingdom_id = :kid AND status = 'active' AND expires_on IS NULL",
                    ['kid' => $kingdomId]
                ), 'mundane_id'));
                self::write(
                    'UPDATE ' . DB_PREFIX . "waiver SET expires_on = :until, updated_at = :now WHERE kingdom_id = :kid AND status = 'active' AND expires_on IS NULL",
                    ['until' => $until, 'now' => $now, 'kid' => $kingdomId]
                );
                foreach (array_chunk($datedMids, 500) as $chunk) {
                    self::write(
                        'UPDATE ' . DB_PREFIX . 'mundane SET waiver_expires = :until WHERE mundane_id IN (' . self::intList($chunk) . ')'
                        . ' AND kingdom_id = :kid AND waivered = 1 AND is_legend = 0',
                        ['until' => $until, 'kid' => $kingdomId]
                    );
                }
                self::write(
                    'UPDATE ' . DB_PREFIX . 'waiver_config SET legacy_dated_at = :now WHERE kingdom_id = :kid',
                    ['now' => $now, 'kid' => $kingdomId]
                );
            }
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
            return ['Status' => 1, 'Error' => 'The waiver settings could not be saved.'];
        }
        $post = self::auditView(self::getConfig($kingdomId));
        Ork3::$Lib->dangeraudit->audit('Waiver::SaveConfig', [
            'KingdomId' => $kingdomId, 'Mode' => $p['Mode'], 'ExpireDays' => $p['ExpireDays'],
            'ParkMovePolicy' => $p['ParkMovePolicy'], 'SecretsChanged' => $p['SecretsChanged'], 'by_whom_id' => $uid,
        ], 'Kingdom', $kingdomId, $prior, $post);
        return ['Status' => 0, 'Config' => self::getConfig($kingdomId), 'LegacyDated' => $legacyDated];
    }

    /** @return array{Status:int, Ok?:bool, Message?:string, Templates?:list<array>, Warnings?:list<string>, Error?:string} */
    public static function testConnection(int $uid, int $kingdomId, array $in): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to change this kingdom\'s waiver settings.'];
        }
        $p = self::parseInput($kingdomId, $in);
        if (isset($p['Error'])) {
            return ['Status' => 1, 'Error' => $p['Error']];
        }
        if ($p['Provider'] === null) {
            return ['Status' => 0, 'Ok' => true, 'Message' => 'This mode has no connection to test.', 'Templates' => [], 'Warnings' => []];
        }
        $hookUrl = null;
        $hookRow = self::cfgRow($kingdomId);
        if ($hookRow !== null && in_array($p['Mode'], WaiverProviders::PULL_MODES, true) && SecretBox::isConfigured()) {
            $hookUrl = self::webhookUrlFor($p['Mode'], $kingdomId, (int) $hookRow['webhook_nonce']);
        }
        try {
            $r = $p['Provider']->testConnection($p['Settings'], $p['Secrets'], [
                'KingdomId' => $kingdomId, 'Mode' => $p['Mode'], 'ExpireDays' => $p['ExpireDays'], 'WebhookUrl' => $hookUrl,
            ]);
        } catch (Throwable $e) {
            return ['Status' => 0, 'Ok' => false, 'Message' => self::safeError($e, $p['Secrets']), 'Templates' => [], 'Warnings' => []];
        }
        return [
            'Status' => 0, 'Ok' => (bool) ($r['Ok'] ?? false), 'Message' => (string) ($r['Message'] ?? ''),
            'Templates' => array_values($r['Templates'] ?? []), 'Warnings' => array_values($r['Warnings'] ?? []),
        ];
    }

    /** An exception message safe to store or show: secrets masked, trimmed to 255. */
    private static function safeError(Throwable $e, array $secrets): string
    {
        $msg = trim($e->getMessage()) !== '' ? $e->getMessage() : get_class($e);
        foreach ($secrets as $s) {
            if ((string) $s !== '') {
                $msg = str_replace((string) $s, '***', $msg);
            }
        }
        return function_exists('mb_substr') ? mb_substr($msg, 0, 255) : substr($msg, 0, 255);
    }

    /** @return array{Status:int, WebhookUrl?:?string, Error?:string} */
    public static function rotateWebhook(int $uid, int $kingdomId): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to change this kingdom\'s waiver settings.'];
        }
        if (!SecretBox::isConfigured()) {
            return ['Status' => 1, 'Error' => self::MSG_NO_SECRET_KEY];
        }
        $row = self::cfgRow($kingdomId);
        if ($row === null) {
            return ['Status' => 1, 'Error' => 'Save the waiver settings first.'];
        }
        try {
            self::write(
                'UPDATE ' . DB_PREFIX . 'waiver_config SET webhook_nonce = webhook_nonce + 1, updated_by = :uid, updated_at = :now WHERE kingdom_id = :kid',
                ['uid' => $uid, 'now' => self::now(), 'kid' => $kingdomId]
            );
        } catch (Throwable $e) {
            return ['Status' => 1, 'Error' => 'The webhook URL could not be rotated.'];
        }
        Ork3::$Lib->dangeraudit->audit('Waiver::RotateWebhook', [
            'KingdomId' => $kingdomId, 'by_whom_id' => $uid,
        ], 'Kingdom', $kingdomId, null, ['Rotated' => true]);
        return ['Status' => 0, 'WebhookUrl' => self::getConfig($kingdomId)['WebhookUrl']];
    }

    public static function webhookToken(string $mode, int $kingdomId, int $nonce): string
    {
        return substr(hash_hmac('sha256', "webhook:$mode:$kingdomId:$nonce", SecretBox::deriveKey('ork-waiver-webhook')), 0, 40);
    }

    /** @return list<array{Id:string,Label:string,Schema:list<array>}> */
    public static function modesForUi(): array
    {
        $out = [];
        foreach (WaiverProviders::modes() as $m) {
            $p = $m['HasProvider'] ? WaiverProviders::get($m['Id']) : null;
            $out[] = ['Id' => $m['Id'], 'Label' => $p !== null ? $p->label() : $m['Label'], 'Schema' => $p !== null ? $p->settingsSchema() : []];
        }
        return $out;
    }

    public static function signingAvailable(int $kingdomId): bool
    {
        $c = self::getConfig($kingdomId);
        return $c['Ready'] && in_array($c['Mode'], WaiverProviders::PROVIDER_MODES, true);
    }

    /** @return array{Status:int, Url?:string, Error?:string} */
    public static function previewLinkUrl(int $uid, int $kingdomId, string $urlTemplate): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to change this kingdom\'s waiver settings.'];
        }
        $provider = WaiverProviders::get('link');
        if ($provider === null) {
            return ['Status' => 1, 'Error' => 'That waiver provider is not available.'];
        }
        $settings = ['url_template' => trim($urlTemplate)];
        $errors = $provider->validateSettings($settings, []);
        if ($errors) {
            return ['Status' => 1, 'Error' => implode(' ', $errors)];
        }
        $signer = self::resolveSigner($uid);
        if ($signer === null) {
            return ['Status' => 1, 'Error' => 'Your own player record could not be used for a preview.'];
        }
        $nonce = '0123456789abcdef';
        try {
            $r = $provider->beginSigning($settings, [], $signer, [
                'IntentId' => 0, 'Nonce' => $nonce, 'Reference' => 'ork_' . $uid . '_' . $nonce, 'ReturnUrl' => self::uiRoute('Waiver/done'),
            ]);
        } catch (Throwable $e) {
            return ['Status' => 1, 'Error' => 'The link could not be previewed.'];
        }
        return ['Status' => 0, 'Url' => (string) $r['Url']];
    }

    // ------------------------------------------------------------------
    // Flag, status and trusted writes
    // ------------------------------------------------------------------

    /**
     * The flag pair the player's rows imply for their current kingdom: waivered 1/0 and the expires_on
     * of the valid active row (never-expiring first, else the latest date; NULL when it never expires).
     *
     * @return array{0:int,1:?string}
     */
    private static function pairFor(int $mundaneId, int $kingdomId, string $today): array
    {
        $r = self::row(
            'SELECT expires_on FROM ' . DB_PREFIX . "waiver WHERE mundane_id = :mid AND kingdom_id = :kid AND status = 'active'"
            . ' AND (expires_on IS NULL OR expires_on >= :today) ORDER BY (expires_on IS NULL) DESC, expires_on DESC LIMIT 1',
            ['mid' => $mundaneId, 'kid' => $kingdomId, 'today' => $today]
        );
        if ($r === null) {
            return [0, null];
        }
        return [1, $r['expires_on'] !== null ? substr((string) $r['expires_on'], 0, 10) : null];
    }

    /** Trusted. Self-heals, recomputes and writes ork_mundane.waivered + waiver_expires; returns the flag. */
    public static function recompute(int $mundaneId): int
    {
        $m = self::row(
            'SELECT mundane_id, kingdom_id, park_id, waivered, waiver_expires, is_legend FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid',
            ['mid' => $mundaneId]
        );
        if ($m === null) {
            return 0;
        }
        $current = (int) $m['waivered'];
        if ((int) $m['is_legend'] === 1) {
            return $current;  // D15: a Legend's flag is left as it is
        }
        $kid = (int) $m['kingdom_id'];
        $now = self::now();
        if ($current === 1 && self::scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . 'waiver WHERE mundane_id = :mid', ['mid' => $mundaneId]) === 0) {
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on,'
                . " created_by, created_at, updated_at) VALUES (:mid, :kid, :pid, 'legacy', 'active', 'legacy', NULL, NULL, 0, :now, :now)",
                ['mid' => $mundaneId, 'kid' => $kid, 'pid' => (int) $m['park_id'], 'now' => $now]
            );
        }
        [$flag, $exp] = self::pairFor($mundaneId, $kid, date('Y-m-d'));
        $curExp = $m['waiver_expires'] !== null ? substr((string) $m['waiver_expires'], 0, 10) : null;
        if ($flag !== $current || $exp !== $curExp) {
            self::write(
                'UPDATE ' . DB_PREFIX . 'mundane SET waivered = :f, waiver_expires = :e, modified = :now WHERE mundane_id = :mid',
                ['f' => $flag, 'e' => $exp, 'now' => $now, 'mid' => $mundaneId]
            );
            self::bust($mundaneId);
        }
        return $flag;
    }

    /**
     * Trusted. recompute(), then assigns only `waivered` on a yapo mundane so a later save cannot disagree
     * with the stored date. Never assigns waiver_expires (yapo drops null SETs).
     */
    public static function recomputeInto(object $mundane, int $mundaneId): int
    {
        $flag = self::recompute($mundaneId);
        $mundane->waivered = $flag;
        return $flag;
    }

    private static function bust(int $mundaneId): void
    {
        Ork3::$Lib->player->bustRosterCachesForPlayer($mundaneId);
        Ork3::$Lib->player->bustPlayerProfileCaches($mundaneId);
    }

    /**
     * Never contains the signer's name. Waivered is the predicate applied to the raw pair (isActive).
     *
     * @return array{MundaneId:int, KingdomId:int, Mode:string, State:string, WaiverId:?int,
     *   Source:?string, ConfirmMethod:?string, SignedAt:?string, ExpiresOn:?string, WarnDays:int, CanSign:bool,
     *   ProviderLabel:string, Instructions:string, Waivered:int, OpenIntent:bool}
     */
    public static function statusFor(int $mundaneId, bool $repair = false): array
    {
        return self::statusAt($mundaneId, date('Y-m-d'), $repair);
    }

    private static function statusAt(int $mundaneId, string $today, bool $repair): array
    {
        $m = self::row(
            'SELECT kingdom_id, waivered, waiver_expires, is_legend FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid',
            ['mid' => $mundaneId]
        );
        $kid = (int) ($m['kingdom_id'] ?? 0);
        $cfg = self::getConfig($kid);
        $out = [
            'MundaneId' => $mundaneId, 'KingdomId' => $kid, 'Mode' => $cfg['Mode'], 'State' => 'none', 'WaiverId' => null,
            'Source' => null, 'ConfirmMethod' => null, 'SignedAt' => null, 'ExpiresOn' => null,
            'WarnDays' => WaiverNotice::WARN_DAYS,
            'CanSign' => $cfg['Ready'] && in_array($cfg['Mode'], WaiverProviders::PROVIDER_MODES, true),
            'ProviderLabel' => $cfg['ProviderLabel'], 'Instructions' => $cfg['Instructions'],
            'Waivered' => self::isActive($m['waivered'] ?? 0, $m['waiver_expires'] ?? null, $today) ? 1 : 0,
            'OpenIntent' => false,
        ];
        if ($m === null) {
            return $out;
        }
        if (in_array($cfg['Mode'], WaiverProviders::PULL_MODES, true)) {
            $out['OpenIntent'] = self::scalar(
                'SELECT COUNT(*) FROM ' . DB_PREFIX . 'waiver_intent WHERE mundane_id = :mid AND kingdom_id = :kid AND provider = :prov'
                . ' AND completed_waiver_id IS NULL AND created_at > :since',
                ['mid' => $mundaneId, 'kid' => $kid, 'prov' => $cfg['Mode'], 'since' => date('Y-m-d H:i:s', time() - 7 * 86400)]
            ) > 0;
        }
        $rows = self::rows(
            'SELECT waiver_id, source, status, confirm_method, signed_at, expires_on, created_at FROM ' . DB_PREFIX
            . 'waiver WHERE mundane_id = :mid AND kingdom_id = :kid ORDER BY waiver_id DESC',
            ['mid' => $mundaneId, 'kid' => $kid]
        );
        $fill = static function (array $r) use (&$out): void {
            $out['Source'] = (string) $r['source'];
            $out['ConfirmMethod'] = (string) $r['confirm_method'];
            $out['SignedAt'] = $r['signed_at'] !== null ? (string) $r['signed_at'] : null;
            $out['ExpiresOn'] = $r['expires_on'] !== null ? (string) $r['expires_on'] : null;
        };
        $active = null;
        $newestNonPending = null;
        foreach ($rows as $r) {
            if ($r['status'] === 'pending') {
                continue;  // legacy rows from an early build; link mode no longer records anything
            }
            $newestNonPending = $newestNonPending ?? $r;
            if ($active === null && $r['status'] === 'active' && ($r['expires_on'] === null || (string) $r['expires_on'] >= $today)) {
                $active = $r;
            }
        }
        if ($active !== null) {
            $out['State'] = 'active';
            $out['WaiverId'] = (int) $active['waiver_id'];
            $fill($active);
        } elseif ($newestNonPending !== null && in_array($newestNonPending['status'], ['active', 'expired'], true)) {
            $out['State'] = 'expired';
            $out['WaiverId'] = (int) $newestNonPending['waiver_id'];
            $fill($newestNonPending);
        } elseif (!$rows && (int) $m['waivered'] === 1) {
            // A legacy flag with no row yet (recompute would self-heal it): treat as an undated legacy waiver.
            $out['State'] = 'active';
            $out['Source'] = 'legacy';
            $out['ConfirmMethod'] = 'legacy';
        }
        if ($repair && (int) $m['is_legend'] !== 1) {
            if (!$rows && (int) $m['waivered'] === 1) {
                self::recompute($mundaneId);  // write the legacy row
            } else {
                [$flag, $exp] = self::pairFor($mundaneId, $kid, $today);
                $rawExp = $m['waiver_expires'] !== null ? substr((string) $m['waiver_expires'], 0, 10) : null;
                if ($flag !== (int) $m['waivered'] || $exp !== $rawExp) {
                    self::recompute($mundaneId);
                }
            }
            $fresh = self::row('SELECT waivered, waiver_expires FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $mundaneId]);
            $out['Waivered'] = $fresh !== null && self::isActive($fresh['waivered'], $fresh['waiver_expires'], $today) ? 1 : 0;
        }
        return $out;
    }

    /**
     * @return array{State:string,Days:int,Until:string,Level:string,Message:string,ActionLabel:?string,ActionHref:?string,Icon:string,DismissKey:string}|null
     */
    public static function noticeFor(array $status, ?string $today = null): ?array
    {
        $n = WaiverNotice::classify((string) $status['State'], $status['ExpiresOn'] ?? null, (string) $status['Mode'], (int) $status['WarnDays'], $today);
        if ($n === null) {
            return null;
        }
        $label = WaiverNotice::actionLabel($n, (bool) ($status['CanSign'] ?? false));
        return [
            'State' => $n['State'], 'Days' => $n['Days'], 'Until' => $n['Until'], 'Level' => $n['Level'],
            'Message' => WaiverNotice::message($n), 'ActionLabel' => $label,
            'ActionHref' => $label !== null ? self::uiRoute('Waiver/sign') : null,
            'Icon' => WaiverNotice::icon($n), 'DismissKey' => WaiverNotice::dismissKey($n),
        ];
    }

    public static function canVerifyPlayer(int $uid, int $mundaneId): bool
    {
        if ($uid <= 0 || $mundaneId <= 0) {
            return false;
        }
        $m = self::row('SELECT kingdom_id, park_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $mundaneId]);
        if ($m === null) {
            return false;
        }
        $auth = Ork3::$Lib->authorization;
        $pid = (int) $m['park_id'];
        $kid = (int) $m['kingdom_id'];
        return ($pid > 0 && (bool) $auth->HasAuthority($uid, AUTH_PARK, $pid, AUTH_EDIT))
            || ($kid > 0 && (bool) $auth->HasAuthority($uid, AUTH_KINGDOM, $kid, AUTH_EDIT))
            || (bool) $auth->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /** @return array|null statusFor plus officer-only fields; null when !canVerifyPlayer */
    public static function officerView(int $uid, int $mundaneId): ?array
    {
        if (!self::canVerifyPlayer($uid, $mundaneId)) {
            return null;
        }
        $s = self::statusFor($mundaneId);
        $hist = [];
        $cur = [];
        $nz = static fn ($v): ?string => $v !== null && $v !== '' ? (string) $v : null;
        foreach (self::rows(
            'SELECT waiver_id, source, status, confirm_method, signed_at, expires_on, created_at, provider_waiver_id, template_id,'
            . ' template_version, signer_name, ingest_via, provider_status, provider_checked_at, status_reason FROM '
            . DB_PREFIX . 'waiver WHERE mundane_id = :mid ORDER BY waiver_id DESC LIMIT 10',
            ['mid' => $mundaneId]
        ) as $r) {
            if ($cur === [] && (int) $r['waiver_id'] === (int) ($s['WaiverId'] ?? 0)) {
                $cur = $r;
            }
            $hist[] = [
                'WaiverId' => (int) $r['waiver_id'], 'Source' => (string) $r['source'], 'Status' => (string) $r['status'],
                'ConfirmMethod' => (string) $r['confirm_method'], 'SignedAt' => $r['signed_at'] !== null ? (string) $r['signed_at'] : null,
                'ExpiresOn' => $r['expires_on'] !== null ? (string) $r['expires_on'] : null, 'CreatedAt' => (string) $r['created_at'],
                'ProviderWaiverId' => $nz($r['provider_waiver_id']), 'TemplateId' => $nz($r['template_id']),
                'TemplateVersion' => $nz($r['template_version']), 'SignerName' => $nz($r['signer_name']),
                'IngestVia' => $nz($r['ingest_via']), 'ProviderStatus' => $nz($r['provider_status']),
                'StatusReason' => $nz($r['status_reason']),
            ];
        }
        $provWid = $nz($cur['provider_waiver_id'] ?? null);
        $console = null;
        if ($provWid !== null && in_array((string) ($s['Source'] ?? ''), WaiverProviders::PROVIDER_MODES, true)) {
            $p = WaiverProviders::get((string) $s['Source']);
            $console = $p !== null ? $p->consoleUrl($provWid) : null;
        }
        return $s + [
            'ConsoleUrl' => $console, 'ProviderWaiverId' => $provWid, 'CanVerify' => true, 'History' => $hist,
            'SignerName' => $nz($cur['signer_name'] ?? null), 'TemplateId' => $nz($cur['template_id'] ?? null),
            'TemplateVersion' => $nz($cur['template_version'] ?? null), 'IngestVia' => $nz($cur['ingest_via'] ?? null),
            'ProviderStatus' => $nz($cur['provider_status'] ?? null), 'ProviderCheckedAt' => $nz($cur['provider_checked_at'] ?? null),
        ];
    }

    /** expires_on for a waiver signed on $signedDate under the kingdom's config; NULL in mode none or when it never expires. */
    private static function expiryFor(array $cfg, string $signedDate): ?string
    {
        if ($cfg['Mode'] === 'none' || $cfg['ExpireDays'] === null) {
            return null;
        }
        return date('Y-m-d', strtotime('+' . (int) $cfg['ExpireDays'] . ' days', strtotime($signedDate)));
    }

    /** Inside a transaction: turn the player's other active/pending rows for a kingdom into superseded. */
    private static function supersede(int $mundaneId, int $kingdomId, int $exceptId = 0): void
    {
        self::write(
            'UPDATE ' . DB_PREFIX . "waiver SET status = 'superseded', updated_at = :now WHERE mundane_id = :mid AND kingdom_id = :kid"
            . " AND status IN ('active','pending') AND waiver_id <> :ex",
            ['now' => self::now(), 'mid' => $mundaneId, 'kid' => $kingdomId, 'ex' => $exceptId]
        );
    }

    /** Trusted. An officer checkbox or upload; returns the new waiver_id (0 on failure). */
    public static function recordManual(int $byUid, int $mundaneId, string $confirmMethod): int
    {
        $m = self::row('SELECT kingdom_id, park_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $mundaneId]);
        if ($m === null) {
            return 0;
        }
        $confirm = $confirmMethod === 'upload' ? 'upload' : 'officer';
        $kid = (int) $m['kingdom_id'];
        $cfg = self::getConfig($kid);
        $now = self::now();
        try {
            self::begin();
            self::supersede($mundaneId, $kid);
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on,'
                . " created_by, created_at, updated_at) VALUES (:mid, :kid, :pid, 'manual', 'active', :cm, :now, :exp, :by, :now, :now)",
                ['mid' => $mundaneId, 'kid' => $kid, 'pid' => (int) $m['park_id'], 'cm' => $confirm, 'now' => $now,
                    'exp' => self::expiryFor($cfg, substr($now, 0, 10)), 'by' => $byUid]
            );
            $id = self::insertId();
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
            return 0;
        }
        self::recompute($mundaneId);
        return $id;
    }

    /** Trusted. Active and pending rows of the current kingdom become revoked; returns how many. */
    public static function revokeAll(int $byUid, int $mundaneId, string $reason, bool $manualOnly = false): int
    {
        $m = self::row('SELECT kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $mundaneId]);
        if ($m === null) {
            return 0;
        }
        $kid = (int) $m['kingdom_id'];
        // $manualOnly: leave provider-verified (smartwaiver / waiverforever) rows alone.
        $scope = $manualOnly ? " AND source NOT IN ('smartwaiver','waiverforever')" : '';
        $count = self::scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "waiver WHERE mundane_id = :mid AND kingdom_id = :kid AND status IN ('active','pending')" . $scope,
            ['mid' => $mundaneId, 'kid' => $kid]
        );
        if ($count > 0) {
            self::write(
                'UPDATE ' . DB_PREFIX . "waiver SET status = 'revoked', status_reason = :why, updated_at = :now"
                . " WHERE mundane_id = :mid AND kingdom_id = :kid AND status IN ('active','pending')" . $scope,
                ['why' => substr($reason, 0, 40), 'now' => self::now(), 'mid' => $mundaneId, 'kid' => $kid]
            );
        }
        self::recompute($mundaneId);
        return $count;
    }

    /**
     * Trusted. Active rows only become expired (reason $reason); one 'waiver_expired' bell per player
     * only when $notify; the affected players' waivered and waiver_expires are cleared set-based. The caller guarantees each row belongs to the
     * player's current kingdom.
     *
     * @param list<int> $waiverIds
     * @return array{Count:int, WaiverIds:list<int>, MundaneIds:list<int>}
     */
    public static function expireWaivers(array $waiverIds, int $byUid, string $reason, bool $notify = false): array
    {
        $empty = ['Count' => 0, 'WaiverIds' => [], 'MundaneIds' => []];
        $ids = array_values(array_unique(array_filter(array_map('intval', $waiverIds), static fn ($i) => $i > 0)));
        if (!$ids) {
            return $empty;
        }
        $wids = [];
        $mids = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (self::rows(
                'SELECT waiver_id, mundane_id FROM ' . DB_PREFIX . "waiver WHERE status = 'active' AND waiver_id IN (" . self::intList($chunk) . ')'
            ) as $r) {
                $wids[] = (int) $r['waiver_id'];
                $mids[(int) $r['mundane_id']] = true;
            }
        }
        if (!$wids) {
            return $empty;
        }
        $mids = array_keys($mids);
        $now = self::now();
        try {
            self::begin();
            foreach (array_chunk($wids, 500) as $chunk) {
                self::write(
                    'UPDATE ' . DB_PREFIX . "waiver SET status = 'expired', status_reason = :why, updated_at = :now"
                    . " WHERE status = 'active' AND waiver_id IN (" . self::intList($chunk) . ')',
                    ['why' => substr($reason, 0, 40), 'now' => $now]
                );
            }
            foreach (array_chunk($mids, 500) as $chunk) {
                self::write(
                    'UPDATE ' . DB_PREFIX . 'mundane SET waivered = 0, waiver_expires = NULL, modified = :now WHERE mundane_id IN (' . self::intList($chunk) . ')',
                    ['now' => $now]
                );
            }
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
            return $empty;
        }
        foreach ($mids as $mid) {
            self::bust($mid);
            if ($notify) {
                Ork3::$Lib->notification->Add(
                    $mid,
                    'waiver_expired',
                    'Your kingdom has expired your waiver. Sign a new one from your profile.',
                    self::uiRoute('Player/profile/' . $mid)
                );
            }
        }
        return ['Count' => count($wids), 'WaiverIds' => $wids, 'MundaneIds' => $mids];
    }

    /**
     * Trusted. Behind Player::ResetWaivers: expire the active rows of every non-Legend player in a
     * kingdom or park (self-healing legacy flags first).
     *
     * @return array{Count:int, WaiverIds:list<int>, MundaneIds:list<int>}
     */
    public static function expireScope(string $scopeCol, int $scopeId, int $byUid, string $reason): array
    {
        if (!in_array($scopeCol, ['kingdom_id', 'park_id'], true) || $scopeId <= 0) {
            return ['Count' => 0, 'WaiverIds' => [], 'MundaneIds' => []];
        }
        foreach (self::rows(
            'SELECT m.mundane_id FROM ' . DB_PREFIX . 'mundane m WHERE m.' . $scopeCol . ' = :sid AND m.is_legend = 0 AND m.waivered = 1'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'waiver w WHERE w.mundane_id = m.mundane_id)',
            ['sid' => $scopeId]
        ) as $r) {
            self::recompute((int) $r['mundane_id']);
        }
        $ids = [];
        foreach (self::rows(
            'SELECT w.waiver_id FROM ' . DB_PREFIX . 'waiver w JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = w.mundane_id'
            . " AND m.kingdom_id = w.kingdom_id WHERE m.$scopeCol = :sid AND m.is_legend = 0 AND w.status = 'active'",
            ['sid' => $scopeId]
        ) as $r) {
            $ids[] = (int) $r['waiver_id'];
        }
        return self::expireWaivers($ids, $byUid, $reason, false);
    }

    /** Trusted. A player moved: a same-kingdom move clears the waiver only when the kingdom has a config row with policy 'clear' (default keep). Returns the flag. */
    public static function onPlayerMoved(int $mundaneId, int $oldKingdomId, int $oldParkId, int $newKingdomId, int $newParkId, int $byUid): int
    {
        if ($oldKingdomId === $newKingdomId && $oldParkId !== $newParkId) {
            $cfg = self::getConfig($newKingdomId);
            if ($cfg['HasRow'] && $cfg['ParkMovePolicy'] === 'clear') {
                self::revokeAll($byUid, $mundaneId, 'park_move');
            }
        }
        return self::recompute($mundaneId);
    }

    /** Trusted. After a player merge: re-point history, keep one active row per kingdom. Returns the flag of the survivor. */
    public static function onPlayersMerged(int $fromMundaneId, int $toMundaneId): int
    {
        if ($fromMundaneId === $toMundaneId) {
            return self::recompute($toMundaneId);
        }
        try {
            self::begin();
            self::write('UPDATE ' . DB_PREFIX . 'waiver SET mundane_id = :to WHERE mundane_id = :from', ['to' => $toMundaneId, 'from' => $fromMundaneId]);
            self::write('UPDATE ' . DB_PREFIX . 'waiver_intent SET mundane_id = :to WHERE mundane_id = :from', ['to' => $toMundaneId, 'from' => $fromMundaneId]);
            $keep = [];
            foreach (self::rows(
                'SELECT waiver_id, kingdom_id FROM ' . DB_PREFIX . "waiver WHERE mundane_id = :mid AND status = 'active'"
                . ' ORDER BY (expires_on IS NULL) DESC, expires_on DESC, waiver_id DESC',
                ['mid' => $toMundaneId]
            ) as $r) {
                $kid = (int) $r['kingdom_id'];
                if (!isset($keep[$kid])) {
                    $keep[$kid] = (int) $r['waiver_id'];
                } else {
                    self::write(
                        'UPDATE ' . DB_PREFIX . "waiver SET status = 'superseded', updated_at = :now WHERE waiver_id = :id",
                        ['now' => self::now(), 'id' => (int) $r['waiver_id']]
                    );
                }
            }
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
        }
        return self::recompute($toMundaneId);
    }

    // ------------------------------------------------------------------
    // Signing
    // ------------------------------------------------------------------

    /** @return array{MundaneId:int,KingdomId:int,ParkId:int,Persona:string,GivenName:string,Surname:string,Email:string,KingdomName:string,ParkName:string}|null */
    public static function resolveSigner(int $mundaneId): ?array
    {
        $r = self::row(
            'SELECT m.mundane_id, m.kingdom_id, m.park_id, m.persona, m.given_name, m.surname, m.email, m.is_legend, m.suspended,'
            . ' k.name AS kingdom_name, p.name AS park_name FROM ' . DB_PREFIX . 'mundane m'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id WHERE m.mundane_id = :mid',
            ['mid' => $mundaneId]
        );
        if ($r === null || (int) $r['is_legend'] === 1 || (int) $r['suspended'] === 1) {
            return null;
        }
        return [
            'MundaneId' => (int) $r['mundane_id'], 'KingdomId' => (int) $r['kingdom_id'], 'ParkId' => (int) $r['park_id'],
            'Persona' => (string) $r['persona'], 'GivenName' => (string) $r['given_name'], 'Surname' => (string) $r['surname'],
            'Email' => (string) $r['email'], 'KingdomName' => (string) ($r['kingdom_name'] ?? ''), 'ParkName' => (string) ($r['park_name'] ?? ''),
        ];
    }

    /** Provider settings and decrypted secrets for the owner kingdom of a resolved config. */
    private static function providerContext(array $cfg): array
    {
        $owner = $cfg['OwnerKingdomId'];
        $row = self::cfgRow($owner);
        return [self::loadSettings($row), self::loadSecrets($row, $owner), $row];
    }

    /**
     * @return array<string,mixed>
     */
    public static function beginSigning(int $mundaneId, string $via): array
    {
        if (!in_array($via, self::VIAS, true)) {
            $via = 'profile';
        }
        $signer = self::resolveSigner($mundaneId);
        if ($signer === null) {
            return ['Status' => 1, 'Error' => 'That player cannot sign a waiver.'];
        }
        $cfg = self::getConfig($signer['KingdomId']);
        $status = self::statusFor($mundaneId);
        $base = [
            'Status' => 0, 'Mode' => $cfg['Mode'], 'Url' => null, 'ConfirmKind' => null, 'Persona' => $signer['Persona'],
            'KingdomName' => $signer['KingdomName'], 'Instructions' => $cfg['Instructions'], 'ProviderLabel' => $cfg['ProviderLabel'],
            'SendsName' => false, 'SendsEmail' => false, 'State' => $status['State'],
        ];
        $provider = in_array($cfg['Mode'], WaiverProviders::PROVIDER_MODES, true) ? WaiverProviders::get($cfg['Mode']) : null;
        if (!$cfg['Ready'] || $provider === null) {
            return ['Kind' => 'info'] + $base;
        }
        [$settings, $secrets] = self::providerContext($cfg);
        $kid = $signer['KingdomId'];
        $now = time();

        $disc = $provider->disclosure($settings, $signer);
        $base['SendsName'] = !empty($disc['SendsName']);
        $base['SendsEmail'] = !empty($disc['SendsEmail']);

        // Reuse the newest open intent whose redirect still has time left.
        $open = self::rows(
            'SELECT intent_id, redirect_url, redirect_expires_at, created_at FROM ' . DB_PREFIX . 'waiver_intent'
            . ' WHERE mundane_id = :mid AND kingdom_id = :kid AND provider = :prov AND completed_waiver_id IS NULL'
            . ' ORDER BY intent_id DESC LIMIT 5',
            ['mid' => $mundaneId, 'kid' => $kid, 'prov' => $cfg['Mode']]
        );
        foreach ($open as $i) {
            if ((string) $i['redirect_url'] === '') {
                continue;
            }
            $exp = $i['redirect_expires_at'] === null ? null : strtotime((string) $i['redirect_expires_at']);
            if ($exp === null || $exp - $now > self::INTENT_REUSE_MIN_SECONDS) {
                return ['Kind' => 'redirect', 'Url' => (string) $i['redirect_url'], 'ConfirmKind' => $provider->supportsPull() ? 'provider' : 'link'] + $base;
            }
            break;  // only the newest is considered
        }
        $recent = self::scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'waiver_intent WHERE mundane_id = :mid AND created_at > :since',
            ['mid' => $mundaneId, 'since' => date('Y-m-d H:i:s', $now - self::INTENT_COOLDOWN_SECONDS)]
        );
        if ($recent > 0) {
            return ['Status' => 1, 'Error' => self::MSG_COOLDOWN];
        }

        $nonce = bin2hex(random_bytes(8));
        try {
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver_intent (nonce, mundane_id, kingdom_id, park_id, provider, template_id, via, created_at)'
                . ' VALUES (:nonce, :mid, :kid, :pid, :prov, :tpl, :via, :now)',
                ['nonce' => $nonce, 'mid' => $mundaneId, 'kid' => $kid, 'pid' => $signer['ParkId'], 'prov' => $cfg['Mode'],
                    'tpl' => substr((string) ($settings['template_id'] ?? ''), 0, 64), 'via' => $via, 'now' => date('Y-m-d H:i:s', $now)]
            );
        } catch (Throwable $e) {
            return ['Status' => 1, 'Error' => self::MSG_PROVIDER_DOWN];
        }
        $intentId = self::insertId();
        try {
            $r = $provider->beginSigning($settings, $secrets, $signer, [
                'IntentId' => $intentId, 'Nonce' => $nonce, 'Reference' => 'ork_' . $mundaneId . '_' . $nonce,
                'ReturnUrl' => self::uiRoute('Waiver/done'),
            ]);
            $url = (string) ($r['Url'] ?? '');
            if ($url === '') {
                throw new RuntimeException('The provider returned no signing link.');
            }
        } catch (Throwable $e) {
            self::recordError($cfg['OwnerKingdomId'], self::safeError($e, $secrets));
            return ['Status' => 1, 'Error' => self::MSG_PROVIDER_DOWN];
        }
        $expAt = !empty($r['ExpiresAt']) ? date('Y-m-d H:i:s', strtotime((string) $r['ExpiresAt'])) : null;
        $ref = $r['ProviderReference'] ?? null;
        $ref = ($ref === null || $ref === '') ? null : (string) $ref;
        if ($ref !== null && !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $ref)) {
            self::recordError($cfg['OwnerKingdomId'], 'The waiver provider returned an unusable signing reference.');
            return ['Status' => 1, 'Error' => self::MSG_PROVIDER_DOWN];
        }
        try {
            self::write(
                'UPDATE ' . DB_PREFIX . 'waiver_intent SET redirect_url = :url, redirect_expires_at = :exp, provider_ref = :pref WHERE intent_id = :id',
                ['url' => strlen($url) <= 512 ? $url : null, 'exp' => $expAt, 'pref' => $ref, 'id' => $intentId]
            );
        } catch (Throwable $e) {
            if ($ref !== null) {
                // An unmatched link must not be handed out: the signed waiver could never be tied to this player.
                return ['Status' => 1, 'Error' => self::MSG_PROVIDER_DOWN];
            }
            // The link still works for this request; it just will not be reused.
        }
        $kind = in_array($r['ConfirmKind'] ?? '', ['provider', 'link'], true) ? $r['ConfirmKind'] : ($provider->supportsPull() ? 'provider' : 'link');
        return ['Kind' => 'redirect', 'Url' => $url, 'ConfirmKind' => $kind] + $base;
    }

    private static function recordError(int $ownerKid, string $msg): void
    {
        try {
            self::write(
                'UPDATE ' . DB_PREFIX . 'waiver_config SET last_error = :e, last_error_at = :now WHERE kingdom_id = :kid',
                ['e' => substr($msg, 0, 255), 'now' => self::now(), 'kid' => $ownerKid]
            );
        } catch (Throwable $e) {
            // best effort
        }
    }

    /** @return array{Status:int, State:string, ExpiresOn:?string, Ingested:int} */
    public static function checkPending(int $mundaneId, bool $manual = false): array
    {
        $ingested = 0;
        $signer = self::resolveSigner($mundaneId);
        // Every open sign page polls this; ask the provider at most once per player per window
        // (a person pressing "check now" or returning from the provider gets a short 5s window).
        $win = $manual ? min(5, self::$pollThrottleSeconds) : self::$pollThrottleSeconds;
        if ($signer !== null && !self::rateAllow('p:' . $mundaneId, max(1, $win), 1, $win > 0)) {
            $signer = null;
        }
        if ($signer !== null) {
            $cfg = self::getConfig($signer['KingdomId']);
            $provider = in_array($cfg['Mode'], WaiverProviders::PROVIDER_MODES, true) ? WaiverProviders::get($cfg['Mode']) : null;
            if ($cfg['Ready'] && $provider !== null && $provider->supportsPull()) {
                [$settings, $secrets] = self::providerContext($cfg);
                $intents = self::rows(
                    'SELECT nonce, via, provider_ref FROM ' . DB_PREFIX . 'waiver_intent WHERE mundane_id = :mid AND kingdom_id = :kid AND provider = :prov'
                    . ' AND completed_waiver_id IS NULL AND created_at > :since ORDER BY intent_id DESC LIMIT 5',
                    ['mid' => $mundaneId, 'kid' => $signer['KingdomId'], 'prov' => $cfg['Mode'], 'since' => date('Y-m-d H:i:s', time() - 7 * 86400)]
                );
                // Shared per-kingdom-key budget so many players polling at once cannot exhaust the
                // provider's account-wide limit (SmartWaiver 100/min, WaiverForever 300/min).
                $budget = self::POLL_BUDGET_PER_MINUTE[$cfg['Mode']] ?? 20;
                foreach ($intents as $i) {
                    if (!self::rateAllow('k:' . $cfg['OwnerKingdomId'] . ':' . $cfg['Mode'], 60, $budget, true)) {
                        break;  // out of budget this minute: the next poll (or the webhook) picks it up
                    }
                    try {
                        $w = $provider->findByReference($settings, $secrets, self::intentReference($i, $mundaneId));
                        if ($w !== null) {
                            $res = self::ingest($cfg['OwnerKingdomId'], $w, 'poll');
                            if ($res['Result'] === 'created') {
                                $ingested++;
                            }
                        }
                    } catch (Throwable $e) {
                        // Provider trouble must never break the player's page.
                    }
                }
            }
        }
        $s = self::statusFor($mundaneId);
        return ['Status' => 0, 'State' => $s['State'], 'ExpiresOn' => $s['ExpiresOn'], 'WaiverId' => $s['WaiverId'], 'Ingested' => $ingested];
    }

    /**
     * Provider polls per minute per kingdom key. One poll attempt costs up to 2 provider requests
     * (SmartWaiver: list by externalId + fetch), and a fixed window can be hit twice around its
     * edge, so 20 x 2 x 2 = 80 = 80% of SmartWaiver's 100/min; WaiverForever 60 x 2 x 2 = 240 = 80% of 300/min.
     */
    private const POLL_BUDGET_PER_MINUTE = ['smartwaiver' => 20, 'waiverforever' => 60];

    /** Seconds between provider checks for one player (0 disables; tests only). */
    public static int $pollThrottleSeconds = 25;

    /**
     * DB-backed fixed-window counter shared by every request (ork_waiver_rate). True when this
     * attempt is within $max for the current $window-second window. Race-tolerant: an atomic
     * upsert, then a read of the count; concurrent attempts may over-count (never under-count).
     * Fails open if the table is unavailable (the per-process client limiter still applies).
     */
    private static function rateAllow(string $key, int $window, int $max, bool $enabled = true): bool
    {
        if (!$enabled) {
            return true;
        }
        try {
            $ws = intdiv(time(), $window) * $window;
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver_rate (scope_key, window_start, hits) VALUES (:k, :ws, 1)'
                . ' ON DUPLICATE KEY UPDATE hits = IF(window_start = :ws2, hits + 1, 1), window_start = :ws3',
                ['k' => substr($key, 0, 64), 'ws' => $ws, 'ws2' => $ws, 'ws3' => $ws]
            );
            $hits = self::scalar('SELECT hits FROM ' . DB_PREFIX . 'waiver_rate WHERE scope_key = :k', ['k' => substr($key, 0, 64)]);
            return $hits <= $max;
        } catch (Throwable $e) {
            return true;
        }
    }

    /** The reference the provider knows an intent by: its own key when it minted one, else ORK's. */
    private static function intentReference(array $intent, int $mundaneId): string
    {
        $ref = (string) ($intent['provider_ref'] ?? '');
        return $ref !== '' ? $ref : 'ork_' . $mundaneId . '_' . $intent['nonce'];
    }

    /**
     * Find the intent a provider reference belongs to: an `ork_<mid>_<nonce>` reference by nonce, any other
     * by (provider, provider_ref). Null when no intent knows it.
     *
     * @return array<string,mixed>|null
     */
    private static function resolveIntent(string $mode, string $reference): ?array
    {
        if (preg_match('/^ork_(\d+)_([0-9a-f]{16})$/', $reference, $mm)) {
            $row = self::row('SELECT * FROM ' . DB_PREFIX . 'waiver_intent WHERE nonce = :n', ['n' => $mm[2]]);
        } else {
            if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/', $reference)) {
                return null;
            }
            $row = self::row(
                'SELECT * FROM ' . DB_PREFIX . 'waiver_intent WHERE provider = :p AND provider_ref = :r ORDER BY intent_id DESC LIMIT 1',
                ['p' => $mode, 'r' => $reference]
            );
        }
        return $row;
    }

    /** Mark the player's newest open intent completed by a waiver. */
    private static function completeIntent(int $mundaneId, int $kingdomId, int $waiverId, ?int $intentId = null): void
    {
        if ($intentId !== null) {
            self::write('UPDATE ' . DB_PREFIX . 'waiver_intent SET completed_waiver_id = :w WHERE intent_id = :i', ['w' => $waiverId, 'i' => $intentId]);
            return;
        }
        self::write(
            'UPDATE ' . DB_PREFIX . 'waiver_intent SET completed_waiver_id = :w WHERE mundane_id = :mid AND kingdom_id = :kid'
            . ' AND completed_waiver_id IS NULL ORDER BY intent_id DESC LIMIT 1',
            ['w' => $waiverId, 'mid' => $mundaneId, 'kid' => $kingdomId]
        );
    }

    /**
     * Trusted. A provider's signed waiver arrives (webhook, poll, sweep or sync). Idempotent: a waiver ORK
     * already stores is re-applied through applyProviderState (revocation, provider expiry).
     *
     * @return array{Result:string, WaiverId:?int, Reason:?string}
     *   Result: created | duplicate | revoked | expired | pending | unmatched | rejected
     */
    public static function ingest(int $ownerKingdomId, SignedWaiver $w, string $via): array
    {
        $res = static fn (string $r, ?int $id = null, ?string $why = null): array => ['Result' => $r, 'WaiverId' => $id, 'Reason' => $why];
        $cfg = self::getConfig($ownerKingdomId);
        $mode = $cfg['Mode'];
        if (!in_array($mode, WaiverProviders::PULL_MODES, true)) {
            return $res('rejected', null, 'mode');
        }
        $dup = self::findProviderWaiver($mode, $ownerKingdomId, $w->providerWaiverId);
        if ($dup !== null) {
            return $res(self::applyProviderState($dup, $w, $via), (int) $dup['waiver_id']);
        }
        if ($w->state === SignedWaiver::PENDING) {
            return $res('pending');
        }
        if ($w->state === SignedWaiver::REVOKED) {
            return $res('rejected', null, 'revoked');
        }
        if ((string) ($cfg['Settings']['template_id'] ?? '') === '' || $w->templateId !== (string) $cfg['Settings']['template_id']) {
            return $res('rejected', null, 'template');
        }
        if ($w->reference === null || $w->reference === '') {
            return $res('unmatched', null, 'reference');
        }
        $intent = self::resolveIntent($mode, $w->reference);
        if ($intent === null) {
            return $res('unmatched', null, 'intent');
        }
        $mid = (int) $intent['mundane_id'];
        if (preg_match('/^ork_(\d+)_[0-9a-f]{16}$/', $w->reference, $mm) && (int) $mm[1] !== $mid) {
            return $res('rejected', null, 'reference');
        }
        if ((string) $intent['provider'] !== $mode) {
            return $res('rejected', null, 'reference');
        }
        if (self::ownerKingdomId((int) $intent['kingdom_id']) !== $ownerKingdomId) {
            return $res('rejected', null, 'kingdom');
        }
        $unverifiedOk = !array_key_exists('accept_unverified_email', $cfg['Settings']) || !empty($cfg['Settings']['accept_unverified_email']);
        if (!$w->verified && !$unverifiedOk) {
            return $res('rejected', null, 'unverified');
        }
        $m = self::row('SELECT kingdom_id, park_id, is_legend FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $mid]);
        if ($m === null || (int) $m['is_legend'] === 1) {
            return $res('rejected', null, 'player');
        }
        $kid = (int) $m['kingdom_id'];
        if ((int) $intent['kingdom_id'] !== $kid) {
            return $res('rejected', null, 'kingdom_changed');
        }

        $signedAt = ($w->signedAt !== '' && strtotime($w->signedAt) !== false) ? date('Y-m-d H:i:s', strtotime($w->signedAt)) : self::now();
        $expires = self::expiryFor(['Mode' => $mode, 'ExpireDays' => $cfg['ExpireDays']], substr($signedAt, 0, 10));
        if ($w->providerExpiresOn !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $w->providerExpiresOn)
            && ($expires === null || $w->providerExpiresOn < $expires)) {
            $expires = $w->providerExpiresOn;
        }
        $expiredNow = $w->providerExpired;  // one waiver per player: minor flags never expire it
        $status = $expiredNow ? 'expired' : 'active';
        $reason = $w->providerExpired ? 'provider_expired' : null;
        $now = self::now();
        $signer = trim($w->signerName);
        $signer = $signer === '' ? null : (function_exists('mb_substr') ? mb_substr($signer, 0, 100) : substr($signer, 0, 100));
        $tplVer = $w->templateVersion !== null && $w->templateVersion !== '' ? substr($w->templateVersion, 0, 64) : null;
        $viaStored = in_array($via, self::INGEST_VIAS, true) ? $via : 'poll';
        try {
            self::begin();
            if (!$expiredNow) {
                self::supersede($mid, $kid);
            }
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, provider_waiver_id,'
                . ' reference, intent_id, signed_at, expires_on, is_minor, guardian_name, status_reason, notified_stage, created_by,'
                . ' created_at, updated_at, template_id, template_version, signer_name, ingest_via, provider_status, provider_checked_at)'
                . " VALUES (:mid, :kid, :pid, :src, :st, 'provider', :pw, :ref, :iid, :sat, :exp, :minor, :guard, :why, :stage, 0,"
                . ' :now, :now, :tpl, :tver, :sname, :via, :pstat, :now)',
                ['mid' => $mid, 'kid' => $kid, 'pid' => (int) $m['park_id'], 'src' => $mode, 'st' => $status, 'pw' => $w->providerWaiverId,
                    'ref' => substr($w->reference, 0, 128), 'iid' => (int) $intent['intent_id'], 'sat' => $signedAt, 'exp' => $expires,
                    'minor' => 0, 'guard' => null, 'why' => $reason, 'stage' => $expiredNow ? 3 : 0, 'now' => $now,
                    'tpl' => substr($w->templateId, 0, 64), 'tver' => $tplVer, 'sname' => $signer, 'via' => $viaStored,
                    'pstat' => SignedWaiver::ACCEPTED]
            );
            $id = self::insertId();
            self::completeIntent($mid, $kid, $id, (int) $intent['intent_id']);
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
            $again = self::findProviderWaiver($mode, $ownerKingdomId, $w->providerWaiverId);
            return $again !== null ? $res('duplicate', (int) $again['waiver_id']) : $res('rejected', null, 'storage');
        }
        self::recompute($mid);
        if (!$expiredNow) {
            $when = $expires !== null ? 'It is valid until ' . date('M j, Y', strtotime($expires)) . '.' : 'It does not expire.';
            Ork3::$Lib->notification->Add($mid, 'waiver_received', 'Your waiver was received. ' . $when, self::uiRoute('Player/profile/' . $mid));
        }
        return $res('created', $id);
    }

    /**
     * Apply what the provider says now ($w, or null when it no longer has the waiver) to a stored row
     * (spec §16.5). Always stamps provider_status / provider_checked_at; recomputes when status or date moved.
     *
     * @param array<string,mixed> $row a full ork_waiver row
     * @return string revoked | expired | duplicate
     */
    private static function applyProviderState(array $row, ?SignedWaiver $w, string $via): string
    {
        $id = (int) $row['waiver_id'];
        $mid = (int) $row['mundane_id'];
        $now = self::now();
        $isActive = (string) $row['status'] === 'active';
        $sets = ['provider_checked_at = :chk', 'updated_at = :chk'];
        $binds = ['chk' => $now, 'id' => $id];
        $result = 'duplicate';
        $changed = false;

        if ($w === null) {
            $sets[] = "provider_status = 'missing'";
        } else {
            $sets[] = 'provider_status = :pst';
            $binds['pst'] = in_array($w->state, [SignedWaiver::ACCEPTED, SignedWaiver::PENDING, SignedWaiver::REVOKED], true) ? $w->state : SignedWaiver::ACCEPTED;
            if ($isActive && $w->state === SignedWaiver::REVOKED) {
                $sets[] = "status = 'revoked'";
                $sets[] = "status_reason = 'provider_revoked'";
                $result = 'revoked';
                $changed = true;
            } elseif ($isActive && $w->providerExpired) {
                $sets[] = "status = 'expired'";
                $sets[] = "status_reason = 'provider_expired'";
                $result = 'expired';
                $changed = true;
            } elseif ($isActive && $w->providerExpiresOn !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $w->providerExpiresOn)
                && ($row['expires_on'] === null || $w->providerExpiresOn < substr((string) $row['expires_on'], 0, 10))) {
                $sets[] = 'expires_on = :pexp';
                $binds['pexp'] = $w->providerExpiresOn;
                $changed = true;
            }
            if ($row['signer_name'] === null && trim($w->signerName) !== '') {
                $sets[] = 'signer_name = :sname';
                $binds['sname'] = function_exists('mb_substr') ? mb_substr(trim($w->signerName), 0, 100) : substr(trim($w->signerName), 0, 100);
            }
            if ($row['template_version'] === null && $w->templateVersion !== null && $w->templateVersion !== '') {
                $sets[] = 'template_version = :tver';
                $binds['tver'] = substr($w->templateVersion, 0, 64);
            }
        }
        self::write('UPDATE ' . DB_PREFIX . 'waiver SET ' . implode(', ', $sets) . ' WHERE waiver_id = :id', $binds);
        if ($changed) {
            self::recompute($mid);
        }
        return $result;
    }

    /**
     * @param array<string,string> $headers request headers, names lowercased
     * @return array{Result:string}  ignored | duplicate | error | an ingest Result
     */
    public static function handleWebhook(string $mode, int $kingdomId, string $token, string $rawBody, array $post, array $headers = []): array
    {
        $ignored = ['Result' => 'ignored'];
        if (!SecretBox::isConfigured() || $kingdomId <= 0 || !in_array($mode, WaiverProviders::PULL_MODES, true)) {
            return $ignored;
        }
        $row = self::cfgRow($kingdomId);
        if ($row === null || $row['mode'] !== $mode) {
            return $ignored;
        }
        $expected = self::webhookToken($mode, $kingdomId, (int) $row['webhook_nonce']);
        if ($token === '' || !hash_equals($expected, $token)) {
            return $ignored;
        }
        $provider = WaiverProviders::get($mode);
        if ($provider === null) {
            return $ignored;
        }
        $settings = self::loadSettings($row);
        $secrets = self::loadSecrets($row, $kingdomId);
        $hook = $provider->parseWebhook($rawBody, $post, array_change_key_case($headers, CASE_LOWER), $secrets);
        if ($hook === null || (string) ($hook['Id'] ?? '') === '') {
            return $ignored;
        }
        $verified = $hook['Verified'] ?? null;
        self::updateWebhookMeta($kingdomId, [
            'last_at' => self::now(),
            'last_signature' => $verified === true ? 'verified' : ($verified === false ? 'failed' : 'unchecked'),
        ]);
        if ($verified === false) {
            self::recordError($kingdomId, 'A webhook call was ignored because its signature did not match.');
            return $ignored;
        }
        $id = (string) $hook['Id'];
        if (self::findProviderWaiver($mode, $kingdomId, $id) !== null) {
            return ['Result' => 'duplicate'];
        }
        try {
            // The body is only a hint: what is ingested is what the kingdom's own key fetches.
            $w = $provider->fetchWaiver($settings, $secrets, $id);
        } catch (Throwable $e) {
            if ($verified === true && ($hook['Waiver'] ?? null) instanceof SignedWaiver) {
                return ['Result' => self::ingest($kingdomId, $hook['Waiver'], 'webhook')['Result']];
            }
            self::recordError($kingdomId, self::safeError($e, $secrets));
            return ['Result' => 'error'];
        }
        if ($w === null) {
            return $ignored;
        }
        return ['Result' => self::ingest($kingdomId, $w, 'webhook')['Result']];
    }

    // ------------------------------------------------------------------
    // Tokens (per-player QR links)
    // ------------------------------------------------------------------

    public static function signToken(int $mundaneId, int $kingdomId, int $expiresAt, string $key): string
    {
        return "$mundaneId.$kingdomId.$expiresAt." . substr(hash_hmac('sha256', "waiver-sign:$mundaneId:$kingdomId:$expiresAt", $key), 0, 32);
    }

    /** @return array{MundaneId:int,KingdomId:int,ExpiresAt:int}|null */
    public static function parseSignToken(string $token, string $key, int $now): ?array
    {
        if (!preg_match('/^(\d+)\.(\d+)\.(\d+)\.([0-9a-f]{32})$/', $token, $m)) {
            return null;
        }
        $expected = substr(hash_hmac('sha256', "waiver-sign:{$m[1]}:{$m[2]}:{$m[3]}", $key), 0, 32);
        if (!hash_equals($expected, $m[4]) || (int) $m[3] <= $now) {
            return null;
        }
        return ['MundaneId' => (int) $m[1], 'KingdomId' => (int) $m[2], 'ExpiresAt' => (int) $m[3]];
    }

    public static function cleanToken(string $raw): string
    {
        return substr(preg_replace('/[^0-9a-f.]/', '', strtolower($raw)), 0, 80);
    }

    /** @return array{Status:int, Token?:string, Url?:string, ExpiresAt?:string, Error?:string} */
    public static function issueSignToken(int $uid, int $mundaneId): array
    {
        if ($uid <= 0 || $mundaneId <= 0) {
            return ['Status' => 3, 'Error' => 'You are not allowed to create a waiver code for this player.'];
        }
        if ($uid === $mundaneId) {
            $ttl = self::TOKEN_TTL_SELF;
        } elseif (self::canVerifyPlayer($uid, $mundaneId)) {
            $ttl = self::TOKEN_TTL_OFFICER;
        } else {
            return ['Status' => 3, 'Error' => 'You are not allowed to create a waiver code for this player.'];
        }
        if (!SecretBox::isConfigured()) {
            return ['Status' => 1, 'Error' => self::MSG_NO_SECRET_KEY];
        }
        $signer = self::resolveSigner($mundaneId);
        if ($signer === null || !self::signingAvailable($signer['KingdomId'])) {
            return ['Status' => 1, 'Error' => 'Digital waiver signing is not set up for this player\'s kingdom.'];
        }
        $exp = time() + $ttl;
        $token = self::signToken($mundaneId, $signer['KingdomId'], $exp, SecretBox::deriveKey('ork-waiver-sign-token'));
        return ['Status' => 0, 'Token' => $token, 'Url' => self::uiRoute('Waiver/t/' . $token), 'ExpiresAt' => date('Y-m-d H:i:s', $exp)];
    }

    /** @return array{MundaneId:int,KingdomId:int,ExpiresAt:int}|null */
    public static function verifySignToken(string $token): ?array
    {
        if (!SecretBox::isConfigured()) {
            return null;
        }
        $t = self::parseSignToken(self::cleanToken($token), SecretBox::deriveKey('ork-waiver-sign-token'), time());
        if ($t === null) {
            return null;
        }
        $signer = self::resolveSigner($t['MundaneId']);
        return ($signer !== null && $signer['KingdomId'] === $t['KingdomId']) ? $t : null;
    }

    // ------------------------------------------------------------------
    // Reconcile, Sync now and webhook install
    // ------------------------------------------------------------------

    /**
     * A stored provider waiver by (source, provider_waiver_id), scoped to the kingdoms one config row governs, so
     * another kingdom's account that happens to reuse an id never matches (spec: unique per owning kingdom).
     *
     * @return array<string,mixed>|null a full ork_waiver row
     */
    private static function findProviderWaiver(string $mode, int $ownerKid, string $providerWaiverId): ?array
    {
        return self::row(
            'SELECT * FROM ' . DB_PREFIX . 'waiver WHERE source = :src AND provider_waiver_id = :pw AND kingdom_id IN ('
            . self::intList(self::governedKingdomIds($ownerKid)) . ') ORDER BY waiver_id ASC LIMIT 1',
            ['src' => $mode, 'pw' => $providerWaiverId]
        );
    }

    /** The kingdoms whose waivers a config row governs: itself plus principalities without their own row. @return list<int> */
    private static function governedKingdomIds(int $ownerKid): array
    {
        $ids = [$ownerKid];
        foreach (self::rows(
            'SELECT k.kingdom_id FROM ' . DB_PREFIX . 'kingdom k WHERE k.parent_kingdom_id = :kid AND k.kingdom_id <> :kid2'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'waiver_config c WHERE c.kingdom_id = k.kingdom_id)',
            ['kid' => $ownerKid, 'kid2' => $ownerKid]
        ) as $r) {
            $ids[] = (int) $r['kingdom_id'];
        }
        return $ids;
    }

    /**
     * Pull recent provider waivers for one config row, then re-check up to 25 stored active rows.
     * Null when the row is not a usable pull-mode config (skipped silently).
     *
     * @return array{KingdomId:int, Mode:string, Fetched:int, Created:int, Unmatched:int, Rechecked:int, Revoked:int, Expired:int, Errors:int, Error:?string}|null
     */
    private static function reconcileKingdom(array $row, int $now, string $via = 'sweep'): ?array
    {
        $kid = (int) $row['kingdom_id'];
        $mode = (string) $row['mode'];
        if (!in_array($mode, WaiverProviders::PULL_MODES, true)) {
            return null;
        }
        $provider = WaiverProviders::get($mode);
        $secrets = self::loadSecrets($row, $kid);
        $settings = self::loadSettings($row);
        if ($provider === null || !$provider->supportsPull() || !self::isReady($provider, $settings, $secrets)) {
            return null;
        }
        $report = ['KingdomId' => $kid, 'Mode' => $mode, 'Fetched' => 0, 'Created' => 0, 'Unmatched' => 0,
            'Rechecked' => 0, 'Revoked' => 0, 'Expired' => 0, 'Errors' => 0, 'Error' => null];
        $cap = intdiv($now, 3600) * 3600 - 3600;
        $last = $row['last_sync_at'] !== null ? strtotime((string) $row['last_sync_at']) - 86400 : 0;
        $from = min(max($last, $now - 30 * 86400), $cap);
        $fromIso = date('c', $from);
        $slept = false;
        try {
            for ($page = 0; $page < 10; $page++) {
                try {
                    $list = $provider->listSince($settings, $secrets, $fromIso, $page);
                } catch (Throwable $e) {
                    if (!$slept && (int) (property_exists($e, 'httpStatus') ? $e->httpStatus : 0) === 429) {
                        $slept = true;
                        sleep(min(60, max(1, (int) (property_exists($e, 'retryAfter') ? $e->retryAfter : 1))));
                        $list = $provider->listSince($settings, $secrets, $fromIso, $page);
                    } else {
                        throw $e;
                    }
                }
                foreach ($list['Waivers'] as $item) {
                    $report['Fetched']++;
                    if ($item->reference === null || $item->reference === '') {
                        continue;
                    }
                    if (self::findProviderWaiver($mode, $kid, $item->providerWaiverId) !== null) {
                        continue;  // re-checked below
                    }
                    if (self::resolveIntent($mode, $item->reference) === null) {
                        if (preg_match('/^ork_\d+_[0-9a-f]{16}$/', $item->reference)) {
                            $report['Unmatched']++;
                        }
                        continue;  // a walk-in waiver: no fetch
                    }
                    $full = $provider->fetchWaiver($settings, $secrets, $item->providerWaiverId) ?? $item;
                    $r = self::ingest($kid, $full, $via)['Result'];
                    if ($r === 'created') {
                        $report['Created']++;
                    } elseif ($r === 'unmatched') {
                        $report['Unmatched']++;
                    }
                }
                if (empty($list['More'])) {
                    break;
                }
            }
            $kids = self::governedKingdomIds($kid);
            $stored = self::rows(
                'SELECT * FROM ' . DB_PREFIX . "waiver WHERE source = :src AND status = 'active' AND provider_waiver_id IS NOT NULL"
                . ' AND kingdom_id IN (' . self::intList($kids) . ')'
                . ' ORDER BY (provider_checked_at IS NULL) DESC, provider_checked_at ASC, waiver_id ASC LIMIT 25',
                ['src' => $mode]
            );
            foreach ($stored as $sr) {
                $report['Rechecked']++;
                try {
                    $w = $provider->fetchWaiver($settings, $secrets, (string) $sr['provider_waiver_id']);
                } catch (Throwable $e) {
                    // One bad row (a 5xx, a timeout, a malformed body) must not abort the run or pin
                    // itself at the head of the queue: stamp it checked so the oldest-first ordering
                    // moves on, and carry on with the rest.
                    $report['Errors']++;
                    self::write(
                        'UPDATE ' . DB_PREFIX . "waiver SET provider_status = 'error', provider_checked_at = :chk WHERE waiver_id = :id",
                        ['chk' => self::now(), 'id' => (int) $sr['waiver_id']]
                    );
                    continue;
                }
                $r = self::applyProviderState($sr, $w, $via);
                if ($r === 'revoked') {
                    $report['Revoked']++;
                } elseif ($r === 'expired') {
                    $report['Expired']++;
                }
            }
            self::write(
                'UPDATE ' . DB_PREFIX . 'waiver_config SET last_sync_at = :now, last_error = NULL, last_error_at = NULL WHERE kingdom_id = :kid',
                ['now' => date('Y-m-d H:i:s', $now), 'kid' => $kid]
            );
        } catch (Throwable $e) {
            $report['Error'] = self::safeError($e, $secrets);
            self::recordError($kid, $report['Error']);
        }
        return $report;
    }

    /**
     * Optional provider reconcile (bin/waiver-sweep.php): missed webhooks and provider revocations.
     * Nothing depends on it.
     *
     * @return list<array{KingdomId:int, Mode:string, Fetched:int, Created:int, Unmatched:int, Rechecked:int, Revoked:int, Expired:int, Errors:int, Error:?string}>
     */
    public static function reconcileAll(int $now): array
    {
        $out = [];
        if (!SecretBox::isConfigured()) {
            return $out;
        }
        $modes = "'" . implode("','", WaiverProviders::PULL_MODES) . "'";
        foreach (self::rows('SELECT * FROM ' . DB_PREFIX . 'waiver_config WHERE mode IN (' . $modes . ')') as $row) {
            $report = self::reconcileKingdom($row, $now, 'sweep');
            if ($report !== null) {
                $out[] = $report;
            }
        }
        return $out;
    }

    /** @return array{Status:int, Report?:array, Error?:string} */
    public static function syncKingdom(int $uid, int $kingdomId): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to change this kingdom\'s waiver settings.'];
        }
        $cfg = self::getConfig($kingdomId);
        if (!$cfg['Ready'] || !in_array($cfg['Mode'], WaiverProviders::PULL_MODES, true)) {
            return ['Status' => 1, 'Error' => self::MSG_NOT_PULL];
        }
        $row = self::cfgRow($cfg['OwnerKingdomId']);
        if ($row === null) {
            return ['Status' => 1, 'Error' => self::MSG_NOT_PULL];
        }
        if ($row['last_sync_at'] !== null && time() - strtotime((string) $row['last_sync_at']) < self::SYNC_KINGDOM_COOLDOWN) {
            return ['Status' => 1, 'Error' => self::MSG_SYNC_COOLDOWN];
        }
        $report = self::reconcileKingdom($row, time(), 'sync');
        if ($report === null) {
            return ['Status' => 1, 'Error' => self::MSG_NOT_PULL];
        }
        return ['Status' => 0, 'Report' => $report];
    }

    /** @return array{Status:int, State?:string, ExpiresOn?:?string, Ingested?:int, Rechecked?:int, Changes?:list<string>, Error?:string} */
    public static function syncPlayer(int $uid, int $mundaneId): array
    {
        if (!self::canVerifyPlayer($uid, $mundaneId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to check this player\'s waiver.'];
        }
        $signer = self::resolveSigner($mundaneId);
        if ($signer === null) {
            return ['Status' => 1, 'Error' => 'That player cannot sign a waiver.'];
        }
        $cfg = self::getConfig($signer['KingdomId']);
        $provider = in_array($cfg['Mode'], WaiverProviders::PULL_MODES, true) ? WaiverProviders::get($cfg['Mode']) : null;
        if (!$cfg['Ready'] || $provider === null || !$provider->supportsPull()) {
            return ['Status' => 1, 'Error' => self::MSG_NOT_PULL];
        }
        [$settings, $secrets] = self::providerContext($cfg);
        $ingested = 0;
        $rechecked = 0;
        $changes = [];
        $failed = false;
        $intents = self::rows(
            'SELECT nonce, via, provider_ref FROM ' . DB_PREFIX . 'waiver_intent WHERE mundane_id = :mid AND kingdom_id = :kid AND provider = :prov'
            . ' AND completed_waiver_id IS NULL AND created_at > :since ORDER BY intent_id DESC LIMIT 5',
            ['mid' => $mundaneId, 'kid' => $signer['KingdomId'], 'prov' => $cfg['Mode'], 'since' => date('Y-m-d H:i:s', time() - 30 * 86400)]
        );
        foreach ($intents as $i) {
            try {
                $w = $provider->findByReference($settings, $secrets, self::intentReference($i, $mundaneId));
                if ($w !== null) {
                    $r = self::ingest($cfg['OwnerKingdomId'], $w, 'sync');
                    if ($r['Result'] === 'created') {
                        $ingested++;
                        $changes[] = 'Recorded a waiver signed ' . ($w->signedAt !== '' ? substr($w->signedAt, 0, 10) : 'recently') . ' from ' . $cfg['ProviderLabel'] . '.';
                    } elseif ($r['Result'] === 'pending') {
                        $changes[] = 'A waiver was found but ' . $cfg['ProviderLabel'] . ' has not accepted it yet.';
                    }
                }
            } catch (Throwable $e) {
                $failed = true;
            }
        }
        $row = self::row(
            'SELECT * FROM ' . DB_PREFIX . "waiver WHERE mundane_id = :mid AND kingdom_id = :kid AND source = :src AND status = 'active'"
            . ' AND provider_waiver_id IS NOT NULL ORDER BY waiver_id DESC LIMIT 1',
            ['mid' => $mundaneId, 'kid' => $signer['KingdomId'], 'src' => $cfg['Mode']]
        );
        if ($row !== null) {
            try {
                $w = $provider->fetchWaiver($settings, $secrets, (string) $row['provider_waiver_id']);
                $rechecked++;
                $r = self::applyProviderState($row, $w, 'sync');
                if ($r === 'revoked') {
                    $changes[] = $cfg['ProviderLabel'] . ' reports this waiver as revoked, so it is no longer active.';
                } elseif ($r === 'expired') {
                    $changes[] = $cfg['ProviderLabel'] . ' reports this waiver as expired, so it is no longer active.';
                } elseif ($w === null) {
                    $changes[] = $cfg['ProviderLabel'] . ' no longer has this waiver (marked missing). It stays active in ORK.';
                } else {
                    $after = self::row('SELECT expires_on FROM ' . DB_PREFIX . 'waiver WHERE waiver_id = :id', ['id' => (int) $row['waiver_id']]);
                    if ($after !== null && (string) $after['expires_on'] !== (string) $row['expires_on']) {
                        $changes[] = 'The expiry date was moved to ' . (string) $after['expires_on'] . ' to match ' . $cfg['ProviderLabel'] . '.';
                    }
                }
            } catch (Throwable $e) {
                $failed = true;
            }
        }
        if ($failed && !$ingested && !$rechecked) {
            return ['Status' => 1, 'Error' => self::MSG_PROVIDER_DOWN];
        }
        if ($failed) {
            $changes[] = 'Some checks could not reach ' . $cfg['ProviderLabel'] . '.';
        }
        $s = self::statusFor($mundaneId);
        return ['Status' => 0, 'State' => $s['State'], 'ExpiresOn' => $s['ExpiresOn'], 'Ingested' => $ingested, 'Rechecked' => $rechecked, 'Changes' => $changes];
    }

    /** @return array{Status:int, Subscriptions?:list<array{Id:string,Event:string}>, SecretCaptured?:bool, Warnings?:list<string>, Error?:string} */
    public static function installWebhook(int $uid, int $kingdomId): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to change this kingdom\'s waiver settings.'];
        }
        $cfg = self::getConfig($kingdomId);
        $provider = in_array($cfg['Mode'], WaiverProviders::PULL_MODES, true) ? WaiverProviders::get($cfg['Mode']) : null;
        if (!$cfg['Ready'] || !($provider instanceof WaiverWebhookInstaller) || $cfg['WebhookUrl'] === null) {
            return ['Status' => 1, 'Error' => 'Installing a webhook is not available for this kingdom\'s waiver provider.'];
        }
        $owner = $cfg['OwnerKingdomId'];
        $row = self::cfgRow($owner);
        [$settings, $secrets] = self::providerContext($cfg);
        $url = (string) $cfg['WebhookUrl'];
        $hash = self::urlHash($url);
        $tpl = trim((string) ($settings['template_id'] ?? ''));
        $warnings = [];
        try {
            $existing = $provider->listWebhooks($settings, $secrets);
            $recorded = (array) (self::loadMeta($row)['webhook']['subscriptions'] ?? []);
            foreach ($recorded as $s) {
                if (!is_array($s) || !isset($s['Id'])) {
                    continue;
                }
                if ((string) ($s['Hash'] ?? '') === $hash && (string) ($s['TemplateId'] ?? '') === $tpl) {
                    continue;
                }
                try {
                    $provider->unsubscribeWebhook($settings, $secrets, (string) $s['Id']);
                } catch (Throwable $e) {
                    $warnings[] = 'An old webhook subscription could not be removed. Remove it in ' . $cfg['ProviderLabel'] . '.';
                }
                $existing = array_values(array_filter($existing, static fn ($x) => (string) $x['Id'] !== (string) $s['Id']));
            }
            $subs = [];
            $keys = [];
            foreach ($provider->webhookEvents() as $event) {
                $reuse = null;
                foreach ($existing as $x) {
                    if ((string) $x['Event'] === $event && (string) $x['TargetUrl'] === $url && (string) $x['TemplateId'] === $tpl) {
                        $reuse = $x;
                        break;
                    }
                }
                if ($reuse !== null) {
                    $subs[] = ['Id' => (string) $reuse['Id'], 'Event' => $event, 'TemplateId' => $tpl, 'Hash' => $hash];
                    continue;
                }
                $new = $provider->subscribeWebhook($settings, $secrets, $event, $url);
                $subs[] = ['Id' => (string) $new['Id'], 'Event' => $event, 'TemplateId' => $tpl, 'Hash' => $hash];
                if (isset($new['SecretKey']) && (string) $new['SecretKey'] !== '') {
                    $keys[(string) $new['SecretKey']] = true;
                }
            }
        } catch (Throwable $e) {
            return ['Status' => 1, 'Error' => self::safeError($e, $secrets)];
        }
        self::updateWebhookMeta($owner, ['subscriptions' => $subs]);

        $captured = false;
        $have = (string) ($secrets['webhook_secret'] ?? '');
        $keys = array_map('strval', array_keys($keys));
        if (count($keys) > 1) {
            $warnings[] = 'WaiverForever returned different secrets for the subscriptions. Copy the app secret from WaiverForever → Webhooks into the Webhook secret field.';
        } elseif (count($keys) === 1) {
            if ($have === '') {
                try {
                    $secrets['webhook_secret'] = $keys[0];
                    self::write(
                        'UPDATE ' . DB_PREFIX . 'waiver_config SET secrets_enc = :s, updated_by = :uid, updated_at = :now WHERE kingdom_id = :kid',
                        ['s' => SecretBox::encrypt(json_encode($secrets), 'kingdom:' . $owner), 'uid' => $uid, 'now' => self::now(), 'kid' => $owner]
                    );
                    $captured = true;
                } catch (Throwable $e) {
                    $warnings[] = 'Copy the app secret from WaiverForever → Webhooks into the Webhook secret field.';
                }
            } elseif ($have !== $keys[0]) {
                $warnings[] = 'WaiverForever returned a secret that differs from the saved Webhook secret. Check the app secret in WaiverForever → Webhooks.';
            }
        } elseif ($have === '') {
            $warnings[] = 'Copy the app secret from WaiverForever → Webhooks into the Webhook secret field.';
        }
        Ork3::$Lib->dangeraudit->audit('Waiver::InstallWebhook', [
            'KingdomId' => $owner, 'Events' => array_column($subs, 'Event'), 'SubscriptionIds' => array_column($subs, 'Id'),
            'SecretCaptured' => $captured, 'TargetUrlHash' => $hash, 'by_whom_id' => $uid,
        ], 'Kingdom', $owner, null, ['Subscriptions' => count($subs)]);
        return [
            'Status' => 0,
            'Subscriptions' => array_map(static fn ($s) => ['Id' => $s['Id'], 'Event' => $s['Event']], $subs),
            'SecretCaptured' => $captured,
            'Warnings' => $warnings,
        ];
    }

    /** @return array{Status:int, Removed?:int, Error?:string} */
    public static function removeWebhook(int $uid, int $kingdomId): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to change this kingdom\'s waiver settings.'];
        }
        $owner = self::ownerKingdomId($kingdomId);
        $row = self::cfgRow($owner);
        if ($row === null) {
            return ['Status' => 1, 'Error' => 'Save the waiver settings first.'];
        }
        $recorded = (array) (self::loadMeta($row)['webhook']['subscriptions'] ?? []);
        $provider = WaiverProviders::get('waiverforever');
        $settings = self::loadSettings($row);
        $secrets = self::loadSecrets($row, $owner);
        $removed = 0;
        $ids = [];
        foreach ($recorded as $s) {
            if (!is_array($s) || !isset($s['Id'])) {
                continue;
            }
            $ids[] = (string) $s['Id'];
            if ($provider instanceof WaiverWebhookInstaller && ($secrets['api_key'] ?? '') !== '') {
                try {
                    $provider->unsubscribeWebhook($settings, $secrets, (string) $s['Id']);
                    $removed++;
                } catch (Throwable $e) {
                    // best effort
                }
            }
        }
        self::updateWebhookMeta($owner, ['subscriptions' => []]);
        Ork3::$Lib->dangeraudit->audit('Waiver::RemoveWebhook', [
            'KingdomId' => $owner, 'SubscriptionIds' => $ids, 'Removed' => $removed, 'by_whom_id' => $uid,
        ], 'Kingdom', $owner, null, ['Removed' => $removed]);
        return ['Status' => 0, 'Removed' => $removed];
    }

    /** FROM/WHERE for the expiring/expired roster filters; @return array{0:string,1:array}|null */
    private static function rosterQuery(int $kingdomId, string $filter, int $parkId): ?array
    {
        $w = DB_PREFIX . 'waiver';
        $binds = ['kid' => $kingdomId];  // PDO refuses unused binds: each filter adds only what it uses
        $park = '';
        if ($parkId > 0) {
            $park = ' AND m.park_id = :pid';
            $binds['pid'] = $parkId;
        }
        $base = ' FROM ' . $w . ' w JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = w.mundane_id AND m.kingdom_id = w.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id WHERE w.kingdom_id = :kid AND m.is_legend = 0' . $park;
        $noValid = ' AND NOT EXISTS (SELECT 1 FROM ' . $w . " wa WHERE wa.mundane_id = w.mundane_id AND wa.kingdom_id = w.kingdom_id AND wa.status = 'active'"
            . ' AND (wa.expires_on IS NULL OR wa.expires_on >= :today))';
        switch ($filter) {
            case 'expiring':
                $binds['today'] = date('Y-m-d');
                $binds['until'] = date('Y-m-d', strtotime('+' . WaiverNotice::WARN_DAYS . ' days'));
                return [$base . " AND w.status = 'active' AND w.expires_on IS NOT NULL AND w.expires_on >= :today AND w.expires_on <= :until", $binds];
            case 'expired':
                $binds['today'] = date('Y-m-d');
                $newest = ' AND w.waiver_id = (SELECT MAX(w2.waiver_id) FROM ' . $w . " w2 WHERE w2.mundane_id = w.mundane_id AND w2.kingdom_id = w.kingdom_id AND w2.status <> 'pending')";
                return [$base . " AND (w.status = 'expired' OR (w.status = 'active' AND w.expires_on < :today))" . $newest . $noValid, $binds];
        }
        return null;
    }

    /** @return array{Status:int, Rows?:list<array>, Error?:string} */
    public static function roster(int $uid, int $kingdomId, string $filter, int $parkId = 0): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'Not authorized.'];
        }
        $q = self::rosterQuery($kingdomId, $filter, $parkId);
        if ($q === null) {
            return ['Status' => 1, 'Error' => 'Unknown roster filter.'];
        }
        $rows = [];
        foreach (self::rows(
            'SELECT w.waiver_id, w.mundane_id, m.persona, m.park_id, p.name AS park_name, w.source, w.expires_on' . $q[0]
            . ' ORDER BY p.name ASC, m.persona ASC LIMIT 500',
            $q[1]
        ) as $r) {
            $rows[] = [
                'MundaneId' => (int) $r['mundane_id'], 'Persona' => (string) $r['persona'], 'ParkId' => (int) $r['park_id'],
                'ParkName' => (string) ($r['park_name'] ?? ''), 'State' => $filter,
                'ExpiresOn' => $r['expires_on'] !== null ? (string) $r['expires_on'] : null, 'Source' => (string) $r['source'],
                'WaiverId' => (int) $r['waiver_id'],
            ];
        }
        return ['Status' => 0, 'Rows' => $rows];
    }

    /** @return array{Expiring:int, Expired:int} */
    public static function counts(int $kingdomId): array
    {
        $out = [];
        foreach (['Expiring' => 'expiring', 'Expired' => 'expired'] as $k => $f) {
            $q = self::rosterQuery($kingdomId, $f, 0);
            $out[$k] = $q === null ? 0 : self::scalar('SELECT COUNT(DISTINCT w.mundane_id)' . $q[0], $q[1]);
        }
        return $out;
    }
}
