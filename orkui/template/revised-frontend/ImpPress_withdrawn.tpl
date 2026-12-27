<?php
/**
 * A release, statement or fact sheet that was public and no longer is
 * (Controller_ImpPress::read, 410). It names the group and says nothing
 * about the item: no title, no date, no reason. An item that was never
 * public gets the bare 404 instead and never reaches this page.
 *
 * Data: $Gone, ImpPressPublic::withdrawn() (Type, Scope, KitUrl).
 */
$wdH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$wd = is_array($Gone ?? null) ? $Gone : [];
$wdName = (string) ($wd['Scope']['name'] ?? '');
$wdKit = (string) ($wd['KitUrl'] ?? '');
$wdWhat = ['release' => 'release', 'statement' => 'statement', 'factsheet' => 'fact sheet'][(string) ($wd['Type'] ?? '')] ?? 'page';

$impPublicName = $wdName;
$impPublicSubtitle = 'Press kit';
$impPublicMark = '';
$impPublicAccent = '';
$impPublicNoindex = true;
$impPublicCss = ['revised-frontend/style/imp-press-public.css'];
include __DIR__ . '/Imp_public_head.tpl';
?>
    <div class="impp-public imp-public-body" id="impp-withdrawn">
        <p class="impp-lede">This <?= $wdH($wdWhat) ?> has been withdrawn or has expired.</p>
        <?php if ($wdKit !== '') : ?>
            <div class="impp-actions">
                <a class="impp-btn impp-btn-primary" href="<?= $wdH(UIR . $wdKit) ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i><span>See the <?= $wdH($wdName) ?> press page</span></a>
            </div>
        <?php endif; ?>
    </div>
</div><?php /* .imp-public, opened in Imp_public_head.tpl */ ?>
