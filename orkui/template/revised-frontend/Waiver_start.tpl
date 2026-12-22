<?php
	$OrgName     = $OrgName     ?? '';
	$KingdomName = $KingdomName ?? '';
	$LoginUrl    = $LoginUrl    ?? UIR;
	$_h = static function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<style>
/* Waiver start page (wvt-) */
.wvt-wrap { max-width: 480px; margin: 32px auto; background: var(--ork-card-bg); border-radius: 12px; box-shadow: 0 4px 24px rgba(0,0,0,0.12); overflow: hidden; }
.wvt-header { background: linear-gradient(135deg, #276749 0%, #1a4a30 100%); padding: 28px 32px 24px; color: #fff; text-align: center; }
.wvt-eyebrow { font-size: 11px; font-weight: 700; letter-spacing: 0.12em; text-transform: uppercase; opacity: 0.75; margin-bottom: 6px; }
.wvt-header h1 { margin: 0; font-size: 26px; font-weight: 800; background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: 0 2px 6px rgba(0,0,0,0.25); color: #fff; line-height: 1.15; }
.wvt-body { padding: 26px 32px 30px; color: #2d3748; font-size: 14px; line-height: 1.55; text-align: center; }
.wvt-btn { display: block; padding: 13px; background: #276749; color: #fff !important; border-radius: 8px; font-size: 16px; font-weight: 600; text-decoration: none; margin: 18px 0 14px; touch-action: manipulation; }
.wvt-btn:hover { background: #22543d; }
.wvt-hint { font-size: 12px; color: #718096; margin: 0; }
@media (max-width: 560px) {
	.wvt-wrap { margin: 0; border-radius: 0; box-shadow: none; min-height: 100vh; }
	.wvt-header { padding: 20px 20px 16px; }
	.wvt-body { padding: 20px; }
}
html[data-theme="dark"] .wvt-wrap { background: var(--ork-card-bg, #2d3748); box-shadow: 0 4px 24px rgba(0,0,0,0.4); }
html[data-theme="dark"] .wvt-body { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .wvt-btn { background: #38a169; }
html[data-theme="dark"] .wvt-btn:hover { background: #48bb78; }
html[data-theme="dark"] .wvt-hint { color: var(--ork-text-muted, #a0aec0); }
</style>

<div class="wvt-wrap">
	<div class="wvt-header">
		<div class="wvt-eyebrow">Sign your waiver</div>
		<h1><i class="fas fa-file-signature" style="margin-right:8px"></i><?= $_h($OrgName) ?></h1>
	</div>
	<div class="wvt-body">
		<p>Sign in to your ORK account to sign the <?= $_h($KingdomName !== '' ? $KingdomName : $OrgName) ?> waiver.</p>
		<a class="wvt-btn" href="<?= $_h($LoginUrl) ?>">Log in to sign</a>
		<p class="wvt-hint">New player? Ask a park officer for a registration link.</p>
	</div>
</div>
