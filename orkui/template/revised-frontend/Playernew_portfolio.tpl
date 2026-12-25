<?php
/* =============================================
   Artisan Portfolio (Player/portfolio/{id}): items an artisan made for others or
   themselves. Public. $Portfolio = {MundaneId, Persona, IsOwn, Items[], Total,
   HasMore, NextOffset}. The cards are drawn by script/artisan-portfolio.js from the
   JSON below, the same shape PlayerAjax/portfolio_items returns for "Show more".
   ============================================= */
$_apId      = (int) ($Portfolio['MundaneId'] ?? 0);
$_apPersona = (string) ($Portfolio['Persona'] ?? '');
$_apOwn     = !empty($Portfolio['IsOwn']);
$_apTotal   = (int) ($Portfolio['Total'] ?? 0);
// Kind only decides a manager's controls (is the owner's tag fixed?): it stays out
// of the page for everyone else.
$_apItems = array_map(function ($it) {
	if (empty($it['ViewerCanDelete'])) {
		unset($it['Kind']);
	}
	return $it;
}, array_values($Portfolio['Items'] ?? []));
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<div class="pn-hero">
	<div class="pn-hero-content">
		<div class="pn-hero-info">
			<div class="pn-breadcrumb">
				<a class="pn-crumb" href="<?= UIR ?>Player/profile/<?= $_apId ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> <?= htmlspecialchars($_apPersona) ?></a>
			</div>
			<h1 class="pn-persona pn-ai-persona">Artisan Portfolio</h1>
			<div class="pn-hero-subline">Made by <?= htmlspecialchars($_apPersona) ?> &bull; <span id="pn-ap-count"><?= $_apTotal ?> <?= $_apTotal === 1 ? 'item' : 'items' ?></span></div>
		</div>
		<?php if ($_apOwn): ?>
		<div class="pn-hero-actions">
			<button type="button" class="pn-btn pn-btn-white" id="pn-ap-add"><i class="fas fa-camera"></i> Add photo</button>
		</div>
		<?php endif; ?>
	</div>
</div>

<div class="pn-card pn-ai-portfolio-empty" id="pn-ap-empty"<?= $_apTotal ? ' hidden' : '' ?>>
	<p class="pn-empty">
		<?php if ($_apOwn): ?>
		Your portfolio is empty. Use &ldquo;Add photo&rdquo; to show something you made. Photos you are tagged in on awards, and on recommendations once they are granted, appear here too.
		<?php else: ?>
		<?= htmlspecialchars($_apPersona) ?> has no portfolio items yet.
		<?php endif; ?>
	</p>
</div>

<ul class="pn-ai-portfolio" id="pn-ap-grid"></ul>
<p class="pn-ai-empty pn-ai-error" id="pn-ap-error" role="alert" hidden></p>
<div class="pn-ai-portfolio-more"><button type="button" class="pn-btn pn-btn-secondary" id="pn-ap-more" hidden>Show more</button></div>

<?php include __DIR__ . '/_award_info_modal.tpl'; ?>
<script type="application/json" id="pn-ap-data"><?= json_encode([
	'MundaneId'  => $_apId,
	'Persona'    => $_apPersona,
	'Items'      => $_apItems,
	'Total'      => $_apTotal,
	'HasMore'    => !empty($Portfolio['HasMore']),
	'NextOffset' => (int) ($Portfolio['NextOffset'] ?? 0),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/artisan-portfolio.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/artisan-portfolio.js') ?>"></script>
