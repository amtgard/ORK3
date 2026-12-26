<?php

/** Part of Tournament (class.Tournament.php). Who is in the tournament and in each bracket: fighters, teams, their levels and links. */
trait TournamentRoster
{
    /**
     * Fill a missing (0) park/kingdom from the player's home park when a valid MundaneId
     * is known, so participant rows for real players don't store park_id/kingdom_id = 0.
     * The kingdom is taken from the effective park. Returns [park_id, kingdom_id].
     */
    private function resolveHomeScope(int $mundane_id, int $park_id, int $kingdom_id): array
    {
        if (!valid_id($mundane_id) || (valid_id($park_id) && valid_id($kingdom_id))) {
            return [$park_id, $kingdom_id];
        }
        if (!valid_id($park_id)) {
            // Only adopt the home park when it is consistent with a caller-supplied kingdom.
            $m = $this->q(
                "SELECT m.park_id, p.kingdom_id FROM " . DB_PREFIX . "mundane m
				 LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = m.park_id
				 WHERE m.mundane_id = :mid LIMIT 1",
                [':mid' => $mundane_id]
            );
            if ($m && $m->next() && (!valid_id($kingdom_id) || (int)$m->kingdom_id === $kingdom_id)) {
                $park_id = (int)$m->park_id;
            }
        }
        if (!valid_id($kingdom_id) && valid_id($park_id)) {
            $k = $this->q(
                "SELECT kingdom_id FROM " . DB_PREFIX . "park WHERE park_id = :pid LIMIT 1",
                [':pid' => $park_id]
            );
            if ($k && $k->next()) {
                $kingdom_id = (int)$k->kingdom_id;
            }
        }
        return [$park_id, $kingdom_id];
    }

    /**
     * Shared core of a per-bracket add — the long-way AddParticipant and QuickPlace both run it,
     * so a quick-placed fighter can't drift from a long-way one: auto-register at the tournament
     * level (ensureRegistrant), insert the bracket entrant sharing that participant_number, and for
     * a player link them and snapshot warrior/griffon levels. $person: ['MundaneId'=>int,
     * 'Alias'=>string, 'UnitId'=>int, 'ParkId'=>int, 'KingdomId'=>int] with ParkId/KingdomId already
     * resolved via resolveHomeScope. Caller owns the transaction.
     * Returns ['ParticipantId'=>int, 'ParticipantNumber'=>int]; ParticipantId 0 = save failed.
     */
    private function insertBracketEntrant(int $tournament_id, int $bracket_id, array $person): array
    {
        $mid  = (int)($person['MundaneId'] ?? 0);
        // A team is not a person: it gets no individual registration row and no
        // player number (same as AssignTeamToBracket, which copies the identity's 0).
        if (!empty($person['IsTeam'])) {
            $pnum = 0;
        } else {
            $reg  = $this->ensureRegistrant($tournament_id, $person);
            $pnum = (int)$reg['ParticipantNumber'];
            // The same person twice in one bracket would only hit the unique key: report it.
            if ($bracket_id > 0 && $pnum > 0) {
                $in = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant
					WHERE tournament_id = $tournament_id AND bracket_id = $bracket_id AND participant_number = $pnum LIMIT 1");
                if ($in && $in->next()) {
                    return ['ParticipantId' => 0, 'ParticipantNumber' => $pnum, 'Duplicate' => true];
                }
            }
        }

        $this->Participant->clear();
        $this->Participant->tournament_id      = $tournament_id;
        $this->Participant->bracket_id         = $bracket_id;
        $this->Participant->alias              = $person['Alias'] ?? '';
        $this->Participant->unit_id            = (int)($person['UnitId'] ?? 0);
        $this->Participant->park_id            = (int)($person['ParkId'] ?? 0);
        $this->Participant->kingdom_id         = (int)($person['KingdomId'] ?? 0);
        $this->Participant->participant_number = $pnum;
        $this->txSave($this->Participant);
        $pid = (int)$this->Participant->participant_id;
        if (!valid_id($pid)) {
            return ['ParticipantId' => 0, 'ParticipantNumber' => $pnum];
        }

        if (valid_id($mid)) {
            $this->Player->clear();
            $this->Player->participant_id = $pid;
            $this->Player->mundane_id     = $mid;
            $this->Player->tournament_id  = $tournament_id;
            $this->Player->bracket_id     = $bracket_id;
            $this->txSave($this->Player);
            // Snapshot Order-of-the-Warrior level (0-12) at time of competition.
            $this->snapshotParticipantLevels($pid, [$mid], $this->fetchAwardsForMundanes([$mid]));
        }
        return ['ParticipantId' => $pid, 'ParticipantNumber' => $pnum];
    }

    /**
     * Find-or-create the tournament-level registration row (bracket_id IS NULL)
     * for a person, keyed by the tournament-stable participant_number. Shared by
     * AddParticipant (per-bracket auto-register) and RegisterParticipant.
     * $person: ['MundaneId'=>int, 'Alias'=>string, 'UnitId'=>int, 'ParkId'=>int, 'KingdomId'=>int]
     * Returns ['ParticipantNumber'=>int, 'RegistrationId'=>int, 'AlreadyRegistered'=>bool].
     * Caller wraps in a transaction.
     */
    private function ensureRegistrant(int $tournament_id, array $person, ?array $awardsMap = null): array
    {
        $mid = (int)($person['MundaneId'] ?? 0);
        $pnum = 0;
        if (valid_id($mid)) {
            $ex = $this->q(
                "SELECT p.participant_number FROM " . DB_PREFIX . "participant p
				 JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
				 WHERE p.tournament_id = $tournament_id AND pm.mundane_id = $mid AND p.participant_number > 0 LIMIT 1"
            );
            if ($ex && $ex->next()) {
                $pnum = (int)$ex->participant_number;
            }
        } else {
            $alias = trim($person['Alias'] ?? '');
            if ($alias !== '') {
                $exa = $this->q(
                    "SELECT p.participant_number FROM " . DB_PREFIX . "participant p
					 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					 WHERE p.tournament_id = $tournament_id AND pm.mundane_id IS NULL AND p.participant_number > 0 AND p.alias = :a LIMIT 1",
                    [':a' => $alias]
                );
                if ($exa && $exa->next()) {
                    $pnum = (int)$exa->participant_number;
                }
            }
        }
        if (!$pnum) {
            // Locking read: serialize concurrent registrations so two callers can't both
            // grab the same MAX+1. Callers wrap this in a transaction, so FOR UPDATE holds
            // the lock until commit; UNIQUE(tournament_id, participant_number) is the backstop.
            $max = $this->q("SELECT MAX(participant_number) AS m FROM " . DB_PREFIX . "participant WHERE tournament_id = $tournament_id FOR UPDATE");
            $pnum = ($max && $max->next() && $max->m > 0) ? (int)$max->m + 1 : 1;
        }

        // Already have a registration row (bracket_id IS NULL) for this number?
        $reg = $this->q(
            "SELECT participant_id FROM " . DB_PREFIX . "participant
			 WHERE tournament_id = $tournament_id AND participant_number = $pnum AND bracket_id IS NULL LIMIT 1"
        );
        if ($reg && $reg->next() && valid_id($reg->participant_id)) {
            return ['ParticipantNumber' => $pnum, 'RegistrationId' => (int)$reg->participant_id, 'AlreadyRegistered' => true];
        }

        // Create the registration row (bracket_id NULL).
        [$person['ParkId'], $person['KingdomId']] = $this->resolveHomeScope(
            $mid,
            (int)($person['ParkId'] ?? 0),
            (int)($person['KingdomId'] ?? 0)
        );
        $this->Participant->clear();
        $this->Participant->tournament_id      = $tournament_id;
        $this->Participant->alias              = $person['Alias'] ?? '';
        $this->Participant->unit_id            = (int)($person['UnitId'] ?? 0);
        $this->Participant->park_id            = (int)($person['ParkId'] ?? 0);
        $this->Participant->kingdom_id         = (int)($person['KingdomId'] ?? 0);
        $this->Participant->participant_number = $pnum;
        $this->txSave($this->Participant);
        $reg_id = (int)$this->Participant->participant_id;
        // GetLastInsertId (which yapo's save() trusts for participant_id) is unreliable after a
        // dup-key no-op INSERT — it returns the stale prior id. Read the row back by its unique
        // (tournament_id, participant_number, bracket_id IS NULL) identity instead. Under PDO
        // WARNING mode a dup INSERT doesn't throw, so the read-back is the reliable signal.
        $rb = $this->q(
            "SELECT participant_id FROM " . DB_PREFIX . "participant
			 WHERE tournament_id = $tournament_id AND participant_number = $pnum AND bracket_id IS NULL
			 ORDER BY participant_id ASC LIMIT 1"
        );
        if ($rb && $rb->next() && valid_id($rb->participant_id)) {
            $reg_id = (int)$rb->participant_id;
        }
        if (!valid_id($reg_id)) {
            throw new \RuntimeException('Registration row save failed — check sql_mode/constraints');
        }
        // yapo drops null fields; force bracket_id NULL explicitly.
        $this->q("UPDATE " . DB_PREFIX . "participant SET bracket_id = NULL WHERE participant_id = $reg_id");
        if (valid_id($mid)) {
            $this->Player->clear();
            $this->Player->participant_id = $reg_id;
            $this->Player->mundane_id     = $mid;
            $this->Player->tournament_id  = $tournament_id;
            $this->txSave($this->Player);
            $this->q("UPDATE " . DB_PREFIX . "participant_mundane SET bracket_id = NULL WHERE participant_id = $reg_id");
            // Reuse a caller-supplied awards map (e.g. ensureTeam prefetches once for the
            // whole roster) to avoid one single-mundane award query per member.
            $awards_map = ($awardsMap !== null) ? $awardsMap : $this->fetchAwardsForMundanes([$mid]);
            $this->snapshotParticipantLevels($reg_id, [$mid], $awards_map);
        }
        return ['ParticipantNumber' => $pnum, 'RegistrationId' => $reg_id, 'AlreadyRegistered' => false];
    }

    /**
     * Find-or-create the tournament-level registration rows for a team:
     *  - a registration ork_participant row (the team identity, bracket_id IS NULL, alias=name,
     *    participant_number 0 so it is NOT counted as an individual registrant)
     *  - an ork_participant_teams row (bracket_id IS NULL, participant_id -> that row, team_number)
     *  - ork_participant_team_members rows for each member (and ensureRegistrant per member).
     * Keyed by the tournament-stable team_number. Reuses an existing registration team when
     * $team['TeamNumber'] is supplied (edit) or a registration row already exists.
     * $team: ['Name'=>string, 'Members'=>[['MundaneId'=>int],...], 'TeamNumber'=>int(optional)].
     * Returns ['TeamNumber'=>int, 'TeamId'=>int, 'ParticipantId'=>int]. Caller wraps in a transaction.
     */
    private function ensureTeam(int $tournament_id, array $team): array
    {
        $name    = trim($team['Name'] ?? '');
        $members = is_array($team['Members'] ?? null) ? $team['Members'] : [];
        $tnum    = (int)($team['TeamNumber'] ?? 0);

        // Resolve team_number: explicit (edit), else MAX+1.
        if ($tnum <= 0) {
            // Locking read: serialize concurrent team registrations (see ensureRegistrant).
            // UNIQUE(tournament_id, team_number) is the backstop for the race.
            $max = $this->q("SELECT MAX(team_number) AS m FROM " . DB_PREFIX . "participant_teams WHERE tournament_id = $tournament_id FOR UPDATE");
            $tnum = ($max && $max->next() && $max->m > 0) ? (int)$max->m + 1 : 1;
        }

        // Existing registration team (bracket_id IS NULL) for this number?
        $reg = $this->q(
            "SELECT team_id, participant_id FROM " . DB_PREFIX . "participant_teams
			 WHERE tournament_id = $tournament_id AND team_number = $tnum AND bracket_id IS NULL LIMIT 1"
        );
        if ($reg && $reg->next() && valid_id($reg->team_id)) {
            $team_id = (int)$reg->team_id;
            $pid     = (int)$reg->participant_id;
            $this->q("UPDATE " . DB_PREFIX . "participant SET alias = :a WHERE participant_id = :p", [':a' => $name, ':p' => $pid]);
            $this->q("UPDATE " . DB_PREFIX . "participant_teams SET name = :a WHERE team_id = :t", [':a' => $name, ':t' => $team_id]);
        } else {
            // Create the registration participant identity row (bracket_id NULL, participant_number 0).
            $this->Participant->clear();
            $this->Participant->tournament_id      = $tournament_id;
            $this->Participant->alias              = $name;
            $this->Participant->participant_number = 0;
            $this->txSave($this->Participant);
            $pid = (int)$this->Participant->participant_id;
            if (!valid_id($pid)) {
                throw new \RuntimeException('Team identity row save failed');
            }
            $this->q("UPDATE " . DB_PREFIX . "participant SET bracket_id = NULL WHERE participant_id = $pid");
            // Create the registration team row (bracket_id NULL).
            $this->q(
                "INSERT INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number)
				 VALUES (:tid, NULL, :pid, :name, :tnum)",
                [':tid' => $tournament_id, ':pid' => $pid, ':name' => $name, ':tnum' => $tnum]
            );
            // GetLastInsertId is unreliable after a dup-key no-op INSERT (returns the stale prior
            // id), so read the team back by its unique (tournament_id, team_number, bracket_id IS
            // NULL) identity before writing dependent rows against it.
            $team_id = (int)$this->db->GetLastInsertId();
            $trb = $this->q(
                "SELECT team_id FROM " . DB_PREFIX . "participant_teams
				 WHERE tournament_id = $tournament_id AND team_number = $tnum AND bracket_id IS NULL
				 ORDER BY team_id ASC LIMIT 1"
            );
            if ($trb && $trb->next() && valid_id($trb->team_id)) {
                $team_id = (int)$trb->team_id;
            }
            if (!valid_id($team_id)) {
                throw new \RuntimeException('Team registration row save failed');
            }
        }

        // One player, one team: a mundane may not sit on two different registration
        // teams in the same tournament. Scope strictly to registration teams
        // (pt.bracket_id IS NULL) — bracket-assigned rows legitimately clone the same
        // mundane across a team's multiple bracket assignments and must NOT count.
        // Exclude this team's own number so re-saving an existing roster is allowed.
        foreach ($members as $m) {
            $mid = (int)($m['MundaneId'] ?? 0);
            if (!valid_id($mid)) {
                continue;
            }
            $dupe = $this->q(
                "SELECT mn.persona FROM " . DB_PREFIX . "participant_team_members ptm
				 JOIN " . DB_PREFIX . "participant_teams pt ON pt.team_id = ptm.team_id
				 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = ptm.mundane_id
				 WHERE pt.tournament_id = $tournament_id AND pt.bracket_id IS NULL
				   AND ptm.mundane_id = $mid AND pt.team_number <> $tnum
				 LIMIT 1"
            );
            if ($dupe && $dupe->next()) {
                $who = trim((string)$dupe->persona);
                // Abort the whole ensureTeam: the error, returned from the callers'
                // tnTransaction, rolls the open transaction back (RegisterTeam, UpdateTeam, AddParticipant).
                return InvalidParameter(($who !== '' ? $who : 'A player') . ' is already on another team');
            }
        }

        // Replace the member roster for this registration team.
        $this->q("DELETE FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $team_id");
        // Pre-fetch awards once for the whole roster so ensureRegistrant (per member) and
        // the team-level snapshot below both reuse it instead of one query per member.
        $memberMids = [];
        foreach ($members as $m) {
            $mid = (int)($m['MundaneId'] ?? 0);
            if (valid_id($mid)) {
                $memberMids[] = $mid;
            }
        }
        $awards = !empty($memberMids) ? $this->fetchAwardsForMundanes($memberMids) : [];
        foreach ($members as $m) {
            $mid = (int)($m['MundaneId'] ?? 0);
            if (!valid_id($mid)) {
                continue;
            }
            $this->q(
                "INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id) VALUES (:t, :m, :tid)",
                [':t' => $team_id, ':m' => $mid, ':tid' => $tournament_id]
            );
            // Ensure each member is a registered individual too (reuse prefetched awards).
            $this->ensureRegistrant($tournament_id, ['MundaneId' => $mid, 'Alias' => ''], $awards);
        }

        // Snapshot summed warrior/griffon level on the team identity row.
        $this->snapshotParticipantLevels($pid, $memberMids, $awards);

        return ['TeamNumber' => $tnum, 'TeamId' => $team_id, 'ParticipantId' => $pid];
    }

    /**
     * Legend status: the NoAuthorization response when the request's MundaneId or any
     * Members[].MundaneId is a Legend (no new participation), else null.
     */
    private function refuseLegendEntrants($request): ?array
    {
        $entrants = [(int)($request['MundaneId'] ?? 0)];
        foreach ((array)($request['Members'] ?? []) as $member) {
            $entrants[] = (int)($member['MundaneId'] ?? 0);
        }
        foreach ($entrants as $entrant) {
            if (Legend::isLegend($entrant)) {
                return NoAuthorization(Legend::REFUSED);
            }
        }
        return null;
    }

    /**
     * Which of these participant rows carry a Legend, as a linked player or on the team
     * roster. Returns [participant_id => true].
     */
    private function participantsWithLegend(array $participant_ids): array
    {
        $ids = implode(',', array_filter(array_map('intval', $participant_ids)));
        if ($ids === '') {
            return [];
        }
        $r = $this->q(
            "SELECT pm.participant_id FROM " . DB_PREFIX . "participant_mundane pm
			 JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = pm.mundane_id
			 WHERE m.is_legend = 1 AND pm.participant_id IN ($ids)
			 UNION
			 SELECT pt.participant_id FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant_team_members tm ON tm.team_id = pt.team_id
			 JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = tm.mundane_id
			 WHERE m.is_legend = 1 AND pt.participant_id IN ($ids)"
        );
        $found = [];
        if ($r) {
            while ($r->next()) {
                $found[(int)$r->participant_id] = true;
            }
        }
        return $found;
    }

    /** Legend status: refusal when any participant_id selected by $sql carries a Legend. */
    private function refuseLegendRows(string $sql): ?array
    {
        $r = $this->q($sql);
        $ids = [];
        if ($r) {
            while ($r->next()) {
                $ids[] = (int)$r->participant_id;
            }
        }
        return $this->participantsWithLegend($ids) ? NoAuthorization(Legend::REFUSED) : null;
    }

    /** Why a bracket in $status takes no new entrant (Points and Swiss take late entrants while running). */
    private static function addRefusal(string $status, string $method): string
    {
        if (in_array($status, ['complete', 'finalized'], true)) {
            if ($method === 'points') {
                return 'This bracket is finished. Reopen it (More menu) to add a late entrant; every score is kept.';
            }
            if ($method === 'swiss') {
                return 'This Swiss is finished: every round has been fought, so a new fighter would have no matches.';
            }
        }
        return 'Participants can only be added while the bracket is in setup.';
    }

    /** Formats that take a new entrant while running: Points (empty score cells) and Swiss. */
    private static function takesLateEntrants(string $method): bool
    {
        return in_array($method, ['points', 'swiss'], true);
    }

    /**
     * Why this entrant cannot join bracket $bid because they are already in it, or ''.
     * Individuals: the same linked player, or the same typed (unlinked) name. Teams: a
     * member already on a team in this bracket (that team, or another one).
     */
    private function bracketEntrantClash(int $tid, int $bid, int $mid, string $alias, array $members): string
    {
        if ($members) {
            $mids = implode(',', array_filter(array_map(fn ($m) => (int)($m['MundaneId'] ?? 0), $members)));
            if ($mids === '') {
                return '';
            }
            $r = $this->q(
                "SELECT pt.name, mn.persona FROM " . DB_PREFIX . "participant_team_members tm
				 JOIN " . DB_PREFIX . "participant_teams pt ON pt.team_id = tm.team_id
				 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = tm.mundane_id
				 WHERE pt.tournament_id = $tid AND pt.bracket_id = $bid AND tm.mundane_id IN ($mids) LIMIT 1"
            );
            if (!$r || !$r->next()) {
                return '';
            }
            $team = trim((string)$r->name);
            if ($team !== '' && mb_strtolower($team) === mb_strtolower($alias)) {
                return $team . ' is already in this bracket.';
            }
            $who = trim((string)$r->persona);
            return ($who !== '' ? $who : 'A player') . ' is already on ' . ($team !== '' ? $team : 'a team') . ' in this bracket.';
        }
        if (valid_id($mid)) {
            $r = $this->q(
                "SELECT p.alias FROM " . DB_PREFIX . "participant_mundane pm
				 JOIN " . DB_PREFIX . "participant p ON p.participant_id = pm.participant_id
				 WHERE p.tournament_id = $tid AND p.bracket_id = $bid AND pm.mundane_id = $mid LIMIT 1"
            );
            if ($r && $r->next()) {
                $nm = trim((string)$r->alias);
                return ($nm !== '' ? $nm : ($alias !== '' ? $alias : 'This player')) . ' is already in this bracket.';
            }
            return '';
        }
        if ($alias === '') {
            return '';
        }
        $r = $this->q(
            "SELECT p.participant_id FROM " . DB_PREFIX . "participant p
			 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
			 WHERE p.tournament_id = $tid AND p.bracket_id = $bid AND pm.mundane_id IS NULL AND p.alias = :a LIMIT 1",
            [':a' => $alias]
        );
        return ($r && $r->next()) ? $alias . ' is already in this bracket.' : '';
    }

    /**
     * A new entrant just added to a running Points or Swiss bracket, inside the add's
     * transaction. They are seeded last. Points: nothing else (their score cells are empty).
     * Swiss: they are paired from the next round nobody has fought in —
     *  - round 1 with a bye: they take the bye seat (a real match for the bye holder);
     *  - a round paired but not fought yet (every earlier round finished): that round is
     *    paired again with them in;
     *  - otherwise from the round after the one under way, once it is finished.
     * Rounds they missed count as a bye already had, so the next bye goes to someone who
     * was there (see populate_swiss_round). Refused when the last round is under way.
     * Returns Success(note) or a refusal (which rolls the add back).
     */
    private function lateEntrantJoin(int $bid, int $tid, int $pid, string $method): array
    {
        $mx = $this->q("SELECT MAX(seed) AS s FROM " . DB_PREFIX . "participant WHERE bracket_id = $bid AND participant_id <> $pid");
        $seed = (($mx && $mx->next()) ? (int)$mx->s : 0) + 1;
        $this->q("UPDATE " . DB_PREFIX . "participant SET seed = $seed WHERE participant_id = $pid");
        $nm = $this->participantName($pid);
        if ($method === 'points') {
            return Success("$nm joins with empty score cells.");
        }

        $r = $this->q("SELECT
				MAX(round + 0) AS last_round,
				MAX(CASE WHEN voided = 0 AND (participant_1_id > 0 OR participant_2_id > 0) THEN round + 0 END) AS cur
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bid AND bracket_side = 'winners'");
        $last = 0;
        $cur  = 0;
        if ($r && $r->next()) {
            $last = (int)$r->last_round;
            $cur  = (int)$r->cur;
        }
        if ($cur < 1) {
            return InvalidParameter('This Swiss has no draw yet.');
        }
        $s = $this->q("SELECT
				SUM(CASE WHEN round + 0 = $cur AND result IS NOT NULL AND result != '' AND auto_resolved = 0
				          AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS fought,
				SUM(CASE WHEN round + 0 < $cur AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS earlier
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bid AND bracket_side = 'winners' AND voided = 0");
        $fought  = 0;
        $earlier = 0;
        if ($s && $s->next()) {
            $fought  = (int)$s->fought;
            $earlier = (int)$s->earlier;
        }

        if ($cur === 1) {
            // Round 1 is the draw: they take the bye seat if there is one.
            $bye = $this->q("SELECT match_id, participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bid AND bracket_side = 'winners' AND round + 0 = 1 AND voided = 0
				  AND ((participant_1_id > 0 AND participant_2_id = 0) OR (participant_1_id = 0 AND participant_2_id > 0))
				ORDER BY match_id LIMIT 1");
            if ($bye && $bye->next()) {
                $holder = (int)$bye->a > 0 ? (int)$bye->a : (int)$bye->b;
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $holder, participant_2_id = $pid, result = NULL, score = NULL,
						bouts = '', auto_resolved = 0 WHERE match_id = " . (int)$bye->match_id);
                $hs = $this->q("SELECT status FROM " . DB_PREFIX . "participant WHERE participant_id = $holder");
                $hst = ($hs && $hs->next()) ? (string)$hs->status : '';
                if (!in_array($hst, ['active', ''], true)) {
                    // The bye holder has left: the late entrant wins the walkover now, as any
                    // match against a withdrawn or disqualified fighter does.
                    $wErr = $this->resolveEliminationWalkovers($bid, $tid);
                    if ($wErr !== null) {
                        return InvalidParameter($wErr);
                    }
                    return Success("$nm takes the bye seat in round 1. " . $this->participantName($holder) . ' ' . ($hst === 'withdrawn' ? 'has withdrawn' : 'is disqualified') . ", so $nm wins that match by walkover.");
                }
                return Success("$nm takes the bye seat in round 1 and meets " . $this->participantName($holder) . '.');
            }
        } elseif ($fought === 0 && $earlier === 0) {
            // Round $cur is paired but nobody has fought in it: pair it again with them in.
            $cl = $this->swissClearLaterRounds($bid, $cur - 1);
            if (!is_string($cl)) {
                $this->swissAdvance($bid, $tid, $cur - 1);
                $w = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match WHERE bracket_id = $bid
						AND bracket_side = 'winners' AND round + 0 = $cur AND voided = 0 AND (participant_1_id = $pid OR participant_2_id = $pid) LIMIT 1");
                if ($w && $w->next()) {
                    $opp = (int)$w->a === $pid ? (int)$w->b : (int)$w->a;
                    return Success("Nobody had fought in round $cur yet, so it was paired again with $nm in: "
                        . ($opp > 0 ? "$nm meets " . $this->participantName($opp) . '.' : "$nm has the bye."));
                }
            }
        }
        if ($cur >= $last) {
            return InvalidParameter("The last round of this Swiss is already under way, so $nm would have no matches. Nobody was added.");
        }
        return Success("$nm joins from round " . ($cur + 1) . ", paired once round $cur is finished.");
    }

    public function AddParticipant($request)
    {
        // Legend status: refuse new participation by a Legend (upstream 2eaa0a702).
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        // IDOR guard: the target bracket must belong to the claimed tournament.
        $_bidChk = (int)($request['BracketId'] ?? 0);
        $_tidChk = (int)($request['TournamentId'] ?? 0);
        if (valid_id($_bidChk)) {
            $_bchk = $this->q(
                "SELECT tournament_id, status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid LIMIT 1",
                [':bid' => $_bidChk]
            );
            if (!$_bchk || !$_bchk->next() || (int)$_bchk->tournament_id !== $_tidChk) {
                return InvalidParameter(null, 'Bracket does not belong to this tournament.');
            }
            // Same rule as RemoveParticipant/AssignToBracket: entrants may only
            // join a bracket still in setup, so a complete/finalized result can't be altered.
            // A running Points or Swiss bracket also takes a new entrant (late entry).
            $_lateOk = $_bchk->status === 'active' && self::takesLateEntrants((string)$_bchk->method);
            if ($_bchk->status !== 'setup' && $_bchk->status !== '' && !$_lateOk) {
                return InvalidParameter(self::addRefusal((string)$_bchk->status, (string)$_bchk->method));
            }
        }

        $hasAlias   = strlen(trim($request['Alias']   ?? '')) > 0;
        $hasMundane = valid_id($request['MundaneId']  ?? 0);
        $hasMembers = !empty($request['Members']);
        if (!$hasAlias && !$hasMundane && !$hasMembers) {
            return InvalidParameter('Participant requires an Alias, MundaneId, or Members');
        }
        // Compute participant_number BEFORE the insert and serialize the
        // SELECT MAX + INSERT inside a transaction so two concurrent registrations
        // can't both grab the same MAX+1 and a crash between save() and the number
        // assignment can't leave a row stuck at 0.
        $_tid  = (int)$request['TournamentId'];
        $_mid  = (int)($request['MundaneId'] ?? 0);
        [$_park, $_kingdom] = $this->resolveHomeScope(
            $_mid,
            (int)($request['ParkId'] ?? 0),
            (int)($request['KingdomId'] ?? 0)
        );
        // One checked transaction (tnTransaction): a statement that fails or a deadlock
        // rolls everything back and retries, so a rolled-back add is never reported as
        // saved and leaves no team or roster rows behind.
        $out = $this->tnTransaction($_tid, function () use ($request, $_tid, $_mid, $_park, $_kingdom) {
            $_bidNow = (int)$request['BracketId'];
            $_isTeam = !valid_id($_mid) && !empty($request['Members']);
            $_late   = '';
            if (valid_id($_bidNow)) {
                $_bnow = $this->q("SELECT status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $_bidNow");
                $_st   = ($_bnow && $_bnow->next()) ? (string)$_bnow->status : '';
                $_meth = (string)($_bnow->method ?? '');
                if ($_st === 'active' && self::takesLateEntrants($_meth)) {
                    $_late = $_meth;
                } elseif (!in_array($_st, ['setup', ''], true)) {
                    return InvalidParameter(self::addRefusal($_st, $_meth));
                }
                // Same rule as registration: a typed name may not sit beside a linked player
                // of the same name (two linked players may share one).
                if (!$_isTeam) {
                    $_aliasT = trim((string)($request['Alias'] ?? ''));
                    $_taken = $this->registrantNameClash($_tid, $_mid, $_aliasT);
                    if ($_taken > 0) {
                        return InvalidParameter($_aliasT . ' is already registered as #' . $_taken
                            . '. If this is a different fighter, give them a different alias.');
                    }
                }
                // Already in this bracket: say so (the insert would only hit the unique key).
                $_dup = $this->bracketEntrantClash($_tid, $_bidNow, $_mid, trim((string)($request['Alias'] ?? '')), $_isTeam ? $request['Members'] : []);
                if ($_dup !== '') {
                    return InvalidParameter($_dup);
                }
            }
            $ent = $this->insertBracketEntrant($_tid, $_bidNow, [
                'MundaneId' => $_mid,
                'Alias'     => $request['Alias'] ?? '',
                'UnitId'    => (int)($request['UnitId'] ?? 0),
                'ParkId'    => $_park,
                'KingdomId' => $_kingdom,
                'IsTeam'    => $_isTeam,
            ]);
            $_pnum = $ent['ParticipantNumber'];
            if (!empty($ent['Duplicate'])) {
                $_who = trim((string)($request['Alias'] ?? ''));
                return InvalidParameter(($_who !== '' ? $_who : 'This fighter') . ' is already in this bracket.');
            }
            if (!valid_id($ent['ParticipantId'])) {
                return ProcessingError(null, self::TN_NOT_SAVED);
            }
            $_pid = $ent['ParticipantId'];

            if ($_isTeam) {
                // Team participant — create durable team record then link members
                $_tid2  = (int)$this->Participant->tournament_id;
                $_bid2  = (int)$this->Participant->bracket_id;
                $_pid2  = (int)$this->Participant->participant_id;
                // Read before ensureTeam: it reuses $this->Participant for the team's
                // registration row, after which ->alias no longer holds this entrant's name.
                $_tname = (string)$this->Participant->alias;
                // Auto-register the team at the tournament level (find-or-create the
                // registration team) and reuse its tournament-stable team_number so the
                // per-bracket "Add Team" flow coexists with tournament-level team management.
                $_treg = $this->ensureTeam($_tid2, ['Name' => $_tname, 'Members' => $request['Members']]);
                // ensureTeam returns an error response on a one-player-one-team violation
                // (a present non-zero Status): returned, it rolls the whole add back.
                if (isset($_treg['Status']) && (int)$_treg['Status'] !== 0) {
                    return $_treg;
                }
                $_tnum2 = (int)$_treg['TeamNumber'];
                $this->q(
                    "INSERT INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number)"
                    . " VALUES (:tid2, :bid2, :pid2, :tname, :tnum2)",
                    [':tid2' => $_tid2, ':bid2' => $_bid2, ':pid2' => $_pid2, ':tname' => $_tname, ':tnum2' => $_tnum2]
                );
                $_team_id = (int)$this->db->GetLastInsertId();
                if (!valid_id($_team_id)) {
                    return InvalidParameter(null, 'Team record could not be created.');
                }
                foreach ($request['Members'] as $member) {
                    $_mid2 = (int)$member['MundaneId'];
                    if (!valid_id($_mid2)) {
                        continue;
                    }
                    // Roster row in new team tables
                    $this->q(
                        "INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id)"
                        . " VALUES (:team_id, :mid2, :tid2)",
                        [":team_id" => $_team_id, ":mid2" => $_mid2, ":tid2" => $_tid2]
                    );
                    // Also keep ork_participant_mundane populated for backwards-compat queries
                    $this->Player->clear();
                    $this->Player->participant_id = $_pid2;
                    $this->Player->mundane_id     = $_mid2;
                    $this->Player->tournament_id  = $_tid2;
                    $this->Player->bracket_id     = $_bid2;
                    $this->txSave($this->Player);
                }
                // Snapshot team warrior_level / griffon_level as the sum of member
                // levels at time of registration.
                $memberMids = array_map(fn ($m) => (int)$m['MundaneId'], $request['Members']);
                $this->snapshotParticipantLevels($_pid2, $memberMids, $this->fetchAwardsForMundanes($memberMids));
            }
            // Late entry into a running Points or Swiss bracket: seeded last; Swiss pairs
            // them from the next round nobody has fought in. A refusal rolls the add back.
            $_note = '';
            if ($_late !== '') {
                $_join = $this->lateEntrantJoin($_bidNow, $_tid, (int)$_pid, $_late);
                if ((int)($_join['Status'] ?? 1) !== 0) {
                    return $_join;
                }
                $_note = (string)($_join['Detail'] ?? '');
            }
            $this->tnSetupEvent($_tid, $_bidNow, 'roster_changed', [
                'bracket_id'     => $_bidNow,
                'participant_id' => (int)$_pid,
                'late'           => $_late !== '',
            ], $request);
            return Success(['ParticipantId' => (int)$_pid, 'ParticipantNumber' => (int)$_pnum, 'Note' => $_note]);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        return $out;
    }

    public function GetParticipants($request)
    {
        if (!valid_id($request['BracketId'] ?? 0) && !valid_id($request['TournamentId'] ?? 0)) {
            return InvalidParameter('BracketId or TournamentId required');
        }
        $where = $this->buildFilterWhere($request, 'p');

        // Determine bracket type (team vs individual) so we can collapse rows correctly.
        // Callers that already know the type can pass BracketType to skip this lookup.
        $bracketParticipants = 'individual';
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!empty($request['BracketType'])) {
            $bracketParticipants = $request['BracketType'];
        } elseif (valid_id($bracket_id)) {
            $br = $this->q(
                "SELECT participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id LIMIT 1"
            );
            if ($br && $br->size() > 0 && $br->next()) {
                $bracketParticipants = $br->participants;
            }
        }

        // Main row query — no correlated award subqueries; awards batched below.
        // p.* includes warrior_level (used for seeding on team brackets too).
        $sql = "SELECT p.*, m.persona, pm.mundane_id, k.name AS kingdom_name,
					COALESCE(park.name, mpark.name) AS park_name,
					u.name AS unit_name
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
						LEFT JOIN " . DB_PREFIX . "mundane m ON pm.mundane_id = m.mundane_id
							LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = m.park_id
					LEFT JOIN " . DB_PREFIX . "unit u ON p.unit_id = u.unit_id
					LEFT JOIN " . DB_PREFIX . "park park ON p.park_id = park.park_id
					LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
				WHERE 1 $where
				ORDER BY (COALESCE(p.seed, 0) <= 0), p.seed, p.participant_id";
        $r = $this->q($sql);
        $participants = [];
        $mids = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $mid = (int)$r->mundane_id;
                if ($mid > 0) {
                    $mids[$mid] = true;
                }
                $participants[] = [
                    'ParticipantId' => (int)$r->participant_id,
                    'TournamentId'  => (int)$r->tournament_id,
                    'BracketId'     => (int)$r->bracket_id,
                    'Alias'         => $r->alias,
                    'UnitId'        => (int)$r->unit_id,
                    'ParkId'        => (int)$r->park_id,
                    'KingdomId'     => (int)$r->kingdom_id,
                    'Persona'       => $r->persona,
                    'MundaneId'     => $mid,
                    'KingdomName'   => $r->kingdom_name,
                    'ParkName'      => $r->park_name,
                    'UnitName'      => $r->unit_name,
                    'WarriorCount'  => 0,
                    'WarriorRank'   => 0,
                    'IsWarlord'     => false,
                    'IsKnightSword' => false,
                    'Seed'          => (int)$r->seed,
                    'ParticipantNumber' => (int)$r->participant_number,
                    'Eliminated'    => (int)$r->eliminated,
                    'BracketSide'   => $r->bracket_side,
                    'WarriorLevel'  => (int)$r->warrior_level,
                    'GriffonLevel'  => (int)$r->griffon_level,
                    'Status'        => $r->status,
                ];
            }
        }

        // Batched award lookup: one query for all mundane_ids on the page,
        // joined back into the participant rows in PHP.
        // Skipped for team brackets: those rows are collapsed below and use the
        // team's warrior_level snapshot / per-member teamRoster levels, never these
        // individual award fields (all tnParticipantPills() reads are guarded by !IsTeam).
        if ($bracketParticipants !== 'team' && !empty($mids)) {
            $awards_map = $this->fetchAwardsForMundanes(array_keys($mids));
            foreach ($participants as &$participant) {
                $mid = (int)$participant['MundaneId'];
                if ($mid > 0 && isset($awards_map[$mid])) {
                    $participant['WarriorCount']  = $awards_map[$mid]['warrior_count'];
                    $participant['WarriorRank']   = $awards_map[$mid]['warrior_rank'];
                    $participant['IsWarlord']     = $awards_map[$mid]['is_warlord'];
                    $participant['IsKnightSword'] = $awards_map[$mid]['is_knight_sword'];
                }
            }
            unset($participant);
        }

        // Team brackets: collapse N duplicate rows (one per member from the LEFT JOIN
        // on ork_participant_mundane) into one row per participant, then attach a
        // Members[] roster via the shared teamRoster() helper.
        if ($bracketParticipants === 'team') {
            $byPid = [];
            foreach ($participants as $row) {
                $pid = (int)$row['ParticipantId'];
                if (!isset($byPid[$pid])) {
                    $row['IsTeam']    = true;
                    $row['MundaneId'] = 0;
                    $row['Members']   = [];
                    $byPid[$pid] = $row;
                }
            }
            // Populate Members[] from the shared teamRoster() helper.
            $roster = $this->teamRoster($bracket_id);
            foreach ($byPid as $pid => &$teamRow) {
                $teamRow['Members'] = $roster[$pid] ?? [];
            }
            unset($teamRow);
            $participants = array_values($byPid);
        }

        // DraftSeat: where each entrant sits in their bracket's Quick Bracket draft.
        $rowsByBracket = [];
        foreach ($participants as $p) {
            $rowsByBracket[(int)$p['BracketId']][] = $p;
        }
        $draftSeats = [];
        foreach ($rowsByBracket as $rows) {
            $draftSeats += array_flip(self::quick_seat_map($rows));
        }
        foreach ($participants as $i => $p) {
            $participants[$i]['DraftSeat'] = $draftSeats[(int)$p['ParticipantId']] ?? 0;
        }
        return Success($participants);
    }

    /**
     * GetRegistrants($request)
     * Returns the tournament roster of individuals: one row per registration
     * (ork_participant rows with bracket_id IS NULL, participant_number > 0). Team
     * identity rows carry number 0; a registration row that shares its number with a
     * team's bracket entrant (left by the per-bracket Add Team flow before it stopped
     * registering the team name as a person) is a team too, so it is skipped. Decorated with award/warrior pills and a
     * Brackets[] list of which brackets each registrant is assigned to (matched
     * by the tournament-stable participant_number).
     */
    public function GetRegistrants($request)
    {
        $tid = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }

        $sql = "SELECT p.*, m.persona, pm.mundane_id, k.name AS kingdom_name,
					COALESCE(park.name, mpark.name) AS park_name, u.name AS unit_name
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					LEFT JOIN " . DB_PREFIX . "mundane m ON pm.mundane_id = m.mundane_id
					LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = m.park_id
					LEFT JOIN " . DB_PREFIX . "unit u ON p.unit_id = u.unit_id
					LEFT JOIN " . DB_PREFIX . "park park ON p.park_id = park.park_id
					LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
				WHERE p.tournament_id = $tid AND p.bracket_id IS NULL AND p.participant_number > 0
					AND NOT EXISTS (SELECT 1 FROM " . DB_PREFIX . "participant_teams pt
						JOIN " . DB_PREFIX . "participant tp ON tp.participant_id = pt.participant_id
						WHERE pt.tournament_id = p.tournament_id AND pt.bracket_id IS NOT NULL
						  AND tp.participant_number = p.participant_number)
				ORDER BY p.participant_number";
        $r = $this->q($sql);
        $regs = [];
        $byNum = [];
        $mids = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $mid = (int)$r->mundane_id;
                if ($mid > 0) {
                    $mids[$mid] = true;
                }
                $row = [
                    'ParticipantId'     => (int)$r->participant_id,
                    'TournamentId'      => (int)$r->tournament_id,
                    'ParticipantNumber' => (int)$r->participant_number,
                    'Alias'             => $r->alias,
                    'UnitId'            => (int)$r->unit_id,
                    'ParkId'            => (int)$r->park_id,
                    'KingdomId'         => (int)$r->kingdom_id,
                    'Persona'           => $r->persona,
                    'MundaneId'         => $mid,
                    'KingdomName'       => $r->kingdom_name,
                    'ParkName'          => $r->park_name,
                    'UnitName'          => $r->unit_name,
                    'WarriorLevel'      => (int)$r->warrior_level,
                    'GriffonLevel'      => (int)$r->griffon_level,
                    'WarriorCount'      => 0, 'WarriorRank' => 0,
                    'IsWarlord'         => false, 'IsKnightSword' => false,
                    'Status'            => $r->status,
                    'Brackets'          => [],
                ];
                $regs[] = $row;
                $byNum[(int)$r->participant_number] = count($regs) - 1;
            }
        }
        if (!empty($mids)) {
            $awards_map = $this->fetchAwardsForMundanes(array_keys($mids));
            foreach ($regs as &$rg) {
                $mid = (int)$rg['MundaneId'];
                if ($mid > 0 && isset($awards_map[$mid])) {
                    $rg['WarriorCount']  = $awards_map[$mid]['warrior_count'];
                    $rg['WarriorRank']   = $awards_map[$mid]['warrior_rank'];
                    $rg['IsWarlord']     = $awards_map[$mid]['is_warlord'];
                    $rg['IsKnightSword'] = $awards_map[$mid]['is_knight_sword'];
                }
            }
            unset($rg);
        }
        if (!empty($byNum)) {
            $br = $this->q(
                "SELECT p.participant_number AS num, b.bracket_id AS bid, b.style AS style
				 FROM " . DB_PREFIX . "participant p
				 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
				 WHERE p.tournament_id = $tid AND p.bracket_id IS NOT NULL"
            );
            if ($br && $br->size() > 0) {
                while ($br->next()) {
                    $num = (int)$br->num;
                    if (isset($byNum[$num])) {
                        $regs[$byNum[$num]]['Brackets'][] = ['BracketId' => (int)$br->bid, 'BracketStyle' => $br->style];
                    }
                }
            }
        }
        return Success($regs);
    }

    /**
     * teamRoster($bracketId)
     * Returns a map of participant_id => Members[] for all teams in a bracket.
     * Members[] contains MundaneId, Persona, ParkName, WarriorLevel.
     * Shared by GetParticipants and GetStandings to avoid duplicating the join.
     */
    private function teamRoster(int $bracketId): array
    {
        $r = $this->q(
            "SELECT pt.participant_id AS participant_id, ptm.mundane_id AS mundane_id,
			        mn.persona AS persona, mpark.name AS park_name
			 FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant_team_members ptm ON ptm.team_id = pt.team_id
			 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = ptm.mundane_id
			 LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id
			 WHERE pt.bracket_id = :bid",
            [':bid' => $bracketId]
        );
        $byPid = [];
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                $pid = (int)$r->participant_id;
                $byPid[$pid][] = [
                    'MundaneId'    => (int)$r->mundane_id,
                    'Persona'      => $r->persona ?? '',
                    'ParkName'     => $r->park_name ?? '',
                    'WarriorLevel' => 0, // placeholder; filled below
                ];
            }
        }
        // Decorate each member with their individual WarriorLevel.
        $allMids = [];
        foreach ($byPid as $members) {
            foreach ($members as $m) {
                $allMids[] = $m['MundaneId'];
            }
        }
        $allMids = array_values(array_unique($allMids));
        $rosterAwards = !empty($allMids) ? $this->fetchAwardsForMundanes($allMids) : [];
        foreach ($byPid as $pid => &$members) {
            foreach ($members as &$m) {
                $rmid = $m['MundaneId'];
                $m['WarriorLevel'] = isset($rosterAwards[$rmid])
                    ? $this->warriorLevelFromAwards($rosterAwards[$rmid]) : 0;
            }
            unset($m);
        }
        unset($members);
        return $byPid;
    }

    /**
     * Maps a single award-row (from fetchAwardsForMundanes) to the 0–12
     * warrior level used for seeding. Extracted to avoid repeating the
     * mapping in AddParticipant (individual), AddParticipant (team), and
     * teamRoster().
     */
    private function warriorLevelFromAwards(array $a): int
    {
        if (!empty($a['is_knight_sword'])) {
            return 12;
        }
        if (!empty($a['is_warlord'])) {
            return 11;
        }
        return min(10, (int)($a['warrior_rank'] ?? 0));
    }

    /**
     * Maps a single award-row (from fetchAwardsForMundanes) to the 0–11
     * griffon level. Mirrors warriorLevelFromAwards but the Griffin ladder
     * has no Knight-of-the-Sword equivalent, so it tops out at Master Griffin (11).
     */
    private function griffonLevelFromAwards(array $a): int
    {
        if (!empty($a['is_master_griffin'])) {
            return 11;
        }
        return min(10, (int)($a['griffon_rank'] ?? 0));
    }

    /**
     * Snapshot warrior_level / griffon_level onto a participant row as the sum of the given
     * mundanes' levels (one id for an individual, the roster for a team), read from an awards
     * map prefetched by fetchAwardsForMundanes. Mundanes absent from the map count as 0.
     */
    private function snapshotParticipantLevels(int $participant_id, array $mundane_ids, array $awards): void
    {
        $warrior = 0;
        $griffon = 0;
        foreach ($mundane_ids as $mid) {
            if (isset($awards[$mid])) {
                $warrior += $this->warriorLevelFromAwards($awards[$mid]);
                $griffon += $this->griffonLevelFromAwards($awards[$mid]);
            }
        }
        $this->q(
            "UPDATE " . DB_PREFIX . "participant SET warrior_level = :lvl, griffon_level = :glvl WHERE participant_id = :pid",
            [':lvl' => $warrior, ':glvl' => $griffon, ':pid' => $participant_id]
        );
    }

    /**
     * Batched award decoration: returns a map keyed by mundane_id with
     * warrior_count, warrior_rank, is_warlord, is_knight_sword. Replaces
     * the per-row correlated subqueries that GetParticipants/GetStandings
     * used to fire (4 subqueries × N rows).
     */
    private function fetchAwardsForMundanes(array $mundane_ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $mundane_ids)));
        $ids = array_filter($ids, fn ($x) => $x > 0);
        $out = [];
        if (empty($ids)) {
            return $out;
        }
        $id_list = implode(',', $ids);
        // Warrior ladder: 27 = Order of the Warrior (rank/count), 12 = Warlord, 20 = Sword Knight.
        // Griffin ladder: 33 = Order of the Griffin (rank/count), 11 = Master Griffin.
        $r = $this->q(
            "SELECT mundane_id, award_id, IFNULL(MAX(`rank`), 0) AS rnk, COUNT(*) AS cnt
			 FROM " . DB_PREFIX . "awards
			 WHERE mundane_id IN ($id_list)
			   AND award_id IN (11, 12, 20, 27, 33)
			   AND revoked = 0
			 GROUP BY mundane_id, award_id"
        );
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                $mid = (int)$r->mundane_id;
                if (!isset($out[$mid])) {
                    $out[$mid] = [
                        'warrior_count' => 0, 'warrior_rank' => 0, 'is_warlord' => false, 'is_knight_sword' => false,
                        'griffon_count' => 0, 'griffon_rank' => 0, 'is_master_griffin' => false,
                    ];
                }
                $aid = (int)$r->award_id;
                $cnt = (int)$r->cnt;
                $rnk = (int)$r->rnk;
                if ($aid === 27) {
                    $out[$mid]['warrior_count'] = $cnt;
                    $out[$mid]['warrior_rank']  = $rnk;
                } elseif ($aid === 12) {
                    $out[$mid]['is_warlord'] = $cnt > 0;
                } elseif ($aid === 20) {
                    $out[$mid]['is_knight_sword'] = $cnt > 0;
                } elseif ($aid === 33) {
                    $out[$mid]['griffon_count'] = $cnt;
                    $out[$mid]['griffon_rank']  = $rnk;
                } elseif ($aid === 11) {
                    $out[$mid]['is_master_griffin'] = $cnt > 0;
                }
            }
        }
        return $out;
    }

    /**
     * deleteTeamRows($whereColumn, $id)
     * Removes participant_team_members (via join) and participant_teams rows for a
     * given owning column. $whereColumn is a fixed internal literal; $id is an int.
     */
    private function deleteTeamRows(string $whereColumn, int $id): void
    {
        $this->q('DELETE ptm FROM ' . DB_PREFIX . 'participant_team_members ptm'
            . ' INNER JOIN ' . DB_PREFIX . 'participant_teams pt ON ptm.team_id = pt.team_id'
            . ' WHERE pt.' . $whereColumn . ' = ' . $id);
        $this->q('DELETE FROM ' . DB_PREFIX . 'participant_teams WHERE ' . $whereColumn . ' = ' . $id);
    }

    /** Deletes one entrant row with its player links and team records (inside a tnTransaction). */
    private function deleteEntrant(int $tournament_id, int $participant_id): void
    {
        if (!valid_id($participant_id)) {
            return;
        }
        $this->deleteTeamRows('participant_id', $participant_id);
        $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $participant_id");
        $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $participant_id AND tournament_id = $tournament_id");
    }

    /**
     * How the bulk roster moves open: refuseBracket, then a bracket still in setup and of the
     * right kind, and a list of numbers ($listKey: ParticipantNumbers or TeamNumbers). Fills
     * $nums with each positive number once, in the order given.
     */
    private function refuseRosterMove($request, string $listKey, string $verb, &$tournament_id, &$bracket_id, &$nums): ?array
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        $list = is_array($request[$listKey] ?? null) ? array_map('intval', $request[$listKey]) : [];
        $nums = array_values(array_unique(array_filter($list, fn ($n) => $n > 0)));
        if (!$nums) {
            return InvalidParameter("$listKey required");
        }
        $kind = $listKey === 'TeamNumbers' ? 'team' : 'individual';
        $b = $this->q("SELECT participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        if ($verb === 'assigned' && $b && $b->next() && $b->participants !== $kind) {
            return InvalidParameter("This bracket is not " . ($kind === 'team' ? 'a team' : 'an individual') . " bracket.");
        }
        return $this->refuseUnlessSetup($bracket_id, ($kind === 'team' ? 'Teams' : 'Participants') . " can only be $verb");
    }

    /** Refusal once the bracket has left setup. Asked again inside the transaction: it may have started meanwhile. */
    private function refuseUnlessSetup(int $bracket_id, string $rule): ?array
    {
        return in_array($this->bracketStatusNow($bracket_id), ['setup', ''], true) ? null
            : InvalidParameter("$rule while the bracket is in setup.");
    }

    public function RemoveParticipant($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $participant_id = (int)($request['ParticipantId'] ?? 0);
        $tournament_id  = (int)($request['TournamentId']  ?? 0);
        if (!valid_id($participant_id)) {
            return InvalidParameter('ParticipantId required');
        }
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        // Verify participant belongs to the authorized tournament before deleting
        $check = $this->q('SELECT participant_id, bracket_id, participant_number FROM ' . DB_PREFIX . 'participant WHERE participant_id = ' . $participant_id . ' AND tournament_id = ' . $tournament_id);
        if (!$check || !$check->next()) {
            return InvalidParameter('Participant not found in this tournament');
        }

        // A registration row is the person's (or team's) place in the whole tournament: remove
        // it with their bracket entries, under the rules that go with that.
        if ($check->bracket_id === null) {
            $out  = null;
            $pnum = (int)$check->participant_number;
            $team = $this->q("SELECT team_number FROM " . DB_PREFIX . "participant_teams WHERE participant_id = $participant_id AND bracket_id IS NULL");
            if ($pnum > 0) {
                $out = $this->RemoveRegistrant(['ParticipantNumber' => $pnum] + $request);
            } elseif ($team && $team->next()) {
                $out = $this->RemoveRegisteredTeam(['TeamNumber' => (int)$team->team_number] + $request);
            }
            if ($out !== null) {
                return (int)($out['Status'] ?? 1) === 0 ? Success($participant_id) : $out;
            }
        }

        // If this participant is assigned to a bracket, that bracket must still be in setup —
        // same guard UnassignFromBracket enforces. Deleting an entrant from a bracket that has
        // begun play would orphan match references.
        $p_bid = ($check->bracket_id !== null) ? (int)$check->bracket_id : 0;
        return $this->tnTransaction($tournament_id, function () use ($participant_id, $tournament_id, $p_bid, $request) {
            if ($p_bid > 0 && ($refusal = $this->refuseUnlessSetup($p_bid, 'Participants can only be removed'))) {
                return $refusal;
            }
            $this->deleteEntrant($tournament_id, $participant_id);
            if ($p_bid > 0) {
                $this->tnEmitEvent($tournament_id, $p_bid, 'participant_removed', [
                    'bracket_id'     => $p_bid,
                    'participant_id' => $participant_id,
                ], $request);
            }
            return Success($participant_id);
        });
    }

    /**
     * Bulk-assign tournament registrants to a bracket. Each registrant is identified
     * by its tournament-stable participant_number; for each one not already in the
     * bracket, clone the registration row into a per-bracket entrant row (carrying the
     * warrior_level snapshot) and copy its individual player link. Allowed only while
     * the bracket is in 'setup'. Teams are not handled here (team brackets use their
     * own per-bracket roster flow).
     */
    public function AssignToBracket($request)
    {
        if ($refusal = $this->refuseRosterMove($request, 'ParticipantNumbers', 'assigned', $tid, $bid, $nums)) {
            return $refusal;
        }
        // Legend status: a registrant who is now a Legend may not enter another bracket.
        $numList = implode(',', $nums);
        $legendRefusal = $this->refuseLegendRows(
            "SELECT participant_id FROM " . DB_PREFIX . "participant
			 WHERE tournament_id = $tid AND bracket_id IS NULL AND participant_number IN ($numList)"
        );
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        return $this->tnTransaction($tid, function () use ($nums, $tid, $bid, $request) {
            $assigned = [];
            if ($refusal = $this->refuseUnlessSetup($bid, 'Participants can only be assigned')) {
                return $refusal;
            }
            $numList = implode(',', $nums);
            // Numbers already in this bracket are skipped (set-based existence check).
            $existing = [];
            $ex = $this->q("SELECT participant_number FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND bracket_id = $bid AND participant_number IN ($numList)");
            if ($ex) {
                while ($ex->next()) {
                    $existing[(int)$ex->participant_number] = true;
                }
            }
            $todo = array_values(array_filter($nums, fn ($n) => !isset($existing[$n])));

            if (!empty($todo)) {
                $todoList = implode(',', $todo);
                // Clone the registration rows (bracket_id IS NULL) into this bracket in one
                // INSERT...SELECT, carrying the warrior_level + griffon_level snapshots.
                // INSERT IGNORE + UNIQUE(tournament_id, bracket_id, participant_number) makes
                // this atomic vs. a concurrent request: a collision inserts 0 rows (benign skip).
                $this->q(
                    "INSERT IGNORE INTO " . DB_PREFIX . "participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level)
						 SELECT tournament_id, $bid, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level
						 FROM " . DB_PREFIX . "participant
						 WHERE tournament_id = $tid AND bracket_id IS NULL AND participant_number IN ($todoList)"
                );
                // Copy the individual player links (mundane) for the just-cloned rows. The new
                // entrant id is mapped from its source by the shared participant_number: the
                // source is the unique registration row (bracket_id IS NULL) and the clone is
                // unique per (tournament_id, bracket_id, participant_number).
                $this->q(
                    "INSERT INTO " . DB_PREFIX . "participant_mundane (participant_id, mundane_id, tournament_id, bracket_id)
						 SELECT newp.participant_id, pm.mundane_id, $tid, $bid
						 FROM " . DB_PREFIX . "participant newp
						 JOIN " . DB_PREFIX . "participant srcp
						   ON srcp.tournament_id = $tid AND srcp.bracket_id IS NULL AND srcp.participant_number = newp.participant_number
						 JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = srcp.participant_id
						 WHERE newp.tournament_id = $tid AND newp.bracket_id = $bid AND newp.participant_number IN ($todoList)"
                );
                // Read back the assigned ids for the response, reported in request order.
                $map = [];
                $rr = $this->q("SELECT participant_id, participant_number FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND bracket_id = $bid AND participant_number IN ($todoList)");
                if ($rr) {
                    while ($rr->next()) {
                        $map[(int)$rr->participant_number] = (int)$rr->participant_id;
                    }
                }
                foreach ($nums as $n) {
                    if (!isset($existing[$n]) && isset($map[$n])) {
                        $assigned[] = ['ParticipantNumber' => $n, 'ParticipantId' => $map[$n]];
                    }
                }
            }
            if ($assigned) {
                $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'assigned' => count($assigned)], $request);
            }
            return Success(['Assigned' => $assigned]);
        });
    }

    /**
     * Bulk-remove registrants from a bracket by participant_number. Deletes the
     * per-bracket entrant rows (and their player links / team rows) but leaves the
     * tournament-level registration row intact. Allowed only while the bracket is
     * in 'setup'.
     */
    public function UnassignFromBracket($request)
    {
        if ($refusal = $this->refuseRosterMove($request, 'ParticipantNumbers', 'removed', $tid, $bid, $nums)) {
            return $refusal;
        }

        return $this->tnTransaction($tid, function () use ($nums, $tid, $bid, $request) {
            if ($refusal = $this->refuseUnlessSetup($bid, 'Participants can only be removed')) {
                return $refusal;
            }
            $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'unassigned' => count($nums)], $request);
            foreach ($nums as $num) {
                $pids = [];
                $rows = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND bracket_id = $bid AND participant_number = $num");
                if ($rows && $rows->size() > 0) {
                    while ($rows->next()) {
                        $pids[] = (int)$rows->participant_id;
                    }
                }
                foreach ($pids as $pid) {
                    $this->deleteEntrant($tid, $pid);
                }
            }
            return Success(true);
        });
    }

    public function RegisterTeam($request)
    {
        // Legend status: refuse new participation by a Legend (upstream 2eaa0a702).
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $name = trim($request['Name'] ?? '');
        $members = is_array($request['Members'] ?? null) ? $request['Members'] : [];
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }
        if ($name === '') {
            return InvalidParameter('Team name required');
        }
        $hasMember = false;
        foreach ($members as $m) {
            if (valid_id($m['MundaneId'] ?? 0)) {
                $hasMember = true;
                break;
            }
        }
        if (!$hasMember) {
            return InvalidParameter('A team needs at least one member');
        }
        // One checked transaction: a failed statement or deadlock rolls the whole team back
        // (and retries), so a team is never reported registered without its rows.
        $out = $this->tnTransaction($tid, function () use ($tid, $name, $members, $request) {
            $res = $this->ensureTeam($tid, ['Name' => $name, 'Members' => $members]);
            // ensureTeam returns an error response on a one-player-one-team violation —
            // surface it unchanged (returned, it rolls the transaction back). Success returns a
            // bare ['TeamNumber'=>..] array with no Status key; the error path is
            // InvalidParameter() (Status=4), so a present, non-zero Status is the discriminator.
            if (isset($res['Status']) && (int)$res['Status'] !== 0) {
                return $res;
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['team_number' => (int)$res['TeamNumber']], $request);
            return Success($res);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        return $out;
    }

    public function GetRegisteredTeams($request)
    {
        $tid = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }

        // Registration teams (bracket_id IS NULL), with their identity participant row.
        // INNER JOIN through the live identity row (same tournament) so orphaned team rows
        // whose participant no longer exists never surface as phantom teams.
        $r = $this->q(
            "SELECT pt.team_id, pt.team_number, pt.participant_id, pt.name,
			        p.warrior_level, p.griffon_level
			 FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant p ON p.participant_id = pt.participant_id AND p.tournament_id = pt.tournament_id
			 WHERE pt.tournament_id = $tid AND pt.bracket_id IS NULL
			 ORDER BY pt.team_number"
        );
        $teams = [];
        $byNum = [];
        $teamIdToIdx = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $row = [
                    'TeamId'        => (int)$r->team_id,
                    'TeamNumber'    => (int)$r->team_number,
                    'ParticipantId' => (int)$r->participant_id,
                    'Name'          => $r->name,
                    'WarriorLevel'  => (int)$r->warrior_level,
                    'GriffonLevel'  => (int)$r->griffon_level,
                    'Members'       => [],
                    'Brackets'      => [],
                ];
                $teams[] = $row;
                $byNum[(int)$r->team_number] = count($teams) - 1;
                $teamIdToIdx[(int)$r->team_id] = count($teams) - 1;
            }
        }
        if (empty($teams)) {
            return Success([]);
        }

        // Members per registration team.
        $teamIds = array_map(fn ($t) => $t['TeamId'], $teams);
        $inIds   = implode(',', array_map('intval', $teamIds));
        $mids = [];
        $rosterByTeam = [];
        $mr = $this->q(
            "SELECT ptm.team_id, ptm.mundane_id, mn.persona, mpark.name AS park_name
			 FROM " . DB_PREFIX . "participant_team_members ptm
			 LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = ptm.mundane_id
			 LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id
			 WHERE ptm.team_id IN ($inIds)"
        );
        if ($mr && $mr->size() > 0) {
            while ($mr->next()) {
                $mid = (int)$mr->mundane_id;
                if ($mid > 0) {
                    $mids[$mid] = true;
                }
                $rosterByTeam[(int)$mr->team_id][] = [
                    'MundaneId' => $mid, 'Persona' => $mr->persona ?? '',
                    'ParkName' => $mr->park_name ?? '', 'WarriorLevel' => 0,
                ];
            }
        }
        $awards = !empty($mids) ? $this->fetchAwardsForMundanes(array_keys($mids)) : [];
        foreach ($rosterByTeam as $teamId => $mList) {
            foreach ($mList as $idx => $m) {
                $mid = $m['MundaneId'];
                $mList[$idx]['WarriorLevel'] = isset($awards[$mid]) ? $this->warriorLevelFromAwards($awards[$mid]) : 0;
            }
            if (isset($teamIdToIdx[$teamId])) {
                $teams[$teamIdToIdx[$teamId]]['Members'] = $mList;
            }
        }

        // Bracket assignments per team_number (non-null bracket team rows joined to bracket).
        $br = $this->q(
            "SELECT pt.team_number AS num, b.bracket_id AS bid, b.style AS style
			 FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "participant p ON p.participant_id = pt.participant_id AND p.tournament_id = pt.tournament_id
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id AND b.tournament_id = pt.tournament_id
			 WHERE pt.tournament_id = $tid AND pt.bracket_id IS NOT NULL"
        );
        if ($br && $br->size() > 0) {
            while ($br->next()) {
                $num = (int)$br->num;
                if (isset($byNum[$num])) {
                    $teams[$byNum[$num]]['Brackets'][] = ['BracketId' => (int)$br->bid, 'BracketStyle' => $br->style];
                }
            }
        }
        return Success($teams);
    }

    public function AssignTeamToBracket($request)
    {
        if ($refusal = $this->refuseRosterMove($request, 'TeamNumbers', 'assigned', $tid, $bid, $nums)) {
            return $refusal;
        }
        // Legend status: a team with a Legend on its roster may not enter another bracket.
        $numList = implode(',', $nums);
        $legendRefusal = $this->refuseLegendRows(
            "SELECT participant_id FROM " . DB_PREFIX . "participant_teams
			 WHERE tournament_id = $tid AND bracket_id IS NULL AND team_number IN ($numList)"
        );
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        return $this->tnTransaction($tid, function () use ($nums, $tid, $bid, $request) {
            $assigned = [];
            if ($refusal = $this->refuseUnlessSetup($bid, 'Teams can only be assigned')) {
                return $refusal;
            }
            $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'teams' => count($nums)], $request);
            foreach ($nums as $num) {
                $ex = $this->q("SELECT team_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND bracket_id=$bid AND team_number=$num LIMIT 1");
                if ($ex && $ex->next() && valid_id($ex->team_id)) {
                    continue;
                }
                $src = $this->q("SELECT team_id, participant_id, name FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND team_number=$num AND bracket_id IS NULL LIMIT 1");
                if (!$src || !$src->next() || !valid_id($src->team_id)) {
                    continue;
                }
                $srcTeamId = (int)$src->team_id;
                $srcPid    = (int)$src->participant_id;
                $teamName  = $src->name;
                $this->q(
                    "INSERT INTO " . DB_PREFIX . "participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level)
					 SELECT tournament_id, $bid, alias, unit_id, park_id, kingdom_id, participant_number, warrior_level, griffon_level
					 FROM " . DB_PREFIX . "participant WHERE participant_id = $srcPid"
                );
                $newPid = (int)$this->db->GetLastInsertId();
                if (!valid_id($newPid)) {
                    return InvalidParameter('Team assignment failed.');
                }
                // INSERT IGNORE + UNIQUE(tournament_id, bracket_id, team_number) makes the
                // check-then-insert atomic: if a concurrent request already assigned this
                // team, the collision inserts 0 rows — drop the orphan participant clone
                // created just above and skip cleanly.
                $tins = $this->q(
                    "INSERT IGNORE INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number)
					 VALUES (:tid, :bid, :pid, :name, :num)",
                    [':tid' => $tid, ':bid' => $bid, ':pid' => $newPid, ':name' => $teamName, ':num' => $num]
                );
                if (!$tins || (int)$tins->Size() < 1) {
                    $this->q("DELETE FROM " . DB_PREFIX . "participant WHERE participant_id = $newPid");
                    continue;
                }
                $newTeamId = (int)$this->db->GetLastInsertId();
                if (!valid_id($newTeamId)) {
                    return InvalidParameter('Team assignment failed.');
                }
                $rows = $this->q("SELECT mundane_id FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $srcTeamId");
                if ($rows && $rows->size() > 0) {
                    $mids = [];
                    while ($rows->next()) {
                        $mids[] = (int)$rows->mundane_id;
                    }
                    foreach ($mids as $mid) {
                        if (!valid_id($mid)) {
                            continue;
                        }
                        $this->q(
                            "INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id) VALUES (:t, :m, :tid)",
                            [':t' => $newTeamId, ':m' => $mid, ':tid' => $tid]
                        );
                        $this->Player->clear();
                        $this->Player->participant_id = $newPid;
                        $this->Player->mundane_id     = $mid;
                        $this->Player->tournament_id  = $tid;
                        $this->Player->bracket_id     = $bid;
                        $this->txSave($this->Player);
                    }
                }
                $assigned[] = ['TeamNumber' => $num, 'TeamId' => $newTeamId, 'ParticipantId' => $newPid];
            }
            return Success(['Assigned' => $assigned]);
        });
    }

    public function UnassignTeamFromBracket($request)
    {
        if ($refusal = $this->refuseRosterMove($request, 'TeamNumbers', 'removed', $tid, $bid, $nums)) {
            return $refusal;
        }
        return $this->tnTransaction($tid, function () use ($nums, $tid, $bid, $request) {
            if ($refusal = $this->refuseUnlessSetup($bid, 'Teams can only be removed')) {
                return $refusal;
            }
            $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'teams' => count($nums)], $request);
            foreach ($nums as $num) {
                $rows = $this->q("SELECT team_id, participant_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND bracket_id=$bid AND team_number=$num");
                if ($rows && $rows->size() > 0) {
                    $pairs = [];
                    while ($rows->next()) {
                        $pairs[] = [(int)$rows->team_id, (int)$rows->participant_id];
                    }
                    foreach ($pairs as $pr) {
                        [$teamId, $pid] = $pr;
                        $this->deleteTeamRows('team_id', $teamId);
                        $this->deleteEntrant($tid, $pid);
                    }
                }
            }
            return Success(true);
        });
    }

    public function UpdateTeam($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid  = (int)($request['TournamentId'] ?? 0);
        $num  = (int)($request['TeamNumber'] ?? 0);
        $name = trim($request['Name'] ?? '');
        $members = is_array($request['Members'] ?? null) ? $request['Members'] : [];
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and TeamNumber required');
        }
        if ($name === '') {
            return InvalidParameter('Team name required');
        }
        // Roster edits blocked when the team is in a non-setup bracket; rename always allowed.
        $lock = $this->q(
            "SELECT COUNT(*) AS c FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id
			 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND b.status <> 'setup'"
        );
        $locked = ($lock && $lock->next() && (int)$lock->c > 0);
        // Legend status: refuse adding a Legend to the roster. One already on it stays, so
        // the rest of the team can still be edited. A locked roster ignores Members.
        if (!$locked) {
            $current = [];
            $cr = $this->q(
                "SELECT tm.mundane_id FROM " . DB_PREFIX . "participant_teams pt
				 JOIN " . DB_PREFIX . "participant_team_members tm ON tm.team_id = pt.team_id
				 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND pt.bracket_id IS NULL"
            );
            if ($cr) {
                while ($cr->next()) {
                    $current[(int)$cr->mundane_id] = true;
                }
            }
            $added = array_filter($members, fn ($m) => !isset($current[(int)($m['MundaneId'] ?? 0)]));
            $legendRefusal = $this->refuseLegendEntrants(['Members' => $added]);
            if ($legendRefusal !== null) {
                return $legendRefusal;
            }
        }
        return $this->tnTransaction($tid, function () use ($tid, $num, $name, $members, $locked, $request) {
            // Every bracket holding this team refreshes on other screens (name and roster).
            $tb = $this->q("SELECT DISTINCT bracket_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id = $tid AND team_number = $num AND bracket_id IS NOT NULL");
            $teamBids = [];
            while ($tb && $tb->next()) {
                $teamBids[] = (int)$tb->bracket_id;
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['team_number' => $num], $request);
            foreach ($teamBids as $tbid) {
                $this->tnSetupEvent($tid, $tbid, 'roster_changed', ['bracket_id' => $tbid, 'team_number' => $num], $request);
            }
            if ($locked) {
                $this->q("UPDATE " . DB_PREFIX . "participant_teams SET name = :n WHERE tournament_id = :t AND team_number = :num", [':n' => $name, ':t' => $tid, ':num' => $num]);
                $this->q(
                    "UPDATE " . DB_PREFIX . "participant p
					 JOIN " . DB_PREFIX . "participant_teams pt ON pt.participant_id = p.participant_id
					 SET p.alias = :n WHERE pt.tournament_id = :t AND pt.team_number = :num",
                    [':n' => $name, ':t' => $tid, ':num' => $num]
                );
                return Success(['TeamNumber' => $num, 'RosterLocked' => true]);
            }
            // Not locked: re-run ensureTeam (updates name + replaces registration roster).
            $res = $this->ensureTeam($tid, ['Name' => $name, 'Members' => $members, 'TeamNumber' => $num]);
            // One-player-one-team violation: surface unchanged (returned, it rolls back).
            // (Success is a bare array with no Status key; the error path is InvalidParameter()
            // with Status=4, so a present, non-zero Status is the reliable error discriminator.)
            if (isset($res['Status']) && (int)$res['Status'] !== 0) {
                return $res;
            }
            // Propagate name + roster to setup-bracket entrant team rows for this number.
            $setupRows = $this->q(
                "SELECT pt.team_id, pt.participant_id, pt.bracket_id FROM " . DB_PREFIX . "participant_teams pt
				 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id
				 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND b.status = 'setup'"
            );
            $targets = [];
            if ($setupRows && $setupRows->size() > 0) {
                while ($setupRows->next()) {
                    $targets[] = [(int)$setupRows->team_id, (int)$setupRows->participant_id, (int)$setupRows->bracket_id];
                }
            }
            $srcMids = [];
            foreach ($members as $m) {
                $mid = (int)($m['MundaneId'] ?? 0);
                if (valid_id($mid)) {
                    $srcMids[] = $mid;
                }
            }
            foreach ($targets as $tg) {
                list($teamId, $pid, $bid) = $tg;
                $this->q("UPDATE " . DB_PREFIX . "participant SET alias = :n WHERE participant_id = :p", [':n' => $name, ':p' => $pid]);
                $this->q("UPDATE " . DB_PREFIX . "participant_teams SET name = :n WHERE team_id = :t", [':n' => $name, ':t' => $teamId]);
                $this->q("DELETE FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $teamId");
                $this->q("DELETE FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                foreach ($srcMids as $mid) {
                    $this->q("INSERT IGNORE INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id) VALUES (:t,:m,:tid)", [':t' => $teamId, ':m' => $mid, ':tid' => $tid]);
                    $this->Player->clear();
                    $this->Player->participant_id = $pid;
                    $this->Player->mundane_id = $mid;
                    $this->Player->tournament_id = $tid;
                    $this->Player->bracket_id = $bid;
                    $this->txSave($this->Player);
                }
            }
            return Success(['TeamNumber' => $num, 'RosterLocked' => false]);
        });
    }

    public function RemoveRegisteredTeam($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $num = (int)($request['TeamNumber'] ?? 0);
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and TeamNumber required');
        }
        return $this->tnTransaction($tid, function () use ($tid, $num, $request) {
            // Checked under the tournament lock: a bracket may have started meanwhile.
            $lock = $this->q(
                "SELECT COUNT(*) AS c FROM " . DB_PREFIX . "participant_teams pt
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = pt.bracket_id
			 WHERE pt.tournament_id = $tid AND pt.team_number = $num AND b.status NOT IN ('setup', '')"
            );
            if ($lock && $lock->next() && (int)$lock->c > 0) {
                return InvalidParameter('This team is in a bracket that has started. Remove it from that bracket first.');
            }
            $rows = $this->q("SELECT team_id, participant_id, bracket_id FROM " . DB_PREFIX . "participant_teams WHERE tournament_id=$tid AND team_number=$num");
            $pairs = [];
            $bids = [];
            if ($rows && $rows->size() > 0) {
                while ($rows->next()) {
                    $pairs[] = [(int)$rows->team_id, (int)$rows->participant_id];
                    if ((int)$rows->bracket_id > 0) {
                        $bids[(int)$rows->bracket_id] = true;
                    }
                }
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['team_number' => $num, 'removed' => true], $request);
            foreach (array_keys($bids) as $rbid) {
                $this->tnSetupEvent($tid, $rbid, 'roster_changed', ['bracket_id' => $rbid, 'team_number' => $num, 'removed' => true], $request);
            }
            foreach ($pairs as $pr) {
                [$teamId, $pid] = $pr;
                $this->deleteTeamRows('team_id', $teamId);
                $this->deleteEntrant($tid, $pid);
            }
            return Success(true);
        });
    }

    /**
     * Tournament-level registration (individual). Creates the registration row
     * (bracket_id IS NULL) via ensureRegistrant; re-registering the same person
     * reuses the existing registration rather than creating a duplicate, and a name
     * already on the roster is refused when either entry has no linked player.
     * Saves run in tnTransaction, so two simultaneous posts cannot both insert.
     */
    public function RegisterParticipant($request)
    {
        // Legend status: refuse new participation by a Legend (upstream 2eaa0a702).
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }

        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }
        $hasAlias   = strlen(trim($request['Alias'] ?? '')) > 0;
        $hasMundane = valid_id($request['MundaneId'] ?? 0);
        if (!$hasAlias && !$hasMundane) {
            return InvalidParameter('Registration requires an Alias or MundaneId');
        }
        $mid   = (int)($request['MundaneId'] ?? 0);
        $alias = trim($request['Alias'] ?? '');
        return $this->tnTransaction($tid, function () use ($tid, $mid, $alias, $request) {
            $taken = $this->registrantNameClash($tid, $mid, $alias);
            if ($taken > 0) {
                return InvalidParameter($alias . ' is already registered as #' . $taken
                    . '. If this is a different fighter, give them a different alias.');
            }
            $reg = $this->ensureRegistrant($tid, [
                'MundaneId' => $mid,
                'Alias'     => $alias,
                'UnitId'    => (int)($request['UnitId'] ?? 0),
                'ParkId'    => (int)($request['ParkId'] ?? 0),
                'KingdomId' => (int)($request['KingdomId'] ?? 0),
            ]);
            if (empty($reg['AlreadyRegistered'])) {
                $this->tnSetupEvent($tid, 0, 'roster_changed', ['participant_number' => (int)$reg['ParticipantNumber']], $request);
            }
            return Success($reg);
        });
    }

    /**
     * The roster number already using $alias when the new entry and the existing one
     * cannot be told apart (either has no linked player). 0 when there is no clash:
     * two different linked players may share a name, and a person already on the
     * roster is left to ensureRegistrant, which reuses their registration.
     */
    private function registrantNameClash(int $tournament_id, int $mundane_id, string $alias): int
    {
        if ($alias === '') {
            return 0;
        }
        if ($mundane_id > 0) {
            $own = $this->q(
                "SELECT participant_id FROM " . DB_PREFIX . "participant_mundane
				 WHERE tournament_id = $tournament_id AND mundane_id = $mundane_id LIMIT 1"
            );
            if ($own && $own->next()) {
                return 0;
            }
        }
        // An unlinked entry only clashes with a linked one here: unlinked + unlinked is the
        // same registration, which ensureRegistrant returns as AlreadyRegistered.
        $other = $mundane_id > 0 ? 'pm.mundane_id IS NULL' : 'pm.mundane_id IS NOT NULL';
        $r = $this->q(
            "SELECT p.participant_number FROM " . DB_PREFIX . "participant p
			 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
			 WHERE p.tournament_id = $tournament_id AND p.bracket_id IS NULL AND p.participant_number > 0
			   AND p.alias = :a AND $other
			 ORDER BY p.participant_number LIMIT 1",
            [':a' => $alias]
        );
        return ($r && $r->next()) ? (int)$r->participant_number : 0;
    }

    /**
     * Remove a registrant entirely (registration row plus any bracket rows
     * sharing the participant_number). Blocked if the person is in any bracket
     * that has left 'setup' (active/complete/finalized) -- they must be removed
     * from that bracket first. Mirrors RemoveParticipant's multi-table cleanup
     * (deleteTeamRows + participant_mundane + participant) for each row.
     */
    public function RemoveRegistrant($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $num = (int)($request['ParticipantNumber'] ?? 0);
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and ParticipantNumber required');
        }

        return $this->tnTransaction($tid, function () use ($tid, $num, $request) {
            // Checked under the tournament lock: a bracket may have started meanwhile.
            $lock = $this->q(
                "SELECT COUNT(*) AS c FROM " . DB_PREFIX . "participant p
			 JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
			 WHERE p.tournament_id = $tid AND p.participant_number = $num AND b.status NOT IN ('setup', '')"
            );
            if ($lock && $lock->next() && (int)$lock->c > 0) {
                return InvalidParameter('This participant is in a bracket that has started. Remove them from that bracket first.');
            }
            $pids = [];
            $bids = [];
            $rows = $this->q("SELECT participant_id, bracket_id FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND participant_number = $num");
            if ($rows && $rows->size() > 0) {
                while ($rows->next()) {
                    $pids[] = (int)$rows->participant_id;
                    if ((int)$rows->bracket_id > 0) {
                        $bids[(int)$rows->bracket_id] = true;
                    }
                }
            }
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['participant_number' => $num, 'removed' => true], $request);
            foreach (array_keys($bids) as $rbid) {
                $this->tnSetupEvent($tid, $rbid, 'roster_changed', ['bracket_id' => $rbid, 'participant_number' => $num, 'removed' => true], $request);
            }
            foreach ($pids as $pid) {
                $this->deleteEntrant($tid, $pid);
            }
            return Success(true);
        });
    }

    /**
     * LinkRegistrant($request)
     * Links an entrant registered by name only (no ORK player) to their ORK player: the
     * registration row and every bracket row with the same number get the player link, so
     * results reach the player's profile. The entrant keeps their name. Refused when the
     * entrant is already linked, the player is already on this roster, or is a Legend.
     * Request: Token, TournamentId, ParticipantNumber, MundaneId.
     * Returns Success(['ParticipantNumber', 'MundaneId', 'Persona']).
     */
    public function LinkRegistrant($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $num = (int)($request['ParticipantNumber'] ?? 0);
        $mid = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($tid) || $num <= 0 || !valid_id($mid)) {
            return InvalidParameter('TournamentId, ParticipantNumber and MundaneId required');
        }
        $legendRefusal = $this->refuseLegendEntrants(['MundaneId' => $mid]);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }
        $pr = $this->q("SELECT persona FROM " . DB_PREFIX . "mundane WHERE mundane_id = $mid LIMIT 1");
        if (!$pr || !$pr->next()) {
            return InvalidParameter('Player not found.');
        }
        $persona = trim((string)$pr->persona);
        [$park, $kingdom] = $this->resolveHomeScope($mid, 0, 0);
        $awards = $this->fetchAwardsForMundanes([$mid]);

        return $this->tnTransaction($tid, function () use ($tid, $num, $mid, $persona, $park, $kingdom, $awards, $request) {
            $rows = [];
            $r = $this->q("SELECT p.participant_id, p.bracket_id, b.status AS bstatus FROM " . DB_PREFIX . "participant p
				LEFT JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
				WHERE p.tournament_id = $tid AND p.participant_number = $num");
            while ($r && $r->next()) {
                $rows[] = [(int)$r->participant_id, $r->bracket_id !== null ? (int)$r->bracket_id : 0, (string)$r->bstatus];
            }
            if (!$rows) {
                return InvalidParameter('Participant not found in this tournament.');
            }
            $ids = implode(',', array_map(fn ($x) => $x[0], $rows));
            $linked = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant_mundane WHERE participant_id IN ($ids) LIMIT 1");
            if ($linked && $linked->next()) {
                return InvalidParameter('#' . $num . ' is already linked to an ORK player.');
            }
            $dup = $this->q("SELECT p.participant_number FROM " . DB_PREFIX . "participant p
				JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
				WHERE p.tournament_id = $tid AND pm.mundane_id = $mid AND p.participant_number > 0 LIMIT 1");
            if ($dup && $dup->next()) {
                return InvalidParameter(($persona !== '' ? $persona : 'This player') . ' is already registered as #' . (int)$dup->participant_number . '.');
            }
            foreach ($rows as [$pid, $bid, $bstatus]) {
                $this->q("INSERT INTO " . DB_PREFIX . "participant_mundane (participant_id, mundane_id, tournament_id, bracket_id)
					VALUES ($pid, $mid, $tid, " . ($bid > 0 ? $bid : 'NULL') . ")");
                // The level snapshot drives seeding, so only rows not yet drawn take the player's.
                if ($bid === 0 || in_array($bstatus, ['setup', ''], true)) {
                    $this->snapshotParticipantLevels($pid, [$mid], $awards);
                }
            }
            // Home park and kingdom, where the name-only entry had none.
            $this->q("UPDATE " . DB_PREFIX . "participant SET park_id = :pk, kingdom_id = :k
				WHERE tournament_id = :t AND participant_number = :n AND park_id = 0", [':pk' => $park, ':k' => $kingdom, ':t' => $tid, ':n' => $num]);
            $this->tnSetupEvent($tid, 0, 'roster_changed', ['participant_number' => $num, 'linked' => $mid], $request);
            foreach ($rows as [$pid, $bid]) {
                if ($bid > 0) {
                    $this->tnSetupEvent($tid, $bid, 'roster_changed', ['bracket_id' => $bid, 'participant_id' => $pid, 'linked' => $mid], $request);
                }
            }
            return Success(['ParticipantNumber' => $num, 'MundaneId' => $mid, 'Persona' => $persona]);
        });
    }

    /** Display name of a participant: alias, else the linked player's persona. */
    private function participantName(int $participant_id): string
    {
        $r = $this->q("SELECT COALESCE(NULLIF(p.alias, ''), (SELECT mnd.persona FROM " . DB_PREFIX . "participant_mundane pm
					JOIN " . DB_PREFIX . "mundane mnd ON mnd.mundane_id = pm.mundane_id
					WHERE pm.participant_id = p.participant_id ORDER BY pm.mundane_id LIMIT 1)) AS nm
				FROM " . DB_PREFIX . "participant p WHERE p.participant_id = $participant_id");
        $n = ($r && $r->next()) ? trim((string)$r->nm) : '';
        return $n !== '' ? $n : 'This fighter';
    }

    /**
     * UpdateAlias($request)
     * Renames a participant's alias. Because each bracket keeps its own copy of a
     * participant row, the rename propagates to every row sharing this person's
     * tournament-wide participant_number, so the alias stays consistent across all
     * brackets. Falls back to the single row when no stable number is assigned.
     * Request: Token, TournamentId, BracketId, ParticipantId, Alias
     */
    public function UpdateAlias($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        if (!valid_id($participant_id)) {
            return InvalidParameter('ParticipantId required');
        }

        $alias = trim($request['Alias'] ?? '');
        if ($alias === '') {
            return InvalidParameter('Alias cannot be empty.');
        }
        if (mb_strlen($alias) > 100) {
            $alias = mb_substr($alias, 0, 100);
        }

        // Confirm the participant belongs to this bracket/tournament and grab its
        // tournament-wide participant_number (stable per person across brackets).
        $row = $this->q(
            "SELECT participant_number FROM " . DB_PREFIX . "participant
			 WHERE participant_id = :pid AND bracket_id = :bid AND tournament_id = :tid LIMIT 1",
            [':pid' => $participant_id, ':bid' => $bracket_id, ':tid' => $tournament_id]
        );
        if (!$row || !$row->next()) {
            return InvalidParameter('Participant not found in this bracket.');
        }
        $pnum = (int)$row->participant_number;

        // Rename every row sharing this participant_number in the tournament so the
        // alias stays consistent across brackets. Fall back to the single row when no
        // stable number is assigned (legacy/edge rows with participant_number = 0).
        return $this->tnTransaction($tournament_id, function () use ($request, $pnum, $alias, $tournament_id, $participant_id, $bracket_id) {
            // Two entrants must stay distinguishable: a name another entrant already uses is
            // refused when either of the two has no linked player (two different linked
            // players may share a name, as at registration).
            if ($pnum > 0) {
                $own = $this->q("SELECT pm.mundane_id FROM " . DB_PREFIX . "participant_mundane pm
					JOIN " . DB_PREFIX . "participant p ON p.participant_id = pm.participant_id
					WHERE p.tournament_id = $tournament_id AND p.participant_number = $pnum LIMIT 1");
                $linked = ($own && $own->next());
                $other = $this->q(
                    "SELECT p.participant_number, MAX(pm.mundane_id) AS mid FROM " . DB_PREFIX . "participant p
					 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					 WHERE p.tournament_id = :tid AND p.participant_number > 0 AND p.participant_number <> :pnum
					   AND LOWER(TRIM(p.alias)) = LOWER(:a)
					 GROUP BY p.participant_number ORDER BY p.participant_number",
                    [':tid' => $tournament_id, ':pnum' => $pnum, ':a' => $alias]
                );
                while ($other && $other->next()) {
                    if (!$linked || (int)$other->mid <= 0) {
                        return InvalidParameter($alias . ' is already the name of #' . (int)$other->participant_number
                            . '. Give this fighter a different name.');
                    }
                }
            }
            if ($pnum > 0) {
                $this->q(
                    "UPDATE " . DB_PREFIX . "participant SET alias = :alias
					 WHERE tournament_id = :tid AND participant_number = :pnum",
                    [':alias' => $alias, ':tid' => $tournament_id, ':pnum' => $pnum]
                );
            } else {
                $this->q(
                    "UPDATE " . DB_PREFIX . "participant SET alias = :alias WHERE participant_id = :pid",
                    [':alias' => $alias, ':pid' => $participant_id]
                );
            }
            $this->tnEmitEvent($tournament_id, $bracket_id, 'alias_updated', [
                'participant_id' => $participant_id,
                'alias'          => $alias,
            ], $request);
            return Success(['ParticipantId' => $participant_id, 'Alias' => $alias]);
        });
    }
}
