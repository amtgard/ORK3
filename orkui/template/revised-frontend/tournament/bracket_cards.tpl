<?php /* Brackets tab: one card per bracket, or only those in $cardsOnly when the page is
   refreshing a few. Included by Tournametnew_index.tpl, which sets every variable used here. */ ?>
					<?php foreach ($bracketData as $bid => $bd): if (isset($cardsOnly) && !in_array((int)$bid, $cardsOnly, true)) continue; ?>
					<?php $b = $bd['Bracket']; $pList = $bd['Participants']; $mList = $bd['Matches']; ?>
					<div class="tn-bracket-card" id="tn-bracket-<?= $bid ?>" data-method="<?= htmlspecialchars($b['Method']) ?>" data-status="<?= htmlspecialchars($b['Status'] ?: 'setup') ?>">
						<div class="tn-bracket-header">
							<button class="tn-bracket-toggle" onclick="tnToggleBracket(<?= $bid ?>)" data-tip="Collapse/expand"><i class="fas fa-chevron-down"></i></button>
							<div style="flex:1">
								<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
							<h3 style="margin:0"><?= tnBracketNumHtml($bracketNum[$bid] ?? 0) ?><?= htmlspecialchars($styleLabelMap[$b['Style']] ?? $b['Style']) ?><?= trim($b['StyleNote'] ?? '') !== '' ? ' (' . htmlspecialchars(trim($b['StyleNote'])) . ')' : '' ?></h3><?= tnBracketMarkersHtml($b) ?>
							<?php
							$_bStatus = $b['Status'] ?? 'setup';
							if ($_bStatus === '' || $_bStatus === 'setup'):
							?>
							<span class="tn-bracket-status tn-bracket-status-setup"><i class="fas fa-cog"></i> Setup</span>
							<?php elseif ($_bStatus === 'active'): ?>
							<span class="tn-bracket-status tn-bracket-status-active"><i class="fas fa-circle" style="font-size:8px"></i> Live</span>
							<?php elseif ($_bStatus === 'complete'): ?>
							<span class="tn-bracket-status tn-bracket-status-complete"><i class="fas fa-check-circle"></i> Complete</span>
							<?php elseif ($_bStatus === 'finalized'): ?>
							<span class="tn-bracket-status tn-bracket-status-finalized"><i class="fas fa-lock"></i> Finalized</span>
							<?php endif; ?>
						</div>
								<div class="tn-bracket-meta">
									<span><i class="fas fa-project-diagram"></i> <?= htmlspecialchars($methodLabelMap[$b['Method']] ?? $b['Method']) ?></span>
									<?php if (($b['Participants'] ?? 'individual') === 'team'):
										$_teamIds = array_unique(array_column($pList, 'ParticipantId'));
										$_teamCount = count($_teamIds);
										$_memberCount = array_sum(array_map(fn($p) => count($p['Members'] ?? []), $pList));
									?>
									<span data-tip="Teams"><i class="fas fa-users" style="color:#3182ce"></i> <?= $_teamCount ?></span>
									<span data-tip="Individual Members"><i class="fas fa-user" style="color:#805ad5"></i> <?= $_memberCount ?></span>
									<?php else: ?>
									<span data-tip="Individual Participants"><i class="fas fa-user" style="color:#805ad5"></i> <?= count($pList) ?></span>
									<?php endif; ?>
									<?php if ((int)$b['Rings'] > 1 && in_array($b['Method'] ?? '', ['swiss', 'ironman'], true)): ?>
									<span><i class="fas fa-circle"></i> <?= (int)$b['Rings'] ?> <?= ($b['Method'] ?? '') === 'swiss' ? 'Swiss rounds' : 'rings' ?></span>
									<?php endif; ?>
								</div>
								<div class="tn-bracket-meta">
									<?php $seedingLabels = ['warrior'=>'Orders of the Warrior','glicko2'=>'Entry order','random-manual'=>'Random + Manual','glicko2-manual'=>'Entry order + Manual']; ?>
									<?php if (isset($seedingLabels[$b['Seeding']])): ?>
									<span<?= strpos($b['Seeding'], 'glicko2') === 0 ? ' data-tip="Set to Performance Score seeding, which the ORK no longer offers: there are no performance ratings, so fighters are seeded in the order they were added."' : '' ?>><i class="fas fa-random"></i> Seeding: <?= htmlspecialchars($seedingLabels[$b['Seeding']]) ?></span>
									<?php endif; ?>
								</div>
							</div>
							<?php
								// One primary per card. Run Bracket when there is a draw (or a live
								// bracket); otherwise Generate/Start Scoring. Roster actions are grouped,
								// Re-generate and Delete live behind a "More" menu with consequence copy.
								$_isRegen  = $b['Status'] === 'active' && count($mList) > 0;
								$_isSetup  = in_array($b['Status'] ?? '', ['setup', ''], true);
								$_isPoints = ($b['Method'] ?? '') === 'points';
								$_genMin   = $_isPoints ? 1 : 2;
								$_genLabel = $_isPoints ? 'Start Scoring' : 'Generate draw';
								$_canRun   = (count($mList) > 0 || $b['Status'] === 'active');
								$_isTeamB  = ($b['Participants'] ?? 'individual') === 'team';
								$_rosterOpen = $_isSetup;
								$_lateOpen   = ($b['Status'] ?? '') === 'active' && in_array($b['Method'] ?? '', ['points', 'swiss'], true);
								$_editJson = htmlspecialchars(json_encode(['style'=>$b['Style'],'styleNote'=>$b['StyleNote'],'method'=>$b['Method'],'rings'=>(int)$b['Rings'],'participants'=>$b['Participants'],'seeding'=>$b['Seeding'],'durationMinutes'=>(int)($b['DurationMinutes']??0),'bestOf'=>(int)($b['BestOf']??1),'pointRounds'=>(int)($b['PointRounds']??3),'pointMode'=>($b['PointMode']??'fixed'),'pointScale'=>($b['PointScale']??'5,3,1,0')], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT), ENT_QUOTES);
							?>
							<div class="tn-card-actions">
								<?php if ($_canRun): ?>
								<button class="tn-btn tn-btn-primary tn-btn-sm tn-run-btn" onclick="tnGoToBracket(<?= $bid ?>)">
									<?php if ($canManage || $canRecordResult): ?><i class="fas fa-play"></i> Run Bracket<?php else: ?><i class="fas fa-eye"></i> View Bracket<?php endif; ?>
								</button>
								<?php endif; ?>
								<?php if ($canManage): ?>
								<?php if (!$_canRun && count($pList) >= $_genMin && $_isSetup): ?>
								<button class="tn-btn tn-btn-primary tn-btn-sm" onclick="tnGenerateMatches(<?= $bid ?>, <?= $tid ?>)"><i class="fas fa-play"></i> <?= $_genLabel ?></button>
								<?php endif; ?>
								<div class="tn-bracket-actions-desktop tn-actrow">
									<?php if ($_rosterOpen): ?>
									<div class="tn-actgroup" role="group" aria-label="<?= $_isTeamB ? 'Teams' : 'Participants' ?>">
										<span class="tn-actgroup-lbl"><?= $_isTeamB ? 'Teams' : 'Fighters' ?></span>
										<?php if ($_isTeamB): ?>
										<button class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnOpenAddTeamModal(<?= $bid ?>, <?= $tid ?>)"><i class="fas fa-plus"></i> New</button>
										<button class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnOpenAssignTeamsModal(<?= $bid ?>)" data-tip="Assign registered teams to this bracket"><i class="fas fa-user-check"></i> From roster</button>
										<?php else: ?>
										<button class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnOpenAddParticipantModal(<?= $bid ?>, <?= $tid ?>)"><i class="fas fa-plus"></i> Add</button>
										<button class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnOpenAssignParticipantsModal(<?= $bid ?>)" data-tip="Assign registered participants to this bracket"><i class="fas fa-user-check"></i> From roster</button>
										<button class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnOpenBulkAddModal(<?= $bid ?>, <?= $tid ?>)" data-tip="Paste a list of names, one per line"><i class="fas fa-clipboard-list"></i> Paste list</button>
										<?php endif; ?>
									</div>
									<?php elseif ($_lateOpen): ?>
									<?php /* Late entrants: a running Points or Swiss bracket takes a new fighter (or team). */ ?>
									<button class="tn-btn tn-btn-outline tn-btn-sm" onclick="<?= $_isTeamB ? 'tnOpenAddTeamModal' : 'tnOpenAddParticipantModal' ?>(<?= $bid ?>, <?= $tid ?>)" data-tip="<?= $_isPoints ? 'Add a late entrant: they start with empty score cells.' : 'Add a late entrant: they are paired from the next round nobody has fought in.' ?>"><i class="fas fa-user-plus"></i> Late entrant</button>
									<?php else: ?>
									<span class="tn-locked" data-tip="<?= $_isTeamB ? 'Teams' : 'Participants' ?> are locked once the bracket starts."><i class="fas fa-lock" aria-hidden="true"></i> Roster locked</span>
									<?php endif; ?>
									<button class="tn-btn tn-btn-outline tn-btn-sm" onclick="tnOpenEditBracketModal(<?= $bid ?>, <?= $_editJson ?>)"><i class="fas fa-pencil-alt"></i> Edit</button>
									<details class="tn-menu">
										<summary class="tn-btn tn-btn-outline tn-btn-sm" aria-label="More bracket actions"><i class="fas fa-ellipsis-h" aria-hidden="true"></i> More</summary>
										<div class="tn-menu-pop" role="menu">
											<button type="button" class="tn-menu-item" role="menuitem" onclick="this.closest('details').open=false;tnCopyBracket(<?= $bid ?>, <?= $tid ?>)"><i class="fas fa-copy"></i><span><strong>Copy bracket</strong><small>New bracket in setup with the same fighters.</small></span></button>
											<?php if ($_isPoints && $b['Status'] === 'active'): ?>
											<button type="button" class="tn-menu-item" role="menuitem" onclick="this.closest('details').open=false;tnFinalizePointsBracket(<?= $bid ?>)"><i class="fas fa-flag-checkered"></i><span><strong>Finalize bracket</strong><small>Locks scoring and records the final standings.</small></span></button>
											<?php endif; ?>
											<?php if (($b['Method'] ?? '') === 'ironman' && $b['Status'] === 'active'): ?>
											<button type="button" class="tn-menu-item" role="menuitem" onclick="this.closest('details').open=false;tnIronmanFinish(<?= $bid ?>)"><i class="fas fa-flag-checkered"></i><span><strong>Finish ironman</strong><small>Ends the fighting and records the final standings.</small></span></button>
											<?php endif; ?>
											<?php if (in_array($b['Status'] ?? '', ['complete', 'finalized'], true)): ?>
											<?php $_rmM = $b['Method'] ?? ''; ?>
											<button type="button" class="tn-menu-item tn-reopen-item" role="menuitem" onclick="this.closest('details').open=false;tnReopenBracket(<?= $bid ?>)"><i class="fas fa-lock-open"></i><span><strong>Reopen bracket</strong><small><?= $_rmM === 'points' ? 'Unlocks scoring to correct it. Every score is kept; finalize again when done.' : ($_rmM === 'ironman' ? 'Lets you record or undo fights again. Every fight is kept; finish again when done.' : 'Unlocks the results to correct them: reset a match or set a fighter back to Active. Every result is kept.') ?></small></span></button>
											<?php elseif (($b['Status'] ?? '') === 'active' && !in_array($b['Method'] ?? '', ['points', 'ironman'], true) && count($mList) > 0): ?>
											<?php if (tnNothingToFight($mList)): ?>
											<button type="button" class="tn-menu-item tn-finish-item" role="menuitem" onclick="this.closest('details').open=false;tnFinishBracket(<?= $bid ?>)"><i class="fas fa-flag-checkered"></i><span><strong>Finish bracket</strong><small>Nothing is left to fight. Records the final standings<?= in_array($b['Method'] ?? '', ['round-robin', 'swiss'], true) ? ' (a tie for first asks: tiebreaker or joint winners)' : '' ?>.</small></span></button>
											<?php endif; ?>
											<?php endif; ?>
											<?php if (($b['Method'] ?? '') === 'swiss' && ($b['Status'] ?? '') === 'active' && count($mList) > 0): ?>
											<button type="button" class="tn-menu-item tn-endswiss-item" role="menuitem" onclick="this.closest('details').open=false;tnEndSwissEarly(<?= $bid ?>)"><i class="fas fa-step-forward"></i><span><strong>End after this round</strong><small>No more rounds are paired: the round in play is the last. The rounds after it are removed.</small></span></button>
											<?php endif; ?>
											<?php if ($_isRegen && count($pList) >= $_genMin): ?>
											<div class="tn-menu-sep" role="separator"></div>
											<button type="button" class="tn-btn tn-btn-primary tn-btn-sm tn-regen-btn tn-menu-item tn-menu-danger" role="menuitem" data-bid="<?= $bid ?>" data-tid="<?= $tid ?>" <?php $_mc = tnMatchCounts($mList); $_mcIm = (($b['Method'] ?? '') === 'ironman'); ?>data-match-count="<?= $_mc['total'] ?>" data-match-unit="<?= $_mcIm ? 'fight' : 'match' ?>" onclick="tnRegenArm(this, event)"><i class="fas fa-redo"></i><span><strong>Re-generate draw</strong><small><?php if ($_mcIm): ?>Throws away all <?= $_mc['total'] ?> recorded fight<?= $_mc['total'] === 1 ? '' : 's' ?> and starts the ironman again.<?php else: ?>Throws away all <?= $_mc['total'] ?> match<?= $_mc['total'] === 1 ? '' : 'es' ?><?= $_mc['done'] ? ', including ' . $_mc['done'] . ' recorded result' . ($_mc['done'] === 1 ? '' : 's') : '' ?>, and draws a new bracket.<?php endif; ?> Asks you to click twice.</small></span></button>
											<?php endif; ?>
											<div class="tn-menu-sep" role="separator"></div>
											<button type="button" class="tn-menu-item tn-menu-danger" role="menuitem" onclick="this.closest('details').open=false;tnDeleteBracket(<?= $bid ?>, <?= $tid ?>)"><i class="fas fa-trash"></i><span><strong>Delete bracket</strong><small>Removes the bracket, its draw and every result. Cannot be undone.</small></span></button>
										</div>
									</details>
								</div>
								<?php
									$_mIsTeam = $_isTeamB;
									$_mIsRegen = $_isRegen;
									$_mCanGen = !$_canRun && count($pList) >= $_genMin && $_isSetup;
								?>
								<div class="tn-bracket-actions-mobile">
									<button type="button" class="tn-btn tn-btn-outline tn-bracket-more-mobile"
										onclick="tnMobileBracketMore(<?= $bid ?>, <?= $tid ?>, <?= $_mIsTeam ? 'true' : 'false' ?>, <?= $_editJson ?>)" aria-label="More bracket actions">
										<i class="fas fa-ellipsis-h"></i> More
									</button>
								</div>
								<?php endif; ?>
							</div>
						</div>
						<div class="tn-bracket-body">
							<?php if (count($pList) > 0): ?>
							<div class="tn-legend" aria-label="What the badges mean">
								<span><span class="tn-pid" aria-hidden="true">7</span> Player number (same in every bracket)</span>
								<?php if (($b['Participants'] ?? 'individual') === 'team'): ?>
								<span><span class="tn-pill tn-pill-team-wl" aria-hidden="true">Lv 3</span> Team warrior level: members' levels added up (Warrior orders 1–10, Warlord 11, Knight of the Sword 12)</span>
								<?php else: ?>
								<span><span class="tn-pill tn-pill-warrior" aria-hidden="true">3</span> Orders of the Warrior</span>
								<span><span class="tn-pill tn-pill-warlord" aria-hidden="true">W</span> Warlord</span>
								<span><span class="tn-pill tn-pill-knight" aria-hidden="true">K</span> Knight of the Sword</span>
								<?php endif; ?>
							</div>
							<?php endif; ?>
							<?php if (count($pList) === 0): ?>
							<div class="tn-empty">No participants yet.</div>
							<?php elseif (in_array($b['Status'], ['complete', 'finalized'], true) && !empty($standingsData[$bid])): ?>
<?php
	// Build lookup from ParticipantId -> full participant data (for pills + park)
	$_pLookup = [];
	foreach ($pList as $_part) { $_pLookup[(int)$_part['ParticipantId']] = $_part; }
	// One ranking rule: places come straight from GetStandings (Rank + Placed), the
	// same rows the Standings tab, leaderboard, report and export read. Tied rows share
	// a Rank; unplaced rows (disqualified, annulled, never scored) come last without one.
	$_standings = $standingsData[$bid];
	$_plRows = [];
	$_rankCount = [];
	foreach ($_standings as $_srow) {
		if (($_srow['Placed'] ?? true) !== false && (int)($_srow['Rank'] ?? 0) > 0) {
			$_rk = (int)$_srow['Rank'];
			$_rankCount[$_rk] = ($_rankCount[$_rk] ?? 0) + 1;
		}
	}
	foreach ($_standings as $_srow) {
		$_rk = (int)($_srow['Rank'] ?? 0);
		$_placed = ($_srow['Placed'] ?? true) !== false && $_rk > 0;
		$_plRows[] = ['type' => 'entry', 'pl' => $_placed ? $_rk : 0, 'tied' => $_placed && ($_rankCount[$_rk] ?? 0) > 1, 'data' => $_srow];
	}
?>
							<ul class="tn-placement-list">
								<?php foreach ($_plRows as $_row): ?>
								<?php if ($_row['type'] === 'spacer'): ?>
								<li class="tn-placement-spacer" aria-hidden="true"></li>
								<?php else: $_pd = $_row['data']; $_pp = $_pLookup[(int)$_pd['ParticipantId']] ?? []; $_plStatus = $_pd['Status'] ?? ($_pp['Status'] ?? 'active'); ?>
								<li>
									<span class="tn-placement-num"<?= !empty($_row['tied']) ? ' data-tip="Tied"' : '' ?>><?= $_row['pl'] ? (!empty($_row['tied']) ? 'T-' : '') . tnOrdinal($_row['pl']) : '<span class="tn-muted" data-tip="Not placed">&ndash;</span>' ?></span>
									<?php if ($_pd['IsTeam'] ?? false): ?>
									<span style="flex:1"><?= htmlspecialchars($_pd['Alias'] ?? '—') ?>
										<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle"><span class="tn-pill tn-pill-team-wl" data-tip="Team warrior level: members’ Warrior levels added up">Lv <?= (int)($_pd['TeamWarriorLevel'] ?? 0) ?></span></span>
										<?php if ($_plStatus === 'withdrawn'): ?><span class="tn-pstatus-pill tn-pstatus-pill-withdrawn">WD</span><?php elseif ($_plStatus === 'disqualified'): ?><span class="tn-pstatus-pill tn-pstatus-pill-disqualified">DQ</span><?php endif; ?>
									</span>
									<?php if (!empty($_pd['Members'])): ?>
									<button type="button" class="tn-team-roster-btn" onclick="tnToggleRoster(this)" data-roster-count="<?= (int)(count($_pd['Members'])) ?>" aria-expanded="false" data-tip="Show or hide who is on this team"><?= tnRosterBtnHtml((int)(count($_pd['Members'])), false) ?></button>
									<?php endif; ?>
									<?php else: ?>
									<span style="flex:1"><?= htmlspecialchars($_pd['Alias'] ?? '—') ?><?= !empty($_pp) ? tnParticipantPills($_pp) : '' ?><?php if ($_plStatus === 'withdrawn'): ?><span class="tn-pstatus-pill tn-pstatus-pill-withdrawn">WD</span><?php elseif ($_plStatus === 'disqualified'): ?><span class="tn-pstatus-pill tn-pstatus-pill-disqualified">DQ</span><?php endif; ?></span>
									<?php $_parkDisp = $_pp['ParkName'] ?? $_pd['ParkName'] ?? ''; ?>
									<?php if (!empty($_parkDisp)): ?>
									<span class="tn-muted tn-plist-sub" style="font-size:12px"><?= htmlspecialchars($_parkDisp) ?></span>
									<?php endif; ?>
									<?php endif; ?>
								</li>
								<?php if (($_pd['IsTeam'] ?? false) && !empty($_pd['Members'])): ?>
								<li class="tn-team-roster-sub" style="display:none;flex-wrap:wrap;padding:4px 6px 6px 42px;gap:0">
									<?php foreach ($_pd['Members'] as $_tm): ?>
									<span class="tn-roster-member"><?= htmlspecialchars($_tm['Persona'] ?? '') ?><span class="tn-pill tn-pill-team-wl" data-tip="Warrior level" style="margin-left:3px">Lv <?= (int)$_tm['WarriorLevel'] ?></span></span>
									<?php endforeach; ?>
								</li>
								<?php endif; ?>
								<?php endif; ?>
								<?php endforeach; ?>
							</ul>
							<?php else: ?>
<?php $isDnd = $canManage && in_array($b['Seeding'] ?? '', ['manual','random-manual','glicko2-manual']); ?>
							<ul class="tn-participant-list<?= $isDnd ? ' tn-dnd-list' : '' ?>"<?= $isDnd ? ' data-bracket-id="' . $bid . '"' : '' ?>>
								<?php foreach ($pList as $i => $p): ?>
								<?php $_pStatus = $p['Status'] ?? 'active'; $_pStatusClass = ($_pStatus !== 'active') ? ' tn-pstatus-' . htmlspecialchars($_pStatus) : ''; ?>
								<li class="<?= $_pStatusClass ?>"<?= $isDnd ? ' data-pid="' . (int)$p['ParticipantId'] . '"' : '' ?> data-participant-id="<?= (int)$p['ParticipantId'] ?>" data-status="<?= htmlspecialchars($_pStatus) ?>">
																		<?php if ($isDnd): ?><span class="tn-dnd-handle" data-tn-no-swipe><i class="fas fa-grip-lines"></i></span><?php endif; ?>
									<?php $_pidBadge = !empty($p['IsTeam']) ? '' : tnPidShield((int)($p['ParticipantNumber'] ?? 0)); ?><?= $_pidBadge !== '' ? $_pidBadge : '<span class="' . ($isDnd ? 'tn-seed-enhanced' : 'tn-participant-seed') . '">' . ($i + 1) . '</span>' ?>
								<?php if ($p['IsTeam'] ?? false): ?>
									<span style="flex:1"><span class="tn-alias-text" data-alias="<?= htmlspecialchars($p['Alias'] ?? '', ENT_QUOTES) ?>"><?= htmlspecialchars($p['Alias'] ?: '—') ?></span><?php if ($canManage): ?><button class="tn-alias-edit" data-pid="<?= (int)$p['ParticipantId'] ?>" data-bid="<?= $bid ?>" data-tip="Edit name" aria-label="Edit name" onclick="tnEditAlias(this)"><i class="fas fa-pen"></i></button><?php endif; ?>
										<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle"><span class="tn-pill tn-pill-team-wl" data-tip="Team warrior level: members’ Warrior levels added up">Lv <?= (int)($p['WarriorLevel'] ?? 0) ?></span></span>
									</span>
									<?php if (!empty($p['Members'])): ?>
									<button type="button" class="tn-team-roster-btn" onclick="tnToggleRoster(this)" data-roster-count="<?= (int)(count($p['Members'])) ?>" aria-expanded="false" data-tip="Show or hide who is on this team"><?= tnRosterBtnHtml((int)(count($p['Members'])), false) ?></button>
									<?php endif; ?>
									<?php if ($canManage): ?>
									<span class="tn-status-wrap"><button type="button" class="tn-status-btn" onclick="tnToggleParticipantMenu(this)" data-tip="Set status" aria-label="Set status" aria-haspopup="menu" aria-expanded="false"><i class="fas fa-ellipsis-v" aria-hidden="true"></i></button><div class="tn-status-menu" role="menu" aria-label="Participant status"><button type="button" role="menuitem" tabindex="-1" class="tn-status-menu-item<?= $_pStatus==='active'?' tn-sm-active':'' ?>" onclick="tnSetParticipantStatus(<?= (int)$p['ParticipantId'] ?>, 'active', <?= $bid ?>, this)"><span class="tn-sm-dot tn-sm-dot-active"></span>Active</button><button type="button" role="menuitem" tabindex="-1" class="tn-status-menu-item<?= $_pStatus==='withdrawn'?' tn-sm-active':'' ?>" onclick="tnWithdrawIntent(<?= (int)$p['ParticipantId'] ?>, 'withdrawn', <?= $bid ?>, this)"><span class="tn-sm-dot tn-sm-dot-withdrawn"></span>Withdrawn</button><button type="button" role="menuitem" tabindex="-1" class="tn-status-menu-item<?= $_pStatus==='disqualified'?' tn-sm-active':'' ?>" onclick="tnWithdrawIntent(<?= (int)$p['ParticipantId'] ?>, 'disqualified', <?= $bid ?>, this)"><span class="tn-sm-dot tn-sm-dot-disqualified"></span>Disqualified</button></div></span>
									<?php if (in_array($b['Status'] ?? '', ['setup', ''], true)): ?><button class="tn-remove-participant" data-pid="<?= (int)$p['ParticipantId'] ?>" data-bid="<?= $bid ?>" data-tid="<?= $tid ?>" data-tip="Remove participant" onclick="tnRemoveParticipant(this)">&times;</button><?php else: ?><button class="tn-remove-participant" disabled data-tip="Participants are locked once the bracket starts." aria-label="Remove participant (locked)">&times;</button><?php endif; ?>
									<?php endif; ?>
								<?php else: ?>
									<span style="flex:1">
										<?php if (!empty($p['Persona'])): ?>
											<?php if ($p['MundaneId'] > 0): ?><span class="tn-alias-text" data-alias="<?= htmlspecialchars($p['Alias'] ?? '', ENT_QUOTES) ?>"><a href="<?= UIR ?>Player/profile/<?= $p['MundaneId'] ?>" class="tn-plink"><?= htmlspecialchars($p['Alias'] ?: $p['Persona']) ?></a></span><?php else: ?><span class="tn-alias-text" data-alias="<?= htmlspecialchars($p['Alias'] ?? '', ENT_QUOTES) ?>"><?= htmlspecialchars($p['Alias'] ?: $p['Persona']) ?></span><?php endif; ?><?php if ($canManage): ?><button class="tn-alias-edit" data-pid="<?= (int)$p['ParticipantId'] ?>" data-bid="<?= $bid ?>" data-tip="Edit name" aria-label="Edit name" onclick="tnEditAlias(this)"><i class="fas fa-pen"></i></button><?php endif; ?>
											<?= tnParticipantPills($p) ?>
											<?php if ($p['Alias'] && $p['Alias'] !== $p['Persona']): ?>
												<span class="tn-muted" style="font-size:12px">(<?= htmlspecialchars($p['Persona']) ?>)</span>
											<?php endif; ?>
										<?php else: ?>
											<span class="tn-alias-text" data-alias="<?= htmlspecialchars($p['Alias'] ?? '', ENT_QUOTES) ?>"><?= htmlspecialchars($p['Alias'] ?: '—') ?></span><?php if ($canManage): ?><button class="tn-alias-edit" data-pid="<?= (int)$p['ParticipantId'] ?>" data-bid="<?= $bid ?>" data-tip="Edit name" aria-label="Edit name" onclick="tnEditAlias(this)"><i class="fas fa-pen"></i></button><?php endif; ?><?= tnParticipantPills($p) ?>
										<?php endif; ?>
										<?php if ($_pStatus === 'withdrawn'): ?><span class="tn-pstatus-pill tn-pstatus-pill-withdrawn">WD</span><?php endif; ?>
										<?php if ($_pStatus === 'disqualified'): ?><span class="tn-pstatus-pill tn-pstatus-pill-disqualified">DQ</span><?php endif; ?>
									</span>
									<?php if (!empty($p['ParkName'])): ?>
									<span class="tn-muted tn-plist-sub" style="font-size:12px"><?= htmlspecialchars($p['ParkName']) ?></span>
									<?php endif; ?>
									<?php if ($canManage): ?>
									<span class="tn-status-wrap"><button type="button" class="tn-status-btn" onclick="tnToggleParticipantMenu(this)" data-tip="Set status" aria-label="Set status" aria-haspopup="menu" aria-expanded="false"><i class="fas fa-ellipsis-v" aria-hidden="true"></i></button><div class="tn-status-menu" role="menu" aria-label="Participant status"><button type="button" role="menuitem" tabindex="-1" class="tn-status-menu-item<?= $_pStatus==='active'?' tn-sm-active':'' ?>" onclick="tnSetParticipantStatus(<?= (int)$p['ParticipantId'] ?>, 'active', <?= $bid ?>, this)"><span class="tn-sm-dot tn-sm-dot-active"></span>Active</button><button type="button" role="menuitem" tabindex="-1" class="tn-status-menu-item<?= $_pStatus==='withdrawn'?' tn-sm-active':'' ?>" onclick="tnWithdrawIntent(<?= (int)$p['ParticipantId'] ?>, 'withdrawn', <?= $bid ?>, this)"><span class="tn-sm-dot tn-sm-dot-withdrawn"></span>Withdrawn</button><button type="button" role="menuitem" tabindex="-1" class="tn-status-menu-item<?= $_pStatus==='disqualified'?' tn-sm-active':'' ?>" onclick="tnWithdrawIntent(<?= (int)$p['ParticipantId'] ?>, 'disqualified', <?= $bid ?>, this)"><span class="tn-sm-dot tn-sm-dot-disqualified"></span>Disqualified</button></div></span>
									<?php if (in_array($b['Status'] ?? '', ['setup', ''], true)): ?><button class="tn-remove-participant" data-pid="<?= (int)$p['ParticipantId'] ?>" data-bid="<?= $bid ?>" data-tid="<?= $tid ?>" data-tip="Remove participant" onclick="tnRemoveParticipant(this)">&times;</button><?php else: ?><button class="tn-remove-participant" disabled data-tip="Participants are locked once the bracket starts." aria-label="Remove participant (locked)">&times;</button><?php endif; ?>
									<?php endif; ?>
								<?php endif; ?>
								</li>
								<?php if (($p['IsTeam'] ?? false) && !empty($p['Members'])): ?>
								<li class="tn-team-roster-sub" style="display:none;flex-wrap:wrap;padding:4px 6px 6px 46px;gap:0">
									<?php foreach ($p['Members'] as $_pm): ?>
									<span class="tn-roster-member"><?= htmlspecialchars($_pm['Persona'] ?? '') ?><span class="tn-pill tn-pill-team-wl" data-tip="Warrior level" style="margin-left:3px">Lv <?= (int)$_pm['WarriorLevel'] ?></span></span>
									<?php endforeach; ?>
								</li>
								<?php endif; ?>
								<?php endforeach; ?>
							</ul>
							<?php endif; ?>

							<?php if (($b['Method'] ?? '') === 'points'): ?>
							<?php /* Drawn by renderPointsView, the same code as the Run view's grid. */ ?>
							<div class="tn-points-card" data-bid="<?= $bid ?>" data-points="<?= htmlspecialchars(json_encode(['Bracket' => $b, 'PointStandings' => $bd['PointStandings'] ?? []]), ENT_QUOTES) ?>"></div>
							<?php endif; /* method === points */?>

							<?php if (($b['Method'] ?? '') !== 'points' && count($mList) > 0): ?>
<?php $_isIronman = ($b['Method'] === 'ironman'); $_seqId = 'tn-seq-' . $bid; ?>
							<div style="margin-top:12px;border-top:1px solid var(--ork-border);padding-top:10px">
								<?php $_mcHdr = tnMatchCounts($mList); ?>
								<!-- Collapsed by default so eight brackets don't stack eight full tables. -->
								<button type="button" class="tn-seq-toggle" onclick="tnToggleSeq('<?= $_seqId ?>');this.setAttribute('aria-expanded', this.getAttribute('aria-expanded') === 'true' ? 'false' : 'true')" aria-expanded="false" aria-controls="<?= $_seqId ?>">
									<i class="fas fa-chevron-down" id="<?= $_seqId ?>-icon" style="transform:rotate(-90deg);transition:transform .2s" aria-hidden="true"></i>
									<span><?= $_isIronman ? 'Fight sequence' : 'Match results' ?></span>
									<span class="tn-seq-count"><?= $_isIronman ? count($mList) . ' fight' . (count($mList) === 1 ? '' : 's') : $_mcHdr['done'] . ' of ' . $_mcHdr['total'] . ' played' ?></span>
								</button>
								<div id="<?= $_seqId ?>" style="display:none;margin-top:8px">
								<?php $_isTeamBracket = ($b['Participants'] ?? 'individual') === 'team'; ?>
								<?php $_side = $_isTeamBracket ? 'Team' : 'Participant'; $_resLabels = ['1-wins' => $_side . ' 1 wins', '2-wins' => $_side . ' 2 wins', 'tie' => 'Tie', 'forfeit' => $_side . ' 1 forfeits', 'disqualified' => $_side . ' 1 disqualified', '1-forfeits' => $_side . ' 1 forfeits', '2-forfeits' => $_side . ' 2 forfeits', '1-is-disqualified' => $_side . ' 1 disqualified', '2-is-disqualified' => $_side . ' 2 disqualified'];
								// Result key => [side, verb]: labels name the side ('<Team name> wins') when its alias is known.
								$_resSides = ['1-wins' => [1, 'wins'], '2-wins' => [2, 'wins'], 'forfeit' => [1, 'forfeits'], 'disqualified' => [1, 'disqualified'], '1-forfeits' => [1, 'forfeits'], '2-forfeits' => [2, 'forfeits'], '1-is-disqualified' => [1, 'disqualified'], '2-is-disqualified' => [2, 'disqualified']]; ?>
								<?php $_mMax = tnMaxRoundBySide($mList); ?>
								<table class="tn-table tn-match-results-table">
									<thead>
										<tr>
											<th><?= $_isIronman ? 'Fight' : 'Round' ?></th>
											<?php if ($_isIronman): /* an ironman records the winner only: no losses */ ?>
											<th>Winner</th>
											<?php else: ?>
											<th><?= $_isTeamBracket ? 'Team 1' : 'Participant 1' ?></th>
											<th>Result</th>
											<th><?= $_isTeamBracket ? 'Team 2' : 'Participant 2' ?></th>
											<?php endif; ?>
										</tr>
									</thead>
									<tbody>
										<?php foreach ($mList as $m): ?>
										<?php
											$_mVoided = !empty($m['Voided']); $_mWin = tnMatchWinnerSide($m['Result'] ?? '');
											// One side empty and the result empty, a bye, or the present side advancing = a bye.
											// Ironman fights never count (an ironman records no loser).
											$_mE1 = trim((string)($m['Participant1Alias'] ?? '')) === ''; $_mE2 = trim((string)($m['Participant2Alias'] ?? '')) === '';
											$_mElim = in_array($b['Method'] ?? '', ['single', 'double'], true); $_mRes = $m['Result'] ?? '';
											$_mBye = !$_isIronman && ($_mE1 xor $_mE2) && (in_array($_mRes, ['1-is-bye', '2-is-bye'], true) || ($_mRes === '' && !$_mElim) || $_mWin === ($_mE1 ? 2 : 1));
										?>
										<tr<?= $_mVoided ? ' class="tn-match-voided"' : '' ?>>
											<td class="tn-muted" data-order="<?= (int)($_isIronman ? ($m['Match'] ?? 0) : ($m['Round'] ?? 0)) ?>"><?php if ($_isIronman): ?>#<?= htmlspecialchars($m['Match'] ?? '') ?><?php else: ?><?= htmlspecialchars(tnRoundName((string)($b['Method'] ?? ''), (string)($m['BracketSide'] ?? ''), (int)($m['Round'] ?? 0), $_mMax)) ?><?php endif; ?></td>
											<?php if ($_isIronman): ?>
											<td><?= htmlspecialchars(trim((string)($m['Participant' . ($_mWin === 2 ? 2 : 1) . 'Alias'] ?? '')) ?: '—') ?></td>
											<?php else: ?>
											<td><?php if ($_mWin === 1): ?><i class="fas fa-circle" style="color:#38a169;font-size:8px;margin-right:5px;vertical-align:middle"></i><?php endif; ?><?= htmlspecialchars($m['Participant1Alias'] ?? '—') ?></td>
											<td class="tn-muted" style="text-align:center"><?php if ($_mVoided): ?><span class="tn-pstatus-pill tn-match-void-pill" data-tip="Voided — excluded from standings">VOID</span><?php elseif ($_mBye): ?>Bye<?php else: ?><?php
												$_rs = $_resSides[$_mRes] ?? null; $_rsName = $_rs ? trim((string)($m['Participant' . $_rs[0] . 'Alias'] ?? '')) : '';
												echo htmlspecialchars($_rsName !== '' ? $_rsName . ' ' . $_rs[1] : ($_resLabels[$_mRes] ?? ($_mRes ?: '—')));
											?><?php endif; ?></td>
											<td><?php if ($_mWin === 2): ?><i class="fas fa-circle" style="color:#38a169;font-size:8px;margin-right:5px;vertical-align:middle"></i><?php endif; ?><?= htmlspecialchars($m['Participant2Alias'] ?? '—') ?></td>
											<?php endif; ?>
										</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
								</div>
							</div>
							<?php elseif (count($pList) > 0 && !in_array($b['Method'] ?? '', ['points', 'ironman'], true) && in_array($b['Status'] ?? '', ['setup', ''], true)): ?>
							<div class="tn-empty" style="margin-top:10px;padding-top:10px;border-top:1px solid var(--ork-border)">
								No draw yet.<?= $canManage ? ' Use Generate draw to create the matches.' : '' ?>
							</div>
							<?php endif; ?>
						</div>
					</div>
					<?php endforeach; ?>
