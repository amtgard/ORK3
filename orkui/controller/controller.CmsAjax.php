<?php

require_once __DIR__ . '/trait.CmsScope.php';
// The block-type and page-type REGISTRIES live in CmsBlockRegistry (an ork3
// lib, loaded for every request by startup.php), but
// the two canonical KEY LISTS the save-time parser gates on are exposed by
// Controller_Cms — CanonicalPageTypes in particular applies the null-label
// filter that keeps the chooser-only 'post' context out of the page-type enum.
// The router include_once's only the ROUTED controller, so this require is what
// makes Controller_Cms's statics reachable from here; it is still load-bearing.
require_once __DIR__ . '/controller.Cms.php';

/**
 * Controller_CmsAjax — JSON endpoints for the CMS admin editor.
 *
 * One public method per route; the router calls $C->$method($action). The
 * surface spans roughly thirty endpoints — pages/posts (save, publish,
 * unpublish, delete, revisions), Trash/undo (restore*, purge, listtrashed*),
 * media (upload, list, update, usage, delete, bulk delete), navigation, themes,
 * per-org site settings (publishsite/unpublishsite/savesite), maintenance
 * (clearrendercache, runmaintenance, reseedsite) and the editor helpers (previewblocks,
 * personlookup, pagelist). Each group is documented by its own section banner
 * below rather than duplicated here.
 *
 * Every action: requires a logged-in user, gates the capability via
 * CmsAuth->cms_can($uid, <cap>, <scope>), and emits a JSON envelope
 * {ok:bool, ...} then exit. Scope is multi-tenant: a request carries a scope
 * selector (?scope=k:5 / p:12, else global) resolved + authorized by
 * CmsScopeContext, and the site endpoints REJECT the global scope outright —
 * they require a kingdom/park site. Publishing with a future published_at
 * yields status 'scheduled', not 'published'.
 *
 * Listed in the no-token-skip set in class.Controller.php (the *Ajax pattern),
 * so the single-device token check does not bounce these XHR calls. Conventions:
 * thin controller (DB work lives in the libs). Rich-text/HTML block fields are
 * sanitized AUTHORITATIVELY in CmsPage::ReplaceBlocks — the storage choke point
 * every writer passes through (editor, imports, seeding) — so stored content is
 * always clean regardless of entry path (the field-name lists and the
 * Clean/IsSafeUrl passes all live there, on CmsPage::HTML_FIELDS /
 * CmsPage::URL_FIELDS). This controller therefore does NOT re-sanitize on the
 * way in — it only decides which block TYPES may be stored (_parseBlocks'
 * canonical allowlist + the nested-columns rejection) — and there is
 * deliberately no reliance on re-sanitizing at render time either.
 */
class Controller_CmsAjax extends Controller
{
    use CmsScopeContext;

    /* ------------------------------------------------------------------ *
     * _fail() status codes — the `status` int in every error envelope.
     *
     * The refusal REASON, machine-readable, alongside the human `error`
     * string: a client that wants to branch (retry, re-auth, reload) reads
     * this instead of matching on copy. Values are stable — extend the list
     * rather than renumbering it.
     * ------------------------------------------------------------------ */

    /** Missing/invalid input, or the request shape is wrong (e.g. not POST). */
    public const ERR_VALIDATION = 1;
    /** The write reached the lib and the lib refused; `error` carries its reason. */
    public const ERR_SAVE_FAILED = 2;
    /** Target is reserved/protected: a router-reserved slug, a system page, or an org-only action asked of the global front door. */
    public const ERR_RESERVED = 3;
    /** The named target does not exist (or nothing was selected to act on). */
    public const ERR_NOT_FOUND = 4;
    /** Authenticated but not permitted for this capability/scope/authorship. */
    public const ERR_FORBIDDEN = 5;
    /** Refused because the target is still referenced elsewhere. */
    public const ERR_IN_USE = 8;
    /** Missing or expired CSRF token. */
    public const ERR_CSRF = 9;
    /** Someone else changed the content after this client loaded it. */
    public const ERR_CONFLICT = 12;

    public function __construct($call = null, $action = null)
    {
        parent::__construct($call, $action);
        $this->load_model('CmsAuth');
        $this->load_model('CmsPage');
        $this->load_model('CmsPost');
        $this->load_model('CmsNav');
        $this->load_model('CmsTheme');
        $this->load_model('CmsDraft');
    }

    /* ------------------------------------------------------------------ *
     * savepage — create/update meta + replace blocks
     * ------------------------------------------------------------------ */

    public function savepage($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);

        $pageId = (int)($_POST['page_id'] ?? 0);
        $isNew  = ($pageId <= 0);

        // ---- Authorization ----
        // New page → page.create. Existing page → page.edit OR page.edit_own on a
        // page the user created (page.edit_own is granted to contributors
        // but never honored, locking them out of their own draft after creating it).
        // _requireOwnerEditable encapsulates the full existing-content gate
        // (auth → not-found → IDOR scope → edit_own ownership) used identically by
        // savepost/revisions; then optimistic-concurrency on the loaded row.
        if ($isNew) {
            $this->_require($uid, 'page.create', $scope);
        } else {
            $existing = $this->_requireOwnerEditable($uid, 'page', $pageId, $scope);
            $this->_guardConcurrency('page', $pageId);
        }

        // ---- Page meta ----
        $title = trim((string)($_POST['title'] ?? ''));
        $slug  = $this->_slugify((string)($_POST['slug'] ?? ''), $title);
        $type  = $this->_normalizeType((string)($_POST['type'] ?? 'composed'));
        $metaDesc = trim((string)($_POST['meta_description'] ?? ''));

        if ($title === '') {
            $this->_fail('A page title is required.');
        }
        $slug = $this->_resolveSlug('page', $slug, $scope, $pageId);

        // ---- Blocks (posted as a JSON array string) ----
        $blocks = $this->_parseBlocks($_POST['blocks'] ?? null, 'page', $pageId);

        $meta = array(
            'title'            => $title,
            'slug'             => $slug,
            'type'             => $type,
            'meta_description' => ($metaDesc === '' ? null : $metaDesc),
            'updated_by'       => $uid,
        );
        if (isset($_POST['noindex'])) {
            $meta['noindex'] = empty($_POST['noindex']) ? 0 : 1;
        }

        $hero = $this->_resolveHeroMediaId($scope);
        if ($hero !== false) {
            $meta['hero_media_id'] = $hero;
        }

        if (!$isNew && (string)$existing['status'] !== 'draft') {
            $this->_saveWorkingCopy('page', $pageId, $existing, $meta, $blocks, $uid);
        }

        if ($isNew) {
            $meta['created_by'] = $uid;
            $meta['status']     = 'draft';
            $meta['scope_type'] = (string)$scope['type'];
            $meta['scope_id']   = (int)$scope['id'];
            $pageId = (int)$this->CmsPage->create_page($meta);
            if ($pageId <= 0) {
                $this->_fail('Could not create the page. Please try again.');
            }
        } else {
            if (!$this->CmsPage->update_page($pageId, $meta)) {
                $this->_fail('Could not save the page. Please try again.');
            }
        }

        $count = (int)$this->CmsPage->replace_blocks('page', $pageId, $blocks, $uid, $this->_saveKind());
        // ReplaceBlocks returns -1 when the post-write verification fails (the
        // blocks did NOT persist as intended). Fail loudly instead of reporting a
        // successful save the content didn't actually land in.
        if ($count < 0) {
            $this->_fail('Could not save the page content. Please reload and try again.');
        }

        $this->CmsDraft->discard('page', $pageId);

        $this->_ok(array(
            'page_id'     => $pageId,
            'status'      => 'draft',
            'slug'        => $slug,
            'block_count' => $count,
            'is_new'      => $isNew,
            // What the client sends back as base_version (see _guardConcurrency).
            'version'     => $this->CmsDraft->token('page', $pageId),
            'saved_at'    => date('c'),
        ));
    }

    /* ------------------------------------------------------------------ *
     * previewblocks — render an UNSAVED editor block list (live preview)
     * ------------------------------------------------------------------ */

    /**
     * Render the editor's CURRENT, UNSAVED blocks through the real front-door
     * renderer and hand the resulting page back as HTML. Writes nothing.
     *
     * Why this exists: Cms/preview/{id} renders what is in the DATABASE, so an
     * iframe pointed at it previews the last save, not what the author is
     * typing. The editor posts its live block list here instead.
     *
     * SECURITY — this action renders author-supplied JSON, so it must apply the
     * SAME validation a save applies, not a preview-shaped approximation:
     *
     *   1. _begin()                 login + the CSRF synchronizer token (POST).
     *   2. _scope()                 the ?scope= selector, authorized, never
     *                               silently downgraded to global.
     *   3. _requireOwnerEditable()  for an existing row: page.edit / page.edit_own,
     *                               not-found, the IDOR scope guard and the
     *                               edit_own ownership test — the identical gate
     *                               savepage/savepost run. A brand-new, unsaved
     *                               page needs page.create, as savepage does.
     *   4. _parseBlocks()           the write-side TYPE vocabulary: the canonical
     *                               allowlist and the nested-columns rejection.
     *   5. sanitize_blocks_for_render()  CmsPage::_normalizeBlocks — literally the
     *                               method ReplaceBlocks calls — so CmsSanitizer
     *                               cleans the HTML fields and hardens the URL
     *                               fields exactly as it does on the way to disk.
     *
     * Steps 4 and 5 are the same two calls savepage() makes, in the same order,
     * against the same code. There is no second path.
     *
     * The response is a FULL page document (Cms_preview.tpl rendered through the
     * normal view pipeline), which the editor drops into its preview iframe.
     * Rendering it as a document rather than a fragment is deliberate: the
     * fragment would have to be injected into an already-loaded frame, where
     * frontdoor.js — a parse-time IIFE with no re-init hook — would never re-run,
     * so carousels and lightboxes would be dead in the preview. A document also
     * gets the public stylesheet cascade (frontdoor.css -> blocks.css -> the org
     * theme tokens) from the same partials the public site uses, instead of this
     * controller assembling <link> tags (which the CSS boundary gate forbids CMS
     * PHP from doing, rule C7).
     *
     * @return void (emits JSON {ok, html} + exit)
     */
    public function previewblocks($action = null)
    {
        $uid = $this->_begin();
        // POST ONLY. _begin() now enforces this for every mutating endpoint, but
        // the check stays spelled out here: this one renders caller-supplied
        // content, so its own handler is the right place to say out loud that it
        // must not be reachable by a bare cross-site GET.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->_fail('Preview must be requested with POST.', self::ERR_VALIDATION);
        }
        $scope = $this->_scope($uid);

        $isPost  = ((string)($_POST['owner_type'] ?? 'page') === 'post');
        $ownerId = (int)($_POST['owner_id'] ?? 0);

        // Same authorization split as savepage/savepost: an existing row runs the
        // full edit gate (IDOR included), an unsaved one needs page.create.
        $row = null;
        if ($ownerId > 0) {
            $row = $this->_requireOwnerEditable($uid, $isPost ? 'post' : 'page', $ownerId, $scope);
        } else {
            $this->_require($uid, 'page.create', $scope);
        }

        // Steps 4 + 5 — the save path's own validation, in the save path's order.
        $blocks = $this->CmsPage->sanitize_blocks_for_render(
            $this->_parseBlocks($_POST['blocks'] ?? null, $isPost ? 'post' : 'page', $ownerId)
        );

        // The banner row. For an unsaved page there is no row to show, so a
        // minimal stand-in carries the title the author has typed. status is
        // pinned to the STORED status (or 'draft'): a live preview shows unsaved
        // content, and calling it "Published" would be a lie.
        $title = trim((string)($_POST['title'] ?? ''));
        if ($title === '') {
            $title = (string)($row['title'] ?? 'Untitled');
        }
        $previewRow = is_array($row) ? $row : array();
        $previewRow['title']  = $title;
        $previewRow['status'] = (string)($row['status'] ?? 'draft');

        $this->template = 'Cms_preview.tpl';
        $this->data['IsFrontDoor'] = false;
        $this->data['no_index']    = true;
        $this->data['FrontDoor']   = $blocks;
        $this->data['PreviewPage'] = $previewRow;
        // 'postrow' (not 'post') is a literal contract: Cms_preview.tpl keys on it.
        $this->data['PreviewKind'] = $isPost ? 'postrow' : 'page';
        // No Publish button on a LIVE preview: the button publishes the SAVED
        // row, which is not what is on screen. Save, then publish.
        $this->data['CanPublish']  = false;
        $this->data['PreviewLive'] = true;
        // Render the preview as a STANDALONE PUBLIC DOCUMENT rather than inside
        // the ORK application shell. default.theme gates the whole ORK chrome on
        // $IsOrgSite, so this one flag gives the frame exactly the public asset
        // set (cms-base.css -> fonts -> frontdoor.css -> blocks.css) with no
        // orkui.css, no global nav, and — the reason this matters for a LIVE
        // preview specifically — no Google Tag Manager / gtag, which would
        // otherwise fire on every debounced keystroke. It also drops the
        // document from ~44KB to ~7KB per refresh.
        $this->data['IsOrgSite'] = true;
        $this->data['page_title']  = 'Preview: ' . $title;
        // The kingdom_*/park_* live blocks derive their org from the render-time
        // site scope (Controller_Site::_bootShell publishes these). Without them
        // every one of those blocks renders NOTHING — an author on a park page
        // would preview a blank where their meeting times are going to be. The
        // scope here is the resolved, ALREADY AUTHORIZED request scope, so this
        // cannot be used to render another org's data.
        $this->data['SiteNavScopeType'] = (string)$scope['type'];
        $this->data['SiteNavScopeId']   = (int)$scope['id'];
        $this->_applyPreviewTheme($scope);

        // Controller::view() is the framework's own render step. Calling it here
        // (rather than letting index.php call it after the action) is what lets an
        // AJAX action return a rendered document; _ok() exits before index.php
        // would reach its own $C->view(), so it is never rendered twice.
        $this->_ok(array('html' => (string)$this->view()));
    }

    /**
     * Publish the active scope's theme tokens to the preview document. The CSS
     * text is built by CmsThemeTokens and emitted by default.theme's
     * <style id="fd-theme-tokens"> — the one sanctioned inline-CSS channel — so
     * a themed kingdom previews in its own colours instead of the defaults.
     *
     * @param array $scope resolved ['type'=>..,'id'=>..]
     * @return void
     */
    private function _applyPreviewTheme($scope)
    {
        $css = (string)$this->CmsTheme->get_active_css((string)$scope['type'], (int)$scope['id']);
        if ($css !== '') {
            $this->data['fdThemeCss'] = $css;
        }
        // The :root copy, for the same reason Controller_Site::_bootShell emits
        // it: <html>/<body> are ANCESTORS of .fd-page and custom properties
        // inherit downward only, so cms-base.css's `body { background:
        // var(--fd-bg) }` cannot see the scoped block. Without this a
        // dark-themed org previews its page on a white body. default.theme gates
        // this emit on $IsOrgSite, which the live preview sets.
        $rootCss = (string)$this->CmsTheme->get_active_root_css((string)$scope['type'], (int)$scope['id']);
        if ($rootCss !== '') {
            $this->data['fdThemeCssRoot'] = $rootCss;
        }
        // Only the families this scope actually uses (CmsTheme::GetActiveFontQuery).
        $fontQuery = (string)$this->CmsTheme->get_active_font_query((string)$scope['type'], (int)$scope['id']);
        if ($fontQuery !== '') {
            $this->data['fdThemeFontQuery'] = $fontQuery;
        }
    }

    /* ------------------------------------------------------------------ *
     * publish / unpublish
     * ------------------------------------------------------------------ */

    public function publish($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.publish', $scope);

        $this->_publishEntity('page', $uid, $scope);
    }

    public function unpublish($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.publish', $scope);

        $this->_unpublishEntity('page', $uid, $scope);
    }

    /* ------------------------------------------------------------------ *
     * deletepage
     * ------------------------------------------------------------------ */

    public function deletepage($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.delete', $scope);

        $this->_deleteEntity('page', $uid, $scope);
    }

    /* ================================================================== *
     * BLOG POSTS — reuse the page.* caps + the polymorphic block store
     * (owner_type='post'). Mirrors the page handlers' envelope/_begin/_require.
     * ================================================================== */

    /* ------------------------------------------------------------------ *
     * savepost — create/update post meta + replace body blocks
     * ------------------------------------------------------------------ */

    public function savepost($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);

        $postId = (int)($_POST['post_id'] ?? 0);
        $isNew  = ($postId <= 0);

        // ---- Authorization (mirrors savepage; page.edit_own honored) ----
        // Same shared gate as savepage via _requireOwnerEditable (auth → not-found
        // → IDOR scope → edit_own ownership), then the concurrency guard.
        if ($isNew) {
            $this->_require($uid, 'page.create', $scope);
        } else {
            $existing = $this->_requireOwnerEditable($uid, 'post', $postId, $scope);
            $this->_guardConcurrency('post', $postId);
        }

        // ---- Post meta ----
        $title   = trim((string)($_POST['title'] ?? ''));
        $slug    = $this->_slugify((string)($_POST['slug'] ?? ''), $title);
        $excerpt = trim((string)($_POST['excerpt'] ?? ''));

        if ($title === '') {
            $this->_fail('A post title is required.');
        }
        $slug = $this->_resolveSlug('post', $slug, $scope, $postId);

        // ---- Body blocks (posted as a JSON array string; HTML fields sanitized) ----
        $blocks = $this->_parseBlocks($_POST['blocks'] ?? null, 'post', $postId);

        // Tags arrive as a comma-separated string.
        $tagNames = array_values(array_filter(
            array_map('trim', explode(',', (string)($_POST['tags'] ?? ''))),
            'strlen'
        ));

        $meta = array(
            'title'      => $title,
            'slug'       => $slug,
            'excerpt'    => ($excerpt === '' ? null : $excerpt),
            'updated_by' => $uid,
        );

        $hero = $this->_resolveHeroMediaId($scope);
        if ($hero !== false) {
            $meta['hero_media_id'] = $hero;
        }

        if (!$isNew && (string)$existing['status'] !== 'draft') {
            $meta['tags'] = $tagNames;
            $this->_saveWorkingCopy('post', $postId, $existing, $meta, $blocks, $uid);
        }

        if ($isNew) {
            $meta['author_id']  = $uid;
            $meta['created_by'] = $uid;
            $meta['status']     = 'draft';
            $meta['scope_type'] = (string)$scope['type'];
            $meta['scope_id']   = (int)$scope['id'];
            $postId = (int)$this->CmsPost->create_post($meta);
            if ($postId <= 0) {
                $this->_fail('Could not create the post. Please try again.');
            }
        } else {
            // Authorization + IDOR + concurrency were enforced above.
            if (!$this->CmsPost->update_post($postId, $meta)) {
                $this->_fail('Could not save the post. Please try again.');
            }
        }

        // set_tags replaces the tag set atomically in the lib (transaction +
        // post-write verification). A false return means the set was NOT fully
        // applied — fail loudly instead of reporting a partially-applied save.
        if (!$this->CmsPost->set_tags($postId, $tagNames)) {
            $this->_fail('Could not save the post tags. Please try again.');
        }

        // Body blocks live in the shared polymorphic store under owner_type='post'.
        $count = (int)$this->CmsPage->replace_blocks('post', $postId, $blocks, $uid, $this->_saveKind());
        // -1 means the post-write verification failed — the body blocks did not
        // persist. Fail loudly rather than reporting a save that didn't land.
        if ($count < 0) {
            $this->_fail('Could not save the post content. Please reload and try again.');
        }

        // Echo back the resolved tag set (slugified/deduped) for the editor.
        $tags = $this->CmsPost->get_tags($postId);
        $this->CmsDraft->discard('post', $postId);

        $this->_ok(array(
            'post_id'     => $postId,
            'status'      => 'draft',
            'slug'        => $slug,
            'block_count' => $count,
            'is_new'      => $isNew,
            'tags'        => $tags,
            'version'     => $this->CmsDraft->token('post', $postId),
            'saved_at'    => date('c'),
        ));
    }

    /* ------------------------------------------------------------------ *
     * publishpost / unpublishpost
     * ------------------------------------------------------------------ */

    public function publishpost($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.publish', $scope);

        $this->_publishEntity('post', $uid, $scope);
    }

    public function unpublishpost($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.publish', $scope);

        $this->_unpublishEntity('post', $uid, $scope);
    }

    /* ------------------------------------------------------------------ *
     * deletepost
     * ------------------------------------------------------------------ */

    public function deletepost($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.delete', $scope);

        $this->_deleteEntity('post', $uid, $scope);
    }

    /* ================================================================== *
     * REVISIONS — capped block-set history + restore. Shared by pages
     * and posts (the block store is polymorphic).
     *
     * The editor's Version history panel is built on these.
     * ================================================================== */

    /**
     * List an owner's block revisions. GET/POST: owner_type=page|post, owner_id.
     * Gated the same as editing (page.edit / page.edit_own + scope ownership).
     */
    public function revisions($action = null)
    {
        $uid = $this->_begin(false);
        $scope = $this->_scope($uid);

        $ownerType = $this->_ownerType($_GET['owner_type'] ?? $_POST['owner_type'] ?? 'page');
        $ownerId   = (int)($_GET['owner_id'] ?? $_POST['owner_id'] ?? 0);
        $this->_requireOwnerEditable($uid, $ownerType, $ownerId, $scope);

        $list = $this->CmsPage->ListRevisions($ownerType, $ownerId, 60);
        foreach ($list as &$rev) {
            // With its time zone, so the browser can show the reader's own time.
            $rev['created_at'] = date('c', strtotime((string)$rev['created_at']));
        }
        unset($rev);
        $this->_ok(array('revisions' => $list));
    }

    /**
     * Restore an owner's blocks from a revision. POST: owner_type, owner_id,
     * revision_id. Same gating as editing.
     */
    public function restorerevision($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);

        $ownerType  = $this->_ownerType($_POST['owner_type'] ?? 'page');
        $ownerId    = (int)($_POST['owner_id'] ?? 0);
        $revisionId = (int)($_POST['revision_id'] ?? 0);
        $this->_requireOwnerEditable($uid, $ownerType, $ownerId, $scope);

        if ($revisionId <= 0) {
            $this->_fail('A revision id is required.', self::ERR_NOT_FOUND);
        }
        $ok = (bool)$this->CmsPage->RestoreRevision($revisionId, $ownerType, $ownerId, $uid);
        if (!$ok) {
            $this->_fail('Could not bring that version back.');
        }
        $this->_ok(array('owner_type' => $ownerType, 'owner_id' => $ownerId, 'restored' => $revisionId));
    }

    /**
     * Throw away the working copy of a public page or post. The public version
     * is untouched. POST: owner_type, owner_id. Gated like editing.
     */
    public function discarddraft($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);

        $ownerType = $this->_ownerType($_POST['owner_type'] ?? 'page');
        $ownerId   = (int)($_POST['owner_id'] ?? 0);
        $this->_requireOwnerEditable($uid, $ownerType, $ownerId, $scope);
        $this->CmsDraft->discard($ownerType, $ownerId);
        $this->_ok();
    }

    /* ================================================================== *
     * TRASH / UNDO — restore soft-deleted pages/posts/media + purge.
     * The editor lane's Trash/Undo UI calls these exact route names. All are
     * POST + CSRF-guarded (via _begin) and scope-IDOR-guarded (the lib restore
     * methods re-check the caller's scope where they carry one).
     * ================================================================== */

    /** Restore a trashed page. POST: page_id. Gated page.delete in scope. */
    public function restorepage($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.delete', $scope);

        $this->_restoreEntity('page', $uid, $scope);
    }

    /** Restore a trashed post. POST: post_id. Gated page.delete in scope (posts
     *  share the page.delete capability — mirrors deletepost). */
    public function restorepost($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.delete', $scope);

        $this->_restoreEntity('post', $uid, $scope);
    }

    /** Restore a trashed media item. POST: media_id. Gated media.manage in scope. */
    public function restoremedia($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'media.manage', $scope);

        $mediaId = (int)($_POST['media_id'] ?? 0);
        if ($mediaId <= 0) {
            $this->_fail('Media not found.', self::ERR_NOT_FOUND);
        }
        $this->load_model('CmsMedia');
        // IDOR guard: the target must be in THIS scope's trash. get_media can't be
        // used (it hides trashed rows), so verify against the scope-filtered trash.
        $this->_requireTrashedMediaOwned($mediaId, $scope);
        // Scope passed through as well: RestoreMedia carries its own ownership
        // guard, and leaving it unarmed made the controller's check the ONLY one.
        $ok = (bool)$this->CmsMedia->RestoreMedia($mediaId, $uid, (string)$scope['type'], (int)$scope['id']);
        if (!$ok) {
            $this->_fail('Could not restore the media (it may not be in the Trash).');
        }
        $this->_ok(array('media_id' => $mediaId, 'restored' => true));
    }

    /** Permanently purge a trashed media item. POST: media_id. Gated media.manage. */
    public function purgemedia($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'media.manage', $scope);

        $mediaId = (int)($_POST['media_id'] ?? 0);
        if ($mediaId <= 0) {
            $this->_fail('Media not found.', self::ERR_NOT_FOUND);
        }
        $this->load_model('CmsMedia');
        // IDOR guard: the target must be in THIS scope's trash. get_media can't be
        // used (it hides trashed rows), so verify against the scope-filtered trash.
        $this->_requireTrashedMediaOwned($mediaId, $scope);
        // Scope passed through as well (see restoremedia) — an irreversible delete
        // is the last place to rely on a single guard.
        $ok = (bool)$this->CmsMedia->PurgeMedia($mediaId, $uid, (string)$scope['type'], (int)$scope['id']);
        if (!$ok) {
            $this->_fail('Could not purge the media.');
        }
        $this->_ok(array('media_id' => $mediaId, 'purged' => true));
    }

    /**
     * List trashed pages for the Trash view. Gated page.delete, like restorepage.
     */
    public function listtrashedpages($action = null)
    {
        $uid   = $this->_begin(false);
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.delete', $scope);
        $this->_ok(array('pages' => $this->CmsPage->ListTrashed((string)$scope['type'], (int)$scope['id'])));
    }

    /**
     * List trashed posts for the Trash view. GET/POST: none (scope-derived).
     * Gated page.delete in scope (posts share the page.delete capability —
     * mirrors deletepost/restorepost). Returns the same row shape the Posts
     * list renders, minus the deleted_at IS NULL gate.
     */
    public function listtrashedposts($action = null)
    {
        $uid   = $this->_begin(false);
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.delete', $scope);

        // PascalCase routes through Model::__call → the lib (no model.* snake-case
        // forwarder exists for this method), same path restorepost/restoremedia use.
        $list = $this->CmsPost->ListTrashed((string)$scope['type'], (int)$scope['id']);
        if (!is_array($list)) {
            $list = array();
        }
        $this->_ok(array('posts' => $list, 'count' => count($list)));
    }

    /**
     * List trashed media for the Trash view. Gated media.manage in scope
     * (mirrors medialist/restoremedia/purgemedia). Returns media-refs enriched
     * with filename/alt, minus the deleted_at IS NULL gate.
     */
    public function listtrashedmedia($action = null)
    {
        $uid   = $this->_begin(false);
        $scope = $this->_scope($uid);
        $this->_require($uid, 'media.manage', $scope);

        $limit = $this->_clampLimit($_GET['limit'] ?? $_POST['limit'] ?? 200);

        $this->load_model('CmsMedia');
        // PascalCase routes through Model::__call → the lib (mirrors restoremedia).
        $list = $this->CmsMedia->ListTrashed((string)$scope['type'], (int)$scope['id'], $limit);
        if (!is_array($list)) {
            $list = array();
        }
        $this->_ok(array('media' => $list, 'count' => count($list)));
    }

    /**
     * Update a media item's authored metadata. POST: media_id + any of
     * alt / title / filename (only the keys PRESENT in the request are written,
     * so the inline alt editor and the full edit form share this endpoint).
     * Gated media.manage in scope. '' is a valid decorative-image alt, never
     * NULL; a blank filename is ignored (a rename can't clear the name).
     */
    public function mediaupdate($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'media.manage', $scope);

        $mediaId = (int)($_POST['media_id'] ?? 0);
        if ($mediaId <= 0) {
            $this->_fail('Media not found.', self::ERR_NOT_FOUND);
        }

        // Build the update from only the fields the caller actually sent, so a
        // request that edits just the alt doesn't blank the title (and vice versa).
        $data = array();
        if (array_key_exists('alt', $_POST)) {
            $data['alt'] = (string)$_POST['alt'];
        }
        if (array_key_exists('title', $_POST)) {
            $data['title'] = (string)$_POST['title'];
        }
        if (array_key_exists('filename', $_POST)) {
            $data['filename'] = (string)$_POST['filename'];
        }
        if (empty($data)) {
            $this->_fail('Nothing to update.', self::ERR_NOT_FOUND);
        }

        $this->load_model('CmsMedia');
        // IDOR guard: never alter a media row belonging to another scope. Update
        // itself only touches non-trashed rows, which get_media also returns.
        $this->_requireOwned($this->CmsMedia->get_media($mediaId), $scope);
        $ok = (bool)$this->CmsMedia->Update($mediaId, $data, $uid, (string)$scope['type'], (int)$scope['id']);
        if (!$ok) {
            $this->_fail('Could not update the media (it may not exist or be in the Trash).');
        }

        // Echo the fresh row so the client can reflect the sanitized filename.
        $fresh = $this->CmsMedia->get_media($mediaId);
        $this->_ok(array(
            'media_id' => $mediaId,
            'alt'      => isset($fresh['alt']) ? (string)$fresh['alt'] : ($data['alt'] ?? ''),
            'title'    => isset($fresh['title']) ? (string)$fresh['title'] : ($data['title'] ?? ''),
            'filename' => isset($fresh['filename']) ? (string)$fresh['filename'] : ($data['filename'] ?? ''),
        ));
    }

    /**
     * Report where a media item is still used (pages/posts/logos/blocks + total).
     * GET or POST: media_id. Gated media.manage in scope. Read-only — surfaced by
     * the library's "Where used" affordance and the delete confirm so an officer
     * can see references BEFORE trying to delete an in-use image.
     */
    public function mediausage($action = null)
    {
        $uid   = $this->_begin(false);
        $scope = $this->_scope($uid);
        $this->_require($uid, 'media.upload', $scope);

        $mediaId = (int)($_GET['media_id'] ?? $_POST['media_id'] ?? 0);
        if ($mediaId <= 0) {
            $this->_fail('Media not found.', self::ERR_NOT_FOUND);
        }
        $this->load_model('CmsMedia');
        // IDOR guard: never disclose usage for a row belonging to another scope.
        $media = $this->CmsMedia->get_media($mediaId);
        $this->_requireOwned($media, $scope);
        // Same ownership tier as the delete this read exists to make safe: an
        // uploader may ask where their OWN file is used before removing it, but
        // not survey someone else's.
        $this->_requireMediaControl($uid, $scope, $media);

        $usage = $this->CmsMedia->ReferenceUsage($mediaId);
        if (!is_array($usage)) {
            $usage = array('pages' => 0, 'posts' => 0, 'logos' => 0, 'blocks' => 0, 'total' => 0);
        }
        $this->_ok(array('media_id' => $mediaId, 'usage' => $usage));
    }

    /**
     * Soft-delete (move to Trash) a media item. POST: media_id. Gated
     * media.manage in scope. REFUSES an in-use image (the lib's where-used
     * guard); on that refusal we return the usage breakdown so the UI can say
     * exactly where it's still referenced.
     */
    public function mediadelete($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        // Contributor tier gets in the door; _requireMediaControl below decides
        // whether THIS row is theirs to remove.
        $this->_require($uid, 'media.upload', $scope);

        $mediaId = (int)($_POST['media_id'] ?? 0);
        if ($mediaId <= 0) {
            $this->_fail('Media not found.', self::ERR_NOT_FOUND);
        }
        $this->load_model('CmsMedia');
        // IDOR guard: never delete a media row belonging to another scope.
        $media = $this->CmsMedia->get_media($mediaId);
        $this->_requireOwned($media, $scope);
        // Ownership tier: media.manage acts on anything, media.upload only on
        // its own uploads.
        $this->_requireMediaControl($uid, $scope, $media);

        $ok = (bool)$this->CmsMedia->DeleteMedia($mediaId, $uid, (string)$scope['type'], (int)$scope['id']);
        if (!$ok) {
            // Most likely cause: still referenced. Surface the where-used breakdown
            // so the officer knows what to detach first (fail-safe: never orphan a
            // live image). A zero total means an unexpected write failure.
            $usage = $this->CmsMedia->ReferenceUsage($mediaId);
            $total = is_array($usage) ? (int)($usage['total'] ?? 0) : 0;
            if ($total > 0) {
                $this->_fail(
                    'This image is still used in ' . $total . ' place' . ($total === 1 ? '' : 's')
                    . '. Remove those references before deleting it.',
                    self::ERR_IN_USE,
                    array('usage' => $usage)
                );
            }
            $this->_fail('Could not delete the media (it may not exist or be in the Trash).');
        }

        // Soft-delete: the media is moved to Trash, recoverable via restore.
        $this->_ok(array('media_id' => $mediaId, 'deleted' => true, 'trashed' => true));
    }

    /**
     * Bulk soft-delete media. POST: media_ids (JSON array or comma-separated).
     * Gated media.manage in scope. Each id is scope-checked (IDOR) and passed
     * through the same where-used guard as mediadelete: in-use or foreign ids are
     * SKIPPED (never silently deleted), and the response reports what happened.
     */
    public function mediabulkdelete($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'media.upload', $scope);

        $ids = $this->_parseIdList($_POST['media_ids'] ?? $_POST['ids'] ?? null);
        if (empty($ids)) {
            $this->_fail('No media were selected.', self::ERR_NOT_FOUND);
        }

        $this->load_model('CmsMedia');

        // Ownership tier. A manager deletes anything in scope; an uploader is
        // constrained to their OWN rows, which the filter below enforces in SQL
        // rather than by trusting the posted list. Ids that fall outside the
        // caller's tier are simply skipped, the same as a foreign-scope id.
        $restrictTo = $this->CmsAuth->cms_can($uid, 'media.manage', $scope) ? 0 : (int)$uid;

        // Batch the per-id IDOR/scope check into ONE query instead of a
        // GetMedia round-trip per id. The query itself is the lib's job — this is
        // the IDOR guard, so it lives with the code that defines what "in scope"
        // and "trashed" mean (CmsMedia::FilterOwnedIds).
        $ownedSet = array();
        $ownedIds = array();
        $owned = $this->CmsMedia->filter_owned_ids($ids, (string)$scope['type'], (int)$scope['id'], $restrictTo);
        foreach ((is_array($owned) ? $owned : array()) as $ownedId) {
            $ownedSet[(int)$ownedId] = true;
        }
        foreach ($ids as $mediaId) {
            // A row not owned by this scope (foreign / absent / already trashed) is
            // skipped, not fatal — one forged id can't abort the whole batch.
            if (!empty($ownedSet[$mediaId])) {
                $ownedIds[] = $mediaId;
            }
        }

        // One lib call for the whole set: the where-used scan runs once instead of
        // per id. Scope is passed through as well (see mediadelete/purgemedia):
        // the batched filter above is the enforced IDOR guard, but the lib re-checks
        // ownership per row — a delete is the last place to rely on a single guard.
        $batch = $this->CmsMedia->delete_media_batch(
            $ownedIds,
            $uid,
            (string)$scope['type'],
            (int)$scope['id']
        );
        $batch      = is_array($batch) ? $batch : array();
        $deletedSet = array_flip(array_map('intval', (array)($batch['deleted'] ?? array())));
        $inUseSet   = array_flip(array_map('intval', (array)($batch['in_use'] ?? array())));

        $deleted = array();
        $inUse   = array();
        $failed  = array();
        foreach ($ids as $mediaId) {
            if (isset($deletedSet[$mediaId])) {
                $deleted[] = $mediaId;
            } elseif (isset($inUseSet[$mediaId])) {
                $inUse[] = $mediaId;
            } else {
                $failed[] = $mediaId;
            }
        }

        $this->_ok(array(
            'deleted'       => $deleted,
            'deleted_count' => count($deleted),
            'in_use'        => $inUse,
            'in_use_count'  => count($inUse),
            'failed'        => $failed,
            'failed_count'  => count($failed),
        ));
    }

    /* ================================================================== *
     * NAVIGATION — edit the 'marketing' (and future) menus. All gated
     * 'nav.manage'. Mirrors the page/post envelope (_begin/_require/_ok/_fail).
     * ================================================================== */

    /* ------------------------------------------------------------------ *
     * savenavitem — create (nav_id<=0) or update one nav item
     * ------------------------------------------------------------------ */

    public function savenavitem($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'nav.manage', $scope);

        $navId = (int)($_POST['nav_id'] ?? 0);
        $isNew = ($navId <= 0);

        $label = trim((string)($_POST['label'] ?? ''));
        if ($label === '') {
            $this->_fail('A label is required.');
        }

        $linkType = $this->_normalizeNavLinkType((string)($_POST['link_type'] ?? 'page'));

        // Resolve the link target for the chosen link_type. Clearing the OTHER
        // columns on a type-switch is the lib's job now: passing a null through
        // yapo is a no-op (yapo drops nulls from the UPDATE), so CmsNav::UpdateItem
        // authoritatively NULLs the unused link columns based on $data['link_type'].
        $pageId = null;
        $postId = null;
        $url    = null;
        switch ($linkType) {
            case 'page':
                $pageId = (int)($_POST['page_id'] ?? 0);
                if ($pageId <= 0) {
                    $this->_fail('Pick a page for this link.');
                }
                // IDOR: the linked page must belong to THIS scope. Otherwise its
                // title/slug would leak into this org's nav admin via the
                // page/post JOIN (cross-org, incl. draft, metadata disclosure).
                $this->_requireOwned($this->CmsPage->get_page($pageId), $scope);
                break;
            case 'post':
                $postId = (int)($_POST['post_id'] ?? 0);
                if ($postId <= 0) {
                    $this->_fail('Pick a post for this link.');
                }
                // IDOR: the linked post must belong to THIS scope (see above).
                $this->_requireOwned($this->CmsPost->get_post($postId), $scope);
                break;
            case 'url':
                $url = trim((string)($_POST['url'] ?? ''));
                if ($url === '') {
                    $this->_fail('Enter a URL for this link.');
                }
                // Prevent persistent XSS: reject javascript:, data:, protocol-
                // relative, and any other unsafe scheme before storing.
                if (!CmsSanitizer::IsSafeUrl($url)) {
                    $this->_fail('Invalid or unsafe URL.');
                }
                break;
            case 'dynamic':
                $url = trim((string)($_POST['url'] ?? ''));
                if ($url === '') {
                    $this->_fail('Enter an internal route (e.g. Directory/index).');
                }
                // Dynamic values are internal route keys (e.g. "Directory/index").
                // A bare route has no scheme and is always safe. Only reject if it
                // carries an explicit scheme that is not http/https (a bare path
                // containing no colon has no scheme at all, so it passes IsSafeUrl).
                if (!CmsSanitizer::IsSafeUrl($url)) {
                    $this->_fail('Invalid or unsafe URL.');
                }
                break;
        }

        // parent_id: 0/'' => top level. A child of a child is not allowed
        // (one dropdown level), enforced below for the create/update case.
        $parentRaw = $_POST['parent_id'] ?? '';
        $parentId  = ((string)$parentRaw !== '' && (int)$parentRaw > 0) ? (int)$parentRaw : null;

        $enabled = (array_key_exists('enabled', $_POST) && ((int)$_POST['enabled'] === 0 || $_POST['enabled'] === 'false'))
            ? 0 : 1;

        // Validate the proposed parent: must be an existing top-level item of
        // this menu (so we never create a 3rd nesting level), and not self.
        if ($parentId !== null) {
            $parentOk = false;
            foreach ($this->CmsNav->list_items('marketing', (string)$scope['type'], (int)$scope['id']) as $row) {
                if ((int)($row['nav_id'] ?? 0) === $parentId) {
                    // Parent must itself be top-level (parent_id null/0).
                    $pp = $row['parent_id'] ?? null;
                    $parentOk = ($pp === null || (int)$pp === 0) && ($parentId !== $navId);
                    break;
                }
            }
            if (!$parentOk) {
                $parentId = null;
            }
        }

        // Only the ACTIVE target column is passed; link_type tells the lib which
        // columns are unused so UpdateItem can clear them (yapo can't clear via a
        // null, so the controller no longer tries to). On create the omitted
        // columns simply default to NULL.
        $data = array(
            'menu'      => 'marketing',
            'label'     => $label,
            'link_type' => $linkType,
            'parent_id' => $parentId,
            'enabled'   => $enabled,
            'scope_type' => (string)$scope['type'],
            'scope_id'  => (int)$scope['id'],
        );
        if ($linkType === 'page') {
            $data['page_id'] = $pageId;
        } elseif ($linkType === 'post') {
            $data['post_id'] = $postId;
        } else {
            // 'url' and 'dynamic' both store their target in the url column.
            $data['url'] = $url;
        }

        if ($isNew) {
            $navId = (int)$this->CmsNav->create_item($data);
            if ($navId <= 0) {
                $this->_fail('Could not create the navigation item.');
            }
        } else {
            // Pass explicit scope so UpdateItem's IDOR ownership guard fires —
            // a cross-scope nav_id is rejected before any write.
            $ok = (bool)$this->CmsNav->update_item($navId, $data, (string)$scope['type'], (int)$scope['id']);
            if (!$ok) {
                $this->_fail('Could not update the navigation item.', self::ERR_NOT_FOUND);
            }
        }

        $this->_ok(array(
            'nav_id'   => $navId,
            'is_new'   => $isNew,
            'saved_at' => date('c'),
        ));
    }

    /**
     * The "Show in the menu" switch in a page's settings. POST: page_id, show.
     * Adds the page at the end of the top level, or takes it out again.
     */
    public function pagemenu($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'nav.manage', $scope);
        $page = $this->_loadOwnedEntity('page', $_POST['page_id'] ?? 0, $scope);
        $type = (string)$scope['type'];
        $id   = (int)$scope['id'];

        $rows  = $this->CmsNav->list_items('marketing', $type, $id);
        $mine  = array_filter($rows, static function ($r) use ($page) {
            return (string)$r['link_type'] === 'page' && (int)$r['page_id'] === (int)$page['page_id'];
        });
        if (!empty($_POST['show'])) {
            if (!$mine) {
                $last = array_reduce($rows, static function ($max, $r) {
                    return max($max, (int)($r['ordering'] ?? 0));
                }, 0);
                $made = (int)$this->CmsNav->create_item(array(
                    'menu' => 'marketing', 'label' => (string)$page['title'], 'link_type' => 'page',
                    'page_id' => (int)$page['page_id'], 'parent_id' => null, 'ordering' => $last + 10,
                    'enabled' => 1, 'scope_type' => $type, 'scope_id' => $id,
                ));
                if ($made <= 0) {
                    $this->_fail('Could not add this page to the menu.');
                }
            }
            $this->_ok(array('shown' => true));
        }
        foreach ($mine as $row) {
            foreach ($rows as $r) {
                if ((int)($r['parent_id'] ?? 0) === (int)$row['nav_id']) {
                    $this->_fail('Other menu items sit under this page. Move them first, on the Menu screen.');
                }
            }
        }
        foreach ($mine as $row) {
            $this->CmsNav->delete_item((int)$row['nav_id'], $type, $id);
        }
        $this->_ok(array('shown' => false));
    }

    /* ------------------------------------------------------------------ *
     * deletenavitem — delete an item (and its direct children)
     * ------------------------------------------------------------------ */

    public function deletenavitem($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'nav.manage', $scope);

        $navId = (int)($_POST['nav_id'] ?? 0);
        if ($navId <= 0) {
            $this->_fail('Navigation item not found.', self::ERR_NOT_FOUND);
        }

        // Pass the resolved scope so DeleteItem's scope-ownership (IDOR) guard
        // actually fires — a cross-scope nav_id is rejected before any delete.
        $deleted = (bool)$this->CmsNav->delete_item($navId, (string)$scope['type'], (int)$scope['id']);
        if (!$deleted) {
            $this->_fail('Navigation item not found.', self::ERR_NOT_FOUND);
        }

        $this->_ok(array('nav_id' => $navId, 'deleted' => true));
    }

    /* ------------------------------------------------------------------ *
     * setrole / removerole — OGRE access control (Settings > Manage Users)
     *
     * Both gate on roles.manage in the RESOLVED scope, so a kingdom officer can
     * only ever hand out rights on their own site. CmsAuth::GrantRole and
     * ::RevokeRole independently re-run that same actor check, so these
     * endpoints are the friendly rejection, not the security boundary.
     * ------------------------------------------------------------------ */

    /**
     * POST mundane_id + role: set that person's role in this scope to exactly
     * that role (SetUserRole grants it and drops the rungs it supersedes).
     * Doubles as "add a user" — there is no separate create path, because a
     * first grant and a role change are the same write.
     *
     * Self-demotion is refused when it would strip the scope's LAST role
     * manager, which would otherwise leave nobody able to hand the rights back.
     */
    public function setrole($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'roles.manage', $scope);

        $targetId = (int)($_POST['mundane_id'] ?? 0);
        $role     = trim((string)($_POST['role'] ?? ''));

        if ($targetId <= 0) {
            $this->_fail('Choose a person to give access to.', self::ERR_VALIDATION);
        }
        if (!$this->CmsAuth->is_valid_role($role)) {
            $this->_fail('Choose a role.', self::ERR_VALIDATION);
        }
        // The grant table has no FK: without this an arbitrary posted id writes a
        // grant for an account that does not exist (and a phantom role-manager
        // can then satisfy the lockout guard). Suspended/banned members are
        // refused here too — not retroactively revoked, which belongs elsewhere.
        if (!$this->CmsAuth->is_grantable_person($targetId)) {
            $this->_fail(
                'That person could not be found, or their account is suspended.',
                self::ERR_NOT_FOUND
            );
        }

        // Lockout guard — only relevant when demoting YOURSELF out of
        // roles.manage. Losing the last manager of a scope is unrecoverable
        // without an ORK Administrator, so refuse rather than warn.
        $keepsManaging = in_array(
            'roles.manage',
            (array)$this->CmsAuth->capabilities_for_role($role),
            true
        );
        if ($targetId === $uid
            && !$keepsManaging
            && $this->CmsAuth->is_last_role_manager($uid, (string)$scope['type'], (int)$scope['id'])
        ) {
            $this->_fail(
                'You are the only person who can manage access here. Give someone else the '
                . 'Administrator role first, then change your own.',
                self::ERR_RESERVED
            );
        }

        $endsOn = trim((string)($_POST['ends_on'] ?? ''));
        if ($endsOn !== '') {
            $date = DateTime::createFromFormat('!Y-m-d', $endsOn);
            if ($date === false || $date->format('Y-m-d') !== $endsOn || $endsOn < date('Y-m-d')) {
                $this->_fail('Choose an end date that is today or later.', self::ERR_VALIDATION);
            }
            if ($targetId === $uid && $this->CmsAuth->is_last_role_manager($uid, (string)$scope['type'], (int)$scope['id'])) {
                $this->_fail('You are the only person who can manage access here, so yours cannot end.', self::ERR_RESERVED);
            }
        }

        $ok = (bool)$this->CmsAuth->set_user_role(
            $targetId,
            $role,
            (string)$scope['type'],
            (int)$scope['id'],
            $uid,
            $endsOn
        );
        if (!$ok) {
            $this->_fail('That role could not be saved.', self::ERR_SAVE_FAILED);
        }

        $this->_ok(array(
            'mundane_id' => $targetId,
            'role'       => $role,
            'role_label' => (string)$this->CmsAuth->role_label($role),
        ));
    }

    /** POST: a new officer has looked over who can work on the site. */
    public function accesschecked($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'roles.manage', $scope);
        $this->CmsAuth->mark_access_checked($uid, (string)$scope['type'], (int)$scope['id']);
        $this->_ok(array());
    }

    /**
     * POST from + (to_page_id | to_url): send visitors of an old address on.
     * Gated page.publish, like every other change to what the public sees.
     */
    public function saveredirect($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.publish', $scope);
        $error = $this->CmsPage->SaveRedirect(
            (string)$scope['type'],
            (int)$scope['id'],
            (string)($_POST['from'] ?? ''),
            (int)($_POST['to_page_id'] ?? 0),
            (string)($_POST['to_url'] ?? ''),
            $uid
        );
        if ($error !== '') {
            $this->_fail($error, self::ERR_VALIDATION);
        }
        $this->_ok(array());
    }

    /** POST redirect_id: forget an old address. */
    public function deleteredirect($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'page.publish', $scope);
        $this->CmsPage->DeleteRedirect((int)($_POST['redirect_id'] ?? 0), (string)$scope['type'], (int)$scope['id']);
        $this->_ok(array());
    }

    /**
     * POST mundane_id: revoke every OGRE grant that person holds in this scope.
     *
     * RevokeAllRoles runs CmsAuth's orphaned-authorship guard per revoke, so a
     * member who still edits here via a global grant or the officer bridge
     * keeps their post bylines; only someone who truly loses all access here is
     * de-credited.
     */
    public function removerole($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'roles.manage', $scope);

        $targetId = (int)($_POST['mundane_id'] ?? 0);
        if ($targetId <= 0) {
            $this->_fail('Choose a person to remove.', self::ERR_VALIDATION);
        }

        // Same lockout guard as setrole, for the remove-yourself path.
        if ($targetId === $uid
            && $this->CmsAuth->is_last_role_manager($uid, (string)$scope['type'], (int)$scope['id'])
        ) {
            $this->_fail(
                'You are the only person who can manage access here. Give someone else the '
                . 'Administrator role before removing yourself.',
                self::ERR_RESERVED
            );
        }

        $ok = (bool)$this->CmsAuth->revoke_all_roles(
            $targetId,
            (string)$scope['type'],
            (int)$scope['id'],
            $uid
        );
        if (!$ok) {
            $this->_fail('That person could not be removed.', self::ERR_SAVE_FAILED);
        }

        $this->_ok(array('mundane_id' => $targetId, 'removed' => true));
    }

    /* ------------------------------------------------------------------ *
     * sitepolicy — the three site-creation rollout toggles
     * ------------------------------------------------------------------ */

    /**
     * POST key + on: flip one site-creation switch.
     *
     * Two DIFFERENT authorities, deliberately:
     *   CmsKingdomSitesEnabled / CmsParkSitesEnabled  → ORK ADMIN ONLY. These say
     *     whether a whole tier of the ORK may build sites, so they are not an
     *     OGRE privilege at all: an OGRE Administrator of the front door, who
     *     holds roles.manage and every other CMS capability, still cannot flip
     *     them. The test is CmsAuth::IsSuperAdmin, not cms_can.
     *   CmsAllowParkSites → the KINGDOM's own decision, so it takes the ordinary
     *     scoped roles.manage gate on a kingdom scope (which its officers hold).
     *     It is refused outright while the global park switch is off, so a
     *     kingdom cannot pre-arm a permission the ORK has not enabled.
     */
    public function sitepolicy($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);

        $key = trim((string)($_POST['key'] ?? ''));
        // Checkbox semantics: absent/0/false = off, anything else = on.
        $on  = !empty($_POST['on']) && (string)$_POST['on'] !== '0';

        $this->load_model('CmsSite');

        if ($key === CmsSite::CFG_KINGDOM_SITES || $key === CmsSite::CFG_PARK_SITES) {
            if (!$this->CmsAuth->is_super_admin($uid)) {
                $this->_fail(
                    'Only an ORK Administrator can change this setting.',
                    self::ERR_FORBIDDEN
                );
            }
            if (!$this->_scopeIsGlobal($scope)) {
                $this->_fail(
                    'This setting belongs to the global front door.',
                    self::ERR_RESERVED
                );
            }
            if ($key === CmsSite::CFG_KINGDOM_SITES) {
                $this->CmsSite->set_kingdom_sites_enabled($on);
            } else {
                $this->CmsSite->set_park_sites_enabled($on);
            }
            $this->_ok(array('key' => $key, 'on' => $on));
        }

        if ($key === CmsSite::CFG_ALLOW_PARKS) {
            if ((string)$scope['type'] !== 'kingdom') {
                $this->_fail(
                    'This setting belongs to a kingdom site.',
                    self::ERR_RESERVED
                );
            }
            $this->_require($uid, 'roles.manage', $scope);
            // Cannot be armed while the ORK has parks switched off service-wide:
            // the chain is AND-ed, so allowing it would store a permission that
            // silently grants nothing and reads as broken when it does not work.
            if ($on && !$this->CmsSite->park_sites_enabled()) {
                $this->_fail(
                    'Park sites are switched off for the whole ORK, so this cannot be enabled yet.',
                    self::ERR_RESERVED
                );
            }
            $this->CmsSite->set_kingdom_allows_park_sites((int)$scope['id'], $on);
            $this->_ok(array('key' => $key, 'on' => $on));
        }

        $this->_fail('Unknown setting.', self::ERR_VALIDATION);
    }

    /* ------------------------------------------------------------------ *
     * reordernav — apply a new ordering/parent layout for a menu
     * ------------------------------------------------------------------ */

    public function reordernav($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'nav.manage', $scope);

        $menu = trim((string)($_POST['menu'] ?? 'marketing'));
        if ($menu === '') {
            $menu = 'marketing';
        }

        $raw = $_POST['items'] ?? $_POST['order'] ?? null;
        $decoded = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            $this->_fail('No ordering was supplied.');
        }

        $ordered = array();
        $idx = 0;
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !isset($entry['nav_id'])) {
                $idx++;
                continue;
            }
            $navId = (int)$entry['nav_id'];
            if ($navId <= 0) {
                $idx++;
                continue;
            }
            $parentRaw = $entry['parent_id'] ?? null;
            $parentId  = ($parentRaw !== null && $parentRaw !== '' && (int)$parentRaw > 0) ? (int)$parentRaw : null;
            $ordered[] = array(
                'nav_id'    => $navId,
                'parent_id' => $parentId,
                'ordering'  => isset($entry['ordering']) ? (int)$entry['ordering'] : $idx,
            );
            $idx++;
        }

        $ok = (bool)$this->CmsNav->reorder($menu, $ordered, (string)$scope['type'], (int)$scope['id']);
        if (!$ok) {
            $this->_fail('Could not save the new order.');
        }

        $this->_ok(array('menu' => $menu, 'count' => count($ordered)));
    }

    /* ------------------------------------------------------------------ *
     * mediaupload
     * ------------------------------------------------------------------ */

    public function mediaupload($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        // Uploading is the CONTRIBUTOR tier (media.upload); managing anyone
        // else's file is the editor tier and gates separately below.
        $this->_require($uid, 'media.upload', $scope);

        $data = (string)($_POST['data'] ?? $_POST['image'] ?? '');
        if ($data === '') {
            $this->_fail('No image data was supplied.');
        }
        $filename = trim((string)($_POST['filename'] ?? ''));
        $alt      = trim((string)($_POST['alt'] ?? ''));

        $this->load_model('CmsMedia');
        $row = $this->CmsMedia->upload($data, $filename, $alt, $uid, $scope);
        if (empty($row)) {
            // Report a quota rejection and a file-type rejection APART, with the
            // numbers needed to act on each. One shared message would tell an org
            // that had simply run out of space that its image was the wrong type,
            // and it would keep retrying a file that was never the problem.
            if ($this->CmsMedia->last_error() === 'quota_exceeded') {
                $scopeType = (string)($scope['type'] ?? 'global');
                $usedMb    = round($this->CmsMedia->scope_usage_bytes($scopeType, (int)($scope['id'] ?? 0)) / 1048576, 1);
                $quotaMb   = round($this->CmsMedia->scope_quota_bytes($scopeType) / 1048576);
                $this->_fail(
                    'Your media library is full (' . $usedMb . ' MB of ' . $quotaMb . ' MB used). '
                    . 'Delete some images and empty the trash to free up space.'
                );
            }
            $this->_fail('The image could not be processed (unsupported type or too large).');
        }

        $ref = $this->CmsMedia->to_media_ref($row);

        $this->_ok(array(
            'media'  => $ref,
            'ref'    => $ref, // alias for callers expecting `ref`
        ));
    }

    /* ------------------------------------------------------------------ *
     * medialist
     * ------------------------------------------------------------------ */

    public function medialist($action = null)
    {
        $uid = $this->_begin(false);
        $scope = $this->_scope($uid);
        // READ of the scope's library, at the contributor tier: an author
        // building a page must be able to pick an existing image, and the block
        // editor's media picker calls this. Cumulative roles mean every manager
        // holds media.upload too, so this one test covers both tiers.
        $this->_require($uid, 'media.upload', $scope);

        $search = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
        $search = ($search === '') ? null : $search;
        $limit  = $this->_clampLimit($_GET['limit'] ?? $_POST['limit'] ?? 200);
        // Optional windowed paging for the block-editor media picker's lazy-load.
        // Backward compatible: an absent (or 0) offset yields the original window.
        $offset = (int)($_GET['offset'] ?? $_POST['offset'] ?? 0);
        if ($offset < 0) {
            $offset = 0;
        }

        // Sort + the no-description filter drive the List view of the picker.
        // Both are passed through unvalidated ON PURPOSE: the lib whitelists the
        // sort key against its own table (an unknown key falls back to newest
        // first) rather than trusting a check made up here, so there is one
        // authority for what is sortable instead of two that can drift apart.
        $sort = trim((string)($_GET['sort'] ?? $_POST['sort'] ?? ''));
        $dir  = trim((string)($_GET['dir'] ?? $_POST['dir'] ?? ''));
        $noAltOnly = !empty($_GET['no_alt'] ?? $_POST['no_alt'] ?? null);

        $this->load_model('CmsMedia');
        // SQL-level windowed paging: fetch limit+1 rows AT the offset (not a giant
        // over-fetch), so a scope with >1000 media stays fully reachable and the +1
        // sentinel reports has_more correctly. list_media applies LIMIT offset,count.
        $rows = $this->CmsMedia->list_media($scope, $limit + 1, $search, $offset, $sort, $dir, $noAltOnly);
        if (!is_array($rows)) {
            $rows = array();
        }
        $hasMore = count($rows) > $limit;
        $page    = array_slice($rows, 0, $limit);

        // Library-wide totals for the picker header. Counted on every page so the
        // numbers stay true after an upload or a description saved from the grid;
        // it is one indexed COUNT over the same WHERE the page already ran.
        $totals = $this->CmsMedia->count_media($scope, $search);

        $this->_ok(array(
            'media'    => $page,
            'count'    => count($page),
            'offset'   => $offset,
            'limit'    => $limit,
            'has_more' => $hasMore,
            'total'    => (int)($totals['total'] ?? 0),
            'no_alt'   => (int)($totals['no_alt'] ?? 0),
        ));
    }

    /* ------------------------------------------------------------------ *
     * theme engine
     * ------------------------------------------------------------------ */

    /** POST: keep the posted tokens as a private draft. The public site is untouched. */
    public function savetheme($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'theme.manage', $scope);
        $id = (int)$this->CmsTheme->save_draft((string)$scope['type'], (int)$scope['id'], $this->_themeTokensFromPost(), $uid);
        if ($id <= 0) {
            $this->_fail('Could not save the draft.');
        }
        $this->_ok(array('saved_at' => date('c')));
    }

    /** POST: throw the private draft away; the public look stays as it is. */
    public function discardtheme($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'theme.manage', $scope);
        $this->CmsTheme->discard_draft((string)$scope['type'], (int)$scope['id']);
        $this->_ok();
    }

    /** POST: put the posted tokens on the public site. */
    public function activatetheme($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'theme.manage', $scope);
        $tokens = $this->_themeTokensFromPost();
        if (empty($tokens)) {
            $this->_fail('There are no colors to apply.');
        }
        $id = (int)$this->CmsTheme->publish_theme((string)$scope['type'], (int)$scope['id'], $tokens, $uid);
        if ($id <= 0) {
            $this->_fail('Could not apply the theme.');
        }
        $this->_ok(array('active' => $id));
    }

    /** POST: deactivate all themes (revert to CSS defaults). */
    public function resettheme($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'theme.manage', $scope);
        $this->CmsTheme->reset_active((string)$scope['type'], (int)$scope['id']);
        $this->CmsTheme->discard_draft((string)$scope['type'], (int)$scope['id']);
        $this->_ok();
    }

    /** POST: echo resolved CSS for the live preview (no persistence). */
    public function previewtheme($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        $this->_require($uid, 'theme.manage', $scope);
        $tokens = $this->_themeTokensFromPost();
        $css = (string)$this->CmsTheme->preview_css($tokens);
        $this->_ok(array('css' => $css, 'contrast' => $this->CmsTheme->contrast_issues($tokens)));
    }

    /* ------------------------------------------------------------------ *
     * site lifecycle — publish / unpublish an org's public site
     * ------------------------------------------------------------------ */

    /**
     * POST: publish the resolved org's public site (status='published').
     * Requires a non-global scope and 'page.publish' (OGRE Editor and up).
     * Office alone grants nothing — a Monarch with no OGRE role cannot publish
     * their own site. EnsureSite first so a never-opened site can still be
     * published.
     */
    public function publishsite($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        if ($this->_scopeIsGlobal($scope)) {
            $this->_fail('The global front door is not a publishable org site.', self::ERR_RESERVED);
        }
        $this->_require($uid, 'page.publish', $scope);

        // EnsureSite: a never-opened site must still be publishable.
        $site = $this->_requireOrgSite($scope, $uid, true);
        $this->CmsSite->set_published((int)$site['site_id'], $uid);
        $this->_ok(array('status' => 'published'));
    }

    /** POST: return the resolved org's public site to draft (unpublish). */
    public function unpublishsite($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        if ($this->_scopeIsGlobal($scope)) {
            $this->_fail('The global front door is not a publishable org site.', self::ERR_RESERVED);
        }
        $this->_require($uid, 'page.publish', $scope);

        // No EnsureSite here: a site that was never opened has nothing to unpublish.
        $site = $this->_requireOrgSite($scope, $uid, false);
        $this->CmsSite->set_draft((int)$site['site_id'], $uid);
        $this->_ok(array('status' => 'draft'));
    }

    /**
     * POST: save the resolved org site's identity/settings.
     *   site_name, logo_media_id, home_page_id → 'page.edit'
     *   slug                                   → 'page.publish' (AUTH_ADMIN tier)
     * so an edit-tier officer can name the site but not move its public URL.
     * Only keys actually present in the POST are written. Slug charset/reserved/
     * uniqueness and the logo/home-page IDOR checks are enforced authoritatively
     * in CmsSite::UpdateSite — its error string is surfaced verbatim.
     */
    public function savesite($action = null)
    {
        $uid = $this->_begin();
        $scope = $this->_scope($uid);
        if ($this->_scopeIsGlobal($scope)) {
            $this->_fail('The global front door has no org site settings.', self::ERR_RESERVED);
        }
        $this->_require($uid, 'page.edit', $scope);

        $site = $this->_requireOrgSite($scope, $uid, true);

        $fields = array();
        if (array_key_exists('site_name', $_POST)) {
            $fields['site_name'] = trim((string)$_POST['site_name']);
        }
        if (array_key_exists('logo_media_id', $_POST)) {
            $fields['logo_media_id'] = (string)$_POST['logo_media_id'];
        }
        if (array_key_exists('home_page_id', $_POST)) {
            $fields['home_page_id'] = (string)$_POST['home_page_id'];
        }
        if (array_key_exists('slug', $_POST)) {
            // The public URL is an admin-tier change even for an officer who may
            // otherwise edit the site's content and name.
            if (!$this->CmsAuth->cms_can($uid, 'page.publish', $scope)) {
                $this->_denyCapability('page.publish');
            }
            $fields['slug'] = trim((string)$_POST['slug']);
        }

        if (empty($fields)) {
            $this->_fail('Nothing to save.', self::ERR_NOT_FOUND);
        }

        $res = $this->CmsSite->update_site((int)$site['site_id'], $fields, $uid);
        if ($res !== true) {
            $this->_fail(is_string($res) && $res !== '' ? $res : 'Could not save the site settings.', self::ERR_SAVE_FAILED);
        }

        // Echo the stored row back so the card can re-render the canonical values
        // (the slug is normalized by DeriveSlug on the way in).
        $saved = $this->CmsSite->get_site_for_scope((string)$scope['type'], (int)$scope['id']);
        $saved = is_array($saved) ? $saved : array();
        $this->_ok(array(
            'site_name'    => (string)($saved['site_name'] ?? ''),
            'slug'         => (string)($saved['slug'] ?? ''),
            'home_page_id' => (int)($saved['home_page_id'] ?? 0),
        ));
    }

    /* ------------------------------------------------------------------ *
     * clearrendercache — force-refresh the public site's live-data blocks
     * ------------------------------------------------------------------ */

    /**
     * Bust the GhettoCache entries the front-door live-data blocks
     * populate (300s TTL), so an officer can force their public site to pick up
     * an officer change / new park immediately instead of waiting the window out.
     * POST + CSRF-guarded (via _begin) and scope-checked (page.edit in scope).
     * Only the ACTING scope is cleared — a kingdom officer cannot flush another
     * org's cache, and cannot flush the shared global one either.
     *
     * GhettoCache/Memcached has no prefix scan, so the bounded key space is
     * enumerated exactly. Both the enumeration AND the key formats/clamp bounds
     * it depends on come from CmsRenderCache, which the block partials also read
     * — declaring them independently would let the two drift, and a drift here
     * fails silently (this endpoint happily reports a large `cleared` count while
     * busting keys nothing ever wrote).
     *
     * Coverage by scope:
     *   kingdom → kingdom_officers, kingdom_parks, kingdom_parks_map
     *   park    → park_officers, park_meeting, park_hero, park_strip
     *   global  → kingdoms_teaser (front-door only; it is the one cached block
     *             with no org in its key, which is exactly why it went unbusted)
     *   every scope also rotates its org_roster/org_chart version stamp
     *             (CmsRenderCache::OrgKeys), orphaning all cached org payloads
     * kingdom_events / park_events are NOT here: they render from
     * SearchService::Event, which caches internally and exposes no bust hook.
     */
    public function clearrendercache($action = null)
    {
        $uid   = $this->_begin();
        $scope = $this->_scope($uid);
        // Editing the site is the bar for forcing its public cache to refresh.
        $this->_require($uid, 'page.edit', $scope);

        // Key-space enumeration and the cache handle both live in CmsRenderCache —
        // the controller only says WHICH scope to flush and reports the count.
        $cleared = CmsRenderCache::BustScope((string)$scope['type'], (int)$scope['id']);

        // Echoed back so the caller can confirm what was flushed. The org blocks
        // render nothing outside their own scope, so at most one is ever non-zero.
        $kid = ((string)$scope['type'] === 'kingdom') ? (int)$scope['id'] : 0;
        $pid = ((string)$scope['type'] === 'park') ? (int)$scope['id'] : 0;

        $this->_ok(array(
            'cleared'    => $cleared,
            'kingdom_id' => $kid,
            'park_id'    => $pid,
            // Whether the flush targeted a single org (vs. the global front door).
            'scoped'     => ($kid > 0 || $pid > 0),
        ));
    }

    /* ------------------------------------------------------------------ *
     * runmaintenance — super-admin housekeeping sweep
     * ------------------------------------------------------------------ */

    /**
     * Super-admin-only maintenance cleanup — hard-purge long-trashed
     * pages (+ their blocks/revisions), sweep orphaned blocks, and prune zero-usage
     * post tags (all non-destructive to live rows; only trashed/orphaned data is
     * removed). POST + CSRF-guarded. The heavy lifting lives in the CmsPage /
     * CmsPost libs; each call is method_exists-guarded so the endpoint degrades
     * gracefully (0 counts) rather than fataling if a lib method is unavailable.
     */
    public function runmaintenance($action = null)
    {
        $uid   = $this->_begin();
        // Called for its side effect only: _scope() re-validates the request's
        // scope selector and refuses (JSON 403 + exit) a malformed or
        // unauthorized one, so a bad selector can never reach the sweep. The
        // sweep itself is cross-org by definition, so the resolved value is
        // deliberately unused.
        $this->_scope($uid);
        // Cross-org housekeeping is a strictly super-admin action.
        if (!$this->CmsAuth->IsSuperAdmin($uid)) {
            $this->_denyCapability('super-admin');
        }

        $olderThanDays = (int)($_POST['older_than_days'] ?? 30);
        if ($olderThanDays < 1) {
            $olderThanDays = 30;
        }

        $summary = array(
            'pages'         => 0,
            'blocks'        => 0,
            'revisions'     => 0,
            'orphan_blocks' => 0,
            'tags_pruned'   => 0,
        );
        $ran = array();

        // PurgeTrashed hard-deletes aged-out trashed pages and their blocks/
        // revisions AND runs the orphan-block sweep itself (so SweepOrphanBlocks is
        // NOT called separately here — that would double-count). Returns per-bucket
        // counts ['pages','blocks','revisions','orphan_blocks'].
        if (method_exists('CmsPage', 'PurgeTrashed')) {
            $purge = $this->CmsPage->PurgeTrashed($olderThanDays);
            if (is_array($purge)) {
                $summary['pages']         = (int)($purge['pages'] ?? 0);
                $summary['blocks']        = (int)($purge['blocks'] ?? 0);
                $summary['revisions']     = (int)($purge['revisions'] ?? 0);
                $summary['orphan_blocks'] = (int)($purge['orphan_blocks'] ?? 0);
            }
            $ran[] = 'purge_trashed';
        }
        // Prune zero-usage post tags (returns the count of removed tag rows).
        if (method_exists('CmsPost', 'PruneUnusedTags')) {
            $summary['tags_pruned'] = (int)$this->CmsPost->PruneUnusedTags();
            $ran[] = 'prune_tags';
        }

        $this->_ok(array(
            'summary' => $summary,
            // Which sweeps actually ran (the lib method existed) — so the UI can
            // distinguish "0 cleaned" from "not yet available".
            'ran'     => $ran,
        ));
    }

    /* ------------------------------------------------------------------ *
     * reseedsite — super-admin recovery for a site whose starter seed never
     *              finished (the "Seeding incomplete" badge on Cms_sites)
     * ------------------------------------------------------------------ */

    /**
     * Re-run the starter template for ONE org site whose seeding never
     * completed. Until this existed, the only lever for a "this kingdom's site
     * is missing its pages / its nav is empty" report was a bespoke migration or
     * raw SQL against a live table — while the sites overview happily badged the
     * problem with no way to act on it.
     *
     * This is a THIN WRAPPER over logic that already exists and is already
     * tested: CmsSite::EnsureSite() re-enters its repair seed pass
     * (_seedStarterTemplate($isRepair = true)) whenever
     * ork_cms_site.template_seeded_at is still NULL, and stamps the marker only
     * once the pass completes. Nothing about seeding is reimplemented here — the
     * endpoint only decides WHO may ask, WHICH site, and reports back what the
     * pass actually did.
     *
     * Deliberate limits, all inherited from the repair pass itself:
     *   - It does NOT resurrect a starter page an officer trashed.
     *   - It does NOT re-point a site's chosen home page.
     *   - It only ADDS what is missing; existing content is untouched.
     * The result message says exactly that, so nobody reads "repair complete" as
     * "your deleted page is back".
     *
     * A site whose marker IS stamped is REFUSED rather than silently no-opped:
     * forcing a re-seed of a finished site would rewrite published content, and
     * clearing the marker is not something this endpoint offers.
     *
     * AUDIT: EnsureSite writes the seed's own ork_cms_audit rows against the
     * actor id passed in, so the trail names the super-admin who ran this — no
     * second, parallel audit call here (the controller cannot reach _cmsAudit
     * anyway; it is a lib-internal helper by design).
     *
     * Super-admin only, POST + CSRF-guarded.
     */
    public function reseedsite($action = null)
    {
        $uid = $this->_begin();
        // Resolves AND authorizes the ?scope= selector (JSON 403 + exit on a bad
        // one). The super-admin gate below is what actually decides this action,
        // but the scope still has to be a real, resolvable one to act on.
        $scope = $this->_scope($uid);
        // Re-seeding rewrites a live site's content. Kingdom/park officers do not
        // get this for their own site, let alone anyone else's — and because the
        // gate is on the USER, not the scope, passing another org's selector
        // cannot get a non-super-admin past it.
        if (!$this->CmsAuth->IsSuperAdmin($uid)) {
            $this->_denyCapability('super-admin');
        }

        $type = (string)$scope['type'];
        $id   = (int)$scope['id'];
        if (($type !== 'kingdom' && $type !== 'park') || $id <= 0) {
            $this->_fail(
                'The starter template applies to a kingdom or park site, not the global front door.',
                self::ERR_RESERVED
            );
        }

        $this->load_model('CmsSite');
        $site = $this->CmsSite->get_site_for_scope($type, $id);
        if (!is_array($site) || empty($site)) {
            $this->_fail(
                'That site has not been provisioned yet — open its dashboard to create it.',
                self::ERR_NOT_FOUND
            );
        }

        // CONVENTION — template_seeded_at fails OPEN, in every reader (see
        // Controller_Cms::sites and CmsSite::EnsureSite): an ABSENT column means
        // the seed-marker migration has not run, which must read as "seeded" so a
        // pre-migration site is never re-seeded on a guess. Only a column that
        // EXISTS and is empty means the seed really did not finish.
        $seeded = (!array_key_exists('template_seeded_at', $site) || !empty($site['template_seeded_at']));
        $siteId = isset($site['site_id']) ? (int)$site['site_id'] : 0;

        // A site whose marker is STAMPED is still repairable, and refusing it
        // was wrong twice over. (a) It rejected the very population the finding
        // describes — "a page is missing / the nav is empty" on a site that
        // finished seeding. (b) It lost a race: any OGRE dashboard visit for
        // this scope re-runs the repair and stamps the marker, so an admin
        // clicking a stale row got a red error for a site that had just been
        // fixed. Clear the marker instead, which is safe ONLY because the repair
        // pass is non-destructive — it never resurrects a trashed starter page
        // and never re-points a home page the org chose (see
        // CmsSite::ClearSeedMarker's contract).
        if ($seeded && !$this->CmsSite->clear_seed_marker($siteId, $uid)) {
            // Fails only when the column is absent (pre-migration DB), where
            // there is genuinely nothing to clear and nothing to re-run.
            $this->_fail(
                'This site cannot be re-seeded: the seed-marker migration has not been applied to this database yet.',
                self::ERR_NOT_FOUND
            );
        }

        // Before/after census so the outcome reported to the admin is what
        // actually happened, not an optimistic "done". The repair pass is
        // idempotent and may legitimately create nothing at all.
        $pagesBefore = $this->_seedCensus($type, $id);

        // The repair pass itself. Same entry point Controller_Cms uses to
        // provision a scope; it re-enters seeding because the marker is NULL.
        $this->CmsSite->ensure_site($type, $id, $uid);

        $pagesAfter = $this->_seedCensus($type, $id);
        $madePages  = max(0, $pagesAfter['pages'] - $pagesBefore['pages']);
        $madeNav    = max(0, $pagesAfter['nav'] - $pagesBefore['nav']);

        // Did the pass actually complete? EnsureSite stamps the marker only when
        // the seed finished (a seed whose home page never landed leaves it NULL
        // so the site stays repairable), so re-reading it is the honest answer to
        // "is this site fixed now?".
        $after     = $this->CmsSite->get_site_for_scope($type, $id);
        $nowSeeded = (is_array($after) && (!array_key_exists('template_seeded_at', $after) || !empty($after['template_seeded_at'])));

        if ($madePages === 0 && $madeNav === 0) {
            $message = $nowSeeded
                ? 'Nothing needed repair — the starter pages and navigation were already in place, and the site is no longer flagged.'
                : 'Nothing was created. The starter seed still has not completed, so this site stays flagged.';
        } else {
            // Say only what the repair pass actually guarantees. It does NOT
            // restore a trashed page, and it does not re-point a home page the
            // org has ALREADY chosen — but on a site whose home_page_id is still
            // NULL (the half-seeded case this endpoint exists for) it does set
            // one, and a site with no active theme does get a default palette
            // derived from its heraldry. Claiming "the home page was not
            // changed" and "existing content is untouched" was false in exactly
            // the population being repaired.
            $message = 'Starter repair created '
                . $madePages . ' page' . ($madePages === 1 ? '' : 's')
                . ' and ' . $madeNav . ' navigation item' . ($madeNav === 1 ? '' : 's')
                . '. Pages you deleted stay deleted, and a home page you already chose is not re-pointed.'
                . ' A site with no home page or no theme yet gets those set.';
        }

        $this->_ok(array(
            'pages_created' => $madePages,
            'nav_created'   => $madeNav,
            // False = the seed STILL did not complete; the row keeps its badge.
            'seeded'        => $nowSeeded,
            'scope_type'    => $type,
            'scope_id'      => $id,
            'message'       => $message,
        ));
    }

    /**
     * Page + marketing-nav counts for one scope, used either side of the repair
     * pass so reseedsite can report what it really created.
     *
     * @return array{pages:int,nav:int}
     */
    private function _seedCensus($type, $id)
    {
        $counts = $this->CmsPage->CountPages($type, $id);
        $counts = is_array($counts) ? $counts : array();
        $nav    = $this->CmsNav->list_items('marketing', $type, $id);

        return array(
            'pages' => (int)($counts['total'] ?? 0),
            'nav'   => is_array($nav) ? count($nav) : 0,
        );
    }

    /* ------------------------------------------------------------------ *
     * personlookup
     * ------------------------------------------------------------------ */

    /**
     * Editor-only: resolve a linked Amtgard persona to its display names so the
     * roster editor can snapshot them. Gated by CMS auth; real names are only
     * resolvable behind the CMS capability boundary, never via public search.
     */
    public function personlookup($action = null)
    {
        $uid = $this->_begin(false);
        $scope = $this->_scope($uid);
        // The roster editor is reachable by contributors too — gate on
        // page.edit OR page.edit_own (an edit_own contributor building their own
        // draft must be able to resolve a persona), not page.edit alone.
        if (!$this->CmsAuth->cms_can($uid, 'page.edit', $scope)
            && !$this->CmsAuth->cms_can($uid, 'page.edit_own', $scope)
        ) {
            $this->_fail('You are not authorized to perform this action.', self::ERR_FORBIDDEN);
        }

        $mundaneId = (int)($_GET['mundane_id'] ?? $_POST['mundane_id'] ?? 0);
        if ($mundaneId <= 0) {
            $this->_fail('A valid person id is required.', self::ERR_NOT_FOUND);
        }

        $this->load_model('Player');
        $info = $this->Player->player_info($mundaneId);
        if (!$info || empty($info['Persona'])) {
            $this->_fail('Person not found.', self::ERR_NOT_FOUND);
        }

        // Real names are resolvable ONLY behind the CMS capability boundary
        // AND only for people WITHIN the caller's resolved scope — a kingdom/park
        // officer must not resolve arbitrary system-wide personas to real names.
        // Global scope (the front door / super-admin) is unrestricted by design.
        $scopeType = (string)$scope['type'];
        $scopeId   = (int)$scope['id'];
        if ($scopeType === 'kingdom' && (int)($info['KingdomId'] ?? 0) !== $scopeId) {
            $this->_fail('That person is not a member of this site\'s kingdom.', self::ERR_NOT_FOUND);
        }
        if ($scopeType === 'park' && (int)($info['ParkId'] ?? 0) !== $scopeId) {
            $this->_fail('That person is not a member of this site\'s park.', self::ERR_NOT_FOUND);
        }

        $mundaneName = trim(($info['GivenName'] ?? '') . ' ' . ($info['Surname'] ?? ''));
        $this->_ok(array(
            'mundane_id'   => $mundaneId,
            'persona'      => (string)$info['Persona'],
            'mundane_name' => $mundaneName,
        ));
    }

    /* ------------------------------------------------------------------ *
     * pagelist — page-chooser list for the block editor's link control
     * ------------------------------------------------------------------ */

    /**
     * GET: the pages in the caller's resolved scope, each with the PUBLIC href
     * an author's link should carry, so the block editor can offer "a page on
     * this site" instead of asking a volunteer to copy a framework route out of
     * the address bar.
     *
     * Scope + capability handling mirrors personlookup (the other editor-support
     * read): the scope selector is re-validated server-side by _scope(), and the
     * gate accepts page.edit OR page.edit_own OR page.create, because every
     * context that can place a link is one of those three.
     *
     * IDOR: the list is read with CmsPage::ListPagesForScope(), whose scope is
     * MANDATORY, so a foreign org's pages can never appear. The optional
     * `page_id` lookup (used to resolve a stored href back to a page name) goes
     * through the same _requireOwned() guard every by-id mutation uses, so an id
     * from another scope is refused rather than resolved.
     */
    public function pagelist($action = null)
    {
        $uid   = $this->_begin(false);
        $scope = $this->_scope($uid);
        if (!$this->CmsAuth->cms_can($uid, 'page.edit', $scope)
            && !$this->CmsAuth->cms_can($uid, 'page.edit_own', $scope)
            && !$this->CmsAuth->cms_can($uid, 'page.create', $scope)
        ) {
            $this->_denyCapability(array('page.edit', 'page.edit_own', 'page.create'));
        }

        // Single-page resolve (round-tripping a stored href back to a title).
        // Scope-guarded exactly like every by-id path in this controller.
        $pageId = (int)($_GET['page_id'] ?? $_POST['page_id'] ?? 0);
        if ($pageId > 0) {
            $row = $this->CmsPage->get_page($pageId);
            if (!is_array($row) || !empty($row['deleted_at'])) {
                $this->_fail('Page not found.', self::ERR_NOT_FOUND);
            }
            $this->_requireOwned($row, $scope);
            $this->_ok(array('pages' => array($this->_pageChoice($scope, $row, null)), 'count' => 1));
        }

        $search = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
        $limit  = $this->_clampLimit($_GET['limit'] ?? $_POST['limit'] ?? 300, 300, 500);

        $rows = $this->CmsPage->list_pages_for_scope(
            (string)$scope['type'],
            (int)$scope['id'],
            ($search === '' ? null : $search),
            $limit
        );
        if (!is_array($rows)) {
            $rows = array();
        }

        // One in-memory parent_id walk for the whole list instead of a PagePath()
        // DB round-trip per row — the same map the admin page list builds.
        $pathMap = $this->_buildScopePathMap($rows);

        $out = array();
        foreach ($rows as $row) {
            $out[] = $this->_pageChoice($scope, $row, $pathMap);
        }

        $this->_ok(array(
            'pages' => $out,
            'count' => count($out),
            'limit' => $limit,
        ));
    }

    /**
     * One pagelist row -> the chooser's wire shape. `href` is the SAME public URL
     * the admin page list links to, so a chosen page stores exactly what an
     * author would have pasted by hand.
     *
     * @param array      $scope
     * @param array      $row     a cms_page row
     * @param array|null $pathMap optional pageId => slug-path map
     * @return array
     */
    private function _pageChoice($scope, $row, $pathMap)
    {
        $pageId = (int)($row['page_id'] ?? 0);
        $slug   = (string)($row['slug'] ?? '');
        return array(
            'page_id' => $pageId,
            'title'   => (string)($row['title'] ?? ''),
            'slug'    => $slug,
            'status'  => (string)($row['status'] ?? 'draft'),
            'href'    => $this->_pageLiveHref($scope, $pageId, $slug, $pathMap),
        );
    }

    /* ------------------------------------------------------------------ *
     * Internal helpers
     * ------------------------------------------------------------------ */

    /**
     * Parse a posted id list into a de-duplicated array of positive ints.
     * Accepts a JSON array (["1","2"]), a PHP array, or a comma-separated
     * string ("1,2,3"). Non-numeric / <=0 entries are dropped. Capped at 200
     * so a single bulk request can't fan out into an unbounded scan.
     */
    private function _parseIdList($raw)
    {
        if ($raw === null || $raw === '') {
            return array();
        }
        $list = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (!is_array($list)) {
            // Fall back to comma-separated parsing for a plain string.
            $list = explode(',', (string)$raw);
        }
        $out = array();
        foreach ($list as $v) {
            $id = (int)$v;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
                if (count($out) >= 200) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Clamp a posted list-window size to a sane range.
     *
     * NOTE the deliberate asymmetry, preserved from both call sites: an
     * over-large request falls back to the DEFAULT, it is not truncated to $max.
     * A client asking for 5000 rows is not asking for 500 — it is a client that
     * has lost track of what it wants, and quietly handing it the ceiling would
     * mask that while still paying for the biggest page we allow.
     *
     * @param mixed $raw     the posted value, unvalidated
     * @param int   $default fallback for a non-positive or over-large request
     * @param int   $max     largest window a caller may actually ask for
     * @return int
     */
    private function _clampLimit($raw, $default = 200, $max = 500)
    {
        $limit = (int)$raw;
        return ($limit <= 0 || $limit > (int)$max) ? (int)$default : $limit;
    }

    /**
     * Resolve the acting org's site row for the three site-lifecycle endpoints,
     * or emit the JSON refusal and exit.
     *
     * The global-scope rejection and the capability gate stay INLINE in each
     * endpoint on purpose: publish/unpublish refuse the front door with a
     * different sentence than savesite does, and savesite gates on 'page.edit'
     * where the other two gate on 'page.publish'. Only the resolve-or-fail step
     * is genuinely common.
     *
     * @param array $scope  the resolved, authorized (non-global) request scope
     * @param int   $uid    acting mundane_id (EnsureSite records the creator)
     * @param bool  $ensure true → EnsureSite (create on first use);
     *                      false → read only (nothing to act on if absent)
     * @return array the site row (guaranteed to carry a positive site_id)
     */
    private function _requireOrgSite($scope, $uid, $ensure)
    {
        $this->load_model('CmsSite');
        $site = $ensure
            ? $this->CmsSite->ensure_site((string)$scope['type'], (int)$scope['id'], $uid)
            : $this->CmsSite->get_site_for_scope((string)$scope['type'], (int)$scope['id']);
        if (empty($site) || empty($site['site_id'])) {
            $this->_fail('Could not resolve the site.', self::ERR_NOT_FOUND);
        }
        return $site;
    }

    /**
     * Resolve the posted hero_media_id for savepage/savepost.
     *
     * Three-way result, because "not sent" and "sent as empty" mean different
     * things to the caller: a request that omits the field must leave the stored
     * hero UNTOUCHED, while a request that sends a blank/forged one must CLEAR
     * it. Returning null for both would silently drop every page's hero image on
     * any save that didn't happen to include the field.
     *
     * @param array $scope the resolved, authorized request scope
     * @return int|null|false the in-scope media id, null to clear it, or FALSE
     *                        when the field was not sent at all (leave as-is)
     */
    private function _resolveHeroMediaId($scope)
    {
        if (!array_key_exists('hero_media_id', $_POST)) {
            return false;
        }
        $hero = (int)$_POST['hero_media_id'];
        // Only honor an in-scope media id; a cross-scope (forged) id is dropped.
        $this->load_model('CmsMedia');
        return ($hero > 0 && $this->_rowInScope($this->CmsMedia->get_media($hero), $scope))
            ? $hero : null;
    }

    /** Decode posted tokens JSON into an assoc array (validation happens in the lib). */
    private function _themeTokensFromPost()
    {
        $raw = $_POST['tokens'] ?? null;
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * Common preamble: JSON + no-cache headers, login gate. Returns the uid.
     * Emits a JSON error + exit when not logged in.
     *
     * @param bool $mutating true (the default) for every state-changing endpoint:
     *        the request MUST be a POST carrying the synchronizer token. Read-only
     *        endpoints (medialist, pagelist, personlookup, mediausage, revisions,
     *        listtrashedposts/media) pass false — a GET read needs no token, but a
     *        POST to one is still token-checked.
     * @return int the acting mundane_id
     */
    private function _begin($mutating = true)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');

        $uid = $this->_uid();
        if ($uid <= 0) {
            $this->_fail('You must be logged in.', self::ERR_FORBIDDEN);
        }

        // CSRF: a state-changing request must arrive as POST *and* carry the
        // per-session synchronizer token (sent by the editor JS as the
        // X-CSRF-Token header). Gating the token on the METHOD alone left the
        // parameterless mutations — publishsite/unpublishsite/resettheme/
        // savetheme/clearrendercache/runmaintenance, whose only input is the
        // ?scope= selector the query string already supplies — reachable by a
        // bare cross-site GET with the check skipped, so the method itself is
        // now part of the requirement. GET reads (medialist, personlookup,
        // pagelist, mediausage, revisions, listtrashed*) pass $mutating=false
        // and stay exempt.
        $isPost = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST');
        if ($mutating && !$isPost) {
            $this->_fail('This action must be requested with POST.', self::ERR_VALIDATION);
        }
        // Every POST is token-checked — including a POST to a read-only endpoint.
        // A mutating request has already been forced to POST just above, so this
        // one test covers both cases.
        if ($isPost) {
            $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
            if ($sent === '' || !hash_equals($this->_csrfToken(), $sent)) {
                $this->_fail('Invalid or expired request token. Reload the page and try again.', self::ERR_CSRF);
            }
        }

        return $uid;
    }

    /**
     * Resolve + authorize the request scope, or emit a JSON 403 and exit.
     * Returns the validated ['type'=>..,'id'=>..] scope array. No selector →
     * global (legacy). A present-but-invalid/unauthorized selector never
     * downgrades to global — it is rejected.
     *
     * @param int $uid
     * @return array{type:string,id:int}
     */
    private function _scope($uid)
    {
        $scope = $this->_resolveScope($uid);
        if ($scope === false) {
            $this->_fail('You are not authorized for this site.', self::ERR_FORBIDDEN);
        }
        return $scope;
    }

    /** Gate a capability in the resolved scope; JSON error + exit when denied. */
    private function _require($uid, $capability, $scope)
    {
        if (!$this->CmsAuth->cms_can($uid, $capability, $scope)) {
            // Name the missing capability so the client can surface exactly
            // what the user lacks (and window.CMS_CAPS can pre-disable the action).
            $this->_denyCapability($capability);
        }
    }

    /**
     * Gate a DESTRUCTIVE media action on the two-tier media model:
     *
     *   media.manage  → may act on ANY upload in the scope.
     *   media.upload  → may act ONLY on rows they uploaded themselves.
     *
     * Contributors hold media.upload, so they can clear up their own files
     * without being handed the whole library. The ownership test reads
     * uploaded_by off the row the caller already fetched for its IDOR check, so
     * this adds no query; a row with a NULL/0 uploaded_by (pre-dating the
     * column being populated) is owned by nobody and is therefore manage-only,
     * which fails CLOSED rather than granting it to whoever asks first.
     *
     * Emits the deny envelope and exits when refused; returns normally on pass.
     *
     * @param int        $uid
     * @param array      $scope
     * @param array|null $media the media row (already scope-checked)
     * @return void
     */
    private function _requireMediaControl($uid, $scope, $media)
    {
        if ($this->CmsAuth->cms_can($uid, 'media.manage', $scope)) {
            return;
        }
        $owner = (is_array($media) && isset($media['uploaded_by'])) ? (int)$media['uploaded_by'] : 0;
        if ($owner > 0 && $owner === (int)$uid && $this->CmsAuth->cms_can($uid, 'media.upload', $scope)) {
            return;
        }
        $this->_denyCapability('media.manage');
    }

    /**
     * Authorization-denied response that NAMES the missing capability (in
     * both the human message and a machine-readable `capability` key), instead of
     * the generic "not authorized". $capability may be a string or a list of
     * acceptable capabilities (any-of).
     *
     * @param string|string[] $capability
     * @return void (emits JSON + exit)
     */
    private function _denyCapability($capability)
    {
        $caps = is_array($capability) ? array_values(array_map('strval', $capability)) : array((string)$capability);
        $label = implode(' or ', $caps);
        $this->_fail(
            'You are not authorized to perform this action (requires: ' . $label . ').',
            self::ERR_FORBIDDEN,
            array('capability' => (count($caps) === 1) ? $caps[0] : $caps)
        );
    }

    /**
     * IDOR guard: reject (JSON 403 + exit) when the loaded target row does not
     * belong to the resolved request scope. Closes cross-org tampering even by
     * an officer authorized for a DIFFERENT org.
     *
     * @param array|null $row   the target row (must carry scope_type/scope_id)
     * @param array      $scope the resolved, authorized request scope
     * @return void
     */
    private function _requireOwned($row, $scope)
    {
        if (!$this->_rowInScope($row, $scope)) {
            $this->_fail('You are not authorized to modify this content.', self::ERR_FORBIDDEN);
        }
    }

    /**
     * IDOR guard for trashed media (restore/purge). GetMedia hides trashed rows,
     * so ownership is verified against the scope-filtered trash list: a media id
     * not in THIS scope's trash (foreign org, or not trashed) is rejected.
     *
     * @param int   $mediaId
     * @param array $scope the resolved, authorized request scope
     * @return void
     */
    private function _requireTrashedMediaOwned($mediaId, $scope)
    {
        $mediaId = (int)$mediaId;
        $this->load_model('CmsMedia');
        $trashed = $this->CmsMedia->ListTrashed((string)$scope['type'], (int)$scope['id'], 1000);
        if (is_array($trashed)) {
            foreach ($trashed as $row) {
                if ((int)($row['media_id'] ?? 0) === $mediaId) {
                    return;
                }
            }
        }
        $this->_fail('You are not authorized to modify this content.', self::ERR_FORBIDDEN);
    }

    /** Emit {ok:true, ...$extra} and exit. */
    private function _ok($extra = array())
    {
        echo json_encode(array('ok' => true) + (is_array($extra) ? $extra : array()));
        exit;
    }

    /**
     * Emit {ok:false, status, error, ...$extra} and exit.
     *
     * $extra carries the machine-readable payload a few refusals attach for the
     * client (mediadelete's `usage` breakdown, _denyCapability's `capability`).
     * It is unioned with LEFT precedence exactly like _ok, so an $extra key can
     * never overwrite ok/status/error — the envelope's three guaranteed keys stay
     * first and stay authoritative.
     *
     * @param string $message
     * @param int    $status one of the self::ERR_* codes declared at the top of
     *                       this class (defaults to ERR_VALIDATION)
     * @param array  $extra
     * @return void (emits JSON + exit)
     */
    private function _fail($message, $status = self::ERR_VALIDATION, $extra = array())
    {
        echo json_encode(array(
            'ok'     => false,
            'status' => (int)$status,
            'error'  => (string)$message,
        ) + (is_array($extra) ? $extra : array()));
        exit;
    }

    /**
     * Decode the posted block list (a JSON array string) into the renderer-shape
     * block array CmsPage::ReplaceBlocks consumes. Invalid/empty → empty array.
     *
     * Field CONTENT is not sanitized here: every writer reaches ReplaceBlocks,
     * whose CmsPage::_normalizeBlocks pass cleans the authored-HTML and URL fields
     * unconditionally (and strictly more tightly than this controller ever did).
     * What stays here is the write-side TYPE vocabulary — the canonical allowlist
     * and the nested-columns rejection — which the lib deliberately does not own,
     * because seeding and imports may legitimately carry types the editor cannot
     * add by hand.
     *
     * A block whose type OGRE no longer knows is kept when it is already on the
     * page: exactly as stored, never as posted. Dropping it would delete someone's
     * content because they saved an unrelated change.
     */
    private function _parseBlocks($raw, $ownerType = 'page', $ownerId = 0)
    {
        if ($raw === null || $raw === '') {
            return array();
        }
        $decoded = is_array($raw) ? $raw : json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            return array();
        }

        // The canonical allowlist comes from Controller_Cms (single source of
        // truth); resolve it once, not per block.
        $allowedTypes = Controller_Cms::CanonicalBlockTypes();

        $out = array();
        $stored = null;   // the page's own blocks, read only when needed
        foreach ($decoded as $block) {
            if (!is_array($block) || empty($block['type'])) {
                continue;
            }
            $fields = (isset($block['fields']) && is_array($block['fields'])) ? $block['fields'] : array();
            if (!in_array((string)$block['type'], $allowedTypes, true)) {
                if ($stored === null) {
                    $stored = array();
                    foreach ((int)$ownerId > 0 ? $this->CmsPage->get_blocks_for_editor($ownerType, (int)$ownerId) : array() as $have) {
                        $stored[(int)$have['id']] = $have;
                    }
                }
                $have = $stored[(int)($block['id'] ?? 0)] ?? null;
                if ($have === null || (string)$have['type'] !== (string)$block['type']) {
                    continue;   // forged or unknown
                }
                $fields = $have['fields'];
            }
            // Defense-in-depth — a `columns` block must never contain another
            // `columns` child (the render side already caps recursion depth). Strip
            // any nested columns at save so the invalid structure never persists.
            if ((string)$block['type'] === 'columns') {
                $fields = $this->_rejectNestedColumns($fields);
            }
            $out[] = array(
                // Carry the STABLE block id so CmsPage::ReplaceBlocks can
                // upsert in place (preserve the row) instead of delete-all/reinsert.
                // 0/absent = a brand-new block. Editor contract: echo back each
                // block's server id and resend it on the next save.
                'id'      => isset($block['id']) ? (int)$block['id'] : 0,
                'type'    => (string)$block['type'],
                'enabled' => array_key_exists('enabled', $block) ? (int)(bool)$block['enabled'] : 1,
                'order'   => isset($block['order']) ? (int)$block['order']
                    : (isset($block['ordering']) ? (int)$block['ordering'] : count($out) * 10),
                'source'  => (isset($block['source']) && $block['source'] === 'dynamic') ? 'dynamic' : 'authored',
                'fields'  => $fields,
            );
        }
        return $out;
    }

    /**
     * Strip any `columns` child from a columns block's column lists so a
     * columns-in-columns structure can never be persisted (defense-in-depth; the
     * render side also caps recursion depth). Each entry in fields['columns'] is
     * an ordered list of child block objects ({type,...}); a child of type
     * 'columns' is dropped.
     *
     * @param array $fields the columns block's fields
     * @return array the same fields with nested columns removed
     */
    private function _rejectNestedColumns(array $fields)
    {
        if (!isset($fields['columns']) || !is_array($fields['columns'])) {
            return $fields;
        }
        $cols = array();
        foreach ($fields['columns'] as $col) {
            if (!is_array($col)) {
                $cols[] = $col;
                continue;
            }
            $kept = array();
            foreach ($col as $child) {
                if (is_array($child) && isset($child['type']) && (string)$child['type'] === 'columns') {
                    continue; // reject nested columns
                }
                $kept[] = $child;
            }
            $cols[] = array_values($kept);
        }
        $fields['columns'] = $cols;
        return $fields;
    }

    /**
     * Coerce a slug: prefer the supplied value, fall back to the title; lower,
     * spaces/punct → hyphens, collapse + trim hyphens. Empty → '' (caller fails).
     */
    private function _slugify($slug, $fallbackTitle)
    {
        $src = ($slug !== '') ? $slug : $fallbackTitle;
        $src = strtolower(trim($src));
        $src = preg_replace('/[^a-z0-9]+/', '-', $src);
        $src = preg_replace('/-+/', '-', $src);
        return trim((string)$src, '-');
    }

    /**
     * Clamp the page type to the supported enum. The allowlist is the
     * canonical page-type key set owned by Controller_Cms (the SAME list that
     * drives the presets/labels), so a type added to the presets can never be
     * silently clamped back to 'composed' here.
     */
    private function _normalizeType($type)
    {
        $allowed = Controller_Cms::CanonicalPageTypes();
        return in_array($type, $allowed, true) ? $type : 'composed';
    }

    /**
     * Clamp a nav link_type to the supported enum (default 'page'). AJAX-7: the
     * enum itself is CmsNav::LINK_TYPES — the lib that stores the column owns the
     * vocabulary, so the controller's accept-list can never drift from it. The
     * lib's own _normalizeLinkType stays private: we share the DATA, not the
     * method (the controller normalizes BEFORE choosing which target column to
     * validate, well ahead of any write).
     */
    private function _normalizeNavLinkType($linkType)
    {
        $linkType = strtolower(trim((string)$linkType));
        return in_array($linkType, CmsNav::LINK_TYPES, true) ? $linkType : 'page';
    }

    /**
     * Clamp a polymorphic owner_type to the two the block store supports.
     * Anything that is not exactly 'post' is a page — the same fail-to-page rule
     * the revisions endpoints, the concurrency token and the editable-owner gate
     * each spelled out inline, which is how a third owner kind could once have
     * been read as 'page' by one site and rejected by another.
     *
     * Deliberately NOT paired with a generic _param() reader: the $_GET/$_POST
     * split around these calls is a CSRF posture (reads may accept GET, mutations
     * are POST-only), not incidental inconsistency.
     *
     * @param mixed $raw
     * @return string 'page' | 'post'
     */
    private function _ownerType($raw)
    {
        return ((string)$raw === 'post') ? 'post' : 'page';
    }

    /**
     * Refuse a save made from an old copy. The editor sends back the token it was
     * given (CmsDraft::Token, in the page and in every save response) as
     * base_version. The refusal carries the current token, so an author who
     * chooses to overwrite can.
     */
    private function _guardConcurrency($ownerType, $ownerId)
    {
        $base = trim((string)($_POST['base_version'] ?? ''));
        if ($base === '') {
            return;
        }
        $current = (string)$this->CmsDraft->token($ownerType, (int)$ownerId);
        if ($base !== $current) {
            $this->_fail(
                'This was changed by someone else after you opened it.',
                self::ERR_CONFLICT,
                array('version' => $current)
            );
        }
    }

    /** 'auto' for an autosave, 'save' for a press of the button. */
    private function _saveKind()
    {
        return empty($_POST['autosave']) ? 'save' : 'auto';
    }

    /**
     * Settle the web address a page or post is saved under, or refuse with the
     * field named so the editor can mark it. An address that still follows the
     * title (slug_auto) moves to the next free one instead of being refused.
     */
    private function _resolveSlug($ownerType, $slug, $scope, $excludeId)
    {
        if ($slug === '') {
            $this->_fail('Give this ' . $ownerType . ' a web address.', self::ERR_VALIDATION, array('field' => 'slug'));
        }
        $free = (string)$this->CmsPage->FreeSlug($ownerType, $slug, (string)$scope['type'], (int)$scope['id'], (int)$excludeId);
        if ($free === $slug || !empty($_POST['slug_auto'])) {
            return $free;
        }
        $reserved = $ownerType === 'page' && $this->CmsPage->IsReservedPageSlug($slug);
        $this->_fail(
            $reserved
                ? 'The address "' . $slug . '" is used by the site itself. Try "' . $free . '".'
                : 'Another ' . $ownerType . ' already uses the address "' . $slug . '". Try "' . $free . '".',
            $reserved ? self::ERR_RESERVED : self::ERR_VALIDATION,
            array('field' => 'slug', 'suggest' => $free)
        );
    }

    /**
     * Save changes to something that is already public. They stay private until
     * someone who may publish applies them (see _publishEntity).
     *
     * @return void (emits JSON + exit)
     */
    private function _saveWorkingCopy($ownerType, $ownerId, $existing, $meta, $blocks, $uid)
    {
        $keep = array_intersect_key($existing, array('hero_media_id' => 1, 'noindex' => 1));
        if (!$this->CmsDraft->save($ownerType, $ownerId, array_merge($keep, $meta), $blocks, $uid)) {
            $this->_fail('Could not save your changes. Please try again.');
        }
        $this->_ok(array(
            $ownerType . '_id' => $ownerId,
            'status'           => (string)$existing['status'],
            'has_draft'        => true,
            'slug'             => $meta['slug'],
            'is_new'           => false,
            'version'          => $this->CmsDraft->token($ownerType, $ownerId),
            'saved_at'         => date('c'),
        ));
    }

    /**
     * Publish-or-schedule a page/post from a posted published_at. A future
     * timestamp schedules (status='scheduled', promoted to published on read once
     * due); a past/empty timestamp publishes immediately. Returns the resulting
     * status so the caller can echo it.
     *
     * The timestamp is passed IN rather than read from $_POST here: this is the
     * one piece of request state the publish path needs, and taking it as an
     * argument keeps the helper callable from anywhere (and testable) instead of
     * being silently coupled to a specific POST field name.
     *
     * @param string $kind    'page' | 'post'
     * @param int    $id
     * @param int    $uid     acting mundane_id
     * @param mixed  $rawWhen the raw published_at the client sent ('' = now)
     * @return string 'published' | 'scheduled'
     */
    private function _applyPublish($kind, $id, $uid, $rawWhen)
    {
        $model = ($kind === 'post') ? $this->CmsPost : $this->CmsPage;

        $rawWhen = trim((string)$rawWhen);
        $when = ($rawWhen !== '') ? strtotime($rawWhen) : false;

        if ($when !== false && $when > time()) {
            // The set_status wrapper now mirrors the lib's 4-param signature
            // and forwards published_at, so a future timestamp schedules correctly
            // (no more __call bypass to reach the 4-param SetStatus).
            $model->set_status((int)$id, 'scheduled', (int)$uid, date('Y-m-d H:i:s', $when));
            return 'scheduled';
        }
        $model->set_status((int)$id, 'published', (int)$uid);
        return 'published';
    }

    /* ------------------------------------------------------------------ *
     * page/post handler bodies
     *
     * The four lifecycle endpoints exist twice — once per owner kind — because
     * their ROUTE names and their response id keys are a client contract
     * ('page_id' vs 'post_id'; the editor JS reads them by name). Only the body
     * is shared, and only along the page/post axis: publish and unpublish stay
     * separate handlers (scheduling, a reload for the stamped published_at, and a
     * different response shape are not "the same code with a flag"), as do the
     * media variants (different capability, different lib, different failure
     * taxonomy — and purge is irreversible, so looking different is a feature).
     * ------------------------------------------------------------------ */

    /**
     * publish / publishpost: publish-or-schedule the posted id and echo the
     * resulting status + stored published_at.
     *
     * @param string $kind  'page' | 'post'
     * @param int    $uid
     * @param array  $scope the resolved, authorized request scope
     * @return void (emits JSON + exit)
     */
    private function _publishEntity($kind, $uid, $scope)
    {
        $kind   = $this->_ownerType($kind);
        $model  = ($kind === 'post') ? $this->CmsPost : $this->CmsPage;
        $getter = 'get_' . $kind;

        $id = (int)($_POST[$kind . '_id'] ?? 0);
        $this->_loadOwnedEntity($kind, $id, $scope);

        // Changes waiting in the working copy go live together with the page.
        $refused = (string)$this->CmsDraft->apply($kind, $id, $uid);
        if ($refused !== '') {
            $this->_fail($refused);
        }

        // A future published_at schedules instead of publishing now; the read
        // path promotes it to 'published' once that time passes.
        $status = $this->_applyPublish($kind, $id, $uid, $_POST['published_at'] ?? '');
        $this->CmsPage->MarkPublishedVersion($kind, $id);
        // Re-read: set_status stamps published_at, and the client renders it.
        // The STORED status is echoed rather than the one we asked for — a write
        // refused by a concurrent trash must not be reported as a status change
        // (the row falls back to the requested status only if the re-read failed).
        $row = $model->$getter($id);
        if (isset($row['status']) && (string)$row['status'] !== '') {
            $status = (string)$row['status'];
        }

        $this->_ok(array(
            $kind . '_id'  => $id,
            'status'       => $status,
            'published_at' => isset($row['published_at']) ? $row['published_at'] : null,
            'slug'         => (string)($row['slug'] ?? ''),
            'version'      => $this->CmsDraft->token($kind, $id),
        ));
    }

    /**
     * unpublish / unpublishpost: return the posted id to draft.
     *
     * @param string $kind  'page' | 'post'
     * @param int    $uid
     * @param array  $scope the resolved, authorized request scope
     * @return void (emits JSON + exit)
     */
    private function _unpublishEntity($kind, $uid, $scope)
    {
        $kind  = $this->_ownerType($kind);
        $model = ($kind === 'post') ? $this->CmsPost : $this->CmsPage;

        $id = (int)($_POST[$kind . '_id'] ?? 0);
        $this->_loadOwnedEntity($kind, $id, $scope);

        $model->set_status($id, 'draft', $uid);
        // Nothing is public now, so there is one version again. A refusal leaves
        // the working copy in place and the editor keeps showing it.
        $this->CmsDraft->apply($kind, $id, $uid);

        // Echo the STORED status (see _publishEntity): a write refused by a
        // concurrent trash must not be reported to the editor as a draft.
        $getter = 'get_' . $kind;
        $row = $model->$getter($id);
        $status = (isset($row['status']) && (string)$row['status'] !== '') ? (string)$row['status'] : 'draft';

        $this->_ok(array(
            $kind . '_id' => $id,
            'status'      => $status,
            'version'     => $this->CmsDraft->token($kind, $id),
        ));
    }

    /**
     * deletepage / deletepost: soft-delete (Trash) the posted id.
     * The is_system refusal is page-only — posts carry no such column.
     *
     * @param string $kind  'page' | 'post'
     * @param int    $uid
     * @param array  $scope the resolved, authorized request scope
     * @return void (emits JSON + exit)
     */
    private function _deleteEntity($kind, $uid, $scope)
    {
        $kind  = $this->_ownerType($kind);
        $model = ($kind === 'post') ? $this->CmsPost : $this->CmsPage;

        $id = (int)($_POST[$kind . '_id'] ?? 0);
        // Includes the IDOR guard: never delete content belonging to another scope.
        $row = $this->_loadOwnedEntity($kind, $id, $scope);
        if ($kind === 'page' && !empty($row['is_system'])) {
            $this->_fail('System pages cannot be deleted.', self::ERR_RESERVED);
        }

        $deleter = 'delete_' . $kind;
        $deleted = (bool)$model->$deleter($id, (string)$scope['type'], (int)$scope['id'], $uid);
        if (!$deleted) {
            $this->_fail('Could not delete the ' . $kind . '.');
        }

        // Soft-delete: the row is moved to Trash, recoverable via restore.
        $this->_ok(array($kind . '_id' => $id, 'deleted' => true, 'trashed' => true));
    }

    /**
     * restorepage / restorepost: bring the posted id back out of the Trash.
     * The scope IDOR guard is the LIB's here (RestorePage/RestorePost take the
     * caller's scope) because a trashed row is invisible to get_page/get_post.
     *
     * @param string $kind  'page' | 'post'
     * @param int    $uid
     * @param array  $scope the resolved, authorized request scope
     * @return void (emits JSON + exit)
     */
    private function _restoreEntity($kind, $uid, $scope)
    {
        $kind  = $this->_ownerType($kind);
        $model = ($kind === 'post') ? $this->CmsPost : $this->CmsPage;

        $id = (int)($_POST[$kind . '_id'] ?? 0);
        if ($id <= 0) {
            $this->_fail(ucfirst($kind) . ' not found.', self::ERR_NOT_FOUND);
        }

        $restore = 'Restore' . ucfirst($kind);
        $ok = (bool)$model->$restore($id, (string)$scope['type'], (int)$scope['id'], $uid);
        if (!$ok) {
            // A slug collision with a LIVE row is the one recoverable failure —
            // name it, so the officer knows to rename the other one first.
            if ($model->RestoreSlugConflict($id)) {
                $this->_fail(
                    'A live ' . $kind . ' already uses this address (slug). '
                    . 'Rename that ' . $kind . ', then restore this one.'
                );
            }
            $this->_fail('Could not restore the ' . $kind . ' (it may not be in the Trash).');
        }
        $this->_ok(array($kind . '_id' => $id, 'restored' => true));
    }

    /**
     * Load a page/post by id for a by-id mutation, or emit the JSON refusal and
     * exit: the id <= 0 / not-found check ("<Noun> not found.", status 4) followed
     * by the scope-ownership IDOR guard. Returns the row.
     *
     * This is the LOAD half only. The _begin()/_scope()/_require() preamble stays
     * spelled out in every endpoint deliberately — _begin() is where the CSRF
     * check lives, and its literal presence at the top of each handler is how a
     * reader (or reviewer) sees that CSRF is enforced without following a call.
     *
     * NOT used for media: those endpoints intentionally have no not-found branch
     * at all (a missing media id falls through to _requireOwned and is refused as
     * status 5, and mediaupdate's "Nothing to update" gate sits BETWEEN its id
     * check and its ownership check), so routing them through here would change
     * which error a client gets.
     *
     * @param string $kind  'page' | 'post'
     * @param mixed  $id    the posted owner id (raw)
     * @param array  $scope the resolved, authorized request scope
     * @return array the owner row
     */
    private function _loadOwnedEntity($kind, $id, $scope)
    {
        $kind = $this->_ownerType($kind);
        $id   = (int)$id;
        $row  = ($id > 0)
            ? (($kind === 'post') ? $this->CmsPost->get_post($id) : $this->CmsPage->get_page($id))
            : null;
        if ($id <= 0 || empty($row)) {
            $this->_fail(ucfirst($kind) . ' not found.', self::ERR_NOT_FOUND);
        }
        $this->_requireOwned($row, $scope);
        return $row;
    }

    /**
     * Load an editable page/post owner or emit a JSON error + exit. Enforces the
     * same gate as savepage/savepost: page.edit, OR page.edit_own on content the
     * user created, plus the scope-ownership IDOR guard. Returns the row.
     *
     * @param int    $uid
     * @param string $ownerType 'page' | 'post'
     * @param int    $ownerId
     * @param array  $scope
     * @return array the owner row
     */
    private function _requireOwnerEditable($uid, $ownerType, $ownerId, $scope)
    {
        $ownerType = $this->_ownerType($ownerType);
        $ownerId = (int)$ownerId;
        $label = ucfirst($ownerType);

        if ($ownerId <= 0) {
            $this->_fail($label . ' not found.', self::ERR_NOT_FOUND);
        }
        if (!$this->CmsAuth->cms_can($uid, 'page.edit', $scope)
            && !$this->CmsAuth->cms_can($uid, 'page.edit_own', $scope)
        ) {
            // Name the acceptable capabilities (either satisfies this gate).
            $this->_denyCapability(array('page.edit', 'page.edit_own'));
        }
        $row = ($ownerType === 'post')
            ? $this->CmsPost->get_post($ownerId)
            : $this->CmsPage->get_page($ownerId);
        if (empty($row)) {
            $this->_fail($label . ' not found.', self::ERR_NOT_FOUND);
        }
        $this->_requireOwned($row, $scope);
        if (!$this->CmsAuth->cms_can($uid, 'page.edit', $scope)
            && (int)($row['created_by'] ?? 0) !== $uid
        ) {
            $this->_fail('You can only edit content you created.', self::ERR_FORBIDDEN);
        }
        return $row;
    }
}
