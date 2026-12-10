<?php
/**
 * In-app API v2 documentation explorer (F-26). RapiDoc 12.3.0, vendored, SRI-checked, no CDN (U13).
 * Backend: Controller_ApiDocs. The spec is the live generated file, streamed by ApiDocs/spec, so a
 * new or changed endpoint appears with no manual step. No third-party script is loaded (F-33 flag
 * set by the controller). Access is an ORK login: a speed bump against drive-by scanning, not a
 * security control. The viewer's website session token is never written into this page.
 *
 * Updating RapiDoc: npm run copy-rapidoc, then paste the printed hash in both places below.
 */
$__ad_js = HTTP_TEMPLATE . 'revised-frontend/script/vendor/rapidoc-12.3.0-min.js';
?>
<!-- rapidoc-sha384: sha384-S5ZG1cqyA8SXophSSiuuMlk9ZII5MrWFW8TMtQOQUsVPjP4O9+KNnJvaD1CDhRJA -->
<style>
.ad-root { margin-top: 3px; }
.ad-banner { display: flex; gap: 10px; align-items: flex-start; padding: 10px 14px; margin-bottom: 8px; border-radius: 8px;
    background: var(--ork-alert-warning-bg); border: 1px solid var(--ork-alert-warning-border); color: var(--ork-alert-warning-text); font-size: 13px; line-height: 1.45; }
.ad-banner i { margin-top: 2px; }
.ad-banner code { font-size: 12px; }
.ad-frame { border: 1px solid var(--ork-border); border-radius: 8px; overflow: hidden; background: var(--ork-card-bg); }
rapi-doc { display: block; width: 100%; height: calc(100vh - 190px); min-height: 520px; }
@media (max-width: 700px) { rapi-doc { height: calc(100vh - 150px); } }
</style>
<div class="ad-root">
	<div class="ad-banner" role="note">
		<i class="fas fa-exclamation-triangle"></i>
		<div><strong>Try it runs against live data on this site.</strong> Calls go to this server only. Public operations such as <code>GET /v2/ping</code> need no key<?php if ($DocsKey === '') : ?>; for anything else paste your own application key (<code>ork_pk_&hellip;</code> or <code>ork_sk_&hellip;</code>) and sign in with <code>POST /v2/sessions</code> to get a token. Nothing is saved in your browser. ORK admins issue keys under Admin &rarr; API Keys<?php else : ?>, and a built-in docs key is already filled in. For private data paste your own key and obtain a token with <code>POST /v2/sessions</code>. Nothing is saved in your browser<?php endif; ?>.</div>
	</div>
	<div class="ad-frame">
		<rapi-doc id="ad-rapidoc"
			spec-url="<?= htmlspecialchars($SpecUrl, ENT_QUOTES) ?>"
			render-style="read"
			allow-spec-url-load="false"
			allow-spec-file-load="false"
			allow-server-selection="false"
			persist-auth="false"
			api-key-name="X-Ork-Key"
			api-key-location="header"
<?php if ($DocsKey !== '') : ?>
			api-key-value="<?= htmlspecialchars($DocsKey, ENT_QUOTES) ?>"
<?php endif; ?>
			allow-try="true"
			show-header="false"
			schema-style="table"
			sort-tags="false"
			sort-endpoints-by="none"></rapi-doc>
	</div>
</div>
<script>
(function () {
	var el = document.getElementById('ad-rapidoc');
	if (!el) return;
	// Try-it calls the page's own origin, never the production URL listed in the spec's servers.
	// RapiDoc 12 uses server-url only when default-api-server names the same URL; without it the
	// spec's own production server is selected and Try-it would call production (CSP then blocks it).
	el.setAttribute('server-url', location.origin + '/api');
	el.setAttribute('default-api-server', location.origin + '/api');
	var root = document.documentElement;
	function tok(name, fallback) {
		var v = getComputedStyle(root).getPropertyValue(name).trim();
		return v || fallback;
	}
	function applyTheme() {
		var dark = root.getAttribute('data-theme') === 'dark';
		var map = {
			'--background': tok('--ork-card-bg', dark ? '#2d3748' : '#fff'),
			'--foreground': tok('--ork-text', dark ? '#e2e8f0' : '#2d3748'),
			'--card': tok('--ork-bg-inset', dark ? '#2d3748' : '#f3f5f8'),
			'--card-foreground': tok('--ork-text', '#2d3748'),
			'--muted': tok('--ork-bg-secondary', '#f3f5f8'),
			'--muted-foreground': tok('--ork-text-secondary', '#4a5568'),
			'--border': tok('--ork-border', '#d3dae3'),
			'--input': tok('--ork-input-border', '#c3ccd7'),
			'--primary': tok('--ork-link', '#2b6cb0'),
			'--primary-foreground': dark ? '#1a202c' : '#ffffff',
			'--ring': tok('--ork-link-bright', '#4299e1'),
			'--sidebar': tok('--ork-bg-secondary', '#f3f5f8'),
			'--sidebar-foreground': tok('--ork-text', '#2d3748'),
			'--sidebar-border': tok('--ork-border', '#d3dae3'),
			'--sidebar-accent': tok('--ork-bg-tertiary', '#e9edf2'),
			'--sidebar-accent-foreground': tok('--ork-text', '#2d3748'),
			'--sidebar-primary': tok('--ork-link', '#2b6cb0'),
			'--font-sans': "'Open Sans', system-ui, -apple-system, 'Segoe UI', sans-serif",
			'--font-mono': "ui-monospace, Menlo, Consolas, monospace"
		};
		for (var k in map) { if (map.hasOwnProperty(k)) el.style.setProperty(k, map[k]); }
		el.setAttribute('color-scheme', dark ? 'dark' : 'light');
	}
	applyTheme();
	try {
		new MutationObserver(applyTheme).observe(root, { attributes: true, attributeFilter: ['data-theme'] });
	} catch (e) {}
})();
</script>
<script type="module" src="<?= $__ad_js ?>" integrity="sha384-S5ZG1cqyA8SXophSSiuuMlk9ZII5MrWFW8TMtQOQUsVPjP4O9+KNnJvaD1CDhRJA" crossorigin="anonymous"></script>
