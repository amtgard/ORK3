<?php
/**
 * Cms_quickpost.tpl — a short news post or a one-line notice, made to be used
 * from a phone. PLAIN PHP, never Smarty.
 *
 * Receives (Controller_Cms::quickpost): $Notice ['body','ends_at'] or null, $Caps.
 */
$caps   = isset($Caps) && is_array($Caps) ? $Caps : array();
$scopeQ = isset($CmsScopeQuery) ? (string)$CmsScopeQuery : '';
$canPublish = !empty($caps['publish']);
$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$cmsActive  = 'posts';
$cmsTitle   = 'Quick update';
$cmsSub     = 'Tell people something';
$cmsActions = '';
include __DIR__ . '/cms/_shell_top.tpl';
?>
<div class="cms-quickpost">
    <section class="cms-dash-block">
        <h3 class="cms-dash-section-title">Post an update</h3>
        <div class="cms-field">
            <label class="cms-label" for="cmsQpText">What’s happening?</label>
            <textarea class="cms-textarea" id="cmsQpText" maxlength="5000"></textarea>
        </div>
        <div class="cms-field">
            <button type="button" class="cms-btn" id="cmsQpPhotoBtn"><i class="fas fa-camera" aria-hidden="true"></i> Add a photo</button>
            <input type="file" id="cmsQpPhoto" accept="image/*" hidden>
            <img class="cms-quickpost-photo" id="cmsQpPreview" alt="" hidden>
        </div>
        <div class="cms-field" id="cmsQpAltField" hidden>
            <label class="cms-label" for="cmsQpAlt">What does the photo show?</label>
            <input type="text" class="cms-input" id="cmsQpAlt" maxlength="250">
            <div class="cms-help">Read aloud to people who cannot see it.</div>
        </div>
        <div class="cms-field">
            <label class="cms-label" for="cmsQpTitle">Headline (optional)</label>
            <input type="text" class="cms-input" id="cmsQpTitle" maxlength="120" placeholder="Your first sentence is used if this is empty">
        </div>
        <?php if ($canPublish): ?>
        <div class="cms-field">
            <label class="cms-label" for="cmsQpWhen">Post it later (optional, your local time)</label>
            <input type="datetime-local" class="cms-input" id="cmsQpWhen">
        </div>
        <?php endif; ?>
        <?php if ($canPublish): ?>
            <button type="button" class="cms-btn cms-btn-primary" data-qp="publish">Post now</button>
        <?php endif; ?>
        <button type="button" class="cms-btn" data-qp="draft">Save as a draft</button>
        <button type="button" class="cms-btn cms-btn-ghost" data-qp="more">More options</button>
    </section>

    <?php if ($canPublish): ?>
    <section class="cms-dash-block" id="notice">
        <h3 class="cms-dash-section-title">Put up a notice</h3>
        <p class="cms-muted">One line across the top of every page, for things like a cancelled park day. It shows as soon as you save it.</p>
        <div class="cms-field">
            <label class="cms-label" for="cmsNoticeText">Notice</label>
            <input type="text" class="cms-input" id="cmsNoticeText" maxlength="160" value="<?= $h($Notice['body'] ?? '') ?>" placeholder="e.g. No park day this Sunday: the field is flooded">
            <?php if (!empty($Notice)): ?>
                <div class="cms-help">Showing now, <?= !empty($Notice['ends_at']) ? 'until ' . $h($cmsFmtDate($Notice['ends_at'])) : 'until you take it down' ?>.</div>
            <?php endif; ?>
        </div>
        <div class="cms-field">
            <label class="cms-label" for="cmsNoticeDays">Take it down</label>
            <select class="cms-select" id="cmsNoticeDays">
                <option value="1">After one day</option>
                <option value="7" selected>After a week</option>
                <option value="30">After a month</option>
                <option value="0">When I remove it</option>
            </select>
        </div>
        <button type="button" class="cms-btn cms-btn-primary" id="cmsNoticeSave">Show the notice</button>
        <?php if (!empty($Notice)): ?>
            <button type="button" class="cms-btn" id="cmsNoticeClear">Take it down now</button>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/cms/_shell_bottom.tpl'; ?>
<div class="cms-toast" id="cmsToast" role="status" aria-live="polite" aria-atomic="true"></div>
<script>
(function () {
    'use strict';
    var post = CmsAdmin.post, toast = CmsAdmin.toast;
    var SCOPE = <?= json_encode($scopeQ, JSON_HEX_TAG) ?>;
    function el(id) { return document.getElementById(id); }
    var buttons = document.querySelectorAll('[data-qp]');
    var photo = null, postId = 0, version = '', dirty = false;

    el('cmsQpText').addEventListener('input', function () { dirty = true; });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    function go(url) { dirty = false; window.location.href = url; }

    el('cmsQpPhotoBtn').addEventListener('click', function () { el('cmsQpPhoto').click(); });
    el('cmsQpPhoto').addEventListener('change', function () {
        var file = this.files[0];
        if (!file) { return; }
        if (file.size > 5 * 1024 * 1024) { toast('That photo is larger than 5 MB.', 'error'); this.value = ''; return; }
        var reader = new FileReader();
        reader.onload = function () {
            photo = { data: reader.result, filename: file.name, id: 0 };
            el('cmsQpPreview').src = reader.result;
            el('cmsQpPreview').hidden = false;
            el('cmsQpAltField').hidden = false;
            el('cmsQpPhotoBtn').lastChild.nodeValue = ' Change the photo';
            dirty = true;
        };
        reader.readAsDataURL(file);
    });

    function must(res) {
        if (!res || !res.ok) { throw new Error((res && res.error) || 'That did not work. Please try again.'); }
        return res;
    }
    // The first sentence, cut at a word when it runs long.
    function headline(text) {
        var first = text.split(/\n|(?<=[.!?])\s/)[0].trim().replace(/\.$/, '');
        return first.length <= 80 ? first : first.slice(0, 80).replace(/\s+\S*$/, '') + '…';
    }
    function save() {
        var text = el('cmsQpText').value.trim();
        if (!text) { el('cmsQpText').focus(); return Promise.reject(new Error('Write something first.')); }
        var first = !photo || photo.id ? Promise.resolve() :
            post('mediaupload', { data: photo.data, filename: photo.filename, alt: el('cmsQpAlt').value.trim() })
                .then(function (res) { photo.id = must(res).media.media_id; });
        return first.then(function () {
            var html = text.split(/\n\s*\n/).map(function (p) { return '<p>' + CmsAdmin.esc(p.trim()).replace(/\n/g, '<br>') + '</p>'; }).join('');
            return post('savepost', {
                post_id: postId, base_version: version, slug: '', tags: '',
                title: el('cmsQpTitle').value.trim() || headline(text),
                excerpt: text.replace(/\s+/g, ' ').slice(0, 200),
                hero_media_id: photo ? photo.id : 0,
                blocks: JSON.stringify([{ type: 'rich_text', enabled: true, source: 'authored', fields: { body: html } }])
            });
        }).then(function (res) {
            postId = must(res).post_id;
            version = res.version || '';
        });
    }
    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var act = btn.getAttribute('data-qp');
            var when = act === 'publish' ? el('cmsQpWhen').value : '';
            if (when) {
                when = new Date(when);
                if (isNaN(when) || when <= new Date()) { toast('Pick a date and time in the future.', 'error'); return; }
                when = when.toISOString();
            }
            buttons.forEach(function (b) { b.disabled = true; });
            save().then(function () {
                if (act === 'more') { go(window.CMS_UIR + 'Cms/editpost/' + postId + SCOPE); return null; }
                if (act === 'draft') { go(window.CMS_UIR + 'Cms/posts' + SCOPE); return null; }
                return post('publishpost', when ? { post_id: postId, published_at: when } : { post_id: postId })
                    .then(function (res) { must(res); go(window.CMS_UIR + 'Cms/posts' + SCOPE); });
            }).catch(function (e) {
                buttons.forEach(function (b) { b.disabled = false; });
                toast(e.message, 'error');
            });
        });
    });

    var noticeSave = el('cmsNoticeSave');
    function notice(body) {
        noticeSave.disabled = true;
        post('savenotice', { body: body, days: el('cmsNoticeDays').value }).then(function (res) {
            must(res);
            window.location.reload();
        }).catch(function (e) { noticeSave.disabled = false; toast(e.message, 'error'); });
    }
    if (noticeSave) {
        noticeSave.addEventListener('click', function () {
            var body = el('cmsNoticeText').value.trim();
            if (!body) { toast('Write the notice first.', 'error'); el('cmsNoticeText').focus(); return; }
            notice(body);
        });
    }
    if (el('cmsNoticeClear')) { el('cmsNoticeClear').addEventListener('click', function () { notice(''); }); }
})();
</script>
