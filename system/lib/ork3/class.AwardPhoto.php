<?php

/**
 * Award photos: up to MAX_PER_TARGET photos (a scroll, a token, a moment from
 * court) attached to a recommendation or to a granted award, and up to
 * MAX_PER_PORTFOLIO an artisan uploads straight to their own Artisan Portfolio.
 * Each photo names up to MAX_ARTISANS artisans who made the thing shown.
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
 * This class holds the ONLY copy of the photo authorization rules. Report and
 * AwardProvenance ask it (canAddToRecommendation, canAddToAward, markDeletable)
 * rather than re-deriving them:
 *
 *   add to a rec      its author, while the rec is live and visible to them
 *   add to an award   the recipient, or park AUTH_CREATE over the recipient's
 *                     park; refused when Legend::blocksEdit
 *   delete from rec   the uploader always; park AUTH_CREATE / ORK admin unless
 *                     Legend::blocksEdit
 *   delete from award the uploader, the recipient, park AUTH_CREATE or ORK
 *                     admin; Legend::blocksEdit refuses them all
 *   add to portfolio  the owner only; refused when Legend::blocksEdit
 *   delete from       the owner, park AUTH_CREATE over the owner's park or ORK
 *   portfolio         admin; Legend::blocksEdit refuses them all
 *   edit a photo's    whoever may delete the photo. A tag someone declined is
 *   artisan tags      skipped unless the actor IS that person. The portfolio
 *                     owner is always tagged on their own upload
 *   remove your own   the tagged artisan, if they can see the photo (it is
 *   tag               portfolio-visible, on an award, or on a rec they canSee);
 *                     not on their own portfolio upload (delete the photo)
 *
 * A photo on a rec the viewer cannot see reads as "Photo not found.".
 *
 * Data access lives in AwardPhotoStore (photos) and ArtisanTagStore (tags);
 * nothing here queries the database.
 *
 * Read paths (forRecommendations, forAward, countsForAwards) do NO
 * authorization: callers filter rows by what the viewer may see before they ask.
 *
 * The payload deliberately carries NO uploader id (a rec may be anonymous, and
 * rec lists are cached viewer-agnostically). Callers compute the per-viewer
 * ViewerCanDelete (which also means "may edit tags") and ViewerIsArtisan flags
 * after any cache read via markDeletable().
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
    public const MAX_PER_PORTFOLIO = 200; // direct uploads per owner
    public const MAX_ARTISANS      = 6;   // tags per photo

    public const STATUS_OK           = 0;
    public const STATUS_INVALID      = 4;
    public const STATUS_NO_AUTH      = 5;

    private const CSRF_KEY = 'award_photo_csrf';

    /** @var array<int, bool> per-request memo of isAdmin() */
    private array $adminMemo = [];

    /** @var array<string, bool> per-request memo of hasParkAuthority(), "viewer:park" */
    private array $parkMemo = [];

    /** @var array<int, array<int, bool>> per-request memo: viewer => photo id => uploaded by them */
    private array $uploadMemo = [];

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
     * Artisans is empty here: withArtisans() fills it, for many photos at once.
     *
     * @return array{PhotoId:int,Url:string,SmallUrl:string,Width:int,Height:int,Caption:string,Artisans:list<array>}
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
            'Artisans'  => [],
        ];
    }

    /**
     * A comma list of player ids as unique positive ints, in order; null when
     * any entry is not one. '' is the empty set. PURE.
     *
     * @return list<int>|null
     */
    public static function parseIds(string $list): ?array
    {
        $ids = [];
        foreach (explode(',', $list) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!ctype_digit($part) || (int) $part <= 0) {
                return null;
            }
            $ids[(int) $part] = (int) $part;
        }

        return array_values($ids);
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

    /**
     * $artisans on the three add methods: a comma list of ids, or null when the
     * request named none, in which case the defaults apply (rec: the recipient;
     * award: the court record's artisans; portfolio: the owner).
     */
    public function addToRecommendation(int $viewer, int $recId, string $tmp, string $caption, ?string $artisans = null): array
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
        if (!$this->isRecAuthor($viewer, (int) $rec['RecommendedById'])) {
            return $this->denied('Only the author of a recommendation can add photos to it.');
        }
        $tags = $artisans === null
            ? $this->knownArtisans([(int) $rec['MundaneId']])
            : $this->requestedArtisans($artisans);
        if (is_string($tags)) {
            return $this->invalid($tags);
        }
        $result = $this->store($viewer, 'rec', (int) $rec['RecommendationsId'], $tmp, $caption, $tags, 0, (int) $rec['MundaneId'], (int) $rec['ParkId']);
        if ($result['Status'] === self::STATUS_OK) {
            $this->bustCaches((int) $rec['MundaneId']);
        }

        return $result;
    }

    public function addToAward(int $viewer, int $awardsId, string $tmp, string $caption, ?string $artisans = null): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to add a photo.');
        }
        $award = $this->photos()->awardTarget($awardsId);
        if ($award === null) {
            return $this->invalid('Award not found.');
        }
        if (Legend::blocksEdit($viewer, $award['MundaneId'])) {
            return $this->denied(Legend::REFUSED);
        }
        if (!$this->mayManageAward($viewer, $award['MundaneId'], $award['ParkId'])) {
            return $this->denied('You cannot add photos to this award.');
        }
        $tags = $artisans === null
            ? $this->knownArtisans(array_column(Ork3::$Lib->awardprovenance->courtArtisans($award['AwardsId']), 'MundaneId'))
            : $this->requestedArtisans($artisans);
        if (is_string($tags)) {
            return $this->invalid($tags);
        }

        return $this->store($viewer, 'award', $award['AwardsId'], $tmp, $caption, $tags, 0, $award['MundaneId'], $award['ParkId']);
    }

    /** A direct upload to the viewer's own Artisan Portfolio. $madeForId 0 = nobody named. */
    public function addToPortfolio(int $viewer, string $tmp, string $caption, ?string $artisans = null, int $madeForId = 0): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to add a photo.');
        }
        $owner = $this->photos()->portfolioTarget($viewer);
        if ($owner === null) {
            return $this->invalid('Player not found.');
        }
        if (Legend::blocksEdit($viewer, $viewer)) {
            return $this->denied(Legend::REFUSED);
        }
        $tags = $artisans === null ? [$viewer] : $this->requestedArtisans($artisans, $viewer);
        if (is_string($tags)) {
            return $this->invalid($tags);
        }
        if ($madeForId < 0 || ($madeForId > 0 && !$this->tags()->personas([$madeForId]))) {
            return $this->invalid('That "made for" player was not found.');
        }

        return $this->store($viewer, 'portfolio', $viewer, $tmp, $caption, $tags, $madeForId, $viewer, $owner['ParkId']);
    }

    public function delete(int $viewer, int $photoId): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to remove a photo.');
        }
        $row    = $this->photos()->find($photoId);
        $target = $row === null ? null : $this->targetOf($viewer, $row);
        if ($target === null) {
            return $this->invalid('Photo not found.');
        }
        if (!$this->mayDeleteRow($viewer, $row, $target)) {
            return $this->denied(Legend::blocksEdit($viewer, $target['RecipientId']) ? Legend::REFUSED : 'You cannot remove this photo.');
        }

        $gone = $this->withArtisans([self::payload($row)])[0];
        $this->removeRows([$row]);
        $this->bustCaches($target['BustFor']);

        return $this->ok(['Photo' => $gone]);
    }

    /** Replace the set of artisans tagged on a photo with $artisans (comma list). */
    public function setArtisans(int $viewer, int $photoId, string $artisans): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to edit tags.');
        }
        $row    = $this->photos()->find($photoId);
        $target = $row === null ? null : $this->targetOf($viewer, $row);
        if ($target === null) {
            return $this->invalid('Photo not found.');
        }
        if (!$this->mayDeleteRow($viewer, $row, $target)) {
            return $this->denied(Legend::blocksEdit($viewer, $target['RecipientId']) ? Legend::REFUSED : 'You cannot edit the tags on this photo.');
        }
        $owner = $target['Kind'] === AwardPhotoStore::KIND_PORTFOLIO ? $target['RecipientId'] : 0;
        $ids   = $this->requestedArtisans($artisans, $owner);
        if (is_string($ids)) {
            return $this->invalid($ids);
        }

        $store    = $this->photos();
        $targetId = (int) $row[AwardPhotoStore::column($target['Kind'])];
        if (!$store->lock($target['Kind'], $targetId)) {
            return $this->invalid('Could not save the tags. Please try again.');
        }
        try {
            if (!$store->begin() || !$this->writeTagSet($viewer, $photoId, $ids) || !$store->commit()) {
                $store->rollback();
                return $this->invalid('Could not save the tags. Please try again.');
            }
        } finally {
            $store->unlock($target['Kind'], $targetId);
        }
        $this->bustCaches($target['BustFor']);

        return $this->ok(['Photo' => $this->replyPayload($viewer, $row, $target['Kind'], $target['RecipientId'], $target['ParkId'])]);
    }

    /** The viewer removes their own tag; it stays declined so nobody can put it back. */
    public function untagMe(int $viewer, int $photoId): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to remove a tag.');
        }
        $row = $this->photos()->find($photoId);
        if ($row === null) {
            return $this->invalid('Photo not found.');
        }
        $recipientId = 0;
        $visible     = (int) $row['awards_id'] > 0 || $this->tags()->isPortfolioVisible($photoId);
        if ((int) $row['recommendations_id'] > 0) {
            $vis = Ork3::$Lib->recommendationvisibility;
            $rec = $vis->loadRec((int) $row['recommendations_id']);
            $recipientId = (int) ($rec['MundaneId'] ?? 0);
            $visible     = $visible || ($rec !== null && $vis->canSee($viewer, $rec));
        }
        if (!$visible) {
            return $this->invalid('Photo not found.');
        }
        $tags = $this->tags()->rowsFor($photoId);
        if (!isset($tags[$viewer])) {
            return $this->invalid('You are not tagged in this photo.');
        }
        if ((int) $row['portfolio_mundane_id'] === $viewer) {
            return $this->invalid('This is your own portfolio photo. Delete it instead.');
        }
        if (!$this->tags()->decline($photoId, $viewer)) {
            return $this->invalid('Could not remove the tag. Please try again.');
        }
        $this->bustCaches($recipientId);

        return $this->ok();
    }

    // -----------------------------------------------------------------------
    // Authorization questions (for read paths; the writes above use the same rules)
    // -----------------------------------------------------------------------

    /** May $viewer add a photo to a rec by $authorId that holds $count photos? No queries. */
    public function canAddToRecommendation(int $viewer, int $authorId, bool $dismissed, int $count): bool
    {
        return !$dismissed && $count < self::MAX_PER_TARGET && $this->isRecAuthor($viewer, $authorId);
    }

    /** May $viewer add a photo to a live award of $recipientId that holds $count photos? */
    public function canAddToAward(int $viewer, int $recipientId, int $parkId, int $count): bool
    {
        return $viewer > 0 && $count < self::MAX_PER_TARGET
            && !Legend::blocksEdit($viewer, $recipientId)
            && $this->mayManageAward($viewer, $recipientId, $parkId);
    }

    /**
     * Set the per-viewer flags on the photo payloads of ONE target:
     * ViewerCanDelete (the rule delete() and setArtisans() apply) and
     * ViewerIsArtisan. The caller has already dropped recs $viewer cannot see,
     * or passes $viewer 0 for them. No queries when $photos is empty; the
     * uploader id never leaves this class. $recipientId is the portfolio owner
     * for kind 'portfolio'.
     *
     * @param string $kind 'rec' | 'award' | 'portfolio'
     * @param list<array> $photos
     * @return list<array>
     */
    public function markDeletable(int $viewer, string $kind, int $recipientId, int $parkId, array $photos): array
    {
        if (!$photos) {
            return $photos;
        }
        // Allowed whoever uploaded it? If not, would being the uploader be enough?
        $all  = $viewer > 0 && $this->mayDelete($viewer, $kind, $recipientId, $parkId, false);
        $mine = !$all && $viewer > 0 && $this->mayDelete($viewer, $kind, $recipientId, $parkId, true);
        if ($mine) {
            $this->primeUploads($viewer, array_column($photos, 'PhotoId'));
        }
        foreach ($photos as &$photo) {
            $photo['ViewerCanDelete'] = $all || ($mine && !empty($this->uploadMemo[$viewer][(int) $photo['PhotoId']]));
            // A list cached before artisans rode along has no key.
            $photo['Artisans'] ??= [];
            $photo['ViewerIsArtisan'] = $viewer > 0
                && in_array($viewer, array_map('intval', array_column($photo['Artisans'], 'MundaneId')), true);
        }
        unset($photo);

        return $photos;
    }

    /**
     * Resolve "did $viewer upload these?" in one query ahead of many
     * markDeletable() calls (a long recommendation list).
     *
     * @param int[] $photoIds
     */
    public function primeUploads(int $viewer, array $photoIds): void
    {
        if ($viewer <= 0) {
            return;
        }
        $unknown = [];
        foreach ($photoIds as $id) {
            $id = (int) $id;
            if ($id > 0 && !isset($this->uploadMemo[$viewer][$id])) {
                $unknown[$id] = $id;
            }
        }
        if (!$unknown) {
            return;
        }
        $theirs = array_flip($this->photos()->idsUploadedBy($viewer, array_values($unknown)));
        foreach ($unknown as $id) {
            $this->uploadMemo[$viewer][$id] = isset($theirs[$id]);
        }
    }

    /**
     * Re-home uploads, portfolios, "made for" and artisan tags when one player
     * is merged into another (Player::MergePlayer).
     */
    public function mergePlayer(int $from, int $to): bool
    {
        if ($from <= 0 || $to <= 0 || $from === $to) {
            return false;
        }
        $this->uploadMemo = [];
        $cached = $this->tags()->recRecipientsTagging($from);
        $moved  = $this->photos()->reassignPlayer($from, $to);
        $tagged = $this->tags()->mergePlayer($from, $to);
        foreach ($cached as $recipientId) {
            $this->bustCaches($recipientId);
        }

        return $moved && $tagged;
    }

    /**
     * Unlink the files and delete the rows of every photo on one target. No
     * authorization: for cascades (Player::RemoveAward). Returns rows removed.
     *
     * @param string $kind 'rec' | 'award' | 'portfolio'
     */
    public function deleteFor(string $kind, int $id): int
    {
        if (!AwardPhotoStore::hasKind($kind) || $id <= 0) {
            return 0;
        }

        return $this->removeRows($this->photos()->forTarget($kind, $id));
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
        $rows = $this->photos()->forRecs($recIds);
        $out  = [];
        foreach ($this->withArtisans(array_map([self::class, 'payload'], $rows)) as $i => $photo) {
            $out[(int) $rows[$i]['recommendations_id']][] = $photo;
        }

        return $out;
    }

    /** @return list<array> payloads, oldest first */
    public function forAward(int $awardsId): array
    {
        if ($awardsId <= 0) {
            return [];
        }

        return $this->withArtisans(array_map([self::class, 'payload'], $this->photos()->forAward($awardsId)));
    }

    /**
     * Fill Artisans on many payloads with one query.
     *
     * @param list<array> $photos
     * @return list<array>
     */
    public function withArtisans(array $photos): array
    {
        if (!$photos) {
            return $photos;
        }
        $byPhoto = $this->tags()->tagsFor(array_column($photos, 'PhotoId'));
        foreach ($photos as &$photo) {
            $photo['Artisans'] = $byPhoto[(int) $photo['PhotoId']] ?? [];
        }
        unset($photo);

        return $photos;
    }

    /**
     * @param int[] $awardsIds
     * @return array<int, int> awards_id => photo count; awards with none are absent
     */
    public function countsForAwards(array $awardsIds): array
    {
        return $this->photos()->countsForAwards($awardsIds);
    }

    // -----------------------------------------------------------------------
    // Upload pipeline
    // -----------------------------------------------------------------------

    /**
     * Validate, re-encode and store one upload against an already-authorized
     * target. $kind is 'rec' | 'award' | 'portfolio'; $artisans is already
     * validated; $recipientId/$parkId are the target's, for the reply's flags.
     *
     * @param list<int> $artisans
     */
    private function store(int $viewer, string $kind, int $targetId, string $tmpPath, string $caption, array $artisans, int $madeForId, int $recipientId, int $parkId): array
    {
        if (!AwardPhotoStore::hasKind($kind) || $targetId <= 0) {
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
        if (!$this->photos()->lock($kind, $targetId)) {
            imagedestroy($img);
            return $this->invalid('Could not save the photo. Please try again.');
        }
        try {
            $result = $this->insertLocked($viewer, $kind, $targetId, $caption, $img, $ext, $width, $height, $artisans, $madeForId);
            if ($result['Status'] === self::STATUS_OK) {
                $result['Photo'] = $this->replyPayload($viewer, $result['Row'], $kind, $recipientId, $parkId);
                unset($result['Row']);
            }

            return $result;
        } finally {
            $this->photos()->unlock($kind, $targetId);
        }
    }

    /**
     * Count check + insert + tags + file writes + commit. Caller holds the target
     * lock; consumes $img. Success carries the new row as 'Row'.
     */
    private function insertLocked(int $viewer, string $kind, int $targetId, string $caption, $img, string $ext, int $width, int $height, array $artisans, int $madeForId): array
    {
        $store = $this->photos();
        $cap   = $kind === AwardPhotoStore::KIND_PORTFOLIO ? self::MAX_PER_PORTFOLIO : self::MAX_PER_TARGET;
        if ($store->countFor($kind, $targetId) >= $cap) {
            imagedestroy($img);
            return $this->invalid(($kind === AwardPhotoStore::KIND_PORTFOLIO ? 'Your portfolio' : 'That')
                . ' already has ' . $cap . ' photos. Remove one to add another.');
        }
        $token = bin2hex(random_bytes(8));
        $photoId = $store->begin()
            ? $store->insert($kind, $targetId, $ext, $token, $width, $height, self::cleanCaption($caption), $viewer, $madeForId)
            : 0;
        if ($photoId <= 0 || !$this->writeTagSet($viewer, $photoId, $artisans)) {
            imagedestroy($img);
            $store->rollback();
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
        if (!$written || !$smallOk || !$store->commit()) {
            @unlink($path);
            @unlink($spath);
            $store->rollback();
            return $this->invalid('Could not write the photo.');
        }

        $saved = $store->find($photoId);

        return $this->ok(['Row' => $saved ?? $row + [
            'width' => $width, 'height' => $height, 'caption' => self::cleanCaption($caption), 'created_by' => $viewer,
        ]]);
    }

    // -----------------------------------------------------------------------
    // Artisan tags
    // -----------------------------------------------------------------------

    /**
     * The ids a request asked to tag, validated: at most MAX_ARTISANS, all real
     * players. $ownerId (a portfolio photo's owner) is always included.
     *
     * @return list<int>|string the ids, or why nothing may change
     */
    private function requestedArtisans(string $list, int $ownerId = 0)
    {
        $ids = self::parseIds($list);
        if ($ids === null) {
            return 'Unknown artisan.';
        }
        if ($ownerId > 0 && !in_array($ownerId, $ids, true)) {
            array_unshift($ids, $ownerId);
        }
        if (count($ids) > self::MAX_ARTISANS) {
            return 'A photo can name at most ' . self::MAX_ARTISANS . ' artisans.';
        }
        if (count($this->tags()->personas($ids)) !== count($ids)) {
            return 'Unknown artisan.';
        }

        return $ids;
    }

    /**
     * Server-chosen defaults: unlike a request, unknown ids are dropped and the
     * list is cut at MAX_ARTISANS.
     *
     * @param int[] $ids
     * @return list<int>
     */
    private function knownArtisans(array $ids): array
    {
        $known = $this->tags()->personas($ids);

        return array_slice(array_values(array_filter(array_map('intval', $ids), function ($id) use ($known) {
            return isset($known[$id]);
        })), 0, self::MAX_ARTISANS);
    }

    /**
     * Make $ids the photo's active tags, inside the caller's transaction. A
     * viewer dropping their own tag declines it; a declined tag comes back only
     * when that artisan is the one asking.
     *
     * @param list<int> $ids
     */
    private function writeTagSet(int $viewer, int $photoId, array $ids): bool
    {
        $tags = $this->tags();
        $rows = $tags->rowsFor($photoId);
        $ok   = true;
        foreach ($rows as $id => $declined) {
            if (!$declined && !in_array($id, $ids, true)) {
                $ok = ($id === $viewer ? $tags->decline($photoId, $id) : $tags->remove($photoId, $id)) && $ok;
            }
        }
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                $ok = $tags->add($photoId, $id, $viewer) && $ok;
            } elseif ($rows[$id] && $id === $viewer) {
                $ok = $tags->revive($photoId, $id, $viewer) && $ok;
            }
        }

        return $ok;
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
     * What a stored photo hangs on, for the write rules. Null when it does not
     * exist as far as $viewer knows (a rec they cannot see, a missing target).
     * RecipientId is the portfolio owner for a direct upload; BustFor is whose
     * cached rec lists show the photo (0 = none).
     *
     * @return array{Kind:string,RecipientId:int,ParkId:int,BustFor:int}|null
     */
    private function targetOf(int $viewer, array $row): ?array
    {
        if ((int) $row['recommendations_id'] > 0) {
            $vis = Ork3::$Lib->recommendationvisibility;
            $rec = $vis->loadRec((int) $row['recommendations_id']);
            if ($rec === null || !$vis->canSee($viewer, $rec)) {
                return null;
            }

            return ['Kind' => AwardPhotoStore::KIND_REC, 'RecipientId' => (int) $rec['MundaneId'],
                'ParkId' => (int) $rec['ParkId'], 'BustFor' => (int) $rec['MundaneId']];
        }
        if ((int) $row['awards_id'] > 0) {
            $award = $this->photos()->awardTarget((int) $row['awards_id'], true);

            return $award === null ? null : ['Kind' => AwardPhotoStore::KIND_AWARD,
                'RecipientId' => $award['MundaneId'], 'ParkId' => $award['ParkId'], 'BustFor' => 0];
        }
        $owner = $this->photos()->portfolioTarget((int) $row['portfolio_mundane_id']);

        return $owner === null ? null : ['Kind' => AwardPhotoStore::KIND_PORTFOLIO,
            'RecipientId' => $owner['MundaneId'], 'ParkId' => $owner['ParkId'], 'BustFor' => 0];
    }

    private function mayDeleteRow(int $viewer, array $row, array $target): bool
    {
        return $this->mayDelete($viewer, $target['Kind'], $target['RecipientId'], $target['ParkId'], (int) $row['created_by'] === $viewer);
    }

    /** One stored row as the reply to a write: artisans and the viewer's flags. */
    private function replyPayload(int $viewer, array $row, string $kind, int $recipientId, int $parkId): array
    {
        return $this->markDeletable($viewer, $kind, $recipientId, $parkId, $this->withArtisans([self::payload($row)]))[0];
    }

    private function isRecAuthor(int $viewer, int $authorId): bool
    {
        return $viewer > 0 && $viewer === $authorId;
    }

    /** The UpdateAward rule: the recipient, or park AUTH_CREATE over the recipient's park. */
    private function mayManageAward(int $viewer, int $recipientId, int $parkId): bool
    {
        return $viewer === $recipientId || $this->hasParkAuthority($viewer, $parkId);
    }

    /** The delete rule (see the class docblock). Visibility of a rec is the caller's check. */
    private function mayDelete(int $viewer, string $kind, int $recipientId, int $parkId, bool $isUploader): bool
    {
        // An author's photo on their own rec is their content, Legend or not.
        if ($isUploader && $kind === AwardPhotoStore::KIND_REC) {
            return true;
        }
        if (Legend::blocksEdit($viewer, $recipientId)) {
            return false;
        }
        if ($kind === AwardPhotoStore::KIND_AWARD && ($isUploader || $viewer === $recipientId)) {
            return true;
        }
        if ($kind === AwardPhotoStore::KIND_PORTFOLIO && $viewer === $recipientId) {
            return true;
        }

        return $this->hasParkAuthority($viewer, $parkId) || $this->isAdmin($viewer);
    }

    private function hasParkAuthority(int $viewer, int $parkId): bool
    {
        if ($parkId <= 0) {
            return false;
        }

        return $this->parkMemo[$viewer . ':' . $parkId]
            ??= (bool) Ork3::$Lib->authorization->HasAuthority($viewer, AUTH_PARK, $parkId, AUTH_CREATE);
    }

    private function isAdmin(int $viewer): bool
    {
        return $this->adminMemo[$viewer]
            ??= (bool) Ork3::$Lib->authorization->HasAuthority($viewer, AUTH_ADMIN, 0, AUTH_EDIT);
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

    private function photos(): AwardPhotoStore
    {
        return Ork3::$Lib->awardphotostore;
    }

    private function tags(): ArtisanTagStore
    {
        return Ork3::$Lib->artisantagstore;
    }

    /**
     * Delete the rows, then unlink the files of each row that is really gone (a
     * failed delete must not leave a row pointing at missing files).
     *
     * @param list<array> $rows
     */
    private function removeRows(array $rows): int
    {
        $n = 0;
        foreach ($rows as $row) {
            if ($this->photos()->delete((int) $row['award_photo_id'])) {
                $this->tags()->deleteForPhoto((int) $row['award_photo_id']);
                @unlink(DIR_AWARD_PHOTO . self::fileName($row));
                @unlink(DIR_AWARD_PHOTO . self::smallFileName($row));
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
