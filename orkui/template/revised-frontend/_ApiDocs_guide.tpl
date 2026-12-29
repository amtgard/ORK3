<?php
/* -----------------------------------------------
   Shared layout of the two Markdown-backed ApiDocs pages (V-08 legacy reference, V-09 migration
   guide): hero, deprecation banner, sticky contents rail, the rendered guide, and an optional
   slot for the page's own DataTables list. Plain PHP, no third-party script. Inputs (set by the
   including template before the include):
     $ad_title, $ad_sub, $ad_icon   hero text and FontAwesome icon name
     $ad_slot                       optional closure that echoes markup after the guide text
     $ad_slot_toc                   optional {id, text} of the slot's section, added to the contents
     $ad_toc_h2_only                optional: list only the h2 sections in the contents
   Variables from Controller_ApiDocs: $GuideHtml, $GuideToc, $GuideUpdated, $Error, $Deprecation.
   The h1 in the Markdown is dropped: the hero carries the title.
   ----------------------------------------------- */
$adgHtml    = (string) preg_replace('#^\s*<h1>.*?</h1>#s', '', (string) ($GuideHtml ?? ''), 1);
$adgToc     = is_array($GuideToc ?? null) ? $GuideToc : [];
$adgUpdated = !empty($GuideUpdated) ? gmdate('M j, Y', (int) $GuideUpdated) : '';
$adgError   = isset($Error) ? trim((string) $Error) : '';
$adgDep     = is_array($Deprecation ?? null) ? $Deprecation : ['configured' => false, 'at' => null];
$adgSlot    = $ad_slot ?? null;
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<style>
.ad-doc-root { margin-top: 3px; }
/* Deprecation banner */
.ad-dep { display: flex; gap: 10px; align-items: flex-start; padding: 10px 14px; margin: 0 0 14px; border-radius: 8px; font-size: 13px; line-height: 1.45;
    background: var(--ork-alert-warning-bg); border: 1px solid var(--ork-alert-warning-border); color: var(--ork-alert-warning-text); }
.ad-dep i { margin-top: 2px; }
/* Layout: sticky contents rail + reading column. */
.ad-layout { display: grid; grid-template-columns: 250px minmax(0, 1fr); gap: 28px; align-items: start; }
.ad-toc { position: sticky; top: 76px; max-height: calc(100vh - 96px); overflow-y: auto; }
.ad-toc-title { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .07em; color: var(--ork-text-on-ground); margin: 0; }
.ad-toc ol { list-style: none; margin: 8px 0 0; padding: 0; border-left: 2px solid var(--ork-border); }
.ad-toc li { margin: 0; }
.ad-toc a { display: block; padding: 5px 12px; margin-left: -2px; border-left: 2px solid transparent; font-size: 13px; line-height: 1.35; color: var(--ork-text-secondary); text-decoration: none; overflow-wrap: anywhere; }
.ad-toc li.ad-sub a { padding-left: 24px; font-size: 12px; }
.ad-toc a:hover { color: var(--ork-text); text-decoration: none; }
.ad-toc a.ad-current { color: #2b6cb0; border-left-color: #2b6cb0; font-weight: 700; }
html[data-theme="dark"] .ad-toc a.ad-current { color: var(--ork-link-bright); border-left-color: var(--ork-link-bright); }
.ad-doc { background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 10px; box-shadow: var(--ork-shadow-card); padding: 28px 36px 36px; min-width: 0; }
.ad-md { font-size: 15px; line-height: 1.6; color: var(--ork-text); }
.ad-md p, .ad-md ul, .ad-md ol, .ad-md blockquote, .ad-md pre { max-width: 84ch; }
/* orkui.css styles every bare heading as a grey pill; the guide wants plain document headings, repeated for dark mode. */
.ad-md h2, .ad-md h3, .ad-md h4, .ad-slot h2,
html[data-theme="dark"] .ad-md h2, html[data-theme="dark"] .ad-md h3, html[data-theme="dark"] .ad-md h4, html[data-theme="dark"] .ad-slot h2 {
    background: none; border: 0; border-radius: 0; padding: 0; box-shadow: none; text-shadow: none;
    color: var(--ork-text); font-family: var(--ork-font-heading); line-height: 1.3; overflow-wrap: anywhere; scroll-margin-top: 80px;
}
.ad-md h2, .ad-slot h2 { font-size: 21px; margin: 36px 0 12px; padding-bottom: 8px; border-bottom: 1px solid var(--ork-border); }
.ad-md h3 { font-size: 16px; margin: 28px 0 8px; font-family: ui-monospace, Menlo, Consolas, monospace; }
.ad-md > h2:first-child { margin-top: 0; }
.ad-md p, .ad-slot p { margin: 0 0 12px; text-align: left; }
.ad-md ul, .ad-md ol { margin: 8px 0 14px; padding-left: 24px; }
.ad-md li { margin-bottom: 6px; }
.ad-md a, .ad-slot a { color: #2b6cb0; }
html[data-theme="dark"] .ad-md a, html[data-theme="dark"] .ad-slot a { color: var(--ork-link-bright); }
.ad-md strong { color: var(--ork-text); }
.ad-md code, .ad-slot code { background: var(--ork-bg-secondary); color: var(--ork-text); padding: 1px 5px; border-radius: 4px; font-size: .92em; overflow-wrap: anywhere; }
.ad-md pre { background: var(--ork-bg-secondary); border: 1px solid var(--ork-border); border-radius: 6px; padding: 10px 12px; overflow-x: auto; }
.ad-md pre code { background: none; padding: 0; }
.ad-md table { border-collapse: collapse; width: 100%; margin: 12px 0 18px; font-size: 13px; }
.ad-md th, .ad-md td { border: 1px solid var(--ork-border); padding: 7px 9px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
.ad-md th { background: var(--ork-bg-secondary); font-weight: 700; color: var(--ork-text); }
.ad-md td { color: var(--ork-text); }
.ad-md .ad-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; margin: 12px 0 18px; }
.ad-md .ad-table-wrap table { margin: 0; min-width: 560px; }
.ad-md .ad-anchor { margin-left: 8px; font-size: .75em; color: var(--ork-text-secondary); text-decoration: none; opacity: 0; transition: opacity .15s; }
.ad-md h2:hover .ad-anchor, .ad-md h3:hover .ad-anchor, .ad-md .ad-anchor:focus { opacity: 1; }
@media (hover: none) { .ad-md .ad-anchor { opacity: .7; padding: 4px; } }
.ad-md h2:target, .ad-md h3:target { animation: ad-flash 1.6s ease-out; }
@keyframes ad-flash { from { background: rgba(66,153,225,0.25); } to { background: transparent; } }
@media (max-width: 900px) {
    .ad-layout { grid-template-columns: 1fr; gap: 16px; }
    .ad-toc { position: static; max-height: none; overflow: visible; }
    .ad-toc details { background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 10px; padding: 10px 14px; }
    .ad-toc summary { cursor: pointer; font-weight: 700; font-size: 14px; min-height: 44px; display: flex; align-items: center; gap: 8px; }
    .ad-toc a { min-height: 44px; display: flex; align-items: center; }
    .ad-doc { padding: 20px 14px 28px; }
    .ad-md h2, .ad-slot h2 { font-size: 19px; margin-top: 28px; }
    .ad-slot { min-width: 0; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .ad-slot table.dataTable { width: max-content !important; min-width: 100%; }
}
@media (min-width: 901px) {
    .ad-toc summary { list-style: none; pointer-events: none; }
    .ad-toc summary::-webkit-details-marker { display: none; }
    .ad-toc summary .ad-toc-chevron { display: none; }
}
</style>

<div class="cp-hero">
	<div class="cp-hero-content">
		<div class="cp-hero-icon"><i class="fas fa-<?= htmlspecialchars($ad_icon ?? 'book', ENT_QUOTES) ?>"></i></div>
		<div class="cp-hero-info">
			<h1 class="cp-hero-title"><?= htmlspecialchars($ad_title ?? 'API documentation') ?></h1>
			<div class="cp-hero-sub"><?= htmlspecialchars($ad_sub ?? '') ?></div>
			<div class="cp-hero-badges">
				<span class="cp-hero-badge" data-tip="v1 keeps working. No retirement date has been set."><i class="fas fa-hourglass-half"></i> v1 deprecated</span>
<?php if ($adgUpdated !== '') : ?>
				<span class="cp-hero-badge"><i class="fas fa-clock"></i> Updated <?= htmlspecialchars($adgUpdated) ?></span>
<?php endif; ?>
				<a class="cp-hero-badge" href="<?= UIR ?>ApiDocs" style="text-decoration:none"><i class="fas fa-code"></i> API v2 explorer</a>
			</div>
		</div>
	</div>
</div>

<div class="ad-doc-root">
	<div class="ad-dep" role="note">
		<i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
		<div>
			<strong>API v1 is deprecated.</strong> It keeps working and its responses have not changed.
<?php if (!empty($adgDep['configured']) && !empty($adgDep['at'])) : ?>
			It was marked deprecated on <strong><?= htmlspecialchars(gmdate('F j, Y', (int) $adgDep['at'])) ?></strong> (UTC).
<?php endif; ?>
			<strong>No retirement date has been set.</strong> If one is ever chosen it will be announced in advance.
		</div>
	</div>

<?php if ($adgError !== '') : ?>
	<div class="ad-dep"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><div><?= htmlspecialchars($adgError) ?></div></div>
<?php else : ?>
	<div class="ad-layout">
		<nav class="ad-toc" aria-label="On this page">
			<details id="ad-toc-details">
				<summary><i class="fas fa-list ad-toc-chevron" aria-hidden="true"></i> <span class="ad-toc-title">On this page</span></summary>
				<ol id="ad-toc-list">
<?php foreach ($adgToc as $t) : ?>
<?php if (!empty($ad_toc_h2_only) && (int) $t['level'] !== 2) { continue; } ?>
					<li class="<?= (int) $t['level'] === 3 ? 'ad-sub' : '' ?>"><a href="#<?= htmlspecialchars($t['id']) ?>"><?= htmlspecialchars($t['text']) ?></a></li>
<?php endforeach; ?>
<?php if ($adgSlot !== null && !empty($ad_slot_toc)) : ?>
					<li><a href="#<?= htmlspecialchars($ad_slot_toc['id']) ?>"><?= htmlspecialchars($ad_slot_toc['text']) ?></a></li>
<?php endif; ?>
				</ol>
			</details>
		</nav>

		<article class="ad-doc">
			<div class="ad-md" id="ad-md"><?= $adgHtml ?></div>
<?php if ($adgSlot !== null) : ?>
			<div class="ad-slot" id="ad-slot"><?php $adgSlot(); ?></div>
<?php endif; ?>
		</article>
	</div>
<?php endif; ?>
</div>

<script>
(function () {
	var md = document.getElementById('ad-md');
	if (!md) return;
	// Contents: always open beside the text on desktop; a collapsed, tappable list above it on phones.
	var det = document.getElementById('ad-toc-details');
	function tocMode() { if (det && window.innerWidth > 900) det.open = true; }
	tocMode();
	window.addEventListener('resize', tocMode);
	// Wide tables scroll inside a wrapper on narrow screens.
	Array.prototype.forEach.call(md.querySelectorAll('table'), function (t) {
		var w = document.createElement('div');
		w.className = 'ad-table-wrap';
		t.parentNode.insertBefore(w, t);
		w.appendChild(t);
	});
	// Hover anchor on each heading: the link people paste into chat.
	var heads = Array.prototype.slice.call(md.querySelectorAll('h2[id], h3[id]'));
	heads.forEach(function (h) {
		var a = document.createElement('a');
		a.className = 'ad-anchor';
		a.href = '#' + h.id;
		a.setAttribute('aria-label', 'Link to this section');
		a.innerHTML = '<i class="fas fa-link" aria-hidden="true"></i>';
		h.appendChild(a);
	});
	// Contents rail: highlight the section in view.
	var links = {};
	Array.prototype.forEach.call(document.querySelectorAll('#ad-toc-list a'), function (a) { links[a.getAttribute('href').slice(1)] = a; });
	var current = null;
	function setCurrent(id) {
		if (id === current) return;
		if (current && links[current]) links[current].classList.remove('ad-current');
		current = id;
		if (links[id]) links[id].classList.add('ad-current');
	}
	function onScroll() {
		var line = 96, pick = heads.length ? heads[0].id : null;
		for (var i = 0; i < heads.length; i++) {
			if (heads[i].getBoundingClientRect().top <= line) pick = heads[i].id; else break;
		}
		if (pick) setCurrent(pick);
	}
	window.addEventListener('scroll', onScroll, { passive: true });
	onScroll();
})();
</script>
