<?php
/**
 * The header of Marketing's pages for every signed-in player (Imp/donate,
 * Imp/myphotos): the header band alone, with none of the team's tools.
 *
 * Locals the including page sets before the include:
 *   $impPlainIcon     Font Awesome icon class
 *   $impPlainTitle    the page's h1
 *   $impPlainLede     one line under it (escaped here), or ''
 *   $impPlainActions  HTML for the right-hand side, or ''
 *
 * Opens <div class="rp-root imp-root imp-plain">; the including page closes it.
 */
$impPlH = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$impPlCss = static fn (string $rel): string => HTTP_TEMPLATE . $rel . '?v=' . filemtime(DIR_TEMPLATE . $rel);
?>
<link rel="stylesheet" href="<?= $impPlCss('revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= $impPlCss('default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= $impPlCss('revised-frontend/style/imp.css') ?>">

<div class="rp-root imp-root imp-plain">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas <?= $impPlH($impPlainIcon) ?> rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title"><?= $impPlH($impPlainTitle) ?></h1>
            </div>
            <?php if (($impPlainLede ?? '') !== ''): ?>
                <div class="imp-scope"><span><?= $impPlH($impPlainLede) ?></span></div>
            <?php endif; ?>
        </div>
        <?php if (($impPlainActions ?? '') !== ''): ?>
            <div class="rp-header-actions"><?= $impPlainActions ?></div>
        <?php endif; ?>
    </div>
