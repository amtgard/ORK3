<?php
/**
 * Marketing (IMP) shared header: the page's stylesheets, the .rp-* header band
 * (eyebrow, module title, "Working for" switcher, Brand quick panel, Team &
 * approvals with its waiting count, Help),
 * the leave bar, the Help sheet, the two-level suite nav, the context chip,
 * the no-minors line and the #imp-shell-data JSON that imp-shell.js reads.
 * Opens <div class="rp-root imp-root">; the including page closes it.
 *
 * Reads the page data ImpPage::impGate() sets: $ImpShell (ImpSuite::page()),
 * $ImpScope, $ImpRole, $ImpIsAdmin, $ImpContext, $ImpCsrf, $ImpBrand.
 * Optional locals the including page may set before the include:
 *   $impHeaderActions  HTML for the header's right-hand side (Help always follows it)
 *   $impShowRule       bool, overrides $ImpShell['ShowRule'] (the no-minors line)
 *   $impHelpDoc        a help topic key, overrides $ImpShell['HelpDoc']
 *
 * Ids and classes here are the contract for imp-shell.js, imp.css and the e2e
 * tests (shell-design §6.1). Every value is escaped; the JSON is script-safe.
 */
$impHdH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impH = $impHdH;
$impHdCss = static fn (string $rel): string => HTTP_TEMPLATE . $rel . '?v=' . filemtime(DIR_TEMPLATE . $rel);
$impHdJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);

$impHdScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0, 'enabled' => false];
$impHdShell = is_array($ImpShell ?? null) ? $ImpShell : [];
$impHdRole = (string) ($ImpRole ?? 'member');
$impHdIsAdmin = !empty($ImpIsAdmin);
$impHdToken = (string) ($impHdScope['token'] ?? 'a');
$impHdName = (string) ($impHdScope['name'] ?? '');

$impHdModule = is_array($impHdShell['Module'] ?? null) ? $impHdShell['Module'] : [];
$impHdModule += ['key' => 'home', 'label' => 'Home', 'title' => 'Marketing home', 'icon' => 'fa-house'];
$impHdPage = (string) ($impHdShell['Page'] ?? '');
$impHdNav = is_array($impHdShell['Nav'] ?? null) ? $impHdShell['Nav'] : [];
$impHdSubnav = is_array($impHdShell['Subnav'] ?? null) ? $impHdShell['Subnav'] : [];
$impHdScopes = is_array($impHdShell['Scopes'] ?? null) ? $impHdShell['Scopes'] : [];
$impHdPending = is_array($impHdShell['Pending'] ?? null) ? $impHdShell['Pending'] : null;
$impHdWaiting = $impHdPending !== null ? max(0, (int) ($impHdPending['Total'] ?? 0)) : 0;
$impHdHelpDoc = isset($impHelpDoc) && is_string($impHelpDoc) && $impHelpDoc !== ''
    ? $impHelpDoc : (string) ($impHdShell['HelpDoc'] ?? 'imp');
$impHdHelpTitle = (string) ($impHdShell['HelpTitle'] ?? 'How Marketing works');
$impHdHelpRelease = (bool) ($impHdShell['HelpRelease'] ?? true);
$impHdShowRule = isset($impShowRule) ? (bool) $impShowRule : (bool) ($impHdShell['ShowRule'] ?? true);
$impHdUrls = [];
foreach ((array) ($impHdShell['Urls'] ?? []) as $impHdKey => $impHdRoute) {
    $impHdUrls[(string) $impHdKey] = UIR . (string) $impHdRoute;
}
$impHdContext = is_array($ImpContext ?? null) ? $ImpContext : null;

// The count markup every badge shares; data-imp-waiting lets ImpShell.setWaiting() find it.
$impHdCount = static function (int $n, string $waitingKey, string $id = '') use ($impHdH): string {
    return '<span class="imp-tab-count"' . ($id !== '' ? ' id="' . $impHdH($id) . '"' : '')
        . ' data-imp-waiting="' . $impHdH($waitingKey) . '"' . ($n > 0 ? '' : ' hidden') . '>'
        . '<span aria-hidden="true">' . $n . '</span><span class="rp-sr-only">, ' . $n . ' waiting</span></span>';
};

// Team & approvals is a header control beside Help, not a tab: the tabs are what you make.
$impHdTeam = null;
foreach ($impHdNav as $impHdI => $impHdRow) {
    if (($impHdRow['key'] ?? '') === 'team') {
        $impHdTeam = $impHdRow;
        unset($impHdNav[$impHdI]);
    }
}

$impHdShellData = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => ['token' => $impHdToken, 'name' => $impHdName, 'role' => $impHdRole, 'isAdmin' => $impHdIsAdmin],
    'module' => ['key' => (string) $impHdModule['key'], 'label' => (string) $impHdModule['label']],
    'page' => $impHdPage,
    'help' => ['doc' => $impHdHelpDoc, 'title' => $impHdHelpTitle, 'release' => $impHdHelpRelease],
    'urls' => (object) $impHdUrls,
    'context' => null,
    'waiting' => $impHdWaiting,
];
if ($impHdContext !== null) {
    $impHdCtx = [];
    foreach ($impHdContext as $impHdKey => $impHdVal) {
        $impHdKey = (string) $impHdKey;
        if ($impHdKey === 'BackRoute') {
            continue;
        }
        $impHdCtx[lcfirst($impHdKey)] = $impHdVal;
    }
    $impHdCtx['backUrl'] = (string) ($impHdContext['BackRoute'] ?? '') !== '' ? UIR . (string) $impHdContext['BackRoute'] : '';
    $impHdShellData['context'] = $impHdCtx;
}
$impHdJsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
?>
<link rel="stylesheet" href="<?= $impHdCss('revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= $impHdCss('default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= $impHdCss('revised-frontend/style/imp.css') ?>">
<script src="<?= $impHdJs('imp/imp-fonts.js') ?>"></script>
<script src="<?= $impHdJs('imp/imp-save.js') ?>"></script>
<script src="<?= $impHdJs('imp/imp-ui.js') ?>"></script>

<div class="rp-root imp-root" data-imp-module="<?= $impHdH($impHdModule['key']) ?>">
    <div class="rp-header imp-header">
        <div class="rp-header-left">
            <p class="imp-eyebrow">Marketing · <?= $impHdH($impHdName) ?></p>
            <div class="rp-header-icon-title">
                <i class="fas <?= $impHdH($impHdModule['icon']) ?> rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title"><?= $impHdH($impHdModule['title']) ?></h1>
            </div>
            <?php if (count($impHdScopes) > 1): ?>
                <label class="imp-scope">
                    <span>Working for</span>
                    <select class="imp-scope-select" id="imp-scope-select" aria-label="Switch the group you are working for">
                        <?php foreach ($impHdScopes as $impHdS): ?>
                            <?php
                            $impHdSWait = (int) ($impHdS['waiting'] ?? -1);
                            $impHdSText = (string) ($impHdS['name'] ?? '')
                                . ($impHdSWait > 0 ? ' — ' . $impHdSWait . ' waiting' : '')
                                . (empty($impHdS['enabled']) ? ' (turned off)' : '');
                            $impHdSCur = !empty($impHdS['current']) || (string) ($impHdS['token'] ?? '') === $impHdToken;
                            ?>
                            <option value="<?= $impHdH(UIR . (string) ($impHdS['route'] ?? '')) ?>"<?= $impHdSCur ? ' selected' : '' ?>><?= $impHdH($impHdSText) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php else: ?>
                <div class="imp-scope">
                    <span>Working for</span>
                    <span class="imp-scope-name"><?= $impHdH($impHdName) ?></span>
                </div>
            <?php endif; ?>
        </div>
        <div class="rp-header-actions">
            <?php
            if (is_array($ImpBrand ?? null) && is_file(__DIR__ . '/Imp_brand_quick.tpl')) {
                include __DIR__ . '/Imp_brand_quick.tpl';
            }
            ?>
            <?= $impHeaderActions ?? '' ?>
            <?php if ($impHdTeam !== null): ?>
                <a class="rp-btn-ghost imp-header-btn" id="imp-team-btn" data-imp-guard href="<?= $impHdH(UIR . (string) ($impHdTeam['route'] ?? '')) ?>"<?= !empty($impHdTeam['current']) ? ' aria-current="page"' : '' ?>><i class="fas <?= $impHdH($impHdTeam['icon'] ?? '') ?>" aria-hidden="true"></i><span class="imp-header-btn-label"><?= $impHdH($impHdTeam['label'] ?? '') ?></span><?= $impHdCount((int) ($impHdTeam['count'] ?? 0), 'team') ?></a>
            <?php endif; ?>
            <button type="button" class="rp-btn-ghost imp-header-btn" id="imp-help-btn"
                    aria-haspopup="dialog" aria-expanded="false" aria-controls="imp-help"><i class="fas fa-circle-question" aria-hidden="true"></i><span class="imp-header-btn-label">Help</span></button>
        </div>
    </div>

    <div class="imp-leave" id="imp-leave" role="alertdialog" aria-labelledby="imp-leave-text" hidden>
        <p id="imp-leave-text"></p>
        <div class="imp-leave-actions">
            <button type="button" class="imp-btn imp-btn-secondary" id="imp-leave-stay">Stay</button>
            <button type="button" class="imp-btn imp-btn-danger" id="imp-leave-go">Leave</button>
        </div>
    </div>

    <div class="imp-help" id="imp-help" role="dialog" aria-modal="true" aria-labelledby="imp-help-title" hidden>
        <div class="imp-help-box">
            <div class="imp-help-head">
                <h2 id="imp-help-title"><?= $impHdH($impHdHelpTitle) ?></h2>
                <button type="button" class="imp-help-close" id="imp-help-close" aria-label="Close help"><i class="fas fa-xmark" aria-hidden="true"></i></button>
            </div>
            <div class="imp-help-body imp-md" id="imp-help-body" tabindex="-1"></div>
            <div class="imp-help-foot">
                <a id="imp-help-release" href="<?= UIR ?>Imp/release" target="_blank" rel="noopener"<?= $impHdHelpRelease ? '' : ' hidden' ?>>Read the full Amtgard Media Release <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                <button type="button" class="imp-btn imp-btn-link" id="imp-help-overview" hidden>How Marketing works: roles, scopes, turning it on</button>
            </div>
        </div>
    </div>

    <nav class="imp-suite-nav" id="imp-suite-nav" aria-label="Marketing sections">
        <button type="button" class="imp-suite-toggle" id="imp-suite-toggle" aria-expanded="false" aria-controls="imp-suite-list">
            <i class="fas <?= $impHdH($impHdModule['icon']) ?>" aria-hidden="true"></i>
            <span class="imp-suite-toggle-label"><?= $impHdH($impHdModule['label']) ?></span>
            <i class="fas fa-chevron-down imp-suite-toggle-caret" aria-hidden="true"></i>
        </button>
        <ul class="imp-suite-list" id="imp-suite-list">
            <?php foreach ($impHdNav as $impHdRow): ?>
                <?php
                $impHdKey = (string) ($impHdRow['key'] ?? '');
                $impHdN = (int) ($impHdRow['count'] ?? 0);
                ?>
                <li><a class="imp-suite-link" data-imp-guard href="<?= $impHdH(UIR . (string) ($impHdRow['route'] ?? '')) ?>"<?= !empty($impHdRow['current']) ? ' aria-current="page"' : '' ?>>
                    <i class="fas <?= $impHdH($impHdRow['icon'] ?? '') ?>" aria-hidden="true"></i><span class="imp-suite-label"><?= $impHdH($impHdRow['label'] ?? '') ?></span>
                    <?php if ($impHdN > 0): ?>
                        <?= $impHdCount($impHdN, $impHdKey) ?>
                    <?php endif; ?>
                </a></li>
            <?php endforeach; ?>
        </ul>
    </nav>

    <?php if ($impHdSubnav !== [] || $impHdShowRule): ?>
        <div class="imp-subbar">
            <?php if ($impHdSubnav !== []): ?>
                <nav class="imp-subnav" aria-label="<?= $impHdH($impHdModule['label']) ?> pages">
                    <?php foreach ($impHdSubnav as $impHdRow): ?>
                        <?php
                        $impHdKey = (string) ($impHdRow['key'] ?? '');
                        $impHdN = (int) ($impHdRow['count'] ?? 0);
                        ?>
                        <a class="imp-sub-link" data-imp-guard data-imp-page="<?= $impHdH($impHdKey) ?>" href="<?= $impHdH(UIR . (string) ($impHdRow['route'] ?? '')) ?>"<?= !empty($impHdRow['current']) ? ' aria-current="page"' : '' ?>>
                            <i class="fas <?= $impHdH($impHdRow['icon'] ?? '') ?>" aria-hidden="true"></i><span class="imp-sub-label"><?= $impHdH($impHdRow['label'] ?? '') ?></span>
                            <?php if ($impHdModule['key'] === 'team' && $impHdKey === 'approvals'): ?>
                                <?= $impHdCount($impHdN, 'team', 'imp-tab-queues-n') ?>
                            <?php elseif ($impHdN > 0): ?>
                                <?= $impHdCount($impHdN, (string) $impHdModule['key']) ?>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>

            <?php if ($impHdShowRule): ?>
                <div class="rp-context imp-rule">
                    <i class="fas fa-triangle-exclamation rp-context-icon" aria-hidden="true"></i>
                    <strong>Photos may never show anyone under 18.</strong>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($impHdContext !== null): ?>
        <div class="imp-chip imp-context-chip" id="imp-context" role="note">
            <i class="fas fa-link" aria-hidden="true"></i>
            <span class="imp-context-text"><?= $impHdH($impHdContext['Verb'] ?? '') ?>: <strong><?= $impHdH($impHdContext['Label'] ?? '') ?></strong></span>
            <?php if ((string) ($impHdContext['BackRoute'] ?? '') !== ''): ?>
                <a class="imp-chip-back" data-imp-guard href="<?= $impHdH(UIR . (string) $impHdContext['BackRoute']) ?>"><?= $impHdH($impHdContext['BackLabel'] ?? '') ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (empty($impHdScope['enabled']) && in_array($impHdPage, ['browse', 'approvals'], true)): // only ORK admins get here ?>
        <div class="imp-msg imp-msg-warning" id="imp-off-note" role="note"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><span>Marketing is off for <?= $impHdH($impHdName) ?>, so only ORK administrators can open this page. You can still edit photos, take them down and decide reports.</span></div>
    <?php endif; ?>

    <script type="application/json" id="imp-shell-data"><?= json_encode($impHdShellData, $impHdJsonFlags) ?></script>
    <script src="<?= $impHdJs('imp/imp-shell-core.js') ?>"></script>
    <script src="<?= $impHdJs('imp/imp-shell.js') ?>"></script>
