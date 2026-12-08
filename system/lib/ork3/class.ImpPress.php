<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP Press Kit items (presskit-design 4.3, 4.4, 5.7; spec 5.6 "Changes").
 *
 * Item types: fact sheet, press release, statement (text, with a live `body`
 * and an edit-in-progress `draft_body`), press photo (a link to a library
 * photo plus a caption: no photo bytes are ever copied into the kit), and
 * uploaded document or graphic files with numbered versions. There is no
 * About item type: the About text is Brand's.
 *
 * Who may do what (4.4): any IMP role at the item's own scope (IMP on there)
 * drafts, uploads and adds photos; only managers publish at Public or change
 * a Public item (stored audience public, status not draft). A non-manager
 * asking for Public lands at team with a request for an officer.
 *
 * show_until and review_by are DATE NULL and written only as
 * NULLIF(:v, ''): '' clears them (spec Ruling R45).
 *
 * Lifecycle (publish, archive, delete ...), attention and the cross-module
 * provides are added by later tasks on this class.
 */
class ImpPress
{
    use ImpDb;

    public const TYPES = ['factsheet', 'release', 'statement', 'photo', 'document', 'graphic'];
    public const TEXT_TYPES = ['factsheet', 'release', 'statement'];
    public const SINGLETONS = ['factsheet'];
    public const AUDIENCES = ['team', 'players', 'public'];
    public const REVIEW_DAYS = 180;
    public const RELEASE_SHOW_DAYS = 90;
    public const EVENT_SHOW_DAYS = 30;

    private const ATTEST_GRAPHIC = 'This is not a photograph of people. Photos go through the Photo Library.';
    private const ATTEST_DOCUMENT = 'Any photos in this file follow the Photo Library rules: no one under 18, everyone pictured agreed, credits shown.';

    private const NOTE_MAX = 200;
    private const MB = 1048576;

    private const E_TYPE = 'Unknown item type.';
    private const E_FOUND = 'That press kit item could not be found.';
    private const E_PUBLIC = 'Only an officer can change a public item.';
    private const E_SHOW_BELOW = 'Only an officer can choose what shows on the pages below.';
    private const E_TITLE = 'Add a title.';
    private const E_TITLE_LONG = 'Keep the title to 160 characters.';
    private const E_SUMMARY = 'Add a one-line description.';
    private const E_SUMMARY_LONG = 'Keep the one-line description to 240 characters.';
    private const E_ATTEST = 'Confirm the statement to upload.';
    private const E_NOTE = "Say what changed, like 'New park day time'.";
    private const E_NOTE_LONG = 'Keep the note to 200 characters.';
    private const E_FAMILY_DOC = 'A new version must be a document too: PDF, DOCX or ODT.';
    private const E_FAMILY_GRAPHIC = 'A new version must be an image too: PNG, JPEG or WebP.';
    private const E_QUOTA = 'Your press kit is full (%s MB). Delete old versions to make room, or ask an ORK admin to raise the limit.';
    private const E_SAVE = "The item couldn't be saved. Please try again.";
    private const E_DATE = 'Choose a real date, or leave it blank.';
    private const E_AUDIENCE = 'Choose who can see this item.';
    private const E_PHOTO_AUDIENCE = 'A press photo is for the team or the public.';
    private const E_PHOTO_GONE = 'This photo is no longer available.';
    private const E_PHOTO_DUP = 'That photo is already in this press kit.';
    private const E_CAPTION_ONLY = 'Only a press photo has a caption.';
    private const E_VERSION_CURRENT = "The current version can't be deleted. Upload a new version first.";
    private const E_VERSION_FOUND = 'That version could not be found.';
    private const E_FILE_ITEM = 'Only documents and graphics have file versions.';

    private const NOTICE_REQUEST = 'Saved for the team. An officer needs to make it public.';
    private const NOTICE_CONSENT = 'Saved for the team. It can go public once the uploader gives press use consent.';

    private const BLOCK_TEXT = [
        'photo_removed' => 'Removed from the library on {date}',
        'photo_hidden' => 'Hidden in the library while a report is reviewed',
        'press_withdrawn' => 'The uploader withdrew press use on {date}',
        'no_press_consent' => 'No press use consent. Ask the uploader.',
        'contains_removed_photo' => 'Contains a photo that was taken down. Re-export from Print Studio.',
    ];

    /** Scope lookups for the life of one call. @var array<string, array|null> */
    private array $scopeCache = [];

    /** Role checks at item scopes for the current actor. @var array<string, string|null> */
    private array $roleCache = [];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    public function setActor(int $uid): void
    {
        $this->actor = $uid;
        $this->roleCache = [];
    }

    /** The upload attestation for a file family: 'graphic' or 'document'. */
    public static function attestationText(string $family): string
    {
        return $family === 'graphic' ? self::ATTEST_GRAPHIC : self::ATTEST_DOCUMENT;
    }

    // =======================================================================
    // Reads
    // =======================================================================

    /**
     * May $uid see the team side of [k,p]'s kit? ORK admins; or a scope T in
     * myScopes($uid), IMP on there, that is [k,p] or below it (items flow
     * down) or above it (marketing Ruling 1).
     */
    public function canViewTeam(int $uid, int $k, int $p): bool
    {
        if ($uid <= 0 || $this->scope($k, $p) === null) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        if ($access->isManager($uid, 0, 0)) {
            return true;
        }
        $ladder = $access->ancestors($k, $p);
        foreach ($access->myScopes($uid) as $t) {
            if (empty($t['enabled'])) {
                continue;
            }
            $tk = (int) $t['kingdom_id'];
            $tp = (int) $t['park_id'];
            if (self::onLadder([$tk, $tp], $ladder) || self::onLadder([$k, $p], $access->ancestors($tk, $tp))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The scope's own non-deleted items, newest change first, for its team
     * (NEED_VIEW at [k,p]). Inherited stays empty until the second wave.
     *
     * @return array{Status:int, Error:string, Items?:list<array>, Inherited?:list<array>}
     */
    public function teamList(int $k, int $p): array
    {
        $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
        if ((int) $chk['Status'] !== 0) {
            return ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
        }
        $rows = $this->itemRows(self::scopeSql('i', $k, $p) . " AND i.status <> 'deleted'");
        return $this->ok(['Items' => $this->buildItems($rows, false), 'Inherited' => []]);
    }

    /**
     * One item as the team sees it from [viewerK, viewerP]; null when the
     * actor may not see it there. Own items need canViewTeam at the viewer
     * scope; an ancestor's item is shown read-only while it is live and its
     * rung is on. Adds Body, DraftBody, Versions and, for a photo, Photo.
     */
    public function get(int $itemId, int $viewerK, int $viewerP): ?array
    {
        if ($itemId <= 0 || !$this->canViewTeam($this->actor, $viewerK, $viewerP)) {
            return null;
        }
        $rows = $this->itemRows("i.imp_press_item_id = {$itemId} AND i.status <> 'deleted'");
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $inherited = false;
        if (!self::inScope($row, $viewerK, $viewerP)) {
            $access = Ork3::$Lib->impaccess;
            $rung = null;
            foreach (array_slice($access->ancestors($viewerK, $viewerP), 1) as [$ak, $ap]) {
                if (self::inScope($row, $ak, $ap)) {
                    $rung = [$ak, $ap];
                    break;
                }
            }
            $clock = $this->clock();
            if ($rung === null || !$access->isEnabled($rung[0], $rung[1])
                || ImpPressText::effectiveState($row, $clock['today'], $clock['now']) !== 'live') {
                return null;
            }
            $inherited = true;
        }

        $item = $this->buildItems([$row], $inherited)[0];
        $item['Body'] = ImpPressText::decodeBody((string) $row['body']);
        $item['DraftBody'] = $inherited ? [] : ImpPressText::decodeBody((string) $row['draft_body']);
        $item['Versions'] = $this->versionsOut($row);
        if ((string) $row['type'] === 'photo') {
            $item['Photo'] = [
                'PhotoId' => (int) $row['imp_photo_id'],
                'Title' => (string) ($row['ph_title'] ?? ''),
                'Credit' => (string) ($row['ph_credit'] ?? ''),
                'CreditRequired' => (int) ($row['ph_credit_required'] ?? 0) === 1,
                'Width' => (int) ($row['ph_width'] ?? 0),
                'Height' => (int) ($row['ph_height'] ?? 0),
                'Status' => (string) ($row['ph_status'] ?? 'removed'),
                'PressGranted' => (int) ($row['pp_granted'] ?? 0) === 1,
            ];
        }
        return $item;
    }

    // =======================================================================
    // Writes
    // =======================================================================

    /**
     * Create ($itemId 0) or update a text draft. $in: Title, Summary, Body
     * (array per presskit-design 3.1), ShowUntil, ReviewBy, NamesOfficers.
     * A singleton type with $itemId 0 updates the scope's existing one. On a
     * Public item the title and summary ride in the draft as _title and
     * _summary until publish.
     *
     * @return array{Status:int, Error:string, ItemId?:int, Warnings?:list<string>}
     */
    public function saveText(int $k, int $p, int $itemId, string $type, array $in): array
    {
        if (!in_array($type, self::TEXT_TYPES, true)) {
            return $this->fail(self::E_TYPE);
        }
        $role = $this->roleAt($k, $p);
        if (is_array($role)) {
            return $role;
        }

        $row = null;
        if ($itemId > 0) {
            $row = $this->rawItem($itemId);
            if ($row === null || !self::inScope($row, $k, $p) || (string) $row['type'] !== $type) {
                return $this->fail(self::E_FOUND);
            }
        } elseif (in_array($type, self::SINGLETONS, true)) {
            $found = $this->row(
                'SELECT imp_press_item_id FROM ' . DB_PREFIX . 'imp_press_item i
                  WHERE ' . self::scopeSql('i', $k, $p) . " AND i.type = :type AND i.status <> 'deleted'
                  ORDER BY i.imp_press_item_id LIMIT 1",
                ['type' => $type]
            );
            $row = $found === null ? null : $this->rawItem((int) $found['imp_press_item_id']);
        }
        if ($row !== null && self::isPublicItem($row) && $role !== 'manager') {
            return $this->denied(self::E_PUBLIC);
        }

        $norm = ImpPressText::normalizeBody($type, is_array($in['Body'] ?? null) ? $in['Body'] : []);
        if ((int) $norm['Status'] !== 0) {
            return $this->fail((string) $norm['Error']);
        }
        $body = $norm['Body'];
        if ($type === 'factsheet') {
            // Only approveFacts writes facts; carry the stored ones over.
            $body['facts'] = $row === null ? null : $this->storedFacts($row);
        }

        $scopeName = (string) ($this->scope($k, $p)['name'] ?? '');
        if ($type === 'release') {
            $title = (string) $body['headline'];
        } elseif ($type === 'factsheet') {
            $title = self::clip($scopeName . ' fact sheet', ImpPressText::TITLE_MAX);
        } else {
            $title = self::line($in['Title'] ?? '');
        }
        $summary = self::line($in['Summary'] ?? '');
        if ($summary === '' && $type === 'factsheet') {
            $summary = self::clip($title, ImpPressText::SUMMARY_MAX);
        }
        $err = self::titleSummaryError($title, $summary);
        if ($err !== null) {
            return $this->fail($err);
        }

        $dates = $this->datesIn($in);
        if (is_string($dates)) {
            return $this->fail($dates);
        }

        $public = $row !== null && self::isPublicItem($row);
        $draft = $body;
        if ($public) {
            $draft['_title'] = $title;
            $draft['_summary'] = $summary;
        }
        $draftJson = self::json($draft);
        $px = DB_PREFIX;

        if ($row === null) {
            $bind = [
                'k' => $k, 'p' => $p, 'type' => $type, 'title' => $title, 'summary' => $summary, 'draft' => $draftJson,
                'show_until' => $dates['ShowUntil'] ?? '', 'review_by' => $dates['ReviewBy'] ?? '',
                'names' => array_key_exists('NamesOfficers', $in) ? (self::truthy($in['NamesOfficers']) ? 1 : 0) : 0,
                'actor' => $this->actor, 'actor2' => $this->actor,
            ];
            $ok = $this->exec(
                "INSERT INTO {$px}imp_press_item
                    (kingdom_id, park_id, type, title, summary, audience, status, body, draft_body,
                     show_until, review_by, names_officers, created_by, created_at, updated_by, updated_at)
                 VALUES (:k, :p, :type, :title, :summary, 'team', 'draft', '', :draft,
                         NULLIF(:show_until, ''), NULLIF(:review_by, ''), :names, :actor, NOW(), :actor2, NOW())",
                $bind
            );
            $id = $ok ? $this->lastId() : 0;
            if ($id <= 0) {
                return $this->fail(self::E_SAVE);
            }
            $this->audit('pressSave', ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type], 'imp_press_item', $id, null, ['status' => 'draft']);
            return $this->ok(['ItemId' => $id, 'Warnings' => array_values($norm['Warnings'] ?? [])]);
        }

        $id = (int) $row['imp_press_item_id'];
        $set = ['draft_body = :draft', 'updated_by = :actor', 'updated_at = NOW()'];
        $bind = ['draft' => $draftJson, 'actor' => $this->actor, 'id' => $id];
        if (!$public) {
            $set[] = 'title = :title';
            $set[] = 'summary = :summary';
            $bind += ['title' => $title, 'summary' => $summary];
        }
        foreach (['ShowUntil' => 'show_until', 'ReviewBy' => 'review_by'] as $key => $col) {
            if (array_key_exists($key, $dates)) {
                $set[] = "{$col} = NULLIF(:{$col}, '')";
                $bind[$col] = $dates[$key];
            }
        }
        if (array_key_exists('NamesOfficers', $in)) {
            $set[] = 'names_officers = :names';
            $bind['names'] = self::truthy($in['NamesOfficers']) ? 1 : 0;
        }
        if (!$this->exec("UPDATE {$px}imp_press_item SET " . implode(', ', $set) . ' WHERE imp_press_item_id = :id', $bind)) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit('pressSave', ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type], 'imp_press_item', $id, ['status' => (string) $row['status']], ['status' => (string) $row['status']]);
        return $this->ok(['ItemId' => $id, 'Warnings' => array_values($norm['Warnings'] ?? [])]);
    }

    /**
     * Upload a document or graphic as a new item, live at once at the asked
     * audience (a non-manager asking Public lands at team with a request).
     * $in: Title, Summary, Audience, Attest (bool), ShowUntil. The client's
     * file name only words a refusal and is never stored.
     *
     * @return array{Status:int, Error:string, ItemId?:int, Version?:int, Audience?:string, Notice?:string}
     */
    public function createFile(int $k, int $p, array $in, string $tmpPath, string $clientName): array
    {
        $role = $this->roleAt($k, $p);
        if (is_array($role)) {
            return $role;
        }
        $title = self::line($in['Title'] ?? '');
        $summary = self::line($in['Summary'] ?? '');
        $err = self::titleSummaryError($title, $summary);
        if ($err !== null) {
            return $this->fail($err);
        }
        $asked = (string) ($in['Audience'] ?? 'team');
        if (!in_array($asked, self::AUDIENCES, true)) {
            return $this->fail(self::E_AUDIENCE);
        }
        if (!self::truthy($in['Attest'] ?? false)) {
            return $this->fail(self::E_ATTEST);
        }
        $dates = $this->datesIn(['ShowUntil' => $in['ShowUntil'] ?? '']);
        if (is_string($dates)) {
            return $this->fail($dates);
        }

        $stored = $this->sniffAndStore($k, $p, $tmpPath, $clientName, '');
        if ((int) $stored['Status'] !== 0) {
            return $stored;
        }
        $type = (string) $stored['Family'];

        $requested = $asked === 'public' && $role !== 'manager';
        $audience = $requested ? 'team' : $asked;
        $px = DB_PREFIX;

        $this->db->BeginTrans();
        try {
            $ok = $this->exec(
                "INSERT INTO {$px}imp_press_item
                    (kingdom_id, park_id, type, title, summary, audience, status, body, draft_body,
                     public_requested, requested_by, requested_at, show_until, current_version,
                     reviewed_by, reviewed_at, created_by, created_at, updated_by, updated_at, published_by, published_at)
                 VALUES (:k, :p, :type, :title, :summary, :audience, 'live', '', '',
                         :req, :req_by, IF(:req2 = 1, NOW(), NULL), NULLIF(:show_until, ''), 1,
                         :a1, NOW(), :a2, NOW(), :a3, NOW(), :a4, NOW())",
                [
                    'k' => $k, 'p' => $p, 'type' => $type, 'title' => $title, 'summary' => $summary, 'audience' => $audience,
                    'req' => $requested ? 1 : 0, 'req_by' => $requested ? $this->actor : 0, 'req2' => $requested ? 1 : 0,
                    'show_until' => $dates['ShowUntil'] ?? '',
                    'a1' => $this->actor, 'a2' => $this->actor, 'a3' => $this->actor, 'a4' => $this->actor,
                ]
            );
            $id = $ok ? $this->lastId() : 0;
            if ($id <= 0 || !$this->insertVersion($id, 1, $stored, '', [])) {
                $this->db->RollbackTrans();
                (new ImpPressMedia())->delete((string) $stored['FileKey']);
                return $this->fail(self::E_SAVE);
            }
            if (!$this->db->CommitTrans()) {
                (new ImpPressMedia())->delete((string) $stored['FileKey']);
                return $this->fail(self::E_SAVE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            (new ImpPressMedia())->delete((string) $stored['FileKey']);
            error_log('ImpPress::createFile rolled back: ' . $e->getMessage());
            return $this->fail(self::E_SAVE);
        }

        $this->audit(
            'pressUpload',
            ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type, 'bytes' => (int) $stored['Bytes']],
            'imp_press_item',
            $id,
            null,
            ['status' => 'live', 'audience' => $audience, 'version' => 1, 'public_requested' => $requested ? 1 : 0]
        );
        return $this->ok([
            'ItemId' => $id,
            'Version' => 1,
            'Audience' => $audience,
            'Notice' => $requested ? self::NOTICE_REQUEST : '',
        ]);
    }

    /**
     * A new file version on a document or graphic item: the same item id (so
     * its link keeps working), version n+1 becomes current. The note is
     * required and the file must stay in the item's family. $photoIds names
     * library photos inside the file (Print Studio only).
     *
     * @return array{Status:int, Error:string, ItemId?:int, Version?:int}
     */
    public function addVersion(int $itemId, string $note, bool $attest, string $tmpPath, string $clientName, array $photoIds = []): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $gate = $this->editGate($row);
        if ($gate !== null) {
            return $gate;
        }
        $type = (string) $row['type'];
        if ($type !== 'document' && $type !== 'graphic') {
            return $this->fail(self::E_FILE_ITEM);
        }
        $note = self::line($note);
        if ($note === '') {
            return $this->fail(self::E_NOTE);
        }
        if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX) {
            return $this->fail(self::E_NOTE_LONG);
        }
        if (!$attest) {
            return $this->fail(self::E_ATTEST);
        }

        [$k, $p] = [(int) $row['kingdom_id'], (int) $row['park_id']];
        $stored = $this->sniffAndStore($k, $p, $tmpPath, $clientName, $type);
        if ((int) $stored['Status'] !== 0) {
            return $stored;
        }

        $ids = [];
        foreach ($photoIds as $pid) {
            if ((int) $pid > 0) {
                $ids[(int) $pid] = true;
            }
        }
        $px = DB_PREFIX;
        $prior = (int) $row['current_version'];
        $this->db->BeginTrans();
        try {
            $max = $this->row(
                "SELECT COALESCE(MAX(version_no), 0) AS n FROM {$px}imp_press_version WHERE imp_press_item_id = :id FOR UPDATE",
                ['id' => $itemId]
            );
            $next = ($max === null ? 0 : (int) $max['n']) + 1;
            $ok = $this->insertVersion($itemId, $next, $stored, $note, array_keys($ids))
                && $this->exec(
                    "UPDATE {$px}imp_press_item SET current_version = :v, updated_by = :actor, updated_at = NOW()
                      WHERE imp_press_item_id = :id",
                    ['v' => $next, 'actor' => $this->actor, 'id' => $itemId]
                );
            if (!$ok) {
                $this->db->RollbackTrans();
                (new ImpPressMedia())->delete((string) $stored['FileKey']);
                return $this->fail(self::E_SAVE);
            }
            if (!$this->db->CommitTrans()) {
                (new ImpPressMedia())->delete((string) $stored['FileKey']);
                return $this->fail(self::E_SAVE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            (new ImpPressMedia())->delete((string) $stored['FileKey']);
            error_log('ImpPress::addVersion rolled back: ' . $e->getMessage());
            return $this->fail(self::E_SAVE);
        }

        $this->audit(
            'pressReplace',
            ['kingdom_id' => $k, 'park_id' => $p, 'note' => $note, 'bytes' => (int) $stored['Bytes']],
            'imp_press_item',
            $itemId,
            ['version' => $prior],
            ['version' => $next]
        );
        return $this->ok(['ItemId' => $itemId, 'Version' => $next]);
    }

    /**
     * Managers. Delete an old file version: never the current one. The file
     * is removed and the row stamped deleted_at.
     *
     * @return array{Status:int, Error:string, FreedBytes?:int}
     */
    public function deleteVersion(int $itemId, int $versionNo): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        [$k, $p] = [(int) $row['kingdom_id'], (int) $row['park_id']];
        $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $chk['Status'] !== 0) {
            return ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
        }
        if ($versionNo === (int) $row['current_version']) {
            return $this->fail(self::E_VERSION_CURRENT);
        }
        $px = DB_PREFIX;
        $v = $this->row(
            "SELECT imp_press_version_id, file_key, bytes FROM {$px}imp_press_version
              WHERE imp_press_item_id = :id AND version_no = :n AND deleted_at IS NULL",
            ['id' => $itemId, 'n' => $versionNo]
        );
        if ($v === null) {
            return $this->fail(self::E_VERSION_FOUND);
        }
        if (!$this->exec(
            "UPDATE {$px}imp_press_version SET deleted_by = :actor, deleted_at = NOW()
              WHERE imp_press_version_id = :vid AND deleted_at IS NULL",
            ['actor' => $this->actor, 'vid' => (int) $v['imp_press_version_id']]
        )) {
            return $this->fail(self::E_SAVE);
        }
        // A file that will not unlink is left for the file sweep; the version is gone either way.
        (new ImpPressMedia())->delete((string) $v['file_key']);
        $this->audit(
            'pressDeleteVersion',
            ['kingdom_id' => $k, 'park_id' => $p, 'version' => $versionNo],
            'imp_press_item',
            $itemId,
            ['version' => $versionNo, 'deleted' => 0],
            ['version' => $versionNo, 'deleted' => 1]
        );
        return $this->ok(['FreedBytes' => (int) $v['bytes']]);
    }

    /**
     * Link a library photo into the kit with a caption. Only the photo id and
     * the caption are stored. Public needs a manager and the uploader's Press
     * Use consent; otherwise it lands at team with a request.
     *
     * @return array{Status:int, Error:string, ItemId?:int, Audience?:string, Notice?:string}
     */
    public function addPhoto(int $k, int $p, int $photoId, string $caption, string $audience): array
    {
        $role = $this->roleAt($k, $p);
        if (is_array($role)) {
            return $role;
        }
        if ($audience !== 'team' && $audience !== 'public') {
            return $this->fail(self::E_PHOTO_AUDIENCE);
        }
        $norm = ImpPressText::normalizeBody('photo', ['caption' => $caption]);
        if ((int) $norm['Status'] !== 0) {
            return $this->fail((string) $norm['Error']);
        }
        if ($photoId <= 0 || !(new ImpPhoto())->isVisible($photoId, $k, $p)) {
            return $this->fail(self::E_PHOTO_GONE);
        }
        $px = DB_PREFIX;
        if ($this->row(
            "SELECT 1 AS hit FROM {$px}imp_press_item i
              WHERE " . self::scopeSql('i', $k, $p) . " AND i.type = 'photo' AND i.imp_photo_id = :ph AND i.status <> 'deleted'
              LIMIT 1",
            ['ph' => $photoId]
        ) !== null) {
            return $this->fail(self::E_PHOTO_DUP);
        }
        $photo = $this->row("SELECT title FROM {$px}imp_photo WHERE imp_photo_id = :id", ['id' => $photoId]);
        $title = self::clip(self::line($photo['title'] ?? ''), ImpPressText::TITLE_MAX);
        if ($title === '') {
            $title = 'Press photo';
        }
        $captionText = (string) $norm['Body']['caption'];
        $summary = self::clip(self::line($captionText), ImpPressText::SUMMARY_MAX);

        $notice = '';
        $final = $audience;
        if ($audience === 'public') {
            if (!(new ImpPressConsent())->isGranted($photoId)) {
                $final = 'team';
                $notice = self::NOTICE_CONSENT;
            } elseif ($role !== 'manager') {
                $final = 'team';
                $notice = self::NOTICE_REQUEST;
            }
        }
        $requested = $final !== $audience;

        $ok = $this->exec(
            "INSERT INTO {$px}imp_press_item
                (kingdom_id, park_id, type, title, summary, audience, status, body, draft_body,
                 public_requested, requested_by, requested_at, imp_photo_id, current_version,
                 reviewed_by, reviewed_at, created_by, created_at, updated_by, updated_at, published_by, published_at)
             VALUES (:k, :p, 'photo', :title, :summary, :audience, 'live', :body, '',
                     :req, :req_by, IF(:req2 = 1, NOW(), NULL), :ph, 0,
                     :a1, NOW(), :a2, NOW(), :a3, NOW(), :a4, NOW())",
            [
                'k' => $k, 'p' => $p, 'title' => $title, 'summary' => $summary, 'audience' => $final,
                'body' => self::json(['caption' => $captionText]),
                'req' => $requested ? 1 : 0, 'req_by' => $requested ? $this->actor : 0, 'req2' => $requested ? 1 : 0,
                'ph' => $photoId, 'a1' => $this->actor, 'a2' => $this->actor, 'a3' => $this->actor, 'a4' => $this->actor,
            ]
        );
        $id = $ok ? $this->lastId() : 0;
        if ($id <= 0) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit(
            'pressUpload',
            ['kingdom_id' => $k, 'park_id' => $p, 'type' => 'photo', 'imp_photo_id' => $photoId],
            'imp_press_item',
            $id,
            null,
            ['status' => 'live', 'audience' => $final, 'public_requested' => $requested ? 1 : 0]
        );
        return $this->ok(['ItemId' => $id, 'Audience' => $final, 'Notice' => $notice]);
    }

    /**
     * Change an item's settings. $in (each key optional): Title, Summary,
     * ShowUntil, ReviewBy ('' clears), NamesOfficers, ShowBelow (managers
     * only), Caption (press photos only).
     *
     * @return array{Status:int, Error:string, Item?:array|null}
     */
    public function setMeta(int $itemId, array $in): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $gate = $this->editGate($row);
        if ($gate !== null) {
            return $gate;
        }
        [$k, $p] = [(int) $row['kingdom_id'], (int) $row['park_id']];
        if (array_key_exists('ShowBelow', $in) && $this->roleAt($k, $p) !== 'manager') {
            return $this->denied(self::E_SHOW_BELOW);
        }

        $set = [];
        $bind = [];
        $prior = [];
        $post = [];
        if (array_key_exists('Title', $in)) {
            $title = self::line($in['Title']);
            $err = self::titleSummaryError($title, 'x');
            if ($err !== null) {
                return $this->fail($err);
            }
            $set[] = 'title = :title';
            $bind['title'] = $title;
            [$prior['title'], $post['title']] = [(string) $row['title'], $title];
        }
        $summary = null;
        if (array_key_exists('Summary', $in)) {
            $summary = self::line($in['Summary']);
            $err = self::titleSummaryError('x', $summary);
            if ($err !== null) {
                return $this->fail($err);
            }
        }
        if (array_key_exists('Caption', $in)) {
            if ((string) $row['type'] !== 'photo') {
                return $this->fail(self::E_CAPTION_ONLY);
            }
            $norm = ImpPressText::normalizeBody('photo', ['caption' => $in['Caption']]);
            if ((int) $norm['Status'] !== 0) {
                return $this->fail((string) $norm['Error']);
            }
            $set[] = 'body = :body';
            $bind['body'] = self::json(['caption' => (string) $norm['Body']['caption']]);
            [$prior['caption'], $post['caption']] = [(string) (ImpPressText::decodeBody((string) $row['body'])['caption'] ?? ''), (string) $norm['Body']['caption']];
            if ($summary === null) {
                $summary = self::clip(self::line($norm['Body']['caption']), ImpPressText::SUMMARY_MAX);
            }
        }
        if ($summary !== null) {
            $set[] = 'summary = :summary';
            $bind['summary'] = $summary;
            [$prior['summary'], $post['summary']] = [(string) $row['summary'], $summary];
        }
        $dates = $this->datesIn($in);
        if (is_string($dates)) {
            return $this->fail($dates);
        }
        foreach (['ShowUntil' => 'show_until', 'ReviewBy' => 'review_by'] as $key => $col) {
            if (array_key_exists($key, $dates)) {
                $set[] = "{$col} = NULLIF(:{$col}, '')";
                $bind[$col] = $dates[$key];
                [$prior[$col], $post[$col]] = [(string) ($row[$col] ?? ''), $dates[$key]];
            }
        }
        foreach (['NamesOfficers' => 'names_officers', 'ShowBelow' => 'show_below'] as $key => $col) {
            if (array_key_exists($key, $in)) {
                $set[] = "{$col} = :{$col}";
                $bind[$col] = self::truthy($in[$key]) ? 1 : 0;
                [$prior[$col], $post[$col]] = [(int) $row[$col], $bind[$col]];
            }
        }

        if ($set !== []) {
            $set[] = 'updated_by = :actor';
            $set[] = 'updated_at = NOW()';
            $bind += ['actor' => $this->actor, 'id' => $itemId];
            if (!$this->exec('UPDATE ' . DB_PREFIX . 'imp_press_item SET ' . implode(', ', $set) . ' WHERE imp_press_item_id = :id', $bind)) {
                return $this->fail(self::E_SAVE);
            }
            $this->audit('pressMeta', ['kingdom_id' => $k, 'park_id' => $p], 'imp_press_item', $itemId, $prior, $post);
        }
        return $this->ok(['Item' => $this->get($itemId, $k, $p)]);
    }

    // =======================================================================
    // Item payloads
    // =======================================================================

    /** Item rows with what the payload needs joined in. $where is built from ints only. */
    private function itemRows(string $where): array
    {
        $px = DB_PREFIX;
        return $this->rows(
            "SELECT i.*,
                    ph.status AS ph_status, ph.updated_at AS ph_updated_at, ph.title AS ph_title,
                    ph.photographer_credit AS ph_credit, ph.credit_required AS ph_credit_required,
                    ph.width AS ph_width, ph.height AS ph_height,
                    pp.granted AS pp_granted, pp.changed_at AS pp_changed_at,
                    COALESCE(rq.persona, '') AS requested_persona,
                    cv.ext AS cv_ext, cv.bytes AS cv_bytes,
                    (SELECT COUNT(*) FROM {$px}imp_press_version bv
                       JOIN {$px}imp_press_version_photo bvp ON bvp.imp_press_version_id = bv.imp_press_version_id
                       LEFT JOIN {$px}imp_photo bph ON bph.imp_photo_id = bvp.imp_photo_id
                      WHERE bv.imp_press_item_id = i.imp_press_item_id AND bv.version_no = i.current_version
                        AND (bph.imp_photo_id IS NULL OR bph.status <> 'active')) AS removed_in_version,
                    kt.officer_changed_at AS kit_officer_changed_at
               FROM {$px}imp_press_item i
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = i.imp_photo_id AND i.type = 'photo'
               LEFT JOIN {$px}imp_photo_press pp ON pp.imp_photo_id = i.imp_photo_id AND i.type = 'photo'
               LEFT JOIN {$px}mundane rq ON rq.mundane_id = i.requested_by AND i.requested_by > 0
               LEFT JOIN {$px}imp_press_version cv ON cv.imp_press_item_id = i.imp_press_item_id
                     AND cv.version_no = i.current_version AND i.current_version > 0
               LEFT JOIN {$px}imp_press_kit kt ON kt.kingdom_id = i.kingdom_id AND kt.park_id = i.park_id
              WHERE {$where}
              ORDER BY i.updated_at DESC, i.imp_press_item_id DESC"
        );
    }

    /** @return list<array<string, mixed>> */
    private function buildItems(array $rows, bool $inherited): array
    {
        if ($rows === []) {
            return [];
        }
        $clock = $this->clock();
        $downloads = $this->downloadTotals(array_map(static fn ($r) => (int) $r['imp_press_item_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_press_item_id'];
            [$k, $p] = [(int) $r['kingdom_id'], (int) $r['park_id']];
            $token = ImpAccess::scopeToken($k, $p);
            $type = (string) $r['type'];
            $state = ImpPressText::effectiveState($r, $clock['today'], $clock['now']);
            [$block, $blockedAt] = self::blockFor($r);
            $role = $inherited ? null : $this->roleAt($k, $p);
            $role = is_string($role) ? $role : null;
            $manager = $role === 'manager';
            $canEdit = $role !== null && (!self::isPublicItem($r) || $manager);
            $reviewBy = self::dateOrEmpty($r['review_by'] ?? null);
            $reviewedAt = (string) ($r['reviewed_at'] ?? '');
            $officerAt = (string) ($r['kit_officer_changed_at'] ?? '');
            $reviewDue = ($reviewBy !== '' && $reviewBy < $clock['today'])
                || ((int) $r['names_officers'] === 1 && $officerAt !== '' && ($reviewedAt === '' || $reviewedAt < $officerAt));
            $dl = $downloads[$id] ?? ['Total' => 0, 'Last30' => 0, 'Public' => 0, 'Signed' => 0];
            $draft = (string) $r['draft_body'];

            $out[] = [
                'ItemId' => $id,
                'Type' => $type,
                'Title' => (string) $r['title'],
                'Summary' => (string) $r['summary'],
                'Audience' => (string) $r['audience'],
                'Status' => (string) $r['status'],
                'State' => $state,
                'Block' => $block,
                'BlockText' => $block === '' ? '' : str_replace('{date}', ImpPressText::dateHuman(substr($blockedAt, 0, 10)), self::BLOCK_TEXT[$block]),
                'Blocked' => $block !== '',
                'BlockedAt' => $blockedAt,
                'OwnerToken' => $token,
                'OwnerName' => (string) ($this->scope($k, $p)['name'] ?? ''),
                'Inherited' => $inherited,
                'HiddenHere' => false,
                'CanHideHere' => false,
                'PublicRequested' => (int) $r['public_requested'] === 1,
                'RequestedByPersona' => (string) $r['requested_persona'],
                'PublishAt' => (string) ($r['publish_at'] ?? ''),
                'ShowUntil' => self::dateOrEmpty($r['show_until'] ?? null),
                'ReviewBy' => $reviewBy,
                'ReviewDue' => $reviewDue,
                'ReviewedAt' => $reviewedAt,
                'NamesOfficers' => (int) $r['names_officers'] === 1,
                'ShowBelow' => (int) $r['show_below'] === 1,
                'HasDraft' => $draft !== '' && in_array($type, self::TEXT_TYPES, true),
                'PhotoId' => (int) $r['imp_photo_id'],
                'CurrentVersion' => (int) $r['current_version'],
                'Ext' => (string) ($r['cv_ext'] ?? ''),
                'Bytes' => (int) ($r['cv_bytes'] ?? 0),
                'SourceDesignId' => (int) $r['source_design_id'],
                'EventDetailId' => (int) $r['event_calendardetail_id'],
                'UpdatedAt' => (string) $r['updated_at'],
                'PublishedAt' => (string) ($r['published_at'] ?? ''),
                'CanEdit' => $canEdit,
                'CanManage' => $manager,
                'Can' => [
                    'Edit' => $canEdit,
                    'Manage' => $manager,
                    'ShowBelow' => $manager,
                    'Replace' => $canEdit && ($type === 'document' || $type === 'graphic'),
                    'DeleteVersion' => $manager && ($type === 'document' || $type === 'graphic'),
                ],
                'Downloads' => $dl,
                'Url' => self::urlFor($type, $id),
                'EditUrl' => 'ImpPress/edit/' . $token . '&item=' . $id,
            ];
        }
        return $out;
    }

    /** The block on a stored-live item and when it began: [code, datetime]; ['', ''] when none (presskit-design 4.2). */
    private static function blockFor(array $r): array
    {
        if ((string) $r['status'] !== 'live') {
            return ['', ''];
        }
        $type = (string) $r['type'];
        if ($type === 'photo') {
            $status = (string) ($r['ph_status'] ?? '');
            if ($status === '' || $status === 'removed') {
                return ['photo_removed', (string) ($r['ph_updated_at'] ?? '')];
            }
            if ($status === 'hidden') {
                return ['photo_hidden', (string) ($r['ph_updated_at'] ?? '')];
            }
            if ((string) $r['audience'] === 'public') {
                if (($r['pp_granted'] ?? null) === null) {
                    return ['no_press_consent', ''];
                }
                if ((int) $r['pp_granted'] !== 1) {
                    return ['press_withdrawn', (string) ($r['pp_changed_at'] ?? '')];
                }
            }
            return ['', ''];
        }
        if ((int) ($r['removed_in_version'] ?? 0) > 0) {
            return ['contains_removed_photo', ''];
        }
        return ['', ''];
    }

    private static function urlFor(string $type, int $id): string
    {
        if ($type === 'document' || $type === 'graphic') {
            return 'ImpPress/file/' . $id;
        }
        if ($type === 'photo') {
            return 'ImpPress/photo/' . $id . '.web';
        }
        return 'ImpPress/read/' . $id;
    }

    /** @return list<array<string, mixed>> */
    private function versionsOut(array $row): array
    {
        $itemId = (int) $row['imp_press_item_id'];
        $type = (string) $row['type'];
        if ($type !== 'document' && $type !== 'graphic') {
            return [];
        }
        $px = DB_PREFIX;
        $counts = [];
        foreach ($this->rows(
            "SELECT version_no, SUM(n) AS total, SUM(IF(viewer = 'public', n, 0)) AS pub, SUM(IF(viewer = 'signed', n, 0)) AS signed
               FROM {$px}imp_press_download WHERE imp_press_item_id = :id GROUP BY version_no",
            ['id' => $itemId]
        ) as $c) {
            $counts[(int) $c['version_no']] = ['Total' => (int) $c['total'], 'Public' => (int) $c['pub'], 'Signed' => (int) $c['signed']];
        }
        $out = [];
        foreach ($this->rows(
            "SELECT v.*, COALESCE(m.persona, '') AS uploaded_persona
               FROM {$px}imp_press_version v
               LEFT JOIN {$px}mundane m ON m.mundane_id = v.uploaded_by AND v.uploaded_by > 0
              WHERE v.imp_press_item_id = :id
              ORDER BY v.version_no",
            ['id' => $itemId]
        ) as $v) {
            $n = (int) $v['version_no'];
            $deleted = ($v['deleted_at'] ?? null) !== null && (string) $v['deleted_at'] !== '';
            $out[] = [
                'VersionNo' => $n,
                'Ext' => (string) $v['ext'],
                'Bytes' => (int) $v['bytes'],
                'Width' => (int) $v['width'],
                'Height' => (int) $v['height'],
                'Note' => (string) $v['note'],
                'UploadedAt' => (string) $v['uploaded_at'],
                'UploadedByPersona' => (string) $v['uploaded_persona'],
                'Deleted' => $deleted,
                'Current' => $n === (int) $row['current_version'],
                'Downloads' => $counts[$n] ?? ['Total' => 0, 'Public' => 0, 'Signed' => 0],
                'Url' => $deleted ? '' : 'ImpPress/file/' . $itemId . '&v=' . $n,
            ];
        }
        return $out;
    }

    /** @param list<int> $ids @return array<int, array{Total:int, Last30:int, Public:int, Signed:int}> */
    private function downloadTotals(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->rows(
            'SELECT imp_press_item_id AS id, SUM(n) AS total,
                    SUM(IF(day >= CURDATE() - INTERVAL 30 DAY, n, 0)) AS last30,
                    SUM(IF(viewer = \'public\', n, 0)) AS pub, SUM(IF(viewer = \'signed\', n, 0)) AS signed
               FROM ' . DB_PREFIX . 'imp_press_download
              WHERE imp_press_item_id IN (' . implode(',', $ids) . ')
              GROUP BY imp_press_item_id'
        ) as $r) {
            $out[(int) $r['id']] = ['Total' => (int) $r['total'], 'Last30' => (int) $r['last30'], 'Public' => (int) $r['pub'], 'Signed' => (int) $r['signed']];
        }
        return $out;
    }

    // =======================================================================
    // Internals
    // =======================================================================

    /** A non-deleted item row, or null. */
    private function rawItem(int $itemId): ?array
    {
        if ($itemId <= 0) {
            return null;
        }
        return $this->row(
            'SELECT * FROM ' . DB_PREFIX . "imp_press_item WHERE imp_press_item_id = :id AND status <> 'deleted'",
            ['id' => $itemId]
        );
    }

    /**
     * The actor's role at [k,p] ('manager' | 'member'), IMP on there, or the
     * refusal envelope. Cached per scope for the life of the actor.
     *
     * @return string|array{Status:int, Error:string}
     */
    private function roleAt(int $k, int $p)
    {
        $key = $k . ':' . $p;
        if (!array_key_exists($key, $this->roleCache)) {
            $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
            $this->roleCache[$key] = (int) $chk['Status'] === 0
                ? (string) $chk['Role']
                : ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
        }
        return $this->roleCache[$key];
    }

    /** Refusal for changing $row (any role; a Public item needs a manager), or null. */
    private function editGate(array $row): ?array
    {
        $role = $this->roleAt((int) $row['kingdom_id'], (int) $row['park_id']);
        if (is_array($role)) {
            return $role;
        }
        if (self::isPublicItem($row) && $role !== 'manager') {
            return $this->denied(self::E_PUBLIC);
        }
        return null;
    }

    /**
     * Sniff, check the family (when $family is set) and the scope's quota,
     * then store. The returned envelope carries ImpPressMedia::store()'s
     * keys plus Family and Mime.
     */
    private function sniffAndStore(int $k, int $p, string $tmpPath, string $clientName, string $family): array
    {
        $media = new ImpPressMedia();
        $sniff = $media->sniff($tmpPath, $clientName);
        if ((int) $sniff['Status'] !== 0) {
            return ['Status' => 1, 'Error' => (string) $sniff['Error']];
        }
        if ($family !== '' && $sniff['Family'] !== $family) {
            return $this->fail($family === 'graphic' ? self::E_FAMILY_GRAPHIC : self::E_FAMILY_DOC);
        }
        $quota = $this->quotaBytes($k, $p);
        $used = (new ImpPressKit())->usedBytes($k, $p);
        if ($used + (int) $sniff['Bytes'] > $quota) {
            return $this->fail(self::quotaError($quota));
        }
        $stored = $media->store($tmpPath, (string) $sniff['Kind']);
        if ((int) $stored['Status'] !== 0) {
            return ['Status' => 1, 'Error' => (string) $stored['Error']];
        }
        // A re-encoded graphic can grow; hold the line on what is actually kept.
        if ($used + (int) $stored['Bytes'] > $quota) {
            $media->delete((string) $stored['FileKey']);
            return $this->fail(self::quotaError($quota));
        }
        return $stored + ['Family' => (string) $sniff['Family']];
    }

    private function insertVersion(int $itemId, int $versionNo, array $stored, string $note, array $photoIds): bool
    {
        $px = DB_PREFIX;
        $ok = $this->exec(
            "INSERT INTO {$px}imp_press_version
                (imp_press_item_id, version_no, file_key, ext, mime, bytes, width, height, note, uploaded_by, uploaded_at)
             VALUES (:item, :n, :fkey, :ext, :mime, :bytes, :w, :h, :note, :actor, NOW())",
            [
                'item' => $itemId, 'n' => $versionNo, 'fkey' => (string) $stored['FileKey'], 'ext' => (string) $stored['Ext'],
                'mime' => (string) $stored['Mime'], 'bytes' => (int) $stored['Bytes'], 'w' => (int) $stored['Width'],
                'h' => (int) $stored['Height'], 'note' => $note, 'actor' => $this->actor,
            ]
        );
        if (!$ok) {
            return false;
        }
        // Read back by the unique file key rather than trusting LAST_INSERT_ID().
        $v = $this->row(
            "SELECT imp_press_version_id FROM {$px}imp_press_version WHERE file_key = :fkey",
            ['fkey' => (string) $stored['FileKey']]
        );
        if ($v === null) {
            return false;
        }
        foreach ($photoIds as $photoId) {
            if (!$this->exec(
                "INSERT IGNORE INTO {$px}imp_press_version_photo (imp_press_version_id, imp_photo_id) VALUES (:v, :ph)",
                ['v' => (int) $v['imp_press_version_id'], 'ph' => (int) $photoId]
            )) {
                return false;
            }
        }
        return true;
    }

    private function quotaBytes(int $k, int $p): int
    {
        $r = $this->row(
            'SELECT quota_bytes FROM ' . DB_PREFIX . 'imp_press_kit kt WHERE ' . self::scopeSql('kt', $k, $p)
            . ' ORDER BY kt.imp_press_kit_id LIMIT 1'
        );
        return $r === null ? ImpPressKit::DEFAULT_QUOTA : (int) $r['quota_bytes'];
    }

    private static function quotaError(int $quota): string
    {
        $mb = $quota / self::MB;
        return sprintf(self::E_QUOTA, $mb == floor($mb) ? number_format($mb) : number_format($mb, 1));
    }

    /** The approved facts stored on a fact sheet (draft first), or null. */
    private function storedFacts(array $row)
    {
        foreach (['draft_body', 'body'] as $col) {
            $b = ImpPressText::decodeBody((string) $row[$col]);
            if (array_key_exists('facts', $b)) {
                return $b['facts'];
            }
        }
        return null;
    }

    /**
     * Posted ShowUntil / ReviewBy: only the keys present, each '' or a real
     * Y-m-d. A string is the refusal message.
     *
     * @return array<string, string>|string
     */
    private function datesIn(array $in)
    {
        $out = [];
        foreach (['ShowUntil', 'ReviewBy'] as $key) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $v = is_scalar($in[$key]) ? trim((string) $in[$key]) : '';
            if ($v !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                return self::E_DATE;
            }
            $out[$key] = $v;
        }
        return $out;
    }

    private static function titleSummaryError(string $title, string $summary): ?string
    {
        if ($title === '') {
            return self::E_TITLE;
        }
        if (mb_strlen($title, 'UTF-8') > ImpPressText::TITLE_MAX) {
            return self::E_TITLE_LONG;
        }
        if ($summary === '') {
            return self::E_SUMMARY;
        }
        if (mb_strlen($summary, 'UTF-8') > ImpPressText::SUMMARY_MAX) {
            return self::E_SUMMARY_LONG;
        }
        return null;
    }

    /** "Public item": stored audience public and not a draft (presskit-design 4.4). */
    private static function isPublicItem(array $row): bool
    {
        return (string) $row['audience'] === 'public' && (string) $row['status'] !== 'draft';
    }

    private static function inScope(array $row, int $k, int $p): bool
    {
        return $p > 0
            ? (int) $row['park_id'] === $p
            : (int) $row['kingdom_id'] === $k && (int) $row['park_id'] === 0;
    }

    /** "{a}.park_id = p" for a park, "{a}.kingdom_id = k AND {a}.park_id = 0" otherwise. Ints only. */
    private static function scopeSql(string $alias, int $k, int $p): string
    {
        $a = preg_replace('/[^a-z_]/', '', $alias);
        return $p > 0 ? "{$a}.park_id = " . (int) $p : "{$a}.kingdom_id = " . (int) $k . " AND {$a}.park_id = 0";
    }

    /** @param list<array{0:int,1:int}> $ladder */
    private static function onLadder(array $scope, array $ladder): bool
    {
        foreach ($ladder as [$k, $p]) {
            if ((int) $k === (int) $scope[0] && (int) $p === (int) $scope[1]) {
                return true;
            }
        }
        return false;
    }

    /** The resolved scope (name, token) or null when [k,p] names no real scope. */
    private function scope(int $k, int $p): ?array
    {
        $key = $k . ':' . $p;
        if (!array_key_exists($key, $this->scopeCache)) {
            $s = ($k < 0 || $p < 0) ? null : Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($k, $p));
            $this->scopeCache[$key] = ($s !== null && (int) $s['kingdom_id'] === $k) ? $s : null;
        }
        return $this->scopeCache[$key];
    }

    /** The database's today and now, so PHP state agrees with sqlLive(). */
    private function clock(): array
    {
        $r = $this->row('SELECT CURDATE() AS today, NOW() AS now');
        return [
            'today' => (string) ($r['today'] ?? date('Y-m-d')),
            'now' => (string) ($r['now'] ?? date('Y-m-d H:i:s')),
        ];
    }

    private static function dateOrEmpty($v): string
    {
        $s = is_scalar($v) ? substr(trim((string) $v), 0, 10) : '';
        return ($s === '' || $s === '0000-00-00') ? '' : $s;
    }

    /** One line of plain text: non-scalars become '', control characters become spaces, trimmed. */
    private static function line($v): string
    {
        if (!is_scalar($v)) {
            return '';
        }
        $s = (string) $v;
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s, 'UTF-8') > $max ? rtrim(mb_substr($s, 0, $max - 1, 'UTF-8')) . '…' : $s;
    }

    private static function truthy($v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
    }

    private static function json(array $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
