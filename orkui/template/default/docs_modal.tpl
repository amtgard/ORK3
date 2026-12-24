<?php
/* ORK Documentation viewer. Only the small shell below is part of every page: the
   styles (style/orkdoc.css) and logic (script/orkdoc.js) are separate files the browser
   caches, and the articles (script/orkdoc-data.js) load on demand. */
$_orkdocV = function ($rel) { return HTTP_TEMPLATE . $rel . '?v=' . filemtime(DIR_TEMPLATE . $rel); };
?>
<!-- ORK Documentation Modal -->
<style>.orkdoc-overlay{display:none}</style>
<link type="text/css" rel="stylesheet" href="<?= $_orkdocV('default/style/orkdoc.css') ?>" />
<div class="orkdoc-overlay" id="orkdoc-overlay">
	<div class="orkdoc-container">
		<!-- Header -->
		<div class="orkdoc-header">
			<div class="orkdoc-header-left">
				<button class="orkdoc-mobile-toggle" id="orkdoc-mobile-toggle" onclick="orkDocToggleSidebar()" title="Toggle navigation">
					<i class="fas fa-bars"></i>
				</button>
				<span class="orkdoc-header-icon"><i class="fas fa-book"></i></span>
				<span class="orkdoc-header-title">ORK Documentation</span>
			</div>
			<button class="orkdoc-header-close" onclick="orkDocClose()" title="Close (Esc)">
				<i class="fas fa-times"></i>
			</button>
		</div>

		<!-- Body -->
		<div class="orkdoc-body">
			<!-- Sidebar -->
			<div class="orkdoc-sidebar" id="orkdoc-sidebar">
				<div class="orkdoc-search-wrap">
					<span class="orkdoc-search-icon"><i class="fas fa-search"></i></span>
					<input type="text" class="orkdoc-search" id="orkdoc-search" placeholder="Search documentation..." autocomplete="off" />
				</div>
				<div class="orkdoc-nav" id="orkdoc-nav">
					<!-- Populated by JS -->
				</div>
			</div>

			<!-- Main content -->
			<div class="orkdoc-main" id="orkdoc-main">
				<!-- Populated by JS -->
			</div>
		</div>
	</div>
</div>

<script>
/* orkdoc.js is deferred. Until it runs, remember any request to open the docs so a very
   early click is not lost; the real orkDocOpen replaces this and replays the last one. */
window.ORKDOC_CFG = { contentSrc: <?= json_encode($_orkdocV('default/script/orkdoc-data.js'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?> };
window.ORKDOC_Q = [];
window.orkDocOpen = function(articleId, anchorId) { if (window.ORKDOC_Q) window.ORKDOC_Q.push([articleId, anchorId]); };
</script>
<script src="<?= $_orkdocV('default/script/orkdoc.js') ?>" defer></script>
