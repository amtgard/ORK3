<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP Press Kit: the scope's kit row (presskit-design 5.6, spec 5.6
 * "Changes"). The media contact is a role, not a person, and is confirmed by
 * an officer; the go-live checklist decides whether the public press page
 * exists; the storage quota; the profile links.
 *
 * Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
 * principality = (k,0), park = (k,p). A park's rows are matched by park_id
 * alone, so a moved park's rows stay reachable.
 *
 * checklist(), isLive(), publicContact() and profileLinks() run with no actor
 * (Plan Ruling P18): they read Brand only through ImpBrand::ownFacts(), which
 * needs no signed-in viewer and does not care whether the brand page is on.
 */
class ImpPressKit
{
    use ImpDb;

    public const CONTACT_STALE_DAYS = 180;
    public const DEFAULT_QUOTA = 262144000;

    private const QUOTA_MIN = 1048576;        // 1 MB
    private const QUOTA_MAX = 10737418240;    // 10 GB

    private const E_NAME = "Add a name or title for the contact, like 'Kingdom Communications'.";
    private const E_NAME_LONG = 'Keep the contact name to 120 characters.';
    private const E_EMAIL = 'Enter a valid email address.';
    private const E_PHONE = 'Enter a phone number, or leave it blank.';
    private const E_REPLY = 'Keep the reply note to 120 characters.';
    private const E_NO_CONTACT = 'Add the contact first.';
    private const E_SAVE = "The press contact couldn't be saved. Please try again.";
    private const E_QUOTA = 'Choose a quota between 1 MB and 10 GB.';
    private const E_QUOTA_ADMIN = 'Only ORK admins can change the storage quota.';
    private const E_SCOPE = "That group's Marketing tools could not be found.";

    /** Item types that count as "something to hand out". */
    private const HANDOUT_TYPES = ['release', 'statement', 'factsheet', 'document', 'graphic'];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // =======================================================================
    // The kit row
    // =======================================================================

    /**
     * The scope's kit for its team (any role at the scope). Read-only: an
     * absent row answers the defaults and is not created.
     *
     * @return array{Status:int, Error:string, Contact?:array, QuotaBytes?:int, UsedBytes?:int, OfficerChangedAt?:string}
     */
    public function get(int $k, int $p): array
    {
        $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
        if ((int) $chk['Status'] !== 0) {
            return ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
        }
        $row = $this->kitRow($k, $p);
        return $this->ok([
            'Contact' => $this->contactOut($row),
            'QuotaBytes' => $row === null ? self::DEFAULT_QUOTA : (int) $row['quota_bytes'],
            'UsedBytes' => $this->usedBytes($k, $p),
            'OfficerChangedAt' => $row === null ? '' : (string) ($row['officer_changed_at'] ?? ''),
        ]);
    }

    /**
     * Managers. $in: Name, Email, Phone, Reply. Saving confirms (stamps who
     * and when). Nothing here is ever prefilled from a player record.
     */
    public function saveContact(int $k, int $p, array $in): array
    {
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        $name = self::clean($in['Name'] ?? '');
        $email = self::clean($in['Email'] ?? '');
        $phone = self::clean($in['Phone'] ?? '');
        $reply = self::clean($in['Reply'] ?? '');
        if ($name === '') {
            return $this->fail(self::E_NAME);
        }
        if (mb_strlen($name, 'UTF-8') > 120) {
            return $this->fail(self::E_NAME_LONG);
        }
        if ($email === '' || strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->fail(self::E_EMAIL);
        }
        if ($phone !== '' && preg_match('/^[0-9+() .x-]{7,40}$/', $phone) !== 1) {
            return $this->fail(self::E_PHONE);
        }
        if (mb_strlen($reply, 'UTF-8') > 120) {
            return $this->fail(self::E_REPLY);
        }

        $before = $this->kitRow($k, $p);
        $id = $this->ensureRow($k, $p);
        if ($id === 0) {
            return $this->fail(self::E_SAVE);
        }
        $ok = $this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_press_kit
                SET contact_name = :name, contact_email = :email, contact_phone = :phone, contact_reply = :reply,
                    contact_confirmed_by = :actor, contact_confirmed_at = NOW(), updated_at = NOW()
              WHERE imp_press_kit_id = :id',
            ['name' => $name, 'email' => $email, 'phone' => $phone, 'reply' => $reply, 'actor' => $this->actor, 'id' => $id]
        );
        if (!$ok) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit(
            'pressContact',
            ['kingdom_id' => $k, 'park_id' => $p],
            'imp_press_kit',
            $id,
            self::contactFields($before),
            ['name' => $name, 'email' => $email, 'phone' => $phone, 'reply' => $reply]
        );
        return $this->ok(['Contact' => $this->contactOut($this->kitRow($k, $p))]);
    }

    /** Managers. "Still right": restamps the confirm of a saved contact. */
    public function confirmContact(int $k, int $p): array
    {
        $chk = $this->manageCheck($k, $p);
        if ($chk !== null) {
            return $chk;
        }
        $row = $this->kitRow($k, $p);
        if ($row === null || (string) $row['contact_email'] === '') {
            return $this->fail(self::E_NO_CONTACT);
        }
        $id = (int) $row['imp_press_kit_id'];
        $ok = $this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_press_kit
                SET contact_confirmed_by = :actor, contact_confirmed_at = NOW(), updated_at = NOW()
              WHERE imp_press_kit_id = :id',
            ['actor' => $this->actor, 'id' => $id]
        );
        if (!$ok) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit(
            'pressContactConfirm',
            ['kingdom_id' => $k, 'park_id' => $p],
            'imp_press_kit',
            $id,
            ['confirmed_at' => (string) ($row['contact_confirmed_at'] ?? '')],
            ['confirmed_by' => $this->actor]
        );
        return $this->ok(['Contact' => $this->contactOut($this->kitRow($k, $p))]);
    }

    /**
     * The contact as the press page shows it; null until an officer has
     * confirmed it. No actor; never a persona or player record.
     *
     * @return array{Name:string, Email:string, Phone:string, Reply:string}|null
     */
    public function publicContact(int $k, int $p): ?array
    {
        $row = $this->kitRow($k, $p);
        if (!self::confirmed($row)) {
            return null;
        }
        return [
            'Name' => (string) $row['contact_name'],
            'Email' => (string) $row['contact_email'],
            'Phone' => (string) $row['contact_phone'],
            'Reply' => (string) $row['contact_reply'],
        ];
    }

    /** ORK admins only; 1 MB to 10 GB. */
    public function setQuota(int $k, int $p, int $bytes): array
    {
        if (!Ork3::$Lib->impaccess->isManager($this->actor, 0, 0)) {
            return $this->denied(self::E_QUOTA_ADMIN);
        }
        if (!$this->scopeExists($k, $p)) {
            return $this->fail(self::E_SCOPE);
        }
        if ($bytes < self::QUOTA_MIN || $bytes > self::QUOTA_MAX) {
            return $this->fail(self::E_QUOTA);
        }
        $before = $this->kitRow($k, $p);
        $id = $this->ensureRow($k, $p);
        if ($id === 0 || !$this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_press_kit SET quota_bytes = :q, updated_at = NOW() WHERE imp_press_kit_id = :id',
            ['q' => $bytes, 'id' => $id]
        )) {
            return $this->fail("The quota couldn't be saved. Please try again.");
        }
        $this->audit(
            'pressQuota',
            ['kingdom_id' => $k, 'park_id' => $p],
            'imp_press_kit',
            $id,
            ['quota_bytes' => $before === null ? self::DEFAULT_QUOTA : (int) $before['quota_bytes']],
            ['quota_bytes' => $bytes]
        );
        return $this->ok(['QuotaBytes' => $bytes]);
    }

    /** Bytes of the scope's file versions that are not deleted, on items that are not deleted. */
    public function usedBytes(int $k, int $p): int
    {
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT COALESCE(SUM(v.bytes), 0) AS used
               FROM {$px}imp_press_version v
               JOIN {$px}imp_press_item i ON i.imp_press_item_id = v.imp_press_item_id
              WHERE " . self::scopeSql('i', $k, $p) . "
                AND v.deleted_at IS NULL AND i.status <> 'deleted'"
        );
        return $r === null ? 0 : (int) $r['used'];
    }

    // =======================================================================
    // Go-live checklist (no actor)
    // =======================================================================

    /**
     * The go-live checklist. Required, in order: on, contact, about, mark;
     * recommended: handout. ManagerOnly says who can finish a line; a Route
     * comes from ImpSuite::route() and the key is omitted when that is ''.
     *
     * @return array{Lines: list<array{Key:string, Label:string, Done:bool, Required:bool, ManagerOnly:bool, Route?:string}>, Live:bool}
     */
    public function checklist(int $k, int $p): array
    {
        $exists = $this->scopeExists($k, $p);
        $token = ImpAccess::scopeToken($k, $p);
        $enabled = $exists && Ork3::$Lib->impaccess->isEnabled($k, $p);
        $facts = $exists ? (new ImpBrand())->ownFacts($k, $p) : ['HasAbout' => false, 'HasMark' => false];
        $brandRoute = ImpSuite::route('brand', $token);
        $pressRoute = ImpSuite::route('press', $token);

        $lines = [
            self::line('on', 'Turn on Marketing', $enabled, true, true, ImpSuite::route('team', $token, [], 'team')),
            self::line('contact', 'Confirm the media contact', $exists && $this->publicContact($k, $p) !== null, true, true, $pressRoute),
            self::line('about', 'Write your About text', $facts['HasAbout'], true, true, $brandRoute),
            self::line('mark', 'Add a logo or heraldry of your own', $facts['HasMark'], true, false, $brandRoute),
            self::line('handout', 'Add something to hand out', $exists && $this->hasHandout($k, $p), false, false, $pressRoute),
        ];
        $live = true;
        foreach ($lines as $l) {
            if ($l['Required'] && !$l['Done']) {
                $live = false;
            }
        }
        return ['Lines' => $lines, 'Live' => $live];
    }

    /** IMP is on for the scope and every required checklist line is done. No actor. */
    public function isLive(int $k, int $p): bool
    {
        return $this->checklist($k, $p)['Live'];
    }

    /**
     * Links for the kingdom/park profile. Press when the press page is live;
     * Downloads for a signed-in viewer while IMP is on and a live, unblocked
     * document or graphic for players or the public exists here or above.
     *
     * @return list<array{Key:string, Label:string, Icon:string, Route:string}>
     */
    public function profileLinks(int $k, int $p, int $uid): array
    {
        $token = ImpAccess::scopeToken($k, $p);
        $links = [];
        if ($this->isLive($k, $p)) {
            $links[] = ['Key' => 'press', 'Label' => 'Press', 'Icon' => 'fa-newspaper', 'Route' => 'ImpPress/kit/' . $token];
        }
        if ($uid > 0 && $this->scopeExists($k, $p) && Ork3::$Lib->impaccess->isEnabled($k, $p) && $this->hasDownloads($k, $p)) {
            $links[] = ['Key' => 'downloads', 'Label' => 'Downloads', 'Icon' => 'fa-download', 'Route' => 'ImpPress/downloads/' . $token];
        }
        return $links;
    }

    // =======================================================================
    // Internals
    // =======================================================================

    /** "{a}.park_id = p" for a park, "{a}.kingdom_id = k AND {a}.park_id = 0" otherwise. Ints only. */
    private static function scopeSql(string $alias, int $k, int $p): string
    {
        $a = preg_replace('/[^a-z_]/', '', $alias);
        return $p > 0 ? "{$a}.park_id = " . (int) $p : "{$a}.kingdom_id = " . (int) $k . " AND {$a}.park_id = 0";
    }

    private static function line(string $key, string $label, bool $done, bool $required, bool $managerOnly, string $route): array
    {
        $line = ['Key' => $key, 'Label' => $label, 'Done' => $done, 'Required' => $required, 'ManagerOnly' => $managerOnly];
        if ($route !== '') {
            $line['Route'] = $route;
        }
        return $line;
    }

    private function hasHandout(int $k, int $p): bool
    {
        $types = "'" . implode("','", self::HANDOUT_TYPES) . "'";
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_press_item i
              WHERE ' . self::scopeSql('i', $k, $p) . " AND i.type IN ({$types}) AND i.audience = 'public'
                AND " . ImpPressText::sqlLive('i') . ' AND ' . ImpPressText::sqlUnblocked('i') . '
              LIMIT 1'
        ) !== null;
    }

    /** A live, unblocked players/public document or graphic at the scope or an enabled ancestor. */
    private function hasDownloads(int $k, int $p): bool
    {
        $access = Ork3::$Lib->impaccess;
        $scopes = [];
        foreach ($access->ancestors($k, $p) as $i => [$ak, $ap]) {
            if ($i === 0 || $access->isEnabled($ak, $ap)) {
                $scopes[] = '(' . self::scopeSql('i', $ak, $ap) . ')';
            }
        }
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_press_item i
              WHERE (' . implode(' OR ', $scopes) . ") AND i.type IN ('document', 'graphic')
                AND i.audience IN ('players', 'public')
                AND " . ImpPressText::sqlLive('i') . ' AND ' . ImpPressText::sqlUnblocked('i') . '
              LIMIT 1'
        ) !== null;
    }

    /** The scope's kit row with the confirmer's persona and the stale flags, or null. */
    private function kitRow(int $k, int $p): ?array
    {
        if ($k < 0 || $p < 0) {
            return null;
        }
        $px = DB_PREFIX;
        return $this->row(
            "SELECT kt.*, COALESCE(m.persona, '') AS confirmed_persona,
                    (kt.contact_confirmed_at IS NOT NULL
                     AND kt.contact_confirmed_at < NOW() - INTERVAL " . self::CONTACT_STALE_DAYS . " DAY) AS stale_age,
                    (kt.contact_confirmed_at IS NOT NULL AND kt.officer_changed_at IS NOT NULL
                     AND kt.officer_changed_at > kt.contact_confirmed_at) AS stale_officers
               FROM {$px}imp_press_kit kt
               LEFT JOIN {$px}mundane m ON m.mundane_id = kt.contact_confirmed_by AND kt.contact_confirmed_by > 0
              WHERE " . self::scopeSql('kt', $k, $p) . '
              ORDER BY kt.imp_press_kit_id
              LIMIT 1'
        );
    }

    /** The kit row's id, inserting it (INSERT IGNORE, read back by scope) on first write. 0 on failure. */
    private function ensureRow(int $k, int $p): int
    {
        $row = $this->kitRow($k, $p);
        if ($row === null) {
            $this->exec(
                'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_press_kit (kingdom_id, park_id, created_at, updated_at)
                 VALUES (:k, :p, NOW(), NOW())',
                ['k' => $k, 'p' => $p]
            );
            $row = $this->kitRow($k, $p);
        }
        return $row === null ? 0 : (int) $row['imp_press_kit_id'];
    }

    private static function confirmed(?array $row): bool
    {
        return $row !== null
            && (string) ($row['contact_confirmed_at'] ?? '') !== ''
            && (string) $row['contact_email'] !== '';
    }

    private function contactOut(?array $row): array
    {
        if ($row === null) {
            return ['Name' => '', 'Email' => '', 'Phone' => '', 'Reply' => '', 'Confirmed' => false, 'ConfirmedAt' => '',
                'ConfirmedByPersona' => '', 'Stale' => false, 'StaleReason' => ''];
        }
        $confirmed = self::confirmed($row);
        $reason = '';
        if ($confirmed && (int) $row['stale_officers'] === 1) {
            $reason = 'officers';
        } elseif ($confirmed && (int) $row['stale_age'] === 1) {
            $reason = 'age';
        }
        return [
            'Name' => (string) $row['contact_name'],
            'Email' => (string) $row['contact_email'],
            'Phone' => (string) $row['contact_phone'],
            'Reply' => (string) $row['contact_reply'],
            'Confirmed' => $confirmed,
            'ConfirmedAt' => $confirmed ? (string) $row['contact_confirmed_at'] : '',
            'ConfirmedByPersona' => $confirmed ? (string) $row['confirmed_persona'] : '',
            'Stale' => $reason !== '',
            'StaleReason' => $reason,
        ];
    }

    private static function contactFields(?array $row): array
    {
        return [
            'name' => $row === null ? '' : (string) $row['contact_name'],
            'email' => $row === null ? '' : (string) $row['contact_email'],
            'phone' => $row === null ? '' : (string) $row['contact_phone'],
            'reply' => $row === null ? '' : (string) $row['contact_reply'],
        ];
    }

    /** Refusal envelope, or null when the actor manages the (enabled) scope. */
    private function manageCheck(int $k, int $p): ?array
    {
        $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_MANAGE);
        return (int) $chk['Status'] === 0 ? null : ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
    }

    private function scopeExists(int $k, int $p): bool
    {
        if ($k === 0 && $p === 0) {
            return true;
        }
        if ($k < 0 || $p < 0) {
            return false;
        }
        $s = Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($k, $p));
        return $s !== null && (int) $s['kingdom_id'] === $k;
    }

    /** One line of plain text: non-scalars become '', control characters dropped, trimmed. */
    private static function clean($v): string
    {
        if (!is_scalar($v)) {
            return '';
        }
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $v));
    }
}
