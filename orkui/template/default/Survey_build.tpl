<?php
/**
 * Survey_build.tpl — the survey builder (spec §7 "Builder").
 *
 * PLAIN PHP, never Smarty. Controller_Survey::build() sets:
 *   $SurveyId  int
 *   $Survey    the Survey::get() envelope: Status, Error, Survey, Pages,
 *              Questions (each with Options), Images (each with Url), Locked
 *   $Error     set instead when the survey is missing
 *
 * The envelope is normalised here into the same lowercase WIRE shape that
 * SurveyAjax/get returns, so survey-build.js sees one shape whether the data
 * came from this bootstrap or from a later re-fetch.
 *
 * The canvas IS the editor: there is no palette and no content inspector.
 * The page wears the standard Reports shell (spec §7 "Builder"):
 *
 *   .rp-root > .rp-header
 *            > .svb-facts (what the headline settings are; each opens them)
 *            > .rp-body > .rp-main     (the canvas column: welcome, pages, thank-you)
 *                       > .svb-toc     (sticky outline, on screens wide enough)
 *
 * Settings open in the modal this page shares with the survey list
 * (_survey_settings_modal.tpl).
 */

if (!empty($Error)) {
	echo '<div class="rp-root"><div class="sv-notice sv-notice-error" style="margin:20px;">'
		. htmlspecialchars($Error) . '</div></div>';
	return;
}

$_svSurvey = $Survey['Survey'] ?? [];
$_svLocked = !empty($Survey['Locked']);
$_svStatus = (string) ($_svSurvey['status'] ?? 'draft');

$_svQuestions = [];
foreach ($Survey['Questions'] ?? [] as $_q) {
	$_q['options'] = $_q['Options'] ?? [];
	unset($_q['Options']);
	$_svQuestions[] = $_q;
}

$_svImages = [];
foreach ($Survey['Images'] ?? [] as $_img) {
	$_img['url'] = $_img['Url'] ?? '';
	unset($_img['Url']);
	$_svImages[] = $_img;
}

$_svBoot = [
	'survey'    => $_svSurvey,
	'pages'     => $Survey['Pages'] ?? [],
	'questions' => $_svQuestions,
	'images'    => $_svImages,
	'locked'    => $_svLocked,
	'edit_available' => (bool) ($Survey['EditAvailable'] ?? true),
];

$_svScopeType = (string) ($_svSurvey['scope_type'] ?? 'kingdom');
$_svScopeIcon = $_svScopeType === 'park' ? 'fa-campground' : ($_svScopeType === 'ork' ? 'fa-globe' : 'fa-crown');
$_svScopeWord = $_svScopeType === 'park' ? 'Park' : ($_svScopeType === 'ork' ? 'All of Amtgard' : 'Kingdom');
$_svShareLink = HTTP_UI_REMOTE . 'index.php?Route=Survey/s/' . rawurlencode((string) ($_svSurvey['slug'] ?? ''));
$_svCreatorId   = (int) ($_svSurvey['CreatorId'] ?? 0);
$_svCreatorName = (string) ($_svSurvey['CreatorPersona'] ?? '');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/survey.css?v=<?= filemtime(__DIR__ . '/style/survey.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/survey-settings.css?v=<?= filemtime(__DIR__ . '/style/survey-settings.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/survey-build.css?v=<?= filemtime(__DIR__ . '/style/survey-build.css') ?>">
<!-- Flatpickr: the same build Survey_results.tpl uses. Every third-party file on
     this page comes from cdnjs at an exact version with an SRI hash, so the
     browser opens ONE extra connection and a swapped-out build cannot run. -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.css"
	integrity="sha512-MQXduO8IQnJVq1qmySpN87QQkiR1bZHtorbJBD0tzy7/0U9+YIC93QWHeGTEoojMVHWWNkoCp8V6OzVSYrX0oQ=="
	crossorigin="anonymous" referrerpolicy="no-referrer">

<div class="rp-root svb-root" id="svb-root">

	<!-- Header -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-poll rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title">
					<label class="sv-visually-hidden" for="svb-title">Survey title</label>
					<input type="text" id="svb-title" class="svb-title-input" maxlength="200" aria-required="true"
						placeholder="Untitled survey" value="<?= htmlspecialchars((string) ($_svSurvey['title'] ?? '')) ?>">
				</h1>
				<span class="svb-status-pill svb-status-<?= htmlspecialchars($_svStatus) ?>" id="svb-statuspill"><?= htmlspecialchars(ucfirst($_svStatus)) ?></span>
			</div>
			<div class="rp-header-scope">
				<span class="rp-scope-chip-label">Scope:</span>
				<span class="rp-scope-chip">
					<i class="fas <?= $_svScopeIcon ?>" aria-hidden="true"></i>
					<span id="svb-scopename"><?= htmlspecialchars($_svScopeWord) ?></span>
				</span>
<?php if ($_svCreatorId > 0 && $_svCreatorName !== ''): ?>
				<span class="rp-header-creator">
					<span class="rp-scope-chip-label">Created by:</span>
					<a class="rp-scope-chip" href="<?= UIR ?>Player/profile/<?= $_svCreatorId ?>"><i class="fas fa-user" aria-hidden="true"></i> <?= htmlspecialchars($_svCreatorName) ?></a>
				</span>
<?php endif; ?>
			</div>
		</div>
		<div class="rp-header-actions">
			<span class="svb-savestate svb-savestate-saved" id="svb-savestate" role="status" aria-live="polite">Saved</span>
			<!-- Preview while it is a draft, Results once it has opened
			     (survey-build.js renderHeader); the other one is in More. -->
			<a class="rp-btn-ghost svb-wide-only" id="svb-preview" href="<?= UIR ?>Survey/take/<?= (int) $SurveyId ?>/preview" target="_blank" rel="noopener" data-tip="Take the survey without saving anything"<?= $_svStatus === 'draft' ? '' : ' hidden' ?>><i class="fas fa-eye" aria-hidden="true"></i> Preview</a>
			<a class="rp-btn-ghost svb-wide-only" id="svb-results" href="<?= UIR ?>Survey/results/<?= (int) $SurveyId ?>"<?= $_svStatus === 'draft' ? ' hidden' : '' ?>><i class="fas fa-chart-column" aria-hidden="true"></i> Results</a>
			<button type="button" class="rp-btn-ghost" id="svb-settingsbtn"><i class="fas fa-sliders" aria-hidden="true"></i> Settings</button>
			<div class="svb-overflow">
				<button type="button" class="rp-btn-ghost svb-overflow-btn" id="svb-overflow-btn" aria-expanded="false" aria-controls="svb-overflow-menu"><i class="fas fa-ellipsis" aria-hidden="true"></i> More</button>
				<div class="svb-overflow-menu" id="svb-overflow-menu" hidden>
					<a class="svb-overflow-item" data-for="svb-preview" href="<?= UIR ?>Survey/take/<?= (int) $SurveyId ?>/preview" target="_blank" rel="noopener"><i class="fas fa-eye" aria-hidden="true"></i> Preview</a>
					<a class="svb-overflow-item" data-for="svb-results" href="<?= UIR ?>Survey/results/<?= (int) $SurveyId ?>"><i class="fas fa-chart-column" aria-hidden="true"></i> Results</a>
					<button type="button" class="svb-overflow-item" data-overflow="copy" data-link="<?= htmlspecialchars($_svShareLink) ?>"><i class="fas fa-link" aria-hidden="true"></i> Copy share link</button>
					<button type="button" class="svb-overflow-item" data-overflow="copypreview" data-tip="For feedback: anyone logged in who has it can look, but not answer or edit"><i class="fas fa-share-from-square" aria-hidden="true"></i> Copy preview link</button>
					<button type="button" class="svb-overflow-item" data-overflow="help"><i class="fas fa-circle-question" aria-hidden="true"></i> Help</button>
				</div>
			</div>
			<button type="button" class="rp-btn-ghost" id="svb-openclose" data-target="open"><i class="fas fa-paper-plane" aria-hidden="true"></i> Open survey</button>
		</div>
	</div>

	<!-- What the headline settings are; each opens the settings there. The
	     hint is for the canvas, while there is structure to edit. -->
	<div class="svb-strip sv-scope">
		<div class="svb-facts" id="svb-facts" role="group" aria-label="Survey settings at a glance"></div>
		<span class="svb-strip-hint" id="svb-context"<?= $_svLocked ? ' hidden' : '' ?>>Click any card to edit it. Every change saves itself.</span>
	</div>

	<div class="svb-lockbar sv-scope" id="svb-lockbar"<?= $_svLocked ? '' : ' hidden' ?>>
		<i class="fas fa-lock" aria-hidden="true"></i>
		<span class="svb-lockbar-text">This survey has been opened, so its questions, options and pages are locked. Wording and settings can still be changed.</span>
		<!-- Shown while nobody has answered (SurveyAjax/preflight can_draft). -->
		<button type="button" class="sv-btn" id="svb-todraft" hidden>Return to draft</button>
	</div>

	<!-- Sticky, so it stays in view however far down the canvas the author is. -->
	<div class="svb-confirm sv-scope" id="svb-confirm" role="alertdialog" aria-labelledby="svb-confirm-text" hidden>
		<span class="svb-confirm-text" id="svb-confirm-text"></span>
		<!-- Cancel first in the DOM: when the strip wraps on a phone the safe
		     choice leads, and paint order matches tab order. -->
		<button type="button" class="sv-btn svb-confirm-cancel" id="svb-confirm-no">Cancel</button>
		<button type="button" class="sv-btn sv-btn-primary" id="svb-confirm-yes">Confirm</button>
	</div>

	<div class="sv-notice svb-notice-slot" id="svb-notice" role="status" aria-live="polite" hidden></div>

	<div class="rp-body sv-scope">

		<main class="rp-main svb-canvas" id="svb-canvas" aria-label="Survey canvas"></main>

		<!-- Outline: a sticky table of contents for the canvas, painted by
		     survey-build.js (renderToc). It only appears once the row is wide
		     enough for both. -->
		<nav class="svb-toc" id="svb-toc" aria-label="Survey outline"></nav>

	</div>

	<input type="file" id="svb-file" accept="image/jpeg,image/png" hidden>

	<!-- Help, Quick Questions, and the check before opening -->
	<div class="svb-modal" id="svb-modal" role="dialog" aria-modal="true" aria-labelledby="svb-modal-title" hidden>
		<button type="button" class="svb-modal-backdrop" tabindex="-1" aria-label="Close"></button>
		<div class="svb-modal-panel sv-scope">
			<div class="svb-modal-head">
				<h2 class="svb-modal-title" id="svb-modal-title">Help</h2>
				<button type="button" class="svb-icon-btn svb-modal-close" aria-label="Close"><i class="fas fa-xmark" aria-hidden="true"></i></button>
			</div>
			<div class="svb-modal-body"></div>
		</div>
	</div>

</div>

<script>
window.SvConfig = {
	uir:      <?= json_encode(UIR, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
	csrf:     <?= json_encode($SurveyCsrf ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
	surveyId: <?= (int) $SurveyId ?>,
	survey:   <?= json_encode($_svBoot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
};
</script>
<!-- No `defer` on these four: survey-build.js is a plain script that renders the
     settings (flatpickr) and the markdown previews (marked + DOMPurify) during
     its own boot, so it would run before anything deferred. -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.2/Sortable.min.js"
	integrity="sha512-TelkP3PCMJv+viMWynjKcvLsQzx6dJHvIGhfqzFtZKgAjKM1YPqcwzzDEoTc/BHjf43PcPzTQOjuTr4YdE8lNQ=="
	crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.js"
	integrity="sha512-K/oyQtMXpxI4+K0W7H25UopjM8pzq0yrVdFdG21Fh5dBe91I40pDd9A4lzNlHPHBIP2cwZuoxaUSX0GJSObvGA=="
	crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/marked/12.0.2/marked.min.js"
	integrity="sha512-xeUh+KxNyTufZOje++oQHstlMQ8/rpyzPuM+gjMFYK3z5ILJGE7l2NvYL+XfliKURMpBIKKp1XoPN/qswlSMFA=="
	crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/dompurify/3.1.6/purify.min.js"
	integrity="sha512-jB0TkTBeQC9ZSkBqDhdmfTv1qdfbWpGE72yJ/01Srq6hEzZIz2xkz1e57p9ai7IeHMwEG7HpzG6NdptChif5Pg=="
	crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/survey-render.js?v=<?= filemtime(__DIR__ . '/script/survey-render.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/survey-tip.js?v=<?= filemtime(__DIR__ . '/script/survey-tip.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/survey-scope-picker.js?v=<?= filemtime(__DIR__ . '/script/survey-scope-picker.js') ?>"></script>
<script>window.SvCreditConfig = { uir: <?=json_encode(UIR, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>, csrf: <?=json_encode((string)($SurveyCsrf ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?> };</script>
<?php include __DIR__ . '/_survey_credit_modal.tpl'; ?>
<?php include __DIR__ . '/_survey_settings_modal.tpl'; ?>
<script src="<?= HTTP_TEMPLATE ?>default/script/survey-build.js?v=<?= filemtime(__DIR__ . '/script/survey-build.js') ?>"></script>
