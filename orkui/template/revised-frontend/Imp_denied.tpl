<?php
/**
 * Marketing (IMP) refusal page (ImpPage::impDeny): an unknown scope, no role,
 * Marketing tools turned off, a manager-only page, a module that isn't
 * available, or (with $ImpNoAccess) a viewer with no Marketing scope at all.
 * $Error carries the sentence. On the shared .rp-* tool-page shell.
 */
$impError = trim((string) ($Error ?? ''));
if ($impError === '') {
    $impError = 'You do not have access to these Marketing tools.';
}
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/reports.css') ?>">

<div class="rp-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-bullhorn rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title">Marketing</h1>
            </div>
        </div>
    </div>
    <div class="rp-body">
        <div class="rp-table-area">
            <p role="alert"><?= htmlspecialchars($impError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php if (empty($ImpNoAccess)): ?>
                <?php if (!empty($ImpNoAccess)): ?>
                    <p><a class="rp-btn-ghost" href="<?= UIR ?>Imp/donate">Share your photos with your park or kingdom</a></p>
                <?php endif; ?>
                <p><a class="rp-btn-ghost" href="<?= UIR ?>Imp">Go to Marketing home</a></p>
            <?php endif; ?>
        </div>
    </div>
</div>
