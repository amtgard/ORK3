<?php

/**
 * Award photos: up to MAX_PER_TARGET photos (a scroll, a token, a moment from
 * court) attached to a recommendation or to a granted award, and up to
 * MAX_PER_PORTFOLIO an artisan uploads straight to their own Artisan Portfolio.
 * Each photo names up to MAX_ARTISANS artisans who made the thing shown, each
 * with an optional note of what they did.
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
 * AwardProvenance ask it (canAddToRecommendation, canAddToAward, withViewerFlags)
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
 *   edit a photo      whoever may delete the photo: its artisan tags and their
 *                     notes; "made for" (portfolio uploads only); its caption
 *                     only by the person who uploaded it, while they may still
 *                     delete it
 *   acting for a      the artisan themself or, for a Legend, whoever
 *   tagged artisan    Legend::mayManage (mayActFor)
 *   remove their tag  whoever may act for them, if they can see the photo (it
 *                     is portfolio-visible, on an award, or on a rec they
 *                     canSee), on any kind of photo; never the owner's on their
 *                     own portfolio upload (delete the photo)
 *   approve a tag     the same people
 *   hide from, or     the same people, for an item that is portfolio-visible
 *   show in, their    (anything else reads "Photo not found."), own uploads
 *   portfolio         included; nobody else may, or is told it is hidden
 *
 * A declined tag (removed by whoever may act for its artisan) is skipped when a
 * manager tags them again, unless that manager may act for them.
 *
 * A tag is PENDING only on a direct portfolio upload, on someone other than the
 * owner, put there by someone who may not act for them; it shows to nobody but
 * the photo's managers and that artisan until approved. Removing it and adding
 * it again makes it pending again. So does a real change of a direct upload's
 * caption, "made for" or the owner's own note (they approved those words):
 * every approved tag but the owner's and those the editor may act for goes back
 * to pending. A real change of one artisan's note does the same to that artisan
 * only. Tags and notes on award and recommendation photos need no approval.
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
 * ViewerCanDelete (which also means "may edit"), ViewerCanEditCaption,
 * ViewerIsArtisan and PendingArtisans after any cache read via withViewerFlags().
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
    public const NOTE_MAX          = 60;  // "what they made"

    private const NOT_TAGGED = 'You are not tagged in this photo.';
    private const BAD_NOTES  = 'Those notes could not be read.';
    private const NOT_REMOVED = 'Could not remove the photo. Please try again.';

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
     * Artisans (approved tags only) is empty here: withArtisans() fills it, for
     * many photos at once.
     *
     * @return array{PhotoId:int,Url:string,SmallUrl:string,Width:int,Height:int,Caption:string,Artisans:list<array>}
     */
    public static function payload(array $row): array
    {
        $w     = (int) ($row['width'] ?? 0);
        $h     = (int) ($row['height'] ?? 0);
        $small = self::smallSize($w, $h) !== null;

        return [
            'PhotoId'   => (int) ($row['award_photo_id'] ?? 0),
            'Url'       => HTTP_AWARD_PHOTO . self::fileName($row),
            'SmallUrl'  => HTTP_AWARD_PHOTO . ($small ? self::smallFileName($row) : self::fileName($row)),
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
        return self::cleanLine($caption, self::CAPTION_MAX);
    }

    /** A contribution note, cleaned like a caption and capped at NOTE_MAX. PURE. */
    public static function cleanNote(string $note): string
    {
        return self::cleanLine($note, self::NOTE_MAX);
    }

    private static function cleanLine(string $text, int $max): string
    {
        // Scrub invalid UTF-8 first so the /u pattern below cannot fail.
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text));

        return trim(mb_substr($text, 0, $max, 'UTF-8'));
    }

    /**
     * A request's notes: a JSON object of player id => text, cleaned. None sent
     * (null) is []; a null result means they could not be read. PURE.
     *
     * @return array<int, string>|null
     */
    public static function parseNotes(?string $json): ?array
    {
        if ($json === null) {
            return [];
        }
        $object = json_decode($json, false, 2);
        if (!$object instanceof stdClass) {
            return null;
        }
        $notes = [];
        foreach (get_object_vars($object) as $id => $note) {
            $id = (string) $id;
            if (!ctype_digit($id) || (int) $id <= 0 || !is_string($note)) {
                return null;
            }
            $notes[(int) $id] = self::cleanNote($note);
        }

        return $notes;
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
     * award: the court record's artisans and what it says they did; portfolio:
     * the owner). $notes (see parseNotes) then applies on top.
     */
    public function addToRecommendation(int $viewer, int $recId, string $tmp, string $caption, ?string $artisans = null, ?string $notes = null): array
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
        $notesById = self::parseNotes($notes);
        if ($notesById === null) {
            return $this->invalid(self::BAD_NOTES);
        }
        $target = ['Kind' => AwardPhotoStore::KIND_REC, 'Id' => (int) $rec['RecommendationsId'],
            'RecipientId' => (int) $rec['MundaneId'], 'ParkId' => (int) $rec['ParkId']];
        $result = $this->store($viewer, $target, $tmp, $caption, $tags, $notesById, 0);
        if ($result['Status'] === self::STATUS_OK) {
            $this->bustCaches((int) $rec['MundaneId']);
        }

        return $result;
    }

    public function addToAward(int $viewer, int $awardsId, string $tmp, string $caption, ?string $artisans = null, ?string $notes = null): array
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
        $record = $artisans === null ? Ork3::$Lib->awardprovenance->courtArtisans($award['AwardsId']) : [];
        $tags   = $artisans === null
            ? $this->knownArtisans(array_column($record, 'MundaneId'))
            : $this->requestedArtisans($artisans);
        if (is_string($tags)) {
            return $this->invalid($tags);
        }
        $notesById = self::parseNotes($notes);
        if ($notesById === null) {
            return $this->invalid(self::BAD_NOTES);
        }
        $notesById += array_column($record, 'Note', 'MundaneId');
        $target = ['Kind' => AwardPhotoStore::KIND_AWARD, 'Id' => $award['AwardsId'],
            'RecipientId' => $award['MundaneId'], 'ParkId' => $award['ParkId']];

        return $this->store($viewer, $target, $tmp, $caption, $tags, $notesById, 0);
    }

    /** A direct upload to the viewer's own Artisan Portfolio. $madeForId 0 = nobody named. */
    public function addToPortfolio(int $viewer, string $tmp, string $caption, ?string $artisans = null, int $madeForId = 0, ?string $notes = null): array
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
        if (!$this->knownMadeFor($madeForId)) {
            return $this->invalid('That "made for" player was not found.');
        }
        $notesById = self::parseNotes($notes);
        if ($notesById === null) {
            return $this->invalid(self::BAD_NOTES);
        }

        $target = ['Kind' => AwardPhotoStore::KIND_PORTFOLIO, 'Id' => $viewer,
            'RecipientId' => $viewer, 'ParkId' => $owner['ParkId']];

        return $this->store($viewer, $target, $tmp, $caption, $tags, $notesById, $madeForId);
    }

    public function delete(int $viewer, int $photoId): array
    {
        $found = $this->managedPhoto($viewer, $photoId, 'remove');
        if (isset($found['Status'])) {
            return $found;
        }
        ['Row' => $row, 'Target' => $target] = $found;

        $gone     = $this->withArtisans([self::payload($row)])[0];
        $store    = $this->photos();
        $targetId = (int) $row[AwardPhotoStore::column($target['Kind'])];
        // edit()'s lock, so an edit in flight cannot leave tags on a deleted photo.
        if (!$store->lock($target['Kind'], $targetId)) {
            return $this->invalid(self::NOT_REMOVED);
        }
        try {
            $removed = $this->removeRows([$row]);
        } finally {
            $store->unlock($target['Kind'], $targetId);
        }
        if ($removed === 0) {
            return $this->invalid(self::NOT_REMOVED);
        }
        $this->bustCaches($target['BustFor']);

        return $this->ok(['Photo' => $gone]);
    }

    /**
     * Edit a photo. Null leaves that part alone; everything given is validated
     * before anything is written, and written in one transaction.
     *
     * @param ?string $artisans  comma list: the full wanted set, pending people included
     * @param ?string $caption   only the uploader may send one
     * @param ?int    $madeForId portfolio uploads only; 0 clears
     * @param ?string $notes     JSON object of id => note (see parseNotes); only
     *                           the ids in it change, and only if they are tagged
     */
    public function edit(int $viewer, int $photoId, ?string $artisans = null, ?string $caption = null, ?int $madeForId = null, ?string $notes = null): array
    {
        $found = $this->managedPhoto($viewer, $photoId, 'edit');
        if (isset($found['Status'])) {
            return $found;
        }
        ['Row' => $row, 'Target' => $target] = $found;
        $isPortfolio = $target['Kind'] === AwardPhotoStore::KIND_PORTFOLIO;
        if ($caption !== null) {
            if ((int) $row['created_by'] !== $viewer) {
                return $this->denied('Only the person who uploaded this photo can change its caption.');
            }
            $caption = self::cleanCaption($caption);
        }
        if ($madeForId !== null) {
            if (!$isPortfolio) {
                return $this->invalid('Only a portfolio upload can name who it was made for.');
            }
            if (!$this->knownMadeFor($madeForId)) {
                return $this->invalid('That "made for" player was not found.');
            }
        }
        $ownerId = $isPortfolio ? $target['RecipientId'] : 0;
        $ids     = null;
        if ($artisans !== null) {
            $ids = $this->requestedArtisans($artisans, $ownerId);
            if (is_string($ids)) {
                return $this->invalid($ids);
            }
        }

        $notesById = self::parseNotes($notes);
        if ($notesById === null) {
            return $this->invalid(self::BAD_NOTES);
        }

        $store    = $this->photos();
        $targetId = (int) $row[AwardPhotoStore::column($target['Kind'])];
        if (!$store->lock($target['Kind'], $targetId)) {
            return $this->invalid('Could not save the changes. Please try again.');
        }
        try {
            $asked = $this->writeEdit($viewer, $photoId, $ids, $caption, $madeForId, $notesById, $ownerId);
            if ($asked === null) {
                $store->rollback();
                return $this->invalid('Could not save the changes. Please try again.');
            }
        } finally {
            $store->unlock($target['Kind'], $targetId);
        }
        $this->bustCaches($target['BustFor']);
        $this->notifyPending($ownerId, $asked);

        return $this->ok(['Photo' => $this->replyPayload($viewer, $store->find($photoId) ?? $row, $target)]);
    }

    /**
     * The checks delete and edit share: the photo exists as far as $viewer knows,
     * and they may manage it.
     *
     * @return array an error envelope, or {Row, Target}
     */
    private function managedPhoto(int $viewer, int $photoId, string $verb): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to ' . $verb . ' a photo.');
        }
        $row    = $this->photos()->find($photoId);
        $target = $row === null ? null : $this->targetOf($viewer, $row);
        if ($target === null) {
            return $this->invalid('Photo not found.');
        }
        if (!$this->mayDeleteRow($viewer, $row, $target)) {
            return $this->denied(Legend::blocksEdit($viewer, $target['RecipientId']) ? Legend::REFUSED : 'You cannot ' . $verb . ' this photo.');
        }

        return ['Row' => $row, 'Target' => $target];
    }

    /**
     * edit()'s writes, in one transaction. The caller holds the target lock and
     * rolls back on null. $ownerId > 0 is a portfolio upload.
     *
     * @param ?list<int> $ids the wanted tag set; null = leave it
     * @param array<int, string> $notesById cleaned, by artisan id
     * @return list<int>|null the artisans now to be asked to approve; null = not saved
     */
    private function writeEdit(int $viewer, int $photoId, ?array $ids, ?string $caption, ?int $madeForId, array $notesById, int $ownerId): ?array
    {
        $store = $this->photos();
        // Compared under the lock, so a concurrent edit cannot hide a change.
        $current = $store->find($photoId);
        if ($current === null) {
            return null;
        }
        $changed = $ownerId > 0
            && (($caption !== null && $caption !== self::cleanCaption((string) $current['caption']))
                || ($madeForId !== null && $madeForId !== (int) $current['made_for_id']));
        if (!$store->begin() || !$store->updateDetails($photoId, $caption, $madeForId)) {
            return null;
        }
        $asked = [];
        if ($ids !== null && ($asked = $this->writeTagSet($viewer, $photoId, $ids, $ownerId)) === null) {
            return null;
        }
        $changedNotes = $this->writeNotes($photoId, $notesById);
        if ($changedNotes === null) {
            return null;
        }
        $askedAgain = [];
        if ($ownerId > 0 && ($changed || $changedNotes)) {
            // New words for everyone to approve, or only for those whose note changed.
            $only       = $changed || in_array($ownerId, $changedNotes, true) ? null : $changedNotes;
            $askedAgain = $this->askAgain($viewer, $photoId, $ownerId, $only);
            if ($askedAgain === null) {
                return null;
            }
        }

        return $store->commit() ? array_merge($asked, $askedAgain) : null;
    }

    /**
     * Accept a tag: the viewer's own, or ($mundaneId) a Legend's the viewer may
     * manage. Approving an approved tag succeeds.
     */
    public function approveTag(int $viewer, int $photoId, int $mundaneId = 0): array
    {
        $found = $this->actOnTag($viewer, $photoId, $mundaneId, 'approve');
        if (isset($found['Status'])) {
            return $found;
        }
        if ($found['Tag']['Declined']) {
            return $this->invalid(self::NOT_TAGGED);
        }
        if ($found['Tag']['Pending']) {
            if (!$this->tags()->approve($photoId, $found['ArtisanId'])) {
                return $this->invalid('Could not approve the tag. Please try again.');
            }
            $this->bustCaches($found['BustFor']);
        }

        return $this->ok();
    }

    /**
     * Remove a tag, pending or approved: the viewer's own, or ($mundaneId) a
     * Legend's the viewer may manage. It stays declined so nobody can put it back.
     */
    public function untagMe(int $viewer, int $photoId, int $mundaneId = 0): array
    {
        $found = $this->actOnTag($viewer, $photoId, $mundaneId, 'remove');
        if (isset($found['Status'])) {
            return $found;
        }
        if ($found['OwnerId'] === $found['ArtisanId']) {
            return $this->invalid('This is your own portfolio photo. Delete it instead.');
        }
        if (!$this->tags()->decline($photoId, $found['ArtisanId'])) {
            return $this->invalid('Could not remove the tag. Please try again.');
        }
        $this->bustCaches($found['BustFor']);

        return $this->ok();
    }

    /**
     * Keep an item out of the artisan's own portfolio, or put it back: the
     * viewer's own, or ($mundaneId) a Legend's the viewer may manage. Only for
     * an item a portfolio can show, so every kind answers alike. Idempotent.
     */
    public function hide(int $viewer, int $photoId, bool $hide, int $mundaneId = 0): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to change your portfolio.');
        }
        $artisanId = $mundaneId === 0 ? $viewer : $mundaneId;
        if (!$this->mayActFor($viewer, $artisanId)) {
            return $this->denied('You cannot change that player\'s portfolio.');
        }
        if ($photoId <= 0 || !$this->tags()->isPortfolioVisible($photoId)) {
            return $this->invalid('Photo not found.');
        }
        $tag = $this->tags()->rowsFor($photoId)[$artisanId] ?? null;
        if ($tag === null || $tag['Declined']) {
            return $this->invalid(self::NOT_TAGGED);
        }
        if (!$this->tags()->setHidden($photoId, $artisanId, $hide)) {
            return $this->invalid('Could not change your portfolio. Please try again.');
        }

        return $this->ok();
    }

    /**
     * The checks approve and remove share: who is acting, whether they may see
     * the photo, and the tag row.
     *
     * @return array an error envelope, or {ArtisanId, OwnerId, BustFor, Tag}
     */
    private function actOnTag(int $viewer, int $photoId, int $mundaneId, string $verb): array
    {
        if ($viewer <= 0) {
            return $this->denied('You must be logged in to ' . $verb . ' a tag.');
        }
        $artisanId = $mundaneId === 0 ? $viewer : $mundaneId;
        if (!$this->mayActFor($viewer, $artisanId)) {
            return $this->denied('You cannot ' . $verb . ' that player\'s tag.');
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
        if (!isset($tags[$artisanId])) {
            return $this->invalid(self::NOT_TAGGED);
        }

        return ['ArtisanId' => $artisanId, 'OwnerId' => (int) $row['portfolio_mundane_id'],
            'BustFor' => $recipientId, 'Tag' => $tags[$artisanId]];
    }

    // -----------------------------------------------------------------------
    // Authorization questions (for read paths; the writes above use the same rules)
    // -----------------------------------------------------------------------

    /** May $viewer approve or remove $artisanId's tag: their own, or a Legend's they manage. */
    public function mayActFor(int $viewer, int $artisanId): bool
    {
        return $viewer > 0 && $artisanId > 0
            && ($viewer === $artisanId || (Legend::isLegend($artisanId) && Legend::mayManage($viewer, $artisanId)));
    }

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
     * Set the per-viewer fields on the photo payloads of ONE target:
     * ViewerCanDelete (the rule delete() and edit() apply), ViewerCanEditCaption,
     * ViewerIsArtisan (an approved tag of theirs) and PendingArtisans (for those
     * who may delete; [] otherwise). The caller has already dropped recs $viewer
     * cannot see, or passes $viewer 0 for them. No queries when $photos is empty;
     * the uploader id never leaves this class. $recipientId is the portfolio owner
     * for kind 'portfolio', the only kind with pending tags. A list of portfolio
     * photos should go through withPending() first, to stay at one query.
     *
     * @param string $kind 'rec' | 'award' | 'portfolio'
     * @param list<array> $photos
     * @return list<array>
     */
    public function withViewerFlags(int $viewer, string $kind, int $recipientId, int $parkId, array $photos): array
    {
        if (!$photos) {
            return $photos;
        }
        // Allowed whoever uploaded it? If not, would being the uploader be enough?
        $all  = $viewer > 0 && $this->mayDelete($viewer, $kind, $recipientId, $parkId, false);
        $mine = !$all && $viewer > 0 && $this->mayDelete($viewer, $kind, $recipientId, $parkId, true);
        if ($all || $mine) {
            $this->primeUploads($viewer, array_column($photos, 'PhotoId'));
        }
        if ($kind === AwardPhotoStore::KIND_PORTFOLIO && $all && !isset($photos[0]['PendingArtisans'])) {
            $photos = $this->withPending($photos);
        }
        foreach ($photos as &$photo) {
            $uploaded = !empty($this->uploadMemo[$viewer][(int) $photo['PhotoId']]);
            $photo['ViewerCanDelete']      = $all || ($mine && $uploaded);
            $photo['ViewerCanEditCaption'] = $photo['ViewerCanDelete'] && $uploaded;
            $photo['PendingArtisans']      = $kind === AwardPhotoStore::KIND_PORTFOLIO && $photo['ViewerCanDelete']
                ? ($photo['PendingArtisans'] ?? []) : [];
            // A list cached before artisans rode along has no key.
            $photo['Artisans'] ??= [];
            $photo['ViewerIsArtisan'] = $viewer > 0
                && in_array($viewer, array_map('intval', array_column($photo['Artisans'], 'MundaneId')), true);
        }
        unset($photo);

        return $photos;
    }

    /**
     * Attach PendingArtisans to portfolio payloads with one query, for
     * withViewerFlags() to keep or blank. Never put the result in a reply or cache
     * without it.
     *
     * @param list<array> $photos
     * @return list<array>
     */
    public function withPending(array $photos): array
    {
        $byPhoto = $this->tags()->pendingFor(array_column($photos, 'PhotoId'));
        foreach ($photos as &$photo) {
            $photo['PendingArtisans'] = $byPhoto[(int) $photo['PhotoId']] ?? [];
        }
        unset($photo);

        return $photos;
    }

    /**
     * Resolve "did $viewer upload these?" in one query ahead of many
     * withViewerFlags() calls (a long recommendation list).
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
        if ($id <= 0) {
            return 0;
        }

        // Goes on without the lock: the award is already gone, and its photos must
        // not outlive it.
        $store  = $this->photos();
        $locked = $store->lock($kind, $id);
        try {
            return $this->removeRows($store->forTarget($kind, $id));
        } finally {
            if ($locked) {
                $store->unlock($kind, $id);
            }
        }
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
        return $this->withArtisans(array_map([self::class, 'payload'], $this->photos()->forTarget(AwardPhotoStore::KIND_AWARD, $awardsId)));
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
     * target: {Kind, Id} say what it hangs on, {RecipientId, ParkId} are for the
     * reply's flags. $artisans is already validated.
     *
     * @param array{Kind:string,Id:int,RecipientId:int,ParkId:int} $target
     * @param list<int> $artisans
     * @param array<int, string> $notes cleaned, by artisan id
     */
    private function store(int $viewer, array $target, string $tmpPath, string $caption, array $artisans, array $notes, int $madeForId): array
    {
        $upload = $this->readUpload($tmpPath);
        if (isset($upload['Status'])) {
            return $upload;
        }

        // Serialize count+insert per target so concurrent uploads cannot exceed the cap.
        if (!$this->photos()->lock($target['Kind'], $target['Id'])) {
            imagedestroy($upload['Image']);
            return $this->invalid('Could not save the photo. Please try again.');
        }
        try {
            $result = $this->insertLocked($viewer, $target, $caption, $upload['Image'], $upload['Ext'], $artisans, $notes, $madeForId);
            if ($result['Status'] === self::STATUS_OK) {
                $asked  = $result['Asked'];
                $result = $this->ok(['Photo' => $this->replyPayload($viewer, $result['Row'], $target)]);
            }
        } finally {
            $this->photos()->unlock($target['Kind'], $target['Id']);
        }
        if (!empty($asked)) {
            $this->notifyPending($target['RecipientId'], $asked);
        }

        return $result;
    }

    /**
     * Check one uploaded file and decode it, clamped, upright and (unless it
     * stays a transparent PNG) flattened.
     *
     * @return array an error envelope, or {Image, Ext}
     */
    private function readUpload(string $tmpPath): array
    {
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

        // PNG is kept only when it really carries transparency; otherwise JPEG is
        // a fraction of the size for a photograph.
        $isPng = $detected === IMAGETYPE_PNG && $this->hasAlpha($img);
        if (!$isPng) {
            $img = $this->flattenOnWhite($img);
        }

        return ['Image' => $img, 'Ext' => $isPng ? 'png' : 'jpg'];
    }

    /**
     * Count check + insert + tags + file writes + commit. Caller holds the target
     * lock; consumes $img. Success carries the new row as 'Row' and the newly
     * pending artisans as 'Asked'.
     */
    private function insertLocked(int $viewer, array $target, string $caption, $img, string $ext, array $artisans, array $notes, int $madeForId): array
    {
        ['Kind' => $kind, 'Id' => $targetId] = $target;
        $width  = imagesx($img);
        $height = imagesy($img);
        $store  = $this->photos();
        $cap    = $kind === AwardPhotoStore::KIND_PORTFOLIO ? self::MAX_PER_PORTFOLIO : self::MAX_PER_TARGET;
        if ($store->countFor($kind, $targetId) >= $cap) {
            imagedestroy($img);
            return $this->invalid(($kind === AwardPhotoStore::KIND_PORTFOLIO ? 'Your portfolio' : 'That')
                . ' already has ' . $cap . ' photos. Remove one to add another.');
        }
        $token = bin2hex(random_bytes(8));
        $photoId = $store->begin()
            ? $store->insert($kind, $targetId, $ext, $token, $width, $height, self::cleanCaption($caption), $viewer, $madeForId)
            : 0;
        $ownerId = $kind === AwardPhotoStore::KIND_PORTFOLIO ? $targetId : 0;
        $asked   = $photoId > 0 ? $this->writeTagSet($viewer, $photoId, $artisans, $ownerId) : null;
        if ($asked === null || $this->writeNotes($photoId, $notes) === null) {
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

        return $this->ok(['Asked' => $asked, 'Row' => $saved ?? $row + [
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

    /** A "made for" value that may be stored: 0 (nobody) or a real player. */
    private function knownMadeFor(int $madeForId): bool
    {
        return $madeForId === 0 || ($madeForId > 0 && (bool) $this->tags()->personas([$madeForId]));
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
     * Make $ids the photo's tags, inside the caller's transaction. Rows already
     * there are left as they are. Dropping the tag of someone the viewer may act
     * for declines it, and only such a viewer brings a declined tag back. On a
     * portfolio photo ($ownerId > 0) a new tag on anyone else is pending unless
     * the viewer may act for them.
     *
     * @param list<int> $ids
     * @return list<int>|null the artisans newly asked to approve; null = write failed
     */
    private function writeTagSet(int $viewer, int $photoId, array $ids, int $ownerId): ?array
    {
        $tags  = $this->tags();
        $rows  = $tags->rowsFor($photoId);
        $ok    = true;
        $asked = [];
        foreach ($rows as $id => $row) {
            if (!$row['Declined'] && !in_array($id, $ids, true)) {
                $ok = ($this->mayActFor($viewer, $id) ? $tags->decline($photoId, $id) : $tags->remove($photoId, $id)) && $ok;
            }
        }
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                $pending = $ownerId > 0 && $id !== $ownerId && !$this->mayActFor($viewer, $id);
                $ok = $tags->add($photoId, $id, $viewer, $pending) && $ok;
                if ($pending) {
                    $asked[] = $id;
                }
            } elseif ($rows[$id]['Declined'] && $this->mayActFor($viewer, $id)) {
                $ok = $tags->revive($photoId, $id, $viewer) && $ok;
            }
        }

        return $ok ? $asked : null;
    }

    /**
     * Store the notes of the artisans tagged on a photo, inside the caller's
     * transaction. Ids without a tag, or with a declined one, are ignored.
     *
     * @param array<int, string> $notes cleaned, by artisan id
     * @return list<int>|null the artisans whose note really changed; null = write failed
     */
    private function writeNotes(int $photoId, array $notes): ?array
    {
        if (!$notes) {
            return [];
        }
        $tags    = $this->tags();
        $rows    = $tags->rowsFor($photoId);
        $changed = [];
        foreach ($notes as $id => $note) {
            if (!isset($rows[$id]) || $rows[$id]['Declined'] || $rows[$id]['Note'] === $note) {
                continue;
            }
            if (!$tags->setNote($photoId, $id, $note)) {
                return null;
            }
            $changed[] = $id;
        }

        return $changed;
    }

    /**
     * The words on a portfolio upload changed: approved tags go back to pending,
     * except the owner's and those the editor may act for. Inside the caller's
     * transaction.
     *
     * @param ?list<int> $only limit it to these artisans; null = everyone
     * @return list<int>|null the artisans to ask again; null = write failed
     */
    private function askAgain(int $viewer, int $photoId, int $ownerId, ?array $only = null): ?array
    {
        $tags = $this->tags();
        $ids  = [];
        foreach ($tags->tagsFor([$photoId])[$photoId] ?? [] as $artisan) {
            $id = $artisan['MundaneId'];
            if ($id !== $ownerId && !$this->mayActFor($viewer, $id) && ($only === null || in_array($id, $only, true))) {
                $ids[] = $id;
            }
        }

        return $tags->unapprove($photoId, $ids) ? $ids : null;
    }

    /** Tell newly pending artisans, after the commit. A failed notice never fails the save. */
    private function notifyPending(int $ownerId, array $artisanIds): void
    {
        if (!$artisanIds) {
            return;
        }
        try {
            Ork3::$Lib->notification->notifyArtisanTagged($ownerId, $artisanIds);
        } catch (\Throwable $e) {
            error_log('AwardPhoto artisan notice failed: ' . $e->getMessage());
        }
    }

    /** Rotate/flip a JPEG upright from its EXIF Orientation. Returns the (possibly new) image. */
    private function applyExifOrientation($img, string $path)
    {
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
    private function replyPayload(int $viewer, array $row, array $target): array
    {
        return $this->withViewerFlags($viewer, $target['Kind'], $target['RecipientId'], $target['ParkId'], $this->withArtisans([self::payload($row)]))[0];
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
        if ($mundaneId > 0) {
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
     * Delete each photo's tags and row in one transaction, and unlink its files
     * only after the commit (a failed delete must not leave a row pointing at
     * missing files). Returns the photos removed.
     *
     * @param list<array> $rows
     */
    private function removeRows(array $rows): int
    {
        $store = $this->photos();
        $n     = 0;
        foreach ($rows as $row) {
            $id = (int) $row['award_photo_id'];
            if (!($store->begin() && $this->tags()->deleteForPhoto($id) && $store->delete($id) && $store->commit())) {
                $store->rollback();
                continue;
            }
            @unlink(DIR_AWARD_PHOTO . self::fileName($row));
            @unlink(DIR_AWARD_PHOTO . self::smallFileName($row));
            $n++;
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
