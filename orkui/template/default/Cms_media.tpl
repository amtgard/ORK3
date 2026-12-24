<?php
/**
 * Cms_media.tpl — CMS media library.
 * PLAIN PHP (extract()+include), NEVER Smarty. Use <?php ?>/<?= ?> only.
 *
 * Receives (from Controller_Cms::media):
 *   $Media    list of media-refs: ['media_id','src','thumb','alt','filename','created_at','uploaded_by', ...]
 *   $Search   current search string
 *   $Caps     ['create','edit','publish','delete','media','media_manage','nav','roles' => bool]
 *   $ViewerId the current user's mundane_id, for the ownership test below
 *   UIR, HTTP_TEMPLATE (constants)
 *
 * Upload mirrors the block-editor media picker: FileReader → base64 data URI →
 * CmsAjax/mediaupload (the same endpoint the picker uses).
 *
 * TWO-TIER MEDIA RIGHTS. $Caps['media'] is LIBRARY ACCESS — it is true for a
 * Contributor holding media.upload, who may add files and remove their OWN.
 * $Caps['media_manage'] is the editor-tier right to act on ANYONE's upload.
 * Destructive and metadata controls therefore render per CARD, off $mayControl()
 * below, not off one page-wide flag. This is presentation only: the server
 * re-checks every write in CmsAjax::_requireMediaControl(), so a hand-forged
 * request gains nothing by the buttons being present.
 */

$media  = isset($Media) && is_array($Media) ? $Media : array();
$caps   = isset($Caps) && is_array($Caps) ? $Caps : array();
$search = isset($Search) ? (string)$Search : '';
$canManageMedia = !empty($caps['media_manage']);
$viewerId = isset($ViewerId) ? (int)$ViewerId : 0;

/**
 * May the viewer act on THIS media row (delete it, inspect its usage)?
 * A manager may act on anything; an uploader only on rows they uploaded. A row
 * with no recorded uploader is owned by nobody and stays manage-only, matching
 * the server's fail-closed rule.
 */
$mayControl = function ($m) use ($canManageMedia, $viewerId) {
    if ($canManageMedia) {
        return true;
    }
    $owner = isset($m['uploaded_by']) ? (int)$m['uploaded_by'] : 0;
    return $owner > 0 && $viewerId > 0 && $owner === $viewerId;
};

$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
?>

<?php // Media-page styling (.cms-media-card-*/.cms-media-bulkbar) lives in the
      // shared, cacheable cms-admin.css (section "Media library page"), loaded
      // once by cms/_shell_top.tpl below — no per-render inline block. ?>

<script>
// Swap a broken media thumbnail for the placeholder. Defined up front
// (before the grid) so the name exists by the time any <img> onerror fires. Sized
// via the .cms-media-card-thumb.cms-empty-thumb rule so the fallback keeps the tile
// footprint and never overlaps the bulk-select checkbox or the caption.
//
// The behaviour itself now lives in CmsAdmin.thumbFallback (script/cms-admin.js),
// shared with the block editor's image fields. This stays as the onerror= entry
// point; CmsAdmin is loaded by _shell_top.tpl below, which is in place long
// before an image can finish failing.
window.cmsMediaThumbFallback = function (img) {
    if (window.CmsAdmin && CmsAdmin.thumbFallback) {
        CmsAdmin.thumbFallback(img, 'cms-media-card-thumb', {
            tip: 'This file is missing from storage — it will be broken on the public site too.'
        });
    }
};
</script>

<?php
/* ---- CMS shell setup (persistent rail + masthead) ---- */
$cmsActive  = 'media';
$cmsTitle   = 'Photos and files';
$cmsSub     = 'Pictures and PDFs used across your pages';
$cmsActions = !empty($caps['media'])
    ? '<button type="button" class="cms-btn cms-btn-primary" id="cmsMediaUploadBtn"><i class="fas fa-cloud-upload-alt"></i> Upload</button>'
    : '';
include __DIR__ . '/cms/_shell_top.tpl';
?>

    <div class="cms-filters">
        <input type="text" class="cms-input" id="cmsMediaSearch" placeholder="Search media…" aria-label="Search media" value="<?= $h($search) ?>">
        <button type="button" class="cms-btn cms-btn-sm" id="cmsMediaSearchBtn"><i class="fas fa-search"></i> Search</button>
    </div>

    <?php if (!empty($caps['media'])): ?>
        <div class="cms-media-bulkbar" id="cmsMediaBulkBar" role="region" aria-label="Bulk actions">
            <span class="cms-media-bulkbar-count" id="cmsMediaBulkCount">0 selected</span>
            <button type="button" class="cms-btn cms-btn-sm cms-btn-danger" id="cmsMediaBulkDelete"><i class="fas fa-trash-alt"></i> Delete selected</button>
            <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost" id="cmsMediaBulkClear">Clear selection</button>
        </div>
    <?php endif; ?>

    <div id="cmsMediaArea">
        <?php if (empty($media)): ?>
            <div class="cms-empty">
                <div class="cms-empty-icon"><i class="fas fa-images"></i></div>
                <div class="cms-empty-copy">
                    <?= $search !== '' ? 'Nothing matched your search.' : 'Nothing here yet. Upload your first photo or PDF below.' ?>
                </div>
            </div>
        <?php else: ?>
            <div class="cms-media-page-grid">
                <?php foreach ($media as $m):
                    $mid   = (int)($m['media_id'] ?? 0);
                    $thumb = (string)($m['thumb'] ?? ($m['src'] ?? ''));
                    $alt   = (string)($m['alt'] ?? '');
                    $title = (string)($m['title'] ?? '');
                    $fn    = (string)($m['filename'] ?? ('#' . $mid));
                    $full  = (string)($m['src'] ?? $thumb);
                ?>
                    <?php $mine = $mayControl($m); ?>
                    <div class="cms-media-card" data-media-id="<?= $mid ?>">
                        <?php if ($mine): ?>
                            <label class="cms-media-card-sel"><input type="checkbox" class="cms-media-check" data-media-id="<?= $mid ?>" aria-label="Select <?= $h($fn) ?>"></label>
                        <?php endif; ?>
                        <?php $isPdf = ($m['mime'] ?? '') === 'application/pdf'; ?>
                        <?php if ($isPdf): ?>
                            <div class="cms-media-card-thumb cms-empty-thumb"><i class="fas fa-file-pdf" aria-hidden="true"></i></div>
                        <?php else: ?>
                            <img class="cms-media-card-thumb" src="<?= $h($thumb) ?>" alt="<?= $h($alt) ?>" loading="lazy" onerror="cmsMediaThumbFallback(this)">
                        <?php endif; ?>
                        <div class="cms-media-card-body" data-media-id="<?= $mid ?>">
                            <div class="cms-media-card-name" data-tip="<?= $h($fn) ?>"><?= $h($fn) ?></div>
                            <?php if ($title !== ''): ?>
                                <div class="cms-media-card-title"><?= $h($title) ?></div>
                            <?php endif; ?>
                            <?php if ($alt !== ''): ?>
                                <div class="cms-media-card-alt"><?= $h($alt) ?></div>
                            <?php elseif (!$isPdf): ?>
                                <div class="cms-media-card-alt cms-media-noalt">No description</div>
                            <?php endif; ?>
                            <div class="cms-media-card-usage" data-media-id="<?= $mid ?>"></div>
                            <?php if ($mine): ?>
                                <?php /* The picture IS the card. "Where used" is the one thing that
                                        makes deleting safe, so it stays visible; everything else —
                                        Delete included — rides in the hover/focus-within cluster so the
                                        grid never reads as a wall of destructive actions. Same shape as
                                        the Pages list. */ ?>
                                <div class="cms-media-card-actions">
                                    <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost cms-media-usage" data-tip="See where this image is used"><i class="fas fa-link"></i> Where used</button>
                                    <div class="cms-media-card-reveal">
                                        <?php // Renaming / retitling is the MANAGE tier (CmsAjax::mediaupdate
                                              // still gates on media.manage); an uploader gets removal of their
                                              // own file, not library curation. ?>
                                        <?php if ($canManageMedia): ?>
                                            <button type="button" class="cms-btn cms-btn-sm cms-media-edit" data-tip="Rename, describe"><i class="fas fa-pen"></i> Edit</button>
                                        <?php endif; ?>
                                        <div class="cms-overflow">
                                            <button type="button" class="cms-overflow-btn" data-overflow-toggle
                                                    aria-haspopup="true" aria-expanded="false"
                                                    data-tip="More actions" aria-label="More actions for <?= $h($fn) ?>">
                                                <i class="fas fa-ellipsis-h" aria-hidden="true"></i>
                                            </button>
                                            <div class="cms-overflow-menu" role="menu">
                                                <a class="cms-overflow-item" role="menuitem" href="<?= $h($full) ?>" target="_blank" rel="noopener noreferrer"><i class="fas fa-expand"></i> Open full size</a>
                                                <div class="cms-overflow-sep"></div>
                                                <button type="button" class="cms-overflow-item cms-overflow-danger cms-media-delete" role="menuitem"><i class="fas fa-trash-alt"></i> Delete</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($caps['media'])): ?>
        <label class="cms-upload-drop cms-upload-drop-slim" id="cmsUploadDrop">
            <i class="fas fa-cloud-upload-alt" style="font-size:18px;"></i>
            <div style="margin-top:4px;">Click or drop photos or PDFs here (JPG, PNG, GIF, WebP or PDF, up to 5 MB each)</div>
            <input type="file" id="cmsUploadInput" accept="image/jpeg,image/png,image/gif,image/webp,application/pdf" multiple>
        </label>
        <?php /* Alt text is authored at upload time (kept OUT of the drop <label> so a
                click on the field never re-opens the file picker). */ ?>
        <div class="cms-upload-meta" style="margin-top:10px;max-width:520px;">
            <div class="cms-field" style="margin-bottom:6px;">
                <label class="cms-label" for="cmsUploadAlt">Describe the photo</label>
                <input type="text" class="cms-input" id="cmsUploadAlt" placeholder="A fighter in a blue tabard blocking a sword blow">
            </div>
            <label class="cms-check-inline"><input type="checkbox" id="cmsUploadDecorative"> Decoration only (no description needed)</label>
            <div class="cms-help">Read aloud to people who cannot see the photo. Uploading several at once? Leave this empty and describe each one afterwards.</div>
        </div>
    <?php endif; ?>

    <?php if ($canManageMedia): ?>
    <?php /* ---- Trash: soft-deleted media, restorable or purgeable. Lazy-loaded
            on open via CmsAjax/listtrashedmedia; Restore = restoremedia, Purge =
            purgemedia (permanent, confirmed).
            MANAGE TIER ONLY: listtrashedmedia / restoremedia / purgemedia all
            gate on media.manage, and the Trash mixes every author's deletions,
            so showing it to an uploader would advertise a panel that 403s. Their
            own delete still works — it just moves the file out of their sight. ---- */ ?>
    <div class="cms-trash-section" style="margin-top:26px;">
        <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost" id="cmsMediaTrashToggle" aria-expanded="false" aria-controls="cmsMediaTrashPanel">
            <i class="fas fa-trash-alt"></i> Trash <span class="cms-muted" id="cmsMediaTrashCount"></span>
        </button>
        <div id="cmsMediaTrashPanel" hidden style="margin-top:12px;">
            <div id="cmsMediaTrashArea"></div>
        </div>
    </div>
    <?php endif; ?>

<?php include __DIR__ . '/cms/_shell_bottom.tpl'; ?>

<?php include __DIR__ . '/cms/_confirm_modal.tpl'; ?>

<div class="cms-toast" id="cmsToast" role="status" aria-live="polite" aria-atomic="true"></div>

<script>
(function () {
    'use strict';
    var UIR = window.CMS_UIR;
    var AJAX = UIR + 'CmsAjax/';

    /* ---- HTML escape (shared: CmsAdmin.esc) ---- */
    var esc = CmsAdmin.esc;

    /* ---- toast (shared: CmsAdmin.toast) ---- */
    var toast = CmsAdmin.toast;

    /* ---- POST helper (shared: CmsAdmin.post — CSRF header + scope) ---- */
    var post = CmsAdmin.post;

    /* ---- confirm / info dialog (shared: CmsAdmin.confirm, markup in
       cms/_confirm_modal.tpl). Title, body, an optional detail region and the
       primary button are set per call; omitting onOk makes it info-only with a
       single "Close" button. Used by the active-media delete flow, the "still in
       use" block message, and the Trash purge. ---- */
    var showConfirm = CmsAdmin.confirm;
    var hideModal   = CmsAdmin.confirmClose;

    /* ---- bulk selection state (media_id string → true) ---- */
    var selected = Object.create(null);

    var area = document.getElementById('cmsMediaArea');
    var searchEl = document.getElementById('cmsMediaSearch');
    // Library access (upload tier) vs. the editor-tier right to act on anyone's
    // upload. mayControl(m) mirrors the PHP $mayControl closure and the server's
    // CmsAjax::_requireMediaControl — all three must agree.
    var canEditMedia   = <?= !empty($caps['media']) ? 'true' : 'false' ?>;
    var canManageMedia = <?= !empty($caps['media_manage']) ? 'true' : 'false' ?>;
    var VIEWER_ID      = <?= (int)$viewerId ?>;
    function mayControl(m) {
        if (canManageMedia) { return true; }
        var owner = parseInt(m && m.uploaded_by, 10) || 0;
        return owner > 0 && VIEWER_ID > 0 && owner === VIEWER_ID;
    }

    function isPdf(m) { return (m && m.mime) === 'application/pdf'; }

    // Shared card body markup — name + optional title + alt line + a where-used
    // line + (when permitted) the always-visible "Where used" plus the
    // hover/focus-revealed Edit + (⋯) cluster that holds Delete. Used by the
    // JS re-render path; the initial PHP render carries the SAME structure so the
    // delegated handlers work on first paint too.
    function cardBodyHtml(m) {
        var mid = m.media_id || '';
        var fn = m.filename || ('#' + mid);
        var alt = m.alt || '';
        var title = m.title || '';
        var full = m.src || m.thumb || '';
        return '<div class="cms-media-card-body" data-media-id="' + esc(mid) + '">' +
            '<div class="cms-media-card-name" data-tip="' + esc(fn) + '">' + esc(fn) + '</div>' +
            (title ? '<div class="cms-media-card-title">' + esc(title) + '</div>' : '') +
            (alt
                ? '<div class="cms-media-card-alt">' + esc(alt) + '</div>'
                : (isPdf(m) ? '' : '<div class="cms-media-card-alt cms-media-noalt">No description</div>')) +
            '<div class="cms-media-card-usage" data-media-id="' + esc(mid) + '"></div>' +
            (mayControl(m)
                ? '<div class="cms-media-card-actions">' +
                    '<button type="button" class="cms-btn cms-btn-sm cms-btn-ghost cms-media-usage" data-tip="See where this image is used"><i class="fas fa-link"></i> Where used</button>' +
                    '<div class="cms-media-card-reveal">' +
                      (canManageMedia ? '<button type="button" class="cms-btn cms-btn-sm cms-media-edit" data-tip="Rename, describe"><i class="fas fa-pen"></i> Edit</button>' : '') +
                      '<div class="cms-overflow">' +
                        '<button type="button" class="cms-overflow-btn" data-overflow-toggle aria-haspopup="true" aria-expanded="false" data-tip="More actions" aria-label="More actions for ' + esc(fn) + '">' +
                          '<i class="fas fa-ellipsis-h" aria-hidden="true"></i>' +
                        '</button>' +
                        '<div class="cms-overflow-menu" role="menu">' +
                          '<a class="cms-overflow-item" role="menuitem" href="' + esc(full) + '" target="_blank" rel="noopener noreferrer"><i class="fas fa-expand"></i> Open full size</a>' +
                          '<div class="cms-overflow-sep"></div>' +
                          '<button type="button" class="cms-overflow-item cms-overflow-danger cms-media-delete" role="menuitem"><i class="fas fa-trash-alt"></i> Delete</button>' +
                        '</div>' +
                      '</div>' +
                    '</div>' +
                  '</div>'
                : '') +
            '</div>';
    }

    function renderGrid(items) {
        selected = Object.create(null); // a fresh list clears any prior selection
        updateBulkBar();
        if (!items || !items.length) {
            var q = (searchEl && searchEl.value.trim()) || '';
            area.innerHTML = '<div class="cms-empty"><div class="cms-empty-icon"><i class="fas fa-images"></i></div>' +
                '<div class="cms-empty-copy">' +
                (q ? 'Nothing matched your search.' : 'Nothing here yet. Upload your first photo or PDF below.') +
                '</div></div>';
            return;
        }
        var grid = document.createElement('div');
        grid.className = 'cms-media-page-grid';
        items.forEach(function (m) {
            var alt = m.alt || '';
            var mid = m.media_id || '';
            var card = document.createElement('div');
            card.className = 'cms-media-card';
            card.setAttribute('data-media-id', mid);
            card.innerHTML =
                (mayControl(m)
                    ? '<label class="cms-media-card-sel"><input type="checkbox" class="cms-media-check" data-media-id="' + esc(mid) + '" aria-label="Select ' + esc(m.filename || ('#' + mid)) + '"></label>'
                    : '') +
                (isPdf(m)
                    ? '<div class="cms-media-card-thumb cms-empty-thumb"><i class="fas fa-file-pdf" aria-hidden="true"></i></div>'
                    : '<img class="cms-media-card-thumb" src="' + esc(m.thumb || m.src) + '" alt="' + esc(alt) + '" loading="lazy" onerror="cmsMediaThumbFallback(this)">') +
                cardBodyHtml(m);
            grid.appendChild(card);
        });
        area.innerHTML = '';
        area.appendChild(grid);
    }

    /* ---- Trash invalidation hook (set by the Trash IIFE below) so a delete that
       moves an item to Trash refreshes the Trash panel/count. ---- */
    var trashInvalidate = null;
    function invalidateTrash() { if (typeof trashInvalidate === 'function') { trashInvalidate(); } }

    /* ---- bulk-select bar ---- */
    var bulkBar   = document.getElementById('cmsMediaBulkBar');
    var bulkCount = document.getElementById('cmsMediaBulkCount');
    function selectedIds() { return Object.keys(selected); }
    function updateBulkBar() {
        if (!bulkBar) { return; }
        var n = selectedIds().length;
        if (bulkCount) { bulkCount.textContent = n + ' selected'; }
        bulkBar.classList.toggle('cms-show', n > 0);
    }
    function clearSelection() {
        selected = Object.create(null);
        area.querySelectorAll('.cms-media-check').forEach(function (cb) { cb.checked = false; });
        area.querySelectorAll('.cms-media-card.cms-media-selected').forEach(function (c) { c.classList.remove('cms-media-selected'); });
        updateBulkBar();
    }

    // media_id is always a server int — keep only digits for a safe attr selector.
    function idSel(mid) { return String(mid).replace(/[^0-9]/g, ''); }

    function removeActiveCard(mid) {
        delete selected[mid];
        var card = area.querySelector('.cms-media-card[data-media-id="' + idSel(mid) + '"]');
        if (card && card.parentNode) { card.parentNode.removeChild(card); }
        if (!area.querySelector('.cms-media-card')) {
            var q = (searchEl && searchEl.value.trim()) || '';
            area.innerHTML = '<div class="cms-empty"><div class="cms-empty-icon"><i class="fas fa-images"></i></div>' +
                '<div class="cms-empty-copy">' +
                (q ? 'Nothing matched your search.' : 'Nothing here yet. Upload your first photo or PDF below.') +
                '</div></div>';
        }
        updateBulkBar();
    }

    /* ---- where-used helpers (CmsAjax/mediausage → CmsMedia::ReferenceUsage) ---- */
    function fetchUsage(mid) {
        var url = AJAX + 'mediausage' + '&' + new URLSearchParams({ media_id: mid }).toString()
            + (window.CMS_SCOPE ? '&scope=' + encodeURIComponent(window.CMS_SCOPE) : '');
        return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
    }
    function usageParts(u) {
        var parts = [];
        function pl(n, one, many) { if (n) { parts.push(n + ' ' + (n === 1 ? one : many)); } }
        pl(u.pages || 0, 'page', 'pages');
        pl(u.posts || 0, 'post', 'posts');
        pl(u.logos || 0, 'site logo', 'site logos');
        pl(u.blocks || 0, 'content block', 'content blocks');
        return parts;
    }
    function usageSummary(u) {
        if (!u || !u.total) { return 'Not used anywhere — safe to delete.'; }
        return 'Used in ' + u.total + ' place' + (u.total === 1 ? '' : 's') + ': ' + usageParts(u).join(', ') + '.';
    }
    function usageListHtml(u) {
        var parts = usageParts(u);
        if (!parts.length) { return ''; }
        return '<ul class="cms-usage-list"><li>' + parts.map(esc).join('</li><li>') + '</li></ul>';
    }

    /* ---- Card-action overflow menu (⋯) — shared: CmsAdmin.installOverflowMenus,
       the same controller the Pages list uses, so the two surfaces behave
       identically (fixed positioning, Esc to close, close on scroll/resize). ---- */
    CmsAdmin.installOverflowMenus();

    // Choosing an item from a card's ⋯ menu should dismiss the menu — the shared
    // controller deliberately leaves a click INSIDE the menu alone (so a menu can
    // host a control), and every item here either navigates or opens a modal.
    function closeOwningOverflow(el) {
        var wrap = el.closest('.cms-overflow');
        if (!wrap) { return; }
        wrap.classList.remove('cms-open');
        var t = wrap.querySelector('[data-overflow-toggle]');
        if (t) { t.setAttribute('aria-expanded', 'false'); }
    }

    /* ---- delegated card actions: Edit / Where used / Delete + checkbox ---- */
    area.addEventListener('click', function (e) {
        var editBtn = e.target.closest('.cms-media-edit');
        if (editBtn) {
            var eBody = editBtn.closest('.cms-media-card-body');
            if (eBody && !eBody.querySelector('.cms-media-edit-form')) { openEditForm(eBody); }
            return;
        }
        var usageBtn = e.target.closest('.cms-media-usage');
        if (usageBtn) {
            var uBody = usageBtn.closest('.cms-media-card-body');
            if (uBody) { showCardUsage(uBody, usageBtn); }
            return;
        }
        var delBtn = e.target.closest('.cms-media-delete');
        if (delBtn) {
            closeOwningOverflow(delBtn);
            var dBody = delBtn.closest('.cms-media-card-body');
            if (dBody) { startDelete(dBody, delBtn); }
            return;
        }
        var fullBtn = e.target.closest('.cms-overflow-menu a[role="menuitem"]');
        if (fullBtn) { closeOwningOverflow(fullBtn); }
    });

    area.addEventListener('change', function (e) {
        var cb = e.target.closest('.cms-media-check');
        if (!cb) { return; }
        var mid = cb.getAttribute('data-media-id');
        var card = cb.closest('.cms-media-card');
        if (cb.checked) { selected[mid] = true; if (card) { card.classList.add('cms-media-selected'); } }
        else { delete selected[mid]; if (card) { card.classList.remove('cms-media-selected'); } }
        updateBulkBar();
    });

    /* ---- inline edit form: rename + alt + title (persists via mediaupdate). ---- */
    function openEditForm(body) {
        var mediaId = body.getAttribute('data-media-id');
        var nameLine  = body.querySelector('.cms-media-card-name');
        var titleLine = body.querySelector('.cms-media-card-title');
        var altLine   = body.querySelector('.cms-media-card-alt');
        var actions   = body.querySelector('.cms-media-card-actions');
        var curName  = nameLine ? nameLine.textContent : '';
        var curTitle = titleLine ? titleLine.textContent : '';
        var curAlt   = (altLine && !altLine.classList.contains('cms-media-noalt')) ? altLine.textContent : '';
        if (actions) { actions.style.display = 'none'; }

        var form = document.createElement('div');
        form.className = 'cms-media-edit-form';
        function field(labelText, value, placeholder) {
            var wrap = document.createElement('div');
            var lab = document.createElement('label');
            lab.className = 'cms-label'; lab.textContent = labelText;
            var inp = document.createElement('input');
            inp.type = 'text'; inp.className = 'cms-input'; inp.value = value; inp.placeholder = placeholder || '';
            wrap.appendChild(lab); wrap.appendChild(inp);
            form.appendChild(wrap);
            return inp;
        }
        var nameInp  = field('Filename', curName, 'image-name');
        var titleInp = field('Title (optional)', curTitle, 'A short caption / title');
        var altInp   = field('Description', curAlt, 'Describe this image (leave blank if decorative)');

        var row = document.createElement('div');
        row.style.cssText = 'display:flex;gap:6px;margin-top:2px;';
        var saveB = document.createElement('button');
        saveB.type = 'button'; saveB.className = 'cms-btn cms-btn-sm cms-btn-primary'; saveB.textContent = 'Save';
        var cancelB = document.createElement('button');
        cancelB.type = 'button'; cancelB.className = 'cms-btn cms-btn-sm cms-btn-ghost'; cancelB.textContent = 'Cancel';
        row.appendChild(saveB); row.appendChild(cancelB);
        form.appendChild(row);
        body.appendChild(form);
        nameInp.focus();

        function close() {
            form.remove();
            if (actions) { actions.style.display = ''; }
        }
        cancelB.addEventListener('click', close);
        form.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') { close(); }
            else if (ev.key === 'Enter') { ev.preventDefault(); saveB.click(); }
        });
        saveB.addEventListener('click', function () {
            saveB.disabled = true;
            post('mediaupdate', {
                media_id: mediaId,
                filename: nameInp.value.trim(),
                title: titleInp.value.trim(),
                alt: altInp.value.trim()
            }).then(function (res) {
                saveB.disabled = false;
                if (!res || !res.ok) { toast((res && res.error) || 'Could not save changes.', 'error'); return; }
                var newName = (res.filename != null) ? res.filename : nameInp.value.trim();
                var newTitle = (res.title != null) ? res.title : titleInp.value.trim();
                var newAlt = (res.alt != null) ? res.alt : altInp.value.trim();
                if (nameLine && newName) { nameLine.textContent = newName; nameLine.setAttribute('data-tip', newName); }
                if (altLine) {
                    altLine.textContent = newAlt || 'No description';
                    altLine.className = newAlt ? 'cms-media-card-alt' : 'cms-media-card-alt cms-media-noalt';
                }
                // Title line: create/update/remove to match the saved value.
                if (newTitle) {
                    if (!titleLine) {
                        titleLine = document.createElement('div');
                        titleLine.className = 'cms-media-card-title';
                        if (nameLine && nameLine.nextSibling) { body.insertBefore(titleLine, nameLine.nextSibling); }
                        else { body.appendChild(titleLine); }
                    }
                    titleLine.textContent = newTitle;
                } else if (titleLine) {
                    titleLine.remove(); titleLine = null;
                }
                var img = body.parentNode ? body.parentNode.querySelector('.cms-media-card-thumb') : null;
                if (img) { img.alt = newAlt; }
                toast('Changes saved.', 'ok');
                close();
            }).catch(function () { saveB.disabled = false; toast('Network error.', 'error'); });
        });
    }

    /* ---- per-card "Where used" — fetch usage and show it inline on the card. ---- */
    function showCardUsage(body, btn) {
        var mediaId = body.getAttribute('data-media-id');
        var line = body.querySelector('.cms-media-card-usage');
        if (!line) { return; }
        btn.disabled = true;
        line.textContent = 'Checking…'; line.className = 'cms-media-card-usage';
        fetchUsage(mediaId).then(function (res) {
            btn.disabled = false;
            if (!res || !res.ok) { line.textContent = (res && res.error) || 'Could not check usage.'; return; }
            var u = res.usage || {};
            line.textContent = usageSummary(u);
            line.className = 'cms-media-card-usage' + (u.total ? ' cms-media-inuse' : '');
        }).catch(function () { btn.disabled = false; line.textContent = 'Network error.'; });
    }

    /* ---- single delete: check usage first, then confirm (Trash) or block. ---- */
    function startDelete(body, btn) {
        var mediaId = body.getAttribute('data-media-id');
        var nameLine = body.querySelector('.cms-media-card-name');
        var fn = nameLine ? nameLine.textContent : ('#' + mediaId);
        btn.disabled = true;
        fetchUsage(mediaId).then(function (res) {
            btn.disabled = false;
            if (!res || !res.ok) { toast((res && res.error) || 'Could not check usage.', 'error'); return; }
            var u = res.usage || {};
            if (u.total > 0) {
                // In use — deletion is refused server-side; explain, don't offer OK.
                showConfirm({
                    title: 'Still in use',
                    message: '“' + fn + '” is used in ' + u.total + ' place' + (u.total === 1 ? '' : 's')
                        + '. Remove it from the following before deleting it:',
                    extraHtml: usageListHtml(u)
                });
                return;
            }
            showConfirm({
                title: 'Move to Trash?',
                message: '“' + fn + '” will be moved to the Trash. You can restore it later.',
                okLabel: 'Move to Trash',
                onOk: function () {
                    CmsAdmin.confirmBusy(true);
                    post('mediadelete', { media_id: mediaId }).then(function (dr) {
                        hideModal();
                        if (!dr || !dr.ok) { toast((dr && dr.error) || 'Delete failed.', 'error'); return; }
                        removeActiveCard(mediaId);
                        toast('Moved to Trash.', 'ok');
                        invalidateTrash();
                    }).catch(function () { hideModal(); toast('Network error.', 'error'); });
                }
            });
        }).catch(function () { btn.disabled = false; toast('Network error.', 'error'); });
    }

    /* ---- bulk delete (selected cards → Trash; in-use are skipped server-side). ---- */
    var bulkDeleteBtn = document.getElementById('cmsMediaBulkDelete');
    var bulkClearBtn  = document.getElementById('cmsMediaBulkClear');
    if (bulkClearBtn) { bulkClearBtn.addEventListener('click', clearSelection); }
    if (bulkDeleteBtn) {
        bulkDeleteBtn.addEventListener('click', function () {
            var ids = selectedIds();
            if (!ids.length) { return; }
            showConfirm({
                title: 'Move ' + ids.length + ' image' + (ids.length === 1 ? '' : 's') + ' to Trash?',
                message: 'Selected images will be moved to the Trash. Any that are still in use will be skipped. '
                    + 'You can restore anything from the Trash.',
                okLabel: 'Move to Trash',
                onOk: function () {
                    CmsAdmin.confirmBusy(true);
                    post('mediabulkdelete', { media_ids: JSON.stringify(ids) }).then(function (res) {
                        hideModal();
                        if (!res || !res.ok) { toast((res && res.error) || 'Bulk delete failed.', 'error'); return; }
                        (res.deleted || []).forEach(function (mid) { removeActiveCard(mid); });
                        var msg = (res.deleted_count || 0) + ' moved to Trash';
                        if (res.in_use_count) { msg += ', ' + res.in_use_count + ' skipped (in use)'; }
                        if (res.failed_count) { msg += ', ' + res.failed_count + ' could not be deleted'; }
                        toast(msg, (res.in_use_count || res.failed_count) ? 'error' : 'ok');
                        clearSelection();
                        invalidateTrash();
                    }).catch(function () { hideModal(); toast('Network error.', 'error'); });
                }
            });
        });
    }

    function loadMedia(q) {
        area.innerHTML = '<div class="cms-empty"><div class="cms-empty-copy"><span class="cms-spin"></span> Loading…</div></div>';
        var url = AJAX + 'medialist' + (q ? '&' + new URLSearchParams({ q: q }).toString() : '')
            + (window.CMS_SCOPE ? '&scope=' + encodeURIComponent(window.CMS_SCOPE) : '');
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.ok) {
                    clearSelection(); // the cards are going away — don't leave a stale bulk selection armed
                    area.innerHTML = '<div class="cms-empty"><div class="cms-empty-copy">' +
                        esc((res && res.error) || 'Could not load media.') + '</div></div>';
                    return;
                }
                renderGrid(res.media || []);
            })
            .catch(function () {
                clearSelection(); // the cards are going away — don't leave a stale bulk selection armed
                area.innerHTML = '<div class="cms-empty"><div class="cms-empty-copy">Network error.</div></div>';
            });
    }

    var uploadAlt = document.getElementById('cmsUploadAlt');
    var uploadDecorative = document.getElementById('cmsUploadDecorative');

    // A "decorative" tick INTENTIONALLY uploads an empty alt (assistive tech
    // skips the image) — an explicit choice, distinct from forgetting to describe it.
    function uploadAltValue() {
        if (uploadDecorative && uploadDecorative.checked) { return ''; }
        return uploadAlt ? uploadAlt.value.trim() : '';
    }
    function resetUploadMeta() {
        if (uploadAlt) { uploadAlt.value = ''; uploadAlt.disabled = false; }
        if (uploadDecorative) { uploadDecorative.checked = false; }
    }

    /* ---- Upload (mirrors the block-editor picker) ---- */
    function doUpload(file) {
        if (!file) { return; }
        if (file.size > 5 * 1024 * 1024) { toast(file.name + ' is larger than 5 MB.', 'error'); return; }
        var alt = uploadAltValue();
        var reader = new FileReader();
        reader.onerror = function () { toast('Could not read file.', 'error'); };
        reader.onload = function () {
            toast('Uploading…');
            post('mediaupload', { data: reader.result, filename: file.name, alt: alt }).then(function (res) {
                if (!res || !res.ok) { toast((res && res.error) || 'Upload failed.', 'error'); return; }
                toast(file.name + ' uploaded.', 'ok');
                resetUploadMeta();
                loadMedia((searchEl && searchEl.value.trim()) || '');
            }).catch(function () { toast('Network error.', 'error'); });
        };
        reader.readAsDataURL(file);
    }

    var uploadInput = document.getElementById('cmsUploadInput');
    var uploadDrop = document.getElementById('cmsUploadDrop');
    var uploadBtn = document.getElementById('cmsMediaUploadBtn');

    // A decorative image needs no description — grey the alt field to teach why.
    if (uploadDecorative && uploadAlt) {
        uploadDecorative.addEventListener('change', function () {
            uploadAlt.disabled = uploadDecorative.checked;
            if (uploadDecorative.checked) { uploadAlt.value = ''; }
        });
    }

    if (uploadInput) {
        uploadInput.addEventListener('change', function () { Array.prototype.forEach.call(uploadInput.files, doUpload); uploadInput.value = ''; });
    }
    if (uploadBtn && uploadInput) {
        uploadBtn.addEventListener('click', function () { uploadInput.click(); });
    }
    if (uploadDrop) {
        ['dragenter', 'dragover'].forEach(function (ev) {
            uploadDrop.addEventListener(ev, function (e) { e.preventDefault(); uploadDrop.classList.add('cms-drag-active'); });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
            uploadDrop.addEventListener(ev, function (e) { e.preventDefault(); uploadDrop.classList.remove('cms-drag-active'); });
        });
        uploadDrop.addEventListener('drop', function (e) {
            if (e.dataTransfer) { Array.prototype.forEach.call(e.dataTransfer.files, doUpload); }
        });
    }

    /* ---- Search (live, client-side fetch) ---- */
    var searchBtn = document.getElementById('cmsMediaSearchBtn');
    if (searchBtn && searchEl) {
        searchBtn.addEventListener('click', function () { loadMedia(searchEl.value.trim()); });
        searchEl.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); loadMedia(searchEl.value.trim()); }
        });
    }

    /* ====================================================================
     * Trash panel — lazy-load soft-deleted media; Restore or Purge.
     * Reads via CmsAjax/listtrashedmedia (GET); Restore = restoremedia,
     * Purge = purgemedia (permanent, confirmed via modal — no native confirm).
     * Manage tier only, matching the panel's own gate above.
     * ==================================================================== */
    <?php if ($canManageMedia): ?>
    (function () {
        var toggle  = document.getElementById('cmsMediaTrashToggle');
        var panel   = document.getElementById('cmsMediaTrashPanel');
        var trArea  = document.getElementById('cmsMediaTrashArea');
        var countEl = document.getElementById('cmsMediaTrashCount');
        if (!toggle || !panel || !trArea) { return; }
        var loaded = false;

        // showConfirm/hideModal are the outer scope's aliases for the shared
        // CmsAdmin dialog — reused here rather than a second modal controller.

        var emptyHtml = '<div class="cms-empty"><div class="cms-empty-icon"><i class="fas fa-trash-alt"></i></div><div class="cms-empty-copy">The Trash is empty.</div></div>';

        function render(items) {
            if (countEl) { countEl.textContent = items.length ? '(' + items.length + ')' : ''; }
            if (!items.length) { trArea.innerHTML = emptyHtml; return; }
            var grid = document.createElement('div');
            grid.className = 'cms-media-page-grid';
            items.forEach(function (m) {
                var alt = m.alt || '';
                var fn = m.filename || ('#' + (m.media_id || ''));
                var card = document.createElement('div');
                card.className = 'cms-media-card';
                card.setAttribute('data-trash-media-id', m.media_id || '');
                card.innerHTML =
                    (isPdf(m)
                    ? '<div class="cms-media-card-thumb cms-empty-thumb"><i class="fas fa-file-pdf" aria-hidden="true"></i></div>'
                    : '<img class="cms-media-card-thumb" src="' + esc(m.thumb || m.src) + '" alt="' + esc(alt) + '" loading="lazy" onerror="cmsMediaThumbFallback(this)">') +
                    '<div class="cms-media-card-body">' +
                        '<div class="cms-media-card-name" data-tip="' + esc(fn) + '">' + esc(fn) + '</div>' +
                        '<div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;">' +
                            '<button type="button" class="cms-btn cms-btn-sm cms-btn-primary cms-trash-restore" data-media-id="' + esc(m.media_id || '') + '"><i class="fas fa-trash-restore"></i> Restore</button>' +
                            '<button type="button" class="cms-btn cms-btn-sm cms-btn-danger cms-trash-purge" data-media-id="' + esc(m.media_id || '') + '" data-filename="' + esc(fn) + '"><i class="fas fa-times"></i> Purge</button>' +
                        '</div>' +
                    '</div>';
                grid.appendChild(card);
            });
            trArea.innerHTML = '';
            trArea.appendChild(grid);
        }

        function load() {
            trArea.innerHTML = '<div class="cms-empty"><div class="cms-empty-copy"><span class="cms-spin"></span> Loading…</div></div>';
            var url = AJAX + 'listtrashedmedia' + (window.CMS_SCOPE ? '&scope=' + encodeURIComponent(window.CMS_SCOPE) : '');
            fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (!res || !res.ok) {
                        trArea.innerHTML = '<div class="cms-empty"><div class="cms-empty-copy">' +
                            esc((res && res.error) || 'Could not load the Trash.') + '</div></div>';
                        return;
                    }
                    loaded = true;
                    render(res.media || []);
                })
                .catch(function () {
                    trArea.innerHTML = '<div class="cms-empty"><div class="cms-empty-copy">Network error.</div></div>';
                });
        }

        toggle.addEventListener('click', function () {
            if (panel.hasAttribute('hidden')) {
                panel.removeAttribute('hidden');
                toggle.setAttribute('aria-expanded', 'true');
                if (!loaded) { load(); }
            } else {
                panel.setAttribute('hidden', '');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });

        // Hook the outer-scope delete flows: after an item is moved to Trash, the
        // cached Trash view is stale — reload it if open, else force a reload on
        // next open (and light up the count).
        trashInvalidate = function () {
            loaded = false;
            if (!panel.hasAttribute('hidden')) { load(); }
        };

        function removeCard(mid) {
            var card = trArea.querySelector('[data-trash-media-id="' + mid + '"]');
            if (card && card.parentNode) { card.parentNode.removeChild(card); }
            var remaining = trArea.querySelectorAll('[data-trash-media-id]').length;
            if (countEl) { countEl.textContent = remaining ? '(' + remaining + ')' : ''; }
            if (!remaining) { trArea.innerHTML = emptyHtml; }
        }

        trArea.addEventListener('click', function (e) {
            var restoreBtn = e.target.closest('.cms-trash-restore');
            if (restoreBtn) {
                var rid = restoreBtn.getAttribute('data-media-id');
                restoreBtn.disabled = true;
                post('restoremedia', { media_id: rid }).then(function (res) {
                    if (!res || !res.ok) { restoreBtn.disabled = false; toast((res && res.error) || 'Restore failed.', 'error'); return; }
                    toast('Media restored.', 'ok');
                    removeCard(rid);
                    // Refresh the main library so the restored image reappears.
                    loadMedia((searchEl && searchEl.value.trim()) || '');
                }).catch(function () { restoreBtn.disabled = false; toast('Network error.', 'error'); });
                return;
            }
            var purgeBtn = e.target.closest('.cms-trash-purge');
            if (purgeBtn) {
                var pid = purgeBtn.getAttribute('data-media-id');
                var pfn = purgeBtn.getAttribute('data-filename') || 'this image';
                showConfirm({
                    title: 'Permanently delete?',
                    message: 'Permanently delete “' + pfn + '”? This removes the file for good and cannot be undone.',
                    okLabel: 'Delete permanently',
                    onOk: function () {
                        CmsAdmin.confirmBusy(true);
                        post('purgemedia', { media_id: pid }).then(function (res) {
                            hideModal();
                            if (!res || !res.ok) { toast((res && res.error) || 'Purge failed.', 'error'); return; }
                            toast('Media permanently deleted.', 'ok');
                            removeCard(pid);
                        }).catch(function () { hideModal(); toast('Network error.', 'error'); });
                    }
                });
                return;
            }
        });
    })();
    <?php endif; ?>
})();
</script>
