<?php

/**
 * Award photos: up to MAX_PER_TARGET photos (a scroll, a token, a moment from
 * court) attached to a recommendation or to a granted award.
 *
 * Reachable as Ork3::$Lib->awardphoto. Deliberately NOT in the orkservice/Json
 * whitelist: every public method trusts a $viewer the caller validated from a
 * session Token (never RequestedBy). The upload pipeline mirrors
 * Survey::imageAdd: is_uploaded_file (CLI escape for tests), size cap,
 * exif_imagetype JPEG/PNG sniff, getimagesize pixel guard, GD re-encode. On top
 * of that, a JPEG's EXIF orientation is applied (so a phone photo is upright
 * once the metadata is stripped) and a small rendition is written beside the
 * master.
 *
 * Envelope: ['Status' => 0|4|5, 'Error' => string, ...payload], the codes of
 * ServiceErrorIds (0 success, 4 invalid parameter, 5 no authorization).
 *
 * Read paths (forRecommendations, forAward) do NO authorization: callers filter
 * rows by what the viewer may see before they ask.
 *
 * The payload deliberately carries NO uploader id (a rec may be anonymous, and
 * rec lists are cached viewer-agnostically). Callers compute a per-viewer
 * ViewerCanDelete flag after any cache read via viewerDeletable().
 *
 * Note: photo files stay URL-reachable (token-protected file names) after their
 * recommendation is soft-deleted or hidden; only the rows' visibility changes.
 */
class AwardPhoto extends Ork3
{
    public const MAX_BYTES      = 2097152;  // 2 MB, on the compressed upload
    public const MAX_PIXELS     = 40000000; // 40 MP: GD needs ~4 bytes/pixel to decode
    public const MAX_EDGE       = 1600;     // longest edge of the stored master
    public const SMALL_EDGE     = 320;      // longest edge of the thumbnail rendition
    public const MAX_PER_TARGET = 4;
    public const CAPTION_MAX    = 140;

    public const STATUS_OK           = 0;
    public const STATUS_INVALID      = 4;
    public const STATUS_NO_AUTH      = 5;

    private const CSRF_KEY = 'award_photo_csrf';

    // -----------------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------------

    /** On-disk / public file name of the master: '000123-<token>.jpg'. PURE. */
    public static function fileName(array $row): string
    {
        return sprintf('%06d-%s.%s', (int) ($row['award_photo_id'] ?? 0), self::token($row), self::ext($row));
    }

    /** Name of the thumbnail rendition: '000123-<token>-s.jpg'. PURE. */
    public static function smallFileName(array $row): string
    {
        return sprintf('%06d-%s-s.%s', (int) ($row['award_photo_id'] ?? 0), self::token($row), self::ext($row));
    }

    /**
     * The shape handed to the UI for one photo row. SmallUrl falls back to the
     * master URL when no thumbnail was written (a master already small enough).
     * PURE (no disk access: smallFileName is always written when the master is
     * larger than SMALL_EDGE, and the master URL is a valid thumbnail otherwise).
     *
     * @return array{PhotoId:int,Url:string,SmallUrl:string,Width:int,Height:int,Caption:string}
     */
    public static function payload(array $row): array
    {
        $base  = defined('HTTP_AWARD_PHOTO') ? HTTP_AWARD_PHOTO : '';
        $w     = (int) ($row['width'] ?? 0);
        $h     = (int) ($row['height'] ?? 0);
        $small = self::smallSize($w, $h) !== null;

        return [
            'PhotoId'   => (int) ($row['award_photo_id'] ?? 0),
            'Url'       => $base . self::fileName($row),
            'SmallUrl'  => $base . ($small ? self::smallFileName($row) : self::fileName($row)),
            'Width'     => $w,
            'Height'    => $h,
            'Caption'   => (string) ($row['caption'] ?? ''),
        ];
    }

    /**
     * EXIF Orientation (1-8) to the correction that makes the pixels upright:
     * [clockwise rotation in degrees (0/90/180/270), flip ('' | 'h' | 'v')].
     * Apply the flip first, then the rotation. Unknown values mean "leave it".
     * PURE.
     *
     * @return array{0:int,1:string}
     */
    public static function orientationTransform(int $exif): array
    {
        switch ($exif) {
            case 2:
                return [0, 'h'];
            case 3:
                return [180, ''];
            case 4:
                return [0, 'v'];
            case 5:
                return [90, 'v'];   // transpose
            case 6:
                return [90, ''];
            case 7:
                return [90, 'h'];   // transverse
            case 8:
                return [270, ''];
            default:
                return [0, ''];
        }
    }

    /** Trim, drop control characters, collapse to one line, cap at CAPTION_MAX characters. PURE. */
    public static function cleanCaption(string $caption): string
    {
        // Scrub invalid UTF-8 first so the /u pattern below cannot fail.
        $caption = mb_convert_encoding($caption, 'UTF-8', 'UTF-8');
        $caption = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $caption));

        return trim(mb_substr($caption, 0, self::CAPTION_MAX, 'UTF-8'));
    }

    /**
     * Pixel size of the thumbnail for a $width x $height master, or null when the
     * master already fits SMALL_EDGE (no second file is written). PURE.
     *
     * @return array{width:int,height:int}|null
     */
    public static function smallSize(int $width, int $height): ?array
    {
        $longest = max($width, $height);
        if ($width <= 0 || $height <= 0 || $longest <= self::SMALL_EDGE) {
            return null;
        }
        $scale = self::SMALL_EDGE / $longest;

        return [
            'width'  => max(1, (int) round($width * $scale)),
            'height' => max(1, (int) round($height * $scale)),
        ];
    }

    /** Mint the session's award-photo CSRF token once, then keep returning it. */
    public static function csrfToken(object $session): string
    {
        $token = $session->{self::CSRF_KEY};
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $session->{self::CSRF_KEY} = $token;
        }

        return $token;
    }

    /** True when $presented matches the session token. Never mints one. */
    public static function csrfValid(object $session, $presented): bool
    {
        $token = $session->{self::CSRF_KEY};

        return is_string($token) && strlen($token) === 64
            && is_string($presented) && hash_equals($token, $presented);
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    public function addToRecommendation(int $viewer, int $recId, string $tmp, string $caption): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to add a photo.');
        }
        $vis = Ork3::$Lib->recommendationvisibility;
        $rec = $vis->loadRec($recId);
        if ($rec === null || $rec['Deleted'] || !$vis->canSee($viewer, $rec)) {
            return $this->invalid('Recommendation not found.');
        }
        if ($rec['MundaneId'] <= 0) {
            return $this->invalid('Photos can only be added to a recommendation for a player.');
        }
        if ($rec['RecommendedById'] !== $viewer) {
            return $this->denied('Only the author of a recommendation can add photos to it.');
        }
        $result = $this->store($viewer, 'rec', (int) $rec['RecommendationsId'], $tmp, $caption);
        if ($result['Status'] === self::STATUS_OK) {
            $this->bustCaches((int) $rec['MundaneId']);
        }

        return $result;
    }

    public function addToAward(int $viewer, int $awardsId, string $tmp, string $caption): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to add a photo.');
        }
        $award = $this->loadAward($awardsId);
        if ($award === null) {
            return $this->invalid('Award not found.');
        }
        if (Legend::blocksEdit($viewer, $award['MundaneId'])) {
            return $this->denied(Legend::REFUSED);
        }
        if (!$this->mayManageAward($viewer, $award)) {
            return $this->denied('You cannot add photos to this award.');
        }

        return $this->store($viewer, 'award', $award['AwardsId'], $tmp, $caption);
    }

    public function delete(int $viewer, int $photoId): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to remove a photo.');
        }
        $row = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'award_photo WHERE award_photo_id = ' . (int) $photoId);
        if ($row === null) {
            return $this->invalid('Photo not found.');
        }
        $isUploader = (int) $row['created_by'] === $viewer;
        $bustFor    = 0;

        if ((int) $row['recommendations_id'] > 0) {
            $vis = Ork3::$Lib->recommendationvisibility;
            $rec = $vis->loadRec((int) $row['recommendations_id']);
            // A rec the viewer cannot see does not exist as far as they know.
            if ($rec === null || !$vis->canSee($viewer, $rec)) {
                return $this->invalid('Photo not found.');
            }
            if (Legend::blocksEdit($viewer, (int) $rec['MundaneId'])) {
                return $this->denied(Legend::REFUSED);
            }
            if (!$isUploader && !$this->isAdmin($viewer)
                && !$this->hasParkAuthority($viewer, (int) $rec['ParkId'])) {
                return $this->denied('You cannot remove this photo.');
            }
            $bustFor = (int) $rec['MundaneId'];
        } else {
            $award = $this->loadAward((int) $row['awards_id'], true);
            if ($award === null) {
                return $this->invalid('Photo not found.');
            }
            if (Legend::blocksEdit($viewer, $award['MundaneId'])) {
                return $this->denied(Legend::REFUSED);
            }
            if (!$isUploader && !$this->isAdmin($viewer)
                && !$this->hasParkAuthority($viewer, $award['ParkId'])) {
                return $this->denied('You cannot remove this photo.');
            }
        }

        $this->removeRows([$row]);
        if ($bustFor > 0) {
            $this->bustCaches($bustFor);
        }

        return $this->ok(['Photo' => self::payload($row)]);
    }

    /**
     * Per-viewer delete flag for already-loaded photo payloads: PhotoId => bool.
     * True for everything when $manager (the caller's admin / park-authority
     * verdict), else only for photos $viewer uploaded. The uploader id never
     * leaves this method.
     *
     * @param int[] $photoIds
     * @return array<int, bool>
     */
    public function viewerDeletable(int $viewer, array $photoIds, bool $manager): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $photoIds), function ($i) {
            return $i > 0;
        })));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $viewer > 0 && $manager;
        }
        if ($viewer <= 0 || $manager || !$ids) {
            return $out;
        }
        foreach ($this->fetchAll(
            'SELECT award_photo_id FROM ' . DB_PREFIX . 'award_photo
              WHERE created_by = ' . $viewer . ' AND award_photo_id IN (' . implode(',', $ids) . ')'
        ) as $row) {
            $out[(int) $row['award_photo_id']] = true;
        }

        return $out;
    }

    /**
     * Unlink the files and delete the rows of every photo on one target. No
     * authorization: for cascades (Player::RemoveAward). Returns rows removed.
     *
     * @param string $kind 'rec' | 'award'
     */
    public function deleteFor(string $kind, int $id): int
    {
        $col = $this->targetColumn($kind);
        if ($col === null || $id <= 0) {
            return 0;
        }
        $rows = $this->fetchAll('SELECT * FROM ' . DB_PREFIX . 'award_photo WHERE ' . $col . ' = ' . $id);

        return $this->removeRows($rows);
    }

    // -----------------------------------------------------------------------
    // Reads (no authorization: callers filter)
    // -----------------------------------------------------------------------

    /**
     * @param int[] $recIds
     * @return array<int, list<array>> recommendations_id => payloads, oldest first
     */
    public function forRecommendations(array $recIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $recIds), function ($i) {
            return $i > 0;
        })));
        if (empty($ids)) {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT * FROM ' . DB_PREFIX . 'award_photo WHERE recommendations_id IN (' . implode(',', $ids) . ')
              ORDER BY award_photo_id'
        ) as $row) {
            $out[(int) $row['recommendations_id']][] = self::payload($row);
        }

        return $out;
    }

    /** @return list<array> payloads, oldest first */
    public function forAward(int $awardsId): array
    {
        if ($awardsId <= 0) {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT * FROM ' . DB_PREFIX . 'award_photo WHERE awards_id = ' . $awardsId . ' ORDER BY award_photo_id'
        ) as $row) {
            $out[] = self::payload($row);
        }

        return $out;
    }

    // -----------------------------------------------------------------------
    // Upload pipeline
    // -----------------------------------------------------------------------

    /**
     * Validate, re-encode and store one upload against an already-authorized
     * target. $kind is 'rec' | 'award'.
     */
    private function store(int $viewer, string $kind, int $targetId, string $tmpPath, string $caption): array
    {
        $col = $this->targetColumn($kind);
        if ($col === null || $targetId <= 0) {
            return $this->invalid('Photo not found.');
        }
        // is_uploaded_file is the real guard; the CLI escape hatch exists only so
        // the domain can be exercised from tests (no uploads there).
        if ($tmpPath === '' || !is_readable($tmpPath) || (!is_uploaded_file($tmpPath) && PHP_SAPI !== 'cli')) {
            return $this->invalid('No file was uploaded.');
        }
        $size = @filesize($tmpPath);
        if ($size === false || $size <= 0) {
            return $this->invalid('No file was uploaded.');
        }
        if ($size > self::MAX_BYTES) {
            return $this->invalid('That image is too large (max 2 MB).');
        }
        $detected = @exif_imagetype($tmpPath);
        if ($detected !== IMAGETYPE_JPEG && $detected !== IMAGETYPE_PNG) {
            return $this->invalid('Only JPEG and PNG images are supported.');
        }
        $info = @getimagesize($tmpPath);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return $this->invalid('That image could not be read.');
        }
        if (((int) $info[0] * (int) $info[1]) > self::MAX_PIXELS) {
            return $this->invalid('That image has too many pixels (max '
                . (int) (self::MAX_PIXELS / 1000000) . ' megapixels).');
        }
        $img = ($detected === IMAGETYPE_PNG) ? @imagecreatefrompng($tmpPath) : @imagecreatefromjpeg($tmpPath);
        if (!$img) {
            return $this->invalid('That image could not be read.');
        }
        // Clamp first so the rotate/flip works on at most MAX_EDGE pixels, not the
        // full decoded master. Orientation never changes the longest edge.
        $img = $this->clampEdge($img);
        if ($detected === IMAGETYPE_JPEG) {
            $img = $this->applyExifOrientation($img, $tmpPath);
        }
        $width  = imagesx($img);
        $height = imagesy($img);

        // PNG is kept only when it really carries transparency; otherwise JPEG is
        // a fraction of the size for a photograph.
        $isPng = $detected === IMAGETYPE_PNG && $this->hasAlpha($img);
        $ext   = $isPng ? 'png' : 'jpg';
        if (!$isPng) {
            $img = $this->flattenOnWhite($img);
        }

        // Serialize count+insert per target so concurrent uploads cannot exceed the cap.
        $lock = 'award_photo:' . $col . ':' . $targetId;
        if (!$this->acquireLock($lock)) {
            imagedestroy($img);
            return $this->invalid('Could not save the photo. Please try again.');
        }
        try {
            return $this->insertLocked($viewer, $col, $targetId, $caption, $img, $ext, $width, $height);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /** Count check + insert + file writes + commit. Caller holds the target lock; consumes $img. */
    private function insertLocked(int $viewer, string $col, int $targetId, string $caption, $img, string $ext, int $width, int $height): array
    {
        if ($this->countFor($col, $targetId) >= self::MAX_PER_TARGET) {
            imagedestroy($img);
            return $this->invalid('That already has ' . self::MAX_PER_TARGET . ' photos. Remove one to add another.');
        }
        $token = bin2hex(random_bytes(8));
        $ok    = $this->exec('START TRANSACTION') && $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'award_photo
                (' . $col . ', ext, token, width, height, caption, created_by, created_at)
             VALUES (' . $targetId . ', \'' . $ext . '\', \'' . $token . '\', ' . (int) $width . ', ' . (int) $height . ',
                     \'' . $this->esc(self::cleanCaption($caption)) . '\', ' . $viewer . ', \'' . date('Y-m-d H:i:s') . '\')'
        );
        $photoId = $ok ? $this->lastInsertId() : 0;
        if ($photoId <= 0) {
            imagedestroy($img);
            $this->exec('ROLLBACK');
            return $this->invalid('Could not save the photo.');
        }

        $this->ensureDir();
        $row   = ['award_photo_id' => $photoId, 'ext' => $ext, 'token' => $token];
        $path  = DIR_AWARD_PHOTO . self::fileName($row);
        $spath = DIR_AWARD_PHOTO . self::smallFileName($row);
        $written = $this->writeImage($img, $path, $ext, 85);
        $smallOk = true;
        if ($written) {
            $smallSize = self::smallSize($width, $height);
            if ($smallSize !== null) {
                $small   = @imagescale($img, $smallSize['width'], $smallSize['height']);
                $smallOk = $small ? $this->writeImage($small, $spath, $ext, 82) : false;
                if ($small) {
                    imagedestroy($small);
                }
            }
        }
        imagedestroy($img);
        if (!$written || !$smallOk || !$this->exec('COMMIT')) {
            @unlink($path);
            @unlink($spath);
            $this->exec('ROLLBACK');
            return $this->invalid('Could not write the photo.');
        }

        $saved = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'award_photo WHERE award_photo_id = ' . $photoId);

        return $this->ok(['Photo' => self::payload($saved ?? $row + [
            'width' => $width, 'height' => $height, 'caption' => self::cleanCaption($caption), 'created_by' => $viewer,
        ])]);
    }

    /** Rotate/flip a JPEG upright from its EXIF Orientation. Returns the (possibly new) image. */
    private function applyExifOrientation($img, string $path)
    {
        if (!function_exists('exif_read_data') || !function_exists('imagerotate') || !function_exists('imageflip')) {
            return $img;
        }
        $exif = @exif_read_data($path);
        $o    = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        list($deg, $flip) = self::orientationTransform($o);
        if ($flip === 'h') {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        } elseif ($flip === 'v') {
            imageflip($img, IMG_FLIP_VERTICAL);
        }
        if ($deg !== 0) {
            // imagerotate turns counter-clockwise.
            $rot = @imagerotate($img, 360 - $deg, 0);
            if ($rot) {
                imagedestroy($img);
                $img = $rot;
            }
        }

        return $img;
    }

    private function clampEdge($img)
    {
        $width   = imagesx($img);
        $height  = imagesy($img);
        $longest = max($width, $height);
        if ($longest > self::MAX_EDGE) {
            $scale  = self::MAX_EDGE / $longest;
            $target = @imagescale($img, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            if ($target) {
                imagedestroy($img);
                return $target;
            }
        }

        return $img;
    }

    /** True when any sampled pixel of a truecolor/palette image is not fully opaque. */
    private function hasAlpha($img): bool
    {
        if (!imageistruecolor($img)) {
            return imagecolortransparent($img) >= 0;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $stepX = max(1, (int) floor($w / 64));
        $stepY = max(1, (int) floor($h / 64));
        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Paint a (possibly transparent) image onto white so JPEG output has no black fringe. */
    private function flattenOnWhite($img)
    {
        $w   = imagesx($img);
        $h   = imagesy($img);
        $out = imagecreatetruecolor($w, $h);
        if (!$out) {
            return $img;
        }
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $img, 0, 0, 0, 0, $w, $h);
        imagedestroy($img);

        return $out;
    }

    private function writeImage($img, string $path, string $ext, int $jpegQuality): bool
    {
        if ($ext === 'png') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            return (bool) @imagepng($img, $path, 6);
        }

        return (bool) @imagejpeg($img, $path, $jpegQuality);
    }

    // -----------------------------------------------------------------------
    // Authorization helpers
    // -----------------------------------------------------------------------

    /**
     * @return array{AwardsId:int,MundaneId:int,ParkId:int}|null
     *         null when missing, or revoked (unless $allowRevoked, for cleanup deletes).
     */
    private function loadAward(int $awardsId, bool $allowRevoked = false): ?array
    {
        if ($awardsId <= 0) {
            return null;
        }
        $row = $this->fetchRow(
            'SELECT aw.awards_id, aw.mundane_id, aw.revoked, IFNULL(m.park_id, 0) AS park_id
               FROM ' . DB_PREFIX . 'awards aw
               LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = aw.mundane_id
              WHERE aw.awards_id = ' . $awardsId . ' LIMIT 1'
        );
        if ($row === null || (int) $row['mundane_id'] <= 0 || (!$allowRevoked && (int) $row['revoked'] !== 0)) {
            return null;
        }

        return [
            'AwardsId'  => (int) $row['awards_id'],
            'MundaneId' => (int) $row['mundane_id'],
            'ParkId'    => (int) $row['park_id'],
        ];
    }

    /** The UpdateAward rule: the recipient, or park AUTH_CREATE over the recipient's park. */
    private function mayManageAward(int $viewer, array $award): bool
    {
        return $viewer === $award['MundaneId'] || $this->hasParkAuthority($viewer, $award['ParkId']);
    }

    private function hasParkAuthority(int $viewer, int $parkId): bool
    {
        return $parkId > 0
            && (bool) Ork3::$Lib->authorization->HasAuthority($viewer, AUTH_PARK, $parkId, AUTH_CREATE);
    }

    private function isAdmin(int $viewer): bool
    {
        return (bool) Ork3::$Lib->authorization->HasAuthority($viewer, AUTH_ADMIN, 0, AUTH_EDIT);
    }

    /** Recommendation lists are cached per recipient; drop them after a photo change. */
    private function bustCaches(int $mundaneId): void
    {
        if ($mundaneId > 0 && method_exists(Ork3::$Lib->player, 'bustRecommendationCaches')) {
            Ork3::$Lib->player->bustRecommendationCaches($mundaneId);
        }
    }

    // -----------------------------------------------------------------------
    // Plumbing
    // -----------------------------------------------------------------------

    private function targetColumn(string $kind): ?string
    {
        if ($kind === 'rec') {
            return 'recommendations_id';
        }

        return $kind === 'award' ? 'awards_id' : null;
    }

    private function acquireLock(string $name): bool
    {
        $r = $this->fetchRow('SELECT GET_LOCK(\'' . $this->esc($name) . '\', 5) AS got');

        return $r !== null && (int) $r['got'] === 1;
    }

    private function releaseLock(string $name): void
    {
        $this->fetchRow('SELECT RELEASE_LOCK(\'' . $this->esc($name) . '\') AS rel');
    }

    private function countFor(string $col, int $id): int
    {
        $r = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'award_photo WHERE ' . $col . ' = ' . $id);

        return $r === null ? 0 : (int) $r['n'];
    }

    /**
     * Unlink the files of these rows and delete the rows.
     *
     * @param list<array> $rows
     */
    private function removeRows(array $rows): int
    {
        $n = 0;
        foreach ($rows as $row) {
            @unlink(DIR_AWARD_PHOTO . self::fileName($row));
            @unlink(DIR_AWARD_PHOTO . self::smallFileName($row));
            if ($this->exec('DELETE FROM ' . DB_PREFIX . 'award_photo WHERE award_photo_id = ' . (int) $row['award_photo_id'])) {
                $n++;
            }
        }

        return $n;
    }

    private static function token(array $row): string
    {
        $t = strtolower((string) ($row['token'] ?? ''));

        return preg_match('/^[0-9a-f]{16}$/', $t) ? $t : str_repeat('0', 16);
    }

    private static function ext(array $row): string
    {
        return strtolower((string) ($row['ext'] ?? '')) === 'png' ? 'png' : 'jpg';
    }

    private function ensureDir(): void
    {
        if (!is_dir(DIR_AWARD_PHOTO)) {
            @mkdir(DIR_AWARD_PHOTO, 0775, true);
        }
    }

    private function fetchAll(string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
        }

        return $out;
    }

    private function fetchRow(string $sql): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs && $rs->Next()) {
            return $rs->CurrentFieldSet();
        }

        return null;
    }

    /** One write; false when the statement really failed. Transactions are depth-counted (see Survey::exec). */
    private function exec(string $sql): bool
    {
        $this->db->Clear();
        if (method_exists($this->db, 'BeginTrans')) {
            switch ($sql) {
                case 'START TRANSACTION':
                    if ($this->db->BeginTrans() && $this->db->InTrans()) {
                        return true;
                    }
                    $this->db->RollbackTrans();
                    return false;
                case 'COMMIT':
                    return (bool) $this->db->CommitTrans();
                case 'ROLLBACK':
                    return $this->db->RollbackTrans() || !$this->db->InTrans() || (bool) $this->db->ExecuteChecked('ROLLBACK');
            }
        }
        if (method_exists($this->db, 'ExecuteChecked')) {
            return (bool) $this->db->ExecuteChecked($sql);
        }
        $this->db->Execute($sql);

        return true;
    }

    private function lastInsertId(): int
    {
        $r = $this->fetchRow('SELECT LAST_INSERT_ID() AS new_id');

        return $r === null ? 0 : (int) $r['new_id'];
    }

    private function esc($v): string
    {
        return mysql_real_escape_string((string) $v);
    }

    /** @param array<string, mixed> $payload */
    private function ok(array $payload = []): array
    {
        return ['Status' => self::STATUS_OK, 'Error' => ''] + $payload;
    }

    private function invalid(string $error): array
    {
        return ['Status' => self::STATUS_INVALID, 'Error' => $error];
    }

    private function denied(string $error): array
    {
        return ['Status' => self::STATUS_NO_AUTH, 'Error' => $error];
    }
}
