<?php /* Counts under the page title. Included by Tournametnew_index.tpl. */ ?>
<div class="tn-stats-row tn-statline">
	<?php if ($totalBrackets > 0): ?><button type="button" class="tn-statline-item" onclick="tnActivateTab('brackets')"><strong><?= $totalBrackets ?></strong> bracket<?= $totalBrackets != 1 ? 's' : '' ?></button><?php else: ?><span class="tn-statline-item"><strong>0</strong> brackets</span><?php endif; ?>
	<span class="tn-stat-sep" aria-hidden="true">&middot;</span>
	<?php if ($totalParticipants > 0): ?><button type="button" class="tn-statline-item" onclick="tnActivateTab('participants')"><strong id="tn-stat-participants"><?= $totalParticipants ?></strong> <span id="tn-stat-participants-lbl">fighter<?= $totalParticipants != 1 ? 's' : '' ?></span></button><?php else: ?><span class="tn-statline-item"><strong id="tn-stat-participants">0</strong> <span id="tn-stat-participants-lbl">fighters</span></span><?php endif; ?>
	<?php if ($tnTeamCount > 0): ?><span class="tn-stat-sep" aria-hidden="true">&middot;</span>
	<button type="button" class="tn-statline-item" onclick="tnActivateTab('participants');if(window.tnParticipantsSubtab)tnParticipantsSubtab('teams')"><strong><?= $tnTeamCount ?></strong> team<?= $tnTeamCount != 1 ? 's' : '' ?></button><?php endif; ?>
	<span class="tn-stat-sep" aria-hidden="true">&middot;</span>
	<?php if ($totalMatches > 0): ?><button type="button" class="tn-statline-item" onclick="tnActivateTab('bracketviz')"><strong><?= $totalMatches ?></strong> match<?= $totalMatches != 1 ? 'es' : '' ?></button><?php else: ?><span class="tn-statline-item"><strong>0</strong> matches</span><?php endif; ?>
	<span class="tn-stat-sep" aria-hidden="true">&middot;</span>
	<span class="tn-statline-item"><i class="fas fa-calendar-alt" aria-hidden="true"></i> <?= htmlspecialchars($displayDate) ?></span>
</div>
