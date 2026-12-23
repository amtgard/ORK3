<?php
/**
 * Partial: heading.tpl
 * Receives: $blockFields (text, level[1..4 default 2], size[''|sm|md|lg|xl],
 *           align[left|center|right]), UIR
 * Self-contained: scoped .fdb-heading-* styles (light + dark). No JS.
 */
$text  = $blockFields['text']  ?? '';
$level = (int) ($blockFields['level'] ?? 2);
// Allow h1..h4 (h1 for pages with no hero headline of their own). `level` is the
// document outline; `size` overrides how big it looks.
if ($level < 1 || $level > 4) {
    $level = 2;
}
$align = $blockFields['align'] ?? 'left';
$align = in_array($align, ['left', 'center', 'right'], true) ? $align : 'left';
$tag   = 'h' . $level;
// '' = the level's own size.
$size  = $blockFields['size'] ?? '';
$sizeClass = in_array($size, ['sm', 'md', 'lg', 'xl'], true) ? ' fdb-size-' . $size : '';
?>
<?php if ($text !== ''): ?>
<div class="fd-pad fdb-heading-wrap fdb-heading-<?= $align ?>">
    <<?= $tag ?> class="fdb-heading fdb-heading-<?= $level ?><?= $sizeClass ?>">
        <?= htmlspecialchars($text, ENT_QUOTES) ?>
    </<?= $tag ?>>
</div>
<?php endif; ?>
