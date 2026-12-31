<?php
/**
 * Event Mode prompt strip (DESIGN §4). Included by default.theme.
 * Reads only $EventModePrompt (array|null, architecture §2.3), the optional
 * $EventModeSuppressDetailId (int) and the UIR constant -- never $this.
 */
if (!defined('UIR')) { define('UIR', ''); }
$_evmP = (isset($EventModePrompt) && is_array($EventModePrompt)) ? $EventModePrompt : null;
$_evmSuppress = isset($EventModeSuppressDetailId) ? (int) $EventModeSuppressDetailId : 0;
if ($_evmP !== null && (int) $_evmP['DetailId'] !== $_evmSuppress):
	$_evmSub = ($_evmP['Reason'] ?? '') === 'signed_in'
		? "You're signed in"
		: (($_evmP['RsvpStatus'] ?? '') === 'interested' ? "You're interested" : "You're going");
	if ((int) ($_evmP['More'] ?? 0) > 0) {
		$_evmSub .= ' · +' . (int) $_evmP['More'] . ' more event' . ((int) $_evmP['More'] === 1 ? '' : 's');
	}
?>
<div class="evm-prompt" id="evm-prompt" role="status"
	data-key="<?= htmlspecialchars((string) $_evmP['Key'], ENT_QUOTES) ?>"
	data-start="<?= htmlspecialchars((string) $_evmP['Start'], ENT_QUOTES) ?>"
	data-end="<?= htmlspecialchars((string) $_evmP['End'], ENT_QUOTES) ?>"<?= empty($_evmP['Visible']) ? ' hidden' : '' ?>>
	<a class="evm-prompt-link" href="<?= UIR ?>EventMode/index/<?= (int) $_evmP['EventId'] ?>/<?= (int) $_evmP['DetailId'] ?>">
		<span class="evm-prompt-dot" aria-hidden="true"></span>
		<span class="evm-prompt-text">
			<span class="evm-prompt-title">It's time for <strong><?= htmlspecialchars((string) $_evmP['Name'], ENT_QUOTES) ?></strong> &mdash; enter Event Mode</span>
			<span class="evm-prompt-sub"><span class="evm-prompt-sub-main"><?= htmlspecialchars($_evmSub, ENT_NOQUOTES) ?></span><span class="evm-prompt-day"></span></span>
		</span>
		<span class="evm-prompt-cta" aria-hidden="true">Enter Event Mode <i class="fas fa-chevron-right"></i></span>
	</a>
	<button type="button" class="evm-prompt-close" aria-label="Hide for today"><i class="fas fa-xmark" aria-hidden="true"></i></button>
</div>
<div id="evm-prompt-status" role="status" aria-live="polite" style="position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0;"></div>
<style>
	/* Renders on ordinary ORK pages (event-mode.css is not loaded), so colours are local tokens
	   in the Event Mode teal "now" family, matching --evm-accent-soft / --evm-accent-solid, with a
	   dark pair; sizes and radii come from the --ork-* scale with fallbacks. */
	#evm-prompt {
		--evm-p-bg: #ecfeff; --evm-p-border: #a5f3fc; --evm-p-ink: #155e75; /* ink 7.0:1 on bg */
		--evm-p-cta: #0e7490; --evm-p-cta-ink: #fff;                         /* 5.4:1 */
		--evm-p-dot: var(--ork-teal-accent, #0891b2);
		display:flex; align-items:stretch; background:var(--evm-p-bg); border-bottom:1px solid var(--evm-p-border); color:var(--evm-p-ink);
		font-size:var(--ork-font-size-base, 13px);
	}
	html[data-theme="dark"] #evm-prompt { --evm-p-bg:#083344; --evm-p-border:#155e75; --evm-p-ink:#a5f3fc; --evm-p-dot:#22d3ee; } /* ink 10.7:1 */
	#evm-prompt[hidden] { display:none !important; }
	#evm-prompt .evm-prompt-link { flex:1; min-width:0; display:flex; align-items:center; gap:12px; min-height:56px; padding:8px 8px 8px 16px; color:inherit; text-decoration:none; box-sizing:border-box; }
	#evm-prompt .evm-prompt-dot { flex-shrink:0; width:10px; height:10px; border-radius:50%; background:var(--evm-p-dot); animation:evm-prompt-pulse 2s ease-in-out infinite; }
	#evm-prompt .evm-prompt-text { flex:1; min-width:0; display:flex; flex-direction:column; }
	#evm-prompt .evm-prompt-title { font-weight:400; }
	#evm-prompt .evm-prompt-title strong { font-weight:700; }
	#evm-prompt .evm-prompt-sub { font-size:var(--ork-font-size-sm, 12px); opacity:0.85; }
	#evm-prompt .evm-prompt-cta { flex-shrink:0; box-sizing:border-box; background:var(--evm-p-cta); color:var(--evm-p-cta-ink); border-radius:var(--ork-radius-md, 6px); padding:8px 16px; min-height:44px; display:inline-flex; align-items:center; gap:6px; font-weight:600; }
	#evm-prompt .evm-prompt-close { flex-shrink:0; box-sizing:border-box; background:none; border:none; color:inherit; font-size:20px; line-height:1; cursor:pointer; min-width:44px; min-height:44px; align-self:center; opacity:.75; border-radius:var(--ork-radius-md, 6px); }
	#evm-prompt .evm-prompt-close:hover, #evm-prompt .evm-prompt-close:focus { opacity:1; }
	#evm-prompt .evm-prompt-link:active, #evm-prompt .evm-prompt-close:active { background:rgba(8,51,68,.08); }
	html[data-theme="dark"] #evm-prompt .evm-prompt-link:active, html[data-theme="dark"] #evm-prompt .evm-prompt-close:active { background:rgba(165,243,252,.12); }
	#evm-prompt .evm-prompt-link:focus-visible, #evm-prompt .evm-prompt-close:focus-visible { outline:2px solid var(--evm-p-dot); outline-offset:2px; }
	@keyframes evm-prompt-pulse { 0%,100% { opacity:1; } 50% { opacity:.35; } }
	@media (prefers-reduced-motion: reduce) { #evm-prompt .evm-prompt-dot { animation:none; } }
	@media (max-width:600px) {
		#evm-prompt .evm-prompt-cta { display:none; }
		#evm-prompt .evm-prompt-link::after { content:"\203A"; font-size:20px; opacity:.7; flex-shrink:0; }
	}
</style>
<script>
(function () {
	var el = document.getElementById('evm-prompt');
	if (!el) return;
	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
	function day(s) { return (s || '').slice(0, 10); }
	// Copy of the EvmCore.isRunning rule: local date, with a 5am tail after the last day.
	var now = new Date(), today = ymd(now);
	var s = day(el.getAttribute('data-start')), e = day(el.getAttribute('data-end')) || s;
	var tail = ymd(new Date(now.getTime() - 5 * 3600000));
	var running = !!s && today >= s && (today <= e || tail <= e);
	if (el.hasAttribute('hidden') && running) el.removeAttribute('hidden');
	if (s && e > s && running) {
		// Day N uses the board day (now - 5h), like the server's dismiss key, so 00:30 is still yesterday.
		var bday = tail < s ? s : tail;
		var d0 = new Date(s + 'T12:00:00'), d1 = new Date(e + 'T12:00:00'), dn = new Date((bday > e ? e : bday) + 'T12:00:00');
		var total = Math.round((d1 - d0) / 86400000) + 1, n = Math.round((dn - d0) / 86400000) + 1;
		var slot = el.querySelector('.evm-prompt-day');
		if (slot && n >= 1 && n <= total) slot.textContent = ' \u00b7 Day ' + n + ' of ' + total;
	}
	var btn = el.querySelector('.evm-prompt-close');
	btn.addEventListener('click', function () {
		var container = document.getElementById('theme_container');
		if (container && el.contains(document.activeElement)) {
			container.setAttribute('tabindex', '-1');
			container.focus();
		}
		var key = el.getAttribute('data-key');
		el.remove();
		var st = document.getElementById('evm-prompt-status');
		if (st) st.textContent = 'Event Mode prompt hidden for today.';
		var fd = new FormData();
		fd.append('Key', key);
		try { fetch('<?= UIR ?>EventModeAjax/dismiss', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }); } catch (x) {}
	});
})();
</script>
<?php endif; ?>
