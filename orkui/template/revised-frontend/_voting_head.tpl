<?php
/**
 * Top of every voting page: stylesheet, link back, title and state.
 * Inputs: $vt_title, $vt_scope (from Controller_Voting::scope), and optionally
 * $vt_event (shows its state and times), $vt_actions (HTML), $vt_poll (seconds).
 * _voting_foot.tpl closes what this opens.
 */
$vt_dir   = __DIR__ . '/';
$vt_event = $vt_event ?? null;
$vt_scope = $vt_scope ?? null;
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/voting.css?v=<?= filemtime($vt_dir . 'style/voting.css') ?>">
<script>window.VOTING = <?= json_encode(['ajax' => UIR . 'VotingAjax/', 'csrf' => $VotingCsrf ?? ''], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;</script>
<div class="vt" data-vt-poll="<?= (int) ($vt_poll ?? 0) ?>">
	<header class="vt-head" id="vt-head" data-vt-section>
		<?php if ($vt_scope): ?>
		<div class="vt-crumb"><a href="<?= $vt_scope['home'] ?>"><?= htmlspecialchars($vt_scope['name']) ?></a> › <a href="<?= $vt_scope['list'] ?>">Elections &amp; Althings</a></div>
		<?php endif; ?>
		<div class="vt-head-row">
			<div>
				<h1><?= htmlspecialchars($vt_title) ?></h1>
				<?php if ($vt_event): [$vt_css, $vt_words] = Voting::statusLabel($vt_event); ?>
				<div class="vt-meta">
					<span class="vt-status vt-status-<?= $vt_css ?>"><?= $vt_words ?></span>
					<?php if ($vt_event['status'] === 'open'): ?><span>Closes <?= VotingClock::html($vt_event['end_date']) ?></span>
					<?php elseif ($vt_event['status'] === 'draft' && $vt_event['reopened_at'] === null): ?><span>Opens <?= VotingClock::html($vt_event['start_date']) ?></span>
					<?php elseif ($vt_event['closed_at'] !== null): ?><span>Closed <?= VotingClock::html($vt_event['closed_at']) ?></span><?php endif; ?>
				</div>
				<?php endif; ?>
			</div>
			<?php if (!empty($vt_actions)): ?><div class="vt-actions"><?= $vt_actions ?></div><?php endif; ?>
		</div>
	</header>
