<?php
/**
 * A new election or althing on one page: who is running (or the questions),
 * when, and a fold of options that can all be left alone. Creating it leads
 * straight to the finished ballot to check and open.
 */
$is_election = $form['EventType'] === 'election';
$word      = $is_election ? 'election' : 'althing';
$list_id   = ucfirst($scope['type']) . '_' . $scope['id'];
$vt_title  = 'New ' . $word; $vt_scope = $scope;
include __DIR__ . '/_voting_head.tpl';
?>
	<noscript><div class="vt-note vt-note-bad"><p>This page needs JavaScript. Turn it on for this site and reload.</p></div></noscript>
	<form id="vt-create" data-vt-action="create_event" data-vt-id="<?= $list_id ?>" data-vt-then="go" data-vt-go="<?= UIR ?>Voting/edit/{id}#review" data-vt-keep novalidate>
		<input type="hidden" name="EventType" value="<?= $form['EventType'] ?>">
		<section class="vt-card">
			<?php if ($is_election): ?>
			<h2>Who is running?</h2>
			<p>Type each candidate's name and pick them from the list. Leave an office empty if it is not up for election.</p>
			<?php if ($last): ?><p><a href="<?= UIR ?>Voting/create/<?= $list_id ?>&amp;from=<?= (int) $last['voting_event_id'] ?>">Use the same offices as “<?= htmlspecialchars($last['title']) ?>”</a></p><?php endif; ?>
			<?php foreach ($offices as $i => $office) { include __DIR__ . '/_voting_new_office.tpl'; } ?>
			<?php $i = '__N__'; $office = null; ?>
			<template id="vt-more"><?php include __DIR__ . '/_voting_new_office.tpl'; ?></template>
			<button type="button" class="vt-btn vt-btn-small" data-vt-more="vt-more">Add another office</button>
			<?php else: ?>
			<h2>What are members deciding?</h2>
			<p>Each one is a Yes or No vote. You can add offices and questions with other answers on the next page.</p>
			<?php $i = 0; include __DIR__ . '/_voting_new_question.tpl'; $i = '__N__'; ?>
			<template id="vt-more"><?php include __DIR__ . '/_voting_new_question.tpl'; ?></template>
			<button type="button" class="vt-btn vt-btn-small" data-vt-more="vt-more">Add another question</button>
			<?php endif; ?>
		</section>
		<section class="vt-card">
			<h2>Title and dates</h2>
			<?php $rules = $is_election ? $form : null; $locked = false; include __DIR__ . '/_voting_event_fields.tpl'; ?>
		</section>
		<div class="vt-actions">
			<button type="submit" class="vt-btn vt-btn-main">Next: check the ballot</button>
			<a class="vt-btn vt-btn-quiet" href="<?= $scope['list'] ?>">Cancel</a>
		</div>
		<p class="vt-help" style="margin-top:8px">Nobody can vote until you have checked it.</p>
	</form>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
