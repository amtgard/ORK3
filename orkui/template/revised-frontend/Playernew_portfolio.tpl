<?php
/* =============================================
   Artisan Portfolio (Player/portfolio/{id}): items an artisan made for others or
   themselves. Public. $Portfolio = {MundaneId, Persona, IsOwn, Items[], Total,
   HasMore, NextOffset, Pending[], CanApprove, Hidden[], HiddenCount}. The cards are drawn by
   script/artisan-portfolio.js from the JSON below; Items have the same shape
   PlayerAjax/portfolio_items returns for "Show more". Pending (tags waiting for
   approval) and Hidden (items the artisan keeps out of the portfolio) are filled
   only for the player, or a Legend's manager.
   ============================================= */
$_apId      = $Portfolio['MundaneId'];
$_apPersona = $Portfolio['Persona'];
$_apOwn     = $Portfolio['IsOwn'];
$_apTotal   = $Portfolio['Total'];
$_apApprove = $Portfolio['CanApprove'];
$_apPending = $Portfolio['Pending'];
$_apHiddenN = $Portfolio['HiddenCount'];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<div class="pn-hero">
	<div class="pn-hero-content">
		<div class="pn-hero-info">
			<div class="pn-breadcrumb">
				<a class="pn-crumb" href="<?= UIR ?>Player/profile/<?= $_apId ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> <?= htmlspecialchars($_apPersona) ?></a>
			</div>
			<h1 class="pn-persona pn-ai-persona">Artisan Portfolio <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Award Photos &amp; Artisan Portfolios in the ORK help library." aria-label="Learn more about Award Photos &amp; Artisan Portfolios in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('artisan-portfolio')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h1>
			<div class="pn-hero-subline">Made by <?= htmlspecialchars($_apPersona) ?> &bull; <span id="pn-ap-count"><?= $_apTotal ?> <?= $_apTotal === 1 ? 'item' : 'items' ?></span></div>
		</div>
		<?php if ($_apOwn): ?>
		<div class="pn-hero-actions">
			<button type="button" class="pn-btn pn-btn-white" id="pn-ap-add"><i class="fas fa-camera"></i> Add photo</button>
		</div>
		<?php endif; ?>
	</div>
</div>

<?php if ($_apPending): ?>
<section class="pn-card pn-ai-pending" id="pn-ap-pending" aria-labelledby="pn-ap-pending-h">
	<h4 id="pn-ap-pending-h" tabindex="-1"><i class="fas fa-clock" aria-hidden="true"></i> Waiting for <?= $_apOwn ? 'your ' : '' ?>approval</h4>
	<p class="pn-ai-note">
		<?php if ($_apOwn): ?>
		Only you and the people who manage a photo can see your tag until you approve it.
		<?php else: ?>
		These stay out of <?= htmlspecialchars($_apPersona) ?>&rsquo;s portfolio until approved.
		<?php endif; ?>
	</p>
	<ul class="pn-ai-portfolio" id="pn-ap-pending-grid"></ul>
</section>
<?php endif; ?>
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
<p class="pn-ai-status" role="status" id="pn-ap-status"></p>
<?php if ($_apApprove): ?>
<details class="pn-card pn-ai-hidden" id="pn-ap-hidden"<?= $_apHiddenN ? '' : ' hidden' ?>>
	<summary id="pn-ap-hidden-h">Hidden (<?= $_apHiddenN ?>)</summary>
	<p class="pn-ai-note">Left out of <?= $_apOwn ? 'your' : htmlspecialchars($_apPersona) . '&rsquo;s' ?> portfolio. The credit on awards, recommendations and other portfolios is unchanged.</p>
	<ul class="pn-ai-portfolio" id="pn-ap-hidden-grid"></ul>
</details>
<?php endif; ?>

<?php include __DIR__ . '/_award_info_modal.tpl'; ?>
<script type="application/json" id="pn-ap-data"><?= json_encode([
	'MundaneId'  => $_apId,
	'Persona'    => $_apPersona,
	'IsOwn'      => $_apOwn,
	'Items'      => $Portfolio['Items'],
	'Pending'    => $_apPending,
	'Hidden'      => $Portfolio['Hidden'],
	'HiddenCount' => $_apHiddenN,
	'Total'      => $_apTotal,
	'HasMore'    => $Portfolio['HasMore'],
	'NextOffset' => $Portfolio['NextOffset'],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/artisan-portfolio.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/artisan-portfolio.js') ?>"></script>
