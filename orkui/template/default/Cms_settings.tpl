<?php
/**
 * Cms_settings.tpl — Site details: name, address, home page, taking the site
 * offline, old addresses and the download.
 * PLAIN PHP (extract()+include), NEVER Smarty. Use <?php ?>/<?= ?> only.
 *
 * Receives (from Controller_Cms::settings):
 *   $CmsSite        array  the org's site row (kingdom/park only)
 *   $SiteBlocked, $SiteBlockedReason   this org level is not switched on
 *   $CanPublishSite bool   may change the address, publish, manage old addresses
 *   $PickerPages    array  this site's pages, for the choosers
 *   $Redirects      list   CmsPage::ListRedirects()
 *   $ShowOrkPolicy, $IsOrkAdmin, $KingdomSitesEnabled, $ParkSitesEnabled,
 *   $ShowAllowParkSites, $AllowParkSites   which org levels may have sites
 */
$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$scopeLabel = (string)($CmsScopeLabel ?? '');
$scopeNoun  = (string)($CmsScopeNoun ?? '');
$isOrg      = $scopeLabel !== '';
$site       = isset($CmsSite) && is_array($CmsSite) ? $CmsSite : array();
$slug       = (string)($site['slug'] ?? '');
$homeId     = (int)($site['home_page_id'] ?? 0);
$isLive     = ($site['status'] ?? '') === 'published';
$canPublish = !empty($CanPublishSite);
$pages      = isset($PickerPages) && is_array($PickerPages) ? $PickerPages : array();
$redirects  = isset($Redirects) && is_array($Redirects) ? $Redirects : array();
$prefix     = (string)($SitePrefix ?? 'k');
$publicBase = PublicUrl::config()['base'];
$dlUrl      = UIR . 'Cms/download' . (string)($CmsScopeQuery ?? '');

$showPolicy     = !empty($ShowOrkPolicy);
$isOrkAdmin     = !empty($IsOrkAdmin);
$kingdomSitesOn = !empty($KingdomSitesEnabled);
$parkSitesOn    = !empty($ParkSitesEnabled);
$showAllowParks = !empty($ShowAllowParkSites);
$allowParksOn   = !empty($AllowParkSites);

$cmsActive  = 'settings';
$cmsTitle   = 'Site details';
$cmsSub     = $isOrg ? $scopeLabel : 'The Amtgard front door';
$cmsActions = '';
include __DIR__ . '/cms/_shell_top.tpl';
?>

    <?php if ($isOrg && !empty($SiteBlocked)): ?>
    <div class="cms-notice"><?= $h($SiteBlockedReason ?? '') ?></div>
    <?php elseif ($isOrg): ?>
    <section class="cms-settings-section" aria-labelledby="cmsDetailsHead">
        <div class="cms-section-head">
            <h2 class="cms-section-title" id="cmsDetailsHead">Name and address</h2>
        </div>
        <form class="cms-form-narrow" id="cmsSiteForm">
            <div class="cms-field">
                <label class="cms-label" for="cmsSiteName">Site name</label>
                <input type="text" class="cms-input" id="cmsSiteName" maxlength="160" value="<?= $h($site['site_name'] ?? '') ?>">
            </div>
            <div class="cms-field">
                <label class="cms-label" for="cmsSiteSlug">Web address</label>
                <input type="text" class="cms-input" id="cmsSiteSlug" maxlength="<?= PublicUrl::MAX_LABEL ?>"
                       value="<?= $h($slug) ?>" aria-describedby="cmsSiteSlugHelp"<?= $canPublish ? '' : ' disabled' ?>>
                <p class="cms-help" id="cmsSiteSlugHelp">
                    Your site is at <code><?= $publicBase === '' ? '/' . $h($prefix) . '/' : '' ?><span id="cmsSlugPreview"><?= $h($slug) ?></span><?= $publicBase !== '' ? '.' . $h($publicBase) : '' ?></code>.
                    <?= $canPublish
                        ? 'If you change it, the old address keeps working.'
                        : 'Only someone who can publish may change this.' ?>
                </p>
            </div>
            <div class="cms-field">
                <label class="cms-label" for="cmsSiteHome">Home page</label>
                <select class="cms-select" id="cmsSiteHome">
                    <option value="">No home page chosen</option>
                    <?php foreach ($pages as $p): ?>
                    <option value="<?= (int)$p['page_id'] ?>"<?= (int)$p['page_id'] === $homeId ? ' selected' : '' ?>><?= $h($p['title']) ?><?= ($p['status'] ?? '') === 'published' ? '' : ' (not published)' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="cms-btn cms-btn-primary">Save</button>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($showPolicy || $showAllowParks): ?>
    <section class="cms-settings-section" aria-labelledby="cmsPolicyHead">
        <div class="cms-section-head">
            <h2 class="cms-section-title" id="cmsPolicyHead">Site availability</h2>
            <p class="cms-section-sub">
                <?php if ($showPolicy): ?>
                    Which parts of the ORK may build their own OGRE sites. These are
                    <strong>ORK Administrator</strong> settings, not OGRE ones — an OGRE
                    Administrator cannot change them. Switching one off stops new sites
                    being created; sites that already exist keep working.
                <?php else: ?>
                    Whether the parks in this <?= $h($scopeNoun !== '' ? strtolower($scopeNoun) : 'kingdom') ?>
                    may build their own OGRE sites. Switching it off stops new park sites
                    being created; parks that already have one keep it.
                <?php endif; ?>
            </p>
        </div>

        <div class="cms-policy-list">
            <?php if ($showPolicy): ?>
                <?php
                $orkToggles = array(
                    array('CmsKingdomSitesEnabled', 'Enable Kingdom Sites',
                          'Lets kingdoms build and publish their own OGRE site.', $kingdomSitesOn),
                    array('CmsParkSitesEnabled', 'Enable Park Sites',
                          'Lets parks build their own site — each kingdom then decides whether ITS parks may.', $parkSitesOn),
                );
                foreach ($orkToggles as $t):
                ?>
                <div class="cms-policy-row">
                    <label class="cms-policy-label">
                        <span class="cms-switch">
                            <input type="checkbox" class="cms-policy-toggle"
                                   data-policy-key="<?= $h($t[0]) ?>"
                                   <?= $t[3] ? 'checked' : '' ?>
                                   <?= $isOrkAdmin ? '' : 'disabled' ?>>
                            <span class="cms-slider"></span>
                        </span>
                        <span class="cms-policy-text">
                            <strong><?= $h($t[1]) ?></strong>
                            <span class="cms-policy-note"><?= $h($t[2]) ?></span>
                        </span>
                    </label>
                </div>
                <?php endforeach; ?>

                <?php if (!$isOrkAdmin): ?>
                    <p class="cms-policy-locked">
                        <i class="fas fa-lock" aria-hidden="true"></i>
                        These are ORK Administrator settings. You can see them, but only an
                        ORK Administrator can change them.
                    </p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($showAllowParks): ?>
                <div class="cms-policy-row">
                    <label class="cms-policy-label">
                        <span class="cms-switch">
                            <input type="checkbox" class="cms-policy-toggle"
                                   data-policy-key="CmsAllowParkSites"
                                   <?= $allowParksOn ? 'checked' : '' ?>>
                            <span class="cms-slider"></span>
                        </span>
                        <span class="cms-policy-text">
                            <strong>Allow Parks to Create Sites</strong>
                            <span class="cms-policy-note">
                                Lets the parks in this <?= $h($scopeNoun !== '' ? strtolower($scopeNoun) : 'kingdom') ?>
                                build their own OGRE site.
                            </span>
                        </span>
                    </label>
                </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="cms-settings-section" aria-labelledby="cmsOldHead">
        <div class="cms-section-head">
            <h2 class="cms-section-title" id="cmsOldHead">Old addresses</h2>
            <p class="cms-section-sub">
                Send people who follow an old link or bookmark to the right page. When you change a
                page's web address, its old one is added here for you.
            </p>
        </div>
        <?php if ($redirects): ?>
        <div class="cms-table-wrap">
            <table class="cms-table">
                <thead><tr><th scope="col">Old address</th><th scope="col">Goes to</th><?php if ($canPublish): ?><th scope="col" class="cms-actions-col">Actions</th><?php endif; ?></tr></thead>
                <tbody>
                    <?php foreach ($redirects as $r): ?>
                    <tr>
                        <td><code>/<?= $h($r['from_path']) ?></code></td>
                        <td>
                            <?= $h($r['to_page_id'] > 0 ? ($r['title'] !== '' ? $r['title'] : 'A deleted page') : $r['to_url']) ?>
                            <?php if (!$r['works']): ?><span class="ork-badge cms-badge cms-badge-draft">Page not published</span><?php endif; ?>
                        </td>
                        <?php if ($canPublish): ?>
                        <td class="cms-actions-col">
                            <button type="button" class="cms-btn cms-btn-sm cms-btn-danger" data-redirect-delete="<?= (int)$r['redirect_id'] ?>" aria-label="Remove /<?= $h($r['from_path']) ?>">Remove</button>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if ($canPublish): ?>
        <form class="cms-form-narrow" id="cmsRedirectForm">
            <div class="cms-field">
                <label class="cms-label" for="cmsRedirectFrom">Old address</label>
                <input type="text" class="cms-input" id="cmsRedirectFrom" placeholder="/about-us" required>
                <p class="cms-help">Paste the whole address if that is easier.</p>
            </div>
            <div class="cms-field">
                <label class="cms-label" for="cmsRedirectPage">Goes to</label>
                <select class="cms-select" id="cmsRedirectPage">
                    <?php foreach ($pages as $p): ?>
                    <option value="<?= (int)$p['page_id'] ?>"><?= $h($p['title']) ?><?= ($p['status'] ?? '') === 'published' ? '' : ' (not published)' ?></option>
                    <?php endforeach; ?>
                    <option value="">Another web address…</option>
                </select>
            </div>
            <div class="cms-field" id="cmsRedirectUrlField" hidden>
                <label class="cms-label" for="cmsRedirectUrl">New address</label>
                <input type="url" class="cms-input" id="cmsRedirectUrl" placeholder="https://">
            </div>
            <button type="submit" class="cms-btn">Add old address</button>
        </form>
        <?php endif; ?>
    </section>

    <section class="cms-settings-section" aria-labelledby="cmsCopyHead">
        <div class="cms-section-head">
            <h2 class="cms-section-title" id="cmsCopyHead">Keep a copy</h2>
            <p class="cms-section-sub">
                Every page, news post, photo and file in one zip. The pages open in any browser.
            </p>
        </div>
        <a class="cms-btn" href="<?= $h($dlUrl) ?>"><i class="fas fa-download" aria-hidden="true"></i> Download this site</a>
    </section>

    <?php if ($isOrg && $canPublish && $isLive): ?>
    <section class="cms-settings-section" aria-labelledby="cmsOfflineHead">
        <div class="cms-section-head">
            <h2 class="cms-section-title" id="cmsOfflineHead">Take the site offline</h2>
            <p class="cms-section-sub">
                Visitors see "coming soon" instead of your pages. Nothing is deleted, and you can
                publish the site again at any time.
            </p>
        </div>
        <button type="button" class="cms-btn cms-btn-danger" id="cmsSiteOffline">Take this site offline…</button>
    </section>
    <?php endif; ?>

<?php include __DIR__ . '/cms/_shell_bottom.tpl'; ?>

<?php include __DIR__ . '/cms/_confirm_modal.tpl'; ?>

<div class="cms-toast" id="cmsToast" role="status" aria-live="polite" aria-atomic="true"></div>

<script>
(function () {
    'use strict';
    function $(id) { return document.getElementById(id); }

    /* Post, then say what went wrong or carry on. */
    function send(endpoint, data, btn, done) {
        if (btn) { btn.disabled = true; }
        CmsAdmin.post(endpoint, data).then(function (res) {
            if (btn) { btn.disabled = false; }
            if (!res || !res.ok) { CmsAdmin.toast((res && res.error) || 'Could not save that.', 'error'); return; }
            done(res);
        }).catch(function () {
            if (btn) { btn.disabled = false; }
            CmsAdmin.toast('Could not reach the server.', 'error');
        });
    }

    var form = $('cmsSiteForm');
    if (form) {
        var slug = $('cmsSiteSlug');
        var home = $('cmsSiteHome');
        /* Sent only when changed: the list of pages is capped, and an edit-only
           officer may rename the site but not move it. */
        var savedHome = home.value;
        var savedSlug = slug.value;
        slug.addEventListener('input', function () { $('cmsSlugPreview').textContent = slug.value; });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var data = { site_name: $('cmsSiteName').value };
            if (home.value !== savedHome) { data.home_page_id = home.value; }
            if (slug.value !== savedSlug) { data.slug = slug.value; }
            send('savesite', data, form.querySelector('[type=submit]'), function (res) {
                savedHome = home.value;
                savedSlug = slug.value = res.slug || '';
                $('cmsSlugPreview').textContent = savedSlug;
                CmsAdmin.toast('Saved.', 'ok');
            });
        });
    }

    /* The way back stays on the page, not in a message that disappears. */
    var offline = $('cmsSiteOffline');
    if (offline) {
        var isOffline = false;
        var set = function (off) {
            isOffline = off;
            offline.textContent = off ? 'Undo: put the site back online' : 'Take this site offline…';
            offline.classList.toggle('cms-btn-danger', !off);
            CmsAdmin.toast(off ? 'The site is offline.' : 'The site is live again.', 'ok');
        };
        offline.addEventListener('click', function () {
            if (isOffline) { send('publishsite', {}, offline, function () { set(false); }); return; }
            CmsAdmin.confirm({
                title: 'Take this site offline?',
                message: 'Every page and news post stops being visible to the public straight away. Nothing is deleted.',
                okLabel: 'Take it offline',
                onOk: function () {
                    CmsAdmin.confirmClose();
                    send('unpublishsite', {}, offline, function () { set(true); });
                }
            });
        });
    }

    var redirect = $('cmsRedirectForm');
    if (redirect) {
        var page = $('cmsRedirectPage');
        var url = $('cmsRedirectUrl');
        var showUrl = function () {
            $('cmsRedirectUrlField').hidden = page.value !== '';
            url.required = page.value === '';
        };
        page.addEventListener('change', showUrl);
        showUrl();
        redirect.addEventListener('submit', function (e) {
            e.preventDefault();
            send('saveredirect', { from: $('cmsRedirectFrom').value, to_page_id: page.value, to_url: url.value },
                redirect.querySelector('[type=submit]'), function () { window.location.reload(); });
        });
        document.querySelectorAll('[data-redirect-delete]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                send('deleteredirect', { redirect_id: btn.getAttribute('data-redirect-delete') }, btn, function () {
                    btn.closest('tr').remove();
                });
            });
        });
    }

    /* ---- Site-availability toggles ---- */
    document.querySelectorAll('.cms-policy-toggle').forEach(function (cb) {
        cb.addEventListener('change', function () {
            var key = cb.getAttribute('data-policy-key');
            var on = cb.checked;
            cb.disabled = true;
            CmsAdmin.post('sitepolicy', { key: key, on: on ? '1' : '0' })
                .then(function (r) {
                    cb.disabled = false;
                    if (!r || !r.ok) {
                        cb.checked = !on;               // server refused — put it back
                        CmsAdmin.toast((r && r.error) || 'Could not save that setting.', 'error');
                        return;
                    }
                    CmsAdmin.toast('Saved.', 'success');
                    // Turning the global park switch OFF removes the kingdom-level
                    // control's reason to exist, and turning it ON reveals it, so
                    // reload rather than leave the page describing a stale chain.
                    if (key === 'CmsParkSitesEnabled') {
                        setTimeout(function () { window.location.reload(); }, 600);
                    }
                })
                .catch(function () {
                    cb.disabled = false;
                    cb.checked = !on;
                    CmsAdmin.toast('Could not reach the server.', 'error');
                });
        });
    });

})();
</script>
