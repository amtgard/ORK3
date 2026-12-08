<?php
/**
 * IMP shared header: the page's stylesheets, the .rp-* header band with the
 * scope switcher, the tab strip and the no-minors line. Opens <div class="rp-root
 * imp-root">; the including page closes it.
 *
 * Reads the page data Controller_Imp::gate() sets: $ImpScope, $ImpScopes,
 * $ImpRole, $ImpIsAdmin, $ImpPending (managers: the Queues tab's count). The including page sets, before the include:
 *   $impTab           'library' | 'upload' | 'studio' | 'queues' | 'access' | 'tags'
 *   $impHeaderActions optional HTML for the header's right-hand side (the
 *                     Help button, which opens docs/imp-guide.md, always follows it)
 *
 * The switcher keeps the viewer on the same tab in the new scope, except where
 * that tab would refuse them: Queues/Access for a member scope go to the
 * Library, and an ORK admin's disabled scope goes to its Access page.
 */
$impScope   = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$impScopes  = is_array($ImpScopes ?? null) ? $ImpScopes : [];
$impRole    = (string) ($ImpRole ?? 'member');
$impIsAdmin = !empty($ImpIsAdmin);
$impTab     = (string) ($impTab ?? 'library');
$impToken   = (string) $impScope['token'];
$impIsMgr   = $impRole === 'manager';
$impWaiting = $impIsMgr && is_array($ImpPending ?? null) ? (int) ($ImpPending['Total'] ?? 0) : 0;

$impH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

// An ORK admin can open any scope by URL; keep the one in view in the list.
$impInList = false;
foreach ($impScopes as $s) {
    if ((string) $s['token'] === $impToken) {
        $impInList = true;
        break;
    }
}
if (!$impInList) {
    array_unshift($impScopes, [
        'token'   => $impToken,
        'name'    => (string) $impScope['name'],
        'role'    => $impRole,
        'enabled' => !empty($impScope['enabled']),
    ]);
}

$impPageFor = static function (array $s) use ($impTab): string {
    $tok = (string) $s['token'];
    if (empty($s['enabled'])) {
        return UIR . 'Imp/access/' . $tok;
    }
    $tab = $impTab;
    if ($tab === 'tags' || (in_array($tab, ['queues', 'access'], true) && ($s['role'] ?? '') !== 'manager')) {
        $tab = 'library';
    }
    $action = $tab === 'library' ? 'index' : $tab;
    return UIR . 'Imp/' . $action . '/' . $tok;
};

$impTabs = [
    ['library', 'Library', 'fa-images',       UIR . 'Imp/index/' . $impToken,  true],
    ['upload',  'Upload',  'fa-upload',       UIR . 'Imp/upload/' . $impToken, true],
    ['studio',  'Studio',  'fa-wand-magic-sparkles', UIR . 'Imp/studio/' . $impToken, true],
    ['queues',  'Queues',  'fa-inbox',        UIR . 'Imp/queues/' . $impToken, $impIsMgr],
    ['access',  'Access',  'fa-user-shield',  UIR . 'Imp/access/' . $impToken, $impIsMgr],
    ['tags',    'Tags',    'fa-tags',         UIR . 'Imp/tags',                $impIsAdmin],
];
$impCss = static fn (string $rel): string => HTTP_TEMPLATE . $rel . '?v=' . filemtime(DIR_TEMPLATE . $rel);
?>
<link rel="stylesheet" href="<?= $impCss('revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= $impCss('default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= $impCss('revised-frontend/style/imp.css') ?>">

<div class="rp-root imp-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-images rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title">Photo Library</h1>
            </div>
            <?php if (count($impScopes) > 1): ?>
                <label class="imp-scope">
                    <span>Library for</span>
                    <select class="imp-scope-select" id="imp-scope-select" aria-label="Switch photo library">
                        <?php foreach ($impScopes as $s): ?>
                            <option value="<?= $impH($impPageFor($s)) ?>"<?= (string) $s['token'] === $impToken ? ' selected' : '' ?>>
                                <?= $impH($s['name']) ?><?= empty($s['enabled']) ? ' (turned off)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php else: ?>
                <div class="imp-scope">
                    <span>Library for</span>
                    <span class="imp-scope-name"><?= $impH($impScope['name']) ?></span>
                </div>
            <?php endif; ?>
        </div>
        <div class="rp-header-actions">
            <?= $impHeaderActions ?? '' ?>
            <button type="button" class="rp-btn-ghost imp-header-btn" id="imp-help-btn"
                    aria-haspopup="dialog" aria-expanded="false" aria-controls="imp-help"><i class="fas fa-circle-question" aria-hidden="true"></i>Help</button>
        </div>
    </div>

    <div class="imp-help" id="imp-help" role="dialog" aria-modal="true" aria-labelledby="imp-help-title" hidden>
        <div class="imp-help-box">
            <div class="imp-help-head">
                <h2 id="imp-help-title">How the photo library works</h2>
                <button type="button" class="imp-help-close" id="imp-help-close" aria-label="Close help"><i class="fas fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="imp-help-body imp-md" id="imp-help-body" tabindex="-1"></div>
            <div class="imp-help-foot"><a href="<?= UIR ?>Imp/release" target="_blank" rel="noopener">Read the full Amtgard Media Release <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a></div>
        </div>
    </div>

    <nav class="imp-tabs" aria-label="Photo library sections">
        <?php foreach ($impTabs as [$key, $label, $icon, $href, $show]): ?>
            <?php if (!$show) {
                continue;
            } ?>
            <a class="imp-tab" href="<?= $impH($href) ?>"<?= $key === $impTab ? ' aria-current="page"' : '' ?>>
                <i class="fas <?= $icon ?>" aria-hidden="true"></i><?= $label ?>
                <?php if ($key === 'queues' && $impIsMgr): ?>
                    <span class="imp-tab-count" id="imp-tab-queues-n"<?= $impWaiting > 0 ? '' : ' hidden' ?>><span aria-hidden="true"><?= $impWaiting ?></span><span class="rp-sr-only">, <?= $impWaiting ?> waiting</span></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="rp-context imp-rule">
        <i class="fas fa-triangle-exclamation rp-context-icon" aria-hidden="true"></i>
        <strong>Photos may never show anyone under 18.</strong>
    </div>

    <script>
    // Help: docs/imp-guide.md from ImpAjax/help, fetched once per page.
    (function () {
        var btn = document.getElementById('imp-help-btn');
        var box = document.getElementById('imp-help');
        var body = document.getElementById('imp-help-body');
        var close = document.getElementById('imp-help-close');
        if (!btn || !box || !body || !close) return;
        var loaded = false;
        function msg(text, isError) {
            body.innerHTML = '';
            var p = document.createElement('p');
            p.className = isError ? 'imp-msg imp-msg-error' : 'imp-muted';
            if (isError) p.setAttribute('role', 'alert');
            p.textContent = text;
            body.appendChild(p);
        }
        function load() {
            var C = window.ImpConfig || {};
            msg('Loading the guide\u2026', false);
            fetch((C.uir || '') + 'ImpAjax/help', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': C.csrf || '' },
                body: 'Doc=imp'
            }).then(function (r) { return r.json(); }).then(function (d) {
                if (d && d.status === 0) { body.innerHTML = d.html; loaded = true; body.scrollTop = 0; return; }
                msg(d && d.status === 5 ? 'You\u2019ve been signed out \u2014 reload the page to sign in again.'
                    : ((d && d.error) || 'Couldn\u2019t load the guide. Try again.'), true);
            }, function () {
                msg('Couldn\u2019t load the guide. Check your connection and try again.', true);
            });
        }
        function open() {
            box.hidden = false;
            document.documentElement.style.overflow = 'hidden'; // clamp <html>, never body (house rule)
            btn.setAttribute('aria-expanded', 'true');
            if (!loaded) load();
            close.focus();
        }
        function shut() {
            box.hidden = true;
            document.documentElement.style.overflow = '';
            btn.setAttribute('aria-expanded', 'false');
            btn.focus();
        }
        btn.addEventListener('click', open);
        close.addEventListener('click', shut);
        box.addEventListener('click', function (e) { if (e.target === box) shut(); });
        box.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); shut(); return; }
            if (e.key !== 'Tab') return;
            // Keep Tab inside the sheet.
            var f = box.querySelectorAll('button, a[href], [tabindex="-1"]');
            var first = f[0], last = f[f.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        });
    })();
    </script>

    <?php if (count($impScopes) > 1): ?>
        <script>
        (function () {
            var sel = document.getElementById('imp-scope-select');
            if (sel) sel.addEventListener('change', function () { window.location.href = sel.value; });
        })();
        </script>
    <?php endif; ?>
