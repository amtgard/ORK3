<?php

require_once __DIR__ . '/waiver/WaiverProvider.php';
require_once __DIR__ . '/waiver/SignedWaiver.php';
require_once __DIR__ . '/waiver/WaiverProviders.php';

/**
 * Digital waivers: the domain class.
 *
 * A kingdom picks a waiver mode (none | manual | link | smartwaiver). Every
 * signing event is a row in ork_waiver; ork_waiver_config holds the kingdom's
 * settings (secrets sodium-encrypted by SecretBox); ork_waiver_intent ties a
 * provider waiver back to the ORK player who started signing.
 *
 * ork_mundane.waivered stays the flag every report reads. recompute() (and the
 * set-based expireWaivers()) are its ONLY writers: waivered = 1 exactly when
 * the player has an `active` row for their CURRENT kingdom whose expires_on is
 * NULL or today-or-later (PHP date, never CURDATE()).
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
    public const MODES = ['none', 'manual', 'link', 'smartwaiver'];
    public const TOKEN_TTL_SELF = 2592000;        // 30 days
    public const TOKEN_TTL_OFFICER = 86400;       // 24 h
    public const PREFILL_TTL = 86400;
    public const INTENT_REUSE_MIN_SECONDS = 600;
    public const INTENT_COOLDOWN_SECONDS = 60;
    public const MSG_PROVIDER_DOWN = "We couldn't reach the waiver provider — please try again in a minute.";
    public const MSG_COOLDOWN = 'Please wait a minute and try again.';
    public const MSG_NO_SECRET_KEY = 'The ORK administrator must set WAIVER_SECRET_KEY before a provider can be connected.';

    private const VIAS = ['profile', 'selfreg', 'qr_player', 'qr_static'];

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

    /**
     * Resolved config (principality falls back to its parent). Never contains secrets.
     *
     * @return array{KingdomId:int, OwnerKingdomId:int, Inherited:bool, HasRow:bool, Mode:string, ExpireDays:?int, WarnDays:int,
     *   ParkMovePolicy:string, Instructions:string, Settings:array<string,mixed>, SecretMasks:array<string,string>,
     *   WebhookUrl:?string, LastSyncAt:?string, LastError:?string, LastErrorAt:?string, LegacyDatedAt:?string,
     *   SecretKeyConfigured:bool, ProviderLabel:string, Ready:bool}
     */
    public static function getConfig(int $kingdomId): array
    {
        $owner = self::ownerKingdomId($kingdomId);
        $row = self::cfgRow($owner);
        $cfg = [
            'KingdomId' => $kingdomId, 'OwnerKingdomId' => $owner, 'Inherited' => $owner !== $kingdomId,
            'HasRow' => $row !== null, 'Mode' => 'none', 'ExpireDays' => 365, 'WarnDays' => 30,
            'ParkMovePolicy' => 'clear', 'Instructions' => '', 'Settings' => [], 'SecretMasks' => [],
            'WebhookUrl' => null, 'LastSyncAt' => null, 'LastError' => null, 'LastErrorAt' => null,
            'LegacyDatedAt' => null, 'SecretKeyConfigured' => SecretBox::isConfigured(),
            'ProviderLabel' => 'None', 'Ready' => false,
        ];
        if ($row === null) {
            return $cfg;
        }
        $mode = in_array($row['mode'], self::MODES, true) ? (string) $row['mode'] : 'none';
        $settings = self::loadSettings($row);
        $secrets = self::loadSecrets($row, $owner);
        $provider = in_array($mode, ['link', 'smartwaiver'], true) ? WaiverProviders::get($mode) : null;

        $masks = [];
        foreach (self::secretKeys($provider) as $k) {
            if (($secrets[$k] ?? '') !== '') {
                $masks[$k] = SecretBox::mask($secrets[$k]);
            }
        }
        $ready = false;
        if ($mode === 'link') {
            $ready = $provider !== null && trim((string) ($settings['url_template'] ?? '')) !== '';
        } elseif ($mode === 'smartwaiver') {
            $ready = $provider !== null && SecretBox::isConfigured()
                && ($secrets['api_key'] ?? '') !== '' && trim((string) ($settings['template_id'] ?? '')) !== '';
        }
        $modeLabels = array_column(WaiverProviders::modes(), 'Label', 'Id');
        $webhook = null;
        if ($mode === 'smartwaiver' && SecretBox::isConfigured()) {
            $webhook = self::uiRoute('Waiver/webhook/smartwaiver/' . $owner . '/'
                . self::webhookToken('smartwaiver', $owner, (int) $row['webhook_nonce']));
        }
        return array_merge($cfg, [
            'Mode' => $mode,
            'ExpireDays' => $row['expire_days'] === null ? null : (int) $row['expire_days'],
            'WarnDays' => (int) $row['warn_days'],
            'ParkMovePolicy' => $row['park_move_policy'] === 'keep' ? 'keep' : 'clear',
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
     * @return array{Error?:string, Mode?:string, ExpireDays?:?int, WarnDays?:int, ParkMovePolicy?:string,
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
        if (array_key_exists('WarnDays', $in)) {
            $w = $in['WarnDays'];
            if (!is_numeric($w) || (int) $w != $w || (int) $w < 0 || (int) $w > 365) {
                return ['Error' => 'Warning days must be between 0 and 365.'];
            }
            $warn = (int) $w;
        } else {
            $warn = $row === null ? 30 : (int) $row['warn_days'];
        }
        $policy = (string) ($in['ParkMovePolicy'] ?? ($row['park_move_policy'] ?? 'clear'));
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
        $provider = in_array($mode, ['link', 'smartwaiver'], true) ? WaiverProviders::get($mode) : null;
        $settings = $stored;
        $secrets = $storedSecrets;
        $changed = [];
        if (in_array($mode, ['link', 'smartwaiver'], true)) {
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
            if ($mode === 'smartwaiver' && !SecretBox::isConfigured()) {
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
            'Mode' => $mode, 'ExpireDays' => $expire, 'WarnDays' => $warn, 'ParkMovePolicy' => $policy,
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
        if (!in_array($p['Mode'], ['link', 'smartwaiver'], true)) {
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
                'kid' => $kingdomId, 'mode' => $p['Mode'], 'exp' => $p['ExpireDays'], 'warn' => $p['WarnDays'],
                'policy' => $p['ParkMovePolicy'], 'instr' => $p['Instructions'],
                'settings' => $settings ? json_encode($settings) : null, 'secrets' => $secretsEnc,
                'uid' => $uid, 'now' => $now,
            ];
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver_config (kingdom_id, mode, expire_days, warn_days, park_move_policy, instructions,'
                . ' settings_json, secrets_enc, updated_by, created_at, updated_at)'
                . ' VALUES (:kid, :mode, :exp, :warn, :policy, :instr, :settings, :secrets, :uid, :now, :now)'
                . ' ON DUPLICATE KEY UPDATE mode = VALUES(mode), expire_days = VALUES(expire_days), warn_days = VALUES(warn_days),'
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
                self::write(
                    'UPDATE ' . DB_PREFIX . "waiver SET expires_on = :until, updated_at = :now WHERE kingdom_id = :kid AND status = 'active' AND expires_on IS NULL",
                    ['until' => $until, 'now' => $now, 'kid' => $kingdomId]
                );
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
            'KingdomId' => $kingdomId, 'Mode' => $p['Mode'], 'ExpireDays' => $p['ExpireDays'], 'WarnDays' => $p['WarnDays'],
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
        try {
            $r = $p['Provider']->testConnection($p['Settings'], $p['Secrets'], [
                'KingdomId' => $kingdomId, 'Mode' => $p['Mode'], 'ExpireDays' => $p['ExpireDays'], 'WarnDays' => $p['WarnDays'],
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
        return $c['Ready'] && in_array($c['Mode'], ['link', 'smartwaiver'], true);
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
        $settings = ['url_template' => trim($urlTemplate), 'confirm' => 'officer'];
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

    /** The legacy flag the player's rows imply for their current kingdom. */
    private static function flagFor(int $mundaneId, int $kingdomId, string $today): int
    {
        return self::scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "waiver WHERE mundane_id = :mid AND kingdom_id = :kid AND status = 'active'"
            . ' AND (expires_on IS NULL OR expires_on >= :today)',
            ['mid' => $mundaneId, 'kid' => $kingdomId, 'today' => $today]
        ) > 0 ? 1 : 0;
    }

    /** Trusted. Self-heals, recomputes and writes ork_mundane.waivered; returns the flag. */
    public static function recompute(int $mundaneId): int
    {
        $m = self::row(
            'SELECT mundane_id, kingdom_id, park_id, waivered, is_legend FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid',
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
        $flag = self::flagFor($mundaneId, $kid, date('Y-m-d'));
        if ($flag !== $current) {
            self::write(
                'UPDATE ' . DB_PREFIX . 'mundane SET waivered = :f, modified = :now WHERE mundane_id = :mid',
                ['f' => $flag, 'now' => $now, 'mid' => $mundaneId]
            );
            self::bust($mundaneId);
        }
        return $flag;
    }

    private static function bust(int $mundaneId): void
    {
        Ork3::$Lib->player->bustRosterCachesForPlayer($mundaneId);
        Ork3::$Lib->player->bustPlayerProfileCaches($mundaneId);
    }

    /**
     * @return array{MundaneId:int, KingdomId:int, Mode:string, State:string, WaiverId:?int, PendingWaiverId:?int,
     *   Source:?string, ConfirmMethod:?string, SignedAt:?string, ExpiresOn:?string, WarnDays:int, CanSign:bool,
     *   ProviderLabel:string, Instructions:string, Waivered:int}
     */
    public static function statusFor(int $mundaneId, bool $repair = false): array
    {
        return self::statusAt($mundaneId, date('Y-m-d'), $repair);
    }

    private static function statusAt(int $mundaneId, string $today, bool $repair): array
    {
        $m = self::row(
            'SELECT kingdom_id, waivered, is_legend FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid',
            ['mid' => $mundaneId]
        );
        $kid = (int) ($m['kingdom_id'] ?? 0);
        $cfg = self::getConfig($kid);
        $out = [
            'MundaneId' => $mundaneId, 'KingdomId' => $kid, 'Mode' => $cfg['Mode'], 'State' => 'none', 'WaiverId' => null,
            'PendingWaiverId' => null, 'Source' => null, 'ConfirmMethod' => null, 'SignedAt' => null, 'ExpiresOn' => null,
            'WarnDays' => $cfg['WarnDays'],
            'CanSign' => $cfg['Ready'] && in_array($cfg['Mode'], ['link', 'smartwaiver'], true),
            'ProviderLabel' => $cfg['ProviderLabel'], 'Instructions' => $cfg['Instructions'], 'Waivered' => (int) ($m['waivered'] ?? 0),
        ];
        if ($m === null) {
            return $out;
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
        $pending = null;
        $newestNonPending = null;
        foreach ($rows as $r) {
            if ($r['status'] === 'pending') {
                $pending = $pending ?? $r;
                continue;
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
        } elseif ($pending !== null) {
            $out['State'] = 'pending';
            $out['PendingWaiverId'] = (int) $pending['waiver_id'];
            $fill($pending);
            $out['SignedAt'] = null;
            $out['ExpiresOn'] = null;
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
        if ($repair && (int) $m['is_legend'] !== 1 && $out['Waivered'] !== ($out['State'] === 'active' ? 1 : 0)) {
            $out['Waivered'] = self::recompute($mundaneId);
        } elseif ($repair && (int) $m['is_legend'] !== 1 && !$rows && (int) $m['waivered'] === 1) {
            self::recompute($mundaneId);  // write the legacy row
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
        $provWid = null;
        foreach (self::rows(
            'SELECT waiver_id, source, status, confirm_method, signed_at, expires_on, created_at, provider_waiver_id FROM '
            . DB_PREFIX . 'waiver WHERE mundane_id = :mid ORDER BY waiver_id DESC LIMIT 10',
            ['mid' => $mundaneId]
        ) as $r) {
            if ($provWid === null && $r['provider_waiver_id'] !== null && (int) $r['waiver_id'] === (int) ($s['WaiverId'] ?? 0)) {
                $provWid = (string) $r['provider_waiver_id'];
            }
            $hist[] = [
                'WaiverId' => (int) $r['waiver_id'], 'Source' => (string) $r['source'], 'Status' => (string) $r['status'],
                'ConfirmMethod' => (string) $r['confirm_method'], 'SignedAt' => $r['signed_at'] !== null ? (string) $r['signed_at'] : null,
                'ExpiresOn' => $r['expires_on'] !== null ? (string) $r['expires_on'] : null, 'CreatedAt' => (string) $r['created_at'],
            ];
        }
        $console = null;
        if ($provWid !== null && in_array($s['Source'], ['smartwaiver'], true)) {
            $p = WaiverProviders::get((string) $s['Source']);
            $console = $p !== null ? $p->consoleUrl($provWid) : null;
        }
        return $s + ['ConsoleUrl' => $console, 'ProviderWaiverId' => $provWid, 'CanVerify' => true, 'History' => $hist];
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
    public static function revokeAll(int $byUid, int $mundaneId, string $reason): int
    {
        $m = self::row('SELECT kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $mundaneId]);
        if ($m === null) {
            return 0;
        }
        $kid = (int) $m['kingdom_id'];
        $count = self::scalar(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . "waiver WHERE mundane_id = :mid AND kingdom_id = :kid AND status IN ('active','pending')",
            ['mid' => $mundaneId, 'kid' => $kid]
        );
        if ($count > 0) {
            self::write(
                'UPDATE ' . DB_PREFIX . "waiver SET status = 'revoked', status_reason = :why, updated_at = :now"
                . " WHERE mundane_id = :mid AND kingdom_id = :kid AND status IN ('active','pending')",
                ['why' => substr($reason, 0, 40), 'now' => self::now(), 'mid' => $mundaneId, 'kid' => $kid]
            );
        }
        self::recompute($mundaneId);
        return $count;
    }

    /**
     * Trusted. Active rows only become expired (reason $reason); bells are suppressed unless $notify;
     * the affected players' flags are cleared set-based. The caller guarantees each row belongs to the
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
                    . ($notify ? '' : ', notified_stage = 3')
                    . " WHERE status = 'active' AND waiver_id IN (" . self::intList($chunk) . ')',
                    ['why' => substr($reason, 0, 40), 'now' => $now]
                );
            }
            foreach (array_chunk($mids, 500) as $chunk) {
                self::write(
                    'UPDATE ' . DB_PREFIX . 'mundane SET waivered = 0, modified = :now WHERE mundane_id IN (' . self::intList($chunk) . ')',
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

    /** Trusted. A player moved; park-move policy decides whether a same-kingdom move clears the waiver. Returns the flag. */
    public static function onPlayerMoved(int $mundaneId, int $oldKingdomId, int $oldParkId, int $newKingdomId, int $newParkId, int $byUid): int
    {
        if ($oldKingdomId === $newKingdomId && $oldParkId !== $newParkId) {
            $cfg = self::getConfig($newKingdomId);
            if (!$cfg['HasRow'] || $cfg['ParkMovePolicy'] === 'clear') {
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
        $provider = in_array($cfg['Mode'], ['link', 'smartwaiver'], true) ? WaiverProviders::get($cfg['Mode']) : null;
        if (!$cfg['Ready'] || $provider === null) {
            return ['Kind' => 'info'] + $base;
        }
        [$settings, $secrets] = self::providerContext($cfg);
        $kid = $signer['KingdomId'];
        $now = time();

        if ($cfg['Mode'] === 'smartwaiver') {
            $base['SendsName'] = $signer['GivenName'] !== '' && $signer['Surname'] !== '';
            $base['SendsEmail'] = !empty($settings['prefill_email']);
        } else {
            $tpl = (string) ($settings['url_template'] ?? '');
            $base['SendsName'] = (bool) preg_match('/\{(persona|given_name|surname)\}/', $tpl);
            $base['SendsEmail'] = str_contains($tpl, '{email}');
        }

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
                return ['Kind' => 'redirect', 'Url' => (string) $i['redirect_url'], 'ConfirmKind' => $cfg['Mode'] === 'link' ? 'attest' : 'provider'] + $base;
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
        try {
            self::write(
                'UPDATE ' . DB_PREFIX . 'waiver_intent SET redirect_url = :url, redirect_expires_at = :exp WHERE intent_id = :id',
                ['url' => strlen($url) <= 512 ? $url : null, 'exp' => $expAt, 'id' => $intentId]
            );
        } catch (Throwable $e) {
            // The link still works for this request; it just will not be reused.
        }
        $kind = ($r['ConfirmKind'] ?? '') === 'attest' ? 'attest' : 'provider';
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
    public static function checkPending(int $mundaneId): array
    {
        $ingested = 0;
        $signer = self::resolveSigner($mundaneId);
        if ($signer !== null) {
            $cfg = self::getConfig($signer['KingdomId']);
            $provider = in_array($cfg['Mode'], ['link', 'smartwaiver'], true) ? WaiverProviders::get($cfg['Mode']) : null;
            if ($cfg['Ready'] && $provider !== null && $provider->supportsPull()) {
                [$settings, $secrets] = self::providerContext($cfg);
                $intents = self::rows(
                    'SELECT nonce, via FROM ' . DB_PREFIX . 'waiver_intent WHERE mundane_id = :mid AND kingdom_id = :kid AND provider = :prov'
                    . ' AND completed_waiver_id IS NULL AND created_at > :since ORDER BY intent_id DESC LIMIT 5',
                    ['mid' => $mundaneId, 'kid' => $signer['KingdomId'], 'prov' => $cfg['Mode'], 'since' => date('Y-m-d H:i:s', time() - 7 * 86400)]
                );
                foreach ($intents as $i) {
                    try {
                        $w = $provider->findByReference($settings, $secrets, 'ork_' . $mundaneId . '_' . $i['nonce']);
                        if ($w !== null) {
                            $res = self::ingest($cfg['OwnerKingdomId'], $w, (string) $i['via']);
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
        return ['Status' => 0, 'State' => $s['State'], 'ExpiresOn' => $s['ExpiresOn'], 'Ingested' => $ingested];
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

    /** @return array{Status:int, State?:string, WaiverId?:int, Error?:string} */
    public static function attest(int $mundaneId, int $actorUid, string $via): array
    {
        if (!in_array($via, self::VIAS, true)) {
            $via = 'profile';
        }
        $signer = self::resolveSigner($mundaneId);
        if ($signer === null) {
            return ['Status' => 1, 'Error' => 'That player cannot sign a waiver.'];
        }
        $kid = $signer['KingdomId'];
        $cfg = self::getConfig($kid);
        if ($cfg['Mode'] !== 'link' || !$cfg['Ready']) {
            return ['Status' => 1, 'Error' => 'This kingdom does not use a link waiver.'];
        }
        $selfAttest = ($cfg['Settings']['confirm'] ?? 'officer') === 'self_attest';
        $now = self::now();
        try {
            self::begin();
            if (!$selfAttest) {
                $existing = self::row(
                    'SELECT waiver_id FROM ' . DB_PREFIX . "waiver WHERE mundane_id = :mid AND kingdom_id = :kid AND status = 'pending' ORDER BY waiver_id DESC LIMIT 1 FOR UPDATE",
                    ['mid' => $mundaneId, 'kid' => $kid]
                );
                if ($existing !== null) {
                    self::commit();
                    return ['Status' => 0, 'State' => 'pending', 'WaiverId' => (int) $existing['waiver_id']];
                }
                self::write(
                    'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on,'
                    . " created_by, created_at, updated_at) VALUES (:mid, :kid, :pid, 'link', 'pending', 'officer', NULL, NULL, :by, :now, :now)",
                    ['mid' => $mundaneId, 'kid' => $kid, 'pid' => $signer['ParkId'], 'by' => $actorUid, 'now' => $now]
                );
                $id = self::insertId();
                self::completeIntent($mundaneId, $kid, $id);
                self::commit();
                return ['Status' => 0, 'State' => 'pending', 'WaiverId' => $id];
            }
            self::supersede($mundaneId, $kid);
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, signed_at, expires_on,'
                . " created_by, created_at, updated_at) VALUES (:mid, :kid, :pid, 'link', 'active', 'self_attest', :now, :exp, :by, :now, :now)",
                ['mid' => $mundaneId, 'kid' => $kid, 'pid' => $signer['ParkId'], 'exp' => self::expiryFor($cfg, substr($now, 0, 10)),
                    'by' => $actorUid, 'now' => $now]
            );
            $id = self::insertId();
            self::completeIntent($mundaneId, $kid, $id);
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
            return ['Status' => 1, 'Error' => 'Your waiver could not be recorded. Please try again.'];
        }
        self::recompute($mundaneId);
        return ['Status' => 0, 'State' => 'active', 'WaiverId' => $id];
    }

    /** @return array{Status:int, WaiverId?:int, State?:string, Error?:string} */
    public static function approve(int $uid, int $waiverId): array
    {
        $w = self::row('SELECT * FROM ' . DB_PREFIX . 'waiver WHERE waiver_id = :id', ['id' => $waiverId]);
        if ($w === null || $w['status'] !== 'pending') {
            return ['Status' => 1, 'Error' => 'That waiver is not waiting for verification.'];
        }
        $mid = (int) $w['mundane_id'];
        if (!self::canVerifyPlayer($uid, $mid)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to verify this player\'s waiver.'];
        }
        $cur = self::row('SELECT kingdom_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid', ['mid' => $mid]);
        if ($cur === null || (int) $cur['kingdom_id'] !== (int) $w['kingdom_id']) {
            return ['Status' => 1, 'Error' => 'This player has moved to another kingdom.'];
        }
        $cfg = self::getConfig((int) $w['kingdom_id']);
        $now = self::now();
        try {
            self::begin();
            self::supersede($mid, (int) $w['kingdom_id'], $waiverId);
            self::write(
                'UPDATE ' . DB_PREFIX . "waiver SET status = 'active', verified_by = :uid, verified_at = :now, signed_at = created_at,"
                . ' expires_on = :exp, updated_at = :now WHERE waiver_id = :id AND status = \'pending\'',
                ['uid' => $uid, 'now' => $now, 'exp' => self::expiryFor($cfg, substr((string) $w['created_at'], 0, 10)), 'id' => $waiverId]
            );
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
            return ['Status' => 1, 'Error' => 'The waiver could not be approved.'];
        }
        self::recompute($mid);
        return ['Status' => 0, 'WaiverId' => $waiverId, 'State' => 'active'];
    }

    /** @return array{Status:int, WaiverId?:int, Error?:string} */
    public static function reject(int $uid, int $waiverId, string $reason): array
    {
        $w = self::row('SELECT waiver_id, mundane_id, status FROM ' . DB_PREFIX . 'waiver WHERE waiver_id = :id', ['id' => $waiverId]);
        if ($w === null || $w['status'] !== 'pending') {
            return ['Status' => 1, 'Error' => 'That waiver is not waiting for verification.'];
        }
        $mid = (int) $w['mundane_id'];
        if (!self::canVerifyPlayer($uid, $mid)) {
            return ['Status' => 3, 'Error' => 'You are not allowed to verify this player\'s waiver.'];
        }
        $now = self::now();
        try {
            self::write(
                'UPDATE ' . DB_PREFIX . "waiver SET status = 'rejected', status_reason = :why, verified_by = :uid, verified_at = :now,"
                . " updated_at = :now WHERE waiver_id = :id AND status = 'pending'",
                ['why' => substr(trim($reason), 0, 40), 'uid' => $uid, 'now' => $now, 'id' => $waiverId]
            );
        } catch (Throwable $e) {
            return ['Status' => 1, 'Error' => 'The waiver could not be rejected.'];
        }
        self::recompute($mid);
        return ['Status' => 0, 'WaiverId' => $waiverId];
    }

    /**
     * Trusted. A provider's signed waiver arrives (webhook, poll or sweep). Idempotent.
     *
     * @return array{Result:string, WaiverId:?int, Reason:?string}
     */
    public static function ingest(int $ownerKingdomId, SignedWaiver $w, string $via): array
    {
        $res = static fn (string $r, ?int $id = null, ?string $why = null): array => ['Result' => $r, 'WaiverId' => $id, 'Reason' => $why];
        $cfg = self::getConfig($ownerKingdomId);
        $mode = $cfg['Mode'];
        if ($mode !== 'smartwaiver') {
            return $res('rejected', null, 'mode');
        }
        $dup = self::row(
            'SELECT waiver_id FROM ' . DB_PREFIX . 'waiver WHERE source = :src AND provider_waiver_id = :pw',
            ['src' => $mode, 'pw' => $w->providerWaiverId]
        );
        if ($dup !== null) {
            return $res('duplicate', (int) $dup['waiver_id']);
        }
        if ((string) ($cfg['Settings']['template_id'] ?? '') === '' || $w->templateId !== (string) $cfg['Settings']['template_id']) {
            return $res('rejected', null, 'template');
        }
        if ($w->reference === null || !preg_match('/^ork_(\d+)_([0-9a-f]{16})$/', $w->reference, $mm)) {
            return $res('unmatched', null, 'reference');
        }
        $mid = (int) $mm[1];
        $intent = self::row('SELECT * FROM ' . DB_PREFIX . 'waiver_intent WHERE nonce = :n', ['n' => $mm[2]]);
        if ($intent === null) {
            return $res('unmatched', null, 'intent');
        }
        if ((int) $intent['mundane_id'] !== $mid) {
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

        $signedAt = strtotime($w->signedAt) !== false ? date('Y-m-d H:i:s', strtotime($w->signedAt)) : self::now();
        $expires = self::expiryFor(['Mode' => $mode, 'ExpireDays' => $cfg['ExpireDays']], substr($signedAt, 0, 10));
        if ($w->providerExpiresOn !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $w->providerExpiresOn)
            && ($expires === null || $w->providerExpiresOn < $expires)) {
            $expires = $w->providerExpiresOn;
        }
        $expiredNow = $w->minorExpired || $w->providerExpired;
        $status = $expiredNow ? 'expired' : 'active';
        $reason = $w->minorExpired ? 'minor_expired' : ($w->providerExpired ? 'provider_expired' : null);
        $now = self::now();
        try {
            self::begin();
            if (!$expiredNow) {
                self::supersede($mid, $kid);
            }
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method, provider_waiver_id,'
                . ' reference, intent_id, signed_at, expires_on, is_minor, guardian_name, status_reason, notified_stage, created_by,'
                . " created_at, updated_at) VALUES (:mid, :kid, :pid, :src, :st, 'provider', :pw, :ref, :iid, :sat, :exp, :minor, :guard,"
                . ' :why, :stage, 0, :now, :now)',
                ['mid' => $mid, 'kid' => $kid, 'pid' => (int) $m['park_id'], 'src' => $mode, 'st' => $status, 'pw' => $w->providerWaiverId,
                    'ref' => substr($w->reference, 0, 128), 'iid' => (int) $intent['intent_id'], 'sat' => $signedAt, 'exp' => $expires,
                    'minor' => $w->isMinor ? 1 : 0, 'guard' => $w->guardianName !== null ? substr($w->guardianName, 0, 100) : null,
                    'why' => $reason, 'stage' => $expiredNow ? 3 : 0, 'now' => $now]
            );
            $id = self::insertId();
            self::completeIntent($mid, $kid, $id, (int) $intent['intent_id']);
            self::commit();
        } catch (Throwable $e) {
            self::rollback();
            $again = self::row(
                'SELECT waiver_id FROM ' . DB_PREFIX . 'waiver WHERE source = :src AND provider_waiver_id = :pw',
                ['src' => $mode, 'pw' => $w->providerWaiverId]
            );
            return $again !== null ? $res('duplicate', (int) $again['waiver_id']) : $res('rejected', null, 'storage');
        }
        self::recompute($mid);
        if (!$expiredNow) {
            $when = $expires !== null ? 'It is valid until ' . date('M j, Y', strtotime($expires)) . '.' : 'It does not expire.';
            Ork3::$Lib->notification->Add($mid, 'waiver_received', 'Your waiver was received. ' . $when, self::uiRoute('Player/profile/' . $mid));
        }
        return $res('created', $id);
    }

    /** @return array{Result:string} */
    public static function handleWebhook(string $mode, int $kingdomId, string $token, string $rawBody, array $post): array
    {
        $ignored = ['Result' => 'ignored'];
        if (!SecretBox::isConfigured() || $kingdomId <= 0) {
            return $ignored;
        }
        $row = self::cfgRow($kingdomId);
        if ($row === null || $row['mode'] !== $mode || $mode !== 'smartwaiver') {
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
        $id = $provider->parseWebhook($rawBody, $post);
        if ($id === null || $id === '') {
            return $ignored;
        }
        if (self::row('SELECT waiver_id FROM ' . DB_PREFIX . 'waiver WHERE source = :s AND provider_waiver_id = :p', ['s' => $mode, 'p' => $id]) !== null) {
            return ['Result' => 'duplicate'];
        }
        $settings = self::loadSettings($row);
        $secrets = self::loadSecrets($row, $kingdomId);
        try {
            // The body is only a hint: what is ingested is what the kingdom's own key fetches.
            $w = $provider->fetchWaiver($settings, $secrets, $id);
        } catch (Throwable $e) {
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
    // Sweep, reconcile and officer lists
    // ------------------------------------------------------------------

    /** @return array{Expired:int, Notified:int, Recomputed:int} */
    public static function sweepExpiry(string $today): array
    {
        $expired = 0;
        $notified = 0;
        $recomputed = 0;
        $now = self::now();

        $due = self::rows(
            'SELECT w.waiver_id, w.mundane_id FROM ' . DB_PREFIX . 'waiver w JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = w.mundane_id'
            . " WHERE w.status = 'active' AND w.expires_on IS NOT NULL AND w.expires_on < :today AND m.is_legend = 0",
            ['today' => $today]
        );
        $mids = [];
        foreach (array_chunk(array_column($due, 'waiver_id'), 500) as $chunk) {
            self::write(
                'UPDATE ' . DB_PREFIX . "waiver SET status = 'expired', status_reason = 'expired', updated_at = :now WHERE status = 'active' AND waiver_id IN ("
                . self::intList($chunk) . ')',
                ['now' => $now]
            );
        }
        foreach ($due as $r) {
            $expired++;
            $mids[(int) $r['mundane_id']] = true;
        }
        foreach (array_keys($mids) as $mid) {
            self::recompute($mid);
            $recomputed++;
        }

        // Bell notifications: one per stage, for each player's current-kingdom state.
        $cands = self::rows(
            'SELECT DISTINCT w.mundane_id, m.kingdom_id FROM ' . DB_PREFIX . 'waiver w JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = w.mundane_id'
            . ' AND m.kingdom_id = w.kingdom_id WHERE m.is_legend = 0 AND w.notified_stage < 3'
            . " AND ((w.status = 'active' AND w.expires_on IS NOT NULL AND w.expires_on <= :horizon) OR w.status = 'expired')",
            ['horizon' => date('Y-m-d', strtotime('+365 days', strtotime($today)))]
        );
        $cfgCache = [];
        foreach ($cands as $c) {
            $kid = (int) $c['kingdom_id'];
            $cfgCache[$kid] = $cfgCache[$kid] ?? self::getConfig($kid);
            if ($cfgCache[$kid]['Mode'] === 'none') {
                continue;
            }
            $mid = (int) $c['mundane_id'];
            $s = self::statusAt($mid, $today, false);
            if (!in_array($s['State'], ['active', 'expired'], true) || $s['WaiverId'] === null) {
                continue;
            }
            $n = WaiverNotice::classify($s['State'], $s['ExpiresOn'], $s['Mode'], $s['WarnDays'], $today);
            $stage = WaiverNotice::stageFor($n);
            if ($stage === 0) {
                continue;
            }
            $cur = self::scalar('SELECT notified_stage FROM ' . DB_PREFIX . 'waiver WHERE waiver_id = :id', ['id' => $s['WaiverId']]);
            if ($stage <= $cur) {
                continue;
            }
            self::write('UPDATE ' . DB_PREFIX . 'waiver SET notified_stage = :st WHERE waiver_id = :id', ['st' => $stage, 'id' => $s['WaiverId']]);
            if (Ork3::$Lib->notification->Add(
                $mid,
                $stage === 3 ? 'waiver_expired' : 'waiver_expiring',
                (string) WaiverNotice::bellMessage($n),
                self::uiRoute('Player/profile/' . $mid)
            )) {
                $notified++;
            }
        }
        return ['Expired' => $expired, 'Notified' => $notified, 'Recomputed' => $recomputed];
    }

    /** @return list<array{KingdomId:int,Fetched:int,Created:int,Unmatched:int,Error:?string}> */
    public static function reconcileAll(int $now): array
    {
        $out = [];
        if (!SecretBox::isConfigured()) {
            return $out;
        }
        $cap = intdiv($now, 3600) * 3600 - 3600;
        foreach (self::rows('SELECT * FROM ' . DB_PREFIX . "waiver_config WHERE mode = 'smartwaiver'") as $row) {
            $kid = (int) $row['kingdom_id'];
            $report = ['KingdomId' => $kid, 'Fetched' => 0, 'Created' => 0, 'Unmatched' => 0, 'Error' => null];
            $secrets = self::loadSecrets($row, $kid);
            $settings = self::loadSettings($row);
            $provider = WaiverProviders::get('smartwaiver');
            if ($provider === null || ($secrets['api_key'] ?? '') === '' || ($settings['template_id'] ?? '') === '') {
                continue;
            }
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
                        if ($item->reference === null || strpos($item->reference, 'ork_') !== 0) {
                            continue;
                        }
                        if (self::row('SELECT waiver_id FROM ' . DB_PREFIX . 'waiver WHERE source = :s AND provider_waiver_id = :p',
                            ['s' => 'smartwaiver', 'p' => $item->providerWaiverId]) !== null) {
                            continue;
                        }
                        $full = $provider->fetchWaiver($settings, $secrets, $item->providerWaiverId) ?? $item;
                        $r = self::ingest($kid, $full, 'sweep')['Result'];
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
                self::write(
                    'UPDATE ' . DB_PREFIX . 'waiver_config SET last_sync_at = :now, last_error = NULL, last_error_at = NULL WHERE kingdom_id = :kid',
                    ['now' => date('Y-m-d H:i:s', $now), 'kid' => $kid]
                );
            } catch (Throwable $e) {
                $report['Error'] = self::safeError($e, $secrets);
                self::recordError($kid, $report['Error']);
            }
            $out[] = $report;
        }
        return $out;
    }

    /** @return array{Status:int, Rows?:list<array>, Error?:string} */
    public static function pendingForKingdom(int $uid, int $kingdomId): array
    {
        if (!self::canConfigure($uid, $kingdomId)) {
            return ['Status' => 3, 'Error' => 'Not authorized.'];
        }
        $rows = [];
        foreach (self::rows(
            'SELECT w.waiver_id, w.mundane_id, m.persona, m.park_id, p.name AS park_name, w.source, w.confirm_method, w.created_at'
            . ' FROM ' . DB_PREFIX . 'waiver w JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = w.mundane_id AND m.kingdom_id = w.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . "park p ON p.park_id = m.park_id WHERE w.kingdom_id = :kid AND w.status = 'pending' AND m.is_legend = 0"
            . ' ORDER BY w.created_at ASC, w.waiver_id ASC LIMIT 500',
            ['kid' => $kingdomId]
        ) as $r) {
            $rows[] = [
                'WaiverId' => (int) $r['waiver_id'], 'MundaneId' => (int) $r['mundane_id'], 'Persona' => (string) $r['persona'],
                'ParkId' => (int) $r['park_id'], 'ParkName' => (string) ($r['park_name'] ?? ''), 'Source' => (string) $r['source'],
                'ConfirmMethod' => (string) $r['confirm_method'], 'CreatedAt' => (string) $r['created_at'],
            ];
        }
        return ['Status' => 0, 'Rows' => $rows];
    }

    /** FROM/WHERE for the three roster filters; @return array{0:string,1:array}|null */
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
        $noPending = ' AND NOT EXISTS (SELECT 1 FROM ' . $w . " wp WHERE wp.mundane_id = w.mundane_id AND wp.kingdom_id = w.kingdom_id AND wp.status = 'pending')";
        $noValid = ' AND NOT EXISTS (SELECT 1 FROM ' . $w . " wa WHERE wa.mundane_id = w.mundane_id AND wa.kingdom_id = w.kingdom_id AND wa.status = 'active'"
            . ' AND (wa.expires_on IS NULL OR wa.expires_on >= :today))';
        switch ($filter) {
            case 'pending':
                return [$base . " AND w.status = 'pending'", $binds];
            case 'expiring':
                $binds['today'] = date('Y-m-d');
                $binds['until'] = date('Y-m-d', strtotime('+' . (int) self::getConfig($kingdomId)['WarnDays'] . ' days'));
                return [$base . " AND w.status = 'active' AND w.expires_on IS NOT NULL AND w.expires_on >= :today AND w.expires_on <= :until", $binds];
            case 'expired':
                $binds['today'] = date('Y-m-d');
                $newest = ' AND w.waiver_id = (SELECT MAX(w2.waiver_id) FROM ' . $w . " w2 WHERE w2.mundane_id = w.mundane_id AND w2.kingdom_id = w.kingdom_id AND w2.status <> 'pending')";
                return [$base . " AND (w.status = 'expired' OR (w.status = 'active' AND w.expires_on < :today))" . $newest . $noPending . $noValid, $binds];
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

    /** @return array{Pending:int, Expiring:int, Expired:int} */
    public static function counts(int $kingdomId): array
    {
        $out = [];
        foreach (['Pending' => 'pending', 'Expiring' => 'expiring', 'Expired' => 'expired'] as $k => $f) {
            $q = self::rosterQuery($kingdomId, $f, 0);
            $out[$k] = $q === null ? 0 : self::scalar('SELECT COUNT(DISTINCT w.mundane_id)' . $q[0], $q[1]);
        }
        return $out;
    }
}
