<?php

require_once __DIR__ . '/imp_db.php';

/**
 * Press Use consent (docs/legal/amtgard-press-use-v1.md): permission for news
 * media to run a library photo in coverage of Amtgard. It is separate from the
 * Amtgard Media Release, versioned (VERSION) and withdrawable, and only the
 * photo's uploader gives or withdraws it: not managers, not ORK admins. No IMP
 * role is needed, so an uploader who lost their role can still withdraw.
 *
 * One row per photo in ork_imp_photo_press; no row means never given. A grant
 * stores VERSION; a withdrawal keeps the stored version with granted = 0, so
 * kits can say "The uploader withdrew press use on {date}". Nothing here ever
 * writes ork_imp_photo: release_version and credit_required stay immutable.
 * Withdrawal needs no other write, because every public read joins this table.
 */
class ImpPressConsent
{
    use ImpDb;

    public const VERSION = 'press-1.0';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * The consent as the actor sees it. CanSet: the actor is the uploader and
     * the photo is not removed. InKits: non-deleted press photo items naming it.
     *
     * @return array{Granted:bool, Version:string, ChangedAt:string, CanSet:bool, InKits:int}
     */
    public function state(int $photoId): array
    {
        $out = ['Granted' => false, 'Version' => '', 'ChangedAt' => '', 'CanSet' => false, 'InKits' => 0];
        $photo = $this->photo($photoId);
        if ($photo === null) {
            return $out;
        }
        $row = $this->consentRow($photoId);
        if ($row !== null) {
            $out['Granted'] = (int) $row['granted'] === 1;
            $out['Version'] = (string) $row['press_version'];
            $out['ChangedAt'] = (string) $row['changed_at'];
        }
        $out['CanSet'] = $this->isUploader($photo) && $photo['status'] !== 'removed';
        $n = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . "imp_press_item
              WHERE type = 'photo' AND imp_photo_id = :id AND status <> 'deleted'",
            ['id' => $photoId]
        );
        $out['InKits'] = $n === null ? 0 : (int) $n['n'];
        return $out;
    }

    /**
     * Grant ($on) or withdraw Press Use. Setting the state it already has is a
     * success that writes nothing; withdrawing consent never given writes no
     * row (no row reads "no consent", a granted = 0 row reads "withdrawn").
     *
     * @return array{Status:int, Error:string, Granted?:bool, Version?:string}
     */
    public function set(int $photoId, bool $on): array
    {
        $photo = $this->photo($photoId);
        if ($photo === null || $photo['status'] === 'removed') {
            return $this->fail('Unknown photo.');
        }
        if (!$this->isUploader($photo)) {
            return $this->denied('Only the person who uploaded this photo can change press use.');
        }

        $row = $this->consentRow($photoId);
        $prior = $row !== null && (int) $row['granted'] === 1;
        if ($row === null && !$on) {
            return $this->ok(['Granted' => false, 'Version' => '']);
        }
        if ($row !== null && $prior === $on && (!$on || $row['press_version'] === self::VERSION)) {
            return $this->ok(['Granted' => $on, 'Version' => (string) $row['press_version']]);
        }

        // A grant records the version in force; a withdrawal keeps the version that was granted.
        $version = $on ? self::VERSION : (string) $row['press_version'];
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_photo_press (imp_photo_id, press_version, granted, changed_by, changed_at)
             VALUES (:id, :ver, :granted, :uid, NOW())
             ON DUPLICATE KEY UPDATE press_version = VALUES(press_version), granted = VALUES(granted),
                                     changed_by = VALUES(changed_by), changed_at = VALUES(changed_at)',
            ['id' => $photoId, 'ver' => $version, 'granted' => $on ? 1 : 0, 'uid' => $this->actor]
        );
        if (!$ok) {
            return $this->fail('Press use could not be saved. Please try again.');
        }
        $this->audit(
            'pressUse',
            ['imp_photo_id' => $photoId, 'version' => $version],
            'imp_photo',
            $photoId,
            ['granted' => $prior ? 1 : 0],
            ['granted' => $on ? 1 : 0]
        );
        return $this->ok(['Granted' => $on, 'Version' => $version]);
    }

    /** True when the photo's Press Use row says granted (whatever the photo's status). */
    public function isGranted(int $photoId): bool
    {
        if ($photoId <= 0) {
            return false;
        }
        $row = $this->consentRow($photoId);
        return $row !== null && (int) $row['granted'] === 1;
    }

    /**
     * Press Use for many photos at once: every positive id asked for, in first-seen
     * order, mapped to whether it is granted.
     *
     * @param list<int|string> $photoIds
     * @return array<int, bool>
     */
    public function grantedMap(array $photoIds): array
    {
        $out = [];
        foreach ($photoIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $out[$id] = false;
            }
        }
        if ($out === []) {
            return [];
        }
        $rows = $this->rows(
            'SELECT imp_photo_id FROM ' . DB_PREFIX . 'imp_photo_press
              WHERE granted = 1 AND imp_photo_id IN (' . implode(',', array_keys($out)) . ')'
        );
        foreach ($rows as $r) {
            $out[(int) $r['imp_photo_id']] = true;
        }
        return $out;
    }

    /** @return array{uploader_id:int, status:string}|null */
    private function photo(int $photoId): ?array
    {
        if ($photoId <= 0) {
            return null;
        }
        $r = $this->row(
            'SELECT uploader_id, status FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = :id',
            ['id' => $photoId]
        );
        return $r === null ? null : ['uploader_id' => (int) $r['uploader_id'], 'status' => (string) $r['status']];
    }

    /** @return array<string, mixed>|null */
    private function consentRow(int $photoId): ?array
    {
        return $this->row(
            'SELECT press_version, granted, changed_at FROM ' . DB_PREFIX . 'imp_photo_press WHERE imp_photo_id = :id',
            ['id' => $photoId]
        );
    }

    private function isUploader(array $photo): bool
    {
        return $this->actor > 0 && $photo['uploader_id'] === $this->actor;
    }
}
