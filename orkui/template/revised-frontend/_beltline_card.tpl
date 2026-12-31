<?php if (empty($isOwnProfile)) return; ?>
<?php
$_blSince   = fn ($d) => ($d && $d !== '0000-00-00' && strtotime($d)) ? date('M Y', strtotime($d)) : '';
$_blLabels  = $BeltlineLabels ?? [];
$_blOrder   = $ProtegePeerages ?? [];
$_blMine    = $MyBeltline ?? ['Peers' => [], 'Associates' => []];
$_blPend    = $BeltlinePending ?? ['Incoming' => [], 'Outgoing' => []];
$_blIncoming = $_blPend['Incoming'] ?? [];
$_blOutgoing = $_blPend['Outgoing'] ?? [];
$_blCanAdd  = !empty($BeltlineMyRanks);
// Group one column's rows by peerage, in ProtegePeerages() order.
$_blGroup = function (array $confirmed, array $pending) use ($_blOrder) {
    $g = [];
    foreach ($confirmed as $r) { $g[(string)($r['Peerage'] ?? '')]['c'][] = $r; }
    foreach ($pending as $r)   { $g[(string)($r['Peerage'] ?? '')]['p'][] = $r; }
    $out = [];
    foreach ($_blOrder as $p) { if (isset($g[$p])) { $out[$p] = $g[$p]; unset($g[$p]); } }
    foreach ($g as $p => $v)  { $out[$p] = $v; }
    return $out;
};
$_blCols = [
    'peer' => [
        'id' => 'pn-bl-col-peers', 'title' => 'My Peers', 'labelKey' => 'to',
        'confirmed' => $_blMine['Peers'] ?? [], 'idKey' => 'PeerId',
        'pending' => array_values(array_filter($_blOutgoing, fn ($r) => ($r['OtherIs'] ?? '') === 'peer')),
        'action' => 'relinquish', 'actionText' => 'Relinquish',
        'addText' => 'Add a peer',
    ],
    'associate' => [
        'id' => 'pn-bl-col-associates', 'title' => 'My Associates', 'labelKey' => 'many',
        'confirmed' => $_blMine['Associates'] ?? [], 'idKey' => 'RecipientId',
        'pending' => array_values(array_filter($_blOutgoing, fn ($r) => ($r['OtherIs'] ?? '') === 'associate')),
        'action' => 'release', 'actionText' => 'Release',
        'addText' => 'Add an associate',
    ],
];
?>
<section class="pna-card pn-bl-card" id="pn-bl-card" aria-labelledby="pn-bl-title">
	<div class="pn-bl-card-head">
		<div style="display:flex;align-items:center;gap:6px;min-width:0"><h3 class="pn-bl-card-title" id="pn-bl-title"><i class="fas fa-link" aria-hidden="true"></i> My Beltline</h3><button type="button" class="orkdoc-help-btn" data-tip="Learn more about My Beltline in the ORK help library." aria-label="Learn more about My Beltline in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('my-beltline')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></div>
	</div>

	<?php if (count($_blIncoming)) : ?>
	<div class="pn-bl-incoming" id="pn-bl-incoming">
		<div class="pn-bl-incoming-head">Waiting for you (<span id="pn-bl-incoming-count"><?= count($_blIncoming) ?></span>)</div>
		<ul class="pn-bl-list pn-bl-incoming-list" id="pn-bl-incoming-list">
			<?php foreach ($_blIncoming as $_r) :
				$_blThey   = htmlspecialchars((string)$_r['OtherPersona']);
				$_blTitle  = htmlspecialchars((string)$_r['TitleName']);
				$_blWhen   = $_blSince($_r['StartDate'] ?? '');
				$_blIsPeer = ($_r['OtherIs'] ?? '') === 'peer';
				$_blRid    = (int)$_r['RequestId'];
			?>
			<li class="pn-bl-incoming-row" data-request-id="<?= $_blRid ?>">
				<div class="pn-bl-incoming-text">
					<div>
						<?php if ($_blIsPeer) : ?><?= $_blThey ?> names you as their <?= $_blTitle ?><?php else : ?><?= $_blThey ?> says you took them as their <?= $_blTitle ?><?php endif; ?>
						<?php if ($_blWhen !== '') : ?><span class="pn-bl-since">&middot; since <?= htmlspecialchars($_blWhen) ?></span><?php endif; ?>
					</div>
					<?php if (trim((string)($_r['Note'] ?? '')) !== '') : ?><div class="pn-bl-note-line">&ldquo;<?= htmlspecialchars((string)$_r['Note']) ?>&rdquo;</div><?php endif; ?>
				</div>
				<div class="pn-bl-incoming-actions">
					<button type="button" class="pn-bl-btn pn-bl-btn-confirm" data-bl-action="confirm" data-request-id="<?= $_blRid ?>" aria-label="Confirm <?= $_blThey ?> as your <?= $_blIsPeer ? 'peer' : 'associate' ?>"><i class="fas fa-check" aria-hidden="true"></i> Confirm</button>
					<button type="button" class="pn-bl-btn pn-bl-btn-decline" data-bl-action="decline" data-request-id="<?= $_blRid ?>" aria-label="Decline <?= $_blThey ?>&#039;s request"><i class="fas fa-xmark" aria-hidden="true"></i> Decline</button>
				</div>
			</li>
			<?php endforeach; ?>
		</ul>
	</div>
	<?php endif; ?>

	<div class="pn-bl-grid">
	<?php foreach ($_blCols as $_dir => $_c) :
		$_groups = $_blGroup($_c['confirmed'], $_c['pending']);
	?>
		<div class="pn-bl-col" id="<?= $_c['id'] ?>" data-direction="<?= $_dir ?>">
			<div class="pn-bl-col-head">
				<div class="pn-bl-col-title"><?= htmlspecialchars($_c['title']) ?></div>
				<?php if ($_dir === 'peer' || $_blCanAdd) : ?>
				<button type="button" class="pn-bl-add" data-bl-action="add" data-direction="<?= $_dir ?>"><i class="fas fa-plus" aria-hidden="true"></i> <?= htmlspecialchars($_c['addText']) ?></button>
				<?php endif; ?>
			</div>
			<?php if ($_dir === 'associate' && !$_blCanAdd) : ?>
			<p class="pn-bl-hint">Knights, Squires, People-at-Arms and Paragons can add associates here.</p>
			<?php endif; ?>
			<?php foreach ($_groups as $_p => $_g) : ?>
			<div class="pn-bl-group" data-peerage="<?= htmlspecialchars($_p) ?>">
				<div class="pn-bl-group-title"><?= htmlspecialchars($_blLabels[$_p][$_c['labelKey']] ?? $_p) ?></div>
				<ul class="pn-bl-list">
					<?php foreach (($_g['c'] ?? []) as $_r) :
						$_blWho   = htmlspecialchars((string)$_r['Persona']);
						$_blTtl   = htmlspecialchars((string)$_r['TitleName']);
						$_blWhen  = $_blSince($_r['Date'] ?? '');
						$_blAria  = $_dir === 'peer' ? "Relinquish your {$_blTtl} belt to {$_blWho}" : "Release {$_blWho} as your {$_blTtl}";
					?>
					<li class="pn-bl-row" data-awards-id="<?= (int)$_r['AwardsId'] ?>">
						<div class="pn-bl-row-main">
							<a class="pn-bl-name" href="<?= UIR ?>Player/profile/<?= (int)$_r[$_c['idKey']] ?>"><?= $_blWho ?></a>
							<span class="pn-bl-title"><?= $_blTtl ?></span>
							<?php if ($_blWhen !== '') : ?><span class="pn-bl-since">Since <?= htmlspecialchars($_blWhen) ?></span><?php endif; ?>
						</div>
						<button type="button" class="pn-bl-btn pn-bl-btn-end" data-bl-action="<?= $_c['action'] ?>" data-awards-id="<?= (int)$_r['AwardsId'] ?>" data-persona="<?= htmlspecialchars((string)$_r['Persona'], ENT_QUOTES) ?>" data-title="<?= htmlspecialchars((string)$_r['TitleName'], ENT_QUOTES) ?>" aria-label="<?= $_blAria ?>"><?= $_c['actionText'] ?></button>
					</li>
					<?php endforeach; ?>
					<?php foreach (($_g['p'] ?? []) as $_r) :
						$_blRel = htmlspecialchars(pnaRelTime($_r['CreatedAt'] ?? ''));
					?>
					<li class="pn-bl-row pn-bl-row-pending" data-request-id="<?= (int)$_r['RequestId'] ?>">
						<div class="pn-bl-row-main">
							<span class="pn-bl-name"><i class="fas fa-hourglass-half" aria-hidden="true"></i> <?= htmlspecialchars((string)$_r['OtherPersona']) ?></span>
							<?php if (trim((string)($_r['TitleName'] ?? '')) !== '') : ?><span class="pn-bl-title"><?= htmlspecialchars((string)$_r['TitleName']) ?></span><?php endif; ?>
							<span class="pn-bl-since">Awaiting their confirmation<?= $_blRel !== '' ? ' &middot; sent ' . $_blRel : '' ?></span>
						</div>
						<button type="button" class="pn-bl-btn pn-bl-btn-withdraw" data-bl-action="withdraw" data-request-id="<?= (int)$_r['RequestId'] ?>" aria-label="Withdraw your request to <?= htmlspecialchars((string)$_r['OtherPersona']) ?>">Withdraw</button>
					</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php endforeach; ?>
			<p class="pn-bl-empty"<?= count($_groups) ? ' hidden' : '' ?>>None on record yet.</p>
		</div>
	<?php endforeach; ?>
	</div>
	<div id="pn-bl-live" class="ork-sr-only" aria-live="polite"></div>
</section>
