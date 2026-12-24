<?php
/**
 * cms/_media_param.tpl — one photo picker in a page's or post's settings.
 * PLAIN PHP (extract()+include), NEVER Smarty. Wired by script/cms-editor-host.js.
 *
 * Receives: $mpLabel, $mpHelp, $mpName (the field posted, e.g. hero_media_id),
 *           $mpRef ['media_id','src','thumb','alt'] or null.
 */
$mpH = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$mpSrc = is_array($mpRef) ? (string)(($mpRef['thumb'] ?? '') ?: ($mpRef['src'] ?? '')) : '';
?>
<div class="cms-field" data-media-param="<?= $mpH($mpName) ?>" data-media-id="<?= (int)($mpRef['media_id'] ?? 0) ?>">
    <span class="cms-label"><?= $mpH($mpLabel) ?></span>
    <div class="cms-media-field">
        <?php if ($mpSrc !== ''): ?>
            <img class="cms-media-thumb" data-media-thumb src="<?= $mpH($mpSrc) ?>" alt="">
        <?php else: ?>
            <div class="cms-media-thumb cms-empty-thumb" data-media-thumb><i class="fas fa-image" aria-hidden="true"></i></div>
        <?php endif; ?>
        <div class="cms-media-meta">
            <div class="cms-media-name" data-media-name><?= $mpSrc !== '' ? $mpH($mpRef['alt'] ?? 'Selected photo') : 'No photo chosen' ?></div>
            <button type="button" class="cms-btn cms-btn-sm" data-media-choose><i class="fas fa-image" aria-hidden="true"></i> Choose photo</button>
            <button type="button" class="cms-btn cms-btn-sm cms-btn-ghost" data-media-clear<?= $mpSrc !== '' ? '' : ' hidden' ?>>Remove</button>
        </div>
    </div>
    <div class="cms-help"><?= $mpH($mpHelp) ?></div>
</div>
