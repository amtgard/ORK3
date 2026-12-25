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

    /**
     * Press Kit is live in the suite (ImpSuite::shipped('press')): the team
     * view ('kit') and the Players downloads ('downloads') in the sub-nav, and
     * the item editor as the hidden 'edit' page. Other modules (the hub, the
     * Planner) reach the editor only through ImpSuite::route('press', $token,
     * $query, 'edit'); it is never listed in the nav, the sub-nav or Urls.
     */
    public const SUITE_MODULE = 'press';
    public const SUITE_PAGES = [
        'kit' => ['label' => 'Kit', 'icon' => 'fa-newspaper', 'route' => 'ImpPress/index'],
        'downloads' => ['label' => 'Downloads', 'icon' => 'fa-download', 'route' => 'ImpPress/downloads'],
        'edit' => ['label' => 'Edit', 'icon' => 'fa-pen', 'route' => 'ImpPress/edit', 'nav' => false],
    ];

    public const TYPES = ['factsheet', 'release', 'statement', 'photo', 'document', 'graphic'];
    public const TEXT_TYPES = ['factsheet', 'release', 'statement'];
    public const SINGLETONS = ['factsheet'];
    public const AUDIENCES = ['team', 'players', 'public'];
    public const REVIEW_DAYS = 180;

    /** An item taken down before its scheduled start was never public after all. */
    private const NEVER_PUBLIC_SQL = 'first_public_at = IF(first_public_at > UTC_TIMESTAMP(), NULL, first_public_at)';

    private const ATTEST_GRAPHIC = 'This is not a photograph of people. Photos go through the Photo Library.';
    private const ATTEST_DOCUMENT = 'Any photos in this file follow the Photo Library rules: no one under 18, everyone pictured agreed, credits shown.';

    private const NOTE_MAX = 200;
    private const MB = 1048576;

    private const E_TYPE = 'Unknown item type.';
    private const E_FOUND = 'That press kit item could not be found.';
    private const E_PUBLIC = 'Only an officer can change a public item.';
    private const E_NOT_YOURS = 'Only an officer, or whoever added this, can archive or delete it.';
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
    private const W_EVENT_LINK = "The release isn't linked to the event: it isn't one of this team's published events.";

    private const E_PUBLISH_PUBLIC = 'Only an officer can make an item public. Ask for it to be made public instead.';
    private const E_STATEMENT = 'Only an officer can share a statement beyond the team.';
    private const E_NO_FILE = 'Upload a file first.';
    private const E_ALREADY_PUBLIC = 'This item is already public.';
    private const E_NOT_LIVE = "This item isn't published.";
    private const E_ARCHIVED = 'This item is already archived.';
    private const E_NOT_ARCHIVED = 'Only an archived item can be restored.';
    private const E_PREFIX = 'A file key prefix is lowercase hex.';
    private const E_PUBLISH_AT = 'Choose a real date and time, or publish now.';
    private const E_FACTS_STALE = 'The numbers changed. Check them again.';
    private const E_DESIGN_SAVE = 'Save the design first.';
    private const E_DESIGN_PHOTO = 'This design uses a photo that is no longer available.';
    private const E_DESIGN_PDF = 'Publish the design as a PDF.';
    private const E_DESIGN_ITEM = 'That item was not published from this design.';

    /** Types a manager may schedule for later (presskit-design 4.4). */
    private const SCHEDULE_TYPES = ['release', 'statement'];

    /** The version note a design publish gets when none is given. */
    private const DESIGN_NOTE = 'Updated from Flyers';

    /** Hours an unnamed stored file may be an upload still saving its row. */
    public const ORPHAN_MIN_AGE_HOURS = 24;

    /** Widest window suiteCalendarEntries() answers. */
    private const CALENDAR_MAX_DAYS = 400;

    /** Most entries pickerItems() offers. */
    private const PICKER_MAX = 200;

    /** Tables whose park rows follow a park to its new kingdom. */
    private const PARK_TABLES = ['imp_press_kit', 'imp_press_item', 'imp_press_hide'];

    /** An item asking an officer to make it public (over alias i). */
    private const AWAITING_SQL = "i.public_requested = 1 AND i.status IN ('draft', 'live')";

    private const NOTICE_REQUEST = 'Saved for the team. An officer needs to make it public.';
    private const NOTICE_CONSENT = 'Saved for the team. It can go public once the uploader gives press use consent.';

    private const BLOCK_TEXT = [
        'photo_removed' => 'Removed from the library on {date}',
        'photo_hidden' => 'Hidden in the library while a report is reviewed',
        'press_withdrawn' => 'The uploader withdrew press use on {date}',
        'no_press_consent' => 'No press use consent. Ask the uploader.',
        'contains_removed_photo' => 'Contains a photo that was taken down. Export it again from Flyers.',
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
     * (NEED_VIEW at [k,p]), and Inherited: the live items (any audience) of
     * every ancestor rung that has IMP on, read-only, each with HiddenHere
     * (this scope hides it from its public page) and CanHideHere (a manager
     * here, and the item is one the public page would show: show_below).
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
        return $this->ok(['Items' => $this->buildItems($rows, false), 'Inherited' => $this->inheritedItems($k, $p)]);
    }

    /** Ancestors' live items as [k,p]'s team sees them (presskit-design 4.6). @return list<array> */
    private function inheritedItems(int $k, int $p): array
    {
        $where = $this->ancestorScopeSql($k, $p);
        if ($where === '') {
            return [];
        }
        $items = $this->buildItems($this->itemRows($where . ' AND ' . ImpPressText::sqlLive('i')), true);
        return $this->markHides($items, $k, $p);
    }

    /** HiddenHere and CanHideHere on inherited items, as seen from [k,p]. */
    private function markHides(array $items, int $k, int $p): array
    {
        if ($items === []) {
            return [];
        }
        $hidden = array_flip((new ImpPressKit())->hiddenIds($k, $p));
        $manager = $this->roleAt($k, $p) === 'manager';
        foreach ($items as $i => $it) {
            $items[$i]['HiddenHere'] = isset($hidden[(int) $it['ItemId']]);
            $items[$i]['CanHideHere'] = $manager && $it['ShowBelow'];
        }
        return $items;
    }

    /**
     * "(scope of rung 1) OR (scope of rung 2) ..." over alias i for every
     * strict ancestor of [k,p] with IMP on; '' when there is none.
     */
    private function ancestorScopeSql(int $k, int $p): string
    {
        $access = Ork3::$Lib->impaccess;
        $parts = [];
        foreach (array_slice($access->ancestors($k, $p), 1) as [$ak, $ap]) {
            if ($access->isEnabled((int) $ak, (int) $ap)) {
                $parts[] = '(' . self::scopeSql('i', (int) $ak, (int) $ap) . ')';
            }
        }
        return $parts === [] ? '' : '(' . implode(' OR ', $parts) . ')';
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
        if ($inherited) {
            $item = $this->markHides([$item], $viewerK, $viewerP)[0];
        }
        $item['Body'] = ImpPressText::decodeBody((string) $row['body']);
        $item['Rev'] = self::textRev($row);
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
     * (array per presskit-design 3.1), ShowUntil, ReviewBy, NamesOfficers, Audience.
     * A singleton type with $itemId 0 updates the scope's existing one. On a
     * Public item the title and summary ride in the draft as _title and
     * _summary until publish.
     *
     * A new release started from an event also takes EventDetailId (and
     * EventId, which must then be the detail's event): the link is stored
     * only when the detail belongs to a published event the scope may use
     * (ImpPressKit::eventPrefill's rule); otherwise the release is saved
     * without it and a warning says so.
     *
     * Audience is the one chosen for when the item is published. It is kept
     * with a draft (which only the team sees, whatever it says) and ignored
     * on a published item, whose audience only publish() changes. A member
     * can't store one they may not publish at, nor replace an officer's.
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
        // Rev: the draft as the editor loaded it. Someone else's save since then is not written over.
        if ($row !== null && array_key_exists('Rev', $in) && (string) $in['Rev'] !== self::textRev($row)) {
            return $this->stale($row);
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
        $audience = self::draftAudience($type, $role, $row, $in['Audience'] ?? '');
        $px = DB_PREFIX;

        if ($row === null) {
            $warnings = array_values($norm['Warnings'] ?? []);
            $detail = 0;
            $askedDetail = $type === 'release' ? max(0, (int) ($in['EventDetailId'] ?? 0)) : 0;
            if ($askedDetail > 0) {
                $detail = $this->eventDetailAt($k, $p, $askedDetail, max(0, (int) ($in['EventId'] ?? 0)));
                if ($detail === 0) {
                    $warnings[] = self::W_EVENT_LINK;
                }
            }
            $bind = [
                'k' => $k, 'p' => $p, 'type' => $type, 'title' => $title, 'summary' => $summary, 'draft' => $draftJson,
                'audience' => $audience !== '' ? $audience : 'team',
                'show_until' => $dates['ShowUntil'] ?? '', 'review_by' => $dates['ReviewBy'] ?? '',
                'names' => array_key_exists('NamesOfficers', $in) ? (self::truthy($in['NamesOfficers']) ? 1 : 0) : 0,
                'detail' => $detail, 'actor' => $this->actor, 'actor2' => $this->actor,
            ];
            $ok = $this->exec(
                "INSERT INTO {$px}imp_press_item
                    (kingdom_id, park_id, type, title, summary, audience, status, body, draft_body,
                     show_until, review_by, names_officers, event_calendardetail_id, created_by, created_at, updated_by, updated_at)
                 VALUES (:k, :p, :type, :title, :summary, :audience, 'draft', '', :draft,
                         NULLIF(:show_until, ''), NULLIF(:review_by, ''), :names, :detail, :actor, NOW(), :actor2, NOW())",
                $bind
            );
            $id = $ok ? $this->lastId() : 0;
            if ($id <= 0) {
                return $this->fail(self::E_SAVE);
            }
            $this->audit(
                'pressSave',
                ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type],
                'imp_press_item',
                $id,
                null,
                $detail > 0 ? ['status' => 'draft', 'event_calendardetail_id' => $detail] : ['status' => 'draft']
            );
            return $this->ok(['ItemId' => $id, 'Rev' => $this->revOf($id), 'Warnings' => $warnings]);
        }

        $id = (int) $row['imp_press_item_id'];
        $set = ['draft_body = :draft', 'updated_by = :actor', 'updated_at = NOW()'];
        $bind = ['draft' => $draftJson, 'actor' => $this->actor, 'id' => $id];
        if (!$public) {
            $set[] = 'title = :title';
            $set[] = 'summary = :summary';
            $bind += ['title' => $title, 'summary' => $summary];
        }
        if ($audience !== '') {
            $set[] = 'audience = :audience';
            $bind['audience'] = $audience;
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
        // The row is held while it is compared again, so two saves at once can't both pass.
        $this->db->BeginTrans();
        try {
            $this->row("SELECT imp_press_item_id FROM {$px}imp_press_item WHERE imp_press_item_id = :id FOR UPDATE", ['id' => $id]);
            $now = $this->rawItem($id);
            if (array_key_exists('Rev', $in) && $now !== null && (string) $in['Rev'] !== self::textRev($now)) {
                $this->db->RollbackTrans();
                return $this->stale($now);
            }
            if (!$this->exec("UPDATE {$px}imp_press_item SET " . implode(', ', $set) . ' WHERE imp_press_item_id = :id', $bind)
                || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_SAVE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPress::saveText: ' . $e->getMessage());
            return $this->fail(self::E_SAVE);
        }
        $this->audit('pressSave', ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type], 'imp_press_item', $id, ['status' => (string) $row['status']], ['status' => (string) $row['status']]);
        return $this->ok(['ItemId' => $id, 'Rev' => $this->revOf($id), 'Warnings' => array_values($norm['Warnings'] ?? [])]);
    }

    /** A fingerprint of what the text editor shows of an item, to tell whether someone else saved it since. */
    private static function textRev(array $row): string
    {
        return md5((string) json_encode(array_map(
            static fn (string $c): string => (string) ($row[$c] ?? ''),
            ['title', 'summary', 'draft_body', 'show_until', 'review_by', 'names_officers']
        ), JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function revOf(int $id): string
    {
        $row = $this->rawItem($id);
        return $row === null ? '' : self::textRev($row);
    }

    /** The answer to a save made from an older draft: Conflict, and the Rev that a second, knowing save sends. */
    private function stale(array $row): array
    {
        $r = $this->fail('Someone else saved this while you had it open. Save again to keep yours in place of theirs, or reload the page to see theirs.');
        return $r + ['Conflict' => true, 'Rev' => self::textRev($row)];
    }

    /**
     * The audience to store with a text draft, or '' to leave what is there:
     * nothing (or nonsense) was sent, the item is not a draft, or the choice
     * or the stored audience is not this role's to make (publish()'s rule).
     */
    private static function draftAudience(string $type, string $role, ?array $row, $asked): string
    {
        $asked = is_string($asked) ? $asked : '';
        if (!in_array($asked, self::AUDIENCES, true) || ($row !== null && (string) $row['status'] !== 'draft')) {
            return '';
        }
        if ($role === 'manager') {
            return $asked;
        }
        $may = $type === 'statement' ? ['team'] : ['team', 'players'];
        return in_array($asked, $may, true) && ($row === null || in_array((string) $row['audience'], $may, true)) ? $asked : '';
    }

    /**
     * $detailId when it is a calendar detail of a published event [k,p] may
     * use (ImpPressKit::eventPrefill's rule: a park's own events, a kingdom's
     * own events, any event at Amtgard) and, with $eventId > 0, of that
     * event; else 0.
     */
    private function eventDetailAt(int $k, int $p, int $detailId, int $eventId): int
    {
        if ($detailId <= 0) {
            return 0;
        }
        if ($p > 0) {
            $scope = 'e.park_id = ' . $p;
        } elseif ($k > 0) {
            $scope = 'e.kingdom_id = ' . $k;
        } else {
            $scope = '1 = 1';
        }
        $bind = ['d' => $detailId];
        $sameEvent = '';
        if ($eventId > 0) {
            $sameEvent = ' AND e.event_id = :e';
            $bind['e'] = $eventId;
        }
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT cd.event_calendardetail_id
               FROM {$px}event_calendardetail cd
               JOIN {$px}event e ON e.event_id = cd.event_id
              WHERE cd.event_calendardetail_id = :d AND e.status = 'published' AND {$scope}{$sameEvent}",
            $bind
        );
        return $r === null ? 0 : (int) $r['event_calendardetail_id'];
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
        return $this->createFileFrom($k, $p, $in, $tmpPath, $clientName, '', 0, []);
    }

    /**
     * createFile() with what a design publish adds: $kindOnly ('' = any
     * accepted kind, 'pdf' for a design), the source design id and the
     * library photos inside version 1.
     */
    private function createFileFrom(int $k, int $p, array $in, string $tmpPath, string $clientName, string $kindOnly, int $designId, array $photoIds): array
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

        $stored = $this->sniffAndStore($k, $p, $tmpPath, $clientName, '', $kindOnly);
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
                     public_requested, requested_by, requested_at, show_until, current_version, source_design_id,
                     reviewed_by, reviewed_at, created_by, created_at, updated_by, updated_at, published_by, published_at)
                 VALUES (:k, :p, :type, :title, :summary, :audience, 'live', '', '',
                         :req, :req_by, IF(:req2 = 1, NOW(), NULL), NULLIF(:show_until, ''), 1, :design,
                         :a1, NOW(), :a2, NOW(), :a3, NOW(), :a4, NOW())",
                [
                    'k' => $k, 'p' => $p, 'type' => $type, 'title' => $title, 'summary' => $summary, 'audience' => $audience,
                    'req' => $requested ? 1 : 0, 'req_by' => $requested ? $this->actor : 0, 'req2' => $requested ? 1 : 0,
                    'show_until' => $dates['ShowUntil'] ?? '', 'design' => max(0, $designId),
                    'a1' => $this->actor, 'a2' => $this->actor, 'a3' => $this->actor, 'a4' => $this->actor,
                ]
            );
            $id = $ok ? $this->lastId() : 0;
            if ($id <= 0 || !$this->insertVersion($id, 1, $stored, '', $photoIds)) {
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
            ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type, 'bytes' => (int) $stored['Bytes'], 'source_design_id' => $designId],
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
        return $this->addVersionFrom($itemId, $note, $attest, $tmpPath, $clientName, $photoIds, '');
    }

    /** addVersion() limited to one stored kind ($kindOnly 'pdf' for a design publish; '' = the item's family). */
    private function addVersionFrom(int $itemId, string $note, bool $attest, string $tmpPath, string $clientName, array $photoIds, string $kindOnly): array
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
        $stored = $this->sniffAndStore($k, $p, $tmpPath, $clientName, $type, $kindOnly);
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
    // Lifecycle (presskit-design 4.4)
    // =======================================================================

    /**
     * Put an item live at $audience. team/players: any role, unless the item
     * is Public (manager) or a statement going beyond team (manager).
     * public: manager; a press photo also needs Press Use. A text item's
     * draft becomes its live body (and a Public item's draft title and
     * summary go live with it). An empty review_by on a fact sheet becomes
     * today + 180 d; an empty show_until stays empty, so an item stays up
     * until someone says otherwise. Publish validation answers the first
     * failing message.
     *
     * $publishAt ('Y-m-d H:i' or 'Y-m-d H:i:s', '' = now) schedules a release
     * or statement (S-SHOULD-1): honoured only for a manager and only when it
     * is in the future; otherwise the item goes live now (publish_at NULL).
     * A value that is not a real date and time is refused. It is a wall-clock
     * time in $tz (the browser's IANA zone; empty or not a zone = PHP's
     * default zone) and is stored in UTC. The zone may also ride after the
     * time, '2026-12-09 14:00 America/Chicago' (Model_ImpPress::item_publish
     * passes three arguments).
     *
     * @return array{Status:int, Error:string, Item?:array|null}
     */
    public function publish(int $itemId, string $audience, string $publishAt = '', string $tz = ''): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        [$k, $p] = [(int) $row['kingdom_id'], (int) $row['park_id']];
        $role = $this->roleAt($k, $p);
        if (is_array($role)) {
            return $role;
        }
        if (!in_array($audience, self::AUDIENCES, true)) {
            return $this->fail(self::E_AUDIENCE);
        }
        $manager = $role === 'manager';
        $type = (string) $row['type'];
        if (!$manager) {
            if (self::isPublicItem($row)) {
                return $this->denied(self::E_PUBLIC);
            }
            if ($audience === 'public') {
                return $this->denied(self::E_PUBLISH_PUBLIC);
            }
            if ($type === 'statement' && $audience !== 'team') {
                return $this->denied(self::E_STATEMENT);
            }
        }
        if ($type === 'photo' && $audience === 'players') {
            return $this->fail(self::E_PHOTO_AUDIENCE);
        }
        $publishAt = trim($publishAt);
        if (trim($tz) === '' && preg_match('/^(\S+[ T]\S+)\s+(\S+)$/', $publishAt, $zm) === 1) {
            [$publishAt, $tz] = [$zm[1], $zm[2]];
        }
        $scheduleAt = '';
        if ($publishAt !== '') {
            $at = self::dateTimeOrNull($publishAt);
            $atUtc = $at === null ? '' : self::toUtc($at, self::zoneOr($tz));
            if ($atUtc === '') {
                return $this->fail(self::E_PUBLISH_AT);
            }
            if ($manager && in_array($type, self::SCHEDULE_TYPES, true) && $atUtc > $this->clock()['now']) {
                $scheduleAt = $atUtc;
            }
        }
        if ($type === 'photo' && $audience === 'public' && !(new ImpPressConsent())->isGranted((int) $row['imp_photo_id'])) {
            return $this->fail(self::BLOCK_TEXT['no_press_consent']);
        }

        // What goes live, validated.
        $title = (string) $row['title'];
        $summary = (string) $row['summary'];
        $set = [];
        $bind = [];
        if (in_array($type, self::TEXT_TYPES, true)) {
            $hasDraft = (string) $row['draft_body'] !== '';
            $src = ImpPressText::decodeBody((string) ($hasDraft ? $row['draft_body'] : $row['body']));
            if (isset($src['_title']) && is_string($src['_title'])) {
                $title = $src['_title'];
            }
            if (isset($src['_summary']) && is_string($src['_summary'])) {
                $summary = $src['_summary'];
            }
            unset($src['_title'], $src['_summary']);
            $err = self::titleSummaryError(self::line($title), self::line($summary));
            if ($err !== null) {
                return $this->fail($err);
            }
            $norm = ImpPressText::normalizeBody($type, $src);
            if ((int) $norm['Status'] !== 0) {
                return $this->fail((string) $norm['Error']);
            }
            $body = $norm['Body'];
            if ($type === 'factsheet') {
                $body['facts'] = $this->storedFacts($row);
            }
            $set[] = 'title = :title';
            $set[] = 'summary = :summary';
            $set[] = 'body = :body';
            $set[] = "draft_body = ''";
            $bind += ['title' => self::line($title), 'summary' => self::line($summary), 'body' => self::json($body)];
        } else {
            $err = self::titleSummaryError(self::line($title), self::line($summary));
            if ($err !== null) {
                return $this->fail($err);
            }
            if ($type === 'photo') {
                $norm = ImpPressText::normalizeBody('photo', ImpPressText::decodeBody((string) $row['body']));
                if ((int) $norm['Status'] !== 0) {
                    return $this->fail((string) $norm['Error']);
                }
            } elseif ((int) $row['current_version'] <= 0) {
                return $this->fail(self::E_NO_FILE);
            }
        }

        $clock = $this->clock();
        if (self::dateOrEmpty($row['review_by'] ?? null) === '' && $type === 'factsheet') {
            $set[] = "review_by = NULLIF(:review_by, '')";
            $bind['review_by'] = self::addDays($clock['today'], self::REVIEW_DAYS);
        }
        // When the public first saw it (UTC): what lets ImpPressPublic::withdrawn() say it came down.
        $firstPublic = (string) ($row['first_public_at'] ?? '');
        if ($firstPublic === '' || $firstPublic > $clock['now']) {
            $set[] = "first_public_at = NULLIF(:first_public, '')";
            $bind['first_public'] = $audience !== 'public' ? '' : ($scheduleAt !== '' ? $scheduleAt : $clock['now']);
        }

        if ($scheduleAt !== '') {
            $set[] = "publish_at = NULLIF(:publish_at, '')";
            $bind['publish_at'] = $scheduleAt;
        } else {
            $set[] = 'publish_at = NULL';
        }
        $set = array_merge($set, [
            "status = 'live'", 'audience = :audience',
            'published_by = :a1', 'published_at = NOW()', 'reviewed_by = :a2', 'reviewed_at = NOW()',
            'public_requested = 0', 'updated_by = :a3', 'updated_at = NOW()',
        ]);
        $bind += ['audience' => $audience, 'a1' => $this->actor, 'a2' => $this->actor, 'a3' => $this->actor, 'id' => $itemId];
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'imp_press_item SET ' . implode(', ', $set) . ' WHERE imp_press_item_id = :id', $bind)) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit(
            'pressPublish',
            ['kingdom_id' => $k, 'park_id' => $p, 'type' => $type],
            'imp_press_item',
            $itemId,
            ['status' => (string) $row['status'], 'audience' => (string) $row['audience']],
            ['status' => 'live', 'audience' => $audience, 'publish_at' => $scheduleAt]
        );
        return $this->ok(['Item' => $this->get($itemId, $k, $p)]);
    }

    /** Any role: ask an officer to make the item public. */
    public function requestPublic(int $itemId): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $role = $this->roleAt((int) $row['kingdom_id'], (int) $row['park_id']);
        if (is_array($role)) {
            return $role;
        }
        if (self::isPublicItem($row)) {
            return $this->fail(self::E_ALREADY_PUBLIC);
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_press_item
                SET public_requested = 1, requested_by = :actor, requested_at = NOW(), updated_by = :actor2, updated_at = NOW()
              WHERE imp_press_item_id = :id',
            ['actor' => $this->actor, 'actor2' => $this->actor, 'id' => $itemId]
        )) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit(
            'pressRequestPublic',
            ['kingdom_id' => (int) $row['kingdom_id'], 'park_id' => (int) $row['park_id']],
            'imp_press_item',
            $itemId,
            ['public_requested' => (int) $row['public_requested']],
            ['public_requested' => 1]
        );
        return $this->ok(['Item' => $this->get($itemId, (int) $row['kingdom_id'], (int) $row['park_id'])]);
    }

    /** Take a published item back to draft. A text item with no draft keeps its live words as the draft. */
    public function unpublish(int $itemId): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $gate = $this->editGate($row);
        if ($gate !== null) {
            return $gate;
        }
        if ((string) $row['status'] !== 'live') {
            return $this->fail(self::E_NOT_LIVE);
        }
        $set = "status = 'draft'";
        if (in_array((string) $row['type'], self::TEXT_TYPES, true) && (string) $row['draft_body'] === '') {
            $set .= ', draft_body = body';
        }
        return $this->changeStatus($row, $set, 'draft', 'pressUnpublish');
    }

    /** Move an item to the archive (draft or live). A member only their own. */
    public function archive(int $itemId): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $gate = $this->removeGate($row);
        if ($gate !== null) {
            return $gate;
        }
        if ((string) $row['status'] === 'archived') {
            return $this->fail(self::E_ARCHIVED);
        }
        return $this->changeStatus($row, "status = 'archived'", 'archived', 'pressArchive');
    }

    /** Bring an archived item back as a draft. */
    public function restore(int $itemId): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $gate = $this->editGate($row);
        if ($gate !== null) {
            return $gate;
        }
        if ((string) $row['status'] !== 'archived') {
            return $this->fail(self::E_NOT_ARCHIVED);
        }
        $set = "status = 'draft'";
        if (in_array((string) $row['type'], self::TEXT_TYPES, true) && (string) $row['draft_body'] === '') {
            $set .= ', draft_body = body';
        }
        return $this->changeStatus($row, $set, 'draft', 'pressRestore');
    }

    /**
     * Delete an item (a member only their own): status 'deleted', every file version stamped deleted
     * and its file removed after the commit. A press photo just flips its
     * status (the library photo is never touched).
     */
    public function delete(int $itemId): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $gate = $this->removeGate($row);
        if ($gate !== null) {
            return $gate;
        }
        $px = DB_PREFIX;
        $keys = [];
        $this->db->BeginTrans();
        try {
            foreach ($this->rows("SELECT file_key FROM {$px}imp_press_version WHERE imp_press_item_id = :id FOR UPDATE", ['id' => $itemId]) as $v) {
                $keys[] = (string) $v['file_key'];
            }
            $ok = $this->exec(
                "UPDATE {$px}imp_press_item
                    SET status = 'deleted', public_requested = 0, " . self::NEVER_PUBLIC_SQL . ", updated_by = :actor, updated_at = NOW()
                  WHERE imp_press_item_id = :id AND status <> 'deleted'",
                ['actor' => $this->actor, 'id' => $itemId]
            ) && $this->exec(
                "UPDATE {$px}imp_press_version SET deleted_by = :actor, deleted_at = NOW()
                  WHERE imp_press_item_id = :id AND deleted_at IS NULL",
                ['actor' => $this->actor, 'id' => $itemId]
            );
            if (!$ok) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_SAVE);
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail(self::E_SAVE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPress::delete rolled back: ' . $e->getMessage());
            return $this->fail(self::E_SAVE);
        }
        // A file that will not unlink is left for the file sweep; the item is gone either way.
        $media = new ImpPressMedia();
        foreach ($keys as $key) {
            $media->delete($key);
        }
        $this->audit(
            'pressDelete',
            ['kingdom_id' => (int) $row['kingdom_id'], 'park_id' => (int) $row['park_id'], 'type' => (string) $row['type'], 'versions' => count($keys)],
            'imp_press_item',
            $itemId,
            ['status' => (string) $row['status']],
            ['status' => 'deleted']
        );
        return $this->ok();
    }

    /** "Still right": restamps the review and sets the next review date (today + 180 d). */
    public function markReviewed(int $itemId): array
    {
        $row = $this->rawItem($itemId);
        if ($row === null) {
            return $this->fail(self::E_FOUND);
        }
        $gate = $this->editGate($row);
        if ($gate !== null) {
            return $gate;
        }
        $next = self::addDays($this->clock()['today'], self::REVIEW_DAYS);
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . "imp_press_item
                SET reviewed_by = :actor, reviewed_at = NOW(), review_by = NULLIF(:review_by, ''), updated_by = :actor2, updated_at = NOW()
              WHERE imp_press_item_id = :id",
            ['actor' => $this->actor, 'actor2' => $this->actor, 'review_by' => $next, 'id' => $itemId]
        )) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit(
            'pressReviewed',
            ['kingdom_id' => (int) $row['kingdom_id'], 'park_id' => (int) $row['park_id']],
            'imp_press_item',
            $itemId,
            ['review_by' => self::dateOrEmpty($row['review_by'] ?? null)],
            ['review_by' => $next]
        );
        return $this->ok(['Item' => $this->get($itemId, (int) $row['kingdom_id'], (int) $row['park_id'])]);
    }

    /** One status change with its audit row; $set is literal SQL built from constants. */
    private function changeStatus(array $row, string $set, string $post, string $action): array
    {
        $id = (int) $row['imp_press_item_id'];
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . "imp_press_item SET {$set}, " . self::NEVER_PUBLIC_SQL . ", updated_by = :actor, updated_at = NOW() WHERE imp_press_item_id = :id",
            ['actor' => $this->actor, 'id' => $id]
        )) {
            return $this->fail(self::E_SAVE);
        }
        [$k, $p] = [(int) $row['kingdom_id'], (int) $row['park_id']];
        $this->audit($action, ['kingdom_id' => $k, 'park_id' => $p], 'imp_press_item', $id, ['status' => (string) $row['status']], ['status' => $post]);
        return $this->ok(['Item' => $this->get($id, $k, $p)]);
    }

    // =======================================================================
    // Approved ORK facts (S-SHOULD-2)
    // =======================================================================

    /**
     * Managers. Write the live ORK numbers into the scope's fact sheet, as
     * {as_of, lines}. $token is the one ImpPressKit::orkFacts() gave the
     * screen the manager approved; when the numbers have moved since, the
     * approval is refused so nobody approves numbers they did not see. The
     * facts go into the live body (when the sheet has been published) and the
     * draft (when one is open); a scope with no fact sheet gets a new draft
     * one that carries them.
     *
     * @return array{Status:int, Error:string, ItemId?:int, Facts?:array}
     */
    public function approveFacts(int $k, int $p, string $token): array
    {
        $chk = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $chk['Status'] !== 0) {
            return ['Status' => (int) $chk['Status'], 'Error' => (string) $chk['Error']];
        }
        $kit = new ImpPressKit();
        $kit->setActor($this->actor);
        $now = $kit->orkFacts($k, $p);
        if ((int) $now['Status'] !== 0) {
            return ['Status' => (int) $now['Status'], 'Error' => (string) $now['Error']];
        }
        if ($token === '' || !hash_equals((string) $now['Token'], $token)) {
            return $this->fail(self::E_FACTS_STALE);
        }
        $facts = ['as_of' => (string) $now['AsOf'], 'lines' => array_values((array) $now['Lines'])];

        $px = DB_PREFIX;
        $found = $this->row(
            "SELECT imp_press_item_id FROM {$px}imp_press_item i
              WHERE " . self::scopeSql('i', $k, $p) . " AND i.type = 'factsheet' AND i.status <> 'deleted'
              ORDER BY i.imp_press_item_id LIMIT 1"
        );
        $row = $found === null ? null : $this->rawItem((int) $found['imp_press_item_id']);

        if ($row === null) {
            $title = self::clip((string) ($this->scope($k, $p)['name'] ?? '') . ' fact sheet', ImpPressText::TITLE_MAX);
            $ok = $this->exec(
                "INSERT INTO {$px}imp_press_item
                    (kingdom_id, park_id, type, title, summary, audience, status, body, draft_body,
                     created_by, created_at, updated_by, updated_at)
                 VALUES (:k, :p, 'factsheet', :title, :summary, 'team', 'draft', '', :draft, :a1, NOW(), :a2, NOW())",
                [
                    'k' => $k, 'p' => $p, 'title' => $title, 'summary' => self::clip($title, ImpPressText::SUMMARY_MAX),
                    'draft' => self::json(['body' => '', 'facts' => $facts]), 'a1' => $this->actor, 'a2' => $this->actor,
                ]
            );
            $id = $ok ? $this->lastId() : 0;
            if ($id <= 0) {
                return $this->fail(self::E_SAVE);
            }
            $this->audit('pressFacts', ['kingdom_id' => $k, 'park_id' => $p, 'as_of' => $facts['as_of']], 'imp_press_item', $id, null, ['facts' => count($facts['lines'])]);
            return $this->ok(['ItemId' => $id, 'Facts' => $facts]);
        }

        $id = (int) $row['imp_press_item_id'];
        $set = [];
        $bind = ['actor' => $this->actor, 'id' => $id];
        foreach (['body', 'draft_body'] as $col) {
            if ((string) $row[$col] === '') {
                continue;
            }
            $b = ImpPressText::decodeBody((string) $row[$col]);
            $b['facts'] = $facts;
            $set[] = "{$col} = :{$col}";
            $bind[$col] = self::json($b);
        }
        if ($set === []) {
            // Neither published nor drafted yet: the facts start the draft.
            $set[] = 'draft_body = :draft_body';
            $bind['draft_body'] = self::json(['body' => '', 'facts' => $facts]);
        }
        $set[] = 'updated_by = :actor';
        $set[] = 'updated_at = NOW()';
        if (!$this->exec("UPDATE {$px}imp_press_item SET " . implode(', ', $set) . ' WHERE imp_press_item_id = :id', $bind)) {
            return $this->fail(self::E_SAVE);
        }
        $prior = $this->storedFacts($row);
        $this->audit(
            'pressFacts',
            ['kingdom_id' => $k, 'park_id' => $p, 'as_of' => $facts['as_of']],
            'imp_press_item',
            $id,
            ['as_of' => is_array($prior) ? (string) ($prior['as_of'] ?? '') : ''],
            ['as_of' => $facts['as_of'], 'facts' => count($facts['lines'])]
        );
        return $this->ok(['ItemId' => $id, 'Facts' => $facts]);
    }

    // =======================================================================
    // Publish from a Print Studio design (S-SHOULD-6; spec 7.6, R43, R46)
    // =======================================================================

    /**
     * Store a PDF exported from a saved design as a document item: a new one,
     * or a new version of the item this design was published to before
     * ($in['ItemId'] names it; 0 finds the scope's newest item from this
     * design). $in: ItemId, Title (defaults to the design's name), Summary,
     * Audience (new items; a non-manager asking public lands at team with a
     * request), Note (new versions; defaults to "Updated from Print Studio").
     *
     * The server names the photos (R43): the design must be readable from
     * [k,p] and at $rev ("Save the design first."), and the version records
     * the union of $photoIds and ImpDesign::photoIds(), each placeable here.
     * Only a PDF is accepted (8 MB ceiling through the usual sniff).
     *
     * @return array{Status:int, Error:string, ItemId?:int, Version?:int, Url?:string, Audience?:string, Notice?:string}
     */
    public function publishFromDesign(int $k, int $p, int $designId, int $rev, array $photoIds, array $in, string $pdfPath): array
    {
        $role = $this->roleAt($k, $p);
        if (is_array($role)) {
            return $role;
        }
        $design = $this->savedDesign($designId, $rev, $k, $p);
        if ($design === null) {
            return $this->fail(self::E_DESIGN_SAVE);
        }
        $ids = [];
        foreach (array_merge($photoIds, $design['PhotoIds']) as $id) {
            $id = is_numeric($id) ? (int) $id : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        ksort($ids);
        $ids = array_values($ids);
        $photos = new ImpPhoto();
        foreach ($ids as $id) {
            if (!$photos->isVisible($id, $k, $p)) {
                return $this->fail(self::E_DESIGN_PHOTO);
            }
        }

        $itemId = is_numeric($in['ItemId'] ?? null) ? (int) $in['ItemId'] : 0;
        if ($itemId > 0) {
            $row = $this->rawItem($itemId);
            if ($row === null || !self::inScope($row, $k, $p) || (string) $row['type'] !== 'document'
                || (int) $row['source_design_id'] !== $designId) {
                return $this->fail(self::E_DESIGN_ITEM);
            }
        } else {
            $prev = $this->row(
                'SELECT imp_press_item_id FROM ' . DB_PREFIX . 'imp_press_item i
                  WHERE ' . self::scopeSql('i', $k, $p) . " AND i.type = 'document' AND i.status <> 'deleted'
                    AND i.source_design_id = :d
                  ORDER BY i.imp_press_item_id DESC LIMIT 1",
                ['d' => $designId]
            );
            $itemId = $prev === null ? 0 : (int) $prev['imp_press_item_id'];
        }

        if ($itemId > 0) {
            $note = self::line($in['Note'] ?? '');
            $r = $this->addVersionFrom($itemId, $note === '' ? self::DESIGN_NOTE : $note, true, $pdfPath, 'design.pdf', $ids, 'pdf');
            return (int) $r['Status'] !== 0 ? $r : $r + ['Url' => self::urlFor('document', $itemId)];
        }

        $title = self::line($in['Title'] ?? '');
        $r = $this->createFileFrom($k, $p, [
            'Title' => $title === '' ? self::clip(self::line($design['Name']), ImpPressText::TITLE_MAX) : $title,
            'Summary' => $in['Summary'] ?? '',
            'Audience' => $in['Audience'] ?? 'team',
            'Attest' => true,
        ], $pdfPath, 'design.pdf', 'pdf', $designId, $ids);
        return (int) $r['Status'] !== 0 ? $r : $r + ['Url' => self::urlFor('document', (int) $r['ItemId'])];
    }

    /**
     * The scope's non-deleted items published from $designId, newest first,
     * as the team sees them; [] for a viewer without a role at [k,p].
     *
     * @return list<array>
     */
    public function designItems(int $k, int $p, int $designId): array
    {
        if ($designId <= 0 || !is_string($this->roleAt($k, $p))) {
            return [];
        }
        $rows = $this->itemRows(self::scopeSql('i', $k, $p) . " AND i.status <> 'deleted' AND i.source_design_id = " . (int) $designId);
        usort($rows, static fn (array $a, array $b): int => (int) $b['imp_press_item_id'] <=> (int) $a['imp_press_item_id']);
        return $this->buildItems($rows, false);
    }

    /**
     * Takedown hook (ImpSuite::photoStatusChanged). On 'removed', the file of
     * every version made from a design that contains the photo is deleted
     * and the version stamped deleted_at; the item stays, blocked
     * (contains_removed_photo, "Re-export from Print Studio"). 'hidden' and
     * 'active' change nothing: availability is derived on every read (R46).
     * Checks the photo's stored status, so a stray call deletes nothing.
     */
    public function suitePhotoStatus(int $photoId, string $status): void
    {
        if ($photoId <= 0 || $status !== 'removed') {
            return;
        }
        $px = DB_PREFIX;
        $photo = $this->row("SELECT status FROM {$px}imp_photo WHERE imp_photo_id = :id", ['id' => $photoId]);
        if ($photo !== null && (string) $photo['status'] !== 'removed') {
            return;
        }
        $this->purgeVersions($this->rows(
            "SELECT DISTINCT v.imp_press_version_id, v.imp_press_item_id, v.version_no, v.file_key,
                    i.kingdom_id, i.park_id
               FROM {$px}imp_press_version_photo vp
               JOIN {$px}imp_press_version v ON v.imp_press_version_id = vp.imp_press_version_id
               JOIN {$px}imp_press_item i ON i.imp_press_item_id = v.imp_press_item_id
              WHERE vp.imp_photo_id = :ph AND v.deleted_at IS NULL",
            ['ph' => $photoId]
        ), $photoId);
    }

    /**
     * The same pass as suitePhotoStatus('removed') for [k,p]'s versions whose
     * photos are already removed (or gone), for a hook call that was missed.
     * Needs no actor: it only deletes copies of photos that were taken down.
     *
     * @return array{Status:int, Error:string, Deleted:int}
     */
    public function reconcileRemoved(int $k, int $p): array
    {
        if ($k < 0 || $p < 0) {
            return $this->ok(['Deleted' => 0]);
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT DISTINCT v.imp_press_version_id, v.imp_press_item_id, v.version_no, v.file_key,
                    i.kingdom_id, i.park_id
               FROM {$px}imp_press_item i
               JOIN {$px}imp_press_version v ON v.imp_press_item_id = i.imp_press_item_id AND v.deleted_at IS NULL
               JOIN {$px}imp_press_version_photo vp ON vp.imp_press_version_id = v.imp_press_version_id
               LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = vp.imp_photo_id
              WHERE " . self::scopeSql('i', $k, $p) . " AND (ph.imp_photo_id IS NULL OR ph.status = 'removed')"
        );
        return $this->ok(['Deleted' => $this->purgeVersions($rows, 0)]);
    }

    /**
     * Stamp each version deleted and remove its file (after the stamp, so a
     * file that will not unlink is left for the file sweep, never served).
     * One audit row per version. Returns how many versions were stamped.
     */
    private function purgeVersions(array $rows, int $photoId): int
    {
        $media = new ImpPressMedia();
        $n = 0;
        foreach ($rows as $v) {
            $vid = (int) $v['imp_press_version_id'];
            if (!$this->exec(
                'UPDATE ' . DB_PREFIX . 'imp_press_version SET deleted_by = :actor, deleted_at = NOW()
                  WHERE imp_press_version_id = :vid AND deleted_at IS NULL',
                ['actor' => $this->actor, 'vid' => $vid]
            )) {
                continue;
            }
            $n++;
            $media->delete((string) $v['file_key']);
            $this->audit(
                'pressPhotoRemoved',
                ['kingdom_id' => (int) $v['kingdom_id'], 'park_id' => (int) $v['park_id'], 'version' => (int) $v['version_no'], 'imp_photo_id' => $photoId],
                'imp_press_item',
                (int) $v['imp_press_item_id'],
                ['version' => (int) $v['version_no'], 'deleted' => 0],
                ['version' => (int) $v['version_no'], 'deleted' => 1]
            );
        }
        return $n;
    }

    /**
     * The design as [k,p] may publish it: active, readable from [k,p] and at
     * $rev. null otherwise (also while Print Studio is not installed).
     *
     * @return array{Name:string, PhotoIds:list<int>}|null
     */
    private function savedDesign(int $designId, int $rev, int $k, int $p): ?array
    {
        if ($designId <= 0 || $rev <= 0 || !class_exists('ImpDesign')) {
            return null;
        }
        $d = new ImpDesign();
        $d->setActor($this->actor);
        $s = $d->summary($designId, $k, $p);
        if ($s === null || (string) $s['Status'] !== 'active' || (int) $s['Rev'] !== $rev) {
            return null;
        }
        return [
            'Name' => (string) $s['Name'],
            'PhotoIds' => array_values(array_map('intval', (array) $d->photoIds($designId))),
        ];
    }

    // =======================================================================
    // Attention (presskit-design 4.5, 5.7)
    // =======================================================================

    /**
     * What needs the team at [k,p]: items asking to go public (managers
     * only), the scope's own draft or live items whose review is due, live
     * items that are blocked, and a stale media contact. All zero for a
     * viewer without a role there.
     *
     * @return array{Awaiting:int, ReviewDue:int, Blocked:int, ContactStale:bool, Total:int}
     */
    public function attention(int $k, int $p): array
    {
        $out = ['Awaiting' => 0, 'ReviewDue' => 0, 'Blocked' => 0, 'ContactStale' => false, 'Total' => 0];
        if (!is_string($this->roleAt($k, $p))) {
            return $out;
        }
        $px = DB_PREFIX;
        // An expired live item (show_until before today) has left the kit: it is not due or blocked.
        // today is the PHP-local date, as for buildItems' ReviewDue and sqlLive().
        $today = $this->clock()['today'];
        $r = $this->row(
            "SELECT
                SUM(CASE WHEN (i.status = 'draft' OR i.show_until IS NULL OR i.show_until >= :t1)
                          AND ((i.review_by IS NOT NULL AND i.review_by < :t2)
                           OR (i.names_officers = 1 AND kt.officer_changed_at IS NOT NULL
                               AND (i.reviewed_at IS NULL OR i.reviewed_at < kt.officer_changed_at)))
                         THEN 1 ELSE 0 END) AS due,
                SUM(CASE WHEN i.status = 'live' AND (i.show_until IS NULL OR i.show_until >= :t3)
                          AND NOT (" . ImpPressText::sqlUnblocked('i') . ") THEN 1 ELSE 0 END) AS blocked
               FROM {$px}imp_press_item i
               LEFT JOIN {$px}imp_press_kit kt ON kt.kingdom_id = i.kingdom_id AND kt.park_id = i.park_id
              WHERE " . self::scopeSql('i', $k, $p) . " AND i.status IN ('draft', 'live')",
            ['t1' => $today, 't2' => $today, 't3' => $today]
        );
        $out['ReviewDue'] = (int) ($r['due'] ?? 0);
        $out['Blocked'] = (int) ($r['blocked'] ?? 0);
        $out['Awaiting'] = $this->awaitingCount($k, $p);
        $kit = new ImpPressKit();
        $kit->setActor($this->actor);
        $g = $kit->get($k, $p);
        $out['ContactStale'] = (int) $g['Status'] === 0 && !empty($g['Contact']['Stale']);
        $out['Total'] = $out['Awaiting'] + $out['ReviewDue'] + $out['Blocked'] + ($out['ContactStale'] ? 1 : 0);
        return $out;
    }

    /** Items at [k,p] asking to go public; 0 unless the actor manages [k,p]. */
    public function awaitingCount(int $k, int $p): int
    {
        if ($this->roleAt($k, $p) !== 'manager') {
            return 0;
        }
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_press_item i WHERE ' . self::scopeSql('i', $k, $p) . ' AND ' . self::AWAITING_SQL
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /**
     * Items at [k,p] asking to go public, oldest request first; [] unless
     * the actor manages [k,p].
     *
     * @return list<array{ItemId:int, Type:string, Title:string, By:string, Since:string, Url:string}>
     */
    public function awaiting(int $k, int $p, int $limit = 100): array
    {
        if ($this->roleAt($k, $p) !== 'manager') {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $px = DB_PREFIX;
        $token = ImpAccess::scopeToken($k, $p);
        $out = [];
        foreach ($this->rows(
            "SELECT i.imp_press_item_id, i.type, i.title, i.requested_at, COALESCE(m.persona, '') AS persona
               FROM {$px}imp_press_item i
               LEFT JOIN {$px}mundane m ON m.mundane_id = i.requested_by AND i.requested_by > 0
              WHERE " . self::scopeSql('i', $k, $p) . ' AND ' . self::AWAITING_SQL . "
              ORDER BY i.requested_at IS NULL, i.requested_at, i.imp_press_item_id
              LIMIT {$limit}"
        ) as $r) {
            $id = (int) $r['imp_press_item_id'];
            $out[] = [
                'ItemId' => $id,
                'Type' => (string) $r['type'],
                'Title' => (string) $r['title'],
                'By' => (string) $r['persona'],
                'Since' => (string) ($r['requested_at'] ?? ''),
                'Url' => 'ImpPress/edit/' . $token . '&item=' . $id,
            ];
        }
        return $out;
    }

    // =======================================================================
    // Shell provider methods (spec 4.2)
    // =======================================================================

    /** Items waiting on a manager at [k,p] (= awaitingCount). */
    public function suitePendingCount(int $k, int $p): int
    {
        return $this->awaitingCount($k, $p);
    }

    /** Needs-you rows: [{Id, What, Who, Since, Urgent, UrgentLabel, Route}]. */
    public function suitePendingItems(int $k, int $p, int $limit): array
    {
        $out = [];
        foreach ($this->awaiting($k, $p, $limit) as $a) {
            $out[] = [
                'Id' => $a['ItemId'],
                'What' => 'Make public: “' . $a['Title'] . '”',
                'Who' => $a['By'],
                'Since' => $a['Since'],
                'Urgent' => false,
                'UrgentLabel' => '',
                'Route' => $a['Url'],
            ];
        }
        return $out;
    }

    /** Profile links: ImpPressKit::profileLinks (works with no actor). */
    public function suiteProfileLinks(int $k, int $p, int $uid): array
    {
        return (new ImpPressKit())->profileLinks($k, $p, $uid);
    }

    /**
     * Read-only Planner chips for [from, to] (Y-m-d, at most CALENDAR_MAX_DAYS
     * apart): Review-by dates of draft and live items (Kind 'review'),
     * Show-until dates of live items ('show_until') and future publish times
     * of scheduled items ('scheduled'). [] for a viewer without a role.
     *
     * @return list<array{Date:string, Time:string, Title:string, Route:string, Icon:string, Kind:string}>
     */
    public function suiteCalendarEntries(int $k, int $p, string $from, string $to): array
    {
        if (!self::isYmd($from) || !self::isYmd($to) || $from > $to
            || (strtotime($to) - strtotime($from)) / 86400 > self::CALENDAR_MAX_DAYS
            || !is_string($this->roleAt($k, $p))) {
            return [];
        }
        $px = DB_PREFIX;
        // publish_at is UTC: the local days [from, to] as a UTC range.
        $zone = self::localZone();
        $f3 = self::toUtc($from . ' 00:00:00', $zone);
        $t3 = self::toUtc(self::addDays($to, 1) . ' 00:00:00', $zone);
        $rows = $this->rows(
            "SELECT i.imp_press_item_id, i.title, i.status, i.review_by, i.show_until, i.publish_at
               FROM {$px}imp_press_item i
              WHERE " . self::scopeSql('i', $k, $p) . " AND i.status IN ('draft', 'live')
                AND ((i.review_by BETWEEN :f1 AND :t1)
                  OR (i.status = 'live' AND i.show_until BETWEEN :f2 AND :t2)
                  OR (i.status = 'live' AND i.publish_at > UTC_TIMESTAMP() AND i.publish_at >= :f3 AND i.publish_at < :t3))
              ORDER BY i.imp_press_item_id
              LIMIT 500",
            ['f1' => $from, 't1' => $to, 'f2' => $from, 't2' => $to, 'f3' => $f3, 't3' => $t3]
        );
        $now = $this->clock()['now'];
        $token = ImpAccess::scopeToken($k, $p);
        $out = [];
        foreach ($rows as $r) {
            $route = 'ImpPress/edit/' . $token . '&item=' . (int) $r['imp_press_item_id'];
            $title = (string) $r['title'];
            $review = self::dateOrEmpty($r['review_by'] ?? null);
            if ($review !== '' && $review >= $from && $review <= $to) {
                $out[] = ['Date' => $review, 'Time' => '', 'Title' => 'Review: ' . $title, 'Route' => $route, 'Icon' => 'fa-clipboard-check', 'Kind' => 'review'];
            }
            if ((string) $r['status'] !== 'live') {
                continue;
            }
            $until = self::dateOrEmpty($r['show_until'] ?? null);
            if ($until !== '' && $until >= $from && $until <= $to) {
                $out[] = ['Date' => $until, 'Time' => '', 'Title' => 'Last day in the kit: ' . $title, 'Route' => $route, 'Icon' => 'fa-hourglass-end', 'Kind' => 'show_until'];
            }
            // Stored in UTC; the chip's day and time are the site's local ones.
            $atUtc = (string) ($r['publish_at'] ?? '');
            $at = self::utcToLocal($atUtc);
            $atDay = substr($at, 0, 10);
            if ($at !== '' && $atDay >= $from && $atDay <= $to && $atUtc > $now) {
                $out[] = ['Date' => $atDay, 'Time' => substr($at, 11, 5), 'Title' => 'Goes live: ' . $title, 'Route' => $route, 'Icon' => 'fa-newspaper', 'Kind' => 'scheduled'];
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['Date'], $a['Time']] <=> [$b['Date'], $b['Time']]);
        return $out;
    }

    /** How many of the park's kit, item and hide rows still name a kingdom other than $newKingdomId. */
    public function suiteParkRows(int $parkId, int $newKingdomId): int
    {
        if ($parkId <= 0) {
            return 0;
        }
        $n = 0;
        foreach (self::PARK_TABLES as $table) {
            $r = $this->row(
                'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $table . ' WHERE park_id = :p AND kingdom_id <> :k',
                ['p' => $parkId, 'k' => $newKingdomId]
            );
            $n += $r === null ? 0 : (int) $r['n'];
        }
        return $n;
    }

    /**
     * Re-home the park's kit row, items and hides under the new kingdom.
     * Runs inside ImpAccess::onParkTransferred()'s transaction and opens
     * none of its own.
     */
    public function suiteParkTransferred(int $parkId, int $newKingdomId): bool
    {
        if ($parkId <= 0 || $newKingdomId <= 0) {
            return false;
        }
        $moved = $this->suiteParkRows($parkId, $newKingdomId);
        foreach (self::PARK_TABLES as $table) {
            if (!$this->exec(
                'UPDATE ' . DB_PREFIX . $table . ' SET kingdom_id = :k WHERE park_id = :p AND kingdom_id <> :k2',
                ['k' => $newKingdomId, 'p' => $parkId, 'k2' => $newKingdomId]
            )) {
                return false;
            }
        }
        if ($moved > 0) {
            $this->audit('pressParkTransferred', ['park_id' => $parkId, 'kingdom_id' => $newKingdomId], 'imp_park', $parkId, null, ['kingdom_id' => $newKingdomId, 'rows' => $moved]);
        }
        return true;
    }

    // =======================================================================
    // For the Planner (spec 7.7)
    // =======================================================================

    /**
     * Kit entries a Planner item may link: the scope's own live items, newest
     * change first. PublicUrl is a link a journalist can open (audience
     * public, live, unblocked) or ''. [] for a viewer without a role.
     *
     * @return list<array{Id:int, Title:string, Kind:string, Audience:string, PublicUrl:string}>
     */
    public function pickerItems(int $k, int $p): array
    {
        if (!is_string($this->roleAt($k, $p))) {
            return [];
        }
        $out = [];
        foreach (array_slice($this->itemRows(self::scopeSql('i', $k, $p) . ' AND ' . ImpPressText::sqlLive('i')), 0, self::PICKER_MAX) as $r) {
            $out[] = [
                'Id' => (int) $r['imp_press_item_id'],
                'Title' => (string) $r['title'],
                'Kind' => (string) $r['type'],
                'Audience' => (string) $r['audience'],
                'PublicUrl' => $this->publicUrlFor($r, true),
            ];
        }
        return $out;
    }

    /**
     * One kit entry as a Planner item references it; null when there is no
     * such item or the actor may not see its scope's team side. A deleted,
     * archived, draft, expired or blocked item reads Available false.
     *
     * @return array{Id:int, Title:string, Kind:string, Audience:string, Available:bool, PublicUrl:string}|null
     */
    public function itemRef(int $itemId): ?array
    {
        if ($itemId <= 0) {
            return null;
        }
        $rows = $this->itemRows("i.imp_press_item_id = {$itemId}");
        if ($rows === []) {
            return null;
        }
        $r = $rows[0];
        if (!$this->canViewTeam($this->actor, (int) $r['kingdom_id'], (int) $r['park_id'])) {
            return null;
        }
        $clock = $this->clock();
        $available = ImpPressText::effectiveState($r, $clock['today'], $clock['now']) === 'live' && self::blockFor($r)[0] === '';
        return [
            'Id' => $itemId,
            'Title' => (string) $r['title'],
            'Kind' => (string) $r['type'],
            'Audience' => (string) $r['audience'],
            'Available' => $available,
            'PublicUrl' => $this->publicUrlFor($r, $available),
        ];
    }

    /** The public link of an item that is public, live ($live) and unblocked, else ''. */
    private function publicUrlFor(array $r, bool $live): string
    {
        if (!$live || (string) $r['audience'] !== 'public' || self::blockFor($r)[0] !== '') {
            return '';
        }
        return ImpSuite::publicUrl(self::urlFor((string) $r['type'], (int) $r['imp_press_item_id']));
    }

    // =======================================================================
    // File sweep (mirror of ImpPhoto::fileSweep, for DIR_IMP . 'press/')
    // =======================================================================

    /**
     * CLI or ORK admin. Reports (and with $apply deletes) stored press files
     * whose version is stamped deleted or whose item is deleted or gone, and
     * files no version row names that are older than ORPHAN_MIN_AGE_HOURS;
     * reports live versions whose file is missing. $onlyPrefix limits the
     * sweep to file keys that start with it ('' = the whole folder).
     *
     * @return array{Status:int, Error:string, Applied?:bool, Removed?:list<array>, Orphans?:list<array>, Missing?:list<array>, Failed?:list<string>}
     */
    public function fileSweep(bool $apply, string $onlyPrefix = ''): array
    {
        if (PHP_SAPI !== 'cli' && !Ork3::$Lib->impaccess->isManager($this->actor, 0, 0)) {
            return $this->denied();
        }
        if (preg_match('/^[0-9a-f]{0,32}$/', $onlyPrefix) !== 1) {
            return $this->fail(self::E_PREFIX);
        }
        $media = new ImpPressMedia();
        $disk = [];
        foreach ($media->storedFiles() as $key => $f) {
            if ($onlyPrefix === '' || strncmp((string) $key, $onlyPrefix, strlen($onlyPrefix)) === 0) {
                $disk[(string) $key] = $f;
            }
        }
        $px = DB_PREFIX;
        $rows = [];
        foreach ($this->rows(
            "SELECT v.file_key, v.ext, v.version_no, v.imp_press_item_id, v.deleted_at, COALESCE(i.status, '') AS item_status
               FROM {$px}imp_press_version v
               LEFT JOIN {$px}imp_press_item i ON i.imp_press_item_id = v.imp_press_item_id
              WHERE v.file_key LIKE :pfx",
            ['pfx' => $onlyPrefix . '%']
        ) as $r) {
            $dead = ($r['deleted_at'] ?? null) !== null || in_array((string) $r['item_status'], ['', 'deleted'], true);
            $rows[(string) $r['file_key']] = [
                'ItemId' => (int) $r['imp_press_item_id'], 'Version' => (int) $r['version_no'], 'Ext' => (string) $r['ext'], 'Dead' => $dead,
            ];
        }
        $cutoff = time() - self::ORPHAN_MIN_AGE_HOURS * 3600;
        $removed = [];
        $orphans = [];
        $missing = [];
        $failed = [];
        foreach ($disk as $key => $f) {
            $row = $rows[$key] ?? null;
            if ($row !== null && !$row['Dead']) {
                continue;
            }
            if ($row === null && (int) $f['mtime'] > $cutoff) {
                continue; // maybe an upload still saving its row
            }
            if ($row === null) {
                $orphans[] = ['FileKey' => $key, 'Bytes' => (int) $f['bytes']];
            } else {
                $removed[] = ['FileKey' => $key, 'ItemId' => $row['ItemId'], 'Version' => $row['Version'], 'Bytes' => (int) $f['bytes']];
            }
            if ($apply) {
                foreach ($media->delete($key) as $path) {
                    $failed[] = $path;
                }
            }
        }
        foreach ($rows as $key => $row) {
            if (!$row['Dead'] && $media->path($key, $row['Ext']) === null) {
                $missing[] = ['FileKey' => $key, 'ItemId' => $row['ItemId'], 'Version' => $row['Version']];
            }
        }
        return $this->ok(['Applied' => $apply, 'Removed' => $removed, 'Orphans' => $orphans, 'Missing' => $missing, 'Failed' => $failed]);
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
                // publish_at is stored in UTC; PublishAt is the site's local time, PublishAtUtc the stored value.
                'PublishAt' => self::utcToLocal($r['publish_at'] ?? null),
                'PublishAtUtc' => self::utcToLocal($r['publish_at'] ?? null) === '' ? '' : substr((string) $r['publish_at'], 0, 19),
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
                    'Remove' => $canEdit && $this->mayRemove($r, $manager),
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
                // {itemId}.v{n}: Controller_ImpPress::FILE_ARG (a '&v=' query never reaches the version).
                'Url' => $deleted ? '' : 'ImpPress/file/' . $itemId . '.v' . $n,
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

    /** editGate(), and a member may archive or delete only what they added themselves. */
    private function removeGate(array $row): ?array
    {
        $gate = $this->editGate($row);
        if ($gate !== null) {
            return $gate;
        }
        return $this->mayRemove($row, $this->roleAt((int) $row['kingdom_id'], (int) $row['park_id']) === 'manager')
            ? null
            : $this->denied(self::E_NOT_YOURS);
    }

    private function mayRemove(array $row, bool $manager): bool
    {
        return $manager || ($this->actor > 0 && (int) $row['created_by'] === $this->actor);
    }

    /**
     * Sniff, check the family (when $family is set) and the scope's quota,
     * then store. $kindOnly ('' = any) limits the accepted kind ('pdf' for
     * a design publish). The returned envelope carries ImpPressMedia::store()'s
     * keys plus Family and Mime.
     */
    private function sniffAndStore(int $k, int $p, string $tmpPath, string $clientName, string $family, string $kindOnly = ''): array
    {
        $media = new ImpPressMedia();
        $sniff = $media->sniff($tmpPath, $clientName);
        if ((int) $sniff['Status'] !== 0) {
            return ['Status' => 1, 'Error' => (string) $sniff['Error']];
        }
        if ($kindOnly !== '' && (string) $sniff['Kind'] !== $kindOnly) {
            return $this->fail(self::E_DESIGN_PDF);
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

    /**
     * Today and now on the clocks sqlLive() uses, so PHP state agrees with it.
     * now is the database's UTC_TIMESTAMP(): publish_at is stored in UTC (PHP
     * runs in the site's zone, the database in UTC). today is the PHP-local
     * date: show_until and review_by are calendar days in the site's zone,
     * and the date defaults (today + 180 d ...) count from the local day.
     */
    private function clock(): array
    {
        $r = $this->row('SELECT UTC_TIMESTAMP() AS now');
        return [
            'today' => date('Y-m-d'),
            'now' => (string) ($r['now'] ?? gmdate('Y-m-d H:i:s')),
        ];
    }

    /** PHP's default zone: the site's local time (config sets it). */
    private static function localZone(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }

    /** $tz when it names a real time zone (a browser's IANA name), else PHP's default zone. */
    private static function zoneOr(string $tz): DateTimeZone
    {
        $tz = trim($tz);
        if ($tz !== '' && strlen($tz) <= 64 && preg_match('#^[A-Za-z][A-Za-z0-9_+\-/]*$#', $tz) === 1) {
            try {
                return new DateTimeZone($tz);
            } catch (Throwable $e) {
                // Not a zone PHP knows: the site's own zone.
            }
        }
        return self::localZone();
    }

    /** 'Y-m-d H:i:s' read as a wall-clock time in $zone, as 'Y-m-d H:i:s' UTC ('' when unreadable). */
    private static function toUtc(string $at, DateTimeZone $zone): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at, $zone);
        return $d === false ? '' : $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** A stored UTC DATETIME as 'Y-m-d H:i:s' in PHP's local zone ('' for NULL, empty or a zero date). */
    private static function utcToLocal($v): string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';
        if ($s === '' || strncmp($s, '0000-00-00', 10) === 0) {
            return '';
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($s, 0, 19), new DateTimeZone('UTC'));
        return $d === false ? '' : $d->setTimezone(self::localZone())->format('Y-m-d H:i:s');
    }

    private static function dateOrEmpty($v): string
    {
        $s = is_scalar($v) ? substr(trim((string) $v), 0, 10) : '';
        return ($s === '' || $s === '0000-00-00') ? '' : $s;
    }

    /** 'Y-m-d H:i[:s]' (or with a 'T') as 'Y-m-d H:i:s', or null when it is not a real date and time. */
    private static function dateTimeOrNull(string $v): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', $v, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ($m[6] ?? 0) > 59) {
            return null;
        }
        return sprintf('%s-%s-%s %s:%s:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], (int) ($m[6] ?? 0));
    }

    private static function isYmd(string $v): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** $ymd + $days as Y-m-d (calendar days, no clock). */
    private static function addDays(string $ymd, int $days): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('UTC'));
        return $d === false ? '' : $d->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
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
