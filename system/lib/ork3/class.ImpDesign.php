<?php

require_once __DIR__ . '/imp_db.php';

/**
 * Saved designs (IMP suite): rows of ork_imp_design. Print Studio's have
 * module = 'print' (the default); forModule('image') is the same library over
 * Posts' rows, and neither module can see or change the other's. A design is data, never an image: the doc JSON plus a few
 * columns copied from it, and the library photos it places in
 * ork_imp_design_photo. Nothing here writes a file; thumbnails are drawn in
 * the browser.
 *
 * Photo rules hold on every write and every read: a photo that is not
 * active and visible from the design's scope is dropped from the stored doc
 * on save (and on duplicate), and left out of Photos on reopen (listed in
 * Dropped), so a taken-down photo can never come back through a design.
 *
 * Saving checks rev: a save names the rev it started from, and a stale rev
 * is a Conflict, never an overwrite. Delete is soft (status 'deleted') and
 * removes the photo rows.
 *
 * Scope predicate (Ruling P20): a park scope is d.park_id = :p; a
 * kingdom-level scope (Amtgard included) is d.kingdom_id = :k AND
 * d.park_id = 0; always this object's module. A design is "open from" [k,p] when it
 * is active and either belongs to [k,p] or is a template (is_template = 1)
 * of one of [k,p]'s ancestors (ImpAccess::ancestors) that has IMP on
 * (openFrom()). Templates flow down, never sideways or up: an ancestor's
 * template opens below as an unsaved copy (IsCopy, Can.Save false) and
 * save() never writes a row outside the scope it is called for.
 */
class ImpDesign
{
    use ImpDb;

    public const MODULE_PRINT = 'print';
    /** Posts (Imp/studio): the same rows and rules, a post's doc. */
    public const MODULE_IMAGE = 'image';

    /** What a post is for: the job column of a module 'image' row. */
    public const POST_JOBS = ['event', 'practice', 'newcomer', 'congrats', 'thanks', 'news', 'photo'];

    public const NAME_MAX = 120;

    public const DOC_MAX_BYTES = 65535;

    public const LIST_LIMIT = 200;

    private const SLOT_MAX = 20;

    private const E_NAME = 'Give the design a name.';
    private const E_LARGE = 'This design is too large to save.';
    private const E_DOC = "This design can't be read. Reload the page and try again.";
    private const E_FOUND = 'That design could not be found.';
    private const E_TEMPLATE = 'Only officers can change a template.';
    private const E_OWNER = 'Only the person who made this design or an officer can do that.';
    private const E_PUBLISH = 'Only officers can publish a template.';
    private const E_SAVE = "The design couldn't be saved. Please try again.";

    /** Snapshot keys compared on reopen, in the order changes are listed. */
    private const SNAPSHOT_KEYS = ['name', 'start', 'end', 'startTime', 'endTime', 'place', 'fee'];

    /** The doc clamps each stored snapshot value to this (imp-print-core.js normSnapshot); reopen compares both sides at it. */
    private const SNAPSHOT_MAX = 200;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** Which module's rows this object reads and writes. */
    private string $module = self::MODULE_PRINT;

    /** This library over another module's rows (the shared instance stays on print). */
    public function forModule(string $module): self
    {
        $o = clone $this;
        $o->module = $module === self::MODULE_IMAGE ? self::MODULE_IMAGE : self::MODULE_PRINT;
        return $o;
    }

    // -----------------------------------------------------------------------
    // Save
    // -----------------------------------------------------------------------

    /**
     * Create ($in['DesignId'] = 0) or update a design of [k,p]. $in: DesignId,
     * Name, Doc (array), Rev (the rev the editor started from), TemplateSourceId,
     * Links (codes of copies downloaded before the first save, now this design's).
     * Payload: DesignId, Rev, Dropped (photo ids removed from the stored doc),
     * UpdatedAt. A stale Rev answers Status 1 with Conflict true and the
     * current Rev.
     */
    public function save(int $k, int $p, array $in): array
    {
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $name = $this->cleanName((string) ($in['Name'] ?? ''));
        if ($name === null) {
            return $this->fail(self::E_NAME);
        }
        $doc = $in['Doc'] ?? null;
        if (!is_array($doc)) {
            return $this->fail(self::E_DOC);
        }
        $json = self::encode($doc);
        if ($json === null) {
            return $this->fail(self::E_DOC);
        }
        if (strlen($json) > self::DOC_MAX_BYTES) {
            return $this->fail(self::E_LARGE);
        }
        $cols = $this->docColumns($doc);
        if ($cols === null) {
            return $this->fail(self::E_DOC);
        }
        [$doc, $placed, $dropped] = $this->placeablePhotos($doc, $k, $p);
        $json = (string) self::encode($doc);

        $designId = (int) ($in['DesignId'] ?? 0);
        if ($designId < 0) {
            return $this->fail(self::E_FOUND);
        }
        $px = DB_PREFIX;
        $bind = $cols + ['name' => $name, 'doc' => $json, 'actor' => $this->actor];

        $this->db->BeginTrans();
        try {
            if ($designId === 0) {
                $source = (int) ($in['TemplateSourceId'] ?? 0);
                $sourceRow = $source > 0 ? $this->designRow($source) : null;
                $ok = $this->exec(
                    "INSERT INTO {$px}imp_design
                        (module, kingdom_id, park_id, name, job, product, layout, event_id, event_calendardetail_id,
                         is_template, template_source_id, doc_version, doc, rev, status,
                         created_by, created_at, updated_by, updated_at)
                     VALUES (:module, :k, :p, :name, :job, :product, :layout, :event_id, :detail_id,
                             0, :source, 1, :doc, 1, 'active', :actor, NOW(), :actor2, NOW())",
                    $bind + [
                        'module' => $this->module, 'k' => $k, 'p' => $p, 'actor2' => $this->actor,
                        'source' => ($sourceRow !== null && $this->openFrom($sourceRow, $k, $p)) ? $source : 0,
                    ]
                );
                $designId = $ok ? $this->lastId() : 0;
                if ($designId <= 0) {
                    $this->db->RollbackTrans();
                    return $this->fail(self::E_SAVE);
                }
                $rev = 1;
            } else {
                $cur = $this->row(
                    "SELECT imp_design_id, module, kingdom_id, park_id, is_template, status, rev, updated_by, updated_at
                       FROM {$px}imp_design WHERE imp_design_id = :id FOR UPDATE",
                    ['id' => $designId]
                );
                if ($cur === null || !$this->ownedBy($cur, $k, $p) || (string) $cur['status'] !== 'active') {
                    $this->db->RollbackTrans();
                    return $this->fail(self::E_FOUND);
                }
                if ((int) $cur['is_template'] === 1 && !Ork3::$Lib->impaccess->isManager($this->actor, $k, $p)) {
                    $this->db->RollbackTrans();
                    return $this->denied(self::E_TEMPLATE);
                }
                $stored = (int) $cur['rev'];
                if ((int) ($in['Rev'] ?? 0) !== $stored) {
                    $this->db->RollbackTrans();
                    return $this->conflict($cur);
                }
                $rev = $stored + 1;
                $ok = $this->exec(
                    "UPDATE {$px}imp_design
                        SET name = :name, job = :job, product = :product, layout = :layout, event_id = :event_id,
                            event_calendardetail_id = :detail_id, doc_version = 1, doc = :doc, rev = :rev,
                            updated_by = :actor, updated_at = NOW()
                      WHERE imp_design_id = :id AND rev = :stored",
                    $bind + ['rev' => $rev, 'id' => $designId, 'stored' => $stored]
                );
                if (!$ok) {
                    $this->db->RollbackTrans();
                    return $this->fail(self::E_SAVE);
                }
            }
            if (!$this->writePhotoRows($designId, $placed)) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_SAVE);
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail(self::E_SAVE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpDesign::save rolled back: ' . $e->getMessage());
            return $this->fail(self::E_SAVE);
        }

        if ((int) ($in['DesignId'] ?? 0) === 0) {
            $this->audit('designCreate', ['kingdom_id' => $k, 'park_id' => $p, 'name' => $name], 'imp_design', $designId, null, ['name' => $name]);
        }
        if (is_array($in['Links'] ?? null) && $in['Links'] !== []) {
            // The codes of copies downloaded before this first save.
            $links = Ork3::$Lib->implink;
            $links->setActor($this->actor);
            $links->adopt('design', $designId, $k, $p, $in['Links']);
        }
        $after = $this->designRow($designId);
        return $this->ok([
            'DesignId' => $designId,
            'Rev' => $rev,
            'Dropped' => $dropped,
            'UpdatedAt' => $after === null ? '' : (string) $after['updated_at'],
        ]);
    }

    // -----------------------------------------------------------------------
    // Read
    // -----------------------------------------------------------------------

    /** One design opened from [k,p] (payload Design, Doc, Photos, Dropped, Event, EventGone, EventChanges). */
    public function get(int $designId, int $k, int $p): array
    {
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $px = DB_PREFIX;
        $r = $designId > 0 ? $this->row(
            "SELECT d.*, COALESCE(m.persona, '') AS updated_persona
               FROM {$px}imp_design d
               LEFT JOIN {$px}mundane m ON m.mundane_id = d.updated_by
              WHERE d.imp_design_id = :id",
            ['id' => $designId]
        ) : null;
        if ($r === null || !$this->openFrom($r, $k, $p)) {
            return $this->fail(self::E_FOUND);
        }
        $doc = self::decode((string) $r['doc']);
        $dk = (int) $r['kingdom_id'];
        $dp = (int) $r['park_id'];
        $isCopy = !($dk === $k && $dp === $p);
        $isTemplate = (int) $r['is_template'] === 1;
        $isManager = Ork3::$Lib->impaccess->isManager($this->actor, $dk, $dp);
        $owns = $this->actor > 0 && (int) $r['created_by'] === $this->actor;
        $scope = Ork3::$Lib->impaccess->resolveScope(ImpAccess::scopeToken($dk, $dp));

        [$photos, $dropped] = $this->reopenPhotos($doc, $k, $p);
        [$event, $gone, $changes] = $this->reopenEvent($doc, $k, $p);

        return $this->ok([
            'Design' => [
                'DesignId' => (int) $r['imp_design_id'],
                'Name' => (string) $r['name'],
                'Rev' => (int) $r['rev'],
                'Job' => (string) $r['job'],
                'Product' => (string) $r['product'],
                'Layout' => (string) $r['layout'],
                'IsTemplate' => $isTemplate,
                'TemplateSourceId' => (int) $r['template_source_id'],
                'ScopeToken' => ImpAccess::scopeToken($dk, $dp),
                'ScopeName' => $scope === null ? '' : (string) $scope['name'],
                'UpdatedAt' => (string) $r['updated_at'],
                'UpdatedBy' => (string) $r['updated_persona'],
                'IsCopy' => $isCopy,
                'Can' => [
                    'Save' => !$isCopy && (!$isTemplate || $isManager),
                    'Rename' => !$isCopy && ($owns || $isManager),
                    'Delete' => !$isCopy && ($owns || $isManager),
                    'Template' => !$isCopy && $isManager,
                ],
            ],
            'Doc' => $doc,
            'Photos' => $photos,
            'Dropped' => $dropped,
            'Event' => $event,
            'EventGone' => $gone,
            'EventChanges' => $changes,
            // Visits to its printed codes; null without a counted code.
            'Scans' => $isCopy ? null : (Ork3::$Lib->implink->visitsFor('design', [$designId])[$designId] ?? null),
        ]);
    }

    /** The scope [k, p] of an active design, or null. */
    public function scopeOf(int $designId): ?array
    {
        $r = $this->activeDesign($designId);
        return $r === null ? null : [(int) $r['kingdom_id'], (int) $r['park_id']];
    }

    /** The scope's active designs, newest first, at most LIST_LIMIT (payload Designs). */
    public function listFor(int $k, int $p): array
    {
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $px = DB_PREFIX;
        [$scope, $bind] = self::scopeWhere($k, $p);
        $limit = self::LIST_LIMIT;
        $rows = $this->rows(
            "SELECT d.imp_design_id, d.name, d.job, d.product, d.layout, d.event_id, d.is_template, d.updated_at,
                    d.rev, d.doc, d.created_by, COALESCE(m.persona, '') AS updated_persona, COALESCE(e.name, '') AS event_name
               FROM {$px}imp_design d
               LEFT JOIN {$px}mundane m ON m.mundane_id = d.updated_by
               LEFT JOIN {$px}event e ON e.event_id = d.event_id AND d.event_id > 0
              WHERE {$scope} AND d.module = :module AND d.status = 'active'
              ORDER BY d.updated_at DESC, d.imp_design_id DESC
              LIMIT {$limit}",
            $bind + ['module' => $this->module]
        );
        $isManager = Ork3::$Lib->impaccess->isManager($this->actor, $k, $p);
        $scans = Ork3::$Lib->implink->visitsFor('design', array_column($rows, 'imp_design_id'));
        $out = [];
        foreach ($rows as $r) {
            $owns = $this->actor > 0 && (int) $r['created_by'] === $this->actor;
            $out[] = [
                'DesignId' => (int) $r['imp_design_id'],
                'Name' => (string) $r['name'],
                'Job' => (string) $r['job'],
                'Product' => (string) $r['product'],
                'Layout' => (string) $r['layout'],
                'EventId' => (int) $r['event_id'],
                'EventName' => (string) $r['event_name'],
                'IsTemplate' => (int) $r['is_template'] === 1,
                'UpdatedAt' => (string) $r['updated_at'],
                'UpdatedBy' => (string) $r['updated_persona'],
                'Rev' => (int) $r['rev'],
                'Scans' => $scans[(int) $r['imp_design_id']] ?? null,
                'Doc' => self::decode((string) $r['doc']),
                'Can' => ['Rename' => $owns || $isManager, 'Delete' => $owns || $isManager, 'Template' => $isManager],
            ];
        }
        return $this->ok(['Designs' => $out]);
    }

    /**
     * Templates open from [k,p]: the enabled ancestors' (nearest ancestor
     * first), then the scope's own; newest first within a scope, at most
     * LIST_LIMIT in all. Payload Templates: list of [DesignId, Name, Job,
     * Product, Layout, Doc, FromToken, FromName, Own]. One query for the rows.
     */
    public function templatesFor(int $k, int $p): array
    {
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        // Rung 0 is [k,p] itself; the others count only with IMP on there.
        $rungs = [];
        foreach (Ork3::$Lib->impaccess->ancestors($k, $p) as $i => [$ak, $ap]) {
            if ($i === 0 || Ork3::$Lib->impaccess->isEnabled((int) $ak, (int) $ap)) {
                $rungs[] = [(int) $ak, (int) $ap];
            }
        }
        $where = [];
        $bind = ['module' => $this->module];
        foreach ($rungs as $i => [$ak, $ap]) {
            if ($ap > 0) {
                $where[] = "d.park_id = :p{$i}";
                $bind['p' . $i] = $ap;
            } else {
                $where[] = "(d.kingdom_id = :k{$i} AND d.park_id = 0)";
                $bind['k' . $i] = $ak;
            }
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT d.imp_design_id, d.kingdom_id, d.park_id, d.name, d.job, d.product, d.layout, d.doc, d.updated_at
               FROM {$px}imp_design d
              WHERE (" . implode(' OR ', $where) . ") AND d.module = :module AND d.status = 'active' AND d.is_template = 1
              ORDER BY d.updated_at DESC, d.imp_design_id DESC",
            $bind
        );
        // Rung order: the ancestors nearest first, then the scope's own.
        $order = [];
        $names = [];
        $n = count($rungs);
        foreach ($rungs as $i => [$ak, $ap]) {
            $token = ImpAccess::scopeToken($ak, $ap);
            $order[$token] = $i === 0 ? $n : $i;
            $scope = Ork3::$Lib->impaccess->resolveScope($token);
            $names[$token] = $scope === null ? '' : (string) $scope['name'];
        }
        $byRung = [];
        foreach ($rows as $r) {
            $token = ImpAccess::scopeToken((int) $r['kingdom_id'], (int) $r['park_id']);
            if (!isset($order[$token])) {
                continue;   // a park row of a kingdom-level rung: not this scope's
            }
            $byRung[$order[$token]][] = [
                'DesignId' => (int) $r['imp_design_id'],
                'Name' => (string) $r['name'],
                'Job' => (string) $r['job'],
                'Product' => (string) $r['product'],
                'Layout' => (string) $r['layout'],
                'Doc' => self::decode((string) $r['doc']),
                'FromToken' => $token,
                'FromName' => $names[$token],
                'Own' => $order[$token] === $n,
            ];
        }
        ksort($byRung);
        $out = $byRung === [] ? [] : array_merge(...array_values($byRung));
        return $this->ok(['Templates' => array_slice($out, 0, self::LIST_LIMIT)]);
    }

    // -----------------------------------------------------------------------
    // Rename, delete, duplicate
    // -----------------------------------------------------------------------

    /**
     * Rename: the creator or a manager of the design's own scope. Payload
     * Name. Bumps rev, so an editor still open on the old rev gets the
     * conflict sentence on its next save instead of saving the old name back.
     */
    public function rename(int $designId, string $name): array
    {
        $r = $this->activeDesign($designId);
        if ($r === null) {
            return $this->fail(self::E_FOUND);
        }
        $refusal = $this->ownerOrManager($r);
        if ($refusal !== null) {
            return $refusal;
        }
        $clean = $this->cleanName($name);
        if ($clean === null) {
            return $this->fail(self::E_NAME);
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_design SET name = :name, rev = rev + 1, updated_by = :actor, updated_at = NOW() WHERE imp_design_id = :id',
            ['name' => $clean, 'actor' => $this->actor, 'id' => $designId]
        )) {
            return $this->fail(self::E_SAVE);
        }
        $this->audit('designRename', ['imp_design_id' => $designId], 'imp_design', $designId, ['name' => (string) $r['name']], ['name' => $clean]);
        return $this->ok(['Name' => $clean]);
    }

    /** Soft delete: status 'deleted' and the photo rows removed. Same people as rename. */
    public function delete(int $designId): array
    {
        $r = $this->activeDesign($designId);
        if ($r === null) {
            return $this->fail(self::E_FOUND);
        }
        $refusal = $this->ownerOrManager($r);
        if ($refusal !== null) {
            return $refusal;
        }
        $px = DB_PREFIX;
        $this->db->BeginTrans();
        try {
            $ok = $this->exec(
                "UPDATE {$px}imp_design SET status = 'deleted', updated_by = :actor, updated_at = NOW() WHERE imp_design_id = :id",
                ['actor' => $this->actor, 'id' => $designId]
            ) && $this->exec("DELETE FROM {$px}imp_design_photo WHERE imp_design_id = :id", ['id' => $designId]);
            if (!$ok) {
                $this->db->RollbackTrans();
                return $this->fail("The design couldn't be deleted. Please try again.");
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail("The design couldn't be deleted. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpDesign::delete rolled back: ' . $e->getMessage());
            return $this->fail("The design couldn't be deleted. Please try again.");
        }
        $this->audit('designDelete', ['imp_design_id' => $designId], 'imp_design', $designId, ['status' => 'active'], ['status' => 'deleted']);
        return $this->ok();
    }

    /**
     * Publish ($on) or stop sharing a design as a template for its scope and
     * the scopes below it. Managers of the design's own scope only (IMP on
     * there). Not an edit: rev and updated_at are left alone, so an editor
     * open on the design does not conflict. Audited. Payload IsTemplate.
     */
    public function setTemplate(int $designId, bool $on): array
    {
        $r = $this->activeDesign($designId);
        if ($r === null) {
            return $this->fail(self::E_FOUND);
        }
        $dk = (int) $r['kingdom_id'];
        $dp = (int) $r['park_id'];
        $gate = $this->gate($dk, $dp);
        if ($gate !== null) {
            return $gate;
        }
        if (!Ork3::$Lib->impaccess->isManager($this->actor, $dk, $dp)) {
            return $this->denied(self::E_PUBLISH);
        }
        $was = (int) $r['is_template'] === 1;
        if ($was !== $on) {
            if (!$this->exec(
                'UPDATE ' . DB_PREFIX . 'imp_design SET is_template = :on WHERE imp_design_id = :id',
                ['on' => $on ? 1 : 0, 'id' => $designId]
            )) {
                return $this->fail("The template couldn't be changed. Please try again.");
            }
            $this->audit('designTemplate', ['imp_design_id' => $designId], 'imp_design', $designId, ['is_template' => $was ? 1 : 0], ['is_template' => $on ? 1 : 0]);
        }
        return $this->ok(['IsTemplate' => $on]);
    }

    /**
     * Copy a design open from [k,p] into [k,p]: "{name} (copy)", not a
     * template, template_source_id = the source, rev 1, photos not placeable
     * from [k,p] dropped. Payload DesignId, Name, Rev, Dropped, Next (the
     * occurrence after the linked one, ['DetailId', 'Start'], or null).
     */
    public function duplicate(int $designId, int $k, int $p): array
    {
        $gate = $this->gate($k, $p);
        if ($gate !== null) {
            return $gate;
        }
        $src = $designId > 0 ? $this->designRow($designId) : null;
        if ($src === null || !$this->openFrom($src, $k, $p)) {
            return $this->fail(self::E_FOUND);
        }
        $suffix = ' (copy)';
        $base = trim(mb_substr((string) $src['name'], 0, self::NAME_MAX - mb_strlen($suffix)));
        $name = $base . $suffix;
        [$doc, $placed, $dropped] = $this->placeablePhotos(self::decode((string) $src['doc']), $k, $p);
        $px = DB_PREFIX;

        $this->db->BeginTrans();
        try {
            $ok = $this->exec(
                "INSERT INTO {$px}imp_design
                    (module, kingdom_id, park_id, name, job, product, layout, event_id, event_calendardetail_id,
                     is_template, template_source_id, doc_version, doc, rev, status,
                     created_by, created_at, updated_by, updated_at)
                 VALUES (:module, :k, :p, :name, :job, :product, :layout, :event_id, :detail_id,
                         0, :source, :doc_version, :doc, 1, 'active', :actor, NOW(), :actor2, NOW())",
                [
                    'module' => $this->module, 'k' => $k, 'p' => $p, 'name' => $name,
                    'job' => (string) $src['job'], 'product' => (string) $src['product'], 'layout' => (string) $src['layout'],
                    'event_id' => (int) $src['event_id'], 'detail_id' => (int) $src['event_calendardetail_id'],
                    'source' => $designId, 'doc_version' => (int) $src['doc_version'], 'doc' => (string) self::encode($doc),
                    'actor' => $this->actor, 'actor2' => $this->actor,
                ]
            );
            $copyId = $ok ? $this->lastId() : 0;
            if ($copyId <= 0 || !$this->writePhotoRows($copyId, $placed)) {
                $this->db->RollbackTrans();
                return $this->fail(self::E_SAVE);
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail(self::E_SAVE);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpDesign::duplicate rolled back: ' . $e->getMessage());
            return $this->fail(self::E_SAVE);
        }
        $this->audit('designCreate', ['kingdom_id' => $k, 'park_id' => $p, 'name' => $name, 'source' => $designId], 'imp_design', $copyId, null, ['name' => $name]);

        $next = null;
        if ((int) $src['event_id'] > 0) {
            $ev = $this->asActor(Ork3::$Lib->impprint, fn ($print) => $print->event($k, $p, (int) $src['event_id'], (int) $src['event_calendardetail_id']));
            if ((int) $ev['Status'] === 0 && is_array($ev['Event']['Next'] ?? null)) {
                $next = $ev['Event']['Next'];
            }
        }
        return $this->ok(['DesignId' => $copyId, 'Name' => $name, 'Rev' => 1, 'Dropped' => $dropped, 'Next' => $next]);
    }

    // -----------------------------------------------------------------------
    // For other modules (Planner, Press Kit, takedowns)
    // -----------------------------------------------------------------------

    /**
     * A design as another module shows it, or null unless the actor may use
     * [k,p] and the design is open from there (or deleted but owned there).
     */
    public function summary(int $designId, int $k, int $p): ?array
    {
        if ($designId <= 0 || $this->gate($k, $p) !== null) {
            return null;
        }
        $r = $this->designRow($designId);
        if ($r === null) {
            return null;
        }
        $deletedHere = (string) $r['status'] === 'deleted' && $this->ownedBy($r, $k, $p);
        if (!$deletedHere && !$this->openFrom($r, $k, $p)) {
            return null;
        }
        $token = ImpAccess::scopeToken($k, $p);
        return [
            'DesignId' => $designId,
            'Name' => (string) $r['name'],
            'Job' => (string) $r['job'],
            'Product' => (string) $r['product'],
            'Status' => (string) $r['status'] === 'active' ? 'active' : 'deleted',
            'IsTemplate' => (int) $r['is_template'] === 1,
            'PhotoIds' => $this->photoIds($designId),
            'UpdatedAt' => (string) $r['updated_at'],
            'Rev' => (int) $r['rev'],
            'Route' => ($this->module === self::MODULE_IMAGE ? 'Imp/studio/' : 'ImpPrint/index/') . $token . '&design=' . $designId,
            'CopyRoute' => 'ImpPrint/index/' . $token . '&template=' . $designId,
        ];
    }

    /**
     * The photo ids stored for an active design; [] for an unknown or deleted
     * one. No access check: callers prove the design is readable through
     * summary() first.
     *
     * @return list<int>
     */
    public function photoIds(int $designId): array
    {
        if ($designId <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT DISTINCT dp.imp_photo_id
               FROM {$px}imp_design_photo dp
               JOIN {$px}imp_design d ON d.imp_design_id = dp.imp_design_id AND d.status = 'active'
              WHERE dp.imp_design_id = :id
              ORDER BY dp.imp_photo_id",
            ['id' => $designId]
        );
        return array_map(static fn (array $r): int => (int) $r['imp_photo_id'], $rows);
    }

    /**
     * Active designs that place the photo: [DesignId, Name, KingdomId, ParkId].
     * No gate; callers are libs that already gated.
     *
     * @return list<array{DesignId:int, Name:string, KingdomId:int, ParkId:int}>
     */
    public function photoUsage(int $photoId): array
    {
        if ($photoId <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT DISTINCT d.imp_design_id, d.name, d.kingdom_id, d.park_id
               FROM {$px}imp_design_photo dp
               JOIN {$px}imp_design d ON d.imp_design_id = dp.imp_design_id
              WHERE dp.imp_photo_id = :photo AND d.status = 'active' AND d.module = :module
              ORDER BY d.imp_design_id",
            ['photo' => $photoId, 'module' => $this->module]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'DesignId' => (int) $r['imp_design_id'],
                'Name' => (string) $r['name'],
                'KingdomId' => (int) $r['kingdom_id'],
                'ParkId' => (int) $r['park_id'],
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** null when the actor may use [k,p] (NEED_VIEW); else the refusal envelope. */
    private function gate(int $k, int $p): ?array
    {
        $g = Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
        if ((int) $g['Status'] === 0) {
            return null;
        }
        return ['Status' => (int) $g['Status'], 'Error' => (string) $g['Error']];
    }

    /** @return array{0:string, 1:array<string,int>} the section-3 scope predicate and its binds */
    private static function scopeWhere(int $k, int $p): array
    {
        return $p > 0 ? ['d.park_id = :scope_p', ['scope_p' => $p]] : ['d.kingdom_id = :scope_k AND d.park_id = 0', ['scope_k' => $k]];
    }

    /** Does the row belong to [k,p] (section-3 predicate, this module), whatever its status? */
    private function ownedBy(array $r, int $k, int $p): bool
    {
        if ((string) $r['module'] !== $this->module) {
            return false;
        }
        return $p > 0 ? (int) $r['park_id'] === $p : ((int) $r['kingdom_id'] === $k && (int) $r['park_id'] === 0);
    }

    /**
     * Is the design open from [k,p]? Active, and either it belongs to [k,p],
     * or it is a template of one of [k,p]'s ancestors (not [k,p] itself) that
     * has IMP on.
     */
    private function openFrom(array $r, int $k, int $p): bool
    {
        if ((string) $r['status'] !== 'active') {
            return false;
        }
        if ($this->ownedBy($r, $k, $p)) {
            return true;
        }
        if ((int) $r['is_template'] !== 1 || (string) $r['module'] !== $this->module) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        foreach (array_slice($access->ancestors($k, $p), 1) as [$ak, $ap]) {
            if ($this->ownedBy($r, (int) $ak, (int) $ap)) {
                return $access->isEnabled((int) $ak, (int) $ap);
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null */
    private function designRow(int $designId): ?array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_design WHERE imp_design_id = :id', ['id' => $designId]);
    }

    /** An active design of this module, or null. */
    private function activeDesign(int $designId): ?array
    {
        $r = $designId > 0 ? $this->designRow($designId) : null;
        return ($r === null || (string) $r['status'] !== 'active' || (string) $r['module'] !== $this->module) ? null : $r;
    }

    /** null when the actor (with IMP on at the design's scope) made it or manages that scope; else the refusal. */
    private function ownerOrManager(array $r): ?array
    {
        $dk = (int) $r['kingdom_id'];
        $dp = (int) $r['park_id'];
        $gate = $this->gate($dk, $dp);
        if ($gate !== null) {
            return $gate;
        }
        if ($this->actor > 0 && (int) $r['created_by'] === $this->actor) {
            return null;
        }
        return Ork3::$Lib->impaccess->isManager($this->actor, $dk, $dp) ? null : $this->denied(self::E_OWNER);
    }

    /** The trimmed name when it is 1 to NAME_MAX characters, else null. */
    private function cleanName(string $name): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $len = mb_strlen($name);
        return ($len < 1 || $len > self::NAME_MAX) ? null : $name;
    }

    /**
     * The columns the server reads from a v1 doc, or null when the doc is not
     * a readable v1 doc (v, job, product, layout).
     *
     * @return array{job:string, product:string, layout:string, event_id:int, detail_id:int}|null
     */
    private function docColumns(array $doc): ?array
    {
        if (($doc['v'] ?? null) !== 1) {
            return null;
        }
        if ($this->module === self::MODULE_IMAGE) {
            // The sizes and layouts live in imp-core.js; here they only have to be keys.
            if (!in_array($doc['job'] ?? null, self::POST_JOBS, true) || !is_array($doc['post'] ?? null)) {
                return null;
            }
            foreach (['product', 'layout'] as $key) {
                if (!is_string($doc[$key] ?? null) || !preg_match('/^[a-z0-9_]{1,20}$/D', $doc[$key])) {
                    return null;
                }
            }
        } else {
            foreach (['job' => ImpPrint::JOBS, 'product' => ImpPrint::PRODUCTS, 'layout' => ImpPrint::LAYOUTS] as $key => $list) {
                if (!is_string($doc[$key] ?? null) || !in_array($doc[$key], $list, true)) {
                    return null;
                }
            }
        }
        if (isset($doc['photos']) && !is_array($doc['photos'])) {
            return null;
        }
        $fill = is_array($doc['fill'] ?? null) ? $doc['fill'] : [];
        $isEvent = ($fill['kind'] ?? '') === 'event';
        $eventId = $isEvent ? max(0, (int) ($fill['eventId'] ?? 0)) : 0;
        return [
            'job' => $doc['job'],
            'product' => $doc['product'],
            'layout' => $doc['layout'],
            'event_id' => $eventId,
            'detail_id' => $eventId > 0 ? max(0, (int) ($fill['detailId'] ?? 0)) : 0,
        ];
    }

    /**
     * Keep only the doc's photos that are placeable from [k,p] (active and
     * visible there). Entries without a usable id are removed silently.
     *
     * @return array{0:array, 1:list<array{0:int, 1:string}>, 2:list<int>} [doc, placed (id, slot), dropped ids]
     */
    private function placeablePhotos(array $doc, int $k, int $p): array
    {
        if (!isset($doc['photos']) || !is_array($doc['photos'])) {
            return [$doc, [], []];
        }
        $photos = Ork3::$Lib->impphoto;
        $kept = [];
        $placed = [];
        $dropped = [];
        foreach ($doc['photos'] as $entry) {
            $id = is_array($entry) ? (int) ($entry['id'] ?? 0) : 0;
            if ($id <= 0) {
                continue;
            }
            if (!$photos->isVisible($id, $k, $p)) {
                if (!in_array($id, $dropped, true)) {
                    $dropped[] = $id;
                }
                continue;
            }
            $kept[] = $entry;
            $slot = mb_substr(trim((string) ($entry['slot'] ?? '')), 0, self::SLOT_MAX);
            $placed[$id . "\0" . ($slot === '' ? 'hero' : $slot)] = [$id, $slot === '' ? 'hero' : $slot];
        }
        $doc['photos'] = $kept;
        return [$doc, array_values($placed), $dropped];
    }

    /** Replace the design's photo rows with $placed. Runs inside the caller's transaction. */
    private function writePhotoRows(int $designId, array $placed): bool
    {
        $px = DB_PREFIX;
        if (!$this->exec("DELETE FROM {$px}imp_design_photo WHERE imp_design_id = :id", ['id' => $designId])) {
            return false;
        }
        foreach ($placed as [$photoId, $slot]) {
            if (!$this->exec(
                "INSERT INTO {$px}imp_design_photo (imp_design_id, imp_photo_id, slot) VALUES (:id, :photo, :slot)",
                ['id' => $designId, 'photo' => $photoId, 'slot' => $slot]
            )) {
                return false;
            }
        }
        return true;
    }

    /** The conflict answer for a stale rev: who saved it, how long ago, and the current rev. */
    private function conflict(array $cur): array
    {
        $by = (int) $cur['updated_by'];
        $who = 'Someone';
        if ($by > 0 && $by === $this->actor) {
            $who = 'You';
        } elseif ($by > 0) {
            $m = $this->row('SELECT persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :uid', ['uid' => $by]);
            $persona = $m === null ? '' : trim((string) $m['persona']);
            $who = $persona !== '' ? $persona : 'Someone';
        }
        $now = $this->row('SELECT NOW() AS now');
        $waited = ImpSuite::waited((string) $cur['updated_at'], $now === null ? date('Y-m-d H:i:s') : (string) $now['now']);
        $when = ($waited === '' || $waited === 'just now') ? 'just now' : $waited . ' ago';
        return [
            'Status' => 1,
            'Error' => $who . ' saved this design ' . $when . '. Save yours as a copy, or reload theirs.',
            'Conflict' => true,
            'Rev' => (int) $cur['rev'],
        ];
    }

    /**
     * The doc's photos as ImpPhoto::get() sees them from [k,p], only when
     * active and visible there; the rest are Dropped.
     *
     * @return array{0:array<int, array>, 1:list<int>}
     */
    private function reopenPhotos(array $doc, int $k, int $p): array
    {
        $photos = [];
        $dropped = [];
        $entries = is_array($doc['photos'] ?? null) ? $doc['photos'] : [];
        $lib = Ork3::$Lib->impphoto;
        foreach ($entries as $entry) {
            $id = is_array($entry) ? (int) ($entry['id'] ?? 0) : 0;
            if ($id <= 0 || isset($photos[$id]) || in_array($id, $dropped, true)) {
                continue;
            }
            $ph = $lib->isVisible($id, $k, $p) ? $this->asActor($lib, fn ($l) => $l->get($id, $k, $p)) : null;
            if (is_array($ph) && ($ph['Status'] ?? '') === 'active') {
                $photos[$id] = $ph;
            } else {
                $dropped[] = $id;
            }
        }
        return [$photos, $dropped];
    }

    /**
     * The linked event as ImpPrint::event() returns it, whether it is gone,
     * and how its snapshot moved since the design was filled.
     *
     * @return array{0:array|null, 1:bool, 2:list<array{Field:string, From:string, To:string}>}
     */
    private function reopenEvent(array $doc, int $k, int $p): array
    {
        $fill = is_array($doc['fill'] ?? null) ? $doc['fill'] : [];
        $eventId = ($fill['kind'] ?? '') === 'event' ? (int) ($fill['eventId'] ?? 0) : 0;
        if ($eventId <= 0) {
            return [null, false, []];
        }
        $exists = $this->row('SELECT event_id FROM ' . DB_PREFIX . 'event WHERE event_id = :id', ['id' => $eventId]);
        if ($exists === null) {
            return [null, true, []];
        }
        $r = $this->asActor(Ork3::$Lib->impprint, fn ($print) => $print->event($k, $p, $eventId, (int) ($fill['detailId'] ?? 0)));
        if ((int) $r['Status'] !== 0 || !is_array($r['Event'] ?? null)) {
            return [null, false, []];
        }
        $event = $r['Event'];
        $then = is_array($fill['snapshot'] ?? null) ? $fill['snapshot'] : null;
        $now = is_array($event['Snapshot'] ?? null) ? $event['Snapshot'] : null;
        $changes = [];
        if ($then !== null && $now !== null && $then !== []) {
            foreach (self::SNAPSHOT_KEYS as $key) {
                if (!array_key_exists($key, $then) || !array_key_exists($key, $now)) {
                    continue;
                }
                $from = self::snapText($then[$key]);
                $to = self::snapText($now[$key]);
                if ($from !== $to) {
                    $changes[] = ['Field' => $key, 'From' => $from, 'To' => $to];
                }
            }
        }
        return [$event, false, $changes];
    }

    /** A snapshot value as compared: clamped to SNAPSHOT_MAX like the stored doc's copy, then trimmed. */
    private static function snapText($v): string
    {
        return is_scalar($v) ? trim(mb_substr((string) $v, 0, self::SNAPSHOT_MAX)) : '';
    }

    /** Run $fn on another lib object acting as this one's actor; restore its actor after. */
    private function asActor(object $lib, callable $fn)
    {
        $prev = $lib->actor();
        $lib->setActor($this->actor);
        try {
            return $fn($lib);
        } finally {
            $lib->setActor($prev);
        }
    }

    private static function encode(array $doc): ?string
    {
        $json = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        return $json === false ? null : $json;
    }

    private static function decode(string $json): array
    {
        $d = json_decode($json, true);
        return is_array($d) ? $d : [];
    }
}
