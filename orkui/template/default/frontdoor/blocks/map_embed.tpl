<?php
/**
 * Partial: map_embed.tpl — a map of one place, from its address.
 * Receives: $blockFields {address, caption}
 */
$meAddress = trim((string) ($blockFields['address'] ?? ''));
if ($meAddress === '') {
    if ($fdIsPreview) {
        fdEmptyBlockNotice('Type an address and the map appears here.');
    }
    return;
}
$meCaption = trim((string) ($blockFields['caption'] ?? ''));
$meQuery   = rawurlencode($meAddress);
?>
<div class="fd-pad fdb-map">
    <iframe src="https://maps.google.com/maps?q=<?= $meQuery ?>&amp;output=embed" title="Map of <?= htmlspecialchars($meAddress, ENT_QUOTES) ?>"
            loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
    <p>
        <?php if ($meCaption !== ''): ?><strong><?= htmlspecialchars($meCaption, ENT_QUOTES) ?></strong><br><?php endif; ?>
        <?= htmlspecialchars($meAddress, ENT_QUOTES) ?><br>
        <a href="https://www.google.com/maps/search/?api=1&amp;query=<?= $meQuery ?>" target="_blank" rel="noopener">Get directions</a>
    </p>
</div>
