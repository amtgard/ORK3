<?php
/*
 * The Regalia Preferences section of My Amtgard's Amtgard Preferences card, on
 * the player's own profile only.
 *   $RegaliaCard      Regalia::starterCard(), null for a Legend, or State 'unread' after a failed read
 *   $RegaliaJobCount  the player's open jobs as a maker
 *   $RegaliaUid       the player
 */
$rcCard = $RegaliaCard ?? null;
$rcJobs = (int) ($RegaliaJobCount ?? 0);
if ($rcCard === null && $rcJobs <= 0) {
    return;
}
$rcSizes = UIR . 'Regalia/profile/' . (int) $RegaliaUid;
if ($rcCard !== null) {
    $rcPieces = ['head' => 'a circlet', 'hood_drape' => 'a hood', 'sash_loop' => 'a sash'];
    if ($rcCard['State'] === 'unread') {
        [$rcText, $rcGo, $rcHref] = ['Your sizes could not be loaded just now.', 'Open my sizes', $rcSizes];
    } elseif ($rcCard['State'] === 'none') {
        [$rcText, $rcGo, $rcHref] = ['Three sizes cover a circlet, a hood and a sash.', 'Add my sizes', $rcSizes];
    } elseif ($rcCard['State'] === 'started') {
        $rcNames = array_values(array_intersect_key($rcPieces, array_flip($rcCard['Missing'])));
        $rcLeft = count($rcNames);
        [$rcText, $rcGo, $rcHref] = [
            (int) $rcCard['Done'] . ' of 3 starter sizes done. ' . $rcLeft . ' more '
                . ($rcLeft === 1 ? 'unlocks ' : 'unlock ') . implode(' and ', $rcNames) . '.',
            'Finish',
            $rcSizes . '#m=' . $rcCard['Missing'][0],
        ];
    } elseif ($rcCard['State'] === 'old') {
        [$rcText, $rcGo, $rcHref] = [
            'Are your sizes still right? Last checked ' . date('M Y', (int) strtotime($rcCard['Last'])) . '.',
            'Check them',
            $rcSizes,
        ];
    } else {
        [$rcText, $rcGo, $rcHref] = ['Your starter sizes are in.', 'Edit sizes and style', $rcSizes];
    }
}
?>
<div class="pna-pref" id="pna-regalia-pref">
	<div class="pna-pref-title"><i class="fas fa-ruler" aria-hidden="true"></i> Regalia Preferences</div>
<?php if ($rcCard !== null): ?>
	<div class="pna-pref-text"><?= htmlspecialchars($rcText) ?></div>
	<a class="pn-btn pn-btn-secondary pn-btn-sm" id="pna-regalia-go" href="<?= htmlspecialchars($rcHref) ?>"><?= htmlspecialchars($rcGo) ?></a>
<?php endif; ?>
<?php if ($rcJobs > 0): ?>
	<div class="pna-pref-text" id="pna-regalia-work" style="margin:10px 0 0"><a href="<?= UIR ?>Regalia/work">Regalia work: <?= $rcJobs ?> open <?= $rcJobs === 1 ? 'job' : 'jobs' ?></a></div>
<?php endif; ?>
</div>
