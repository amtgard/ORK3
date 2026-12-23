<?php
/** Ballot/outline — officers write a draft version: script/corpora-editor.js draws the outline from window.BlOutline. */
$_blIcon  = 'fa-edit';
$_blTitle = empty($Error) ? 'Edit ' . $Document['label'] : 'Corpora';
$_blBack  = empty($Error) ? [UIR . 'Ballot/corpora/' . $Org['id'], 'Corpora'] : null;
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_id   = (int) $Document['document_id'];
$_tool = function ($do, $icon, $label, $attr = 'do') { return '<button type="button" class="bl-icon" id="ce-' . $do . '" data-' . $attr . '="' . $do . '" title="' . $label . '" aria-label="' . $label . '"><i class="fas ' . $icon . '" aria-hidden="true"></i></button>'; };
?>
<div class="bl-body bl-two" id="ce">
<main>
	<div class="ce-bar" id="ce-bar" role="toolbar" aria-label="Outline">
		<div class="ce-group"><select id="ce-kind" aria-label="What this line is"><option value="article">Article</option><option value="section">Section</option><option value="item">Numbered</option><option value="para">Text only</option><option value="table" disabled hidden>Table</option></select>
			<input type="text" id="ce-number" aria-label="Number" title="Its number. Type another to skip ahead, or a name such as Appendix A for an article." maxlength="80">
			<select id="ce-style" aria-label="How this list is numbered"><option value="num">1, 2, 3</option><option value="alpha">a, b, c</option><option value="roman">i, ii, iii</option></select></div>
		<div class="ce-group"><?=$_tool('outdent', 'fa-outdent', 'Out a level (Shift+Tab)')?><?=$_tool('indent', 'fa-indent', 'In a level (Tab)')?><?=$_tool('up', 'fa-arrow-up', 'Move up (Alt+Up)')?><?=$_tool('down', 'fa-arrow-down', 'Move down (Alt+Down)')?></div>
		<div class="ce-group"><?=$_tool('bold', 'fa-bold', 'Bold (Ctrl+B)', 'f')?><?=$_tool('italic', 'fa-italic', 'Italic (Ctrl+I)', 'f')?><?=$_tool('link', 'fa-link', 'Link (Ctrl+K)', 'f')?></div>
		<div class="ce-group"><?=$_tool('undo', 'fa-undo', 'Undo (Ctrl+Z)')?><?=$_tool('redo', 'fa-redo', 'Redo (Ctrl+Shift+Z)')?><?=$_tool('remove', 'fa-trash', 'Remove, with everything under it')?></div>
		<details id="ce-more"><summary class="bl-btn bl-btn-small">Add</summary><div class="ce-menu">
			<button type="button" data-do="item">Numbered item</button><button type="button" data-do="text">Text without a number</button><button type="button" data-do="table">Table</button><button type="button" data-do="section">Section</button><button type="button" data-do="article">Article</button><hr><button type="button" data-do="renumber">Close all numbering gaps</button></div></details>
	</div>
	<div class="bl-card ce-page"><div id="ce-list"></div></div>
	<p class="ce-note" id="ce-note" role="status"></p>
	<details class="bl-card bl-quiet"><summary>How it works</summary><dl class="bl-facts bl-facts-wide">
		<dt>Enter</dt><dd>The next line in the same list. After a colon it starts a list inside. On an empty line it steps back out, up to a new section.</dd>
		<dt>Tab, Shift+Tab</dt><dd>In or out a level, with everything under it. Press Esc first to leave the text with Tab.</dd>
		<dt>Backspace</dt><dd>At the start of a line, takes its number off. Again, joins it to the line above.</dd>
		<dt>Typing a number</dt><dd>"b.", "iv.", "Section 3:" or "Article IV:" and a space puts the line at that place.</dd>
		<dt>Shift+Enter</dt><dd>Text without a number under this line.</dd>
		<dt>The number itself</dt><dd>Click to select the line, Shift-click for several, drag to move them. Arrow keys work too.</dd>
		<dt>Pasting</dt><dd>Lists, headings and tables from Google Docs, Word, PDFs or spreadsheets keep their structure.</dd></dl></details>
</main>
<aside class="ce-side">
	<section class="bl-card"><div class="bl-item-row"><span><strong id="ce-status" role="status">Saved</strong> <span class="bl-cite" id="ce-where"></span></span><button type="button" class="bl-btn bl-btn-small" id="ce-save">Save now</button></div>
		<p class="bl-sub">Saves as you type. Only officers can see a draft.</p><button type="button" class="bl-btn bl-btn-go" id="ce-review">Review and publish</button></section>
	<section class="bl-card"><h2>To look at</h2><button type="button" class="bl-btn bl-btn-small" id="ce-follow" hidden>Update moved references</button><ul class="bl-checks ce-problems" id="ce-problems"></ul></section>
	<nav class="bl-card" aria-label="Articles and sections"><h2>Contents</h2><ul class="ce-nav" id="ce-nav"></ul></nav>
	<form class="bl-card" data-bl="corpora_details" data-done="Saved."><details><summary>Name, date and link</summary><input type="hidden" name="document_id" value="<?=$_id?>">
		<label class="bl-field"><span>Name</span><input type="text" name="label" maxlength="80" required value="<?=bl_h($Document['label'])?>"></label>
		<label class="bl-field"><span>In effect from <em>today if left empty</em></span><input type="date" name="effective_on" value="<?=bl_h($Document['effective_on'])?>"></label>
		<label class="bl-field"><span>Link to the official copy <em>optional</em></span><input type="url" name="source_url" maxlength="300" value="<?=bl_h($Document['source_url'])?>"></label>
		<p class="bl-msg" role="alert" hidden></p><button class="bl-btn">Save</button></details></form>
</aside>
</div>
</div>
<script>window.BlOutline = <?=json_encode(['id' => $_id, 'kingdom' => $Org['id'], 'revision' => $Document['revision'], 'nodes' => $Document['nodes'], 'problems' => $Problems], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)?>;</script>
<?=bl_scripts(['corpora-outline', 'corpora-field', 'corpora-editor'])?>
