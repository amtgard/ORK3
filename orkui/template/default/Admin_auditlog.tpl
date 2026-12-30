<?php
$_actionLabels = [
	'Player::CreatePlayer'         => 'Player Created',
	'Player::UpdatePlayer'         => 'Player Updated',
	'Player::SetImage'             => 'Photo Uploaded',
	'Player::SetWaiver'            => 'Waiver Uploaded',
	'Player::SetHeraldry'          => 'Heraldry Uploaded',
	'Player::RemoveImage'          => 'Photo Removed',
	'Player::RemoveHeraldry'       => 'Heraldry Removed',
	'Player::AddAward'             => 'Award Given',
	'Player::GiveAward'            => 'Award Given',
	'Player::RemoveAward'          => 'Award Deleted',
	'Player::revoke_award'         => 'Award Revoked',
	'Player::ReactivateAward'      => 'Award Reactivated',
	'Player::UpdateAward'          => 'Award Updated',
	'Player::ReconcileAward'       => 'Award Reconciled',
	'Player::MergePlayer'          => 'Players Merged',
	'Player::MovePlayer'           => 'Player Moved',
	'Player::SetPlayerSuspension'  => 'Suspension Changed',
	'Player::RemoveNote'           => 'Note Deleted',
	'Attendance::SetAttendance'         => 'Attendance Modified',
	'Attendance::RemoveAttendance'      => 'Attendance Removed',
	'Attendance::UpdateSelfSigninClass' => 'Sign-In Class Changed',
	'Player::SelfRegister'              => 'Self-Registration',
	'Player::DeleteAwardRecommendation' => 'Recommendation Removed',
	'Player::RestoreAwardRecommendation' => 'Recommendation Restored',
	'Player::AddSecondToRecommendation' => 'Recommendation Seconded',
	'Player::WithdrawSecond'            => 'Second Withdrawn',
	'Player::RevokeDues'           => 'Dues Revoked',
	'Kingdom::RemoveAward'         => 'Kingdom Award Deleted',
	'Park::CreatePark'             => 'Park Created',
	'Park::MergeParks'             => 'Parks Merged',
	'Park::TransferPark'           => 'Park Transferred',
	'Park::SetParkDetails'         => 'Park Details Updated',
	'Park::SetOfficer'             => 'Officer Assigned',
	'Park::VacateOfficer'          => 'Officer Vacated',
	'Park::AddParkDay'             => 'Park Day Added',
	'Park::EditParkDay'            => 'Park Day Updated',
	'Park::RemoveParkDay'          => 'Park Day Removed',
	'Park::RetirePark'             => 'Park Retired',
	'Park::RestorePark'            => 'Park Restored',
	'Kingdom::SetOfficer'              => 'Officer Assigned',
	'Kingdom::VacateOfficer'           => 'Officer Vacated',
	'Authorization::AddAuthorization'  => 'Permission Granted',
	'Authorization::RemoveAuthorization'=> 'Permission Revoked',
	'Unit::CreateUnit'                 => 'Unit Created',
	'Unit::RetireUnit'                 => 'Unit Retired',
	'Unit::RestoreUnit'                => 'Unit Restored',
	'Unit::ClaimUnit'                  => 'Unit Claimed',
	'Unit::TransferOwnership'          => 'Unit Ownership Transferred',
	'Legend::convert'                  => 'Marked as Legend',
	'Legend::undo'                     => 'Legend Status Removed',
	'Legend::setYear'                  => 'Legend Year Changed',
	'Legend::setWall'                  => 'Memory Wall Changed',
	'Legend::removeMemory'             => 'Memory Removed',
	'Legend::removeAuthorMemories'     => 'Memories Removed',
	'BonusCredit::grant'               => 'Bonus Credit Granted',
	'BonusCredit::revoke'              => 'Bonus Credit Removed',
	'BonusCredit::update'              => 'Bonus Credit Changed',
	'BonusCredit::createCategory'      => 'Bonus Credit Category Defined',
	'BonusCredit::archiveCategory'     => 'Bonus Credit Category Archived',
	'BonusCredit::restoreCategory'     => 'Bonus Credit Category Restored',
	'BonusCredit::addGranter'          => 'Bonus Credit Granter Added',
	'BonusCredit::removeGranter'       => 'Bonus Credit Granter Removed',
	'BonusCredit::adopt'               => 'Bonus Credit Adopted',
	'BonusCredit::withdraw'            => 'Bonus Credit Withdrawn',
	'BonusCredit::setAcceptsOutside'   => 'Bonus Credits From Other Kingdoms',
];

// ── JSON helpers (defined early — used in batch collector and render functions) ──
function _jsonExtract($json, $keys) {
	$out = [];
	foreach ($keys as $k) {
		if (preg_match('/"' . preg_quote($k, '/') . '"\s*:\s*(\d+)/', $json, $m))
			$out[$k] = (int)$m[1];
		elseif (preg_match('/"' . preg_quote($k, '/') . '"\s*:\s*"([^"\\\\]*)"/', $json, $m))
			$out[$k] = $m[1];
	}
	return $out;
}
function _jsonDecode($json, $fallbackKeys = []) {
	$r = @json_decode($json, true);
	if (is_array($r)) return $r;
	if ($fallbackKeys && is_string($json) && strlen($json) > 0)
		return _jsonExtract($json, $fallbackKeys);
	return [];
}

// ── Batch ID → Name lookups (precomputed in Controller_Admin::auditlog) ──
$_parkMap = $AuditParkMap ?? [];
$_kingdomMap = $AuditKingdomMap ?? [];
$_mundaneMap = $AuditMundaneMap ?? [];
$_eventMap = $AuditEventMap ?? [];
$_kawardMap = $AuditKawardMap ?? [];
$_unitMap = $AuditUnitMap ?? [];
$_classMap = $AuditClassMap ?? [];
$_filterPlayerNames = $AuditFilterPlayerNames ?? [];
$_entityFilterName = $AuditEntityFilterName ?? '';
$_bywhomInt = (int)($ByWhomFilter ?? 0);
$_entityInt = (int)($EntityFilter ?? 0);
$_entityType = $EntityTypeFilter ?? '';

// Helper: render an ID cell as "Name (link)" or plain "#id" fallback
function _auditIdLink($type, $id, $nameMap) {
	$id = (int)$id;
	if (!$id) return '—';
	$name = $nameMap[$id] ?? null;
	switch ($type) {
		case 'park':    $url = UIR . 'Park/profile/'    . $id; break;
		case 'kingdom': $url = UIR . 'Kingdom/profile/' . $id; break;
		case 'player':  $url = UIR . 'Player/profile/'  . $id; break;
		case 'event':   $url = UIR . 'Event/view/'      . $id; break;
		default:        return $name ? htmlspecialchars($name) . ' (#' . $id . ')' : '#' . $id;
	}
	$label = $name ? htmlspecialchars($name) . ' <span style="color:var(--ork-text-hint);font-size:var(--ork-font-size-xs)">#' . $id . '</span>' : '#' . $id;
	return '<a href="' . $url . '" style="color:var(--rp-accent)">' . $label . '</a>';
}

// Build a one-line summary from the action and stored JSON
function _auditSummary($method, $params, $prior, $post, $kawardMap = [], $parkMap = [], $kingdomMap = [], $classMap = [], $mundaneMap = [], $eventMap = [], $unitMap = []) {
	$p = _jsonDecode($params, ['ParkId','MundaneId','KingdomId','FromMundaneId','ToMundaneId','SuspendedUntil','ClassId','Credits']);
	$b = _jsonDecode($prior,  ['ParkId','park_id','KingdomId','kingdom_id','MundaneId','mundane_id','Persona','class_id','date','credits','dues_until','dues_for_life','name']);
	$a = _jsonDecode($post,   ['ParkId','park_id','KingdomId','MundaneId','mundane_id','Persona']);
	switch ($method) {
		case 'Player::SetImage':
		case 'Player::SetWaiver':
		case 'Player::SetHeraldry':
		case 'Player::RemoveImage':
		case 'Player::RemoveHeraldry':
			$_isRemove = strpos($method, 'Remove') !== false;
			$_kindMap = [
				'Player::SetImage' => 'Image', 'Player::SetWaiver' => 'Waiver', 'Player::SetHeraldry' => 'Heraldry',
				'Player::RemoveImage' => 'Image', 'Player::RemoveHeraldry' => 'Heraldry',
			];
			$_kind = $_kindMap[$method];
			$_labelMap = ['Image' => 'photo', 'Waiver' => 'waiver', 'Heraldry' => 'heraldry'];
			$_label = $_labelMap[$_kind];
			$_actor = !empty($p['SelfEdit']) ? 'self' : (!empty($p['AdminEdit']) ? 'admin' : (!empty($p['OfficerEdit']) ? 'officer' : ''));
			$_actorSuffix = ($_actor && $_actor !== 'self') ? ' by ' . $_actor : '';
			if ($_isRemove) {
				return 'Removed ' . $_label . $_actorSuffix;
			}
			$_meta = is_array($p[$_kind] ?? null) ? $p[$_kind] : [];
			$_bytes = (int)($_meta['bytes'] ?? 0);
			$_mime  = $_meta['mime'] ?? '';
			$_size = $_bytes >= 1024 * 1024
				? number_format($_bytes / (1024 * 1024), 1) . ' MB'
				: ($_bytes >= 1024 ? number_format($_bytes / 1024, 0) . ' KB' : $_bytes . ' B');
			$_extra = trim(($_mime ? $_mime : '') . ($_actor && $_actor !== 'self' ? ($_mime ? ', ' : '') . 'by ' . $_actor : ''));
			return 'Uploaded ' . $_label . ' (' . $_size . ($_extra ? ', ' . $_extra : '') . ')';
		case 'Player::CreatePlayer':
			$_persona = $a['Persona']  ?? $p['Persona']  ?? '';
			$_uname   = $a['UserName'] ?? $a['username'] ?? $p['UserName'] ?? '';
			$_pid     = (int)($a['park_id'] ?? $a['ParkId'] ?? $p['ParkId'] ?? 0);
			$_who     = $_persona !== '' ? $_persona : ($_uname !== '' ? $_uname : '(no persona)');
			$_actor   = !empty($p['AdminEdit']) ? 'admin' : (!empty($p['OfficerEdit']) ? 'officer' : '');
			$_park    = $_pid ? ($parkMap[$_pid] ?? 'park #' . $_pid) : '';
			return 'Created ' . htmlspecialchars($_who)
				. ($_park  ? ' in ' . htmlspecialchars($_park) : '')
				. ($_actor ? ' (by ' . $_actor . ')' : '');
		case 'Player::UpdatePlayer':
		case 'Player::update_player':
			$changed = [];
			if (($p['PasswordChanged'] ?? 0) == 1 || !empty($p['Password']))
				$changed[] = 'Password';
			$watchFields = ['Persona' => 'Persona', 'GivenName' => 'Given Name', 'Surname' => 'Surname',
			                'Email' => 'Email', 'UserName' => 'Username', 'Active' => 'Active',
			                'Waivered' => 'Waivered', 'Suspended' => 'Suspended', 'Restricted' => 'Restricted',
			                'NamePrefix' => 'Name Prefix', 'NameSuffix' => 'Name Suffix',
			                'SuffixComma' => 'Suffix Comma', 'PronunciationGuide' => 'Pronunciation Guide',
			                'ShowMundaneFirst' => 'Show Mundane First',
			                'ShowMundaneLast' => 'Show Mundane Last',
			                'ShowEmail' => 'Show Email'];
			$_src = !empty($a) ? $a : $p;
			foreach ($watchFields as $key => $label) {
				$_new = isset($_src[$key]) ? (string)$_src[$key] : null;
				$_old = isset($b[$key])    ? (string)$b[$key]    : null;
				if ($_old === '0000-00-00' || $_old === '' || $_old === 'false') $_old = null;
				if ($_new === '0000-00-00' || $_new === '' || $_new === 'false') $_new = null;
				if ($_new !== null && $_old !== null && $_new !== $_old)
					$changed[] = $label;
			}
			if ($changed) return 'Changed: ' . implode(', ', $changed);
			return empty($b) ? 'Account updated (prior state unavailable)' : 'Account updated';
		case 'Player::AddAward':
		case 'Player::GiveAward':
			$_kid = (int)($p['KingdomAwardId'] ?? $a['kingdomaward_id'] ?? 0);
			$name = $a['KingdomAwardName'] ?? $a['AwardName'] ?? ($kawardMap[$_kid] ?? ($p['KingdomAwardId'] ? 'award #' . $p['KingdomAwardId'] : ''));
			$rank = isset($p['Rank']) && $p['Rank'] > 0 ? ' rank ' . $p['Rank'] : '';
			return 'Gave ' . htmlspecialchars($name . $rank);
		case 'Player::RemoveAward':
			$_kid = (int)($b['kingdomaward_id'] ?? 0);
			$name = $b['KingdomAwardName'] ?? $b['AwardName'] ?? ($kawardMap[$_kid] ?? ($b['kingdomaward_id'] ? '#' . $b['kingdomaward_id'] : ''));
			return 'Deleted award' . ($name ? ': ' . htmlspecialchars($name) : '');
		case 'Player::revoke_award':
			$_kid = (int)($b['kingdomaward_id'] ?? 0);
			$name = $b['KingdomAwardName'] ?? $b['AwardName'] ?? ($kawardMap[$_kid] ?? ($b['kingdomaward_id'] ? '#' . $b['kingdomaward_id'] : ''));
			return 'Revoked award' . ($name ? ': ' . htmlspecialchars($name) : '');
		case 'Player::ReactivateAward':
			$_kid = (int)($a['kingdomaward_id'] ?? 0);
			$name = $a['KingdomAwardName'] ?? $a['AwardName'] ?? ($kawardMap[$_kid] ?? '');
			return 'Reactivated award' . ($name ? ': ' . htmlspecialchars($name) : '');
		case 'Player::UpdateAward':
			return 'Updated award record';
		case 'Player::ReconcileAward':
			$_kid = (int)($a['kingdomaward_id'] ?? $b['kingdomaward_id'] ?? 0);
			$name = $a['KingdomAwardName'] ?? $b['KingdomAwardName'] ?? ($kawardMap[$_kid] ?? '');
			return 'Reconciled award' . ($name ? ': ' . htmlspecialchars($name) : '');
		case 'Player::MergePlayer':
			$from = $b['Persona'] ?? ($p['FromMundaneId'] ? 'player #' . $p['FromMundaneId'] : '');
			$to   = $a['Persona'] ?? ($p['ToMundaneId']   ? 'player #' . $p['ToMundaneId']   : '');
			return 'Merged ' . htmlspecialchars($from) . ' → ' . htmlspecialchars($to);
		case 'Player::MovePlayer':
			$_fpid = (int)($b['park_id'] ?? $b['ParkId'] ?? 0);
			$_tpid = (int)($p['ParkId'] ?? 0);
			$old = $_fpid ? ($parkMap[$_fpid] ?? 'park #' . $_fpid) : '';
			$new = $_tpid ? ($parkMap[$_tpid] ?? 'park #' . $_tpid) : '';
			return 'Moved' . ($old ? ' from ' . htmlspecialchars($old) : '') . ($new ? ' to ' . htmlspecialchars($new) : '');
		case 'Player::SetPlayerSuspension':
			$_newSuspended = isset($p['Suspended']) ? (int)$p['Suspended'] : -1;
			$_oldSuspended = isset($b['Suspended']) ? (int)$b['Suspended'] : -1;
			if ($_newSuspended === 0) return 'Suspension lifted';
			if ($_newSuspended === 1 && $_oldSuspended === 0) {
				$until = $p['SuspendedUntil'] ?? '';
				return 'Suspended' . ($until ? ' until ' . htmlspecialchars($until) : '');
			}
			if ($_newSuspended === 1 && $_oldSuspended === 1) return 'Suspension modified';
			// Fallback for old records without prior state
			$until = $p['SuspendedUntil'] ?? '';
			return ($until || !empty($p['Suspension'])) ? 'Suspended' . ($until ? ' until ' . htmlspecialchars($until) : '') : 'Suspension changed';
		case 'Player::DeleteAwardRecommendation':
			$_kid = (int)($b['kingdomaward_id'] ?? 0);
			$name = $kawardMap[$_kid] ?? ($_kid ? 'award #' . $_kid : '');
			$rank = !empty($b['rank']) && $b['rank'] > 0 ? ' rank ' . (int)$b['rank'] : '';
			return 'Removed recommendation' . ($name ? ': ' . htmlspecialchars($name . $rank) : '');
		case 'Player::RestoreAwardRecommendation':
			$_kid = (int)($b['kingdomaward_id'] ?? 0);
			$name = $kawardMap[$_kid] ?? ($_kid ? 'award #' . $_kid : '');
			$rank = !empty($b['rank']) && $b['rank'] > 0 ? ' rank ' . (int)$b['rank'] : '';
			return 'Restored recommendation' . ($name ? ': ' . htmlspecialchars($name . $rank) : '');
		case 'Player::AddSecondToRecommendation':
			$_kid = (int)($p['KingdomAwardId'] ?? 0);
			$name = $kawardMap[$_kid] ?? ($_kid ? 'award #' . $_kid : '');
			$rank = !empty($p['Rank']) && $p['Rank'] > 0 ? ' rank ' . (int)$p['Rank'] : '';
			return (!empty($p['Resurrected']) ? 'Re-seconded' : 'Seconded') . ' recommendation' . ($name ? ': ' . htmlspecialchars($name . $rank) : '');
		case 'Player::WithdrawSecond':
			$_kid = (int)($p['KingdomAwardId'] ?? 0);
			$name = $kawardMap[$_kid] ?? ($_kid ? 'award #' . $_kid : '');
			$rank = !empty($p['Rank']) && $p['Rank'] > 0 ? ' rank ' . (int)$p['Rank'] : '';
			$_supId = (int)($p['SupporterMundaneId'] ?? 0);
			$_supName = $_supId ? ($mundaneMap[$_supId] ?? '') : '';
			$_self = !empty($p['SelfAction']);
			$_who = $_self
				? ''
				: ($_supName ? ' (' . htmlspecialchars($_supName) . '\'s)' : '');
			$_actorTag = !empty($p['AdminAction']) ? ' (by Admin)'
				: (!empty($p['OfficerAction']) ? ' (by Officer)' : '');
			return ($_self ? 'Withdrew own second' : 'Removed second') . $_who . ($name ? ' on ' . htmlspecialchars($name . $rank) : '') . $_actorTag;
		case 'Player::RemoveNote':
			$_noteText = $b['note'] ?? $b['Note'] ?? '';
			$_snippet = $_noteText ? mb_strimwidth(strip_tags($_noteText), 0, 60, '…') : '';
			return 'Deleted note' . ($_snippet ? ': "' . htmlspecialchars($_snippet) . '"' : '');
		case 'Attendance::SetAttendance':
		case 'Attendance::RemoveAttendance':
			$att = $b ?: $p;
			$_cid = (int)($att['class_id'] ?? 0);
			$cls  = $classMap[$_cid] ?? ($att['class_id'] !== null ? 'Class #' . $_cid : '');
			$date = $att['date'] ?? '';
			$detail = array_filter([$date, $cls]);
			$verb = ($method === 'Attendance::RemoveAttendance') ? 'Deleted' : 'Updated';
			return $verb . ' attendance' . ($detail ? ': ' . implode(', ', $detail) : '');
		case 'Attendance::UpdateSelfSigninClass':
			// Player changed the class on their own self-signed attendance row.
			// Prior/post use CamelCase keys (see UpdateSelfSigninClass payload).
			$_priorCid = (int)($p['PriorClassId'] ?? $b['ClassId'] ?? 0);
			$_newCid   = (int)($p['NewClassId']   ?? $a['ClassId'] ?? 0);
			$_priorCls = $classMap[$_priorCid] ?? ('Class #' . $_priorCid);
			$_newCls   = $classMap[$_newCid]   ?? ('Class #' . $_newCid);
			$_pkid     = (int)($a['ParkId'] ?? $b['ParkId'] ?? 0);
			$_park     = $_pkid ? ($parkMap[$_pkid] ?? '') : '';
			$_date     = (string)($a['Date'] ?? $b['Date'] ?? '');
			$_where    = array_filter([$_park, $_date]);
			return 'Changed sign-in class: ' . htmlspecialchars($_priorCls) . ' → ' . htmlspecialchars($_newCls)
				. ($_where ? ' (' . htmlspecialchars(implode(' · ', $_where)) . ')' : '');
		case 'Player::SelfRegister':
			// New player onboarded via SelfReg QR. Parameters include Persona,
			// UserName, Email, ParkId, KingdomId, Result ('success'|'failure'),
			// and on failure a Reason.
			$_persona = (string)($p['Persona'] ?? '');
			$_uname   = (string)($p['UserName'] ?? '');
			$_pkid    = (int)($p['ParkId'] ?? 0);
			$_park    = $_pkid ? ($parkMap[$_pkid] ?? '') : '';
			$_result  = (string)($p['Result'] ?? 'success');
			if ($_result === 'failure') {
				$_reason = (string)($p['Reason'] ?? 'reason not recorded');
				return 'Self-registration FAILED'
					. ($_uname ? ' (attempted as ' . htmlspecialchars($_uname) . ')' : '')
					. ': ' . htmlspecialchars($_reason);
			}
			$_who = $_persona ?: ($_uname ?: 'new player');
			return 'Registered new player ' . htmlspecialchars($_who)
				. ($_park ? ' at ' . htmlspecialchars($_park) : '');
		case 'Player::RevokeDues':
			$_kid = (int)($b['kingdom_id'] ?? 0);
			$kingdom = $_kid ? ($kingdomMap[$_kid] ?? 'kingdom #' . $_kid) : '';
			$until = $b['dues_until'] ?? '';
			$detail = array_filter([$kingdom, $until ? 'until ' . $until : '']);
			return 'Revoked dues' . ($detail ? ': ' . implode(', ', $detail) : '');
		case 'Kingdom::RemoveAward':
			$name = $b['name'] ?? '';
			return 'Deleted kingdom award' . ($name ? ': ' . htmlspecialchars($name) : '');
		case 'Park::CreatePark':
			$_pid  = (int)($a['park_id']    ?? 0);
			$_kid  = (int)($a['kingdom_id'] ?? $p['KingdomId'] ?? 0);
			$_pn   = $a['name']             ?? $p['Name']       ?? '';
			$_pk   = $_pid ? ($parkMap[$_pid] ?? $_pn ?: ('park #' . $_pid)) : ($_pn ?: 'park');
			$_kn   = $_kid ? ($kingdomMap[$_kid] ?? 'kingdom #' . $_kid) : '';
			return 'Created ' . htmlspecialchars($_pk) . ($_kn ? ' in ' . htmlspecialchars($_kn) : '');
		case 'Park::MergeParks':
			$_fp = (int)($b['from_park_id'] ?? $p['FromParkId'] ?? 0);
			$_tp = (int)($b['to_park_id']   ?? $p['ToParkId']   ?? 0);
			return 'Merged ' . htmlspecialchars($parkMap[$_fp] ?? 'park #' . $_fp)
				. ' → ' . htmlspecialchars($parkMap[$_tp] ?? 'park #' . $_tp);
		case 'Park::TransferPark':
			$_pid  = (int)($b['park_id']        ?? $p['ParkId']    ?? 0);
			$_okid = (int)($b['old_kingdom_id'] ?? 0);
			$_nkid = (int)($b['new_kingdom_id'] ?? $p['KingdomId'] ?? 0);
			return 'Transferred ' . htmlspecialchars($parkMap[$_pid] ?? 'park #' . $_pid)
				. ' from ' . htmlspecialchars($kingdomMap[$_okid] ?? 'kingdom #' . $_okid)
				. ' to '   . htmlspecialchars($kingdomMap[$_nkid] ?? 'kingdom #' . $_nkid);
		case 'Park::SetParkDetails':
			$_pid = (int)($p['ParkId'] ?? $a['park_id'] ?? 0);
			$_park = $_pid ? ($parkMap[$_pid] ?? 'park #' . $_pid) : 'park';
			$_diffFields = ['name','abbreviation','parktitle_id','kingdom_id','active','url','address','city','province','postal_code','directions','description','map_url'];
			$_changedFields = [];
			foreach ($_diffFields as $_f) {
				$_o = $b[$_f] ?? null;
				$_w = $a[$_f] ?? null;
				if ((string)$_o !== (string)$_w) $_changedFields[] = $_f;
			}
			$_n = count($_changedFields);
			// When the lone changed field is `active`, surface the state transition
			// (Retired/Restored) rather than the generic "Updated (1 field)" line.
			if ($_n === 1 && $_changedFields[0] === 'active') {
				$_new = $a['active'] ?? '';
				if      ($_new === 'Active')  $_verb = 'Restored';
				elseif  ($_new === 'Retired') $_verb = 'Retired';
				else                          $_verb = 'Set state of';
				return $_verb . ' ' . htmlspecialchars($_park);
			}
			return 'Updated ' . htmlspecialchars($_park) . ($_n ? ' (' . $_n . ' field' . ($_n === 1 ? '' : 's') . ')' : '');
		case 'Park::SetOfficer':
			$_pid = (int)($p['ParkId'] ?? $a['ParkId'] ?? 0);
			$_mid = (int)($p['MundaneId'] ?? $a['MundaneId'] ?? 0);
			$_role = $p['Role'] ?? $a['Role'] ?? '';
			$_park = $_pid ? ($parkMap[$_pid] ?? 'park #' . $_pid) : '';
			$_who  = $_mid ? ($mundaneMap[$_mid] ?? 'player #' . $_mid) : '';
			return 'Set ' . htmlspecialchars($_role ?: 'officer') . ($_who ? ' = ' . htmlspecialchars($_who) : '') . ($_park ? ' (' . htmlspecialchars($_park) . ')' : '');
		case 'Park::VacateOfficer':
			$_pid = (int)($p['ParkId'] ?? $a['ParkId'] ?? 0);
			$_role = $p['Role'] ?? $a['Role'] ?? '';
			$_park = $_pid ? ($parkMap[$_pid] ?? 'park #' . $_pid) : '';
			return 'Vacated ' . htmlspecialchars($_role ?: 'officer') . ($_park ? ' (' . htmlspecialchars($_park) . ')' : '');
		case 'Kingdom::SetOfficer':
			$_kid  = (int)($p['KingdomId'] ?? $a['KingdomId'] ?? 0);
			$_mid  = (int)($p['MundaneId'] ?? $a['MundaneId'] ?? 0);
			$_role = $p['Role'] ?? $a['Role'] ?? '';
			$_king = $_kid ? ($kingdomMap[$_kid] ?? 'kingdom #' . $_kid) : '';
			$_who  = $_mid ? ($mundaneMap[$_mid] ?? 'player #' . $_mid) : '';
			return 'Set ' . htmlspecialchars($_role ?: 'officer') . ($_who ? ' = ' . htmlspecialchars($_who) : '') . ($_king ? ' (' . htmlspecialchars($_king) . ')' : '');
		case 'Kingdom::VacateOfficer':
			$_kid  = (int)($p['KingdomId'] ?? $a['KingdomId'] ?? 0);
			$_role = $p['Role'] ?? $a['Role'] ?? '';
			$_king = $_kid ? ($kingdomMap[$_kid] ?? 'kingdom #' . $_kid) : '';
			return 'Vacated ' . htmlspecialchars($_role ?: 'officer') . ($_king ? ' (' . htmlspecialchars($_king) . ')' : '');
		case 'Authorization::AddAuthorization':
		case 'Authorization::RemoveAuthorization':
			$_state = $a ?: $b ?: $p;
			$_grantee = (int)($_state['mundane_id'] ?? $_state['MundaneId'] ?? 0);
			$_role    = $_state['role'] ?? $_state['Role'] ?? '';
			$_verb    = $method === 'Authorization::AddAuthorization' ? 'Granted' : 'Revoked';
			$_who     = $_grantee ? ($mundaneMap[$_grantee] ?? 'player #' . $_grantee) : '';
			// Unit-scoped permissions: role is always 'create' which means "Manager" of the unit.
			// Render with the role's user-facing label and the unit name.
			if (!empty($_state['unit_id'])) {
				$_uid = (int)$_state['unit_id'];
				$_unit = $unitMap[$_uid] ?? ('unit #' . $_uid);
				$_preposition = $method === 'Authorization::AddAuthorization' ? ' to ' : ' from ';
				return $_verb . ' Manager' . ($_who ? $_preposition . htmlspecialchars($_who) : '') . ' in ' . htmlspecialchars($_unit);
			}
			$_scope = '';
			if (!empty($_state['park_id'])) {
				$_scope = 'park ' . ($parkMap[(int)$_state['park_id']] ?? '#' . (int)$_state['park_id']);
			} elseif (!empty($_state['kingdom_id'])) {
				$_scope = 'kingdom ' . ($kingdomMap[(int)$_state['kingdom_id']] ?? '#' . (int)$_state['kingdom_id']);
			} elseif (!empty($_state['event_id'])) {
				$_scope = 'event ' . ($eventMap[(int)$_state['event_id']] ?? '#' . (int)$_state['event_id']);
			} else {
				// Could also fall back to $p['Type']/$p['Id'] for the request-only form.
				if (!empty($p['Type']) && !empty($p['Id'])) {
					$_scope = strtolower($p['Type']) . ' #' . (int)$p['Id'];
				}
			}
			return $_verb . ' ' . htmlspecialchars($_role ?: 'permission') . ($_who ? ' to ' . htmlspecialchars($_who) : '') . ($_scope ? ' (' . htmlspecialchars($_scope) . ')' : '');
		case 'Park::AddParkDay':
		case 'Park::EditParkDay':
		case 'Park::RemoveParkDay':
			$_pid = (int)($p['ParkId'] ?? $a['park_id'] ?? $b['park_id'] ?? 0);
			$_park = $_pid ? ($parkMap[$_pid] ?? 'park #' . $_pid) : 'park';
			$_state = $a ?: $b;
			$_purpose = $_state['purpose'] ?? '';
			$_verb = $method === 'Park::AddParkDay' ? 'Added' : ($method === 'Park::RemoveParkDay' ? 'Removed' : 'Updated');
			return $_verb . ' park day' . ($_purpose ? ' "' . htmlspecialchars($_purpose) . '"' : '') . ' (' . htmlspecialchars($_park) . ')';
		case 'Park::RetirePark':
		case 'Park::RestorePark':
			$_pid = (int)($p['ParkId'] ?? 0);
			$_park = $_pid ? ($parkMap[$_pid] ?? 'park #' . $_pid) : 'park';
			$_verb = $method === 'Park::RetirePark' ? 'Retired' : 'Restored';
			return $_verb . ' ' . htmlspecialchars($_park);
		case 'Unit::CreateUnit':
			$_type = ($a['type'] ?? $p['Type'] ?? '') !== '' ? htmlspecialchars($a['type'] ?? $p['Type']) : 'unit';
			$_name = (string)($a['name'] ?? $p['Name'] ?? '');
			return 'Created ' . strtolower($_type) . ($_name !== '' ? ' “' . htmlspecialchars($_name) . '”' : '');
		case 'Legend::convert':
			// A conversion also writes one row per officer seat it vacates (Legend::vacateSeats).
			if (isset($b['Role'])) return 'Vacated ' . htmlspecialchars((string)$b['Role']) . ' (holder marked as a Legend)';
			$_n = (int)($a['ClearedCount'] ?? 0);
			return 'Marked as a Legend' . (!empty($a['LegendYear']) ? ', passed ' . (int)$a['LegendYear'] : '')
				. (isset($a['MemoryWall']) ? ', Memory Wall ' . ($a['MemoryWall'] ? 'on' : 'off') : '')
				. ($_n > 0 ? ', ' . $_n . ($_n === 1 ? ' item' : ' items') . ' cleared' : '');
		case 'Legend::undo':
			return 'Legend status removed' . (!empty($b['LegendYear']) ? ' (year was ' . (int)$b['LegendYear'] . ')' : '');
		case 'Legend::setYear':
			return 'Year of passing: ' . (int)($b['LegendYear'] ?? 0) . ' → ' . (int)($a['LegendYear'] ?? 0);
		case 'Legend::setWall':
			return 'Memory Wall turned ' . (!empty($a['MemoryWall']) ? 'on' : 'off');
		case 'Legend::removeMemory':
			return 'Removed a memory' . (($b['Reason'] ?? '') !== '' ? ': "' . htmlspecialchars(mb_strimwidth((string)$b['Reason'], 0, 60, '…')) . '"' : '');
		case 'Legend::removeAuthorMemories':
			$_n = (int)($a['RemovedCount'] ?? (is_array($b['MemoryIds'] ?? null) ? count($b['MemoryIds']) : 0));
			return 'Removed ' . $_n . ($_n === 1 ? ' memory' : ' memories') . ' by one author'
				. (($b['Reason'] ?? '') !== '' ? ': "' . htmlspecialchars(mb_strimwidth((string)$b['Reason'], 0, 60, '…')) . '"' : '');
		case 'Unit::RetireUnit':
		case 'Unit::RestoreUnit':
			$_uid = (int)($p['UnitId'] ?? $a['unit_id'] ?? 0);
			$_unit = $_uid ? ($unitMap[$_uid] ?? 'unit #' . $_uid) : 'unit';
			$_verb = $method === 'Unit::RetireUnit' ? 'Retired' : 'Restored';
			return $_verb . ' ' . htmlspecialchars($_unit);
		case 'Unit::ClaimUnit':
			$_uid  = (int)($p['UnitId'] ?? $a['unit_id'] ?? 0);
			$_mid  = (int)($p['MundaneId'] ?? $a['mundane_id'] ?? 0);
			$_unit = $_uid ? ($unitMap[$_uid] ?? 'unit #' . $_uid) : 'unit';
			$_who  = $_mid ? ($mundaneMap[$_mid] ?? 'player #' . $_mid) : '';
			return 'Claimed ' . htmlspecialchars($_unit) . ($_who ? ' by ' . htmlspecialchars($_who) : '');
		case 'Unit::TransferOwnership':
			$_uid  = (int)($p['UnitId'] ?? $a['unit_id'] ?? 0);
			$_from = (int)($p['FromMundaneId'] ?? $a['from_mundane_id'] ?? 0);
			$_to   = (int)($p['TargetMundaneId'] ?? $a['to_mundane_id'] ?? 0);
			$_unit = $_uid ? ($unitMap[$_uid] ?? 'unit #' . $_uid) : 'unit';
			$_fwho = $_from ? ($mundaneMap[$_from] ?? 'player #' . $_from) : '';
			$_twho = $_to   ? ($mundaneMap[$_to]   ?? 'player #' . $_to)   : '';
			return 'Transferred ' . htmlspecialchars($_unit)
				. ($_fwho ? ' from ' . htmlspecialchars($_fwho) : '')
				. ($_twho ? ' to '   . htmlspecialchars($_twho) : '');
		case 'BonusCredit::grant':
		case 'BonusCredit::revoke':
			// Bonus credit (not attendance): the post row carries its names.
			$_c = $a ?: $b;
			$_cr = rtrim(rtrim(number_format((float)($_c['Credits'] ?? 0), 2, '.', ''), '0'), '.');
			$_what = ($_c['CategoryName'] ?? '') !== '' ? '“' . htmlspecialchars($_c['CategoryName']) . '”' : 'bonus credit';
			$_cls  = ($_c['ClassName'] ?? '') !== '' ? ' (' . $_cr . ' ' . htmlspecialchars($_c['ClassName']) . ($_cr === '1' ? ' credit' : ' credits') . ')' : '';
			$_note = $method === 'BonusCredit::revoke' && ($_c['RevokeNote'] ?? '') !== '' ? ': "' . htmlspecialchars(mb_strimwidth($_c['RevokeNote'], 0, 60, '…')) . '"' : '';
			return ($method === 'BonusCredit::grant' ? 'Granted ' : 'Removed ') . $_what . $_cls . $_note;
		case 'BonusCredit::update':
			// Amount or class changed: prior is the row before, post the row after.
			$_fc = function ($c) { $_v = rtrim(rtrim(number_format((float)($c['Credits'] ?? 0), 2, '.', ''), '0'), '.'); return $_v . ' ' . htmlspecialchars($c['ClassName'] ?? ''); };
			$_what = ($a['CategoryName'] ?? $b['CategoryName'] ?? '') !== '' ? '“' . htmlspecialchars($a['CategoryName'] ?? $b['CategoryName']) . '”' : 'bonus credit';
			return 'Changed ' . $_what . ': ' . $_fc($b) . ' → ' . $_fc($a);
		case 'BonusCredit::adopt':
		case 'BonusCredit::withdraw':
			$_n = ($a['CategoryName'] ?? $b['CategoryName'] ?? '') !== '' ? '“' . htmlspecialchars($a['CategoryName'] ?? $b['CategoryName']) . '”' : 'an Amtgard-wide credit';
			return ($method === 'BonusCredit::adopt' ? 'Adopted ' : 'Withdrew ') . $_n . (!empty($p['as_ork_admin']) ? ' (as ORK admin)' : '');
		case 'BonusCredit::setAcceptsOutside':
			// The per-Kingdom yes/no: may other Kingdoms' bonus credits reach its players?
			$_on = !empty($a['AcceptsOutside']);
			return ($_on ? 'Turned ON' : 'Turned OFF') . ' accepting bonus credits from other Kingdoms' . (!empty($p['as_ork_admin']) ? ' (as ORK admin)' : '');
		case 'BonusCredit::addGranter':
		case 'BonusCredit::removeGranter':
			$_m = $a ?: $b;
			$_who = ($_m['Persona'] ?? '') !== '' ? htmlspecialchars($_m['Persona']) : 'a player';
			$_for = !empty($_m['AllCredits']) || empty($_m['CategoryName']) ? ' for all categories' : ' for “' . htmlspecialchars($_m['CategoryName']) . '”';
			return ($method === 'BonusCredit::addGranter' ? 'Appointed ' : 'Removed ') . $_who . ' as a bonus credit granter' . $_for;
		case 'BonusCredit::createCategory':
		case 'BonusCredit::archiveCategory':
		case 'BonusCredit::restoreCategory':
			$_r = $a ?: $b;
			$_cr = rtrim(rtrim(number_format((float)($_r['DefaultCredits'] ?? 0), 2, '.', ''), '0'), '.');
			$_name = ($_r['Name'] ?? '') !== '' ? '“' . htmlspecialchars($_r['Name']) . '”' : 'a bonus credit';
			$_verb = $method === 'BonusCredit::createCategory' ? 'Defined ' : ($method === 'BonusCredit::archiveCategory' ? 'Archived ' : 'Restored ');
			return $_verb . $_name . ($method === 'BonusCredit::createCategory' ? ' (' . $_cr . ($_cr === '1' ? ' credit' : ' credits') . (!empty($_r['Repeatable']) ? ', repeatable' : ', once per player') . ')' : '');
		default:
			return '';
	}
}

// Build detailed diff / detail HTML for the expand panel
function _auditDetail($method, $params, $prior, $post, $parkMap, $kingdomMap, $mundaneMap, $eventMap, $kawardMap = [], $classMap = [], $unitMap = []) {
	$p = _jsonDecode($params, ['ParkId','MundaneId','KingdomId','FromMundaneId','ToMundaneId','SuspendedUntil','SuspendedById','ClassId','Credits','Date']);
	$b = _jsonDecode($prior,  ['ParkId','park_id','KingdomId','kingdom_id','MundaneId','mundane_id','Persona','class_id','date','credits','dues_until','dues_for_life','name','kingdomaward_id','given_by','given_by_id','at_park_id','at_kingdom_id','at_event_id','SuspendedById']);
	$a = _jsonDecode($post,   ['ParkId','park_id','KingdomId','MundaneId','mundane_id','Persona','kingdomaward_id']);

	switch ($method) {
		case 'Player::UpdatePlayer':
			$watchFields = [
				'Persona' => 'Persona', 'GivenName' => 'Given Name', 'Surname' => 'Surname',
				'OtherName' => 'Other Name', 'Email' => 'Email', 'UserName' => 'Username',
				'Active' => 'Active', 'Suspended' => 'Suspended', 'Restricted' => 'Restricted',
				'Waivered' => 'Waivered', 'ReeveQualified' => 'Reeve Qualified',
				'ReeveQualifiedUntil' => 'Reeve Qualified Until',
				'CorporaQualified' => 'Corpora Qualified',
				'CorporaQualifiedUntil' => 'Corpora Qualified Until',
				'ParkMemberSince' => 'Member Since',
				'PronounId' => 'Pronoun',
				'PasswordChanged' => 'Password',
				'NamePrefix' => 'Name Prefix', 'NameSuffix' => 'Name Suffix',
				'SuffixComma' => 'Suffix Comma', 'PronunciationGuide' => 'Pronunciation Guide',
				'ShowMundaneFirst' => 'Show Mundane First Name',
				'ShowMundaneLast' => 'Show Mundane Last Name',
				'ShowEmail' => 'Show Email Address',
			];
			$hasPrior = !empty($b);
			$_dateFields = ['ReeveQualifiedUntil', 'CorporaQualifiedUntil', 'ParkMemberSince'];
			$_fmtVal = function($key, $val) use ($_dateFields) {
				if ($key === 'PasswordChanged') return $val == 1 ? 'Changed' : '—';
				if ($val === null || $val === '' || $val === '0000-00-00') return '—';
				if (in_array($key, $_dateFields)) {
					if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $val)) return '—';
					$ts = strtotime($val);
					if (!$ts || $ts < 0) return '—';
					return date('M j, Y', $ts);
				}
				return $val;
			};
			$rows = '';
			foreach ($watchFields as $key => $label) {
				// PasswordChanged lives in parameters ($p), not in prior/post state.
				// Legacy records stored the raw Password field instead.
				if ($key === 'PasswordChanged') {
					if (($p['PasswordChanged'] ?? 0) != 1 && empty($p['Password'])) continue;
					$rows .= '<tr class="al-diff-changed">'
					       . '<td class="al-diff-field">Password</td>'
					       . '<td class="al-diff-old">—</td>'
					       . '<td class="al-diff-new" style="color:#276749">Changed</td>'
					       . '</tr>';
					continue;
				}
				$old_val = isset($b[$key]) ? (string)$b[$key] : null;
				// Prefer post_state ($a) over raw request ($p) — the request may contain
				// 0/false/"" defaults for fields the caller never touched (e.g. iOS password change).
				$_src    = !empty($a) ? $a : $p;
				$new_val = isset($_src[$key]) ? (string)$_src[$key] : null;
				if ($new_val === null) continue;
				// Normalize null-date sentinel and falsy empties so they compare equal to null
				if ($old_val === '0000-00-00' || $old_val === '' || $old_val === 'false') $old_val = null;
				if ($new_val === '0000-00-00' || $new_val === '' || $new_val === 'false') $new_val = null;
				if ($old_val === null && $new_val === null) continue;
				// If we have prior state, only show fields that actually changed
				if ($hasPrior && $old_val !== null && $old_val === $new_val) continue;
				// Skip empty Until fields when not changing (reduces noise)
				if (in_array($key, ['ReeveQualifiedUntil','CorporaQualifiedUntil']) && !$new_val && !$old_val) continue;
				$changed = $hasPrior && $old_val !== null && $old_val !== $new_val;
				$rows .= '<tr' . ($changed ? ' class="al-diff-changed"' : '') . '>'
				       . '<td class="al-diff-field">' . htmlspecialchars($label) . '</td>'
				       . '<td class="' . ($changed ? 'al-diff-old' : 'al-diff-val') . '">' . htmlspecialchars($_fmtVal($key, $old_val)) . '</td>'
				       . '<td class="' . ($changed ? 'al-diff-new' : 'al-diff-val') . '">' . htmlspecialchars($_fmtVal($key, $new_val)) . '</td>'
				       . '</tr>';
			}
			$truncatedNotice = !$hasPrior
				? '<tr><td colspan="3" style="padding:8px;font-size:var(--ork-font-size-xs);color:var(--ork-badge-orange-text);background:var(--ork-badge-orange-bg);border-radius:var(--ork-radius-sm)">'
				  . '<i class="fas fa-exclamation-triangle" style="margin-right:4px"></i>'
				  . 'Prior state unavailable — this record predates the audit schema fix (2026-04-21). '
				  . 'New values are shown but "Before" cannot be determined.</td></tr>'
				: '';
			if (!$rows && !$truncatedNotice) return '<em style="color:var(--ork-text-hint)">No tracked fields changed.</em>';
			return '<table class="al-diff-table"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>' . $truncatedNotice . $rows . '</tbody></table>';

		case 'Player::UpdateAward':
		case 'Player::ReconcileAward':
			// Diff renderer: show Before / After for changed fields only.
			// Legacy entries (logged before these methods captured post-state)
			// fall back to deriving "after" from the request — that's the user's
			// intent, not necessarily what the row ended up with, so we label it.
			$_isLegacy = empty($a);
			$_after = is_array($a) ? $a : [];
			if ($_isLegacy && is_array($p)) {
				$_reqMap = [
					'Rank'           => 'rank',
					'Date'           => 'date',
					'GivenById'      => 'given_by_id',
					'Note'           => 'note',
					'CustomName'     => 'custom_name',
					'AliasAwardId'   => 'alias_award_id',
					'AwardId'        => 'award_id',
					'KingdomAwardId' => 'kingdomaward_id',  // ReconcileAward target
				];
				foreach ($_reqMap as $_pk => $_sk) {
					if (array_key_exists($_pk, $p)) $_after[$_sk] = $p[$_pk];
				}
				// Approximate the at_* derivation that UpdateAward does from ParkId/KingdomId/EventId.
				if (!empty($p['EventId'])) {
					$_after['at_event_id'] = $p['EventId'];
				} elseif (array_key_exists('ParkId', $p)) {
					$_after['at_park_id'] = $p['ParkId'];
				}
				if (array_key_exists('KingdomId', $p) && empty($p['EventId']) && empty($p['ParkId'])) {
					$_after['at_kingdom_id'] = $p['KingdomId'];
				}
			}
			$_fieldList = [
				'rank'            => ['lbl' => 'Rank',          'fmt' => 'int'],
				'date'            => ['lbl' => 'Date',          'fmt' => 'text'],
				'given_by_id'     => ['lbl' => 'Given By',      'fmt' => 'player'],
				'note'            => ['lbl' => 'Note',          'fmt' => 'text'],
				'custom_name'     => ['lbl' => 'Custom Name',   'fmt' => 'text'],
				'alias_award_id'  => ['lbl' => 'Alias Award',   'fmt' => 'award_id'],
				'award_id'        => ['lbl' => 'Award Type',    'fmt' => 'award_id'],
				'kingdomaward_id' => ['lbl' => 'Kingdom Award', 'fmt' => 'kingdomaward'],
				'at_park_id'      => ['lbl' => 'At Park',       'fmt' => 'park'],
				'at_kingdom_id'   => ['lbl' => 'At Kingdom',    'fmt' => 'kingdom'],
				'at_event_id'     => ['lbl' => 'At Event',      'fmt' => 'event'],
			];
			// Treat 0, '', and null as the same "empty" value for diff purposes —
			// the awards schema uses 0 as "no value" on int columns, and '' on text.
			$_norm = function($v) {
				if ($v === null || $v === '' || $v === 0 || $v === '0') return null;
				return (string)$v;
			};
			$_fmt = function($v, $kind) use ($mundaneMap, $parkMap, $kingdomMap, $eventMap, $kawardMap) {
				if ($v === null || $v === '' || $v === 0 || $v === '0') return '<span style="color:var(--ork-text-hint)">—</span>';
				switch ($kind) {
					case 'int':          return (int)$v;
					case 'player':       return _auditIdLink('player', $v, $mundaneMap);
					case 'park':         return _auditIdLink('park', $v, $parkMap);
					case 'kingdom':      return _auditIdLink('kingdom', $v, $kingdomMap);
					case 'event':        return _auditIdLink('event', $v, $eventMap);
					case 'kingdomaward': return htmlspecialchars($kawardMap[(int)$v] ?? ('#' . (int)$v));
					case 'award_id':     return '#' . (int)$v;
					default:             return htmlspecialchars((string)$v);
				}
			};
			$_rows = '';
			foreach ($_fieldList as $_k => $_meta) {
				$_o = $b[$_k] ?? null;
				$_n = $_after[$_k] ?? null;
				if ($_norm($_o) === $_norm($_n)) continue;
				$_rows .= '<tr class="al-diff-changed">'
				       . '<td class="al-diff-field">' . htmlspecialchars($_meta['lbl']) . '</td>'
				       . '<td class="al-diff-old">' . $_fmt($_o, $_meta['fmt']) . '</td>'
				       . '<td class="al-diff-new">' . $_fmt($_n, $_meta['fmt']) . '</td>'
				       . '</tr>';
			}
			if (!$_rows) return '<em style="color:var(--ork-text-hint)">No tracked fields changed.</em>';
			// Header row: award name for context (drawn from prior state)
			$_awardName = $b['KingdomAwardName'] ?? $a['KingdomAwardName'] ?? null;
			if (!$_awardName && !empty($b['kingdomaward_id'])) {
				$_awardName = $kawardMap[(int)$b['kingdomaward_id']] ?? null;
			}
			$_headRow = $_awardName ? '<tr><td class="al-diff-field">Award</td><td colspan="2">' . htmlspecialchars($_awardName) . '</td></tr>' : '';
			$_legacyNote = $_isLegacy ? '<tr><td colspan="3"><em style="color:var(--ork-text-hint);font-size:var(--ork-font-size-xs)">Legacy entry &mdash; post-state was not recorded; the &ldquo;After&rdquo; column shows the values the user requested (intent), not necessarily what was written.</em></td></tr>' : '';
			return '<table class="al-diff-table"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>' . $_headRow . $_legacyNote . $_rows . '</tbody></table>';

		case 'Player::AddAward':
		case 'Player::GiveAward':
		case 'Player::RemoveAward':
		case 'Player::revoke_award':
		case 'Player::ReactivateAward':
			$state = $a ?: $b ?: $p;
			$html  = '<table class="al-diff-table"><tbody>';
			// Resolve award name: prefer stored KingdomAwardName, fall back to kawardMap lookup
			$_awardName = $state['KingdomAwardName'] ?? $state['AwardName'] ?? null;
			if (!$_awardName && !empty($state['kingdomaward_id'])) {
				$_awardName = $kawardMap[(int)$state['kingdomaward_id']] ?? null;
			}
			if (!$_awardName && !empty($p['KingdomAwardId'])) {
				$_awardName = $kawardMap[(int)$p['KingdomAwardId']] ?? null;
			}
			if ($_awardName)
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2">' . htmlspecialchars($_awardName) . '</td></tr>';
			elseif (!empty($state['kingdomaward_id']))
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2"><em style="color:var(--ork-text-hint)">Unknown award #' . (int)$state['kingdomaward_id'] . '</em></td></tr>';
			$_rank = $state['Rank'] ?? $state['rank'] ?? null;
			if ($_rank !== null && $_rank !== '')
				$html .= '<tr><td class="al-diff-field">Rank</td><td colspan="2">' . (int)$_rank . '</td></tr>';
			$_fieldPairs = [
				'Date'       => ['Date', 'date'],
				'Note'       => ['Note', 'note'],
				'Custom Name'=> ['CustomName', 'custom_name'],
				'Canonical'  => ['AwardName'],
			];
			foreach ($_fieldPairs as $_lbl => $_keys) {
				foreach ($_keys as $_fk) {
					if (isset($state[$_fk]) && $state[$_fk] !== '' && $state[$_fk] !== null) {
						$html .= '<tr><td class="al-diff-field">' . $_lbl . '</td><td colspan="2">' . htmlspecialchars($state[$_fk]) . '</td></tr>';
						break;
					}
				}
			}
			if (!empty($state['mundane_id']))
				$html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', $state['mundane_id'], $mundaneMap) . '</td></tr>';
			if (!empty($state['given_by_id']))
				$html .= '<tr><td class="al-diff-field">Given By</td><td colspan="2">' . _auditIdLink('player', $state['given_by_id'], $mundaneMap) . '</td></tr>';
			if (!empty($state['at_park_id']))
				$html .= '<tr><td class="al-diff-field">At Park</td><td colspan="2">' . _auditIdLink('park', $state['at_park_id'], $parkMap) . '</td></tr>';
			if (!empty($state['at_kingdom_id']))
				$html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $state['at_kingdom_id'], $kingdomMap) . '</td></tr>';
			if (!empty($state['at_event_id']))
				$html .= '<tr><td class="al-diff-field">At Event</td><td colspan="2">' . _auditIdLink('event', $state['at_event_id'], $eventMap) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::MovePlayer':
			$html = '<table class="al-diff-table"><tbody>';
			$_fpid = (int)($b['park_id'] ?? $b['ParkId'] ?? 0);
			$fromPark = $_fpid ? _auditIdLink('park', $_fpid, $parkMap) : '—';
			$toPark   = !empty($p['ParkId']) ? _auditIdLink('park', $p['ParkId'], $parkMap) : '—';
			$html .= '<tr><td class="al-diff-field">From Park</td><td colspan="2">' . $fromPark . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">To Park</td><td colspan="2">' . $toPark . '</td></tr>';
			if (!empty($p['MundaneId']))
				$html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', $p['MundaneId'], $mundaneMap) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::MergePlayer':
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Merged From</td><td colspan="2">' . _auditIdLink('player', $p['FromMundaneId'] ?? 0, $mundaneMap) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Merged Into</td><td colspan="2">' . _auditIdLink('player', $p['ToMundaneId'] ?? 0, $mundaneMap) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::SetPlayerSuspension':
			$_hasPrior = !empty($b);
			$_suspFields = [
				'Suspended'            => ['lbl' => 'Status',       'fmt' => 'bool_suspended'],
				'SuspendedById'        => ['lbl' => 'Suspended By', 'fmt' => 'player_link'],
				'SuspendedUntil'       => ['lbl' => 'Until',        'fmt' => 'text'],
				'Suspension'           => ['lbl' => 'Reason',       'fmt' => 'text'],
				'SuspensionPropagates' => ['lbl' => 'Propagates',   'fmt' => 'bool'],
			];
			if ($_hasPrior) {
				$html = '<table class="al-diff-table"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>';
				foreach ($_suspFields as $_k => $_f) {
					$_old = isset($b[$_k]) ? (string)$b[$_k] : null;
					$_new = isset($p[$_k]) ? (string)$p[$_k] : null;
					// MySQL null-date sentinel is semantically empty — treat as null
					if ($_old === '0000-00-00' || $_old === '') $_old = null;
					if ($_new === '0000-00-00' || $_new === '') $_new = null;
					if ($_old === null && $_new === null) continue;
					if ($_f['fmt'] === 'bool_suspended') { $_old = $_old !== null ? ($_old ? 'Suspended' : 'Not Suspended') : null; $_new = $_new !== null ? ($_new ? 'Suspended' : 'Not Suspended') : null; }
					elseif ($_f['fmt'] === 'bool') { $_old = $_old !== null ? ($_old ? 'Yes' : 'No') : null; $_new = $_new !== null ? ($_new ? 'Yes' : 'No') : null; }
					elseif ($_f['fmt'] === 'player_link') {
						$_oldId = (int)($_old ?? 0); $_newId = (int)($_new ?? 0);
						if (!$_oldId && !$_newId) continue;
						$_changed = $_oldId !== $_newId;
						$html .= '<tr' . ($_changed ? ' class="al-diff-changed"' : '') . '>'
						       . '<td class="al-diff-field">' . $_f['lbl'] . '</td>'
						       . '<td class="' . ($_changed ? 'al-diff-old' : 'al-diff-val') . '">' . _auditIdLink('player', $_oldId, $mundaneMap) . '</td>'
						       . '<td class="' . ($_changed ? 'al-diff-new' : 'al-diff-val') . '">' . _auditIdLink('player', $_newId, $mundaneMap) . '</td>'
						       . '</tr>';
						continue;
					}
					$_changed = $_old !== null && $_new !== null && $_old !== $_new;
					$html .= '<tr' . ($_changed ? ' class="al-diff-changed"' : '') . '>'
					       . '<td class="al-diff-field">' . $_f['lbl'] . '</td>'
					       . '<td class="' . ($_changed ? 'al-diff-old' : 'al-diff-val') . '">' . htmlspecialchars($_old ?? '—') . '</td>'
					       . '<td class="' . ($_changed ? 'al-diff-new' : 'al-diff-val') . '">' . htmlspecialchars($_new ?? '—') . '</td>'
					       . '</tr>';
				}
			} else {
				$html = '<table class="al-diff-table"><tbody>';
				foreach ($_suspFields as $_k => $_f) {
					if (!isset($p[$_k]) || $p[$_k] === '' || $p[$_k] === '0000-00-00') continue;
					if ($_f['fmt'] === 'player_link') {
						$_pid = (int)$p[$_k];
						if (!$_pid) continue;
						$html .= '<tr><td class="al-diff-field">' . $_f['lbl'] . '</td><td colspan="2">' . _auditIdLink('player', $_pid, $mundaneMap) . '</td></tr>';
						continue;
					}
					$_val = $_f['fmt'] === 'bool_suspended' ? ($p[$_k] ? 'Suspended' : 'Not Suspended') : ($_f['fmt'] === 'bool' ? ($p[$_k] ? 'Yes' : 'No') : htmlspecialchars($p[$_k]));
					$html .= '<tr><td class="al-diff-field">' . $_f['lbl'] . '</td><td colspan="2">' . $_val . '</td></tr>';
				}
			}
			if (!empty($p['MundaneId']))
				$html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', $p['MundaneId'], $mundaneMap) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::DeleteAwardRecommendation':
			$html = '<table class="al-diff-table"><tbody>';
			$_kid = (int)($b['kingdomaward_id'] ?? 0);
			$_awardName = $kawardMap[$_kid] ?? null;
			if ($_awardName)
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2">' . htmlspecialchars($_awardName) . '</td></tr>';
			elseif ($_kid)
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2"><em style="color:var(--ork-text-hint)">Unknown award #' . $_kid . '</em></td></tr>';
			if (!empty($b['rank']) && $b['rank'] > 0)
				$html .= '<tr><td class="al-diff-field">Rank</td><td colspan="2">' . (int)$b['rank'] . '</td></tr>';
			if (!empty($b['mundane_id']))
				$html .= '<tr><td class="al-diff-field">Recipient</td><td colspan="2">' . _auditIdLink('player', $b['mundane_id'], $mundaneMap) . '</td></tr>';
			if (!empty($b['recommended_by_id']))
				$html .= '<tr><td class="al-diff-field">Recommended By</td><td colspan="2">' . _auditIdLink('player', $b['recommended_by_id'], $mundaneMap) . '</td></tr>';
			if (!empty($b['date_recommended']))
				$html .= '<tr><td class="al-diff-field">Date</td><td colspan="2">' . htmlspecialchars($b['date_recommended']) . '</td></tr>';
			if (!empty($b['reason']))
				$html .= '<tr><td class="al-diff-field">Reason</td><td colspan="2">' . htmlspecialchars($b['reason']) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::RestoreAwardRecommendation':
			$html = '<table class="al-diff-table"><tbody>';
			$_kid = (int)($b['kingdomaward_id'] ?? 0);
			$_awardName = $kawardMap[$_kid] ?? null;
			if ($_awardName)
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2">' . htmlspecialchars($_awardName) . '</td></tr>';
			elseif ($_kid)
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2"><em style="color:var(--ork-text-hint)">Unknown award #' . $_kid . '</em></td></tr>';
			if (!empty($b['rank']) && $b['rank'] > 0)
				$html .= '<tr><td class="al-diff-field">Rank</td><td colspan="2">' . (int)$b['rank'] . '</td></tr>';
			if (!empty($b['mundane_id']))
				$html .= '<tr><td class="al-diff-field">Recipient</td><td colspan="2">' . _auditIdLink('player', $b['mundane_id'], $mundaneMap) . '</td></tr>';
			if (!empty($b['recommended_by_id']))
				$html .= '<tr><td class="al-diff-field">Recommended By</td><td colspan="2">' . _auditIdLink('player', $b['recommended_by_id'], $mundaneMap) . '</td></tr>';
			if (!empty($b['date_recommended']))
				$html .= '<tr><td class="al-diff-field">Date</td><td colspan="2">' . htmlspecialchars($b['date_recommended']) . '</td></tr>';
			if (!empty($b['reason']))
				$html .= '<tr><td class="al-diff-field">Reason</td><td colspan="2">' . htmlspecialchars($b['reason']) . '</td></tr>';
			if (!empty($b['deleted_by']))
				$html .= '<tr><td class="al-diff-field">Previously Deleted By</td><td colspan="2">' . _auditIdLink('player', $b['deleted_by'], $mundaneMap) . '</td></tr>';
			if (!empty($b['deleted_at']))
				$html .= '<tr><td class="al-diff-field">Previously Deleted At</td><td colspan="2">' . htmlspecialchars($b['deleted_at']) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::AddSecondToRecommendation':
		case 'Player::WithdrawSecond':
			$html = '<table class="al-diff-table"><tbody>';
			$_kid = (int)($p['KingdomAwardId'] ?? 0);
			$_awardName = $kawardMap[$_kid] ?? null;
			if ($_awardName)
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2">' . htmlspecialchars($_awardName) . '</td></tr>';
			elseif ($_kid)
				$html .= '<tr><td class="al-diff-field">Award</td><td colspan="2"><em style="color:var(--ork-text-hint)">Unknown award #' . $_kid . '</em></td></tr>';
			if (!empty($p['Rank']) && $p['Rank'] > 0)
				$html .= '<tr><td class="al-diff-field">Rank</td><td colspan="2">' . (int)$p['Rank'] . '</td></tr>';
			if (!empty($p['SupporterMundaneId']))
				$html .= '<tr><td class="al-diff-field">Supporter</td><td colspan="2">' . _auditIdLink('player', $p['SupporterMundaneId'], $mundaneMap) . '</td></tr>';
			if (!empty($p['RecommendationsId']))
				$html .= '<tr><td class="al-diff-field">Recommendation</td><td colspan="2">#' . (int)$p['RecommendationsId'] . '</td></tr>';
			if ($method === 'Player::AddSecondToRecommendation') {
				if (!empty($p['Resurrected']))
					$html .= '<tr><td class="al-diff-field">Type</td><td colspan="2">Re-second (resurrecting prior withdrawal)</td></tr>';
				if (isset($p['NotesLen']))
					$html .= '<tr><td class="al-diff-field">Notes Length</td><td colspan="2">' . (int)$p['NotesLen'] . ' chars</td></tr>';
			}
			$_actor = !empty($p['SelfAction']) ? 'Self'
				: (!empty($p['AdminAction']) ? 'Admin'
				: (!empty($p['OfficerAction']) ? 'Officer' : '—'));
			$html .= '<tr><td class="al-diff-field">Actor</td><td colspan="2">' . htmlspecialchars($_actor) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::RemoveNote':
			$html = '<table class="al-diff-table"><tbody>';
			if (!empty($b['mundane_id']))  $html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">'      . _auditIdLink('player', $b['mundane_id'], $mundaneMap) . '</td></tr>';
			if (isset($b['note']) && $b['note'] !== '')        $html .= '<tr><td class="al-diff-field">Title</td><td colspan="2">'       . htmlspecialchars($b['note'])        . '</td></tr>';
			if (isset($b['description']) && $b['description'] !== '') $html .= '<tr><td class="al-diff-field">Description</td><td colspan="2">' . nl2br(htmlspecialchars($b['description'])) . '</td></tr>';
			if (!empty($b['date']))        $html .= '<tr><td class="al-diff-field">Date</td><td colspan="2">'        . htmlspecialchars($b['date'])        . '</td></tr>';
			if (!empty($b['given_by']))    $html .= '<tr><td class="al-diff-field">Given By</td><td colspan="2">'    . _auditIdLink('player', (int)$b['given_by'], $mundaneMap)    . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Attendance::RemoveAttendance':
		case 'Attendance::SetAttendance':
			if (empty($b) && empty($p)) return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$html = '<table class="al-diff-table">';
			if ($method === 'Attendance::SetAttendance' && !empty($b) && !empty($p)) {
				// Show before/after diff for edits
				$html .= '<thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>';
				$_attFields = [
					'Date'    => ['old_key' => 'date',     'new_key' => 'Date'],
					'Class'   => ['old_key' => 'class_id', 'new_key' => 'ClassId', 'use_class_map' => true],
					'Credits' => ['old_key' => 'credits',  'new_key' => 'Credits'],
					'Note'    => ['old_key' => 'note',     'new_key' => 'Note'],
					'Flavor'  => ['old_key' => 'flavor',   'new_key' => 'Flavor'],
				];
				foreach ($_attFields as $_lbl => $_f) {
					$_old = isset($b[$_f['old_key']]) ? (string)$b[$_f['old_key']] : null;
					$_new = isset($p[$_f['new_key']]) ? (string)$p[$_f['new_key']] : null;
					if ($_new === null && $_old === null) continue;
					if (!empty($_f['use_class_map'])) {
						$_old = $_old !== null ? ($classMap[(int)$_old] ?? 'Class #' . (int)$_old) : null;
						$_new = $_new !== null ? ($classMap[(int)$_new] ?? 'Class #' . (int)$_new) : null;
					}
					$_changed = $_old !== null && $_new !== null && $_old !== $_new;
					$html .= '<tr' . ($_changed ? ' class="al-diff-changed"' : '') . '>'
					       . '<td class="al-diff-field">' . $_lbl . '</td>'
					       . '<td class="' . ($_changed ? 'al-diff-old' : 'al-diff-val') . '">' . htmlspecialchars($_old ?? '—') . '</td>'
					       . '<td class="' . ($_changed ? 'al-diff-new' : 'al-diff-val') . '">' . htmlspecialchars($_new ?? '—') . '</td>'
					       . '</tr>';
				}
			} else {
				// RemoveAttendance or no prior state — flat view
				$att = $b ?: $p;
				$html .= '<tbody>';
				$html .= '<tr><td class="al-diff-field">Date</td><td colspan="2">' . htmlspecialchars($att['date'] ?? '') . '</td></tr>';
				$_cid = (int)($att['class_id'] ?? 0);
				$html .= '<tr><td class="al-diff-field">Class</td><td colspan="2">' . htmlspecialchars($classMap[$_cid] ?? 'Class #' . $_cid) . '</td></tr>';
				$html .= '<tr><td class="al-diff-field">Credits</td><td colspan="2">' . htmlspecialchars($att['credits'] ?? '') . '</td></tr>';
				if (!empty($att['note']))   $html .= '<tr><td class="al-diff-field">Note</td><td colspan="2">' . htmlspecialchars($att['note']) . '</td></tr>';
				if (!empty($att['flavor'])) $html .= '<tr><td class="al-diff-field">Flavor</td><td colspan="2">' . htmlspecialchars($att['flavor']) . '</td></tr>';
			}
			// Context rows shown in both cases
			$att = $b ?: $p;
			if (!empty($att['attendance_id'])) $html .= '<tr><td class="al-diff-field">Attendance ID</td><td colspan="2">' . (int)$att['attendance_id'] . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', $att['mundane_id'] ?? 0, $mundaneMap) . '</td></tr>';
			if (!empty($att['park_id']))    $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">'    . _auditIdLink('park',    $att['park_id'],    $parkMap)    . '</td></tr>';
			if (!empty($att['kingdom_id'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $att['kingdom_id'], $kingdomMap) . '</td></tr>';
			if (!empty($att['event_id']))   $html .= '<tr><td class="al-diff-field">Event</td><td colspan="2">'   . _auditIdLink('event',   $att['event_id'],   $eventMap)   . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::SelfRegister':
			// Onboarding via SelfReg QR. Useful to see persona, email, IP,
			// the link token used, and (on failure) the rejection reason.
			$html = '<table class="al-diff-table"><tbody>';
			$_result = (string)($p['Result'] ?? 'success');
			$_resCol = $_result === 'failure' ? '#c53030' : '#2f855a';
			$html .= '<tr><td class="al-diff-field">Result</td><td colspan="2" style="color:' . $_resCol . ';font-weight:600">' . htmlspecialchars(ucfirst($_result)) . '</td></tr>';
			if (!empty($p['Reason']))    $html .= '<tr><td class="al-diff-field">Reason</td><td colspan="2">'   . htmlspecialchars($p['Reason'])   . '</td></tr>';
			if (!empty($p['Persona']))   $html .= '<tr><td class="al-diff-field">Persona</td><td colspan="2">'  . htmlspecialchars($p['Persona'])  . '</td></tr>';
			if (!empty($p['UserName']))  $html .= '<tr><td class="al-diff-field">Username</td><td colspan="2">' . htmlspecialchars($p['UserName']) . '</td></tr>';
			if (!empty($p['Email']))     $html .= '<tr><td class="al-diff-field">Email</td><td colspan="2">'    . htmlspecialchars($p['Email'])    . '</td></tr>';
			if (!empty($p['ParkId']))    $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">'    . _auditIdLink('park',    (int)$p['ParkId'],    $parkMap)    . '</td></tr>';
			if (!empty($p['KingdomId'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', (int)$p['KingdomId'], $kingdomMap) . '</td></tr>';
			if (!empty($p['RemoteAddr'])) $html .= '<tr><td class="al-diff-field">From IP</td><td colspan="2">' . htmlspecialchars($p['RemoteAddr']) . '</td></tr>';
			if (!empty($p['SelfRegToken'])) $html .= '<tr><td class="al-diff-field">Link Token</td><td colspan="2" style="font-family:monospace;font-size:var(--ork-font-size-xs)">' . htmlspecialchars(substr($p['SelfRegToken'], 0, 16)) . '…</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Attendance::UpdateSelfSigninClass':
			// Self-signin class edit. Prior/post use CamelCase keys (ClassId, Date, ParkId, etc.).
			if (empty($b) && empty($p)) return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$_priorCid = (int)($p['PriorClassId'] ?? $b['ClassId'] ?? 0);
			$_newCid   = (int)($p['NewClassId']   ?? $a['ClassId'] ?? 0);
			$_priorCls = $classMap[$_priorCid] ?? ('Class #' . $_priorCid);
			$_newCls   = $classMap[$_newCid]   ?? ('Class #' . $_newCid);
			$html  = '<table class="al-diff-table">';
			$html .= '<thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>';
			$html .= '<tr class="al-diff-changed"><td class="al-diff-field">Class</td>'
			       . '<td class="al-diff-old">' . htmlspecialchars($_priorCls) . '</td>'
			       . '<td class="al-diff-new">' . htmlspecialchars($_newCls)   . '</td></tr>';
			// Context — these don't change on a class flip but help locate the row
			$_att = $b ?: $a;
			if (!empty($_att['Date']))         $html .= '<tr><td class="al-diff-field">Date</td><td colspan="2">'         . htmlspecialchars($_att['Date'])              . '</td></tr>';
			if (!empty($_att['AttendanceId'])) $html .= '<tr><td class="al-diff-field">Attendance ID</td><td colspan="2">' . (int)$_att['AttendanceId']                   . '</td></tr>';
			if (!empty($_att['MundaneId']))    $html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">'       . _auditIdLink('player',  (int)$_att['MundaneId'], $mundaneMap) . '</td></tr>';
			if (!empty($_att['ParkId']))       $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">'         . _auditIdLink('park',    (int)$_att['ParkId'],    $parkMap)    . '</td></tr>';
			if (!empty($_att['KingdomId']))    $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">'      . _auditIdLink('kingdom', (int)$_att['KingdomId'], $kingdomMap) . '</td></tr>';
			if (!empty($_att['EventId']))      $html .= '<tr><td class="al-diff-field">Event</td><td colspan="2">'        . _auditIdLink('event',   (int)$_att['EventId'],   $eventMap)   . '</td></tr>';
			if (!empty($p['RemoteAddr']))      $html .= '<tr><td class="al-diff-field">From IP</td><td colspan="2">'      . htmlspecialchars($p['RemoteAddr'])                              . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::RevokeDues':
			$html = '<table class="al-diff-table"><tbody>';
			if (!empty($b['mundane_id']))  $html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', $b['mundane_id'], $mundaneMap) . '</td></tr>';
			if (!empty($b['kingdom_id'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $b['kingdom_id'], $kingdomMap) . '</td></tr>';
			if (!empty($b['park_id']))    $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">' . _auditIdLink('park', $b['park_id'], $parkMap) . '</td></tr>';
			if (!empty($b['dues_from']))  $html .= '<tr><td class="al-diff-field">Dues From</td><td colspan="2">' . htmlspecialchars($b['dues_from']) . '</td></tr>';
			if (!empty($b['dues_until'])) $html .= '<tr><td class="al-diff-field">Dues Until</td><td colspan="2">' . htmlspecialchars($b['dues_until']) . '</td></tr>';
			if (!empty($b['dues_for_life'])) $html .= '<tr><td class="al-diff-field">Lifetime</td><td colspan="2">Yes</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Kingdom::RemoveAward':
			$html = '<table class="al-diff-table"><tbody>';
			if (!empty($b['name']))        $html .= '<tr><td class="al-diff-field">Award Name</td><td colspan="2">' . htmlspecialchars($b['name']) . '</td></tr>';
			if (!empty($b['kingdom_id'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $b['kingdom_id'], $kingdomMap) . '</td></tr>';
			if (isset($b['reign_limit']) && $b['reign_limit'] > 0) $html .= '<tr><td class="al-diff-field">Reign Limit</td><td colspan="2">' . (int)$b['reign_limit'] . '</td></tr>';
			if (isset($b['month_limit']) && $b['month_limit'] > 0) $html .= '<tr><td class="al-diff-field">Month Limit</td><td colspan="2">' . (int)$b['month_limit'] . '</td></tr>';
			if (!empty($b['is_title']))    $html .= '<tr><td class="al-diff-field">Is Title</td><td colspan="2">Yes</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Park::MergeParks':
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">From Park</td><td colspan="2">' . _auditIdLink('park', $b['from_park_id'] ?? $p['FromParkId'] ?? 0, $parkMap) . '</td></tr>';
			if (!empty($b['from_kingdom_id'])) $html .= '<tr><td class="al-diff-field">From Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $b['from_kingdom_id'], $kingdomMap) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Into Park</td><td colspan="2">' . _auditIdLink('park', $b['to_park_id'] ?? $p['ToParkId'] ?? 0, $parkMap) . '</td></tr>';
			if (!empty($b['to_kingdom_id'])) $html .= '<tr><td class="al-diff-field">Into Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $b['to_kingdom_id'], $kingdomMap) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Park::TransferPark':
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">' . _auditIdLink('park', $b['park_id'] ?? $p['ParkId'] ?? 0, $parkMap) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">From Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $b['old_kingdom_id'] ?? 0, $kingdomMap) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">To Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $b['new_kingdom_id'] ?? $p['KingdomId'] ?? 0, $kingdomMap) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Park::CreatePark':
			$_pid  = (int)($a['park_id']      ?? 0);
			$_kid  = (int)($a['kingdom_id']   ?? $p['KingdomId']   ?? 0);
			$_pn   = $a['name']               ?? $p['Name']        ?? '';
			$_pa   = $a['abbreviation']       ?? $p['Abbreviation'] ?? '';
			$_ptid = (int)($a['parktitle_id'] ?? $p['ParkTitleId'] ?? 0);
			$html  = '<table class="al-diff-table"><tbody>';
			if ($_pid)            $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">' . _auditIdLink('park', $_pid, $parkMap) . '</td></tr>';
			elseif ($_pn)         $html .= '<tr><td class="al-diff-field">Name</td><td colspan="2">' . htmlspecialchars($_pn) . '</td></tr>';
			if ($_kid)            $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $_kid, $kingdomMap) . '</td></tr>';
			if ($_pid && $_pn)    $html .= '<tr><td class="al-diff-field">Name</td><td colspan="2">' . htmlspecialchars($_pn) . '</td></tr>';
			if ($_pa)             $html .= '<tr><td class="al-diff-field">Abbreviation</td><td colspan="2">' . htmlspecialchars($_pa) . '</td></tr>';
			if ($_ptid)           $html .= '<tr><td class="al-diff-field">Park Title ID</td><td colspan="2">' . $_ptid . '</td></tr>';
			if (!empty($p['Heraldry'])) {
				$_meta  = is_array($p['Heraldry']) ? $p['Heraldry'] : [];
				$_bytes = (int)($_meta['bytes'] ?? (is_string($p['Heraldry']) ? strlen($p['Heraldry']) : 0));
				$_size  = $_bytes >= 1024 * 1024
					? number_format($_bytes / (1024 * 1024), 1) . ' MB'
					: ($_bytes >= 1024 ? number_format($_bytes / 1024, 0) . ' KB' : $_bytes . ' B');
				$html .= '<tr><td class="al-diff-field">Heraldry</td><td colspan="2">Uploaded' . ($_bytes ? ' (' . htmlspecialchars($_size) . ')' : '') . '</td></tr>';
			}
			$html .= '</tbody></table>';
			return $html;

		case 'Park::SetParkDetails':
			$_watchFields = [
				'name'         => 'Name',
				'abbreviation' => 'Abbreviation',
				'parktitle_id' => 'Park Title ID',
				'kingdom_id'   => 'Kingdom',
				'active'       => 'Status',
				'url'          => 'URL',
				'address'      => 'Address',
				'city'         => 'City',
				'province'     => 'Province',
				'postal_code'  => 'Postal Code',
				'directions'   => 'Directions',
				'description'  => 'Description',
				'map_url'      => 'Map URL',
			];
			$_hasPrior = !empty($b);
			$_rows = '';
			foreach ($_watchFields as $_k => $_label) {
				$_o = isset($b[$_k]) ? (string)$b[$_k] : null;
				$_n = isset($a[$_k]) ? (string)$a[$_k] : null;
				if ($_o === null && $_n === null) continue;
				$_changed = $_hasPrior && (string)$_o !== (string)$_n;
				if ($_hasPrior && !$_changed) continue;
				$_oDisp = ($_o === null || $_o === '') ? '—' : $_o;
				$_nDisp = ($_n === null || $_n === '') ? '—' : $_n;
				if ($_k === 'kingdom_id') {
					$_oDisp = $_o ? ($kingdomMap[(int)$_o] ?? 'kingdom #' . $_o) : '—';
					$_nDisp = $_n ? ($kingdomMap[(int)$_n] ?? 'kingdom #' . $_n) : '—';
				}
				$_rows .= '<tr' . ($_changed ? ' class="al-diff-changed"' : '') . '>'
				       . '<td class="al-diff-field">' . htmlspecialchars($_label) . '</td>'
				       . '<td class="' . ($_changed ? 'al-diff-old' : 'al-diff-val') . '">' . htmlspecialchars($_oDisp) . '</td>'
				       . '<td class="' . ($_changed ? 'al-diff-new' : 'al-diff-val') . '">' . htmlspecialchars($_nDisp) . '</td>'
				       . '</tr>';
			}
			if (!empty($p['Heraldry']) && is_array($p['Heraldry'])) {
				$_bytes = (int)($p['Heraldry']['bytes'] ?? 0);
				$_size = $_bytes >= 1024 * 1024
					? number_format($_bytes / (1024 * 1024), 1) . ' MB'
					: ($_bytes >= 1024 ? number_format($_bytes / 1024, 0) . ' KB' : $_bytes . ' B');
				$_rows .= '<tr class="al-diff-changed"><td class="al-diff-field">Heraldry</td><td colspan="2">Uploaded (' . htmlspecialchars($_size) . ')</td></tr>';
			}
			if (!$_rows) return '<em style="color:var(--ork-text-hint)">No tracked fields changed.</em>';
			return '<table class="al-diff-table"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>' . $_rows . '</tbody></table>';

		case 'Park::SetOfficer':
		case 'Park::VacateOfficer':
		case 'Kingdom::SetOfficer':
		case 'Kingdom::VacateOfficer':
			$_isSet = ($method === 'Park::SetOfficer' || $method === 'Kingdom::SetOfficer');
			$_pid = (int)($p['ParkId'] ?? $a['ParkId'] ?? 0);
			$_kid = (int)($p['KingdomId'] ?? $a['KingdomId'] ?? 0);
			$_mid = (int)($p['MundaneId'] ?? $a['MundaneId'] ?? 0);
			$_priorMid = (int)($b['MundaneId'] ?? 0);
			$_role = $p['Role'] ?? $a['Role'] ?? '';
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Action</td><td colspan="2">' . ($_isSet ? 'Officer Assigned' : 'Officer Vacated') . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Role</td><td colspan="2">' . htmlspecialchars($_role ?: '—') . '</td></tr>';
			if ($_pid) $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">' . _auditIdLink('park', $_pid, $parkMap) . '</td></tr>';
			if ($_kid) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $_kid, $kingdomMap) . '</td></tr>';
			if ($_isSet) {
				$html .= '<tr><td class="al-diff-field">Previous Holder</td><td colspan="2">' . ($_priorMid > 0 ? _auditIdLink('player', $_priorMid, $mundaneMap) : '—') . '</td></tr>';
				$html .= '<tr><td class="al-diff-field">New Holder</td><td colspan="2">' . ($_mid ? _auditIdLink('player', $_mid, $mundaneMap) : '—') . '</td></tr>';
			} else {
				$html .= '<tr><td class="al-diff-field">Was Held By</td><td colspan="2">' . ($_priorMid > 0 ? _auditIdLink('player', $_priorMid, $mundaneMap) : '—') . '</td></tr>';
			}
			$html .= '</tbody></table>';
			return $html;

		case 'Authorization::AddAuthorization':
		case 'Authorization::RemoveAuthorization':
			$_isGrant = ($method === 'Authorization::AddAuthorization');
			$_state = $_isGrant ? ($a ?: $p) : ($b ?: $p);
			// Normalize from either schema-style ($a/$b) or request-style ($p)
			$_grantee = (int)($_state['mundane_id'] ?? $_state['MundaneId'] ?? 0);
			$_role    = $_state['role']    ?? $_state['Role'] ?? '';
			$_pid     = (int)($_state['park_id']    ?? 0);
			$_kid     = (int)($_state['kingdom_id'] ?? 0);
			$_eid     = (int)($_state['event_id']   ?? 0);
			$_uid     = (int)($_state['unit_id']    ?? 0);
			// Request-style fallback (Type + Id)
			if (!$_pid && !$_kid && !$_eid && !$_uid && !empty($p['Type']) && !empty($p['Id'])) {
				$_t = strtolower((string)$p['Type']);
				if     ($_t === 'park')    $_pid = (int)$p['Id'];
				elseif ($_t === 'kingdom') $_kid = (int)$p['Id'];
				elseif ($_t === 'event')   $_eid = (int)$p['Id'];
				elseif ($_t === 'unit')    $_uid = (int)$p['Id'];
			}
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Action</td><td colspan="2">' . ($_isGrant ? 'Permission Granted' : 'Permission Revoked') . '</td></tr>';
			if ($_grantee) $html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', $_grantee, $mundaneMap) . '</td></tr>';
			// For unit scope, 'create' role == "Manager" in user-facing terms.
			$_roleLabel = ($_uid && $_role === 'create') ? 'Manager' : ($_role ?: '—');
			$html .= '<tr><td class="al-diff-field">Role</td><td colspan="2">' . htmlspecialchars($_roleLabel) . '</td></tr>';
			if     ($_pid) $html .= '<tr><td class="al-diff-field">Park Scope</td><td colspan="2">'    . _auditIdLink('park',    $_pid, $parkMap)    . '</td></tr>';
			elseif ($_kid) $html .= '<tr><td class="al-diff-field">Kingdom Scope</td><td colspan="2">' . _auditIdLink('kingdom', $_kid, $kingdomMap) . '</td></tr>';
			elseif ($_eid) $html .= '<tr><td class="al-diff-field">Event Scope</td><td colspan="2">'   . _auditIdLink('event',   $_eid, $eventMap)   . '</td></tr>';
			elseif ($_uid) $html .= '<tr><td class="al-diff-field">Unit</td><td colspan="2">' . htmlspecialchars($unitMap[$_uid] ?? ('unit #' . $_uid)) . '</td></tr>';
			else           $html .= '<tr><td class="al-diff-field">Scope</td><td colspan="2"><em style="color:var(--ork-text-hint)">Global (unscoped)</em></td></tr>';
			if (!empty($_state['authorization_id']))
				$html .= '<tr><td class="al-diff-field">Authorization ID</td><td colspan="2">#' . (int)$_state['authorization_id'] . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;


		case 'Park::AddParkDay':
		case 'Park::EditParkDay':
		case 'Park::RemoveParkDay':
			$_state = !empty($a) ? $a : $b;
			$_pid = (int)($_state['park_id'] ?? $p['ParkId'] ?? 0);
			$_pdid = (int)($_state['parkday_id'] ?? $p['ParkDayId'] ?? 0);
			$_fields = [
				'purpose'            => 'Purpose',
				'recurrence'         => 'Recurrence',
				'week_of_month'      => 'Week of Month',
				'week_day'           => 'Week Day',
				'month_day'          => 'Day of Month',
				'time'               => 'Time',
				'description'        => 'Description',
				'alternate_location' => 'Alternate Location',
				'online'             => 'Online',
				'address'            => 'Address',
				'city'               => 'City',
			];
			$_isAdd    = ($method === 'Park::AddParkDay');
			$_isRemove = ($method === 'Park::RemoveParkDay');
			$_isDiff   = !$_isAdd && !$_isRemove; // Edit: prior AND post present
			$_fmt = function($v) {
				return ($v === null || $v === '' || $v === '0') ? '—' : (string)$v;
			};
			$_rows = '';
			foreach ($_fields as $_k => $_label) {
				$_o = isset($b[$_k]) ? (string)$b[$_k] : null;
				$_n = isset($a[$_k]) ? (string)$a[$_k] : null;
				if ($_isDiff) {
					if ($_o === null && $_n === null) continue;
					if ((string)$_o === (string)$_n) continue; // only show changed
					$_rows .= '<tr class="al-diff-changed">'
					       . '<td class="al-diff-field">' . htmlspecialchars($_label) . '</td>'
					       . '<td class="al-diff-old">' . htmlspecialchars($_fmt($_o)) . '</td>'
					       . '<td class="al-diff-new">' . htmlspecialchars($_fmt($_n)) . '</td>'
					       . '</tr>';
				} else {
					$_v = $_isAdd ? $_n : $_o;
					if ($_v === null || $_v === '' || $_v === '0') continue; // skip empty
					$_rows .= '<tr><td class="al-diff-field">' . htmlspecialchars($_label) . '</td>'
					       . '<td colspan="2">' . htmlspecialchars($_fmt($_v)) . '</td></tr>';
				}
			}
			$_head = '';
			if ($_pid)  $_head .= '<tr><td class="al-diff-field">Park</td><td colspan="2">' . _auditIdLink('park', $_pid, $parkMap) . '</td></tr>';
			if ($_pdid) $_head .= '<tr><td class="al-diff-field">Park Day ID</td><td colspan="2">' . (int)$_pdid . '</td></tr>';
			$_head .= '<tr><td class="al-diff-field">Action</td><td colspan="2">' . ($_isRemove ? 'Removed' : ($_isAdd ? 'Added' : 'Updated')) . '</td></tr>';
			if (!$_rows && !$_head) return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$_thead = $_isDiff ? '<thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead>' : '';
			return '<table class="al-diff-table">' . $_thead . '<tbody>' . $_head . $_rows . '</tbody></table>';

		case 'Park::RetirePark':
		case 'Park::RestorePark':
			$_pid = (int)($p['ParkId'] ?? 0);
			$_oldActive = $b['active'] ?? null;
			$_newActive = $a['active'] ?? ($method === 'Park::RetirePark' ? 'Retired' : 'Active');
			$html = '<table class="al-diff-table"><tbody>';
			if ($_pid) $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">' . _auditIdLink('park', $_pid, $parkMap) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Action</td><td colspan="2">' . ($method === 'Park::RetirePark' ? 'Retired' : 'Restored') . '</td></tr>';
			$html .= '<tr class="al-diff-changed">'
			       . '<td class="al-diff-field">Status</td>'
			       . '<td class="al-diff-old">' . htmlspecialchars($_oldActive ?? '—') . '</td>'
			       . '<td class="al-diff-new">' . htmlspecialchars($_newActive) . '</td>'
			       . '</tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::CreatePlayer':
			$_pick = function($key) use ($a, $p) {
				if (isset($a[$key]) && $a[$key] !== '' && $a[$key] !== null) return $a[$key];
				if (isset($p[$key]) && $p[$key] !== '' && $p[$key] !== null) return $p[$key];
				return null;
			};
			$_yn = function($v) {
				if ($v === null) return '—';
				return ((int)$v === 1 || $v === '1' || $v === true || $v === 'true') ? 'Yes' : 'No';
			};
			$_persona  = $_pick('Persona');
			$_given    = $_pick('GivenName');
			$_surname  = $_pick('Surname');
			$_other    = $_pick('OtherName');
			$_uname    = $_pick('UserName') ?? $_pick('username');
			$_email    = $_pick('Email');
			$_parkId   = (int)($a['ParkId'] ?? $a['park_id'] ?? $p['ParkId'] ?? 0);
			$_kingId   = (int)($a['KingdomId'] ?? $a['kingdom_id'] ?? $p['KingdomId'] ?? 0);
			$_active   = $_pick('Active') ?? $_pick('IsActive');
			$_restr    = $_pick('Restricted');
			$_waivd    = $_pick('Waivered');
			$_hasImg   = $_pick('HasImage');
			$_hasHer   = $_pick('HasHeraldry');
			$_since    = $_pick('ParkMemberSince');
			$_pwSet    = ((int)($p['PasswordChanged'] ?? 0) === 1);
			$_actor    = !empty($p['AdminEdit']) ? 'Admin' : (!empty($p['OfficerEdit']) ? 'Officer' : '—');
			$html  = '<table class="al-diff-table"><tbody>';
			if ($_persona !== null) $html .= '<tr><td class="al-diff-field">Persona</td><td colspan="2">' . htmlspecialchars($_persona) . '</td></tr>';
			$_nameBits = array_filter([$_given, $_surname], function($v) { return $v !== null && $v !== ''; });
			if ($_nameBits)        $html .= '<tr><td class="al-diff-field">Name</td><td colspan="2">' . htmlspecialchars(implode(' ', $_nameBits)) . '</td></tr>';
			if ($_other)           $html .= '<tr><td class="al-diff-field">Other Name</td><td colspan="2">' . htmlspecialchars($_other) . '</td></tr>';
			if ($_uname)           $html .= '<tr><td class="al-diff-field">Username</td><td colspan="2">' . htmlspecialchars($_uname) . '</td></tr>';
			if ($_email)           $html .= '<tr><td class="al-diff-field">Email</td><td colspan="2">' . htmlspecialchars($_email) . '</td></tr>';
			if ($_parkId)          $html .= '<tr><td class="al-diff-field">Park</td><td colspan="2">' . _auditIdLink('park', $_parkId, $parkMap) . '</td></tr>';
			if ($_kingId)          $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', $_kingId, $kingdomMap) . '</td></tr>';
			if ($_since && $_since !== '0000-00-00')
				$html .= '<tr><td class="al-diff-field">Member Since</td><td colspan="2">' . htmlspecialchars(date('M j, Y', strtotime($_since))) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Active</td><td colspan="2">' . $_yn($_active) . '</td></tr>';
			if ($_restr !== null)  $html .= '<tr><td class="al-diff-field">Restricted</td><td colspan="2">' . $_yn($_restr) . '</td></tr>';
			if ($_waivd !== null)  $html .= '<tr><td class="al-diff-field">Waivered</td><td colspan="2">' . $_yn($_waivd) . '</td></tr>';
			if ($_hasImg !== null) $html .= '<tr><td class="al-diff-field">Photo Uploaded</td><td colspan="2">' . $_yn($_hasImg) . '</td></tr>';
			if ($_hasHer !== null) $html .= '<tr><td class="al-diff-field">Heraldry Uploaded</td><td colspan="2">' . $_yn($_hasHer) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Password Set</td><td colspan="2">' . ($_pwSet ? 'Yes' : 'No') . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Created By</td><td colspan="2">' . htmlspecialchars($_actor) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Player::SetImage':
		case 'Player::SetWaiver':
		case 'Player::SetHeraldry':
		case 'Player::RemoveImage':
		case 'Player::RemoveHeraldry':
			$_isRemove = strpos($method, 'Remove') !== false;
			$_kindMap = [
				'Player::SetImage' => 'Image', 'Player::SetWaiver' => 'Waiver', 'Player::SetHeraldry' => 'Heraldry',
				'Player::RemoveImage' => 'Image', 'Player::RemoveHeraldry' => 'Heraldry',
			];
			$_kind = $_kindMap[$method];
			$_labelMap = ['Image' => 'Photo', 'Waiver' => 'Waiver', 'Heraldry' => 'Heraldry'];
			$_label = $_labelMap[$_kind];
			$_actor = !empty($p['SelfEdit']) ? 'Self' : (!empty($p['AdminEdit']) ? 'Admin' : (!empty($p['OfficerEdit']) ? 'Officer' : '—'));
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">' . htmlspecialchars($_label) . '</td><td colspan="2">' . ($_isRemove ? 'Removed' : 'Uploaded') . '</td></tr>';
			if (!$_isRemove) {
				$_meta = is_array($p[$_kind] ?? null) ? $p[$_kind] : [];
				$_bytes = (int)($_meta['bytes'] ?? 0);
				$_mime  = $_meta['mime'] ?? '';
				$_size = $_bytes >= 1024 * 1024
					? number_format($_bytes / (1024 * 1024), 1) . ' MB'
					: ($_bytes >= 1024 ? number_format($_bytes / 1024, 0) . ' KB' : $_bytes . ' B');
				$html .= '<tr><td class="al-diff-field">Size</td><td colspan="2">' . htmlspecialchars($_size) . ($_bytes > 0 ? ' <span style="color:var(--ork-text-hint);font-size:var(--ork-font-size-xs)">(' . number_format($_bytes) . ' bytes)</span>' : '') . '</td></tr>';
				if ($_mime)
					$html .= '<tr><td class="al-diff-field">MIME Type</td><td colspan="2">' . htmlspecialchars($_mime) . '</td></tr>';
			}
			$html .= '<tr><td class="al-diff-field">Editor</td><td colspan="2">' . htmlspecialchars($_actor) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'Unit::RetireUnit':
		case 'Unit::RestoreUnit':
			$_uid     = (int)($p['UnitId'] ?? $a['unit_id'] ?? 0);
			$_oldAct  = $b['active'] ?? null;
			$_newAct  = $a['active'] ?? ($method === 'Unit::RetireUnit' ? 'Retired' : 'Active');
			$html = '<table class="al-diff-table"><tbody>';
			if ($_uid) $html .= '<tr><td class="al-diff-field">Unit</td><td colspan="2"><a href="' . UIR . 'Unit/index/' . $_uid . '" style="color:var(--rp-accent)">' . htmlspecialchars($unitMap[$_uid] ?? ('unit #' . $_uid)) . '</a></td></tr>';
			$html .= '<tr><td class="al-diff-field">Action</td><td colspan="2">' . ($method === 'Unit::RetireUnit' ? 'Retired' : 'Restored') . '</td></tr>';
			if ($_oldAct !== null || $_newAct !== null) {
				$html .= '<tr class="al-diff-changed">'
				       . '<td class="al-diff-field">Status</td>'
				       . '<td class="al-diff-old">' . htmlspecialchars($_oldAct ?? '—') . '</td>'
				       . '<td class="al-diff-new">' . htmlspecialchars($_newAct ?? '—') . '</td>'
				       . '</tr>';
			}
			$html .= '</tbody></table>';
			return $html;

		case 'Unit::ClaimUnit':
			$_uid  = (int)($p['UnitId'] ?? $a['unit_id'] ?? 0);
			$_mid  = (int)($p['MundaneId'] ?? $a['mundane_id'] ?? 0);
			$html  = '<table class="al-diff-table"><tbody>';
			if ($_uid) $html .= '<tr><td class="al-diff-field">Unit</td><td colspan="2"><a href="' . UIR . 'Unit/index/' . $_uid . '" style="color:var(--rp-accent)">' . htmlspecialchars($unitMap[$_uid] ?? ('unit #' . $_uid)) . '</a></td></tr>';
			if ($_mid) $html .= '<tr><td class="al-diff-field">Claimed By</td><td colspan="2">' . _auditIdLink('player', $_mid, $mundaneMap) . '</td></tr>';
			$html  .= '</tbody></table>';
			return $html;

		case 'Unit::TransferOwnership':
			$_uid  = (int)($p['UnitId'] ?? $a['unit_id'] ?? 0);
			$_from = (int)($p['FromMundaneId'] ?? $a['from_mundane_id'] ?? 0);
			$_to   = (int)($p['TargetMundaneId'] ?? $a['to_mundane_id'] ?? 0);
			$html  = '<table class="al-diff-table"><tbody>';
			if ($_uid)  $html .= '<tr><td class="al-diff-field">Unit</td><td colspan="2"><a href="' . UIR . 'Unit/index/' . $_uid . '" style="color:var(--rp-accent)">' . htmlspecialchars($unitMap[$_uid] ?? ('unit #' . $_uid)) . '</a></td></tr>';
			if ($_from) $html .= '<tr><td class="al-diff-field">Previous Manager</td><td colspan="2">' . _auditIdLink('player', $_from, $mundaneMap) . '</td></tr>';
			if ($_to)   $html .= '<tr><td class="al-diff-field">New Manager</td><td colspan="2">'      . _auditIdLink('player', $_to,   $mundaneMap) . '</td></tr>';
			$html  .= '</tbody></table>';
			return $html;

		case 'BonusCredit::grant':
		case 'BonusCredit::revoke':
			// Bonus credits: class credits that are not attendance (class.BonusCredit.php).
			// Prior/post are the credit row with its names already resolved.
			$_c = $a ?: $b;
			if (empty($_c)) return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$_fmtCr = function ($v) { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); };
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Category</td><td colspan="2">' . htmlspecialchars($_c['CategoryName'] ?? '') . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Class</td><td colspan="2">' . htmlspecialchars($_c['ClassName'] ?? ('Class #' . (int)($_c['ClassId'] ?? 0))) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Credits</td><td colspan="2">' . htmlspecialchars($_fmtCr($_c['Credits'] ?? 0)) . '</td></tr>';
			if (!empty($_c['Date'])) $html .= '<tr><td class="al-diff-field">Date</td><td colspan="2">' . htmlspecialchars($_c['Date']) . '</td></tr>';
			if (!empty($_c['Note'])) $html .= '<tr><td class="al-diff-field">Note</td><td colspan="2">' . htmlspecialchars($_c['Note']) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', (int)($_c['MundaneId'] ?? 0), $mundaneMap + [(int)($_c['MundaneId'] ?? 0) => $_c['Persona'] ?? '']) . '</td></tr>';
			if (!empty($_c['GrantedBy'])) $html .= '<tr><td class="al-diff-field">Granted By</td><td colspan="2">' . _auditIdLink('player', (int)$_c['GrantedBy'], $mundaneMap + [(int)$_c['GrantedBy'] => $_c['GrantedByPersona'] ?? '']) . ($_c['GrantedAt'] ?? '' ? ' <span style="color:var(--ork-text-hint);font-size:var(--ork-font-size-xs)">' . htmlspecialchars($_c['GrantedAt']) . '</span>' : '') . '</td></tr>';
			if ($method === 'BonusCredit::revoke') {
				$html .= '<tr class="al-diff-changed"><td class="al-diff-field">Removed By</td><td colspan="2">' . _auditIdLink('player', (int)($_c['RevokedBy'] ?? 0), $mundaneMap + [(int)($_c['RevokedBy'] ?? 0) => $_c['RevokedByPersona'] ?? '']) . ($_c['RevokedAt'] ?? '' ? ' <span style="color:var(--ork-text-hint);font-size:var(--ork-font-size-xs)">' . htmlspecialchars($_c['RevokedAt']) . '</span>' : '') . '</td></tr>';
				if (!empty($_c['RevokeNote'])) $html .= '<tr><td class="al-diff-field">Why Removed</td><td colspan="2">' . htmlspecialchars($_c['RevokeNote']) . '</td></tr>';
			}
			if (!empty($_c['BonusCreditId'])) $html .= '<tr><td class="al-diff-field">Credit ID</td><td colspan="2">' . (int)$_c['BonusCreditId'] . '</td></tr>';
			if (($_c['ScopeType'] ?? '') === 'kingdom' && !empty($_c['ScopeId'])) $html .= '<tr><td class="al-diff-field">Defined By</td><td colspan="2">' . _auditIdLink('kingdom', (int)$_c['ScopeId'], $kingdomMap + [(int)$_c['ScopeId'] => $_c['ScopeName'] ?? '']) . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'BonusCredit::update':
			if (empty($a) || empty($b)) return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$_fmtCr = function ($v) { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); };
			$_clsChanged = (int)($a['ClassId'] ?? 0) !== (int)($b['ClassId'] ?? 0);
			$_crChanged  = abs((float)($a['Credits'] ?? 0) - (float)($b['Credits'] ?? 0)) > 0.0001;
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Category</td><td colspan="2">' . htmlspecialchars($a['CategoryName'] ?? '') . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Player</td><td colspan="2">' . _auditIdLink('player', (int)($a['MundaneId'] ?? 0), $mundaneMap + [(int)($a['MundaneId'] ?? 0) => $a['Persona'] ?? '']) . '</td></tr>';
			$html .= '<tr' . ($_clsChanged ? ' class="al-diff-changed"' : '') . '><td class="al-diff-field">Class</td><td colspan="2">' . htmlspecialchars($b['ClassName'] ?? '') . ($_clsChanged ? ' → ' . htmlspecialchars($a['ClassName'] ?? '') : '') . '</td></tr>';
			$html .= '<tr' . ($_crChanged ? ' class="al-diff-changed"' : '') . '><td class="al-diff-field">Credits</td><td colspan="2">' . htmlspecialchars($_fmtCr($b['Credits'] ?? 0)) . ($_crChanged ? ' → ' . htmlspecialchars($_fmtCr($a['Credits'] ?? 0)) : '') . '</td></tr>';
			if (!empty($a['Date'])) $html .= '<tr><td class="al-diff-field">Date</td><td colspan="2">' . htmlspecialchars($a['Date']) . '</td></tr>';
			if (!empty($a['GrantedBy'])) $html .= '<tr><td class="al-diff-field">Granted By</td><td colspan="2">' . _auditIdLink('player', (int)$a['GrantedBy'], $mundaneMap + [(int)$a['GrantedBy'] => $a['GrantedByPersona'] ?? '']) . '</td></tr>';
			if (!empty($p['by_whom_id'])) $html .= '<tr><td class="al-diff-field">Changed By</td><td colspan="2">' . _auditIdLink('player', (int)$p['by_whom_id'], $mundaneMap) . '</td></tr>';
			if (!empty($a['BonusCreditId'])) $html .= '<tr><td class="al-diff-field">Credit ID</td><td colspan="2">' . (int)$a['BonusCreditId'] . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'BonusCredit::adopt':
		case 'BonusCredit::withdraw':
			$_n = (string)($a['CategoryName'] ?? $b['CategoryName'] ?? '');
			if ($_n === '') return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Category</td><td colspan="2">' . htmlspecialchars($_n) . ' <span style="color:var(--ork-text-hint);font-size:var(--ork-font-size-xs)">Amtgard-wide</span></td></tr>';
			if (!empty($p['KingdomId'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', (int)$p['KingdomId'], $kingdomMap) . '</td></tr>';
			$html .= '<tr class="al-diff-changed"><td class="al-diff-field">Status</td><td colspan="2">' . ($method === 'BonusCredit::adopt' ? 'Adopted — may now be granted to this kingdom\'s players' : 'Withdrawn — no longer offered here; credits already granted stay') . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Acting As</td><td colspan="2">' . (!empty($p['as_ork_admin']) ? 'ORK admin, on the kingdom\'s behalf' : 'Kingdom officer') . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'BonusCredit::setAcceptsOutside':
			$_was = !empty($b['AcceptsOutside']);
			$_now = !empty($a['AcceptsOutside']);
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Setting</td><td colspan="2">Let this Kingdom\'s players receive bonus credits from other Kingdoms</td></tr>';
			if (!empty($p['KingdomId'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', (int)$p['KingdomId'], $kingdomMap) . '</td></tr>';
			$html .= '<tr class="al-diff-changed"><td class="al-diff-field">Changed</td><td colspan="2">' . ($_was ? 'On' : 'Off') . ' &rarr; <strong>' . ($_now ? 'On' : 'Off') . '</strong></td></tr>';
			$html .= '<tr><td class="al-diff-field">Effect</td><td colspan="2">' . ($_now
				? 'Other Kingdoms\' officers, park officers and granters may now grant their own Kingdom\'s bonus credits to this Kingdom\'s players. Amtgard-wide credits are unaffected (adoption governs those).'
				: 'Other Kingdoms can no longer grant bonus credits to this Kingdom\'s players. Credits already given stay.') . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Acting As</td><td colspan="2">' . (!empty($p['as_ork_admin']) ? 'ORK admin, on the Kingdom\'s behalf' : 'Kingdom officer') . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'BonusCredit::addGranter':
		case 'BonusCredit::removeGranter':
			$_m = $a ?: $b;
			if (empty($_m)) return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Granter</td><td colspan="2">' . _auditIdLink('player', (int)($_m['MundaneId'] ?? 0), $mundaneMap + [(int)($_m['MundaneId'] ?? 0) => $_m['Persona'] ?? '']) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Can Grant</td><td colspan="2">' . (!empty($_m['AllCredits']) || empty($_m['CategoryName']) ? 'All of the kingdom\'s credit categories' : htmlspecialchars($_m['CategoryName']) . ' only') . '</td></tr>';
			if (!empty($p['KingdomId'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', (int)$p['KingdomId'], $kingdomMap) . '</td></tr>';
			$html .= '<tr class="al-diff-changed"><td class="al-diff-field">Status</td><td colspan="2">' . ($method === 'BonusCredit::addGranter' ? 'Appointed — may grant and remove those bonus credits anywhere in the kingdom' : 'Removed — no longer a bonus credit granter for those credits') . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;

		case 'BonusCredit::createCategory':
		case 'BonusCredit::archiveCategory':
		case 'BonusCredit::restoreCategory':
			// A credit category (ork_bonus_credit_category). Post is the row after the change.
			$_r = $a ?: $b;
			if (empty($_r) || !is_array($_r) || empty($_r['Name'])) return '<em style="color:var(--ork-text-hint)">No detail available.</em>';
			$_fmtCr = function ($v) { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); };
			$html = '<table class="al-diff-table"><tbody>';
			$html .= '<tr><td class="al-diff-field">Category</td><td colspan="2">' . htmlspecialchars($_r['Name']) . '</td></tr>';
			if (!empty($_r['Description'])) $html .= '<tr><td class="al-diff-field">Description</td><td colspan="2">' . htmlspecialchars($_r['Description']) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Credits</td><td colspan="2">' . htmlspecialchars($_fmtCr($_r['DefaultCredits'] ?? 0)) . '</td></tr>';
			$html .= '<tr><td class="al-diff-field">Repeatable</td><td colspan="2">' . (!empty($_r['Repeatable']) ? 'Yes — can be earned more than once' : 'No — once per player') . '</td></tr>';
			if (($_r['SourceType'] ?? 'manual') !== 'manual') $html .= '<tr><td class="al-diff-field">Source</td><td colspan="2">' . htmlspecialchars(ucfirst($_r['SourceType']) . ' #' . (int)($_r['SourceId'] ?? 0)) . '</td></tr>';
			if (($_r['ScopeType'] ?? '') === 'kingdom' && !empty($_r['ScopeId'])) $html .= '<tr><td class="al-diff-field">Kingdom</td><td colspan="2">' . _auditIdLink('kingdom', (int)$_r['ScopeId'], $kingdomMap + [(int)$_r['ScopeId'] => $_r['ScopeName'] ?? '']) . '</td></tr>';
			if (isset($_r['Granted'])) $html .= '<tr><td class="al-diff-field">Players Holding It</td><td colspan="2">' . (int)$_r['Granted'] . '</td></tr>';
			if ($method !== 'BonusCredit::createCategory') $html .= '<tr class="al-diff-changed"><td class="al-diff-field">Status</td><td colspan="2">' . ($method === 'BonusCredit::archiveCategory' ? 'Archived — no longer offered' : 'Restored — offered again') . '</td></tr>';
			if (!empty($_r['CategoryId'])) $html .= '<tr><td class="al-diff-field">Category ID</td><td colspan="2">' . (int)$_r['CategoryId'] . '</td></tr>';
			$html .= '</tbody></table>';
			return $html;
		case 'Unit::CreateUnit':
			$_row = function ($label, $val) { return '<tr><td class="al-diff-field">' . $label . '</td><td colspan="2">' . $val . '</td></tr>'; };
			$_txt = function ($k1, $k2) use ($a, $p) { return trim((string)($a[$k1] ?? $p[$k2] ?? '')); };
			$html = '<table class="al-diff-table"><tbody>';
			if ($_txt('name', 'Name') !== '')        $html .= $_row('Name', htmlspecialchars($_txt('name', 'Name')));
			if ($_txt('type', 'Type') !== '')        $html .= $_row('Type', htmlspecialchars($_txt('type', 'Type')));
			if (trim((string)($p['Description'] ?? '')) !== '') $html .= $_row('Description', nl2br(htmlspecialchars((string)$p['Description'])));
			if (trim((string)($p['History'] ?? '')) !== '')     $html .= $_row('History', nl2br(htmlspecialchars((string)$p['History'])));
			if ($_txt('url', 'Url') !== '')          $html .= $_row('URL', htmlspecialchars($_txt('url', 'Url')));
			$html .= $_row('Heraldry', ($p['HeraldryMimeType'] ?? '') !== '' ? 'Uploaded (' . htmlspecialchars((string)$p['HeraldryMimeType']) . ')' : 'None');
			$_cb = (int)($a['created_by'] ?? $p['MundaneId'] ?? 0);
			if ($_cb)                                $html .= $_row('Created By', _auditIdLink('player', $_cb, $mundaneMap));
			if (!empty($a['unit_id']))               $html .= $_row('Unit ID', (int)$a['unit_id']);
			$html .= '</tbody></table>';
			return $html;
		case 'Legend::convert':
		case 'Legend::undo':
		case 'Legend::setYear':
		case 'Legend::setWall':
			$_row = function ($label, $val, $changed = false) { return '<tr' . ($changed ? ' class="al-diff-changed"' : '') . '><td class="al-diff-field">' . $label . '</td><td colspan="2">' . $val . '</td></tr>'; };
			$html = '<table class="al-diff-table"><tbody>';
			if (isset($b['Role'])) {
				// The seat a conversion vacated (Legend::vacateSeats): its own row, on the park or kingdom.
				$html .= $_row('Action', 'Officer seat vacated: its holder was marked as a Legend', true);
				$html .= $_row('Role', htmlspecialchars((string)$b['Role']));
				if (!empty($b['MundaneId'])) $html .= $_row('Was Held By', _auditIdLink('player', $b['MundaneId'], $mundaneMap));
				if (!empty($a['ParkId']))    $html .= $_row('Park', _auditIdLink('park', $a['ParkId'], $parkMap));
				if (!empty($a['KingdomId'])) $html .= $_row('Kingdom', _auditIdLink('kingdom', $a['KingdomId'], $kingdomMap));
				return $html . '</tbody></table>';
			}
			if (!empty($p['MundaneId'])) $html .= $_row('Player', _auditIdLink('player', $p['MundaneId'], $mundaneMap));
			$_yn = function ($v) { return $v ? 'Yes' : 'No'; };
			$_pair = function ($label, $key, $fmt) use ($a, $b, $_row) {
				if (!isset($a[$key]) && !isset($b[$key])) return '';
				$_o = isset($b[$key]) ? $fmt($b[$key]) : '—';
				$_n = isset($a[$key]) ? $fmt($a[$key]) : '—';
				return '<tr' . ($_o !== $_n ? ' class="al-diff-changed"' : '') . '><td class="al-diff-field">' . $label . '</td>'
					. '<td class="' . ($_o !== $_n ? 'al-diff-old' : 'al-diff-val') . '">' . htmlspecialchars((string)$_o) . '</td>'
					. '<td class="' . ($_o !== $_n ? 'al-diff-new' : 'al-diff-val') . '">' . htmlspecialchars((string)$_n) . '</td></tr>';
			};
			$_rows = $_pair('Legend', 'IsLegend', $_yn)
				. $_pair('Active', 'Active', $_yn)
				. $_pair('Year of Passing', 'LegendYear', function ($v) { return (int)$v > 0 ? (string)(int)$v : '—'; })
				. $_pair('Memory Wall', 'MemoryWall', function ($v) { return $v ? 'On' : 'Off'; });
			$html .= '</tbody></table>';
			$html .= '<table class="al-diff-table"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>' . $_rows . '</tbody></table>';
			if (isset($a['ClearedCount'])) {
				$_n = (int)$a['ClearedCount'];
				$html .= '<div style="margin-top:6px;color:var(--ork-text-muted);font-size:var(--ork-font-size-sm)">' . ($_n > 0 ? $_n . ($_n === 1 ? ' future role or seat was' : ' future roles or seats were') . ' cleared at conversion.' : 'Nothing needed to be cleared at conversion.') . '</div>';
			}
			return $html;
		case 'Legend::removeMemory':
		case 'Legend::removeAuthorMemories':
			$_row = function ($label, $val) { return '<tr><td class="al-diff-field">' . $label . '</td><td colspan="2">' . $val . '</td></tr>'; };
			$html = '<table class="al-diff-table"><tbody>';
			if (!empty($b['LegendId'])) $html .= $_row('Legend', _auditIdLink('player', $b['LegendId'], $mundaneMap));
			if (!empty($b['AuthorId'])) $html .= $_row('Memory By', _auditIdLink('player', $b['AuthorId'], $mundaneMap));
			if (isset($a['RemovedCount'])) $html .= $_row('Memories Removed', (int)$a['RemovedCount']);
			if (($b['Body'] ?? '') !== '')   $html .= $_row('Memory', nl2br(htmlspecialchars((string)$b['Body'])));
			if (($b['Reason'] ?? '') !== '') $html .= $_row('Reason', htmlspecialchars((string)$b['Reason']));
			$html .= '</tbody></table>';
			return $html;
		default:
			$out = [];
			if ($prior && $prior !== 'null') $out[] = '<strong>Prior state:</strong><pre class="al-raw-json">' . htmlspecialchars($prior) . '</pre>';
			if ($post  && $post  !== 'null') $out[] = '<strong>Post state:</strong><pre class="al-raw-json">' . htmlspecialchars($post) . '</pre>';
			if ($params && $params !== '[]')  $out[] = '<strong>Parameters:</strong><pre class="al-raw-json">' . htmlspecialchars($params) . '</pre>';
			return $out ? implode('', $out) : '<em style="color:var(--ork-text-hint)">No detail available.</em>';
	}
}

$_has_data = !empty($AuditRows);
$_total    = (int)$AuditTotal;
$_page     = (int)$AuditPage;
$_pages    = (int)$AuditPages;

// Preserve filters in pagination links
function _auditPageUrl($page, $start, $end, $method, $bywhom, $entity, $entityType = '') {
	$q = http_build_query(array_filter([
		'Route'      => 'Admin/auditlog',
		'StartDate'  => $start,
		'EndDate'    => $end,
		'MethodCall' => $method,
		'ByWhomId'   => $bywhom ?: '',
		'EntityId'   => $entity ?: '',
		'EntityType' => $entityType ?: '',
		'Page'       => $page,
	], function($v) { return $v !== '' && $v !== null; }));
	return HTTP_UI_REMOTE . 'index.php?' . $q;
}
?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">

<style>
/* ── Audit log local styles ─────────────────────────────── */
.al-layout        { display:flex; gap:18px; align-items:flex-start; margin-top:16px; }
.al-sidebar       { width:220px; flex-shrink:0; }
.al-main          { flex:1; min-width:0; }
.al-filter-card   { background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg); padding:16px; }
.al-filter-card h3 { font-size:var(--ork-font-size-sm); font-weight:700; text-transform:uppercase; letter-spacing:.05em;
                     color:var(--rp-text-muted); margin:0 0 12px; background:transparent; border:none; text-shadow:none; padding:0; }
.al-form-group    { display:flex; flex-direction:column; gap:3px; margin-bottom:10px; }
.al-form-group label { font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--rp-text-muted); }
.al-form-input    { border:1px solid var(--ork-input-border); border-radius:var(--ork-radius-md); padding:6px 8px; font-size:var(--ork-font-size-base);
                    color:var(--rp-text); background:var(--ork-input-bg); box-sizing:border-box; width:100%; }
.al-form-input:focus { outline:none; border-color:var(--ork-report-accent); background:var(--ork-card-bg); }
.al-btn-run       { width:100%; padding:8px 0; background:var(--ork-report-fill); color:var(--ork-text-on-accent); border:none; border-radius:var(--ork-radius-md);
                    font-size:var(--ork-font-size-base); font-weight:700; cursor:pointer; margin-top:4px; }
.al-btn-run:hover { background:var(--ork-report-fill-hover); }
.al-btn-clear     { width:100%; padding:6px 0; background:transparent; color:var(--rp-text-muted);
                    border:1px solid var(--rp-border); border-radius:var(--ork-radius-md); font-size:var(--ork-font-size-sm); cursor:pointer; margin-top:6px; }
.al-table-wrap    { overflow-x:auto; }
/* Light only: the results table sits in .al-main with no card, so give its wrap
   the L1 card treatment (row dividers would vanish on the gray ground otherwise).
   Dark keeps its existing transparent look. */
html:not([data-theme="dark"]) .al-table-wrap { background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg); box-shadow:var(--ork-shadow-card); }
.al-table         { width:100%; border-collapse:collapse; font-size:var(--ork-font-size-base); }
.al-table th      { background:var(--ork-bg-secondary); border-bottom:2px solid var(--rp-divider); padding:8px 10px;
                    text-align:left; font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase;
                    letter-spacing:.04em; color:var(--rp-text-muted); white-space:nowrap; }
.al-table td      { padding:8px 10px; border-bottom:1px solid var(--rp-divider); vertical-align:top; }
.al-table tbody tr:hover { background:var(--ork-bg-secondary); }
.al-action-badge  { display:inline-flex; align-items:center; gap:4px; padding:2px 8px; border-radius:var(--ork-radius-2xl);
                    font-size:var(--ork-font-size-xs); font-weight:600; white-space:nowrap; }
.al-badge-update  { background:#ebf8ff; color:#2b6cb0; }
.al-badge-award   { background:#f0fff4; color:#276749; }
.al-badge-remove  { background:#fff5f5; color:#c53030; }
.al-badge-move    { background:#fffff0; color:#744210; }
.al-badge-merge   { background:#faf5ff; color:#6b46c1; }
.al-badge-suspend { background:#fff5f5; color:#c53030; }
.al-badge-attend  { background:#e8f4fd; color:#2c5282; }
.al-badge-default { background:#f7fafc; color:#4a5568; }
html[data-theme="dark"] .al-badge-update  { background:#1e3a5f; color:#90cdf4; }
html[data-theme="dark"] .al-badge-award   { background:#1a3a2a; color:#68d391; }
html[data-theme="dark"] .al-badge-remove  { background:#3b1a1a; color:#fc8181; }
html[data-theme="dark"] .al-badge-move    { background:#3b2f0f; color:#f6e05e; }
html[data-theme="dark"] .al-badge-merge   { background:#2d1f47; color:#b794f4; }
html[data-theme="dark"] .al-badge-suspend { background:#3b1a1a; color:#fc8181; }
html[data-theme="dark"] .al-badge-attend  { background:#1a2f4a; color:#76c7f0; }
html[data-theme="dark"] .al-badge-default { background:#2d3748; color:#a0aec0; }
.al-expand-btn    { background:none; border:none; cursor:pointer; color:var(--rp-accent); font-size:var(--ork-font-size-md);
                    padding:2px 6px; border-radius:var(--ork-radius-sm); }
.al-expand-btn:hover { background:var(--ork-report-tint); }
.al-detail-row td { background:var(--ork-bg-secondary); border-bottom:1px solid var(--rp-border); padding:12px 16px; }
.al-diff-table    { width:100%; border-collapse:collapse; font-size:var(--ork-font-size-sm); }
.al-diff-table th { background:var(--ork-bg-tertiary); padding:5px 8px; text-align:left; font-weight:700; color:var(--ork-text-secondary); }
.al-diff-table td { padding:5px 8px; border-top:1px solid var(--ork-divider); }
.al-diff-field    { font-weight:600; color:var(--ork-text-secondary); width:130px; }
.al-diff-old      { color:#c53030; text-decoration:line-through; max-width:220px; word-break:break-all; }
.al-diff-new      { color:#276749; max-width:220px; word-break:break-all; }
.al-diff-val      { color:var(--ork-text-secondary); max-width:220px; word-break:break-all; }
.al-diff-changed  { background:#fffbeb; }
.al-raw-json      { font-size:var(--ork-font-size-xs); background:var(--ork-bg-dark); color:var(--ork-text-light); padding:8px; border-radius:var(--ork-radius-sm);
                    overflow-x:auto; max-height:200px; white-space:pre-wrap; word-break:break-all; }
.al-note-text     { font-size:var(--ork-font-size-base); line-height:1.6; color:var(--rp-text-body); padding:4px 0; }
.al-pagination    { display:flex; gap:6px; align-items:center; flex-wrap:wrap; margin-top:16px; font-size:var(--ork-font-size-base); }
.al-page-link     { display:inline-flex; align-items:center; justify-content:center; min-width:32px; height:32px;
                    padding:0 8px; border:1px solid var(--rp-border); border-radius:var(--ork-radius-md); color:var(--rp-accent);
                    text-decoration:none; font-size:var(--ork-font-size-base); }
.al-page-link:hover { background:var(--ork-report-tint); }
.al-page-link.al-page-active { background:var(--rp-accent); color:var(--ork-text-on-accent); border-color:var(--rp-accent); font-weight:700; }
.al-page-link.al-page-disabled { color:var(--rp-text-muted); pointer-events:none; }
.al-page-info     { color:var(--ork-text-on-ground); font-size:var(--ork-font-size-sm); margin-left:auto; }
.al-empty         { padding:40px 20px; text-align:center; color:var(--ork-text-on-ground); font-size:var(--ork-font-size-md); }
.al-empty i       { font-size:var(--ork-font-size-6xl); display:block; margin-bottom:10px; opacity:.4; }
.al-entity-note   { font-size:var(--ork-font-size-2xs); color:var(--rp-text-hint); display:block; }

/* dark mode */
html[data-theme="dark"] .al-filter-card  { background:var(--ork-card-bg); border-color:var(--ork-border); }
html[data-theme="dark"] .al-filter-card h3 { color:var(--ork-text-muted); background:transparent; border:none; text-shadow:none; }
html[data-theme="dark"] .al-form-group label { color:var(--ork-text-muted); }
html[data-theme="dark"] .al-form-input   { background:var(--ork-bg); border-color:var(--ork-border); color:var(--ork-text-strong); }
html[data-theme="dark"] .al-table th     { background:var(--ork-bg-tertiary); }
html[data-theme="dark"] .al-table tbody tr:hover { background:var(--ork-bg-tertiary); }
html[data-theme="dark"] .al-detail-row td { background:var(--ork-bg-tertiary); }
html[data-theme="dark"] .al-diff-table th { background:var(--ork-bg-tertiary); color:var(--ork-text-strong); }
html[data-theme="dark"] .al-diff-table td { border-color:var(--ork-border); color:var(--ork-text-strong); }
html[data-theme="dark"] .al-diff-field   { color:var(--ork-text-muted); }
html[data-theme="dark"] .al-diff-val     { color:var(--ork-text-strong); }
html[data-theme="dark"] .al-diff-old     { color:#fc8181; }
html[data-theme="dark"] .al-diff-new     { color:#68d391; }
html[data-theme="dark"] .al-diff-changed  { background:rgba(255,237,153,0.08); }
html[data-theme="dark"] .al-page-link     { border-color:var(--ork-border); color:var(--ork-link-bright); }
html[data-theme="dark"] .al-page-link:hover { background:var(--ork-bg-tertiary); }
html[data-theme="dark"] .al-btn-clear     { border-color:var(--ork-border); color:var(--ork-text-muted); }
html[data-theme="dark"] .al-table         { color:var(--ork-text-strong); }

@media (max-width:800px) {
	.al-layout { flex-direction:column; }
	.al-sidebar { width:100%; }
}
</style>

<div class="rp-root">

	<!-- Header -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-history rp-header-icon"></i>
				<h1 class="rp-header-title">Audit Log</h1>
			</div>
		</div>
	</div>

	<!-- Context strip -->
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>Records all significant changes to players, awards, and attendance. Expand any row to see before/after detail.</span>
	</div>

	<!-- Stats row -->
	<div class="rp-stats-row">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-list-alt"></i></div>
			<div class="rp-stat-number"><?=number_format($_total)?></div>
			<div class="rp-stat-label">Records in Range</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-calendar-alt"></i></div>
			<div class="rp-stat-number" style="font-size:var(--ork-font-size-md)"><?=htmlspecialchars($StartDate)?> – <?=htmlspecialchars($EndDate)?></div>
			<div class="rp-stat-label">Date Range</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-file-alt"></i></div>
			<div class="rp-stat-number"><?=number_format($_pages)?></div>
			<div class="rp-stat-label">Pages</div>
		</div>
	</div>

	<div class="al-layout">

		<!-- Sidebar filters -->
		<div class="al-sidebar">
			<div class="al-filter-card">
				<h3><i class="fas fa-filter" style="margin-right:5px"></i>Filters</h3>
				<form method="get" action="<?=HTTP_UI_REMOTE?>index.php">
				<input type="hidden" name="Route" value="Admin/auditlog">
					<div class="al-form-group">
						<label>Start Date</label>
						<input class="al-form-input" type="date" name="StartDate" value="<?=htmlspecialchars($StartDate)?>">
					</div>
					<div class="al-form-group">
						<label>End Date</label>
						<input class="al-form-input" type="date" name="EndDate" value="<?=htmlspecialchars($EndDate)?>">
					</div>
					<div class="al-form-group">
						<label>Action Type</label>
						<select class="al-form-input" name="MethodCall">
							<option value="">— All —</option>
							<?php foreach ($AuditMethods as $_m): ?>
							<option value="<?=htmlspecialchars($_m)?>" <?=$MethodFilter === $_m ? 'selected' : ''?>>
								<?=htmlspecialchars($_actionLabels[$_m] ?? $_m)?>
							</option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="al-form-group">
						<label>By Whom</label>
						<input class="al-form-input al-player-text" id="alByWhomText" type="text" autocomplete="off"
						       placeholder="Search name or paste ID…"
						       value="<?=htmlspecialchars($_filterPlayerNames[(int)($ByWhomFilter??0)] ?? ((int)$ByWhomFilter ? '#'.(int)$ByWhomFilter : ''))?>">
						<input type="hidden" name="ByWhomId" id="alByWhomId" value="<?=(int)$ByWhomFilter ?: ''?>">
					</div>
					<div class="al-form-group">
						<label>Affected Record</label>
						<select class="al-form-input" name="EntityType" id="alEntityType" style="margin-bottom:6px">
							<?php $_etf = $EntityTypeFilter ?: 'Player'; ?>
							<option value="Player"  <?=$_etf==='Player'  ? 'selected' : ''?>>Player</option>
							<option value="Park"    <?=$_etf==='Park'    ? 'selected' : ''?>>Park</option>
							<option value="Kingdom" <?=$_etf==='Kingdom' ? 'selected' : ''?>>Kingdom</option>
							<option value="Unit"    <?=$_etf==='Unit'    ? 'selected' : ''?>>Unit</option>
						</select>
						<input class="al-form-input al-player-text" id="alEntityText" type="text" autocomplete="off"
						       placeholder="Search name or paste ID…"
						       value="<?=htmlspecialchars($_entityFilterName !== '' ? $_entityFilterName : ((int)$EntityFilter ? '#'.(int)$EntityFilter : ''))?>">
						<input type="hidden" name="EntityId" id="alEntityId" value="<?=(int)$EntityFilter ?: ''?>">
					</div>
					<button type="submit" class="al-btn-run">Run</button>
					<a href="<?=UIR?>Admin/auditlog" class="al-btn-clear" style="display:block;text-align:center;text-decoration:none;margin-top:6px;padding:6px 0;border:1px solid var(--rp-border);border-radius:var(--ork-radius-md);font-size:var(--ork-font-size-sm);color:var(--rp-text-muted);box-sizing:border-box">Clear Filters</a>
				</form>
			</div>
		</div>

		<!-- Main results -->
		<div class="al-main">
			<?php if (!$_has_data): ?>
			<div class="al-empty">
				<i class="fas fa-history"></i>
				No records found for the selected filters.
			</div>
			<?php else: ?>
			<div class="al-table-wrap">
				<table class="al-table" id="al-table">
					<thead>
						<tr>
							<th>Timestamp</th>
							<th>By Whom</th>
							<th>Action</th>
							<th>Target</th>
							<th>Summary</th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ($AuditRows as $_i => $_r):
						if (empty($_r['MethodCall'])) continue;
						$_mc      = $_r['MethodCall'];
						$_label   = $_actionLabels[$_mc] ?? $_mc;
						$_summary = _auditSummary($_mc, $_r['Parameters'], $_r['PriorState'], $_r['PostState'], $_kawardMap, $_parkMap, $_kingdomMap, $_classMap, $_mundaneMap, $_eventMap, $_unitMap);

						// Badge CSS class
						if (strpos($_mc, 'UpdatePlayer') !== false) $_bc = 'al-badge-update';
						elseif (strpos($_mc, 'Award') !== false || strpos($_mc, 'award') !== false) {
							$_bc = (strpos($_mc, 'Remove') !== false || strpos($_mc, 'revoke') !== false || strpos($_mc, 'Delete') !== false) ? 'al-badge-remove' : 'al-badge-award';
						}
						elseif (strpos($_mc, 'Merge') !== false) $_bc = 'al-badge-merge';
						elseif (strpos($_mc, 'Move') !== false)  $_bc = 'al-badge-move';
						elseif (strpos($_mc, 'Suspension') !== false) $_bc = 'al-badge-suspend';
						elseif (strpos($_mc, 'Attendance') !== false) $_bc = 'al-badge-attend';
						else $_bc = 'al-badge-default';

						$_detailId = 'al-detail-' . $_i;
					?>
					<tr>
						<td style="white-space:nowrap;color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)">
							<?=htmlspecialchars(substr($_r['ModifiedAt'], 0, 16))?>
						</td>
						<td style="white-space:nowrap">
							<?php if ($_r['ByWhomId'] > 0): ?>
							<a href="<?=UIR?>Player/profile/<?=(int)$_r['ByWhomId']?>" style="color:var(--rp-accent)">
								<?=htmlspecialchars($_r['ByWhomPersona'] ?? '#' . $_r['ByWhomId'])?>
							</a>
							<?php else: ?>
							<span style="color:var(--rp-text-muted)">—</span>
							<?php endif; ?>
						</td>
						<td>
							<span class="al-action-badge <?=$_bc?>"><?=htmlspecialchars($_label)?></span>
						</td>
						<td>
							<?php
							// For award actions with EntityId=0 (pre-fix records), fall back to mundane_id from post_state
							$_displayEntityId = (int)$_r['EntityId'];
							$_displayEntity   = $_r['Entity'] ?? 'Player';
							if (!$_displayEntityId && in_array($_mc, ['Player::AddAward','Player::GiveAward','Player::RemoveAward','Player::revoke_award','Player::ReactivateAward','Player::UpdateAward','Player::ReconcileAward'])) {
								$_awardState = @json_decode($_r['PostState'], true) ?: (@json_decode($_r['PriorState'], true) ?: []);
								if (!empty($_awardState['mundane_id'])) $_displayEntityId = (int)$_awardState['mundane_id'];
							}
							// Pick the right profile URL + name map based on the audit row's entity type.
							switch ($_displayEntity) {
								case 'Park':    $_eMap = $_parkMap;    $_eUrl = UIR . 'Park/profile/';    break;
								case 'Kingdom': $_eMap = $_kingdomMap; $_eUrl = UIR . 'Kingdom/profile/'; break;
								case 'Event':   $_eMap = $_eventMap;   $_eUrl = UIR . 'Event/view/';      break;
								case 'Unit':    $_eMap = $_unitMap;    $_eUrl = UIR . 'Unit/index/';       break;
								default:        $_eMap = $_mundaneMap; $_eUrl = UIR . 'Player/profile/';  break;
							}
							if ($_displayEntityId > 0):
								$_eName = $_eMap[$_displayEntityId] ?? null; ?>
							<a href="<?=$_eUrl?><?=$_displayEntityId?>" style="color:var(--rp-accent)">
								<?= $_eName ? htmlspecialchars($_eName) : '#' . $_displayEntityId ?>
							</a>
							<?php else: ?>
							<span style="color:var(--rp-text-muted)">—</span>
							<?php endif; ?>
						</td>
						<td style="font-size:var(--ork-font-size-sm);color:var(--rp-text-body)">
							<?=$_summary?>
						</td>
						<td>
							<button class="al-expand-btn" onclick="alToggle('<?=$_detailId?>', this)" title="Expand detail">
								<i class="fas fa-chevron-down"></i>
							</button>
						</td>
					</tr>
					<tr id="<?=$_detailId?>" style="display:none">
						<td colspan="6">
							<?=_auditDetail($_mc, $_r['Parameters'], $_r['PriorState'], $_r['PostState'], $_parkMap, $_kingdomMap, $_mundaneMap, $_eventMap, $_kawardMap, $_classMap, $_unitMap)?>
							<div style="margin-top:8px;font-size:var(--ork-font-size-xs);color:var(--rp-text-hint)">
								audit id: <?=(int)$_r['Id']?>
							</div>
						</td>
					</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<!-- Pagination -->
			<div class="al-pagination">
				<?php
				$_showPages = [];
				for ($i = 1; $i <= $_pages; $i++) {
					if ($i === 1 || $i === $_pages || abs($i - $_page) <= 2)
						$_showPages[] = $i;
				}
				$_prev = null;
				foreach ($_showPages as $_pg):
					if ($_prev !== null && $_pg - $_prev > 1): ?>
					<span style="color:var(--ork-text-on-ground)">…</span>
					<?php endif;
					$_pUrl = _auditPageUrl($_pg, $StartDate, $EndDate, $MethodFilter, $ByWhomFilter, $EntityFilter, $EntityTypeFilter ?? '');
				?>
				<a href="<?=$_pUrl?>" class="al-page-link <?=$_pg === $_page ? 'al-page-active' : ''?>"><?=$_pg?></a>
				<?php $_prev = $_pg; endforeach; ?>
				<span class="al-page-info">
					Page <?=$_page?> of <?=$_pages?> &mdash; <?=number_format($_total)?> total records
				</span>
			</div>
			<?php endif; ?>
		</div>
	</div>

</div>

<script>
function alToggle(id, btn) {
	var row = document.getElementById(id);
	if (!row) return;
	var open = row.style.display !== 'none';
	row.style.display = open ? 'none' : 'table-row';
	btn.querySelector('i').className = open ? 'fas fa-chevron-down' : 'fas fa-chevron-up';
}

// Scope-aware autocomplete: same input box drives different search endpoints
// based on a sibling <select> (or the implicit 'Player' default when no select
// is associated). Each scope contributes (source endpoint, item formatter, id picker).
var AL_SCOPES = {
	Player: {
		source: function(term, cb) {
			$.getJSON('../orkservice/Search/SearchService.php', {
				Action: 'Search/Player', type: 'all', search: term, limit: 8, IncludeLegend: 1
			}, function(data) {
				cb($.map(data || [], function(v) {
					return { label: v.Persona + ' (' + v.KAbbr + ':' + v.PAbbr + ')' + (v.Legend ? ' - Legend' : ''), value: v.MundaneId, display: v.Persona };
				}));
			});
		}
	},
	Park: {
		source: function(term, cb) {
			$.getJSON('../orkservice/Search/SearchService.php', {
				Action: 'Search/Park', name: term, limit: 8
			}, function(data) {
				cb($.map(data || [], function(v) {
					return { label: v.Name + (v.KingdomName ? ' — ' + v.KingdomName : ''), value: v.ParkId, display: v.Name };
				}));
			});
		}
	},
	Kingdom: {
		source: function(term, cb) {
			$.getJSON('../orkservice/Search/SearchService.php', {
				Action: 'Search/Kingdom', name: term, limit: 8
			}, function(data) {
				cb($.map(data || [], function(v) {
					return { label: v.Name, value: v.KingdomId, display: v.Name };
				}));
			});
		}
	},
	Event: {
		source: function(term, cb) {
			// multi=1 returns one row per past occurrence (calendar detail) so the
			// user can see when each instance ran. Filtering still keys on EventId,
			// so picking any occurrence of the same event filters the same rows —
			// but having the date in the label is the disambiguation cue.
			$.getJSON('../orkservice/Search/SearchService.php', {
				Action: 'Search/Event', name: term, limit: 8, multi: 1
			}, function(data) {
				var monthNames = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
				cb($.map(data || [], function(v) {
					var ctx = v.ParkName || v.KingdomName || '';
					var when = '';
					if (v.NextDate) {
						var m = String(v.NextDate).match(/^(\d{4})-(\d{2})/);
						if (m) when = monthNames[parseInt(m[2], 10) - 1] + ' ' + m[1];
					}
					var label = v.Name + (when ? ' (' + when + ')' : '') + (ctx ? ' — ' + ctx : '');
					return { label: label, value: v.EventId, display: v.Name + (when ? ' (' + when + ')' : '') };
				}));
			});
		}
	},
	Unit: {
		source: function(term, cb) {
			$.getJSON('../orkservice/Search/SearchService.php', {
				Action: 'Search/Unit', name: term, limit: 8
			}, function(data) {
				cb($.map(data || [], function(v) {
					return { label: v.Name, value: v.UnitId, display: v.Name };
				}));
			});
		}
	}
};

function alInitPicker(textId, hiddenId, scopeFn) {
	var $txt = $('#' + textId), $hid = $('#' + hiddenId);
	scopeFn = scopeFn || function() { return 'Player'; };

	$txt.autocomplete({
		source: function(req, resp) {
			var spec = AL_SCOPES[scopeFn()] || AL_SCOPES.Player;
			if (!spec.source) { resp([]); return; }
			spec.source(req.term, function(items) { resp(items); });
		},
		minLength: 2,
		focus: function(e, ui) { return false; },
		select: function(e, ui) { $txt.val(ui.item.display); $hid.val(ui.item.value); return false; }
	});

	// Reconcile hidden ID from text: numeric → copy in, blank → clear.
	// 'input' covers typing, paste, cut, undo — fires after the value is settled,
	// so we don't need the historical setTimeout(100) hack.
	function reconcile() {
		var v = $txt.val().trim();
		if (v === '') { $hid.val(''); return; }
		if (/^\d+$/.test(v) && parseInt(v) > 0) $hid.val(parseInt(v));
	}
	$txt.on('input', reconcile);
	// Run once on init so a pasted value that's already in the field at page
	// load (browser autofill, back-button restore) populates the hidden ID.
	reconcile();
}

$(function() {
	// "By Whom" is always a player (who performed the audited action).
	alInitPicker('alByWhomText', 'alByWhomId');
	// "Affected Record" picks scope from the EntityType select sibling.
	alInitPicker('alEntityText', 'alEntityId', function() { return $('#alEntityType').val() || 'Player'; });
	// When scope changes, clear the text + hidden so we don't carry a stale ID across scopes.
	$('#alEntityType').on('change', function() {
		$('#alEntityText').val('').autocomplete('close');
		$('#alEntityId').val('');
	});
	// Submit safety net: if the user pastes an ID and hits Enter before
	// the input handler has had a chance to fire, copy the numeric text
	// into the hidden ID inputs before the form submits.
	$('#alByWhomText').closest('form').on('submit', function() {
		$('#alByWhomText, #alEntityText').each(function() {
			var $t = $(this);
			var $h = $('#' + $t.attr('id').replace('Text', 'Id'));
			var v = $t.val().trim();
			if (/^\d+$/.test(v) && parseInt(v) > 0 && !$h.val()) $h.val(parseInt(v));
		});
	});
});
</script>
