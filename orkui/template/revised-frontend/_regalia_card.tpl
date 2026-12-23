<?php
/*
 * My Amtgard: the regalia sizes card and the maker's job line, on the player's
 * own profile only.
 *   $RegaliaCard      Regalia::starterCard(), or null for no card
 *   $RegaliaJobCount  the player's open jobs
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
    if ($rcCard['State'] === 'none') {
        [$rcHead, $rcBody, $rcGo, $rcHref] = ['Could someone make you a circlet?', 'Three sizes cover a circlet, a hood and a sash.', 'Add my sizes', $rcSizes];
    } elseif ($rcCard['State'] === 'started') {
        $rcNames = array_values(array_intersect_key($rcPieces, array_flip($rcCard['Missing'])));
        $rcLeft = count($rcNames);
        [$rcHead, $rcBody, $rcGo, $rcHref] = [
            (int) $rcCard['Done'] . ' of 3 starter sizes done.',
            $rcLeft . ' more ' . ($rcLeft === 1 ? 'unlocks ' : 'unlock ') . implode(' and ', $rcNames) . '.',
            'Finish',
            $rcSizes . '#m=' . $rcCard['Missing'][0],
        ];
    } else {
        [$rcHead, $rcBody, $rcGo, $rcHref] = [
            'Are your regalia sizes still right?',
            'Last checked ' . date('M Y', (int) strtotime($rcCard['Last'])) . '.',
            'Check them',
            $rcSizes,
        ];
    }
}
?>
<style>
.pna-regalia{display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin-bottom:14px;padding:12px 16px;border:1px solid var(--ork-border,#e2e8f0);border-radius:8px;background:var(--ork-card-bg,#fff);color:var(--ork-text,#2d3748);font-size:13.5px;line-height:1.45}
.pna-regalia p{margin:0;flex:1 1 220px;text-align:left}
.pna-regalia a.pna-regalia-go,.pna-regalia button{display:inline-flex;align-items:center;gap:6px;min-height:36px;padding:6px 14px;border-radius:6px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.pna-regalia a.pna-regalia-go,html[data-theme="dark"] #theme_container .pna-regalia a.pna-regalia-go{background:#2b6cb0;color:#fff;border:1px solid #2b6cb0}
.pna-regalia button{background:transparent;color:inherit;border:1px solid var(--ork-border,#cbd5e0)}
.pna-regalia a.pna-regalia-work{font-weight:600;color:#2c5282}
html[data-theme="dark"] #theme_container .pna-regalia a.pna-regalia-work{color:#90cdf4}
.pna-regalia [hidden]{display:none}
@media (max-width:699.98px){.pna-regalia a.pna-regalia-go,.pna-regalia button,.pna-regalia a.pna-regalia-work{min-height:44px;display:inline-flex;align-items:center}}
</style>
<?php if ($rcCard !== null): ?>
<div class="pna-regalia" id="pna-regalia-card">
	<p><strong><?= htmlspecialchars($rcHead) ?></strong> <?= htmlspecialchars($rcBody) ?></p>
	<a class="pna-regalia-go" href="<?= htmlspecialchars($rcHref) ?>"><i class="fas fa-ruler" aria-hidden="true"></i> <?= htmlspecialchars($rcGo) ?></a>
	<button type="button" id="pna-regalia-later" data-url="<?= htmlspecialchars(UIR . 'RegaliaAjax/hidecard') ?>">Not now</button>
	<span id="pna-regalia-msg" role="status"></span>
</div>
<script>
(function () {
	var btn = document.getElementById('pna-regalia-later');
	var msg = document.getElementById('pna-regalia-msg');
	btn.addEventListener('click', function () {
		btn.disabled = true;
		fetch(btn.getAttribute('data-url'), { method: 'POST', credentials: 'same-origin' })
			.then(function (res) { return res.json(); })
			.then(function (r) {
				if (r.status !== 0) throw new Error('refused');
				document.getElementById('pna-regalia-card').remove();
			})
			.catch(function () {
				btn.disabled = false;
				msg.textContent = 'That did not work. Please try again.';
			});
	});
})();
</script>
<?php endif; ?>
<?php if ($rcJobs > 0): ?>
<div class="pna-regalia" id="pna-regalia-work">
	<p><a class="pna-regalia-work" href="<?= UIR ?>Regalia/work"><i class="fas fa-scissors" aria-hidden="true"></i> Regalia work: <?= $rcJobs ?> open <?= $rcJobs === 1 ? 'job' : 'jobs' ?></a></p>
</div>
<?php endif; ?>
