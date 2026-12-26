<?php

/** Part of Tournament (class.Tournament.php). Seeding and pairing: quick brackets, the draw of every format, clearing it, pools to a final. */
trait TournamentDraw
{
    /**
     * Quick Bracket final seed order. Seeded entrants keep their seat (a duplicate seed goes to
     * the lower participant id); seed-0 entrants — added the long way — fill the lowest empty
     * seats by participant id; then gaps close. $rows: list of ['ParticipantId'=>int,'Seed'=>int].
     * Returns participant ids, top seed first. Pure (no DB, no token), hence the underscore
     * name: the JSON service refuses '_' methods.
     */
    public static function quick_seed_order(array $rows): array
    {
        return array_values(self::quick_seat_map($rows));
    }

    /**
     * Quick Bracket draft seat map (seat => participant id, ascending) before gaps close;
     * same rows and seat rules as quick_seed_order. GetParticipants serves it as DraftSeat.
     */
    private static function quick_seat_map(array $rows): array
    {
        usort($rows, fn ($a, $b) => (int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
        $seats    = [];
        $unseeded = [];
        foreach ($rows as $row) {
            $s = (int)$row['Seed'];
            if ($s > 0 && !isset($seats[$s])) {
                $seats[$s] = (int)$row['ParticipantId'];
            } else {
                $unseeded[] = (int)$row['ParticipantId'];
            }
        }
        $s = 1;
        foreach ($unseeded as $pid) {
            while (isset($seats[$s])) {
                $s++;
            }
            $seats[$s] = $pid;
        }
        ksort($seats);
        return $seats;
    }

    /**
     * Quick Bracket: an individual, manually seeded single/double-elim bracket with the defaults
     * below plus draw_size, which makes the UI render it as an empty seeded draft draw.
     * Request: Token, TournamentId, Method (single|double), DrawSize (4|8|12|16|24|32),
     * Style (optional weapon style; defaults to Open Weapons, validated by AddBracket).
     */
    public function CreateQuickBracket($request)
    {
        $style     = trim((string)($request['Style'] ?? ''));
        $method    = (string)($request['Method'] ?? '');
        $draw_size = (int)($request['DrawSize'] ?? 0);
        if (!in_array($method, ['single', 'double'], true)) {
            return InvalidParameter(null, 'Quick brackets are single or double elimination.');
        }
        if (!in_array($draw_size, self::QUICK_DRAW_SIZES, true)) {
            return InvalidParameter(null, 'Invalid starting size.');
        }
        $r = $this->AddBracket([
            'Token'           => $request['Token'] ?? '',
            'TournamentId'    => (int)($request['TournamentId'] ?? 0),
            'Style'           => $style !== '' ? $style : 'Open Weapons',
            'StyleNote'       => '',
            'Method'          => $method,
            'Rings'           => 1,
            'Participants'    => 'individual',
            'Seeding'         => 'manual',
            'DurationMinutes' => 0,
            'BestOf'          => 3,
        ]);
        if ($r['Status'] != 0) {
            return $r;
        }
        $bracket_id = (int)$r['Detail'];
        // db->query never returns false: read the SQLSTATE. A missing draw_size column (migration
        // not run) leaves a plain setup bracket behind; nothing is deleted.
        $u = @$this->q(
            "UPDATE " . DB_PREFIX . "bracket SET draw_size = :ds WHERE bracket_id = :bid",
            [':ds' => $draw_size, ':bid' => $bracket_id]
        );
        if ((string)($u->__ERROR[0][1] ?? '') !== '00000') {
            return InvalidParameter(null, "Quick Bracket isn't available yet — run the draw_size migration.");
        }
        return Success($bracket_id);
    }

    /**
     * Quick Bracket: place one fighter into one seat of a draft draw. Runs the same entrant core
     * as the long-way AddParticipant (registration + entrant + player link + level snapshots),
     * then sets the seed. Request: Token, TournamentId, BracketId, Seed, MundaneId and/or Alias,
     * ActionId. A player with no Alias gets their persona.
     */
    public function QuickPlace($request)
    {
        // Legend status: refuse new participation by a Legend.
        $legendRefusal = $this->refuseLegendEntrants($request);
        if ($legendRefusal !== null) {
            return $legendRefusal;
        }
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid   = (int)($request['TournamentId'] ?? 0);
        $bid   = (int)($request['BracketId'] ?? 0);
        $seed  = (int)($request['Seed'] ?? 0);
        $mid   = (int)($request['MundaneId'] ?? 0);
        $alias = trim((string)($request['Alias'] ?? ''));
        if (!$this->bracketBelongsTo($bid, $tid)) {
            return InvalidParameter(null, 'Bracket does not belong to this tournament.');
        }
        if (!valid_id($mid) && $alias === '') {
            return InvalidParameter(null, 'Pick a player or type a name.');
        }
        if (valid_id($mid) && $alias === '') {
            // Persona only — never the player's legal name.
            $pr = $this->q(
                "SELECT persona FROM " . DB_PREFIX . "mundane WHERE mundane_id = :m LIMIT 1",
                [':m' => $mid]
            );
            $alias = ($pr && $pr->next()) ? trim((string)$pr->persona) : '';
            if ($alias === '') {
                return InvalidParameter(null, 'Player has no persona — type a name instead.');
            }
        }
        $alias = mb_substr($alias, 0, 100);
        [$park, $kingdom] = $this->resolveHomeScope($mid, 0, 0);

        return $this->tnTransaction($tid, function () use ($request, $tid, $bid, $seed, $mid, $alias, $park, $kingdom) {
            // Lock the bracket row: serializes concurrent placements into the same draft.
            $b = $this->q(
                "SELECT status, draw_size, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid FOR UPDATE",
                [':bid' => $bid]
            );
            if (!$b || !$b->next()) {
                return InvalidParameter(null, 'Bracket not found.');
            }
            if (!in_array((string)$b->status, ['setup', ''], true)) {
                return InvalidParameter(null, 'This bracket has already started.');
            }
            $draw_size = (int)$b->draw_size;
            if ($draw_size <= 0) {
                return InvalidParameter(null, 'Not a quick bracket.');
            }
            if ((string)$b->participants !== 'individual') {
                return InvalidParameter(null, 'Quick placement is for individual brackets.');
            }
            $cnt = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid", [':bid' => $bid]);
            $entrants = ($cnt && $cnt->next()) ? (int)$cnt->n : 0;
            // A full draw takes one more fighter in the next seat (the draw grows on Start).
            if ($seed < 1 || $seed > max($draw_size, $entrants + 1)) {
                return InvalidParameter(null, 'Invalid seed.');
            }
            $taken = $this->q(
                "SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid AND seed = :s LIMIT 1",
                [':bid' => $bid, ':s' => $seed]
            );
            if ($taken && $taken->next()) {
                return InvalidParameter(null, 'Seed ' . $seed . ' was just filled.');
            }
            if (valid_id($mid)) {
                $dup = $this->q(
                    "SELECT participant_id FROM " . DB_PREFIX . "participant_mundane WHERE bracket_id = :bid AND mundane_id = :m LIMIT 1",
                    [':bid' => $bid, ':m' => $mid]
                );
            } else {
                $dup = $this->q(
                    "SELECT p.participant_id FROM " . DB_PREFIX . "participant p
					 LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
					 WHERE p.bracket_id = :bid AND pm.mundane_id IS NULL AND p.alias = :a LIMIT 1",
                    [':bid' => $bid, ':a' => $alias]
                );
            }
            if ($dup && $dup->next()) {
                return InvalidParameter(null, $alias . ' is already in this bracket.');
            }

            $ent = $this->insertBracketEntrant($tid, $bid, [
                'MundaneId' => $mid,
                'Alias'     => $alias,
                'UnitId'    => 0,
                'ParkId'    => $park,
                'KingdomId' => $kingdom,
            ]);
            if (!empty($ent['Duplicate'])) {
                return InvalidParameter(null, $alias . ' is already in this bracket.');
            }
            if (!valid_id($ent['ParticipantId'])) {
                return ProcessingError(null, self::TN_NOT_SAVED);
            }
            $this->q(
                "UPDATE " . DB_PREFIX . "participant SET seed = :s WHERE participant_id = :pid",
                [':s' => $seed, ':pid' => $ent['ParticipantId']]
            );

            $seq = $this->tnEmitEvent($tid, $bid, 'participant_placed', [
                'bracket_id' => $bid,
                'seed'       => $seed,
            ], $request);
            return Success(['ParticipantId' => $ent['ParticipantId'], 'ParticipantNumber' => $ent['ParticipantNumber'], 'Seq' => $seq]);
        });
    }

    /**
     * Quick Bracket Start: normalize seeds with quick_seed_order (seed-0 long-way adds take the
     * lowest empty seats, gaps close) and run the normal generator, which sizes the draw to the
     * fighters placed and gives byes to the top seeds. Request: Token, TournamentId, BracketId, ActionId.
     */
    public function StartQuickBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid = (int)($request['TournamentId'] ?? 0);
        $bid = (int)($request['BracketId'] ?? 0);
        if (!$this->bracketBelongsTo($bid, $tid)) {
            return InvalidParameter(null, 'Bracket does not belong to this tournament.');
        }
        $rows = [];
        $r = $this->q(
            "SELECT participant_id, seed FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid",
            [':bid' => $bid]
        );
        if ($r) {
            while ($r->next()) {
                $rows[] = ['ParticipantId' => (int)$r->participant_id, 'Seed' => (int)$r->seed];
            }
        }
        // Pre-validate what GenerateMatches would reject, so a refused Start never renumbers seats.
        $br = $this->q(
            "SELECT status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid LIMIT 1",
            [':bid' => $bid]
        );
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        if (!in_array((string)$br->status, ['setup', ''], true)) {
            return InvalidParameter(null, 'This bracket has already started.');
        }
        if (count($rows) < 2) {
            return InvalidParameter('Need at least 2 participant(s)');
        }
        if ((string)$br->method === 'double' && count($rows) < 3) {
            return InvalidParameter('Double elimination requires at least 3 participants');
        }
        $order = self::quick_seed_order($rows);
        if (count($order) > 0) {
            $ro = $this->ReorderSeeds([
                'Token'        => $request['Token'] ?? '',
                'TournamentId' => $tid,
                'BracketId'    => $bid,
                'Order'        => $order,
            ]);
            if ($ro['Status'] != 0) {
                return $ro;
            }
        }
        return $this->GenerateMatches([
            'Token'        => $request['Token'] ?? '',
            'TournamentId' => $tid,
            'BracketId'    => $bid,
            'ActionId'     => $request['ActionId'] ?? '',
        ]);
    }

    /**
     * Seed order for every draw size (slots => 1-indexed seeds, consumed two at a time as
     * round-1 pairings), for clients that draw an empty or draft bracket.
     */
    public function GetSeedOrders($request = [])
    {
        $orders = [];
        for ($slots = 2; $slots <= 1024; $slots *= 2) {
            $orders[$slots] = $this->bracket_seed_order($slots);
        }
        return Success($orders);
    }

    /**
     * What generating a bracket would draw right now. Read-only.
     * Request: BracketId. Detail: Fighters (entrants drawn), LeftOut [{Name, Status}], Byes
     * (first round, elimination), Rounds (winners rounds for double), LosersRounds (double),
     * Rematches (more Swiss rounds than opponents), Refusal (why Generate would refuse, ''
     * when it would draw).
     */
    public function GetDrawPlan($request)
    {
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }
        $br = $this->q(
            "SELECT tournament_id, method, rings, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid LIMIT 1",
            [':bid' => $bracket_id]
        );
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        $method        = (string)$br->method;
        $rings         = max(1, (int)$br->rings);
        $tournament_id = (int)$br->tournament_id;
        $teams         = ((string)$br->participants === 'team');
        $pr = $this->GetParticipants(['BracketId' => $bracket_id, 'TournamentId' => $tournament_id]);
        if ($pr['Status'] != 0) {
            return $pr;
        }
        [$drawn, $out] = self::split_draw_field($method, $pr['Detail']);
        $n      = count($drawn);
        $byes   = 0;
        $rounds = 0;
        $losers = 0;
        if ($method === 'single' || $method === 'double') {
            $slots  = $this->next_power_of_two($n);
            $byes   = $slots - $n;
            $rounds = (int)round(log($slots, 2));
            $losers = $method === 'double' ? max(0, ($rounds - 1) * 2) : 0;
        } elseif ($method === 'swiss') {
            $rounds = self::swiss_round_count($rings, $n);
        } elseif ($method === 'round-robin') {
            $rounds = max(0, $n % 2 === 0 ? $n - 1 : $n);
        }
        return Success([
            'Fighters'     => $n,
            'LeftOut'      => array_map(fn ($p) => [
                'Name'   => (string)(($p['Alias'] ?? '') ?: (($p['Persona'] ?? '') ?: 'Fighter')),
                'Status' => strtolower((string)$p['Status']),
            ], $out),
            'Byes'         => $byes,
            'Rounds'       => $rounds,
            'LosersRounds' => $losers,
            'Rematches'    => $method === 'swiss' && $n >= 2 && $rounds >= $n,
            'Refusal'      => self::drawRefusal($method, $teams, $drawn, $out),
        ]);
    }

    /**
     * [drawn, leftOut]: a fighter withdrawn or disqualified before the draw (a no-show) is left
     * out of a drawn format; every other format takes the whole field.
     */
    private static function split_draw_field(string $method, array $participants): array
    {
        if (!in_array($method, ['single', 'double', 'swiss', 'round-robin'], true)) {
            return [$participants, []];
        }
        $isDrawn = fn ($p) => in_array((string)($p['Status'] ?? ''), ['active', ''], true);
        return [
            array_values(array_filter($participants, $isDrawn)),
            array_values(array_filter($participants, fn ($p) => !$isDrawn($p))),
        ];
    }

    /** Swiss rounds: the configured rings, or ceil(log2(fighters)) when rings = 1. */
    private static function swiss_round_count(int $rings, int $fighters): int
    {
        if ($rings > 1) {
            return $rings;
        }
        return $fighters > 1 ? (int)ceil(log($fighters, 2)) : 0;
    }

    /**
     * GenerateMatches($request)
     * Draws a bracket in setup and marks it active (drawBracket, in one transaction).
     *
     * Request: Token, TournamentId, BracketId, [ActionId]
     */
    public function GenerateMatches($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        return $this->drawInTransaction($tournament_id, $bracket_id, $request, false);
    }

    /**
     * RegenerateMatches($request)
     * Clears a bracket and draws it again in one transaction: when the new draw is refused
     * (too few active fighters, an empty team, ...) the matches and results there stay as
     * they were. A retry with the same ActionId returns the draw already made.
     *
     * Request: Token, TournamentId, BracketId, [ActionId]
     */
    public function RegenerateMatches($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        return $this->drawInTransaction($tournament_id, $bracket_id, $request, true);
    }

    /** Draws a bracket (after clearing it, with $clearFirst) in one transaction, then publishes it. */
    private function drawInTransaction(int $tournament_id, int $bracket_id, array $request, bool $clearFirst): array
    {
        return $this->tnTransaction($tournament_id, function () use ($tournament_id, $bracket_id, $request, $clearFirst) {
            if ($clearFirst) {
                $action_id = $this->requestActionId($request);
                if ($action_id !== null) {
                    $done = $this->q("SELECT event_id FROM " . DB_PREFIX . "tournament_event
						WHERE tournament_id = $tournament_id AND bracket_id = $bracket_id AND type = 'matches_generated' AND action_id = :aid", [':aid' => $action_id]);
                    if ($done && $done->next()) {
                        return Success($bracket_id);
                    }
                }
                // One event covers both steps: peers reload the bracket on matches_generated.
                $err = $this->clearBracketLocked($tournament_id, $bracket_id, $request);
                if ($err !== null) {
                    return $err;
                }
            }
            return $this->drawBracket($tournament_id, $bracket_id, $request);
        });
    }

    /**
     * Why a bracket cannot be drawn ('' when it can). $drawn and $leftOut: split_draw_field
     * of its GetParticipants rows. GetDrawPlan reports the same text before anyone asks.
     */
    private static function drawRefusal(string $method, bool $teams, array $drawn, array $leftOut): string
    {
        $n       = count($leftOut);
        $outNote = $n > 0 ? ' (' . $n . ' withdrawn or disqualified ' . ($n === 1 ? 'fighter is' : 'fighters are') . ' left out of the draw)' : '';
        $min     = ($method === 'points') ? 1 : 2;
        if (count($drawn) < $min) {
            return 'Need at least ' . $min . ' active participant(s)' . $outNote;
        }
        if ($method === 'double' && count($drawn) < 3) {
            return 'Double elimination requires at least 3 active participants' . $outNote;
        }
        if ($teams) {
            foreach ($drawn as $team) {
                if (empty($team['Members'])) {
                    return 'Every team must have at least one member before generating.';
                }
            }
        }
        return '';
    }

    /**
     * The draw itself, inside the caller's transaction. The bracket, its status and its roster
     * are all read here, under the lock, so a fighter added or withdrawn meanwhile, or a
     * second Generate, is seen.
     */
    private function drawBracket(int $tournament_id, int $bracket_id, array $request): array
    {
        $this->q("SELECT bracket_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id FOR UPDATE");
        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found');
        }
        if (!in_array($this->Bracket->status, ['setup', '', null])) {
            return InvalidParameter('Cannot regenerate matches for an active bracket');
        }
        $genMethod = (string)$this->Bracket->method;
        $genRings  = max(1, (int)$this->Bracket->rings);
        $genTeam   = ($this->Bracket->participants === 'team');

        $pr = $this->GetParticipants(['BracketId' => $bracket_id, 'TournamentId' => $tournament_id]);
        if ($pr['Status'] != 0) {
            return $pr;
        }
        // A fighter withdrawn or disqualified before the draw (a no-show) is left out of a
        // drawn format, so nobody is paired against an empty seat that can never be recorded.
        // They stay on the roster: set them Active and Clear + Generate to draw them in.
        [$participants, $notDrawn] = self::split_draw_field($genMethod, $pr['Detail']);
        $leftOut = count($notDrawn);
        $refusal = self::drawRefusal($genMethod, $genTeam, $participants, $notDrawn);
        if ($refusal !== '') {
            return InvalidParameter($refusal);
        }

        // Seeding
        $seeding = $this->Bracket->seeding;
        $randomDraw = false; // Swiss round 1: seeded draws pair top half v bottom half
        $seedLate = false;   // hand-ordered draw: late entrants get the next seed numbers
        if ($seeding === 'manual' || $seeding === 'glicko2-manual') {
            // Seeded entrants in seed order; a late entrant (seed 0) is drawn after them,
            // in the order they were added.
            $seedLate = true;
            usort($participants, function ($a, $b) {
                $sa = (int)$a['Seed'];
                $sb = (int)$b['Seed'];
                return (($sa <= 0) <=> ($sb <= 0)) ?: ($sa <=> $sb) ?: ((int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
            });
        } elseif ($seeding === 'warrior') {
            // Order of the Warrior seeding.
            // Teams: sorted by cumulative WarriorLevel descending (higher = seed 1).
            // Individuals: sorted by warrior_seed_rank() descending (12=Sword Knight, 0=unranked).
            if ($this->Bracket->participants === 'team') {
                usort($participants, fn ($a, $b) => (int)$b['WarriorLevel'] <=> (int)$a['WarriorLevel']);
            } else {
                usort($participants, function ($a, $b) {
                    return $this->warrior_seed_rank($b) - $this->warrior_seed_rank($a);
                });
            }
        } elseif ($seeding === 'glicko2') {
            // Performance Score seeding: order by the Glicko-2 rating snapshot, highest
            // rating = top seed. Glicko-2 ratings are stored per org unit (ork_glicko2 is
            // keyed by park/kingdom/unit/team, NOT per player), so individuals are seeded by
            // their park's Performance Score as the best available proxy. Any participant
            // without a rating falls back to a DETERMINISTIC seed order — never a shuffle —
            // so this mode can no longer silently randomize.
            $this->seedByPerformanceScore($participants);
        } elseif ($seeding === 'random-manual' && $this->seedsWereReordered($bracket_id)) {
            // Random + Manual Adjust: once a reeve has dragged the roster into an order
            // (ReorderSeeds saves it to participant.seed and logs 'seeds_reordered'),
            // that order is the draw. Never adjusted: shuffle, as plain random does.
            $seedLate = true;
            usort($participants, function ($a, $b) {
                $sa = (int)$a['Seed'];
                $sb = (int)$b['Seed'];
                return (($sa <= 0) <=> ($sb <= 0)) ?: ($sa <=> $sb) ?: ((int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
            });
        } else {
            // random, random-manual with no saved order, and any unknown mode: randomize
            shuffle($participants);
            $randomDraw = true;
        }

        // A new draw always uses the current losers-bracket drop mapping.
        $this->dropMapMemo[$bracket_id] = self::TN_DROP_MAP;

        // Delete any previously generated matches for this bracket, and the per-draw
        // flags a previous draw left behind.
        $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE bracket_id = $bracket_id");
        $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 0 WHERE bracket_id = $bracket_id");

        // #96: Re-freeze each individual entrant's warrior/griffon snapshot from current
        // awards at the moment seeding locks, using the same source as the rest of the
        // module (fetchAwardsForMundanes + warriorLevelFromAwards/griffonLevelFromAwards),
        // so standings/reports read an authoritative lock-time value rather than a stale
        // registration-time one. Teams keep their assign-time summed snapshot. This runs
        // after the in-memory seeding sort above, so it never alters seed order.
        if (!$genTeam) {
            $genMids = [];
            foreach ($participants as $gp) {
                $gmid = (int)($gp['MundaneId'] ?? 0);
                if ($gmid > 0) {
                    $genMids[$gmid] = true;
                }
            }
            if (!empty($genMids)) {
                $genAwards = $this->fetchAwardsForMundanes(array_keys($genMids));
                // Collect the frozen snapshot per participant, then flush it as a single
                // CASE-based bulk UPDATE (chunked) rather than one round trip per entrant —
                // a large field otherwise costs 128-256 sequential UPDATEs inside this tx.
                $snap = [];
                foreach ($participants as $gp) {
                    $gmid = (int)($gp['MundaneId'] ?? 0);
                    $gpid = (int)($gp['ParticipantId'] ?? 0);
                    if ($gmid <= 0 || $gpid <= 0) {
                        continue;
                    }
                    $snap[$gpid] = [
                        'wl' => isset($genAwards[$gmid]) ? (int)$this->warriorLevelFromAwards($genAwards[$gmid]) : 0,
                        'gl' => isset($genAwards[$gmid]) ? (int)$this->griffonLevelFromAwards($genAwards[$gmid]) : 0,
                    ];
                }
                // participant_id keys and level values are all (int)-cast above, so inlining
                // them here is injection-safe (mysql_real_escape_string is a no-op shim).
                foreach (array_chunk($snap, 200, true) as $chunk) {
                    $wlCase = '';
                    $glCase = '';
                    $ids    = [];
                    foreach ($chunk as $pid => $lv) {
                        $pid     = (int)$pid;
                        $wlCase .= " WHEN $pid THEN " . (int)$lv['wl'];
                        $glCase .= " WHEN $pid THEN " . (int)$lv['gl'];
                        $ids[]   = $pid;
                    }
                    $this->q(
                        "UPDATE " . DB_PREFIX . "participant
							 SET warrior_level = CASE participant_id$wlCase ELSE warrior_level END,
							     griffon_level = CASE participant_id$glCase ELSE griffon_level END
							 WHERE participant_id IN (" . implode(',', $ids) . ")"
                    );
                }
            }
        }

        // A late entrant in a hand-ordered draw (seed 0) is drawn after the seeded
        // fighters: give them the next seed numbers so their seed shows as a number.
        if ($seedLate) {
            $nextSeed = 0;
            foreach ($participants as $sp) {
                $nextSeed = max($nextSeed, (int)($sp['Seed'] ?? 0));
            }
            foreach ($participants as $sp) {
                if ((int)($sp['Seed'] ?? 0) <= 0 && (int)($sp['ParticipantId'] ?? 0) > 0) {
                    $this->q("UPDATE " . DB_PREFIX . "participant SET seed = " . (++$nextSeed) . " WHERE participant_id = " . (int)$sp['ParticipantId'] . " AND bracket_id = $bracket_id");
                }
            }
        }

        // Dispatch on method (bracket format: single, double, swiss, round-robin, ironman)
        $method = $genMethod;
        $rings  = $genRings;

        if ($method === 'single') {
            $this->generate_single_elim($bracket_id, $tournament_id, $participants);
        } elseif ($method === 'double') {
            $this->generate_double_elim($bracket_id, $tournament_id, $participants);
        } elseif ($method === 'swiss') {
            $this->generate_swiss($bracket_id, $tournament_id, $participants, $rings, $randomDraw);
        } elseif ($method === 'round-robin') {
            $this->generate_round_robin($bracket_id, $tournament_id, $participants);
        } elseif ($method === 'ironman') {
            $this->generate_ironman($bracket_id, $tournament_id, $participants, $rings);
        } elseif ($method === 'points') {
            $this->generate_points($bracket_id, $tournament_id, $participants);
        } else {
            // unknown: single elim as fallback
            $this->generate_single_elim($bracket_id, $tournament_id, $participants);
        }

        // Mark bracket active — conditional on it still being in setup. 0 affected rows means
        // a concurrent writer moved it out of setup after our lock check (belt-and-suspenders
        // against the FOR UPDATE above); treat that as a conflict and roll back.
        $flip = $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status IN ('setup','')");
        if (!$flip || $flip->size() === 0) {
            return InvalidParameter('Cannot regenerate matches for an active bracket');
        }

        // Single/double: settle byes (and any cascade) so the board opens ready to play.
        if ($method === 'single' || $method === 'double') {
            $sErr = $this->settleElimination($bracket_id, $tournament_id);
            if ($sErr !== null) {
                return InvalidParameter($sErr);
            }
        }

        $this->tnEmitEvent($tournament_id, $bracket_id, 'matches_generated', [
            'bracket_id' => $bracket_id,
            'drop_map'   => self::TN_DROP_MAP,
            'left_out'   => $leftOut,
        ], $request);
        return Success($bracket_id);
    }

    public function ClearBracketMatches($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }

        return $this->tnTransaction((int)$tournament_id, function () use ($request, $tournament_id, $bracket_id) {
            $err = $this->clearBracketLocked($tournament_id, $bracket_id, $request);
            if ($err !== null) {
                return $err;
            }
            $this->tnEmitEvent($tournament_id, $bracket_id, 'matches_cleared', [
                'bracket_id' => $bracket_id,
            ], $request);
            return Success($bracket_id);
        });
    }

    /**
     * Erases a bracket's matches and everything derived from them, and returns it to setup
     * (inside the caller's transaction). Returns null, or the refusal.
     */
    private function clearBracketLocked(int $tournament_id, int $bracket_id, $request): ?array
    {
        $bm = $this->q('SELECT method, status, duration_minutes FROM ' . DB_PREFIX . 'bracket WHERE bracket_id = ' . $bracket_id);
        $cMethod = '';
        $cStatus = '';
        $cDur    = 0;
        if ($bm && $bm->next()) {
            $cMethod = (string)$bm->method;
            $cStatus = (string)$bm->status;
            $cDur    = (int)$bm->duration_minutes * 60;
        }
        // Clearing an ironman erases every fight: never on a finalized result.
        if ($cMethod === 'ironman' && $cStatus === 'finalized') {
            return InvalidParameter('This ironman is finalized. Reopen it first if its fights really must be erased.');
        }
        // A Swiss ended early (EndSwissAfterRound) gets back the rounds it was set up
        // with: the first early end since this draw was made recorded them.
        if ($cMethod === 'swiss') {
            $ev = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE bracket_id = $bracket_id AND type = 'swiss_ended'
						AND seq > COALESCE((SELECT MAX(seq) FROM " . DB_PREFIX . "tournament_event WHERE bracket_id = $bracket_id AND type = 'matches_generated'), 0)
						ORDER BY seq ASC LIMIT 1");
            $pl = ($ev && $ev->next()) ? json_decode((string)$ev->payload, true) : null;
            if (is_array($pl) && isset($pl['rings_before'])) {
                $this->q("UPDATE " . DB_PREFIX . "bracket SET rings = " . max(1, (int)$pl['rings_before']) . " WHERE bracket_id = $bracket_id");
            }
        }
        $this->q('DELETE FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND tournament_id = ' . $tournament_id);
        // A new draw gets a fresh tie decision.
        $this->q('UPDATE ' . DB_PREFIX . 'bracket SET tiebreaker_declined = 0 WHERE bracket_id = ' . $bracket_id);
        if ($cMethod === 'ironman') {
            // The shared clock goes back to idle with the fights.
            $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', ['state' => 'idle', 'duration' => $cDur, 'elapsed' => 0, 'since' => null, 'op' => 'clear'], $request, 'timer');
        }
        // Return the bracket to setup so it can be re-generated. Ironman is
        // unaffected: RecordIronmanWin re-flips status to 'active' when the next
        // fight is recorded (see the guarded UPDATE there).
        $this->q('UPDATE ' . DB_PREFIX . 'bracket SET status = \'setup\' WHERE bracket_id = ' . $bracket_id);
        // Ironman denormalized stats are derived from matches — reset them too.
        $this->q('UPDATE ' . DB_PREFIX . 'participant SET im_wins = 0, im_current_streak = 0, im_max_streak = 0 WHERE bracket_id = ' . $bracket_id);
        return null;
    }

    // -------------------------------------------------------------------------
    // Private generation algorithms
    // -------------------------------------------------------------------------

    /**
     * populate_swiss_round($bracket_id, $tournament_id, $target_round)
     * Pairs a Swiss round into its placeholder (0 v 0) rows. Owner rules:
     *  - fighters are ranked like the standings (match points, Buchholz, Sonneborn-Berger,
     *    head-to-head, fought wins), then by seed;
     *  - bye (odd field): the lowest-ranked fighter among those with the fewest byes, so
     *    nobody gets a second bye while someone has none; a higher one of them only when
     *    that avoids a rematch the lowest would force;
     *  - pairing minimises, over the whole round: rematches first (fewest repeat meetings),
     *    then the sum of squared match-point differences, then the distance from the Dutch
     *    order inside a score group (top half v bottom half). Not first-fit.
     * Rows left over (fewer active fighters than at the draw) are voided; extra rows are
     * added when more fighters are active than the draw made room for. Only active fighters
     * are paired. Returns the number of rematches in the round (0 when none).
     * $exclude: participant ids already placed in this round (their fought matches stand);
     * the rest of the round is paired among the others.
     */
    private function populate_swiss_round($bracket_id, $tournament_id, $target_round, array $exclude = [])
    {
        $bracket_id   = (int)$bracket_id;
        $target_round = (int)$target_round;
        $ph = $this->q(
            "SELECT match_id FROM " . DB_PREFIX . "match
			 WHERE bracket_id = $bracket_id AND round = $target_round AND bracket_side = 'winners'
			   AND participant_1_id = 0 AND participant_2_id = 0 AND (result IS NULL OR result = '')
			 ORDER BY `match` + 0 ASC, match_id ASC"
        );
        $placeholders = [];
        while ($ph && $ph->next()) {
            $placeholders[] = (int)$ph->match_id;
        }
        if (!$placeholders) {
            return 0;
        }

        // Active fighters in standings order (seed breaks a shared rank).
        $table = $this->recordTable($bracket_id);
        $rows  = [];
        $pr = $this->q("SELECT participant_id, seed FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status IN ('active','')");
        while ($pr && $pr->next()) {
            if (!in_array((int)$pr->participant_id, $exclude, true)) {
                $rows[] = ['ParticipantId' => (int)$pr->participant_id, 'Seed' => (int)$pr->seed];
            }
        }
        if (count($rows) < 2 && $exclude) {
            // Only part of a round is re-paired and one fighter is left: the bye, if a row is free.
            if ($rows) {
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = " . (int)$rows[0]['ParticipantId'] . ", participant_2_id = 0, result = '1-wins', auto_resolved = 0, voided = 0 WHERE match_id = " . $placeholders[0]);
                if (count($placeholders) > 1) {
                    $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id IN (" . implode(',', array_slice($placeholders, 1)) . ")");
                }
            }
            return 0;
        }
        if (count($rows) < 2) {
            // One fighter (or none) left: nobody can be paired in this round or any later
            // one. Void the waiting rows so the bracket can finish; a reactivation clears
            // them again (swissClearLaterRounds) and they are redrawn.
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND round + 0 >= $target_round AND participant_1_id = 0 AND participant_2_id = 0 AND (result IS NULL OR result = '')");
            return 0;
        }
        $this->rankNonElim($rows, 'swiss', $table);
        $ranked = array_map(fn ($r) => (int)$r['ParticipantId'], $rows);
        $points = [];
        foreach ($rows as $r) {
            $points[(int)$r['ParticipantId']] = (int)$r['Points'];
        }
        $met = $table['met'];

        // Byes so far (a one-sided row with a result).
        $byes = [];
        $bh = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND voided = 0 AND result IS NOT NULL AND result != ''
			  AND ((participant_1_id > 0 AND participant_2_id = 0) OR (participant_1_id = 0 AND participant_2_id > 0))");
        while ($bh && $bh->next()) {
            $p = (int)$bh->a > 0 ? (int)$bh->a : (int)$bh->b;
            $byes[$p] = ($byes[$p] ?? 0) + 1;
        }
        // A round a fighter sat out entirely (a late entrant, or a return after that round was
        // all fought) counts as a bye already had, so the next bye goes to someone who was there.
        if ($target_round > 1) {
            $played = [];
            $pr2 = $this->q("SELECT participant_1_id AS a, participant_2_id AS b, round + 0 AS r FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND voided = 0 AND round + 0 < $target_round");
            while ($pr2 && $pr2->next()) {
                foreach ([(int)$pr2->a, (int)$pr2->b] as $x) {
                    if ($x > 0) {
                        $played[$x][(int)$pr2->r] = true;
                    }
                }
            }
            foreach ($ranked as $p) {
                $missed = ($target_round - 1) - count($played[$p] ?? []);
                if ($missed > 0) {
                    $byes[$p] = ($byes[$p] ?? 0) + $missed;
                }
            }
        }

        $bye_pid = null;
        if (count($ranked) % 2 !== 0) {
            $fewest = min(array_map(fn ($p) => $byes[$p] ?? 0, $ranked));
            $cands  = array_values(array_filter(array_reverse($ranked), fn ($p) => ($byes[$p] ?? 0) === $fewest));
            $best = null;
            foreach (array_slice($cands, 0, 8) as $cand) {
                $rest = array_values(array_filter($ranked, fn ($x) => $x !== $cand));
                [$pairs, $rematches] = $this->swissPairRound($rest, $points, $met);
                if ($best === null || $rematches < $best[2]) {
                    $best = [$cand, $pairs, $rematches];
                }
                if ($rematches === 0) {
                    break;
                }
            }
            [$bye_pid, $pairs, $rematches] = $best;
        } else {
            [$pairs, $rematches] = $this->swissPairRound($ranked, $points, $met);
        }

        $needed = count($pairs) + ($bye_pid !== null ? 1 : 0);
        if ($needed > count($placeholders)) {
            $mx = $this->q("SELECT MAX(CASE WHEN round = $target_round THEN `match` + 0 END) AS mm, MAX(`order`) AS mo FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
            $mm = 0;
            $mo = 0;
            if ($mx && $mx->next()) {
                $mm = (int)$mx->mm;
                $mo = (int)$mx->mo;
            }
            for ($k = count($placeholders); $k < $needed; $k++) {
                $this->insert_match($bracket_id, $tournament_id, $target_round, ++$mm, ++$mo, 0, 0, 'winners');
                $placeholders[] = (int)$this->db->GetLastInsertId();
            }
        }

        $slot = 0;
        foreach ($pairs as [$p1, $p2]) {
            $mid = $placeholders[$slot++];
            $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = " . (int)$p1 . ", participant_2_id = " . (int)$p2 . ", voided = 0 WHERE match_id = $mid");
        }
        if ($bye_pid !== null) {
            $mid = $placeholders[$slot++];
            $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $bye_pid, participant_2_id = 0, result = '1-wins', auto_resolved = 0, voided = 0 WHERE match_id = $mid");
        }
        // Rows nobody needs this round (fewer active fighters than at the draw).
        $left = array_slice($placeholders, $slot);
        if ($left) {
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id IN (" . implode(',', array_map('intval', $left)) . ")");
        }
        return $rematches;
    }

    /**
     * swissPairRound($ranked, $points, $met)
     * Best pairing of an even list of fighters (in rank order): branch and bound over
     * cost = rematches (prior meetings of each pair) >> sum of squared match-point
     * differences >> distance from the Dutch top-half v bottom-half order within a score
     * group. The squared-difference part is bounded below by pairing the rest in rank order
     * (optimal for 1-D values), which prunes almost everything once a good round is found.
     * A step budget keeps result entry fast on huge fields (the best round found is used).
     * Returns [pairs, rematch count].
     */
    private function swissPairRound(array $ranked, array $points, array $met): array
    {
        $n = count($ranked);
        if ($n < 2) {
            return [[], 0];
        }
        // Position inside the score group, and the group size, for the Dutch preference.
        $gPos = [];
        $gSize = [];
        $byPts = [];
        foreach ($ranked as $p) {
            $byPts[$points[$p] ?? 0][] = $p;
        }
        foreach ($byPts as $grp) {
            foreach ($grp as $i => $p) {
                $gPos[$p] = $i;
                $gSize[$p] = count($grp);
            }
        }
        $R = 1000000000000; // rematch weight
        $S = 1000000;       // squared point difference weight
        $pairCost = function (int $a, int $b) use ($points, $met, $gPos, $gSize, $R, $S): int {
            $pa = $points[$a] ?? 0;
            $pb = $points[$b] ?? 0;
            $c = ($met[$a][$b] ?? 0) * $R + ($pa - $pb) * ($pa - $pb) * $S;
            if ($pa === $pb) {
                $c += abs(abs($gPos[$b] - $gPos[$a]) - intdiv($gSize[$a], 2));
            }
            return $c;
        };
        $lbSq = function (array $rest) use ($points, $S): int {
            $lb = 0;
            for ($i = 0; $i + 1 < count($rest); $i += 2) {
                $d = ($points[$rest[$i]] ?? 0) - ($points[$rest[$i + 1]] ?? 0);
                $lb += $d * $d * $S;
            }
            return $lb;
        };
        $best = PHP_INT_MAX;
        $bestPairs = null;
        $budget = 60000;
        $search = function (array $rest, int $cost, array $pairs) use (&$search, &$best, &$bestPairs, &$budget, $pairCost, $lbSq) {
            if (!$rest) {
                if ($cost < $best) {
                    $best = $cost;
                    $bestPairs = $pairs;
                }
                return;
            }
            if ($budget-- <= 0 && $bestPairs !== null) {
                return;
            }
            if ($cost + $lbSq($rest) >= $best) {
                return;
            }
            $first = array_shift($rest);
            $opts = [];
            foreach ($rest as $i => $c) {
                $opts[] = [$pairCost($first, $c), $i];
            }
            usort($opts, fn ($x, $y) => ($x[0] <=> $y[0]) ?: ($x[1] <=> $y[1]));
            foreach ($opts as [$pc, $i]) {
                if ($cost + $pc >= $best) {
                    break;
                }
                $sub = $rest;
                $partner = $sub[$i];
                array_splice($sub, $i, 1);
                $pairs[] = [$first, $partner];
                $search($sub, $cost + $pc, $pairs);
                array_pop($pairs);
                if ($budget <= 0 && $bestPairs !== null) {
                    return;
                }
            }
        };
        $search(array_values($ranked), 0, []);
        $rematches = 0;
        foreach ($bestPairs ?? [] as [$a, $b]) {
            $rematches += ($met[$a][$b] ?? 0) > 0 ? 1 : 0;
        }
        return [$bestPairs ?? [], $rematches];
    }

    private function insert_match($bracket_id, $tournament_id, $round, $match_num, $order, $p1_id, $p2_id, $bracket_side = 'winners')
    {
        $p1  = (int)$p1_id;
        $p2  = (int)$p2_id;
        $this->q(
            "INSERT INTO " . DB_PREFIX . "match
			(tournament_id, bracket_id, round, `match`, `order`, participant_1_id, participant_2_id, bracket_side, created)
			VALUES (:tid, :bid, :round, :match_num, :order, :p1, :p2, :bside, NOW())",
            [':tid' => (int)$tournament_id, ':bid' => (int)$bracket_id, ':round' => (int)$round, ':match_num' => (int)$match_num, ':order' => (int)$order, ':p1' => $p1, ':p2' => $p2, ':bside' => $bracket_side]
        );
    }

    /**
     * Bulk-insert match rows via chunked multi-row INSERTs (one round-trip per ~200
     * rows) instead of one INSERT per match. Column set and per-value casting mirror
     * insert_match() exactly, so the rows written are byte-for-byte identical.
     * Each $row is an ordered tuple matching insert_match()'s argument order:
     * [$bracket_id, $tournament_id, $round, $match_num, $order, $p1_id, $p2_id, $bracket_side].
     */
    private function insert_matches_batch(array $rows)
    {
        if (empty($rows)) {
            return;
        }
        $cols = "(tournament_id, bracket_id, round, `match`, `order`, participant_1_id, participant_2_id, bracket_side, created)";
        foreach (array_chunk($rows, 200) as $chunk) {
            $placeholders = [];
            $params = [];
            $i = 0;
            foreach ($chunk as $r) {
                $placeholders[] = "(:tid$i, :bid$i, :round$i, :mnum$i, :order$i, :p1$i, :p2$i, :bside$i, NOW())";
                $params[":tid$i"]   = (int)$r[1];
                $params[":bid$i"]   = (int)$r[0];
                $params[":round$i"] = (int)$r[2];
                $params[":mnum$i"]  = (int)$r[3];
                $params[":order$i"] = (int)$r[4];
                $params[":p1$i"]    = (int)$r[5];
                $params[":p2$i"]    = (int)$r[6];
                $params[":bside$i"] = $r[7];
                $i++;
            }
            $this->q(
                "INSERT INTO " . DB_PREFIX . "match $cols VALUES " . implode(', ', $placeholders),
                $params
            );
        }
    }

    /**
     * Returns the warrior seeding rank (0-12) for a participant.
     * 12 = Sword Knight (strongest), 11 = Warlord, 1-10 = OotW rank, 0 = unranked.
     */
    private function warrior_seed_rank(array $p): int
    {
        if (!empty($p['IsKnightSword'])) {
            return 12;
        }
        if (!empty($p['IsWarlord'])) {
            return 11;
        }
        return min(10, max(0, (int)($p['WarriorRank'] ?? 0)));
    }

    /**
     * seedByPerformanceScore(&$participants)
     * Sorts $participants in place by their Glicko-2 (Performance Score) rating, highest
     * first. ork_glicko2 is keyed by org unit (no per-player row), so each participant is
     * scored by their park's overall (non-style-specific) rating. Participants with no
     * rating fall back to a deterministic Seed order, so this seeding never randomizes.
     */
    private function seedByPerformanceScore(array &$participants): void
    {
        $parkIds = [];
        foreach ($participants as $p) {
            $pid = (int)($p['ParkId'] ?? 0);
            if ($pid > 0) {
                $parkIds[$pid] = true;
            }
        }
        $ratings = [];
        if (!empty($parkIds)) {
            $idlist = implode(',', array_map('intval', array_keys($parkIds)));
            $rr = $this->q("SELECT park_id, MAX(mu) AS mu FROM " . DB_PREFIX . "glicko2
				WHERE park_id IN ($idlist) AND style_specific = 0 GROUP BY park_id");
            if ($rr) {
                while ($rr->next()) {
                    $ratings[(int)$rr->park_id] = (float)$rr->mu;
                }
            }
        }
        usort($participants, function ($a, $b) use ($ratings) {
            $ra = $ratings[(int)($a['ParkId'] ?? 0)] ?? -INF; // unrated sinks to the bottom
            $rb = $ratings[(int)($b['ParkId'] ?? 0)] ?? -INF;
            if ($ra != $rb) {
                return $rb <=> $ra;
            }               // higher rating = higher seed
            return (int)($a['Seed'] ?? 0) <=> (int)($b['Seed'] ?? 0); // deterministic fallback
        });
    }

    /**
     * Single-elimination bracket generator.
     * Pads participant list to next power-of-2 with byes (0).
     * Seeds 1 vs N, 2 vs N-1, ... pairing style.
     */
    private function generate_single_elim($bracket_id, $tournament_id, $participants)
    {
        $n     = count($participants);
        $slots = $this->next_power_of_two($n);

        // Pad with byes (byes land on the lowest seeds, opposite the top seeds).
        $pids = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        while (count($pids) < $slots) {
            $pids[] = 0;
        }

        // Round 1 via the standard recursive bracket-seed ordering so that adjacent
        // match-pairs converge correctly (seeds 1 and 2 cannot meet before the final).
        $round1_pairs = $this->build_round1_pairs($pids, $slots);

        $total_rounds = (int)round(log($slots, 2));
        $order = 1;
        $rows = [];
        for ($m = 0; $m < count($round1_pairs); $m++) {
            $rows[] = [$bracket_id, $tournament_id, 1, $m + 1, $order++,
                $round1_pairs[$m][0], $round1_pairs[$m][1], 'winners'];
        }

        // Placeholder matches for rounds 2+
        $matches_in_round = $slots / 2;
        for ($round = 2; $round <= $total_rounds; $round++) {
            $matches_in_round = $matches_in_round / 2;
            for ($m = 1; $m <= $matches_in_round; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $round, $m, $order++, 0, 0, 'winners'];
            }
        }
        $this->insert_matches_batch($rows);

        // Auto-resolve first-round byes so a non-power-of-two field advances and completes.
        $this->autoResolveElimByes($bracket_id, $tournament_id);
    }

    /**
     * Double-elimination bracket generator.
     * Winners bracket: same as single-elim.
     * Losers bracket: LR1 has same # matches as WR1, subsequent rounds halve then halve.
     * Grand Final: 1 match between winners bracket winner and losers bracket winner.
     */
    private function generate_double_elim($bracket_id, $tournament_id, $participants)
    {
        $n     = count($participants);
        $slots = $this->next_power_of_two($n);
        $pids  = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        while (count($pids) < $slots) {
            $pids[] = 0;
        }

        // Winners bracket round 1 via the standard recursive bracket-seed ordering so
        // adjacent match-pairs converge correctly (seeds 1 and 2 cannot meet early).
        $round1_pairs = $this->build_round1_pairs($pids, $slots);

        $wr_rounds  = (int)round(log($slots, 2));
        $order = 1;
        $wr1_count = count($round1_pairs);
        $rows = [];

        for ($m = 0; $m < $wr1_count; $m++) {
            $rows[] = [$bracket_id, $tournament_id, 1, $m + 1, $order++,
                $round1_pairs[$m][0], $round1_pairs[$m][1], 'winners'];
        }

        // Winners bracket rounds 2+
        $mpr = $wr1_count;
        for ($round = 2; $round <= $wr_rounds; $round++) {
            $mpr = $mpr / 2;
            for ($m = 1; $m <= $mpr; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $round, $m, $order++, 0, 0, 'winners'];
            }
        }

        // Losers bracket:
        // LBR1:  wr1_count/2 matches  — WR1 losers play each other (cross-seeded)
        // LBR2:  wr1_count/2 matches  — LBR1 winners vs WR2 losers
        // LBR3+: halves every even round until 1 match (LB Final)
        $lr_matches = (int)($wr1_count / 2);
        for ($lr_round = 1; $lr_round <= ($wr_rounds - 1) * 2; $lr_round++) {
            for ($m = 1; $m <= $lr_matches; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $lr_round, $m, $order++, 0, 0, 'losers'];
            }
            if ($lr_round % 2 === 0) {
                $lr_matches = max(1, $lr_matches / 2);
            }
        }

        // Grand final
        $rows[] = [$bracket_id, $tournament_id, 1, 1, $order, 0, 0, 'grand-final'];
        $this->insert_matches_batch($rows);

        // Auto-resolve first-round byes so a non-power-of-two field advances and completes.
        // (Byes route no loser into the losers bracket, so this only advances the present seed.)
        $this->autoResolveElimByes($bracket_id, $tournament_id);
    }

    /**
     * Swiss-system bracket generator.
     * Round 1: random pairings. Subsequent rounds: pair by score proximity.
     * Number of rounds = $rings (or ceil(log2(N)) if rings = 1).
     */
    private function generate_swiss($bracket_id, $tournament_id, $participants, $rounds, bool $randomDraw = true)
    {
        $n = count($participants);
        $rounds = self::swiss_round_count((int)$rounds, $n);

        $pids = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        $bye = ($n % 2 !== 0); // need a bye if odd

        $order = 1;
        $rows = [];
        $has_bye_match = false;
        if ($randomDraw) {
            // Round 1, random seeding: the caller shuffled the field; pair it in that order.
            if ($bye) {
                $pids[] = 0;
            }
            $pairs = array_chunk($pids, 2);
        } else {
            // Round 1, any other seeding: top half against bottom half (1 v n/2+1, 2 v n/2+2,
            // ...); in an odd field the lowest seed takes the bye.
            $byePid = $bye ? array_pop($pids) : 0;
            $half   = intdiv(count($pids), 2);
            $pairs  = [];
            for ($i = 0; $i < $half; $i++) {
                $pairs[] = [$pids[$i], $pids[$i + $half]];
            }
            if ($bye) {
                $pairs[] = [$byePid, 0];
                $pids[] = $byePid;
                $pids[] = 0;
            }
        }
        $match_num = 1;
        foreach ($pairs as $pair) {
            $p1 = $pair[0] ?? 0;
            $p2 = $pair[1] ?? 0;
            $rows[] = [$bracket_id, $tournament_id, 1, $match_num++, $order++, $p1, $p2, 'winners'];
            if ($p1 > 0 && $p2 === 0) {
                $has_bye_match = true;
            }
        }

        // Rounds 2+ are placeholder matches (pairings computed dynamically on result entry)
        for ($round = 2; $round <= $rounds; $round++) {
            $match_num = 1;
            $per_round = (int)floor(($bye ? count($pids) : $n) / 2);
            for ($m = 0; $m < $per_round; $m++) {
                $rows[] = [$bracket_id, $tournament_id, $round, $match_num++, $order++, 0, 0, 'winners'];
            }
        }
        $this->insert_matches_batch($rows);

        // Auto-complete round-1 bye matches so they count in standings from round 1.
        // Round-1 byes are the only matches with participant_1_id > 0 AND participant_2_id = 0
        // (rounds 2+ are all 0-vs-0 placeholders), so this set-based update targets exactly
        // the rows the former per-row GetLastInsertId UPDATE did.
        if ($has_bye_match) {
            $bid = (int)$bracket_id;
            $this->q(
                "UPDATE " . DB_PREFIX . "match SET result = '1-wins'
				 WHERE bracket_id = $bid AND round = 1 AND participant_1_id > 0 AND participant_2_id = 0"
            );
        }
    }

    /**
     * Round-robin generator using the circle method.
     * Produces N*(N-1)/2 matches distributed across rounds.
     */
    private function generate_round_robin($bracket_id, $tournament_id, $participants)
    {
        $n    = count($participants);
        $pids = array_map(fn ($p) => (int)$p['ParticipantId'], $participants);
        if ($n % 2 !== 0) {
            $pids[] = 0;
        } // bye

        $cnt   = count($pids);
        $fixed = $pids[0];
        $rot   = array_slice($pids, 1);
        $order = 1;
        $rows  = [];

        for ($round = 1; $round < $cnt; $round++) {
            $current = array_merge([$fixed], $rot);
            $match_num = 1;
            for ($i = 0; $i < $cnt / 2; $i++) {
                $p1 = $current[$i];
                $p2 = $current[$cnt - 1 - $i];
                if ($p1 === 0 || $p2 === 0) {
                    // Odd field: write a real bye match (participant_2_id = 0) so the Byes
                    // column in GetStandings is populated. Left unresolved so it does NOT
                    // count as a win (round-robin byes are not wins); the completion check
                    // ignores it since it requires both participants > 0.
                    $real = ($p1 !== 0) ? $p1 : $p2;
                    $rows[] = [$bracket_id, $tournament_id, $round, $match_num++, $order++, $real, 0, 'winners'];
                    continue;
                }
                $rows[] = [$bracket_id, $tournament_id, $round, $match_num++, $order++, $p1, $p2, 'winners'];
            }
            // Rotate: move last element of $rot to front
            array_unshift($rot, array_pop($rot));
        }
        $this->insert_matches_batch($rows);
    }

    /**
     * Ironman / King of the Hill generator.
     * No pre-generated matches — the bracket activates immediately and fights are
     * recorded live one by one via RecordIronmanWin().
     */
    private function generate_ironman($bracket_id, $tournament_id, $participants, $rings)
    {
        // Ironman fights are recorded live via RecordIronmanWin — no pre-generated matches.
    }

    /**
     * Points bracket: no matches are written. The scoring grid is built from
     * ork_point_score rows keyed (bracket_id, participant_id, round). The bracket
     * just needs to exist with status=active so the grid renders. The caller
     * (GenerateMatches) flips status to 'active' after this returns.
     */
    private function generate_points($bracket_id, $tournament_id, $participants)
    {
        // Intentionally empty. ork_match stays empty for Points brackets.
    }

    // Ironman bracket advancement is driven by the front-end (per-fight POST via RecordIronmanWin).

    private function next_power_of_two($n)
    {
        $p = 1;
        while ($p < $n) {
            $p *= 2;
        }
        return $p;
    }

    /**
     * Standard recursive bracket-seed ordering for a field of $slots (a power of two).
     * Returns the 1-indexed seed positions laid out so that adjacent match-pairs
     * converge correctly — i.e. the top two seeds cannot meet before the final and
     * byes (padded onto the lowest seeds) fall opposite the highest seeds. For 8
     * slots this yields [1,8,5,4,3,6,7,2] ... (seedOrder), consumed two-at-a-time as
     * round-1 match pairings.
     */
    private function bracket_seed_order($slots)
    {
        $rounds = (int)round(log(max(1, $slots), 2));
        $seeds = [1];
        for ($r = 0; $r < $rounds; $r++) {
            $next = [];
            $sum = count($seeds) * 2 + 1;
            foreach ($seeds as $s) {
                $next[] = $s;
                $next[] = $sum - $s;
            }
            $seeds = $next;
        }
        return $seeds; // 1-indexed seed positions, length $slots
    }

    /**
     * Builds round-1 [p1, p2] pairings from a seed-ordered, bye-padded participant id
     * list using the standard bracket-seed ordering (see bracket_seed_order). $pids is
     * indexed by seed-1 (index 0 = the top seed), padded to a power of two with 0 (byes).
     */
    private function build_round1_pairs(array $pids, $slots)
    {
        $order = $this->bracket_seed_order($slots);
        $pairs = [];
        for ($i = 0; $i < count($order); $i += 2) {
            $a = $order[$i] - 1;      // seed position → 0-based index into $pids
            $b = $order[$i + 1] - 1;
            $pairs[] = [$pids[$a] ?? 0, $pids[$b] ?? 0];
        }
        return $pairs;
    }

    /**
     * autoResolveElimByes($bracket_id, $tournament_id)
     * Auto-resolves every first-round elimination bye (a winners-round-1 match with
     * exactly one real participant and a 0/bye on the other side): records the win for
     * the present participant and runs the shared advancement engine so the byed seed
     * moves into round 2. Mirrors the Swiss bye auto-win so non-power-of-two single/
     * double-elim fields can complete. Standard bracket seeding guarantees byes never
     * meet each other in round 1, so a single round-1 pass is sufficient (every later
     * slot is fed by a match that produces a real winner). Runs inside the generation
     * transaction managed by GenerateMatches.
     */
    private function autoResolveElimByes($bracket_id, $tournament_id)
    {
        $r = $this->q("SELECT match_id, participant_1_id, participant_2_id
			FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round = 1
			  AND (result IS NULL OR result = '')
			  AND ((participant_1_id > 0 AND participant_2_id = 0)
			    OR (participant_1_id = 0 AND participant_2_id > 0))");
        $byes = [];
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                $byes[] = [(int)$r->match_id, (int)$r->participant_1_id, (int)$r->participant_2_id];
            }
        }
        foreach ($byes as [$mid, $p1]) {
            $res = ($p1 > 0) ? '1-wins' : '2-wins';
            $this->q("UPDATE " . DB_PREFIX . "match SET result = '$res', auto_resolved = 1
				WHERE match_id = $mid AND (result IS NULL OR result = '')");
            // loser_id is 0 for a bye, so applyAdvancement only advances the present seed
            // (no losers-bracket routing, no elimination).
            $this->applyAdvancement($bracket_id, $tournament_id, $mid);
        }
    }

    /**
     * PoolsToBracket($request)
     * Create a new single/double-elimination "playoff" bracket from the top X of an
     * Ironman bracket's standings. Reuses AddBracket (create) and GenerateMatches
     * (seed + build) rather than re-implementing them.
     *
     * Request: Token, TournamentId, BracketId (source ironman), Method (single|double),
     *          TopX (int >= 2), SeedMethod (standing|warrior|glicko2|random)
     */
    public function PoolsToBracket($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tid        = (int)($request['TournamentId'] ?? 0);
        $src        = (int)($request['BracketId']    ?? 0);
        $method     = (string)($request['Method']    ?? '');
        $topX       = (int)($request['TopX']         ?? 0);
        $seedMethod = (string)($request['SeedMethod'] ?? 'standing');

        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }
        if (!valid_id($src)) {
            return InvalidParameter('Source bracket required');
        }
        if (!in_array($method, ['single', 'double'], true)) {
            return InvalidParameter('Choose Single or Double Elimination');
        }
        if ($topX < 2) {
            return InvalidParameter('Top X must be at least 2');
        }

        // Source must be a ranked-pool bracket (ironman, round-robin, or swiss) in this
        // tournament — every one of these produces a ranked GetStandings order we can seed from.
        $poolMethods = ['ironman', 'round-robin', 'swiss'];
        $sb = $this->q("SELECT style, style_note, method, status, participants FROM " . DB_PREFIX . "bracket WHERE bracket_id = $src AND tournament_id = $tid");
        if (!$sb || !$sb->next()) {
            return InvalidParameter('Source bracket not found');
        }
        $srcMethod = (string)$sb->method;
        if (!in_array($srcMethod, $poolMethods, true)) {
            return InvalidParameter('Pools to Brackets is only available for Ironman, Round Robin, or Swiss brackets');
        }
        // The pool's order is only final once it is over.
        if (!in_array((string)$sb->status, ['complete', 'finalized'], true)) {
            return InvalidParameter('Finish the pool first: its places are not final while it is still running.');
        }
        $srcStyle = $sb->style;
        $srcTeam  = ((string)$sb->participants === 'team');
        $srcLabel = ['ironman' => 'Ironman', 'round-robin' => 'Round Robin', 'swiss' => 'Swiss'][$srcMethod] ?? 'Pool';
        // Full source label (method + the pool's own note) so sibling playoffs from
        // different pools stay distinguishable, e.g. 'Top 2 from Ironman (Pool A)'.
        $srcNote = trim((string)$sb->style_note);
        if ($srcNote !== '') {
            $srcLabel .= ' (' . $srcNote . ')';
        }

        // Ranked pool standings (GetStandings is the one ranking authority).
        $st = $this->GetStandings(['BracketId' => $src, 'TournamentId' => $tid]);
        if ($st['Status'] != 0) {
            return $st;
        }
        $rows = $st['Detail'];
        usort($rows, function ($a, $b) {
            return ((int)($a['Rank'] ?? 9999)) - ((int)($b['Rank'] ?? 9999));
        });
        // Only active, placed fighters move on. Left out (and named in LeftOut): disqualified,
        // withdrawn, annulled, and Legends (a Legend is not promoted; the next in rank moves up).
        $legends = $this->participantsWithLegend(array_column($rows, 'ParticipantId'));
        // A fighter withdrawn (or disqualified) on the tournament roster after the pool
        // finished keeps their pool place, but is out of the event: not promoted either.
        $roster = [];
        $rs = $this->q("SELECT participant_number, status FROM " . DB_PREFIX . "participant
				WHERE tournament_id = $tid AND bracket_id IS NULL AND participant_number > 0");
        while ($rs && $rs->next()) {
            $roster[(int)$rs->participant_number] = (string)$rs->status;
        }
        $pids    = [];
        $ranks   = [];
        $leftOut = [];
        foreach ($rows as $r) {
            $pid = (int)$r['ParticipantId'];
            if ($pid <= 0) {
                continue;
            }
            $stt = (string)($r['Status'] ?? '');
            $rst = $roster[(int)($r['ParticipantNumber'] ?? 0)] ?? '';
            if (in_array($rst, ['withdrawn', 'disqualified'], true) && in_array($stt, ['active', ''], true)) {
                $stt = $rst;
            }
            if (isset($legends[$pid]) || ($r['Placed'] ?? true) === false || !in_array($stt, ['active', ''], true)) {
                $leftOut[$pid] = isset($legends[$pid]) ? 'legend' : ($stt !== '' && $stt !== 'active' ? $stt : 'unplaced');
                continue;
            }
            $pids[]  = $pid;
            $ranks[] = (int)($r['Rank'] ?? 9999);
        }
        if (count($pids) < 2) {
            return InvalidParameter('Not enough active fighters in the pool (' . count($pids) . ').');
        }
        // Refuse to cut through a tie: if the last promoted slot shares its Rank with the
        // first excluded one, row order alone would decide who advances.
        if ($topX < count($pids) && $ranks[$topX - 1] === $ranks[$topX]) {
            // Who shares the tied place (every placed fighter at that rank), and the Top X
            // choices nearest this one that do not cut through a tie.
            $cutRank = $ranks[$topX - 1];
            $names = [];
            foreach ($rows as $r) {
                if (($r['Placed'] ?? true) !== false && (int)($r['Rank'] ?? 0) === $cutRank) {
                    $names[] = trim((string)($r['Alias'] ?? '')) !== '' ? (string)$r['Alias'] : $this->participantName((int)$r['ParticipantId']);
                }
            }
            $fits = [];
            for ($x = 2; $x <= count($pids); $x++) {
                if ($x === count($pids) || $ranks[$x - 1] !== $ranks[$x]) {
                    $fits[] = $x;
                }
            }
            $below = array_values(array_filter($fits, fn ($x) => $x < $topX));
            $above = array_values(array_filter($fits, fn ($x) => $x > $topX));
            $alt = array_merge($below ? [end($below)] : [], $above ? [$above[0]] : []);
            $canBreak = in_array($srcMethod, ['round-robin', 'swiss'], true);
            $who = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : implode('', $names);
            $res = InvalidParameter($who . ' are tied for place ' . $cutRank . ', so Top ' . $topX . ' would cut through the tie. '
                . ($canBreak ? 'Run a tiebreaker for place ' . $cutRank . ($alt ? ', or take Top ' . implode(' or Top ', $alt) . ' instead.' : '.')
                    : ($alt ? 'Take Top ' . implode(' or Top ', $alt) . ' instead.' : 'Choose a different Top X.')));
            $res['CutTie'] = ['Rank' => $cutRank, 'Names' => $names, 'CanBreak' => $canBreak, 'TopX' => $alt];
            return $res;
        }
        $pids = array_slice($pids, 0, min($topX, count($pids)));
        if ($method === 'double' && count($pids) < 3) {
            return InvalidParameter('Double elimination needs at least 3 players');
        }
        $leftNames = [];
        if ($leftOut) {
            $nr = $this->q("SELECT p.participant_id, COALESCE(NULLIF(p.alias,''), (SELECT mn.persona FROM " . DB_PREFIX . "participant_mundane pm
					JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = pm.mundane_id WHERE pm.participant_id = p.participant_id ORDER BY pm.mundane_id LIMIT 1)) AS nm
				FROM " . DB_PREFIX . "participant p WHERE p.participant_id IN (" . implode(',', array_map('intval', array_keys($leftOut))) . ")");
            while ($nr && $nr->next()) {
                $leftNames[] = ['ParticipantId' => (int)$nr->participant_id, 'Name' => (string)$nr->nm, 'Reason' => $leftOut[(int)$nr->participant_id] ?? ''];
            }
        }

        $seedingMap = ['standing' => 'manual', 'warrior' => 'warrior', 'glicko2' => 'glicko2', 'random' => 'random'];
        $seeding    = $seedingMap[$seedMethod] ?? 'manual';

        // Create, fill and draw the playoff in one transaction: a failure leaves nothing behind.
        $new_bid = 0;
        $out = $this->tnTransaction($tid, function () use ($request, $tid, $srcStyle, $srcLabel, $srcTeam, $method, $seeding, $pids, $src, &$new_bid) {
            $br = $this->AddBracket([
                'Token'           => $request['Token'] ?? '',
                'TournamentId'    => $tid,
                'Style'           => $srcStyle,
                'StyleNote'       => mb_substr('Top ' . count($pids) . ' from ' . $srcLabel, 0, 255),
                'Method'          => $method,
                'Participants'    => $srcTeam ? 'team' : 'individual',
                'Rings'           => 1,
                'Seeding'         => $seeding,
                'DurationMinutes' => 0,
                'BestOf'          => 1,
            ]);
            if ($br['Status'] != 0) {
                return $br;
            }
            $new_bid = (int)$br['Detail'];
            $i = 0;
            foreach ($pids as $pid) {
                $i++;
                $seedVal = ($seeding === 'manual') ? $i : 0;
                $this->q("INSERT INTO " . DB_PREFIX . "participant
					(tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number, seed, warrior_level, griffon_level, status)
					SELECT tournament_id, $new_bid, alias, unit_id, park_id, kingdom_id, participant_number, $seedVal, warrior_level, griffon_level, 'active'
					FROM " . DB_PREFIX . "participant WHERE participant_id = $pid AND tournament_id = $tid");
                $new_pid = (int)$this->db->GetLastInsertId();
                if ($new_pid <= 0) {
                    return ProcessingError(null, self::TN_NOT_SAVED);
                }
                $this->q("INSERT INTO " . DB_PREFIX . "participant_mundane (participant_id, mundane_id, tournament_id, bracket_id)
					SELECT $new_pid, mundane_id, tournament_id, $new_bid
					FROM " . DB_PREFIX . "participant_mundane WHERE participant_id = $pid");
                if ($srcTeam) {
                    // The team and its roster come along, keeping its tournament team number
                    // (unique per bracket: without it every team after the first collided).
                    $tr = $this->q("SELECT team_id, name, team_number FROM " . DB_PREFIX . "participant_teams WHERE participant_id = $pid AND bracket_id = $src");
                    $teams = [];
                    while ($tr && $tr->next()) {
                        $teams[] = [(int)$tr->team_id, (string)$tr->name, (int)$tr->team_number];
                    }
                    foreach ($teams as [$oldTeam, $tname, $tnum]) {
                        $this->q("INSERT INTO " . DB_PREFIX . "participant_teams (tournament_id, bracket_id, participant_id, name, team_number) VALUES ($tid, $new_bid, $new_pid, :nm, $tnum)", [':nm' => $tname]);
                        $newTeam = (int)$this->db->GetLastInsertId();
                        if ($newTeam <= 0) {
                            return ProcessingError(null, self::TN_NOT_SAVED);
                        }
                        $this->q("INSERT INTO " . DB_PREFIX . "participant_team_members (team_id, mundane_id, tournament_id)
							SELECT $newTeam, mundane_id, tournament_id FROM " . DB_PREFIX . "participant_team_members WHERE team_id = $oldTeam");
                    }
                }
            }
            // Generate the elimination matches (applies the seeding sort); joins this transaction.
            return $this->GenerateMatches(['Token' => $request['Token'] ?? '', 'TournamentId' => $tid, 'BracketId' => $new_bid]);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        $res = Success($new_bid);
        $res['LeftOut'] = $leftNames;
        return $res;
    }

    /** True once ReorderSeeds has saved a dragged seed order for this bracket. */
    private function seedsWereReordered(int $bracket_id): bool
    {
        $r = $this->q(
            "SELECT 1 AS hit FROM " . DB_PREFIX . "tournament_event WHERE bracket_id = :bid AND type = 'seeds_reordered' LIMIT 1",
            [':bid' => $bracket_id]
        );
        return (bool)($r && $r->next());
    }

    /**
     * ReorderSeeds($request)
     * Reassigns seed order for the participants of a bracket. Blocked when the
     * bracket is active/complete/finalized. Per-row updates run in a transaction.
     * Request: Token, TournamentId, BracketId, Order (array seedIndex => participantId)
     */
    public function ReorderSeeds($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        $order = $request['Order'] ?? null;
        if (!is_array($order)) {
            return InvalidParameter('Invalid order data.');
        }

        // Block reordering on brackets that are already active, complete, or finalized
        $bstatus_r = $this->q(
            "SELECT status FROM " . DB_PREFIX . "bracket WHERE bracket_id = :bid",
            [':bid' => $bracket_id]
        );
        if (!$bstatus_r || !$bstatus_r->next()) {
            return InvalidParameter('Bracket not found.');
        }
        $bstatus = $bstatus_r->status ?? '';
        if (in_array($bstatus, ['active', 'complete', 'finalized'], true)) {
            return InvalidParameter('Cannot reorder seeds on an active or completed bracket.');
        }

        // Resolve the valid participant IDs that belong to this bracket
        $validPids = [];
        $pRows = $this->q(
            "SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = :bid",
            [':bid' => $bracket_id]
        );
        if ($pRows) {
            while ($pRows->next()) {
                $validPids[(int)$pRows->participant_id] = true;
            }
        }

        return $this->tnTransaction($tournament_id, function () use ($tournament_id, $request, $order, $validPids, $bracket_id) {
            foreach ($order as $seed => $participant_id) {
                $pid = (int)$participant_id;
                $s   = (int)$seed + 1;
                if (valid_id($pid) && isset($validPids[$pid])) {
                    $this->q(
                        "UPDATE " . DB_PREFIX . "participant SET seed = :s WHERE participant_id = :pid AND bracket_id = :bid",
                        [':s' => $s, ':pid' => $pid, ':bid' => $bracket_id]
                    );
                }
            }
            $this->tnEmitEvent($tournament_id, $bracket_id, 'seeds_reordered', [
                'bracket_id' => $bracket_id,
            ], $request);
            return Success($bracket_id);
        });
    }
}
