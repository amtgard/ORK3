<?php
/**
 * IMP shared header: the page's stylesheets, the .rp-* header band with the
 * scope switcher, the tab strip and the no-minors line. Opens <div class="rp-root
 * imp-root">; the including page closes it.
 *
 * Reads the page data Controller_Imp::gate() sets: $ImpScope, $ImpScopes,
 * $ImpRole, $ImpIsAdmin. The including page sets, before the include:
 *   $impTab           'library' | 'upload' | 'studio' | 'queues' | 'access' | 'tags'
 *   $impHeaderActions optional HTML for the header's right-hand side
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
        <?php if (!empty($impHeaderActions)): ?>
            <div class="rp-header-actions"><?= $impHeaderActions ?></div>
        <?php endif; ?>
    </div>

    <nav class="imp-tabs" aria-label="Photo library sections">
        <?php foreach ($impTabs as [$key, $label, $icon, $href, $show]): ?>
            <?php if (!$show) {
                continue;
            } ?>
            <a class="imp-tab" href="<?= $impH($href) ?>"<?= $key === $impTab ? ' aria-current="page"' : '' ?>>
                <i class="fas <?= $icon ?>" aria-hidden="true"></i><?= $label ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="rp-context imp-rule">
        <i class="fas fa-triangle-exclamation rp-context-icon" aria-hidden="true"></i>
        <strong>Photos may never show anyone under 18.</strong>
    </div>

    <?php if (count($impScopes) > 1): ?>
        <script>
        (function () {
            var sel = document.getElementById('imp-scope-select');
            if (sel) sel.addEventListener('change', function () { window.location.href = sel.value; });
        })();
        </script>
    <?php endif; ?>
