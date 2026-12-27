<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP photos: upload under the Amtgard Media Release, visibility down the
 * scope ladder, library search and edits.
 *
 * A photo is placed at its owner scope and at every kingdom (0 = Amtgard) an
 * approved share targets. It is visible from a scope when one of its
 * placements is that scope or an ancestor of it: photos flow down the ladder,
 * never up or sideways. release_version and credit_required are fixed at
 * upload; update() never touches them.
 *
 * A photo donated by a player (donate()) is stored 'pending' until a manager of
 * the group accepts it (ImpDonation). A pending photo is not in the library:
 * photoRow() reads it as unknown, so every rule here refuses it; only its bytes
 * can be read, by the managers who decide (canServe) and its donor (canServeOwn).
 */
class ImpPhoto
{
    use ImpDb;

    public const RELEASE_VERSION = 'amr-1.0';

    private const ATTEST_KEYS = ['permission', 'consent', 'no_minors', 'release'];

    private const TITLE_MAX = 120;
    private const CREDIT_MAX = 120;
    private const URL_MAX = 190;
    private const DESCRIPTION_MAX = 2000;
    private const CREDIT_REASON_MAX = 500;

    /** Most tags one photo may carry. */
    public const MAX_TAGS = ImpTag::MAX_PER_PHOTO;

    /** Most photos one person may upload in UPLOAD_WINDOW_HOURS (removed ones count too). */
    public const UPLOAD_CAP = 200;
    public const UPLOAD_WINDOW_HOURS = 24;

    /** Most photos one person may donate in the same window. */
    public const DONATE_CAP = 40;

    /** Most words of a search that count. */
    private const SEARCH_WORDS = 8;

    /** The file sweep leaves files with no row alone until they are this old (an upload may be mid-save). */
    public const ORPHAN_MIN_AGE_HOURS = 24;

    private const E_CREDIT = "Enter the photographer's name or handle.";
    private const E_DESCRIPTION = 'Keep the description under 2000 characters.';
    private const E_ALBUM = 'A photo can only go in an album of the group that owns it.';
    private const E_TAGS = 'Use ' . self::MAX_TAGS . ' tags or fewer.';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * The four statements an uploader confirms, once for every photo in the
     * upload (one or a whole batch); create() still needs and records them for
     * each photo. They cover the uploader's
     * representations in section 7 of the Amtgard Media Release in plain
     * words; the rest of section 7 (non-infringement among them) is accepted
     * by granting the release itself, the fourth statement. The stored
     * release_version is the version they were made under.
     *
     * @return array<string, string> attestation key => statement
     */
    public static function attestationText(): array
    {
        return [
            'permission' => "I took every photo shown here, or I have the photographer's permission to share it.",
            'consent' => 'Every identifiable person in every photo shown here agreed to its use.',
            'no_minors' => 'No one in any photo shown here is under 18.',
            'release' => 'I grant the Amtgard Media Release for every photo shown here, with the credit choice selected above.',
        ];
    }

    // -----------------------------------------------------------------------
    // Upload
    // -----------------------------------------------------------------------

    /**
     * Upload a photo into scope [k,p]. The actor needs a role there and IMP
     * must be on. Input is validated before the file is processed.
     */
    public function create(int $k, int $p, array $in, string $tmpPath, string $mime): array
    {
        $access = Ork3::$Lib->impaccess;
        if (!$this->realScope($k, $p) || $access->roleFor($this->actor, $k, $p) === null) {
            return $this->denied();
        }
        if (!$access->isEnabled($k, $p)) {
            return $this->denied('The photo library is not turned on here.');
        }
        $albumId = (int) ($in['AlbumId'] ?? 0);
        if ($albumId > 0 && !Ork3::$Lib->impalbum->belongsTo($albumId, $k, $p)) {
            return $this->fail(self::E_ALBUM);
        }
        if ($this->recentUploads($this->actor) >= self::UPLOAD_CAP) {
            return $this->capError('uploaded', self::UPLOAD_CAP);
        }
        $r = $this->store($k, $p, $in, $tmpPath, $mime, 'active');
        if ((int) $r['Status'] !== 0) {
            return $r;
        }
        $id = (int) $r['PhotoId'];
        Ork3::$Lib->impphotoplayer->notifyTagged($r['Tagged'], $k, $p, $this->actor);
        // An album that fails never loses the photo: it is in the library, just not filed.
        $placed = $albumId <= 0 || $this->toAlbum($id, $albumId);
        return $this->ok(['PhotoId' => $id, 'AlbumId' => $placed ? $albumId : 0]);
    }

    /**
     * Donate a photo to [k,p], where Marketing must be on: any signed-in player
     * who is not suspended, with no role needed. It waits as 'pending' for that
     * group's managers. $in as create(), without tags or an album; EventId and
     * DetailId name one of ImpAlbum::donorEvents().
     */
    public function donate(int $k, int $p, array $in, string $tmpPath, string $mime): array
    {
        $gate = Ork3::$Lib->impdonation->gate($this->actor, $k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $eventId = (int) ($in['EventId'] ?? 0);
        $detailId = (int) ($in['DetailId'] ?? 0);
        if ($eventId > 0 || $detailId > 0) {
            $known = array_filter(
                Ork3::$Lib->impalbum->donorEvents($k, $p),
                static fn (array $e): bool => $e['EventId'] === $eventId && $e['DetailId'] === $detailId
            );
            if ($known === []) {
                return $this->fail('That event could not be found.');
            }
        }
        if ($this->recentUploads($this->actor) >= self::DONATE_CAP) {
            return $this->capError('donated', self::DONATE_CAP);
        }
        unset($in['Tags']);
        $r = $this->store($k, $p, $in, $tmpPath, $mime, 'pending', fn (int $id): bool => $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_donation (imp_photo_id, status, event_id, event_calendardetail_id, submitted_at)
             VALUES (:id, \'pending\', :e, :d, NOW())',
            ['id' => $id, 'e' => $eventId, 'd' => $detailId]
        ));
        return (int) $r['Status'] === 0 ? $this->ok(['PhotoId' => (int) $r['PhotoId']]) : $r;
    }

    /**
     * Load one of the photos that ship with the ORK into the Amtgard library
     * (bin/imp-load-defaults.php). ORK admins only; the actor makes the four
     * statements like any uploader. Works while Marketing is off Amtgard-wide,
     * because kingdoms and parks see Amtgard's photos either way. $name keeps
     * its file key, so a second run finds the photo, taken down or not, and
     * leaves it alone.
     *
     * @return array{Status:int, Error:string, PhotoId?:int, Added?:bool, PhotoStatus?:string}
     */
    public function addDefault(string $name, array $in, string $path): array
    {
        if (!Ork3::$Lib->impaccess->isOrkAdmin($this->actor)) {
            return $this->denied('Only an ORK admin can load the default photos.');
        }
        $key = md5('imp-default:' . $name);
        $row = $this->row('SELECT imp_photo_id, status FROM ' . DB_PREFIX . 'imp_photo WHERE file_key = :fkey', ['fkey' => $key]);
        if ($row !== null) {
            return $this->ok(['PhotoId' => (int) $row['imp_photo_id'], 'Added' => false, 'PhotoStatus' => (string) $row['status']]);
        }
        $r = $this->store(0, 0, $in, $path, 'image/jpeg', 'active', null, $key);
        return (int) $r['Status'] !== 0 ? $r
            : $this->ok(['PhotoId' => (int) $r['PhotoId'], 'Added' => true, 'PhotoStatus' => 'active']);
    }

    private function capError(string $did, int $cap): array
    {
        return $this->fail("You have {$did} {$cap} photos in the last " . self::UPLOAD_WINDOW_HOURS
            . ' hours, the most allowed. Please try again tomorrow.');
    }

    /**
     * Check the form, process the file and write the photo with its tags and
     * tagged players. Callers have checked who may add photos to [k,p].
     * $also: another row that must be written with it (given the photo's id).
     * $fileKey: a fixed file key, for addDefault().
     *
     * @return array{Status:int, Error:string, PhotoId?:int, Tagged?:list<int>}
     */
    private function store(int $k, int $p, array $in, string $tmpPath, string $mime, string $status, ?callable $also = null, ?string $fileKey = null): array
    {
        $title = $this->clip((string) ($in['Title'] ?? ''), self::TITLE_MAX);
        if ($title === '') {
            return $this->fail('Add a title.');
        }
        $creditRequired = self::flag($in['CreditRequired'] ?? null);
        if ($creditRequired === null) {
            return $this->fail('Choose whether credit is required.');
        }
        $isUploader = self::flag($in['PhotographerIsUploader'] ?? false) === true;
        $credit = $this->clip((string) ($in['PhotographerCredit'] ?? ''), self::CREDIT_MAX);
        if ($credit === '' && !$isUploader) {
            return $this->fail(self::E_CREDIT);
        }
        $url = trim((string) ($in['PhotographerUrl'] ?? ''));
        if ($url !== '' && (strlen($url) > self::URL_MAX || !preg_match('#^https://[^\s"\'<>]+$#', $url))) {
            return $this->fail('The photographer link must be an https address.');
        }
        $description = trim((string) ($in['Description'] ?? ''));
        if (mb_strlen($description) > self::DESCRIPTION_MAX) {
            return $this->fail(self::E_DESCRIPTION);
        }
        $attest = is_array($in['Attest'] ?? null) ? $in['Attest'] : [];
        foreach (self::ATTEST_KEYS as $key) {
            if (empty($attest[$key])) {
                return $this->fail('Confirm all four statements to upload.');
            }
        }
        if (count(ImpTag::distinct((array) ($in['Tags'] ?? []))) > self::MAX_TAGS) {
            return $this->fail(self::E_TAGS);
        }
        $players = ImpPhotoPlayer::ids($in['Players'] ?? []);
        if (count($players) > ImpPhotoPlayer::MAX_PER_PHOTO) {
            return $this->fail(ImpPhotoPlayer::E_MAX);
        }
        if ($credit === '') {
            $credit = $this->clip($this->personaOf($this->actor), self::CREDIT_MAX);
            // A stored photo never has a blank credit: "Photo: " would print on credit-required posts.
            if ($credit === '') {
                return $this->fail(self::E_CREDIT);
            }
        }

        $media = Ork3::$Lib->impmedia;
        $file = $media->process($tmpPath, $mime, $fileKey);
        if ((int) $file['Status'] !== 0) {
            return $this->fail((string) $file['Error']);
        }
        $key = (string) $file['FileKey'];

        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_photo
             (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
              photographer_is_uploader, photographer_credit, photographer_url, attested_at, focal_x, focal_y, width, height,
              file_key, status, created_at, updated_at)
             VALUES (:k, :p, :uid, :title, :descr, :rel, :creq, :isup, :credit, :url, NOW(), :fx, :fy, :w, :h,
              :fkey, :status, NOW(), NOW())',
            [
                'k' => $k, 'p' => $p, 'uid' => $this->actor, 'title' => $title,
                'descr' => $description, 'rel' => self::RELEASE_VERSION,
                'creq' => $creditRequired ? 1 : 0, 'isup' => $isUploader ? 1 : 0, 'credit' => $credit, 'url' => $url,
                'fx' => self::focal($in['FocalX'] ?? null), 'fy' => self::focal($in['FocalY'] ?? null),
                'w' => (int) $file['Width'], 'h' => (int) $file['Height'], 'fkey' => $key, 'status' => $status,
            ]
        );
        // Read back by the unique file key: LAST_INSERT_ID() alone can't tell a failed insert apart.
        $row = $ok ? $this->row('SELECT imp_photo_id FROM ' . DB_PREFIX . 'imp_photo WHERE file_key = :fkey', ['fkey' => $key]) : null;
        if ($row === null) {
            $media->delete($key);
            return $this->fail("The photo couldn't be saved. Please try again.");
        }
        $id = (int) $row['imp_photo_id'];

        $people = Ork3::$Lib->impphotoplayer;
        $people->setActor($this->actor);
        $tagged = $this->tag($id, $in['Tags'] ?? []) ? $people->set($id, $players) : null;
        if ($tagged === null || ($also !== null && !$also($id))) {
            foreach (['imp_photo_tag', 'imp_photo_player', 'imp_donation', 'imp_photo'] as $table) {
                $this->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE imp_photo_id = ' . $id);
            }
            $media->delete($key);
            return $this->fail("The photo's details couldn't be saved. Please try again.");
        }
        return $this->ok(['PhotoId' => $id, 'Tagged' => $tagged]);
    }

    // -----------------------------------------------------------------------
    // Read
    // -----------------------------------------------------------------------

    /**
     * The photo as seen from [viewerK,viewerP], or null when it isn't visible
     * there. Hidden photos are visible only to the uploader and placement managers.
     */
    public function get(int $photoId, int $viewerK, int $viewerP): ?array
    {
        $r = $this->photoRow($photoId);
        if ($r === null || $r['status'] === 'removed') {
            return null;
        }
        // The viewer must be able to use the scope they look from (role there, IMP on).
        $gate = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $viewerK, $viewerP, ImpAccess::NEED_LIBRARY);
        if ((int) $gate['Status'] !== 0) {
            return null;
        }
        $placements = $this->placementsOf($r);
        $canManage = $this->managesAny($placements);
        $canEdit = $canManage || ($this->actor > 0 && (int) $r['uploader_id'] === $this->actor);
        // canTakeDown()'s rule, from the placements already in hand.
        $canTakeDown = $this->actor > 0
            && (Ork3::$Lib->impaccess->isOrkAdmin($this->actor) || $this->placementRole($this->actor, $placements, true));
        $album = Ork3::$Lib->impalbum->ofPhoto($photoId);
        $placed = $this->placedIn($placements, $viewerK, $viewerP)
            // A manager of [t,0] reviewing a pending share to t sees the active photo from [t,0].
            || ($viewerP === 0 && $r['status'] === 'active' && $this->reviewsPendingShare($this->actor, $photoId, $viewerK));
        if (!$placed || ($r['status'] !== 'active' && !$canEdit)) {
            return null;
        }

        $access = Ork3::$Lib->impaccess;
        $reach = [];
        foreach ($placements as [$pk, $pp]) {
            $scope = $access->resolveScope(ImpAccess::scopeToken($pk, $pp));
            if ($scope !== null) {
                $reach[] = $scope['name'];
            }
        }
        $ownerK = (int) $r['owner_kingdom_id'];
        $ownerP = (int) $r['owner_park_id'];
        $tags = Ork3::$Lib->imptag->tagsFor([$photoId]);

        return [
            'PhotoId' => $photoId,
            'Title' => (string) $r['title'],
            'Description' => (string) $r['description'],
            'ReleaseVersion' => (string) $r['release_version'],
            'CreditRequired' => (int) $r['credit_required'] === 1,
            'Credit' => (string) $r['photographer_credit'],
            'CreditUrl' => (string) $r['photographer_url'],
            'FocalX' => (float) $r['focal_x'],
            'FocalY' => (float) $r['focal_y'],
            'Width' => (int) $r['width'],
            'Height' => (int) $r['height'],
            'Status' => (string) $r['status'],
            'OwnerToken' => ImpAccess::scopeToken($ownerK, $ownerP),
            'OwnerName' => $reach[0] ?? '',
            'UploaderId' => (int) $r['uploader_id'],
            'Tags' => $tags[$photoId] ?? [],
            'Players' => Ork3::$Lib->impphotoplayer->playersFor([$photoId])[$photoId] ?? [],
            'Reach' => $reach,
            'CanEdit' => $canEdit,
            'CanManage' => $canManage,
            // The same rule ImpShare::request() enforces (uploader, or a manager of the highest placement).
            'CanRequestShare' => $gate['Enabled'] && $r['status'] === 'active' && Ork3::$Lib->impshare->canRequest($this->actor, $photoId),
            // Only an active photo goes into a post, and only where the tools are on.
            'CanPost' => $gate['Enabled'] && $r['status'] === 'active',
            // Direct removal and credit correction: managers of a placement (where IMP is on) and ORK admins.
            // Officers who only see the photo from below get "Report" instead.
            'CanTakeDown' => $canTakeDown,
            'CanCorrectCredit' => $canTakeDown,
            // canRemove()'s rule: take down, or the uploader's own photo that no other group was given.
            'CanRemove' => $canTakeDown || $this->ownsUnshared($this->actor, $r, $placements),
            'AlbumId' => $album['AlbumId'] ?? 0,
            'Album' => $album['Name'] ?? '',
        ];
    }

    /**
     * May $uid remove the photo outright or correct its credit? A manager of
     * one of its placements where IMP is on (roles climb from higher scopes),
     * or an ORK admin. Officers who only inherit visibility may not.
     */
    public function canTakeDown(int $uid, int $photoId): bool
    {
        if ($uid <= 0) {
            return false;
        }
        $r = $this->photoRow($photoId);
        if ($r === null || $r['status'] === 'removed') {
            return false;
        }
        return Ork3::$Lib->impaccess->isOrkAdmin($uid) || $this->placementRole($uid, $this->placementsOf($r), true);
    }

    /**
     * May $uid remove the photo? Whoever may take it down, and its uploader
     * while they still hold a role in the group it belongs to and no other
     * group has been given it (no approved share). Correcting the credit stays
     * with canTakeDown().
     */
    public function canRemove(int $uid, int $photoId): bool
    {
        if ($this->canTakeDown($uid, $photoId)) {
            return true;
        }
        $r = $this->photoRow($photoId);
        return $r !== null && $r['status'] !== 'removed' && $this->ownsUnshared($uid, $r, $this->placementsOf($r));
    }

    /** @param list<array{0:int, 1:int}> $placements */
    private function ownsUnshared(int $uid, array $r, array $placements): bool
    {
        return $uid > 0 && (int) $r['uploader_id'] === $uid && count($placements) === 1
            && $this->placementRole($uid, $placements, false);
    }

    /**
     * What a download needs: ['FileKey', 'Title', 'Credit', 'CreditRequired'],
     * or null unless the photo is active. Callers gate access with canServe().
     */
    public function downloadInfo(int $photoId): ?array
    {
        $r = $this->photoRow($photoId);
        if ($r === null || $r['status'] !== 'active') {
            return null;
        }
        return [
            'FileKey' => (string) $this->fileKey($photoId),
            'Title' => (string) $r['title'],
            'Credit' => (string) $r['photographer_credit'],
            'CreditRequired' => (int) $r['credit_required'] === 1,
        ];
    }

    /** Does [k,p] own any photo that hasn't been removed (whether or not Marketing is on there)? */
    public function keptAt(int $k, int $p): bool
    {
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . "imp_photo
              WHERE owner_kingdom_id = :k AND owner_park_id = :p AND status <> 'removed' LIMIT 1",
            ['k' => $k, 'p' => $p]
        ) !== null;
    }

    /** @return list<array{0:int, 1:int}> the owner scope first, then each approved share as [target_kingdom_id, 0] */
    public function placements(int $photoId): array
    {
        $r = $this->photoRow($photoId);
        return $r === null ? [] : $this->placementsOf($r);
    }

    public function isVisible(int $photoId, int $k, int $p, bool $includeHidden = false): bool
    {
        $r = $this->photoRow($photoId);
        if ($r === null || !($r['status'] === 'active' || ($includeHidden && $r['status'] === 'hidden'))) {
            return false;
        }
        return $this->placedIn($this->placementsOf($r), $k, $p);
    }

    /**
     * May $uid receive the photo's bytes (Imp/file)? An active photo: when
     * $uid holds a role (roleFor, which climbs from higher scopes) at one of
     * its placements, or at one of their own scopes from which it is visible
     * (enabled scopes only; ORK admins anywhere). A hidden photo: only managers of a
     * placement and ORK admins, for review. A pending (donated) photo: managers
     * of the group it was given to, where IMP is on. A removed photo: never.
     */
    public function canServe(int $uid, int $photoId): bool
    {
        if ($uid <= 0) {
            return false;
        }
        $r = $this->photoRow($photoId);
        if ($r === null) {
            return Ork3::$Lib->impdonation->mayDecide($uid, $photoId);
        }
        if ($r['status'] !== 'active' && $r['status'] !== 'hidden') {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        if ($access->isOrkAdmin($uid)) {
            return true;
        }
        $placements = $this->placementsOf($r);
        if ($r['status'] === 'hidden') {
            foreach ($placements as [$k, $p]) {
                if ($access->isManager($uid, $k, $p)) {
                    return true;
                }
            }
            return false;
        }
        // A role at a placement itself, including one that climbs from a higher
        // scope (a kingdom officer at one of its parks, a parent-kingdom officer
        // in a principality): the same roleFor() the pages gate on.
        if ($this->placementRole($uid, $placements, false)) {
            return true;
        }
        // A role at one of $uid's own scopes from which the photo is visible down the ladder.
        foreach ($access->myScopes($uid) as $s) {
            if ($this->placedIn($placements, (int) $s['kingdom_id'], (int) $s['park_id'])) {
                return true;
            }
        }
        // Reviewers of a pending share to their kingdom-level scope see what they approve.
        foreach ($this->pendingShareTargets($photoId) as $t) {
            if ($this->reviewsPendingShare($uid, $photoId, $t)) {
                return true;
            }
        }
        return false;
    }

    /**
     * May $uid see the photo because it is theirs, with no role anywhere? The
     * player who donated it, while it waits or is in the library, and a player
     * tagged in it, while it is in the library. For looking only (thumb and
     * display sizes): downloads and the full-size file stay with canServe().
     */
    public function canServeOwn(int $uid, int $photoId): bool
    {
        if ($uid <= 0 || $photoId <= 0) {
            return false;
        }
        $px = DB_PREFIX;
        return $this->row(
            "SELECT 1 AS hit FROM {$px}imp_photo ph
              WHERE ph.imp_photo_id = :id AND (
                    (ph.status IN ('active', 'pending') AND ph.uploader_id = :uid
                     AND EXISTS (SELECT 1 FROM {$px}imp_donation dn WHERE dn.imp_photo_id = ph.imp_photo_id))
                 OR (ph.status = 'active'
                     AND EXISTS (SELECT 1 FROM {$px}imp_photo_player pl
                                  WHERE pl.imp_photo_id = ph.imp_photo_id AND pl.mundane_id = :uid2 AND pl.status = 'tagged')))",
            ['id' => $photoId, 'uid' => $uid, 'uid2' => $uid]
        ) !== null;
    }

    /**
     * Does $uid hold a role (a manager role with $managerOnly) at one of the
     * photo's placements where IMP is on? Roles come from roleFor(), so they
     * climb: a kingdom officer holds one at each of its parks, a parent-kingdom
     * officer at each principality. False for removed or unknown photos.
     */
    public function holdsPlacementRole(int $uid, int $photoId, bool $managerOnly = false): bool
    {
        $r = $this->photoRow($photoId);
        return $r !== null && $r['status'] !== 'removed' && $this->placementRole($uid, $this->placementsOf($r), $managerOnly);
    }

    /** @param list<array{0:int, 1:int}> $placements */
    private function placementRole(int $uid, array $placements, bool $managerOnly): bool
    {
        if ($uid <= 0) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        foreach ($placements as [$k, $p]) {
            if (!$access->isEnabled((int) $k, (int) $p)) {
                continue;
            }
            $role = $access->roleFor($uid, (int) $k, (int) $p);
            if ($role === 'manager' || (!$managerOnly && $role !== null)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<int> target_kingdom_id of each pending share of the photo (0 = Amtgard) */
    private function pendingShareTargets(int $photoId): array
    {
        $out = [];
        foreach ($this->rows('SELECT target_kingdom_id FROM ' . DB_PREFIX . "imp_share WHERE imp_photo_id = {$photoId} AND status = 'pending'") as $row) {
            $out[] = (int) $row['target_kingdom_id'];
        }
        return $out;
    }

    /**
     * Is $uid a manager of [t,0], where IMP is on, with a share of the photo
     * pending there? Lets the reviewer see the photo before approving it.
     */
    private function reviewsPendingShare(int $uid, int $photoId, int $t): bool
    {
        if ($uid <= 0 || $t < 0 || !in_array($t, $this->pendingShareTargets($photoId), true)) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        return $access->isEnabled($t, 0) && $access->isManager($uid, $t, 0);
    }

    /** The stored file key (for ImpMedia::path), or null for an unknown photo. Callers gate access first. */
    public function fileKey(int $photoId): ?string
    {
        if ($photoId <= 0) {
            return null;
        }
        $r = $this->row('SELECT file_key FROM ' . DB_PREFIX . 'imp_photo WHERE imp_photo_id = ' . $photoId);
        return $r === null ? null : (string) $r['file_key'];
    }

    /**
     * The visibility rule as SQL over imp_photo `ph`: owned by a rung of
     * [k,p]'s ladder, or shared (approved) into one of its kingdoms.
     *
     * @return array{0:string, 1:array<string, int>} [condition, bind]
     */
    public function visibleSql(int $k, int $p): array
    {
        $px = DB_PREFIX;
        $bind = [];
        $owner = [];
        $kingdoms = [];
        foreach (Ork3::$Lib->impaccess->ancestors($k, $p) as $i => [$ak, $ap]) {
            $owner[] = "(ph.owner_kingdom_id = :ak{$i} AND ph.owner_park_id = :ap{$i})";
            $bind["ak{$i}"] = (int) $ak;
            $bind["ap{$i}"] = (int) $ap;
            if ((int) $ap === 0) {
                $kingdoms[] = ":sk{$i}";
                $bind["sk{$i}"] = (int) $ak;
            }
        }
        $sql = implode(' OR ', $owner);
        if ($kingdoms) {
            $sql .= " OR EXISTS (SELECT 1 FROM {$px}imp_share s
                                  WHERE s.imp_photo_id = ph.imp_photo_id AND s.status = 'approved'
                                    AND s.target_kingdom_id IN (" . implode(',', $kingdoms) . '))';
        }
        return [$sql, $bind];
    }

    /**
     * The words of a search, each with the forms to look for: a plain English
     * plural also finds the singular ("shields" -> "shield"), and a word in y
     * its plural ("party" -> "parties"). Matching is by substring, so a
     * singular already finds its own plural. At most SEARCH_WORDS words.
     *
     * @return list<list<string>>
     */
    public static function searchWords(string $q): array
    {
        $out = [];
        foreach (array_slice(preg_split('/[\s,]+/u', mb_strtolower(trim($q)), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, self::SEARCH_WORDS) as $w) {
            $forms = [$w];
            if (mb_strlen($w) > 4 && str_ends_with($w, 'ies')) {
                $forms[] = mb_substr($w, 0, -3) . 'y';
            } elseif (mb_strlen($w) > 4 && preg_match('/(?:s|x|z|ch|sh)es$/u', $w) === 1) {
                // "matches" -> "match", but also "horses" -> "horse".
                $forms = [mb_substr($w, 0, -2), mb_substr($w, 0, -1)];
            } elseif (mb_strlen($w) > 3 && preg_match('/[^su]s$/u', $w) === 1) {
                $forms = [mb_substr($w, 0, -1)];
            } elseif (mb_strlen($w) > 3 && preg_match('/[^aeiou]y$/u', $w) === 1) {
                $forms[] = mb_substr($w, 0, -1) . 'ies';
            }
            $out[] = $forms;
        }
        return $out;
    }

    /**
     * Active photos visible from [k,p].
     *
     * $f: q (every word must appear in the title, description, credit, album
     * name, a tag or a tagged player's persona, in any order), players (ids, all
     * tagged in it), tags (every one must match), credit
     * ('required'|'optional'|''), level ('amtgard'|'kingdom'|'park'|''), mine
     * (bool: uploaded by the actor), press (bool: Press Use granted and not
     * withdrawn), album (an album id), event (an event id: every album of that
     * event), shape ('portrait'|'landscape'|'square'|''), sort ('newest',
     * the default, |'oldest'|'title').
     *
     * The actor must be able to use [k,p] (a role there, IMP on); otherwise
     * Status 3 with no photos.
     *
     * @return array{Status:int, Error:string, Photos: list<array<string, mixed>>, Total: int}
     */
    public function search(int $k, int $p, array $f, int $page = 1, int $per = 48): array
    {
        $gate = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_LIBRARY);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error'], 'Photos' => [], 'Total' => 0];
        }
        $px = DB_PREFIX;
        $page = max(1, $page);
        $per = max(1, min(100, $per));
        [$visible, $bind] = $this->visibleSql($k, $p);
        $where = ["ph.status = 'active'", "({$visible})"];

        foreach (self::searchWords((string) ($f['q'] ?? '')) as $i => $forms) {
            $any = [];
            foreach ($forms as $j => $form) {
                $bind["q{$i}_{$j}"] = '%' . addcslashes($form, '\\%_') . '%';
                $any[] = "CONCAT_WS(' ', ph.title, ph.description, ph.photographer_credit) LIKE :q{$i}_{$j}";
                $bind["qa{$i}_{$j}"] = $bind["q{$i}_{$j}"];
                $any[] = "EXISTS (SELECT 1 FROM {$px}imp_album_photo qap JOIN {$px}imp_album qa ON qa.imp_album_id = qap.imp_album_id
                                   WHERE qap.imp_photo_id = ph.imp_photo_id AND qa.name LIKE :qa{$i}_{$j})";
                $bind["qp{$i}_{$j}"] = $bind["q{$i}_{$j}"];
                $any[] = "EXISTS (SELECT 1 FROM {$px}imp_photo_player qpl JOIN {$px}mundane qm ON qm.mundane_id = qpl.mundane_id
                                   WHERE qpl.imp_photo_id = ph.imp_photo_id AND qpl.status = 'tagged' AND qm.persona LIKE :qp{$i}_{$j})";
                $tagQ = ImpTag::normalize($form);
                if ($tagQ !== '') {
                    $bind["qt{$i}_{$j}"] = '%' . $tagQ . '%';
                    $any[] = "EXISTS (SELECT 1 FROM {$px}imp_photo_tag qpt JOIN {$px}imp_tag qt ON qt.imp_tag_id = qpt.imp_tag_id
                                       WHERE qpt.imp_photo_id = ph.imp_photo_id AND qt.name LIKE :qt{$i}_{$j})";
                }
            }
            $where[] = '(' . implode(' OR ', $any) . ')';
        }

        $tags = [];
        foreach ((array) ($f['tags'] ?? []) as $t) {
            $t = ImpTag::normalize((string) $t);
            if ($t !== '') {
                $tags[$t] = true;
            }
        }
        foreach (array_keys($tags) as $i => $t) {
            $bind["tg{$i}"] = $t;
            $where[] = "EXISTS (SELECT 1 FROM {$px}imp_photo_tag fpt JOIN {$px}imp_tag ft ON ft.imp_tag_id = fpt.imp_tag_id
                                 WHERE fpt.imp_photo_id = ph.imp_photo_id AND ft.name = :tg{$i})";
        }

        foreach (array_slice(ImpPhotoPlayer::ids($f['players'] ?? []), 0, ImpPhotoPlayer::MAX_PER_PHOTO) as $playerId) {
            $where[] = "EXISTS (SELECT 1 FROM {$px}imp_photo_player fpl WHERE fpl.imp_photo_id = ph.imp_photo_id
                                 AND fpl.mundane_id = {$playerId} AND fpl.status = 'tagged')";
        }

        $credit = (string) ($f['credit'] ?? '');
        if ($credit === 'required' || $credit === 'optional') {
            $where[] = 'ph.credit_required = ' . ($credit === 'required' ? 1 : 0);
        }
        $where[] = match ((string) ($f['level'] ?? '')) {
            'amtgard' => 'ph.owner_kingdom_id = 0 AND ph.owner_park_id = 0',
            'kingdom' => 'ph.owner_kingdom_id > 0 AND ph.owner_park_id = 0',
            'park' => 'ph.owner_park_id > 0',
            default => '1 = 1',
        };
        if (!empty($f['mine'])) {
            $where[] = 'ph.uploader_id = ' . (int) $this->actor;
        }
        // Press Use granted (presskit-design S5): a withdrawn grant (granted = 0) leaves the filter.
        if (!empty($f['press'])) {
            $where[] = "EXISTS (SELECT 1 FROM {$px}imp_photo_press pp WHERE pp.imp_photo_id = ph.imp_photo_id AND pp.granted = 1)";
        }

        $albumId = (int) ($f['album'] ?? 0);
        $eventId = (int) ($f['event'] ?? 0);
        if ($albumId > 0 || $eventId > 0) {
            $which = $albumId > 0 ? "fa.imp_album_id = {$albumId}" : "fa.event_id = {$eventId}";
            $where[] = "EXISTS (SELECT 1 FROM {$px}imp_album_photo fap JOIN {$px}imp_album fa ON fa.imp_album_id = fap.imp_album_id
                                 WHERE fap.imp_photo_id = ph.imp_photo_id AND {$which})";
        }
        // Within 10% of even counts as square.
        $where[] = match ((string) ($f['shape'] ?? '')) {
            'portrait' => 'ph.height > ph.width * 1.1',
            'landscape' => 'ph.width > ph.height * 1.1',
            'square' => 'ph.height <= ph.width * 1.1 AND ph.width <= ph.height * 1.1',
            default => '1 = 1',
        };
        $order = match ((string) ($f['sort'] ?? '')) {
            'oldest' => 'ph.created_at ASC, ph.imp_photo_id ASC',
            'title' => 'ph.title ASC, ph.imp_photo_id ASC',
            default => 'ph.created_at DESC, ph.imp_photo_id DESC',
        };

        $sqlWhere = implode(' AND ', $where);
        $offset = ($page - 1) * $per;
        $rows = $this->rows(
            "SELECT ph.imp_photo_id, ph.owner_kingdom_id, ph.owner_park_id, ph.uploader_id, ph.title,
                    ph.credit_required, ph.photographer_credit, ph.focal_x, ph.focal_y, ph.width, ph.height,
                    ph.created_at, COUNT(*) OVER () AS total_rows
               FROM {$px}imp_photo ph
              WHERE {$sqlWhere}
              ORDER BY {$order}
              LIMIT {$per} OFFSET {$offset}",
            $bind
        );
        if ($rows) {
            $total = (int) $rows[0]['total_rows'];
        } elseif ($page > 1) {
            // Past the last page: the window count has no row to ride on.
            $c = $this->row("SELECT COUNT(*) AS n FROM {$px}imp_photo ph WHERE {$sqlWhere}", $bind);
            $total = $c === null ? 0 : (int) $c['n'];
        } else {
            $total = 0;
        }

        $tagMap = Ork3::$Lib->imptag->tagsFor(array_map(static fn (array $r): int => (int) $r['imp_photo_id'], $rows));
        $photos = array_map(static fn (array $r): array => [
            'PhotoId' => (int) $r['imp_photo_id'],
            'Title' => (string) $r['title'],
            'CreditRequired' => (int) $r['credit_required'] === 1,
            'Credit' => (string) $r['photographer_credit'],
            'FocalX' => (float) $r['focal_x'],
            'FocalY' => (float) $r['focal_y'],
            'Width' => (int) $r['width'],
            'Height' => (int) $r['height'],
            'OwnerToken' => ImpAccess::scopeToken((int) $r['owner_kingdom_id'], (int) $r['owner_park_id']),
            'UploaderId' => (int) $r['uploader_id'],
            'Tags' => $tagMap[(int) $r['imp_photo_id']] ?? [],
            'CreatedAt' => (string) $r['created_at'],
        ], $rows);

        return $this->ok(['Photos' => $photos, 'Total' => $total]);
    }

    // -----------------------------------------------------------------------
    // Edit
    // -----------------------------------------------------------------------

    /**
     * Change Title, Description, Tags, Players (ids), FocalX/FocalY, AddTags (added to the
     * tags it has) and AlbumId (0 = no album); every other key
     * (credit choice, release terms, photographer credit) is ignored. Allowed
     * for a manager of a placement where IMP is on, the uploader while they
     * still hold a role at such a placement, and ORK admins.
     */
    public function update(int $photoId, array $in): array
    {
        $r = $this->photoRow($photoId);
        if ($r === null || $r['status'] === 'removed') {
            return $this->fail('Unknown photo.');
        }
        // The uploader or a placement manager, and only while they still hold a
        // role at a placement where IMP is on (ORK admins: always).
        $placements = $this->placementsOf($r);
        $isUploader = $this->actor > 0 && (int) $r['uploader_id'] === $this->actor;
        $allowed = Ork3::$Lib->impaccess->isOrkAdmin($this->actor)
            || $this->placementRole($this->actor, $placements, true)
            || ($isUploader && $this->placementRole($this->actor, $placements, false));
        if (!$allowed) {
            return $this->denied();
        }
        if (array_key_exists('Tags', $in) && count(ImpTag::distinct((array) $in['Tags'])) > self::MAX_TAGS) {
            return $this->fail(self::E_TAGS);
        }
        if (array_key_exists('AddTags', $in)) {
            $in['Tags'] = array_merge(Ork3::$Lib->imptag->tagsFor([$photoId])[$photoId] ?? [], (array) $in['AddTags']);
            if (count(ImpTag::distinct($in['Tags'])) > self::MAX_TAGS) {
                return $this->fail('That would make more than ' . self::MAX_TAGS . ' tags.');
            }
        }
        if (array_key_exists('Players', $in) && count(ImpPhotoPlayer::ids($in['Players'])) > ImpPhotoPlayer::MAX_PER_PHOTO) {
            return $this->fail(ImpPhotoPlayer::E_MAX);
        }
        $albumId = (int) ($in['AlbumId'] ?? 0);
        if ($albumId > 0 && !Ork3::$Lib->impalbum->belongsTo($albumId, (int) $r['owner_kingdom_id'], (int) $r['owner_park_id'])) {
            return $this->fail(self::E_ALBUM);
        }

        $set = [];
        $bind = [];
        $prior = [];
        $post = [];
        if (array_key_exists('Title', $in)) {
            $title = $this->clip((string) $in['Title'], self::TITLE_MAX);
            if ($title === '') {
                return $this->fail('Add a title.');
            }
            $set[] = 'title = :title';
            $bind['title'] = $title;
            [$prior['title'], $post['title']] = [(string) $r['title'], $title];
        }
        if (array_key_exists('Description', $in)) {
            $set[] = 'description = :descr';
            $bind['descr'] = trim((string) $in['Description']);
            if (mb_strlen($bind['descr']) > self::DESCRIPTION_MAX) {
                return $this->fail(self::E_DESCRIPTION);
            }
            [$prior['description'], $post['description']] = [(string) $r['description'], $bind['descr']];
        }
        foreach (['FocalX' => 'focal_x', 'FocalY' => 'focal_y'] as $key => $col) {
            if (array_key_exists($key, $in)) {
                $set[] = "{$col} = :{$col}";
                $bind[$col] = self::focal($in[$key]);
                [$prior[$col], $post[$col]] = [(float) $r[$col], $bind[$col]];
            }
        }

        if ($set) {
            $set[] = 'updated_at = NOW()';
            if (!$this->exec('UPDATE ' . DB_PREFIX . 'imp_photo SET ' . implode(', ', $set) . ' WHERE imp_photo_id = ' . $photoId, $bind)) {
                return $this->fail('Could not save the photo.');
            }
        }
        $tagError = '';
        if (array_key_exists('Tags', $in)) {
            $before = Ork3::$Lib->imptag->tagsFor([$photoId])[$photoId] ?? [];
            if ($this->tag($photoId, $in['Tags'])) {
                $prior['tags'] = $before;
                $post['tags'] = Ork3::$Lib->imptag->tagsFor([$photoId])[$photoId] ?? [];
            } else {
                $tagError = $set ? "Your other changes were saved, but the tags couldn't be updated."
                    : "The tags couldn't be updated. Please try again.";
            }
        }
        $playerError = '';
        if (array_key_exists('Players', $in)) {
            $people = Ork3::$Lib->impphotoplayer;
            $people->setActor($this->actor);
            $names = static fn (): array => array_column($people->playersFor([$photoId])[$photoId] ?? [], 'Id');
            $was = $names();
            $added = $people->set($photoId, ImpPhotoPlayer::ids($in['Players']));
            if ($added === null) {
                $playerError = "The people in it couldn't be updated. Please try again.";
            } else {
                [$prior['players'], $post['players']] = [$was, $names()];
                if ($r['status'] === 'active') {
                    $people->notifyTagged($added, (int) $r['owner_kingdom_id'], (int) $r['owner_park_id'], $this->actor);
                }
            }
        }
        $albumError = '';
        if (array_key_exists('AlbumId', $in)) {
            $was = (int) (Ork3::$Lib->impalbum->ofPhoto($photoId)['AlbumId'] ?? 0);
            if ($this->toAlbum($photoId, $albumId)) {
                [$prior['album'], $post['album']] = [$was, $albumId];
            } else {
                $albumError = "The album couldn't be changed. Please try again.";
            }
        }
        // Audit whatever was written, even when the tag replace then failed.
        if ($post) {
            $this->audit('updatePhoto', ['imp_photo_id' => $photoId], 'imp_photo', $photoId, $prior, $post);
        }
        $error = trim(implode(' ', array_filter([$tagError, $playerError, $albumError])));
        return $error === '' ? $this->ok(['PhotoId' => $photoId]) : $this->fail($error);
    }

    /**
     * Correct a wrong photographer credit. Managers of a placement where IMP
     * is on and ORK admins only (canTakeDown), with a reason; audited with the
     * old and new credit. The credit choice (credit_required) and the release
     * terms never change.
     */
    public function correctCredit(int $photoId, string $credit, string $reason): array
    {
        $r = $this->photoRow($photoId);
        if ($r === null || $r['status'] === 'removed') {
            return $this->fail('Unknown photo.');
        }
        if (!$this->canTakeDown($this->actor, $photoId)) {
            return $this->denied();
        }
        $credit = $this->clip($credit, self::CREDIT_MAX);
        if ($credit === '') {
            return $this->fail(self::E_CREDIT);
        }
        $reason = $this->clip($reason, self::CREDIT_REASON_MAX);
        if ($reason === '') {
            return $this->fail('Say why the credit is changing.');
        }
        $old = (string) $r['photographer_credit'];
        if ($credit === $old) {
            return $this->ok(['PhotoId' => $photoId, 'Credit' => $credit]);
        }
        // The link named the old credit's person, so it goes with it.
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_photo SET photographer_credit = :credit, photographer_url = \'\', updated_at = NOW() WHERE imp_photo_id = ' . $photoId,
            ['credit' => $credit]
        )) {
            return $this->fail("The credit couldn't be saved. Please try again.");
        }
        $this->audit(
            'correctCredit',
            ['imp_photo_id' => $photoId, 'reason' => $reason],
            'imp_photo',
            $photoId,
            ['photographer_credit' => $old, 'photographer_url' => (string) $r['photographer_url']],
            ['photographer_credit' => $credit, 'reason' => $reason]
        );
        $this->pushCredit($photoId);
        return $this->ok(['PhotoId' => $photoId, 'Credit' => $credit]);
    }

    /**
     * After a credit correction is written, tell every shipped Marketing
     * module (ImpSuite::photoCreditChanged) so the Planner rewrites the credit
     * lines made from this photo. A module failure is logged and never undoes
     * the correction.
     */
    private function pushCredit(int $photoId): void
    {
        try {
            $suite = Ork3::$Lib->impsuite;
            $prev = $suite->actor();
            $suite->setActor($this->actor);
            try {
                $suite->photoCreditChanged($photoId);
            } finally {
                $suite->setActor($prev);
            }
        } catch (\Throwable $e) {
            error_log('ImpPhoto: photoCreditChanged(' . $photoId . ') failed: ' . $e->getMessage());
        }
    }

    // -----------------------------------------------------------------------
    // File sweep (bin/imp-sweep-files.php)
    // -----------------------------------------------------------------------

    /**
     * Compare the stored files with the photo rows. Reports (and with $apply,
     * deletes) the files of removed photos and files no row names that are
     * older than ORPHAN_MIN_AGE_HOURS; reports active or hidden photos whose
     * master is missing. CLI (or an ORK admin) only.
     *
     * @return array{Status:int, Error:string, Applied?:bool, Removed?:list<array>, Orphans?:list<array>, Missing?:list<array>, Failed?:list<string>}
     */
    public function fileSweep(bool $apply): array
    {
        if (PHP_SAPI !== 'cli' && !Ork3::$Lib->impaccess->isOrkAdmin($this->actor)) {
            return $this->denied();
        }
        $media = Ork3::$Lib->impmedia;
        $disk = $media->storedFiles();
        $rows = [];
        foreach ($this->rows('SELECT imp_photo_id, file_key, status FROM ' . DB_PREFIX . 'imp_photo') as $r) {
            $rows[(string) $r['file_key']] = ['PhotoId' => (int) $r['imp_photo_id'], 'Status' => (string) $r['status']];
        }
        $cutoff = time() - self::ORPHAN_MIN_AGE_HOURS * 3600;
        $removed = [];
        $orphans = [];
        $missing = [];
        $failed = [];
        foreach ($disk as $key => $files) {
            $row = $rows[$key] ?? null;
            if ($row !== null && $row['Status'] !== 'removed') {
                continue;
            }
            if ($row === null && max(array_column($files, 'mtime')) > $cutoff) {
                continue; // maybe an upload still saving its row
            }
            $entry = ['FileKey' => $key, 'Files' => count($files)] + ($row === null ? [] : ['PhotoId' => $row['PhotoId']]);
            if ($row === null) {
                $orphans[] = $entry;
            } else {
                $removed[] = $entry;
            }
            if ($apply) {
                foreach ($media->delete($key) as $f) {
                    $failed[] = $f;
                }
            }
        }
        foreach ($rows as $key => $row) {
            if ($row['Status'] !== 'removed' && $media->path($key, 'master') === null) {
                $missing[] = ['PhotoId' => $row['PhotoId'], 'FileKey' => $key, 'Status' => $row['Status']];
            }
        }
        return $this->ok(['Applied' => $apply, 'Removed' => $removed, 'Orphans' => $orphans, 'Missing' => $missing, 'Failed' => $failed]);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** Photos $uid uploaded in the last UPLOAD_WINDOW_HOURS, whatever their status now. */
    private function recentUploads(int $uid): int
    {
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_photo
              WHERE uploader_id = ' . $uid . ' AND created_at > NOW() - INTERVAL ' . self::UPLOAD_WINDOW_HOURS . ' HOUR'
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /**
     * The photo's row; null for an unknown photo and for a pending donation,
     * which no library rule may reach.
     *
     * @return array<string, mixed>|null
     */
    private function photoRow(int $photoId): ?array
    {
        if ($photoId <= 0) {
            return null;
        }
        return $this->row(
            'SELECT imp_photo_id, owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version,
                    credit_required, photographer_credit, photographer_url, focal_x, focal_y, width, height, status
               FROM ' . DB_PREFIX . 'imp_photo WHERE status <> \'pending\' AND imp_photo_id = ' . $photoId
        );
    }

    /** @return list<array{0:int, 1:int}> */
    private function placementsOf(array $r): array
    {
        $out = [[(int) $r['owner_kingdom_id'], (int) $r['owner_park_id']]];
        $shares = $this->rows(
            'SELECT DISTINCT target_kingdom_id FROM ' . DB_PREFIX . "imp_share
              WHERE imp_photo_id = " . (int) $r['imp_photo_id'] . " AND status = 'approved'
              ORDER BY target_kingdom_id"
        );
        foreach ($shares as $s) {
            $pair = [(int) $s['target_kingdom_id'], 0];
            if (!in_array($pair, $out, true)) {
                $out[] = $pair;
            }
        }
        return $out;
    }

    /** True when one of $placements is [k,p] or an ancestor of it. */
    private function placedIn(array $placements, int $k, int $p): bool
    {
        foreach (Ork3::$Lib->impaccess->ancestors($k, $p) as $rung) {
            if (in_array([(int) $rung[0], (int) $rung[1]], $placements, true)) {
                return true;
            }
        }
        return false;
    }

    private function managesAny(array $placements): bool
    {
        if ($this->actor <= 0) {
            return false;
        }
        foreach ($placements as [$k, $p]) {
            if (Ork3::$Lib->impaccess->isManager($this->actor, $k, $p)) {
                return true;
            }
        }
        return false;
    }

    /** [k,p] names a real scope: Amtgard, a kingdom, or a park inside that kingdom. */
    private function realScope(int $k, int $p): bool
    {
        if ($k === 0 && $p === 0) {
            return true;
        }
        $s = Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($k, $p));
        return $s !== null && $s['kingdom_id'] === $k;
    }

    private function tag(int $photoId, $names): bool
    {
        $tags = Ork3::$Lib->imptag;
        $tags->setActor($this->actor);
        return $tags->setPhotoTags($photoId, array_values(array_filter((array) $names, 'is_scalar')));
    }

    private function toAlbum(int $photoId, int $albumId): bool
    {
        $albums = Ork3::$Lib->impalbum;
        $albums->setActor($this->actor);
        return $albums->place($photoId, $albumId);
    }

    private function personaOf(int $uid): string
    {
        $m = $this->row('SELECT persona, given_name, surname FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $uid);
        if ($m === null) {
            return '';
        }
        $persona = trim((string) $m['persona']);
        return $persona !== '' ? $persona : trim((string) $m['given_name'] . ' ' . (string) $m['surname']);
    }

    private function clip(string $s, int $max): string
    {
        return trim(mb_substr(trim($s), 0, $max));
    }

    /** bool-ish input -> bool; null when absent or unreadable. */
    private static function flag($v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if ($v === 1 || $v === 0 || $v === '1' || $v === '0') {
            return (bool) (int) $v;
        }
        if ($v === 'true' || $v === 'false') {
            return $v === 'true';
        }
        return null;
    }

    /** Focal coordinate clamped to 0..1; 0.5 when absent or not numeric. */
    private static function focal($v): float
    {
        if (!is_numeric($v)) {
            return 0.5;
        }
        return round(max(0.0, min(1.0, (float) $v)), 4);
    }
}
