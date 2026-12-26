<?php
/* Email Designer editor (controller.EmailDesigner::edit); script/email-designer.js does the work.
   $Email: EmailDesign::Load(). $Options: Model_EmailDesign::options().
   $OwnAddress: the admin's own, or ''. $Sent: whether it has ever been sent as a mailing. */
$edJson = static fn ($v): string => (string) json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/email-designer.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/email-designer.css') ?>">

<div class="ed-bar">
	<a href="<?= UIR ?>EmailDesigner" class="ed-back" aria-label="All emails"><i class="fas fa-arrow-left"></i></a>
	<h1 id="ed-title"><?= htmlspecialchars($Email['draft']['name']) ?></h1>
	<span class="ed-state" id="ed-state"></span>
	<span class="ed-status" id="ed-status" role="status"></span>
	<span class="ed-actions">
		<button type="button" class="pn-btn pn-btn-secondary" id="ed-more" aria-haspopup="true" aria-expanded="false">More <i class="fas fa-caret-down"></i></button>
		<button type="button" class="pn-btn pn-btn-secondary" id="ed-save">Save draft</button>
		<button type="button" class="pn-btn pn-btn-primary" id="ed-publish">Publish</button>
	</span>
	<div class="ed-menu" id="ed-more-menu" hidden></div>
</div>

<div class="ed-tabs" role="group" aria-label="Show">
	<button type="button" data-pane="write" aria-pressed="true">Write</button>
	<button type="button" data-pane="preview" aria-pressed="false">Preview</button>
</div>

<div class="ed-layout" id="ed-layout" data-pane="write">
	<div class="ed-write">
		<section class="ed-card" id="ed-settings"></section>
		<div id="ed-blocks"></div>
		<div class="ed-add" id="ed-add"></div>
		<p class="ed-foot"><i class="fas fa-lock" aria-hidden="true"></i> The ORK adds the last lines itself: why the player got this, and <?= $Email['essential'] ? 'that it is an essential message' : 'the unsubscribe link' ?>.</p>
	</div>
	<div class="ed-preview">
		<div class="ed-preview-bar">
			<label>Show it to
				<select id="ed-as">
					<option value="self">A sample player who registered themselves</option>
					<option value="officer">A sample player an officer registered</option>
					<option value="bare">A sample player whose park lists nothing</option>
					<option value="pick">A real player...</option>
				</select>
			</label>
			<span class="ed-pick" id="ed-pick" hidden>
				<input type="search" id="ed-pick-q" placeholder="Search players" autocomplete="off" aria-label="Search players">
				<span class="ed-menu" id="ed-pick-menu" hidden></span>
			</span>
			<span class="ed-seg" role="group" aria-label="Preview size">
				<button type="button" data-view="wide" aria-pressed="true">Computer</button>
				<button type="button" data-view="phone" aria-pressed="false">Phone</button>
				<button type="button" data-view="text" aria-pressed="false">Plain text</button>
			</span>
			<button type="button" class="pn-btn pn-btn-secondary pn-btn-sm" id="ed-test" aria-expanded="false" aria-controls="ed-test-form">Send a test</button>
			<form class="ed-field ed-test-form" id="ed-test-form" hidden>
				<label for="ed-test-to">Send this version to</label>
				<input type="text" id="ed-test-to" inputmode="email" autocomplete="off" spellcheck="false" value="<?= htmlspecialchars($OwnAddress) ?>" placeholder="you@example.com, friend@example.com" aria-describedby="ed-test-hint">
				<p class="ed-hint" id="ed-test-hint">Up to 10 addresses, with commas between them. These are real emails, sent right away. Nobody sees who else got one.</p>
				<p class="ed-hint" id="ed-test-who" hidden>It will show the details of the real player you picked.</p>
				<button type="submit" class="pn-btn pn-btn-primary pn-btn-sm" id="ed-test-send">Send</button>
				<div class="ed-hint" id="ed-test-result" role="status"></div>
			</form>
		</div>
		<div class="ed-inbox"><strong id="ed-p-subject"></strong> <span id="ed-p-preview"></span></div>
		<div class="ed-frame" id="ed-frame" data-view="wide">
			<?php /* No scripts can run in it. Same origin only so the page can keep its scroll position. */ ?>
			<iframe id="ed-iframe" title="Email preview" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"></iframe>
			<pre id="ed-text" tabindex="0"></pre>
		</div>
	</div>
</div>

<script>
window.edConfig = {
	uir: <?= $edJson(UIR) ?>,
	email: <?= $edJson($Email) ?>,
	options: <?= $edJson($Options) ?>,
	sent: <?= $edJson($Sent) ?>
};
</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/email-designer.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/email-designer.js') ?>"></script>
