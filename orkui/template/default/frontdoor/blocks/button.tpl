<?php
/**
 * Partial: button.tpl — one or more buttons on their own.
 * Receives: $blockFields {ctas:[{label,href,style}], align}
 */
$btnRows = array_filter((array) ($blockFields['ctas'] ?? []), static function ($b) {
    return is_array($b) && trim((string) ($b['label'] ?? '')) !== '';
});
if (!$btnRows) {
    if ($fdIsPreview) {
        fdEmptyBlockNotice('This button has no words on it yet.');
    }
    return;
}
$btnAlign = in_array($blockFields['align'] ?? '', ['left', 'right'], true) ? $blockFields['align'] : 'center';
?>
<div class="fd-pad fdb-buttons fdb-buttons-<?= htmlspecialchars($btnAlign, ENT_QUOTES) ?>">
    <?php foreach ($btnRows as $btn): ?>
        <?php $btnHref = CmsSanitizer::SafeHrefOrHash(fdSiteInternalHref((string) ($btn['href'] ?? ''), (string) ($SiteSlug ?? ''))); ?>
        <?php $btnClass = ($btn['style'] ?? '') === 'outline' ? 'fdb-btn-outline' : 'fd-btn-gold'; ?>
        <a class="<?= htmlspecialchars($btnClass, ENT_QUOTES) ?>" href="<?= htmlspecialchars($btnHref, ENT_QUOTES) ?>" data-cta="button"><?= htmlspecialchars((string) $btn['label'], ENT_QUOTES) ?></a>
    <?php endforeach; ?>
</div>
