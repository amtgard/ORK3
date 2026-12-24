<?php
/**
 * Cms_nav.tpl — CMS navigation manager (the 'marketing' menu).
 * PLAIN PHP (extract()+include), NEVER Smarty.
 *
 * Receives (from Controller_Cms::nav):
 *   $Menu        menu name ('marketing')
 *   $NavItems    flat list of items (incl. disabled) from CmsNav::ListItems:
 *                ['nav_id','label','link_type','href','target','enabled'(bool),
 *                 'parent_id'(int|null),'ordering','page_id','post_id','url',
 *                 'target_label']
 *   $PickerPages list of ['page_id','title','slug','status', ...]
 *   $PickerPosts list of ['post_id','title','slug','status', ...]
 *   $Caps        ['create','edit','publish','delete','media','nav','roles' => bool]
 *   $Message     (optional) flash/notice string
 *   UIR, HTTP_TEMPLATE (constants)
 */

$menu     = isset($Menu) ? (string)$Menu : 'marketing';
$navItems = isset($NavItems) && is_array($NavItems) ? $NavItems : array();
$pages    = isset($PickerPages) && is_array($PickerPages) ? $PickerPages : array();
$posts    = isset($PickerPosts) && is_array($PickerPosts) ? $PickerPosts : array();
$caps     = isset($Caps) && is_array($Caps) ? $Caps : array();
$message  = isset($Message) ? (string)$Message : '';

$canManage = !empty($caps['nav']);

$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

// Assemble the flat list into a top-level + children tree (one dropdown level).
$top = array();
$childrenByParent = array();
foreach ($navItems as $row) {
    $pid = isset($row['parent_id']) && $row['parent_id'] !== null ? (int)$row['parent_id'] : 0;
    if ($pid === 0) {
        $top[] = $row;
    } else {
        if (!isset($childrenByParent[$pid])) {
            $childrenByParent[$pid] = array();
        }
        $childrenByParent[$pid][] = $row;
    }
}

// Renderer for one item row (top-level or child).
$renderItem = function ($item, $isChild) use ($h, $canManage) {
    $navId    = (int)($item['nav_id'] ?? 0);
    $label    = (string)($item['label'] ?? '');
    $linkType = (string)($item['link_type'] ?? 'page');
    $href     = (string)($item['href'] ?? '#');
    $enabled  = !empty($item['enabled']);
    $tlabel   = (string)($item['target_label'] ?? '');
    // Same words the Add/Edit dialog uses for these choices — "Route" was the
    // developer's name for it, and no park officer has ever called a menu entry
    // that.
    $linkTypeLabel = array(
        'page' => 'Site page', 'post' => 'Blog post', 'url' => 'External link', 'dynamic' => 'ORK app page',
    );
    $ltl = isset($linkTypeLabel[$linkType]) ? $linkTypeLabel[$linkType] : ucfirst($linkType);
    $linkTypeIcon = array(
        'url' => 'fa-globe', 'page' => 'fa-file', 'post' => 'fa-newspaper', 'dynamic' => 'fa-route',
    );
    $lti = isset($linkTypeIcon[$linkType]) ? $linkTypeIcon[$linkType] : 'fa-link';
    // The middle column repeated the label on most rows ("About" → "About")
    // and differed on exactly the rows worth noticing ("Join" → "Join Now",
    // "Find a Chapter" → "Atlas"). Repeating it taught an author to stop reading
    // the column, which is where the differences were hiding. Show it only when
    // it actually says something the label does not. (A bare "#" never does.)
    $showTarget = ($tlabel !== '' && $tlabel !== '#' && strcasecmp(trim($tlabel), trim($label)) !== 0);
    // Every row tool names the ACTION and the ITEM it acts on: five identical
    // grey glyphs are a guessing game otherwise.
    $named = $label !== '' ? $label : '(untitled)';
    ?>
    <div class="cms-block-card<?= $enabled ? '' : ' cms-block-disabled' ?> cms-nav-item"
         data-nav-id="<?= $navId ?>"
         data-child="<?= $isChild ? 1 : 0 ?>"
         data-label="<?= $h($label) ?>"
         data-link-type="<?= $h($linkType) ?>"
         data-page-id="<?= (int)($item['page_id'] ?? 0) ?>"
         data-post-id="<?= (int)($item['post_id'] ?? 0) ?>"
         data-url="<?= $h((string)($item['url'] ?? '')) ?>"
         data-enabled="<?= $enabled ? 1 : 0 ?>"
         data-parent-id="<?= isset($item['parent_id']) && $item['parent_id'] !== null ? (int)$item['parent_id'] : 0 ?>">
        <div class="cms-block-head">
            <div class="cms-block-type">
                <i class="fas <?= $h($lti) ?> cms-nav-typeicon" aria-hidden="true" data-tip="<?= $h($ltl) ?>"></i>
                <span class="cms-nav-label"><?= $h($label !== '' ? $label : '(untitled)') ?></span>
            </div>
            <span class="cms-block-summary cms-nav-target"<?= $showTarget ? '' : ' hidden' ?>>
                <i class="fas fa-arrow-right cms-nav-target-arrow" aria-hidden="true"></i><span class="cms-nav-target-text"><?= $h($tlabel) ?></span>
            </span>
            <span class="ork-badge cms-badge cms-badge-draft cms-nav-hidden"<?= $enabled ? ' hidden' : '' ?>>Hidden</span>
            <?php if ($canManage): ?>
            <div class="cms-block-tools">
                <button type="button" class="cms-icon-btn" data-act="up" data-tip="Move “<?= $h($named) ?>” up" aria-label="Move “<?= $h($named) ?>” up"><i class="fas fa-arrow-up" aria-hidden="true"></i></button>
                <button type="button" class="cms-icon-btn" data-act="down" data-tip="Move “<?= $h($named) ?>” down" aria-label="Move “<?= $h($named) ?>” down"><i class="fas fa-arrow-down" aria-hidden="true"></i></button>
                    <?php /* The third glyph was fa-level-down-alt — a corner arrow that
                            reads as "indent", "reply", or "move into", and is the one
                            tool on this row nobody could name. It adds a drop-down entry
                            underneath this one; fa-sitemap says hierarchy, and the tip
                            says the rest. */ ?>
                    <button type="button" class="cms-icon-btn" data-act="addchild"<?= $isChild ? ' hidden' : '' ?> data-tip="Add a drop-down sub-item under “<?= $h($named) ?>”" aria-label="Add a drop-down sub-item under “<?= $h($named) ?>”"><i class="fas fa-sitemap" aria-hidden="true"></i></button>
                <button type="button" class="cms-icon-btn" data-act="edit" data-tip="Edit “<?= $h($named) ?>”" aria-label="Edit “<?= $h($named) ?>”"><i class="fas fa-pen" aria-hidden="true"></i></button>
                <button type="button" class="cms-icon-btn cms-icon-danger" data-act="delete" data-tip="Delete “<?= $h($named) ?>”" aria-label="Delete “<?= $h($named) ?>”"><i class="fas fa-trash" aria-hidden="true"></i></button>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
};
?>

<?php // Navigation-manager styling (.cms-nav-*) lives in the shared, cacheable
      // cms-admin.css (section "Navigation manager"), loaded once by
      // cms/_shell_top.tpl below — no per-render inline block. ?>

<?php
/* ---- CMS shell setup (persistent rail + masthead) ---- */
$cmsActive  = 'nav';
$cmsTitle   = 'Menu';
$cmsSub     = 'The menu at the top of your site';
$cmsActions = $canManage
    ? '<span class="cms-muted" id="cmsNavPending" role="status"></span>'
        . '<button type="button" class="cms-btn cms-btn-ghost" id="cmsNavDiscard" hidden>Discard changes</button>'
        . '<button type="button" class="cms-btn" id="cmsNavAddBtn"><i class="fas fa-plus" aria-hidden="true"></i> Add item</button>'
        . '<button type="button" class="cms-btn cms-btn-primary" id="cmsNavApply" disabled>Save menu</button>'
    : '';
include __DIR__ . '/cms/_shell_top.tpl';
?>

    <?php if ($message !== ''): ?>
        <div class="cms-notice"><?= $h($message) ?></div>
    <?php endif; ?>

    <p class="cms-muted cms-nav-intro">Add, move and rename as much as you like. Visitors see the new menu when you choose Save menu.</p>

    <div id="cmsNavTree">
            <?php foreach ($top as $item):
                $tid = (int)($item['nav_id'] ?? 0);
                $kids = isset($childrenByParent[$tid]) ? $childrenByParent[$tid] : array();
            ?>
                <div class="cms-nav-group" data-group-id="<?= $tid ?>">
                    <?php $renderItem($item, false); ?>
                    <div class="cms-nav-children" data-children-of="<?= $tid ?>">
                        <?php foreach ($kids as $kid): ?>
                            <?php $renderItem($kid, true); ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
    </div>
    <p class="cms-empty-line" id="cmsNavEmpty"<?= $top ? ' hidden' : '' ?>>Nothing is in the menu yet.</p>
    <?php if ($canManage): ?>
    <template id="cmsNavItemTpl"><?php $renderItem(array('label' => 'New'), false); ?></template>
    <?php endif; ?>

<?php include __DIR__ . '/cms/_shell_bottom.tpl'; ?>

<?php /* ---- Edit / Add item modal ---- */ ?>
<?php if ($canManage): ?>
<div class="cms-modal-overlay" id="cmsNavModal">
    <div class="cms-modal cms-modal-sm" role="dialog" aria-modal="true" aria-label="Menu item">
        <div class="cms-modal-head">
            <h3 id="cmsNavModalTitle">Add menu item</h3>
            <button type="button" class="cms-modal-close" data-close-modal>&times;</button>
        </div>
        <div class="cms-modal-body">
            <div class="cms-field">
                <label class="cms-label" for="cmsNavFieldLabel">Label</label>
                <input type="text" class="cms-input" id="cmsNavFieldLabel" maxlength="160" placeholder="e.g. About">
            </div>

            <div class="cms-field">
                <label class="cms-label" for="cmsNavFieldType">What it opens</label>
                <select class="cms-select" id="cmsNavFieldType">
                    <option value="page">A page on this site</option>
                    <option value="post">A news post</option>
                    <option value="url">Another website</option>
                    <option value="dynamic">A page of the ORK (advanced)</option>
                </select>
            </div>

            <div class="cms-field cms-nav-picker" data-picker="page">
                <label class="cms-label" for="cmsNavFieldPage">Page</label>
                <select class="cms-select" id="cmsNavFieldPage">
                    <option value="0">— Select a page —</option>
                    <?php foreach ($pages as $pg):
                        $pgId = (int)($pg['page_id'] ?? 0);
                        $pgT  = (string)($pg['title'] ?? '(untitled)');
                        $pgS  = (string)($pg['slug'] ?? '');
                        $pgStat = (string)($pg['status'] ?? '');
                    ?>
                        <option value="<?= $pgId ?>"><?= $h($pgT) ?><?= $pgS !== '' ? ' (/' . $h($pgS) . ')' : '' ?><?= $pgStat === 'draft' ? ' — draft' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="cms-field cms-nav-picker" data-picker="post">
                <label class="cms-label" for="cmsNavFieldPost">Post</label>
                <select class="cms-select" id="cmsNavFieldPost">
                    <option value="0">— Select a post —</option>
                    <?php foreach ($posts as $po):
                        $poId = (int)($po['post_id'] ?? 0);
                        $poT  = (string)($po['title'] ?? '(untitled)');
                        $poS  = (string)($po['slug'] ?? '');
                        $poStat = (string)($po['status'] ?? '');
                    ?>
                        <option value="<?= $poId ?>"><?= $h($poT) ?><?= $poS !== '' ? ' (/' . $h($poS) . ')' : '' ?><?= $poStat === 'draft' ? ' — draft' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="cms-field cms-nav-picker" data-picker="url">
                <label class="cms-label" for="cmsNavFieldUrl">Address</label>
                <input type="text" class="cms-input" id="cmsNavFieldUrl" maxlength="512" placeholder="https://example.com">
                <div class="cms-help">Links to other websites open in a new tab.</div>
            </div>

            <div class="cms-field cms-nav-picker" data-picker="dynamic">
                <label class="cms-label" for="cmsNavFieldRoute">ORK app page</label>
                <input type="text" class="cms-input" id="cmsNavFieldRoute" maxlength="512" placeholder="e.g. Directory/index">
                <div class="cms-help">For example <code>Directory/index</code>.</div>
            </div>

            <div class="cms-field">
                <label class="cms-label" for="cmsNavFieldParentSel">Under</label>
                <select class="cms-select" id="cmsNavFieldParentSel">
                    <option value="0">— Top level —</option>
                </select>
                <div class="cms-help">Items under another item appear in its drop-down.</div>
            </div>

            <div class="cms-field" style="display:flex;align-items:center;gap:10px;">
                <label class="cms-switch">
                    <input type="checkbox" id="cmsNavFieldEnabled" checked>
                    <span class="cms-slider"></span>
                </label>
                <span class="cms-label" style="margin:0;">Visible in the menu</span>
            </div>
        </div>
        <div class="cms-modal-foot">
            <button type="button" class="cms-btn cms-btn-ghost" data-close-modal>Cancel</button>
            <button type="button" class="cms-btn cms-btn-primary" id="cmsNavSave">Done</button>
        </div>
    </div>
</div>

<?php endif; ?>

<div class="cms-toast" id="cmsToast" role="status" aria-live="polite" aria-atomic="true"></div>

<?php if ($canManage): ?>
<script>
(function () {
    'use strict';
    /* Nothing here is sent until "Save menu": the rows on screen ARE the menu
       being drafted, each carrying its own data-* values, and are posted whole. */
    var toast = CmsAdmin.toast;
    var tree  = document.getElementById('cmsNavTree');
    var modal = document.getElementById('cmsNavModal');
    var apply = document.getElementById('cmsNavApply');
    var ICONS = { url: 'fa-globe', page: 'fa-file', post: 'fa-newspaper', dynamic: 'fa-route' };
    var deleted = [];
    var newRefs = 0;
    var editing = null;      // the row being edited; null while adding
    var dirty = false, saving = false;

    function byId(id) { return document.getElementById('cmsNavField' + id); }
    var fLabel = byId('Label'), fType = byId('Type'), fPage = byId('Page'), fPost = byId('Post'),
        fUrl = byId('Url'), fRoute = byId('Route'), fUnder = byId('ParentSel'), fEnabled = byId('Enabled');

    function get(card, key) { return card.getAttribute('data-' + key) || ''; }
    function childrenOf(card) { return card.closest('.cms-nav-group').querySelector('.cms-nav-children'); }
    function isChild(card) { return get(card, 'child') === '1'; }
    function topCards() {
        return Array.prototype.map.call(tree.querySelectorAll(':scope > .cms-nav-group'), function (g) { return g.querySelector('.cms-nav-item'); });
    }

    function changed() {
        dirty = true;
        apply.disabled = false;
        document.getElementById('cmsNavDiscard').hidden = false;
        document.getElementById('cmsNavPending').textContent = 'Not saved yet';
        refresh();
    }

    /* The first item cannot go up nor the last down, and each button names its row. */
    function refresh() {
        document.getElementById('cmsNavEmpty').hidden = !!topCards().length;
        [topCards()].concat(Array.prototype.map.call(tree.querySelectorAll('.cms-nav-children'), function (box) {
            return Array.prototype.slice.call(box.children);
        })).forEach(function (cards) {
            cards.forEach(function (card, i) {
                card.querySelector('[data-act="up"]').disabled = i === 0;
                card.querySelector('[data-act="down"]').disabled = i === cards.length - 1;
            });
        });
    }

    function paint(card, opensText) {
        var label = get(card, 'label');
        var on = get(card, 'enabled') === '1';
        card.classList.toggle('cms-block-disabled', !on);
        card.querySelector('.cms-nav-label').textContent = label;
        card.querySelector('.cms-nav-hidden').hidden = on;
        card.querySelector('.cms-nav-typeicon').className = 'fas ' + ICONS[get(card, 'link-type')] + ' cms-nav-typeicon';
        card.querySelector('.cms-nav-target-text').textContent = opensText;
        card.querySelector('.cms-nav-target').hidden = !opensText || opensText.toLowerCase() === label.toLowerCase();
        card.querySelector('[data-act="addchild"]').hidden = isChild(card);
        var says = { up: 'Move “' + label + '” up', down: 'Move “' + label + '” down', addchild: 'Add an item under “' + label + '”',
            edit: 'Edit “' + label + '”', 'delete': 'Remove “' + label + '”' };
        card.querySelectorAll('[data-act]').forEach(function (b) {
            b.setAttribute('aria-label', says[b.getAttribute('data-act')]);
            b.setAttribute('data-tip', says[b.getAttribute('data-act')]);
        });
    }

    /* Put a row where it belongs, at the end of that level. */
    function place(card, under) {
        var old = card.closest('.cms-nav-group');
        if (under) {
            card.setAttribute('data-child', '1');
            childrenOf(under).appendChild(card);
            if (old && !old.querySelector('.cms-nav-item')) { old.remove(); }
            return;
        }
        card.setAttribute('data-child', '0');
        var group = document.createElement('div');
        group.className = 'cms-nav-group';
        var kids = document.createElement('div');
        kids.className = 'cms-nav-children';
        group.appendChild(card);
        group.appendChild(kids);
        tree.appendChild(group);
    }

    function syncPickers() {
        document.querySelectorAll('.cms-nav-picker').forEach(function (el) {
            el.style.display = el.getAttribute('data-picker') === fType.value ? '' : 'none';
        });
    }
    fType.addEventListener('change', syncPickers);
    // Most items are called what the page is called.
    [fPage, fPost].forEach(function (sel) {
        sel.addEventListener('change', function () {
            if (!fLabel.value.trim() && sel.value !== '0') { fLabel.value = opens(sel); }
        });
    });
    function opens(sel) {
        return sel.selectedIndex > 0 ? sel.options[sel.selectedIndex].text.replace(/ — draft$/, '').replace(/ \(\/[^()]*\)$/, '') : '';
    }

    function openForm(card, under) {
        editing = card;
        var tops = topCards();
        var hasKids = card && !isChild(card) && childrenOf(card).children.length > 0;
        fUnder.length = 1;
        tops.forEach(function (top, i) {
            if (top !== card) { fUnder.add(new Option(get(top, 'label'), String(i + 1))); }
        });
        // One level of drop-down is all there is.
        fUnder.disabled = !!hasKids;
        var parent = under || (card && isChild(card) ? card.closest('.cms-nav-group').querySelector('.cms-nav-item') : null);
        fUnder.value = parent ? String(tops.indexOf(parent) + 1) : '0';
        fLabel.value = card ? get(card, 'label') : '';
        fType.value = card ? get(card, 'link-type') : 'page';
        fPage.value = card ? get(card, 'page-id') : '0';
        fPost.value = card ? get(card, 'post-id') : '0';
        fUrl.value = card && fType.value === 'url' ? get(card, 'url') : '';
        fRoute.value = card && fType.value === 'dynamic' ? get(card, 'url') : '';
        fEnabled.checked = !card || get(card, 'enabled') === '1';
        syncPickers();
        document.getElementById('cmsNavModalTitle').textContent = card ? 'Edit menu item' : 'Add menu item';
        CmsAdmin.modal.open(modal);
        fLabel.focus();
    }
    document.getElementById('cmsNavAddBtn').addEventListener('click', function () { openForm(null, null); });

    document.getElementById('cmsNavSave').addEventListener('click', function () {
        var type = fType.value;
        var picker = { page: fPage, post: fPost, url: fUrl, dynamic: fRoute }[type];
        var target = picker.value.trim();
        if (!fLabel.value.trim()) { toast('Give this item a label.', 'error'); fLabel.focus(); return; }
        if (!target || target === '0') { toast('Choose where it goes.', 'error'); picker.focus(); return; }
        var under = fUnder.value === '0' ? null : topCards()[parseInt(fUnder.value, 10) - 1];
        var card = editing;
        if (!card) {
            card = document.getElementById('cmsNavItemTpl').content.querySelector('.cms-nav-item').cloneNode(true);
            card.setAttribute('data-ref', 'new' + (++newRefs));
        }
        var was = editing && isChild(card) ? card.closest('.cms-nav-group').querySelector('.cms-nav-item') : null;
        card.setAttribute('data-label', fLabel.value.trim());
        card.setAttribute('data-link-type', type);
        card.setAttribute('data-page-id', type === 'page' ? target : '0');
        card.setAttribute('data-post-id', type === 'post' ? target : '0');
        card.setAttribute('data-url', type === 'url' || type === 'dynamic' ? target : '');
        card.setAttribute('data-enabled', fEnabled.checked ? '1' : '0');
        if (!editing || was !== under) { place(card, under); }
        paint(card, type === 'page' || type === 'post' ? opens(picker) : target);
        CmsAdmin.modal.close(modal);
        changed();
    });

    tree.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-act]');
        if (!btn) { return; }
        var act = btn.getAttribute('data-act');
        var card = btn.closest('.cms-nav-item');
        if (act === 'edit') { openForm(card, null); return; }
        if (act === 'addchild') { openForm(null, card); return; }
        var unit = isChild(card) ? card : card.closest('.cms-nav-group');
        if (act === 'delete') {
            var gone = isChild(card) ? [card] : Array.prototype.slice.call(unit.querySelectorAll('.cms-nav-item'));
            gone.forEach(function (c) { if (get(c, 'nav-id') !== '0') { deleted.push(parseInt(get(c, 'nav-id'), 10)); } });
            unit.remove();
            changed();
            document.getElementById('cmsNavAddBtn').focus();
            return;
        }
        var other = act === 'up' ? unit.previousElementSibling : unit.nextElementSibling;
        if (!other) { return; }
        unit.parentNode.insertBefore(act === 'up' ? unit : other, act === 'up' ? other : unit);
        changed();
        (btn.disabled ? card.querySelector('[data-act="' + (act === 'up' ? 'down' : 'up') + '"]') : btn).focus();
    });

    function ref(card) { return get(card, 'ref') || get(card, 'nav-id'); }
    function collect() {
        var out = [];
        topCards().forEach(function (top) {
            [top].concat(Array.prototype.slice.call(childrenOf(top).children)).forEach(function (card) {
                out.push({
                    nav_id: parseInt(get(card, 'nav-id'), 10) || 0, ref: ref(card), parent_ref: card === top ? '' : ref(top),
                    label: get(card, 'label'), link_type: get(card, 'link-type'), page_id: get(card, 'page-id'),
                    post_id: get(card, 'post-id'), url: get(card, 'url'), enabled: get(card, 'enabled') === '1' ? 1 : 0
                });
            });
        });
        return out;
    }
    apply.addEventListener('click', function () {
        apply.disabled = true;
        CmsAdmin.post('savenav', { items: JSON.stringify(collect()), deleted: JSON.stringify(deleted) }).then(function (res) {
            if (!res || !res.ok) { apply.disabled = false; toast((res && res.error) || 'The menu was not saved.', 'error'); return; }
            saving = true;
            window.location.reload();
        }).catch(function () { apply.disabled = false; toast('The menu was not saved. Check your connection and try again.', 'error'); });
    });
    document.getElementById('cmsNavDiscard').addEventListener('click', function () { saving = true; window.location.reload(); });
    window.addEventListener('beforeunload', function (e) { if (dirty && !saving) { e.preventDefault(); e.returnValue = ''; } });

    refresh();
})();
</script>
<?php endif; ?>
