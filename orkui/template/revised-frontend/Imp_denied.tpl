<?php
/**
 * IMP refusal page (Controller_Imp::deny): an unknown scope, no role, IMP
 * turned off, a manager-only page, or (with $ImpNoAccess) a viewer who has no
 * photo library at all. $Error carries the sentence. Placeholder from Task 8
 * on the shared .rp-* tool-page shell; Task 9 may restyle it with imp.css.
 */
$impError = trim((string) ($Error ?? ''));
if ($impError === '') {
    $impError = 'You do not have access to this photo library.';
}
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/reports.css') ?>">

<div class="rp-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-images rp-header-icon"></i>
                <h1 class="rp-header-title">Photo Library</h1>
            </div>
        </div>
    </div>
    <div class="rp-body">
        <div class="rp-table-area">
            <p role="alert"><?= htmlspecialchars($impError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php if (empty($ImpNoAccess)): ?>
                <p><a class="rp-btn-ghost" href="<?= UIR ?>Imp/index">Go to my photo library</a></p>
            <?php endif; ?>
        </div>
    </div>
</div>
