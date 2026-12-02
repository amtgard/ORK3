<?php

/**
 * Player award writes for API v2 (orkservice/Api/src/V2/Resources/PlayerAwardsWriteResource.php, task W-03). The
 * orchestration the website keeps in controllers (PlayerAjax::grantaward and the Recommendations Manager's second
 * client POST) lives here so it is not in the transport tier, and every call into a legacy method that does not answer
 * the standard flat status goes through a wrapper that does (P3-06).
 *
 * Results are the standard FLAT shape: ['Status' => 0|3|4|5|-1, 'Error' => ..., 'Detail' => ...]; a 422 can name the
 * offending input in 'Field' (the API property name, e.g. 'kingdom_award_id'). Success carries extra keys per method.
 *
 * New SQL: bound parameters or (int) casts only (gate 5); public methods have an underscore in their name.
 */
class ApiDataAwards extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * One award row in the shape of ApiDataPlayerRecords::awards_page (PlayerAwardMapping::mapAward reads it), whoever
     * holds it now, plus `mundane_id`, `stripped_from` and `revoked`. Read through a bound query, never a cached getter
     * (P3-14), so a write's read-back sees the write. Null when the row does not exist.
     */
    public function award_row(int $awards_id): ?array
    {
        if ($awards_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->aid = $awards_id;
        $rs = $this->db->DataSet(
            'SELECT aw.awards_id, aw.mundane_id, aw.stripped_from, aw.revoked, aw.kingdomaward_id, aw.rank, aw.date, aw.given_by_id,'
            . ' aw.by_whom_id, aw.note, aw.custom_name, aw.at_park_id, aw.at_kingdom_id,'
            . ' CASE WHEN ' . \ApiDataEvents::PUBLISHED . ' THEN aw.at_event_id ELSE 0 END AS at_event_id,'
            . ' COALESCE(ka.award_id, NULLIF(aw.award_id, 0)) AS award_id,'
            . ' COALESCE(NULLIF(aw.custom_name, \'\'), ka.name, a.name) AS display_name,'
            . ' GREATEST(IFNULL(a.is_title, 0), IFNULL(ka.is_title, 0), IFNULL(alias.is_title, 0)) AS is_title,'
            . ' COALESCE(alias.title_class, a.title_class, ka.title_class) AS title_class,'
            . ' COALESCE(alias.peerage, a.peerage) AS peerage, COALESCE(alias.officer_role, a.officer_role) AS officer_role,'
            . ' COALESCE(alias.is_ladder, a.is_ladder, 0) AS is_ladder,'
            . ' p.name AS park_name, k.name AS kingdom_name, CASE WHEN ' . \ApiDataEvents::PUBLISHED . ' THEN e.name ELSE NULL END AS event_name,'
            . ' gm.persona AS given_by, bm.persona AS entered_by'
            . ' FROM ' . DB_PREFIX . 'awards aw'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = aw.kingdomaward_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = aw.alias_award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = aw.at_park_id AND aw.at_park_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = aw.at_kingdom_id AND aw.at_kingdom_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = aw.at_event_id AND aw.at_event_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane gm ON gm.mundane_id = aw.given_by_id AND aw.given_by_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane bm ON bm.mundane_id = aw.by_whom_id AND aw.by_whom_id > 0'
            . ' WHERE aw.awards_id = :aid'
        );
        $this->assertOk($rs, 'award_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $row = $rs->CurrentFieldSet();
        if (in_array((int)$row['kingdomaward_id'], array_map('intval', \Award::pseudoLadderKingdomAwardIds()), true)) {
            $row['is_ladder'] = 1; // a kingdom-original ladder has no catalogue row to say so (as awards_page)
        }
        return $row;
    }

    /**
     * Grant an award, and when it is given from a recommendation, run the whole website sequence server-side in this
     * one call (P3-26 b), inside one transaction:
     *
     *   0. checks: the kingdom award exists and belongs to the recipient's kingdom family (their kingdom's root and its
     *      principalities), the giver exists, the location exists (a park's kingdom is derived from the park); with a
     *      recommendation, it is about this recipient, the actor may see it, and it is still live: its row is locked
     *      FOR UPDATE, so two concurrent grants from one recommendation serialise and the second answers 409 instead
     *      of writing a second permanent award;
     *   1. the advisory ledger duplicate probe (PlayerAjax::ledgerDuplicateAwardDate's predicate): never refuses, it
     *      is reported as `DuplicateDate`;
     *   2. the note gate (RecommendationVisibility::publishable_text_for_rec, the website's publishable_award_note);
     *   3. the grant: Player::AddAward, whose result is FLAT and whose new id is `AwardId`;
     *   4. Court::reconcileGrantForRecommendation with the actor and `court_action` (leave|remove);
     *   5. Player::ResolveRecommendationCluster for the recommendation's own (recipient, kingdom award, rank), which the
     *      website leaves to a second client POST.
     *
     * Step 4 and 5 failures do not undo the grant (the money write is what the officer asked for) but are reported, not
     * swallowed: `CourtWarning`, `ClusterWarning` (also set when live recommendations of the cluster remain, e.g. ones
     * the actor may not see). Any refusal up to and including step 3 rolls the transaction back.
     *
     * @param array{recipient_id:int,kingdom_award_id:int,rank:int,date:string,given_by_id:int,note:string,park_id:int,
     *              kingdom_id:int,event_id:int,recommendation_id:int,court_action:string} $grant validated input
     * @return array flat status; on success also AwardId, DuplicateDate (?string), NoteWithheld (bool), CourtLines (int),
     *               CourtWarning (?string), ClusterResolved (int), ClusterWarning (?string)
     */
    public function grant_with_reconciliation(array $grant, int $actor_id, string $token): array
    {
        $recipient = (int)($grant['recipient_id'] ?? 0);
        $kaId = (int)($grant['kingdom_award_id'] ?? 0);
        $rank = max(0, (int)($grant['rank'] ?? 0));
        $date = (string)($grant['date'] ?? '');
        $givenBy = (int)($grant['given_by_id'] ?? 0);
        $note = (string)($grant['note'] ?? '');
        $parkId = (int)($grant['park_id'] ?? 0);
        $kingdomId = (int)($grant['kingdom_id'] ?? 0);
        $eventId = (int)($grant['event_id'] ?? 0);
        $recId = (int)($grant['recommendation_id'] ?? 0);
        $courtAction = ($grant['court_action'] ?? 'leave') === 'remove' ? 'remove' : 'leave';

        $award = $this->kingdom_award_for($recipient, $kaId);
        if ($award === null) {
            return self::invalid('kingdom_award_id', 'No such award.');
        }
        if (!$award['in_family']) {
            return self::invalid('kingdom_award_id', 'That award does not belong to the recipient\'s kingdom.');
        }
        if (!$this->player_exists($givenBy)) {
            return self::invalid('given_by_id', 'No such player.');
        }
        if ($parkId > 0) {
            $kingdomId = $this->park_kingdom($parkId);
            if ($kingdomId <= 0) {
                return self::invalid('park_id', 'No such park.');
            }
        } elseif ($kingdomId > 0 && !$this->kingdom_exists($kingdomId)) {
            return self::invalid('kingdom_id', 'No such kingdom.');
        }
        if ($eventId > 0 && !$this->event_exists($eventId)) {
            return self::invalid('event_id', 'No such event.');
        }

        $this->db->BeginTrans();
        try {
            $rec = null;
            if ($recId > 0) {
                $rec = $this->lock_recommendation($recId);
                $visible = $rec !== null && (int)$rec['mundane_id'] === $recipient
                    && Ork3::$Lib->recommendationvisibility->canSeeRecId($actor_id, $recId);
                if (!$visible) {
                    $this->db->RollbackTrans();
                    return self::invalid('recommendation_id', 'No such recommendation for this player.');
                }
                if ((int)$rec['deleted_by'] > 0) {
                    $this->db->RollbackTrans();
                    return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'That recommendation has already been granted or dismissed.'];
                }
            }

            // 1. Advisory duplicate probe, read BEFORE the write (afterwards the new row would match itself). A custom
            //    award (neither ladder nor title) is legitimately repeatable and never flagged.
            $duplicate = ($award['is_ladder'] || $award['is_title']) && $this->ledger_has($recipient, $kaId, $rank, $date) ? $date : null;

            // 2. A Monarchy Only recommendation's reason is never a public note.
            $noteWithheld = false;
            if ($recId > 0 && trim($note) !== '') {
                $gated = Ork3::$Lib->recommendationvisibility->publishable_text_for_rec($note, $recId, $recipient);
                $noteWithheld = $gated !== $note;
                $note = $gated;
            }

            // 3. The grant. AddAward's result is FLAT: Status is an int, the new id is AwardId (never Status['Status']).
            $player = new Player();
            $r = $player->AddAward([
                'Token' => $token,
                'RecipientId' => $recipient,
                'KingdomAwardId' => $kaId,
                'AwardId' => 0,
                'CustomName' => '',
                'AliasAwardId' => 0,
                'Rank' => $rank,
                'Date' => $date,
                'GivenById' => $givenBy,
                'Note' => $note,
                'ParkId' => $parkId,
                'KingdomId' => $kingdomId,
                'EventId' => $eventId,
            ]);
            $status = is_array($r) && isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
            $newId = (int)($r['AwardId'] ?? 0);
            if ($status !== 0 || $newId <= 0) {
                $this->db->RollbackTrans();
                if ($status === 0) {
                    return ['Status' => 1, 'Error' => 'Processing error', 'Detail' => 'The award was not recorded.'];
                }
                return ['Status' => $status, 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null];
            }

            // 4. Court lines still open for this honor become given (or cancelled) and link the new award.
            $courtLines = 0;
            $courtWarning = null;
            $clusterResolved = 0;
            $clusterWarning = null;
            if ($rec !== null) {
                try {
                    $courtLines = (int)(new Court())->reconcileGrantForRecommendation(
                        $recId,
                        $newId,
                        $givenBy,
                        $rank,
                        $recipient,
                        $kaId,
                        $courtAction,
                        $actor_id
                    );
                } catch (\Throwable $e) {
                    error_log('ApiDataAwards::grant_with_reconciliation court reconcile failed (award ' . $newId . ', rec ' . $recId . '): ' . $e->getMessage());
                    $courtWarning = 'The award was recorded, but its court line could not be updated. Check the court plan.';
                }

                // 5. Resolve the recommendation's own cluster as granted (notifies its advocates).
                $cluster = ['MundaneId' => (int)$rec['mundane_id'], 'KingdomAwardId' => (int)$rec['kingdomaward_id'], 'Rank' => (int)$rec['rec_rank']];
                try {
                    $res = $player->ResolveRecommendationCluster($cluster + ['Token' => $token]);
                    $clusterResolved = (int)($res['Resolved'] ?? 0);
                    $left = $this->live_cluster_count($cluster['MundaneId'], $cluster['KingdomAwardId'], $cluster['Rank']);
                    if ($left > 0) {
                        $clusterWarning = $left . ' recommendation' . ($left === 1 ? '' : 's') . ' for this award and rank '
                            . ($left === 1 ? 'is' : 'are') . ' still open: you may not resolve ' . ($left === 1 ? 'it' : 'them') . '.';
                    }
                } catch (\Throwable $e) {
                    error_log('ApiDataAwards::grant_with_reconciliation cluster resolve failed (award ' . $newId . ', rec ' . $recId . '): ' . $e->getMessage());
                    $clusterWarning = 'The award was recorded, but its recommendations could not be closed. Resolve them by hand.';
                }
            }
        } catch (\Throwable $e) {
            $this->db->RollbackTrans();
            throw $e;
        }

        if (!$this->db->CommitTrans()) {
            throw new \RuntimeException('ApiDataAwards::grant_with_reconciliation: the transaction did not commit');
        }
        $player->bustPlayerProfileCaches($recipient);

        return [
            'Status' => 0,
            'Error' => 'Success',
            'Detail' => $newId,
            'AwardId' => $newId,
            'DuplicateDate' => $duplicate,
            'NoteWithheld' => $noteWithheld,
            'CourtLines' => $courtLines,
            'CourtWarning' => $courtWarning,
            'ClusterResolved' => $clusterResolved,
            'ClusterWarning' => $clusterWarning,
        ];
    }

    /**
     * PATCH over Player::UpdateAward, which replaces rank, date, giver, note and place on every call (P3-11): the stored
     * row is read through a bound query, the sent keys are laid over it, and the domain is called once. `note: null`
     * clears the note. The place (park, kingdom, event) is one group: when any of its keys is sent, the place becomes
     * exactly what was sent (a park's kingdom is derived from the park); otherwise the stored place is kept. Without
     * If-Match the read-modify-write race is accepted.
     *
     * UpdateAward's unauthorized branch calls the undefined InvalidParamter() (a fatal \Error); the route policy proves
     * the same authority first so it is unreachable, and an \Error is answered as status 1 (500) all the same.
     *
     * @param array<string,mixed> $changes validated PATCH body (rank, date, given_by_id, note, park_id, kingdom_id, event_id)
     */
    public function update_award(int $awards_id, array $changes, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $givenBy = array_key_exists('given_by_id', $changes) ? (int)$changes['given_by_id'] : (int)$cur['given_by_id'];
        if (array_key_exists('given_by_id', $changes) && !$this->player_exists($givenBy)) {
            return self::invalid('given_by_id', 'No such player.');
        }
        $place = $this->place_of($changes, $cur);
        if (isset($place['Status'])) {
            return $place;
        }

        $request = [
            'Token' => $token,
            'AwardsId' => $awards_id,
            'Rank' => array_key_exists('rank', $changes) ? (int)$changes['rank'] : (int)$cur['rank'],
            'Date' => array_key_exists('date', $changes) ? (string)$changes['date'] : (string)$cur['date'],
            'GivenById' => $givenBy,
            'Note' => array_key_exists('note', $changes) ? (string)($changes['note'] ?? '') : (string)$cur['note'],
            'ParkId' => $place['park_id'],
            'KingdomId' => $place['kingdom_id'],
            'EventId' => $place['event_id'],
        ];
        try {
            $r = (new Player())->UpdateAward($request);
        } catch (\Error $e) {
            error_log('ApiDataAwards::update_award: UpdateAward failed for award ' . $awards_id . ': ' . $e->getMessage());
            return ['Status' => 1, 'Error' => 'Processing error', 'Detail' => null];
        }
        return $this->after((array)$r, (int)$cur['mundane_id']);
    }

    /** Player::RemoveAward, which answers null on success (P3-06). */
    public function remove_award(int $awards_id, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $r = (new Player())->RemoveAward(['Token' => $token, 'AwardsId' => $awards_id]);
        return $this->after($r === null ? ['Status' => 0, 'Error' => 'Success', 'Detail' => $awards_id] : (array)$r, (int)$cur['mundane_id']);
    }

    /** Player::RevokeAward: strips the award from its holder, with the reason. */
    public function revoke_award(int $awards_id, string $revocation, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $r = (new Player())->RevokeAward(['Token' => $token, 'AwardsId' => $awards_id, 'Revocation' => $revocation]);
        return $this->after((array)$r, (int)$cur['mundane_id']);
    }

    /**
     * Player::ReactivateAward for an award revoked from $player_id. A revoked award is held by nobody (mundane_id 0), so
     * the `award_row` fact cannot tie it to the path player: this reads the row and answers -1 (404) unless it was
     * stripped from that player, and 3 (409) for an award of theirs that is not revoked.
     */
    public function reactivate_award(int $awards_id, int $player_id, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        $stripped = $cur !== null && (int)$cur['revoked'] === 1 && (int)$cur['stripped_from'] === $player_id;
        if (!$stripped) {
            if ($cur !== null && (int)$cur['mundane_id'] === $player_id && $player_id > 0) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'That award is not currently revoked.'];
            }
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $r = (new Player())->ReactivateAward(['Token' => $token, 'AwardsId' => $awards_id]);
        return $this->after((array)$r, $player_id);
    }

    /**
     * Player::RevokeAllAwards in one transaction (the domain revokes row by row with none). A player who holds no award
     * answers success with `Revoked` 0, not the domain's InvalidParameter (P3-17).
     *
     * @return array flat status; on success also Revoked (int)
     */
    public function revoke_all_awards(int $player_id, string $revocation, string $token): array
    {
        if ($this->held_count($player_id) === 0) {
            return ['Status' => 0, 'Error' => 'Success', 'Detail' => 0, 'Revoked' => 0];
        }
        $this->db->BeginTrans();
        try {
            $r = (array)(new Player())->RevokeAllAwards(['Token' => $token, 'MundaneId' => $player_id, 'Revocation' => $revocation]);
        } catch (\Throwable $e) {
            $this->db->RollbackTrans();
            throw $e;
        }
        $status = isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
        if ($status !== 0) {
            $this->db->RollbackTrans();
            return ['Status' => $status, 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null];
        }
        if (!$this->db->CommitTrans()) {
            throw new \RuntimeException('ApiDataAwards::revoke_all_awards: the transaction did not commit');
        }
        $out = $this->after($r, $player_id);
        return $out + ['Revoked' => (int)($r['Detail'] ?? 0)];
    }

    /**
     * Player::ReconcileAward with P3-11's merge: it replaces the award, rank, giver, note and place on every call (and
     * never writes the date), so the stored row is read, the sent keys laid over it, and the domain called once. A new
     * `kingdom_award_id` must exist and belong to the holder's kingdom family (P3-26 e) and clears the custom name, as
     * the website's reconcile does; otherwise the custom name is kept. The place is one group, as in update_award. The
     * domain stamps the record as entered by the actor (by_whom_id) unless nothing changed and it already had an enterer.
     */
    public function reconcile_award(int $awards_id, array $changes, string $token): array
    {
        $cur = $this->award_raw($awards_id);
        if ($cur === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        $holder = (int)$cur['mundane_id'];
        $ka = (int)$cur['kingdomaward_id'];
        $customName = (string)$cur['custom_name'];
        if (array_key_exists('kingdom_award_id', $changes) && (int)$changes['kingdom_award_id'] !== $ka) {
            $award = $this->kingdom_award_for($holder, (int)$changes['kingdom_award_id']);
            if ($award === null) {
                return self::invalid('kingdom_award_id', 'No such award.');
            }
            if (!$award['in_family']) {
                return self::invalid('kingdom_award_id', 'That award does not belong to the player\'s kingdom.');
            }
            $ka = (int)$changes['kingdom_award_id'];
            $customName = '';
        }
        $givenBy = array_key_exists('given_by_id', $changes) ? (int)$changes['given_by_id'] : (int)$cur['given_by_id'];
        if (array_key_exists('given_by_id', $changes) && !$this->player_exists($givenBy)) {
            return self::invalid('given_by_id', 'No such player.');
        }
        $place = $this->place_of($changes, $cur);
        if (isset($place['Status'])) {
            return $place;
        }
        $r = (new Player())->ReconcileAward([
            'Token' => $token,
            'AwardsId' => $awards_id,
            'KingdomAwardId' => $ka,
            'CustomName' => $customName,
            'Rank' => array_key_exists('rank', $changes) ? (int)$changes['rank'] : (int)$cur['rank'],
            'Date' => '',
            'GivenById' => $givenBy,
            'Note' => array_key_exists('note', $changes) ? (string)($changes['note'] ?? '') : (string)$cur['note'],
            'ParkId' => $place['park_id'],
            'KingdomId' => $place['kingdom_id'],
            'EventId' => $place['event_id'],
        ]);
        return $this->after((array)$r, $holder);
    }

    /** Awards the player holds now (revoked ones are held by nobody). */
    private function held_count(int $player_id): int
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'awards aw WHERE aw.mundane_id = :pid');
        $this->assertOk($rs, 'held_count');
        return $rs && $rs->Next() ? (int)$rs->n : 0;
    }

    /** A legacy flat result as the standard one; on success the player's profile caches are busted, as the website's model does. */
    private function after(array $r, int $player_id): array
    {
        $status = isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
        if ($status === 0) {
            (new Player())->bustPlayerProfileCaches($player_id);
        }
        return ['Status' => $status, 'Error' => (string)($r['Error'] ?? ''), 'Detail' => $r['Detail'] ?? null];
    }

    /**
     * The place of an award after a PATCH: the stored one when no place key was sent, else exactly the sent one, checked
     * (a park's kingdom is derived from the park). Returns a 422 result on an unknown park, kingdom or event.
     *
     * @return array{park_id:int,kingdom_id:int,event_id:int}|array{Status:int}
     */
    private function place_of(array $changes, array $cur): array
    {
        $keys = ['park_id', 'kingdom_id', 'event_id'];
        if (array_intersect($keys, array_keys($changes)) === []) {
            return ['park_id' => (int)$cur['at_park_id'], 'kingdom_id' => (int)$cur['at_kingdom_id'], 'event_id' => (int)$cur['at_event_id']];
        }
        $park = (int)($changes['park_id'] ?? 0);
        $kingdom = (int)($changes['kingdom_id'] ?? 0);
        $event = (int)($changes['event_id'] ?? 0);
        if ($park > 0) {
            $kingdom = $this->park_kingdom($park);
            if ($kingdom <= 0) {
                return self::invalid('park_id', 'No such park.');
            }
        } elseif ($kingdom > 0 && !$this->kingdom_exists($kingdom)) {
            return self::invalid('kingdom_id', 'No such kingdom.');
        }
        if ($event > 0 && !$this->event_exists($event)) {
            return self::invalid('event_id', 'No such event.');
        }
        return ['park_id' => $park, 'kingdom_id' => $kingdom, 'event_id' => $event];
    }

    /** The stored award columns, unmapped (no draft-event masking: a write must keep what is stored). */
    private function award_raw(int $awards_id): ?array
    {
        if ($awards_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->aid = $awards_id;
        $rs = $this->db->DataSet(
            'SELECT aw.awards_id, aw.mundane_id, aw.stripped_from, aw.revoked, aw.kingdomaward_id, aw.award_id, aw.rank, aw.date,'
            . ' aw.given_by_id, aw.note, aw.custom_name, aw.at_park_id, aw.at_kingdom_id, aw.at_event_id, aw.by_whom_id'
            . ' FROM ' . DB_PREFIX . 'awards aw WHERE aw.awards_id = :aid'
        );
        $this->assertOk($rs, 'award_raw');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return $rs->CurrentFieldSet();
    }

    // ---- checks -------------------------------------------------------------------------------------------------

    /**
     * The kingdom award, whether it belongs to the recipient's kingdom family (the root kingdom of the recipient's home
     * kingdom, or a principality under that root), and its effective ladder and title flags. Null when no such row.
     *
     * @return array{in_family:bool,is_ladder:bool,is_title:bool}|null
     */
    private function kingdom_award_for(int $recipient, int $ka_id): ?array
    {
        if ($ka_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->ka = $ka_id;
        $this->db->pid = $recipient;
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.is_ladder AS ka_ladder, ka.is_title AS ka_title, a.is_ladder AS a_ladder, a.is_title AS a_title,'
            . ' COALESCE(NULLIF(kk.parent_kingdom_id, 0), ka.kingdom_id) AS award_root,'
            . ' (SELECT COALESCE(NULLIF(hk.parent_kingdom_id, 0), hk.kingdom_id) FROM ' . DB_PREFIX . 'mundane m'
            . ' JOIN ' . DB_PREFIX . 'kingdom hk ON hk.kingdom_id = m.kingdom_id WHERE m.mundane_id = :pid) AS home_root'
            . ' FROM ' . DB_PREFIX . 'kingdomaward ka'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom kk ON kk.kingdom_id = ka.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' WHERE ka.kingdomaward_id = :ka'
        );
        $this->assertOk($rs, 'kingdom_award_for');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $home = (int)$rs->home_root;
        $pseudo = in_array($ka_id, array_map('intval', \Award::pseudoLadderKingdomAwardIds()), true);
        return [
            'in_family' => $home > 0 && (int)$rs->award_root === $home,
            // Award::sqlEffectiveIsLadder and Court's effective-title test, for one row.
            'is_ladder' => (int)$rs->ka_ladder === 1 || (int)$rs->a_ladder === 1 || $pseudo,
            'is_title' => (int)$rs->ka_title === 1 || (int)$rs->a_title === 1,
        ];
    }

    /** Is the same honor already on the player's ledger on that date (not revoked)? Served by idx_awards_mundane_ka_rank_date. */
    private function ledger_has(int $player_id, int $ka_id, int $rank, string $date): bool
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->ka = $ka_id;
        $this->db->rnk = $rank;
        $this->db->d = $date;
        $rs = $this->db->DataSet(
            'SELECT aw.awards_id FROM ' . DB_PREFIX . 'awards aw WHERE aw.mundane_id = :pid AND aw.kingdomaward_id = :ka AND aw.rank = :rnk'
            . ' AND aw.date = :d AND (aw.revoked = 0 OR aw.revoked IS NULL) LIMIT 1'
        );
        $this->assertOk($rs, 'ledger_has');
        return (bool)($rs && $rs->Next());
    }

    /** The recommendation row, locked for the rest of the transaction. */
    private function lock_recommendation(int $rec_id): ?array
    {
        $this->db->Clear();
        $this->db->rid = $rec_id;
        $rs = $this->db->DataSet(
            'SELECT r.recommendations_id, r.mundane_id, r.kingdomaward_id, COALESCE(r.rank, 0) AS rec_rank, COALESCE(r.deleted_by, 0) AS deleted_by'
            . ' FROM ' . DB_PREFIX . 'recommendations r WHERE r.recommendations_id = :rid FOR UPDATE'
        );
        $this->assertOk($rs, 'lock_recommendation');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return $rs->CurrentFieldSet();
    }

    /** Live recommendations left in a (recipient, kingdom award, rank) cluster (Player::LiveRecommendationClause). */
    private function live_cluster_count(int $player_id, int $ka_id, int $rank): int
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $this->db->ka = $ka_id;
        $this->db->rnk = $rank;
        $rs = $this->db->DataSet(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'recommendations recs WHERE recs.mundane_id = :pid AND recs.kingdomaward_id = :ka'
            . ' AND COALESCE(recs.rank, 0) = :rnk AND (recs.deleted_by IS NULL OR recs.deleted_by = 0)'
        );
        $this->assertOk($rs, 'live_cluster_count');
        return $rs && $rs->Next() ? (int)$rs->n : 0;
    }

    private function player_exists(int $player_id): bool
    {
        return $player_id > 0 && $this->one('SELECT mundane_id AS id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :id', $player_id) > 0;
    }

    private function kingdom_exists(int $kingdom_id): bool
    {
        return $this->one('SELECT kingdom_id AS id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :id', $kingdom_id) > 0;
    }

    private function event_exists(int $event_id): bool
    {
        return $this->one('SELECT event_id AS id FROM ' . DB_PREFIX . 'event WHERE event_id = :id', $event_id) > 0;
    }

    /** The park's kingdom, 0 when there is no such park. */
    private function park_kingdom(int $park_id): int
    {
        return $this->one('SELECT kingdom_id AS id FROM ' . DB_PREFIX . 'park WHERE park_id = :id', $park_id);
    }

    /** The `id` column of the first row of a one-parameter lookup, 0 when none. */
    private function one(string $sql, int $id): int
    {
        if ($id <= 0) {
            return 0;
        }
        $this->db->Clear();
        $this->db->id = $id;
        $rs = $this->db->DataSet($sql);
        $this->assertOk($rs, 'one');
        return $rs && $rs->Next() ? (int)$rs->id : 0;
    }

    private static function invalid(string $field, string $message): array
    {
        return ['Status' => 4, 'Error' => 'Invalid parameter', 'Detail' => $message, 'Field' => $field];
    }

    private function assertOk($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataAwards::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
