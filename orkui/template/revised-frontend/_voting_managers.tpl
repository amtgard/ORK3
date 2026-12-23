<?php /** Election managers. Inputs: $delegates, $can_delegate, $scope, $event, $event_id. */
$manage_open = $can_delegate && !in_array($event['status'], ['published', 'cancelled'], true); ?>
	<section class="vt-card" id="vt-managers" data-vt-section>
		<h2>Election managers</h2>
		<p>Officers here can always manage this <?= $event['event_type'] ?>. You can name others who are not running, and their access ends when it is over.</p>
		<?php if ($delegates): ?>
		<ul class="vt-list">
			<?php foreach ($delegates as $d): ?>
			<li><span><?= htmlspecialchars((string) $d['name']) ?></span>
				<?php if ($manage_open): ?><form data-vt-action="remove_delegate" data-vt-id="<?= $event_id ?>" data-vt-done="<?= htmlspecialchars((string) $d['name']) ?> is no longer an election manager."><input type="hidden" name="DelegateMundaneId" value="<?= (int) $d['mundane_id'] ?>"><button type="submit" class="vt-btn-link vt-btn-link-danger">Remove<span class="vt-sr"> <?= htmlspecialchars((string) $d['name']) ?></span></button></form><?php endif; ?>
			</li>
			<?php endforeach; ?>
		</ul>
		<?php endif; ?>
		<?php if ($manage_open): ?>
		<form class="vt-inline-form" data-vt-action="add_delegate" data-vt-id="<?= $event_id ?>" data-vt-reset data-vt-done="Election manager added.">
			<div class="vt-field"><label class="vt-label" for="add-manager">Add an election manager</label>
				<div class="vt-search" data-vt-search="candidate_search/<?= ucfirst($scope['type']) . '_' . $scope['id'] ?>"><input type="text" class="vt-input" id="add-manager" data-vt-field="Delegate" placeholder="Type a player's name"><input type="hidden" name="DelegateMundaneId"></div>
			</div>
			<button type="submit" class="vt-btn" style="margin-top:25px">Add</button>
		</form>
		<?php endif; ?>
	</section>
