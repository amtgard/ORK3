<?php
/**
 * Survey settings modal, shared by the builder and the survey list. The panel
 * is painted by script/survey-settings.js; this file is its shell, its styles
 * and its configuration. Include once per page after survey.css and
 * _survey_credit_modal.tpl (the Bonus credit section mounts that panel), with
 * $SurveyCsrf set. Open it with SvSettings.open({surveyId, section}).
 *
 * Needs flatpickr and survey-scope-picker.js on the page.
 */
$_svsFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<div class="svs-modal sv-scope" id="svs-modal" hidden>
	<div class="svs-panel" role="dialog" aria-modal="true" aria-labelledby="svs-title" id="svs-panel">
		<div class="svs-head">
			<div class="svs-heading">
				<div class="svs-title" id="svs-title" role="heading" aria-level="2">Survey settings</div>
				<div class="svs-sub" id="svs-sub"></div>
			</div>
			<span class="svs-state" id="svs-state" role="status" aria-live="polite"></span>
			<button type="button" class="svs-close" id="svs-close" aria-label="Close settings"><i class="fas fa-xmark" aria-hidden="true"></i></button>
		</div>
		<div class="svs-note" id="svs-note" hidden></div>
		<div class="svs-body">
			<nav class="svs-nav" id="svs-nav" aria-label="Settings sections"></nav>
			<div class="svs-panes svb-settings" id="svb-settings"></div>
		</div>
		<!-- Asks before a change that reaches people right away, and before
		     closing over a change that was refused. Cancel first, as in the
		     builder's own confirm strip. -->
		<div class="svs-ask" id="svs-ask" role="alertdialog" aria-labelledby="svs-ask-text" hidden>
			<span class="svs-ask-text" id="svs-ask-text"></span>
			<button type="button" class="sv-btn" id="svs-ask-no">Cancel</button>
			<button type="button" class="sv-btn sv-btn-primary" id="svs-ask-yes">Continue</button>
		</div>
	</div>
</div>
<script>
window.SvSettingsConfig = {
	uir:       <?= json_encode(UIR, $_svsFlags) ?>,
	csrf:      <?= json_encode((string) ($SurveyCsrf ?? ''), $_svsFlags) ?>,
	shareBase: <?= json_encode(HTTP_UI_REMOTE . 'index.php?Route=Survey/s/', $_svsFlags) ?>,
	previewBase: <?= json_encode(HTTP_UI_REMOTE . 'index.php?Route=Survey/preview/', $_svsFlags) ?>
};
</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/survey-settings.js?v=<?= filemtime(__DIR__ . '/script/survey-settings.js') ?>"></script>
