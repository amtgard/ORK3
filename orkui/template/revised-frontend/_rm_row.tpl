<?php
include_once __DIR__ . '/_monarchy_only_badge.tpl';
        $gMid    = (int)$group['MundaneId'];
        $gKaid   = (int)$group['KingdomAwardId'];
        $gRank   = (int)$group['Rank'];
        // Authoritative flag from Report (Award::effectiveIsLadder), NOT `Rank > 0`.
        // The old test was circular: a ladder rec saved before its award was
        // recognised has no rank, so it read as non-ladder, so the rank picker was
        // hidden, so the rank could never be set. Fall back to the rank only when
        // the flag is absent (an older cached payload).
        $isLad   = array_key_exists('IsLadder', $group) ? !empty($group['IsLadder']) : ($gRank > 0);
        // Eligibility from the authoritative AlreadyHas flag — CurrentRank is null
        // for every not-yet-earned rec, so the old $cur comparison never yielded 'below'.
        $elig    = !$isLad ? 'nonladder' : (!empty($group['AlreadyHas']) ? 'ator' : 'below');
        $snoozed = !empty($group['IsSnoozed']) ? 1 : 0;
        // A cluster is dismissed only when every member recommendation is; live
        // clusters never carry this even with the Show-dismissed filter on.
        $dismissed = !empty($group['IsDismissed']) ? 1 : 0;
        // A closed cluster is either granted (the award was given) or dismissed.
        // Granted rows are history, not a mistake to undo: no Restore, no selection.
        $granted   = $dismissed && !empty($group['IsGranted']) ? 1 : 0;
        $pid     = (int)$group['ParkId'];
        $abbrev  = $Parks[$pid]['Abbrev'] ?? '';
        $memberIds = $group['MemberRecIds'];
        $memberCount = count($memberIds);
        $support = (int)$group['SupportCount'];
        // Court membership = union of any member's courts (CourtMap is keyed by rec id).
        $gcourts = [];
        foreach ($memberIds as $mid2) { foreach (($CourtMap[$mid2] ?? []) as $c) { $gcourts[$c['CourtAwardId']] = $c; } }
        $gcourts = array_values($gcourts);
        $courtJson = htmlspecialchars(json_encode($gcourts), ENT_QUOTES);
        // Member detail (recommender + reason + that member's seconds) for the expand.
        $membersFull = array_map(function ($m) {
            return [
                'By'      => $m['RecommendedByName'] ?? (!empty($m['IsAnonymous']) ? 'Anonymous' : ''),
                // Giver id: the bulk bar lets an Edit-only officer dismiss a
                // cluster only when every filing in it is their own.
                'ById'    => (int)($m['RecommendedById'] ?? 0),
                'Date'    => rmNiceDate($m['DateRecommended'] ?? ''),
                'Reason'  => $m['Reason'] ?? '',
                'MonarchyOnlyLevel' => (int)($m['MonarchyOnlyLevel'] ?? 0),
                'Seconds' => array_map(function ($s) {
                    return ['Name' => $s['SupporterName'] ?? '', 'Notes' => $s['Notes'] ?? ''];
                }, $m['Seconds'] ?? []),
            ];
        }, $group['Members']);
        $membersFullJson = htmlspecialchars(json_encode($membersFull), ENT_QUOTES);
        // Closing a rec (grant, dismiss, restore) needs CREATE on the recipient's
        // park; the screen itself opens at EDIT. Lock those buttons for a viewer
        // without it, with the reason as the tip, instead of letting the lib
        // refuse each click. Dismiss stays open on a cluster the viewer filed
        // entirely themselves (the lib's giver exception).
        $rmViewer  = (int)($Uid ?? 0);
        $rmOwn     = $rmViewer > 0 && $membersFull !== [] && count(array_filter($membersFull, function ($m) use ($rmViewer) {
            return (int)$m['ById'] !== $rmViewer;
        })) === 0;
        $rmCanClose    = !empty($CanCloseRecs);
        $rmLockTip     = 'Needs Monarch, Regent or Prime Minister rights';
        $rmLockClose   = !$rmCanClose;             // grant, restore
        $rmLockDismiss = !$rmCanClose && !$rmOwn;  // dismiss keeps the giver exception
        $rmLockAttrs   = ' rm-act-locked" aria-disabled="true';
        // Group action payload (grant keys on recipient/award/rank; RepRecId for Add-to-Court).
        $gpayload = htmlspecialchars(json_encode([
            'MundaneId'      => $gMid,
            'KingdomAwardId' => $gKaid,
            'Rank'           => $gRank,
            'Persona'        => $group['Persona'] ?? '',
            'AwardName'      => $group['AwardName'] ?? '',
            'HeldRank'       => (int)($group['HeldRank'] ?? 0),
            'RepRecId'       => (int)$group['RepRecId'],
            // Retirement is a property of the recipient; the Grant and Add-to-Court
            // modals read this payload, so the flag has to reach them too.
            'IsRetired'      => !empty($group['IsRetired']),
            // A Legend is also inactive, but the modals word it differently (a posthumous honor).
            'IsLegend'       => !empty($group['IsLegend']),
            // The Grant modal gates its rank pills on this. It must be the real
            // ladder flag, not Rank > 0 -- see $isLad above.
            'IsLadder'       => $isLad,
            // No 'Reason' here: it is already carried in data-membersfull and the
            // client reads it from there at click time (one copy per row, not two).
        ]), ENT_QUOTES);
        $membersJson = htmlspecialchars(json_encode($memberIds), ENT_QUOTES);
        // Accessible name fragment for this row's controls. A bare glyph button or
        // an unlabelled checkbox announces as "button ▸" / "checkbox" 362 times over;
        // recipient + honor is the only thing that tells one row from the next.
        // Built by joining non-empty parts, NOT by trimming a pre-joined string: trim()'s
        // charlist is BYTES, and the em-dash is E2 80 94. A persona starting with any
        // U+2000-U+2FFF character (★, ⚔, ➤ …) would lose its E2 lead byte, leaving invalid
        // UTF-8 that htmlspecialchars() then returns as '' — a silently nameless control,
        // on exactly the rows with the most distinctive names.
        $rowParts    = array_filter([trim((string)($group['Persona'] ?? '')), trim((string)($group['AwardName'] ?? ''))], 'strlen');
        $rowLabelEsc = htmlspecialchars(implode(' — ', $rowParts), ENT_QUOTES);
        // Per-viewer action flags from Controller_Recommendations::rmCapabilities(),
        // each matching its server gate. Missing = not allowed: never offer a button
        // the server would refuse.
        $rmCan = isset($RmCan) && is_array($RmCan) ? $RmCan : [];
        $canGrant  = !empty($rmCan['Grant']);
        $canCourt  = !empty($rmCan['Court']);
        $canSnooze = !empty($rmCan['Snooze']);
        $canPass   = !empty($rmCan['PassLocal']) && ($Context ?? '') === 'kingdom';
        $moAll     = !empty($group['MonarchyOnlyAll']);
        // Unhide is refused below the rec's STORED level (a kingdom-hidden rec passed
        // down to a park still needs a kingdom officer), so offer the toggle only when
        // hiding, or when the viewer's level reaches it.
        $canMo     = !empty($rmCan['MonarchyOnly']) && (!$moAll
            || (int)($rmCan['MonarchyOnlyViewerLevel'] ?? 0) >= max(1, (int)($group['MonarchyOnlyUnhideLevel'] ?? 0)));
        // A giver may always dismiss a cluster that is entirely their own filing.
        $canDis    = !empty($rmCan['Dismiss']) || $rmOwn;
        $canRest   = !empty($rmCan['Restore']);
        // The mobile overflow ("More") only folds Snooze / Pass down / Dismiss.
        $hasMore   = $canSnooze || $canPass || $canDis;
    ?>
      <tr class="rm-row" data-rec-cluster="<?= (int)$group['MundaneId'] ?>:<?= (int)$group['KingdomAwardId'] ?>:<?= (int)$group['Rank'] ?>" data-snoozed="<?= $snoozed ?>" data-dismissed="<?= $dismissed ?>" data-granted="<?= $granted ?>"
          data-passlocal="<?= !empty($group['PassedToLocal']) ? 1 : 0 ?>"
          data-monarchy="<?= (int)($group['MonarchyOnlyLevel'] ?? 0) ?>" data-monarchyall="<?= !empty($group['MonarchyOnlyAll']) ? 1 : 0 ?>"
          data-courts='<?= $courtJson ?>'
          data-rec='<?= $gpayload ?>'
          data-members='<?= $membersJson ?>'
          data-membersfull='<?= $membersFullJson ?>'>
        <td class="rm-col-sel"><?php if ($granted) { ?><label data-tip="Granted &mdash; nothing to act on"><input type="checkbox" class="rm-rowsel" disabled aria-label="<?= $rowLabelEsc ?> was granted"></label><?php } else { ?><label><input type="checkbox" class="rm-rowsel" aria-label="Select <?= $rowLabelEsc ?>"></label><?php } ?></td>
        <td class="rm-col-recip">
          <a href="<?= UIR ?>Player/profile/<?= $gMid ?>"><?= htmlspecialchars($group['Persona'] ?? '') ?></a>
        </td>
        <td class="rm-col-park">
          <?php if ($abbrev) { ?><a class="rm-park" href="<?= UIR ?>Park/profile/<?= $pid ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($abbrev) ?></a><?php } else { ?><span class="rm-empty">&mdash;</span><?php } ?>
        </td>
        <td class="rm-col-award">
          <?= htmlspecialchars($group['AwardName'] ?? '') ?>
          <?php if (!empty($group['AlreadyHas'])) {
                    /* "covered by master" is NOT "already has": the recipient was never
                       given this order -- a Master peerage supersedes it. The generic
                       wording reads as "granted, nothing to do", which is the wrong call
                       when triaging a long queue. The Court Planner's picker already
                       separates the two; this keeps the screens consistent. */
                    $rmCovered = !empty($group['CoveredByMaster']); ?>
            <span class="rm-badge <?= $rmCovered ? 'rm-badge-master' : 'rm-badge-has' ?>" data-tip="<?= $rmCovered ? 'Covered by a Master peerage &mdash; the recipient was not granted this order.' : 'The recipient already holds this award.' ?>"><?= $rmCovered ? 'covered by master' : 'already has' ?></span>
          <?php } ?>
          <?php if (!empty($group['PassedToLocal'])) { ?><span class="rm-badge rm-badge-passlocal" data-tip="Passed to the local park to award."><i class="fas fa-arrow-down"></i> passed to local</span><?php } ?>
          <?= ork_monarchy_only_badge((int)($group['MonarchyOnlyLevel'] ?? 0)) ?>
          <?php if ($elig === 'below') { ?><span class="rm-badge rm-badge-below">below rec.</span><?php } ?>
          <?php if (!empty($group['IsLegend'])) { ?><span class="legend-pill" data-tip="This recipient is a Legend of Amtgard. An honor granted now would be posthumous &mdash; just confirm before granting or staging it on a live court.">Legend</span><?php } elseif (!empty($group['IsRetired'])) { ?><span class="rm-badge rm-badge-retired" data-tip="This recipient is retired or deceased in the ORK. Memorial honors are legitimate &mdash; just confirm before granting or staging this on a live court.">retired</span><?php } ?>
          <?php if ($dismissed) {
              // Keep the badge the size of its siblings and put the provenance in the
              // tooltip — who closed it and when is detail, not a label.
              $dBy  = trim((string)($group['DismissedByPersona'] ?? ''));
              $dAt  = rmNiceDate($group['DismissedAt'] ?? '');
              $dWho = $dBy !== '' ? ' by ' . $dBy : '';
              $dWhen = $dAt !== '' ? ' on ' . $dAt : '';
              $dTip = $granted
                  ? 'Granted' . $dWho . $dWhen . '. The award was given, so this recommendation is closed. To undo a grant, revoke or delete the award on the player\'s profile.'
                  : 'Dismissed' . $dWho . $dWhen . '. Dismissed recommendations are kept, not deleted — Restore returns this to the pending list.';
          ?><span class="rm-badge <?= $granted ? 'rm-badge-granted' : 'rm-badge-dismissed' ?>" data-tip="<?= htmlspecialchars($dTip) ?>"><?= $granted ? 'Granted' : 'Dismissed' ?></span><?php } ?>
        </td>
        <td class="rm-col-rank">
          <?php if (!empty($group['IsMaster'])) { ?><span class="ladder-rank ladder-rank-master" data-tip="Master award">M</span><?php } elseif ($isLad) { ?><span class="ladder-rank" data-lvl="<?= min($gRank, 10) ?>"><?= $gRank ?></span><?php } else { ?><span class="rm-rank rm-nonladder">non-ladder</span><?php } ?>
        </td>
        <td class="rm-col-rec">
          <span class="rm-date"><?= htmlspecialchars(rmNiceDate($group['OldestDate'] ?? '')) ?></span>
          <span class="rm-age"><?= (int)$group['OldestAgeDays'] ?>d</span>
          <?php if ($memberCount > 1) { ?><span class="rm-by"><?= $memberCount ?> recommenders</span><?php } else { ?><span class="rm-by"><?= htmlspecialchars($membersFull[0]['By'] ?? '') ?></span><?php } ?>
        </td>
        <td class="rm-col-reason">
          <?php $r0 = trim($membersFull[0]['Reason'] ?? ''); if ($r0 === '') { ?>
            <span class="rm-empty">&mdash;</span>
          <?php } else { ?>
            <span class="rm-reason-trunc"><?= htmlspecialchars($r0) ?></span>
            <button type="button" class="rm-expand-members" data-tip="Show all recommendations" aria-label="Show all recommendations for <?= $rowLabelEsc ?>">&#9656;</button>
          <?php } ?>
        </td>
        <td class="rm-col-supp">
          <?php if ($support > 0) { ?>
            <button type="button" class="rm-supp-chip rm-expand-members" data-tip="Show supporters" aria-label="Show <?= $support ?> supporter<?= $support === 1 ? '' : 's' ?> for <?= $rowLabelEsc ?>">+<?= $support ?> &#9656;</button>
          <?php } else { ?><span class="rm-empty">0</span><?php } ?>
        </td>
        <td class="rm-col-court">
          <?php if (count($gcourts)) { $c0 = $gcourts[0];
                // Scroll/regalia progress of the first court's line (not on a finalized
                // court, and not when the line needs neither).
                $trk = rmCourtTracking($c0, $TrackingDefs ?? []); ?>
            <a class="rm-courtbadge" href="<?= UIR ?>Court/detail/<?= (int)$c0['CourtId'] ?>"<?php if ($trk) { ?> data-tip="<?= htmlspecialchars($trk['tip']) ?>"<?php } ?>><?php if ($trk) { ?><span class="rm-trk-dot rm-trk-<?= $trk['state'] ?>" role="img" aria-label="<?= htmlspecialchars(str_replace(' · ', ', ', $trk['tip'])) ?>"></span><?php } ?><?= htmlspecialchars($c0['Name']) ?><?php if (count($gcourts) > 1) { ?> <span class="rm-courtmore">+<?= count($gcourts) - 1 ?></span><?php } ?></a>
          <?php } else { ?><span class="rm-empty">&mdash;</span><?php } ?>
        </td>
        <td class="rm-col-act">
          <?php if ($granted) {
              // Granted is history, but not a dead end: the recipient's profile, the
              // award it was granted as (Award Info modal) and, where this viewer may
              // print it (Model_Scrollery::printable_awards_ids), its scroll.
              $gAwId = (int)($group['GrantedAwardsId'] ?? 0); ?>
          <a class="rm-act rm-act-link" href="<?= UIR ?>Player/profile/<?= $gMid ?>" data-tip="Open the recipient's profile &mdash; to undo a grant, revoke or delete the award there" aria-label="Open the profile of <?= $rowLabelEsc ?>"><i class="fas fa-user" aria-hidden="true"></i></a>
          <?php if ($gAwId > 0) { ?>
          <button type="button" class="rm-act pn-award-info-btn" data-awards-id="<?= $gAwId ?>" data-award-name="<?= htmlspecialchars($group['AwardName'] ?? '', ENT_QUOTES) ?>" data-tip="Award details" aria-label="Award details for <?= $rowLabelEsc ?>"><i class="fas fa-info-circle" aria-hidden="true"></i></button>
          <?php if (!empty($GrantedPrintable[$gAwId])) { ?>
          <a class="rm-act rm-act-link" href="<?= UIR ?>Scrollery/render&amp;awards=<?= $gAwId ?>" target="_blank" rel="noopener" data-tip="View scroll" aria-label="View scroll for <?= $rowLabelEsc ?>"><i class="fas fa-eye" aria-hidden="true"></i></a>
          <a class="rm-act rm-act-link" href="<?= UIR ?>Scrollery/render&amp;awards=<?= $gAwId ?>&amp;print=1" target="_blank" rel="noopener" data-tip="Print scroll" aria-label="Print scroll for <?= $rowLabelEsc ?>"><i class="fas fa-print" aria-hidden="true"></i></a>
          <?php } } ?>
          <?php } elseif ($dismissed) { ?>
          <?php if ($canRest) { ?><button type="button" class="rm-act rm-act-undelete" data-tip="Restore &mdash; return this recommendation to the pending list" aria-label="Restore recommendation"><i class="fas fa-undo"></i></button><?php } else { ?><span class="rm-empty">&mdash;</span><?php } ?>
          <?php } elseif (!($canGrant || $canCourt || $canSnooze || $canPass || $canMo || $canDis)) { ?>
          <span class="rm-empty">&mdash;</span>
          <?php } else { ?>
          <?php if ($canGrant) { ?><button type="button" class="rm-act rm-act-grant"  data-tip="Grant now" aria-label="Grant this award now">&#9889;</button><?php } ?>
          <?php if ($canCourt) { ?><button type="button" class="rm-act rm-act-court"  data-tip="Add to court" aria-label="Add to a court plan">&#65291;</button><?php } ?>
          <?php if ($canSnooze) { ?><button type="button" class="rm-act rm-act-snooze" aria-label="<?= $snoozed ? 'Unsnooze this recommendation' : 'Snooze until the next monarchy' ?>"><span class="rm-snooze-ico" aria-hidden="true"><?= $snoozed ? '&#128276;' : '&#128164;' ?></span><span class="rm-snooze-tip" aria-hidden="true"><?php if ($snoozed) { ?><strong>Unsnooze</strong>Restore this recommendation to the active list.<?php } else { ?><strong>Snooze to Next Monarchy</strong>Temporarily dismiss this recommendation until either the Monarch or Regent officer at this level changes.<?php } ?></span></button><?php } ?>
          <?php if ($canPass) { ?><button type="button" class="rm-act rm-act-passlocal<?= !empty($group['PassedToLocal']) ? ' rm-act-active' : '' ?>" aria-label="<?= !empty($group['PassedToLocal']) ? 'Remove the pass to the local park' : 'Pass to the local park' ?>"><i class="fas fa-arrow-down" aria-hidden="true"></i><span class="rm-passlocal-tip" aria-hidden="true"><strong>Send to Local Park</strong>For recommendations at a higher level than the park can provide, you are granting authority for that park to award at this level.</span></button><?php } ?>
          <?php if ($canMo) { ?>
          <button type="button" class="rm-act rm-act-monarchy<?= $moAll ? ' rm-act-active' : '' ?>" data-tip="<?= $moAll ? 'Make visible &mdash; remove Monarchy Only' : 'Monarchy Only &mdash; hide from everyone but officers' ?>" aria-label="<?= $moAll ? 'Remove Monarchy Only' : 'Mark Monarchy Only' ?>"><i class="fas <?= $moAll ? 'fa-eye' : 'fa-eye-slash' ?>" aria-hidden="true"></i></button>
          <?php } ?>
          <?php if ($canDis) { ?><button type="button" class="rm-act rm-act-dismiss" aria-label="Dismiss recommendation" data-tip="Already given out previously? No plans to award this? You can dismiss this rec.">&#10005;</button><?php } ?>
          <?php if ($hasMore) { ?><button type="button" class="rm-act rm-act-more" data-tip="More actions" aria-label="More actions" aria-expanded="false">&hellip;</button>
          <div class="rm-act-help" hidden>
            <?php if ($canSnooze) { ?><strong>Snooze</strong> sets this aside until the Monarch or Regent changes. <?php } ?>
            <?php if ($canPass) { ?><strong>Pass down</strong> grants the local park authority to award at this level. <?php } ?>
            <?php if ($canMo) { ?><strong>Monarchy Only</strong> hides it from everyone but officers. <?php } ?>
            <?php if ($canDis) { ?><strong>Dismiss</strong> removes it from the pending list.<?php } ?>
          </div><?php } ?>
          <?php } ?>
        </td>
      </tr>
