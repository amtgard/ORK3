<?php
/** Placeholder for ApiDocs/legacy and ApiDocs/migration until Phase 5. */
?>
<style>
.ad-ph { margin-top: 3px; padding: 24px; border: 1px solid var(--ork-border); border-radius: 8px; background: var(--ork-card-bg); color: var(--ork-text); }
.ad-ph h2 { margin: 0 0 8px; padding: 0; font-size: 20px; color: var(--ork-text); background: none; text-shadow: none; border: 0; border-radius: 0; }
html[data-theme="dark"] .ad-ph h2 { background: none; border: 0; }
.ad-ph p { margin: 0 0 10px; color: var(--ork-text-secondary); }
</style>
<div class="ad-ph">
	<h2><?= htmlspecialchars($PlaceholderTitle, ENT_QUOTES) ?></h2>
	<p><?= htmlspecialchars($PlaceholderText, ENT_QUOTES) ?></p>
	<p><a href="<?= UIR ?>ApiDocs"><i class="fas fa-code"></i> Back to the API v2 explorer</a></p>
</div>
