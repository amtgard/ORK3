<?php
/**
 * Survey crosstabs explorer: one question down the side, one or two splits
 * across the top. Managers only.
 *
 * Plain PHP template — NOT Smarty. Data from Controller_Survey::crosstabs():
 *   $SurveyId, $SurveyTitle, $Questions, $Kingdoms, $AnswerableTypes,
 *   $CrosstabTypes, $CrosstabSources, $SplitAwards (empty with the data gate
 *   off), $GroupSets, $SurveyCsrf, optional $Error.
 *
 * The table is drawn by survey-crosstabs.js from SurveyAjax/crosstab.
 */
$_x_id    = (int) ($SurveyId ?? 0);
$_x_error = trim((string) ($Error ?? ''));

/* Q numbers match the results page: every answerable question counts. */
$_x_rows = [];
$_x_by   = [];
$_x_num  = 0;
foreach ($Questions ?? [] as $_q) {
	$_t = (string) ($_q['type'] ?? '');
	if (!in_array($_t, $AnswerableTypes ?? [], true)) {
		continue;
	}
	$_x_num++;
	$_row = ['question_id' => (int) $_q['question_id'], 'num' => $_x_num, 'prompt' => (string) ($_q['prompt'] ?? ''), 'type' => $_t];
	if (in_array($_t, $CrosstabTypes ?? [], true)) {
		$_x_rows[] = $_row;
	}
	if (in_array($_t, $CrosstabSources ?? [], true)) {
		$_x_by[] = $_row;
	}
}
$_x_awards = [];
foreach ($SplitAwards ?? [] as $_a) {
	$_x_awards[$_a['group']][] = $_a;
}
$_x_json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$_x_ver  = static fn (string $f): string => HTTP_TEMPLATE . 'default/' . $f . '?v=' . filemtime(__DIR__ . '/' . $f);
?>
<?php if ($_x_awards) : /* the searchable award picker's styles; before the page's own so those win */ ?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>revised-frontend/style/revised.css?v=<?=filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css')?>">
<?php endif; ?>
<link rel="stylesheet" href="<?=$_x_ver('style/reports.css')?>">
<link rel="stylesheet" href="<?=$_x_ver('style/survey.css')?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.css">
<link rel="stylesheet" href="<?=$_x_ver('style/survey-results.css')?>">
<link rel="stylesheet" href="<?=$_x_ver('style/survey-crosstabs.css')?>">

<div class="rp-root svr-root svx-root" id="svx-root">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-table-cells rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title">Crosstabs<?=($SurveyTitle ?? '') !== '' ? ': ' . htmlspecialchars($SurveyTitle) : ''?></h1>
			</div>
		</div>
<?php if ($_x_error === '') : ?>
		<div class="rp-header-actions svr-actions">
			<div class="svr-actions-links">
				<a class="svr-hdr-link" id="svx-back" href="<?=UIR?>Survey/results/<?=$_x_id?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Results</a>
			</div>
<?php if ($_x_rows) : ?>
			<div class="svr-actions-main">
				<button type="button" class="rp-btn-ghost" id="svx-print"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
				<a class="rp-btn-ghost" id="svx-csv" href="<?=UIR?>Survey/export/<?=$_x_id?>&format=crosstab"><i class="fas fa-file-csv" aria-hidden="true"></i> Download CSV</a>
			</div>
<?php endif; ?>
		</div>
<?php endif; ?>
	</div>

<?php if ($_x_error !== '' || !$_x_rows) : ?>
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i>
		<span><?=$_x_error !== '' ? htmlspecialchars($_x_error) : 'This survey has only written-answer questions, so there is nothing to put in a table.'?></span>
	</div>
<?php else : ?>
	<div class="rp-body sv-scope">
		<div class="rp-sidebar svr-sidebar">
			<form class="rp-filter-card" onsubmit="return false;">
				<div class="rp-filter-card-header"><i class="fas fa-table-cells" aria-hidden="true"></i> Build the table</div>
				<div class="rp-filter-card-body">
					<div class="svr-field">
						<label class="svr-field-label" for="svx-question">Question</label>
						<select class="sv-select" id="svx-question">
<?php foreach ($_x_rows as $_q) : ?>
							<option value="<?=$_q['question_id']?>">Q<?=$_q['num']?> &middot; <?=htmlspecialchars($_q['prompt'] !== '' ? $_q['prompt'] : 'Question ' . $_q['question_id'])?></option>
<?php endforeach; ?>
						</select>
					</div>
<?php
	$_sp = ['id' => 'svx-by1', 'prefix' => 'svx-s1', 'label' => 'Groups across the top', 'none' => 'Everyone together', 'awards' => $_x_awards, 'questions' => $_x_by];
	include __DIR__ . '/_survey_split_field.tpl';
	$_sp = ['id' => 'svx-by2', 'prefix' => 'svx-s2', 'label' => 'Then split each group by', 'none' => 'Don&rsquo;t split again'] + $_sp;
	include __DIR__ . '/_survey_split_field.tpl';
?>
<?php if ($_x_awards) : ?>
					<div class="svr-field svx-sets">
						<h2 class="svr-field-label" id="svx-sets-title">Saved group sets</h2>
						<ul class="svx-set-list" id="svx-set-list" aria-labelledby="svx-sets-title"></ul>
						<p class="svr-field-hint" id="svx-set-empty">Save the groups above to use them again on any survey you manage.</p>
						<button type="button" class="sv-btn" id="svx-set-new" aria-expanded="false" aria-controls="svx-set-form"><i class="fas fa-bookmark" aria-hidden="true"></i> Save these groups</button>
						<div id="svx-set-form" hidden>
							<label class="svr-field-label" for="svx-set-name">Name</label>
							<input type="text" class="sv-input" id="svx-set-name" maxlength="80" autocomplete="off">
							<div class="svr-filter-actions">
								<button type="button" class="sv-btn sv-btn-primary" id="svx-set-save">Save</button>
								<button type="button" class="sv-btn" id="svx-set-cancel">Cancel</button>
							</div>
						</div>
						<p class="svx-set-msg" id="svx-set-msg" role="status"></p>
					</div>
<?php endif; ?>
					<details class="svx-filters" id="svx-filters">
						<summary>Filters <span id="svx-filter-count"></span></summary>
<?php if (count($Kingdoms ?? []) > 1) : ?>
						<fieldset class="svr-fieldset">
							<legend class="svr-field-label">Kingdom</legend>
							<div class="svr-checklist">
<?php foreach ($Kingdoms as $_k) : ?>
								<label class="svr-check"><input type="checkbox" class="svx-kingdom" value="<?=(int) $_k['kingdom_id']?>"> <span><?=htmlspecialchars((string) $_k['name'])?> <span class="svr-count">(<?=(int) $_k['count']?>)</span></span></label>
<?php endforeach; ?>
							</div>
						</fieldset>
<?php endif; ?>
						<div class="svr-field">
							<label class="svr-field-label" for="svx-consent">Privacy choice</label>
							<select class="sv-select" id="svx-consent">
								<option value="any">Any</option>
								<option value="full">Full &mdash; name shared</option>
								<option value="partial">Partial &mdash; kingdom and years played</option>
								<option value="anonymous">Anonymous</option>
							</select>
						</div>
						<div class="svr-field">
							<label class="svr-field-label" for="svx-from">Submitted from</label>
							<input type="text" class="sv-input svr-date" id="svx-from" placeholder="Any date" autocomplete="off">
						</div>
						<div class="svr-field">
							<label class="svr-field-label" for="svx-to">Submitted to</label>
							<input type="text" class="sv-input svr-date" id="svx-to" placeholder="Any date" autocomplete="off">
						</div>
						<label class="svr-check"><input type="checkbox" id="svx-test"> <span>Include test responses</span></label>
						<div class="svr-filter-actions"><button type="button" class="sv-btn" id="svx-clear">Clear filters</button></div>
					</details>
				</div>
			</form>
		</div>

		<div class="svr-main">
			<div class="sv-notice sv-notice-warn" id="svx-notice" role="alert" hidden></div>
			<p class="sv-visually-hidden" id="svx-live" role="status"></p>
			<section class="rp-chart-card svx-card" id="svx-card" aria-labelledby="svx-title" aria-busy="true">
				<div class="svx-head">
					<div>
						<h2 class="svr-card-title" id="svx-title">Loading&hellip;</h2>
						<p class="svx-sub" id="svx-sub"></p>
					</div>
					<div class="svx-tools">
						<div class="svr-xt-toggle" role="group" aria-label="Show">
							<button type="button" class="svr-xt-btn" data-show="pct" aria-pressed="true">% of group</button>
							<button type="button" class="svr-xt-btn" data-show="count" aria-pressed="false">Count</button>
							<button type="button" class="svr-xt-btn" data-show="both" aria-pressed="false">Both</button>
						</div>
<?php if (count($_x_rows) > 1) : ?>
						<div class="svx-step">
							<button type="button" class="sv-btn" id="svx-prev" aria-label="Previous question"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
							<button type="button" class="sv-btn" id="svx-next" aria-label="Next question"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
						</div>
<?php endif; ?>
					</div>
				</div>
				<div class="svx-scroll" id="svx-scroll" tabindex="0" role="region" aria-labelledby="svx-title"></div>
				<ul class="svx-notes" id="svx-notes"></ul>
			</section>
		</div>
	</div>
<?php endif; ?>
</div>

<?php if ($_x_error === '' && $_x_rows) : ?>
<script>
window.SvxConfig = <?=json_encode([
	'uir'      => UIR,
	'surveyId' => $_x_id,
	'csrf'     => (string) ($SurveyCsrf ?? ''),
	'numbers'  => array_column($_x_rows, 'num', 'question_id'),
	'sets'     => $GroupSets ?? [],
	'initial'  => $_x_awards ? ['by' => 'tenure'] : null,
], $_x_json)?>;
</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/flatpickr/4.6.13/flatpickr.min.js"></script>
<?php if ($_x_awards) : /* awInitPicker(); every page section in revised.js guards on its own config */ ?>
<script src="<?=HTTP_TEMPLATE?>revised-frontend/script/revised.js?v=<?=filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js')?>"></script>
<?php endif; ?>
<script src="<?=$_x_ver('script/survey-split.js')?>"></script>
<script src="<?=$_x_ver('script/survey-crosstabs.js')?>"></script>
<?php endif; ?>
