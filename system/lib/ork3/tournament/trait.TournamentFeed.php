<?php

/** Part of Tournament (class.Tournament.php). What keeps several devices in step: the change log, its cursor, and who else is here. */
trait TournamentFeed
{
    /**
     * Append a change-log event and advance the tournament's seq cursor.
     * MUST be called inside a tnTransaction — the cursor bump and the event insert
     * commit atomically with the mutation they describe, and tnTransaction publishes
     * the new cursor once they are committed. Returns the new seq.
     *
     * $payload is an associative array (json-encoded here). $request names who did it
     * (Token) and carries the client's ActionId (echo-dedup / idempotency; see
     * requestActionId for $part). $part null logs no ActionId.
     */
    private function tnEmitEvent($tournament_id, $bracket_id, $type, array $payload, array $request, ?string $part = ''): int
    {
        $actor_id  = $this->actorId($request);
        $action_id = $part === null ? null : $this->requestActionId($request, $part);
        $this->q(
            "INSERT INTO " . DB_PREFIX . "tournament_seq (tournament_id, last_seq)
			 VALUES (:tid, 1)
			 ON DUPLICATE KEY UPDATE last_seq = last_seq + 1",
            [':tid' => $tournament_id]
        );
        $sr  = $this->q("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = :tid", [':tid' => $tournament_id]);
        $seq = ($sr && $sr->next()) ? (int)$sr->last_seq : 0;

        $actor_name = $actor_id > 0 ? $this->tnActorName($actor_id) : '';

        // INSERT IGNORE: a retried request reuses its action_id; the (tournament_id,
        // action_id) unique key makes the duplicate a silent no-op. The cursor has
        // already advanced, so peers simply fetch and find nothing new for this seq.
        $this->q(
            "INSERT IGNORE INTO " . DB_PREFIX . "tournament_event
			   (tournament_id, bracket_id, seq, type, payload, actor_id, actor_name, action_id, created)
			 VALUES (:tid, :bid, :seq, :type, :payload, :aid, :aname, :actionid, NOW())",
            [
                ':tid'      => $tournament_id,
                ':bid'      => $bracket_id > 0 ? $bracket_id : null,
                ':seq'      => $seq,
                ':type'     => $type,
                ':payload'  => json_encode($payload) ?: '{}',
                ':aid'      => $actor_id > 0 ? $actor_id : null,
                ':aname'    => $actor_name,
                ':actionid' => $action_id,
            ]
        );
        $this->tnPendingSeq[(int)$tournament_id] = $seq;
        return $seq;
    }

    /**
     * Logs a setup change (bracket added, roster or team change, standings points) to the
     * change feed so other open screens refresh. Inside a tnTransaction the event joins it
     * and its cursor is published once the transaction commits; outside one it runs in its
     * own small transaction afterwards. Inside the caller's transaction the event is part of
     * the save: a failed event insert throws, so the caller's change is rolled back (and
     * retried like any statement in tnTransaction). Outside one, a failed event leaves the
     * already-saved change in place and only other screens stay stale.
     */
    private function tnSetupEvent(int $tournament_id, int $bracket_id, string $type, array $payload, $request): void
    {
        if (!valid_id($tournament_id)) {
            return;
        }
        $emit = function () use ($tournament_id, $bracket_id, $type, $payload, $request) {
            // No ActionId: one request may log several setup events, and the (tournament,
            // action) key would silently drop all but the first.
            $this->tnEmitEvent($tournament_id, $bracket_id, $type, $payload, $request, null);
            return Success(true);
        };
        if ($this->tnTxDepth > 0) {
            $emit();
            return;
        }
        $this->tnTransaction($tournament_id, $emit);
    }

    /**
     * The request's client-supplied ActionId (echo-dedup/idempotency key for tnEmitEvent),
     * trimmed and clipped to 36 chars, or null when absent. The key is unique within a
     * tournament, so a further event of the same request needs its own: $part is added to it.
     */
    private function requestActionId($request, string $part = ''): ?string
    {
        $action_id = substr(trim($request['ActionId'] ?? ''), 0, 36);
        if ($action_id === '' || $part === '') {
            return $action_id !== '' ? $action_id : null;
        }
        return substr($action_id, 0, 35 - max(5, strlen($part))) . ':' . $part;
    }

    /** Who sent the request (0 = nobody signed in). */
    private function actorId($request): int
    {
        return (int)Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
    }

    /** Mirror the current cursor to Memcache (call AFTER COMMIT). Best-effort. */
    private function tnPublishSeq($tournament_id, $seq)
    {
        try {
            if (isset(Ork3::$Lib->ghettocache)) {
                // Never move the mirror backwards: two saves committed as seq N and N+1 can
                // publish in the other order, which left the cursor at N and peers never
                // fetched N+1 (a points cell saved at the same moment stayed stale). Publish
                // the committed high-water mark, and only when it is ahead of the mirror.
                $tid  = (int)$tournament_id;
                $this->db->Clear();
                $sr   = $this->db->query("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = $tid");
                $high = ($sr && $sr->next()) ? max((int)$seq, (int)$sr->last_seq) : (int)$seq;
                $cur  = Ork3::$Lib->ghettocache->counterGet('tnseq.' . $tid);
                if ($cur === false || $cur === null || (int)$cur < $high) {
                    Ork3::$Lib->ghettocache->counterSet('tnseq.' . $tid, $high, 60);
                }
            }
        } catch (\Throwable $e) { /* cache is an accelerator; DB is source of truth */
        }
    }

    /**
     * Persona of an actor (mundane) id, for change-log toasts and the presence badge. '' when
     * they have none: a legal name is never shown here.
     */
    private function tnActorName($mundane_id)
    {
        $r = $this->q("SELECT persona FROM " . DB_PREFIX . "mundane WHERE mundane_id = " . (int)$mundane_id . " LIMIT 1");
        return ($r && $r->next()) ? trim((string)$r->persona) : '';
    }

    /**
     * Ephemeral reeve-presence heartbeat (#36). Maintains a short-lived Memcache map of the
     * reeves currently viewing this tournament so the UI can render an "others here" badge on
     * each bracket. Purely an accelerator — the map lives only in Memcache, never the DB, and a
     * cache miss simply reports this caller alone.
     *
     * Params: TournamentId, BracketId (int, 0 if none), Token.
     * Each call prunes entries whose last heartbeat is older than 25s, upserts the caller with
     * a fresh timestamp, and rewrites the map with a 60s TTL.
     * Returns Success(['presence' => [ {ReeveId, Name, BracketId}, ... ]]).
     */
    public function ReevePresence($request)
    {
        $tid = (int)($request['TournamentId'] ?? 0);
        $bid = (int)($request['BracketId'] ?? 0);
        if (!valid_id($tid)) {
            return InvalidParameter('TournamentId required');
        }

        $actor_id = $this->actorId($request);
        if ($actor_id <= 0) {
            return NoAuthorization();
        }
        $name = $this->tnActorName($actor_id);

        $now = time();
        $key = 'tnpresence.' . $tid;
        $map = [];
        try {
            if (isset(Ork3::$Lib->ghettocache) && isset(Ork3::$Lib->ghettocache->memcache)) {
                $mc  = Ork3::$Lib->ghettocache->memcache;
                $raw = $mc->get($key);
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $map = $decoded;
                    }
                }
                // Prune entries with no heartbeat in the last 25s.
                foreach ($map as $rid => $ent) {
                    if (!is_array($ent) || (int)($ent['ts'] ?? 0) < $now - 25) {
                        unset($map[$rid]);
                    }
                }
                // Upsert this actor and rewrite with a 60s TTL.
                $map[$actor_id] = ['name' => $name, 'bracket_id' => $bid, 'ts' => $now];
                $mc->set($key, json_encode($map) ?: '{}', 60);
            } else {
                $map[$actor_id] = ['name' => $name, 'bracket_id' => $bid, 'ts' => $now];
            }
        } catch (\Throwable $e) {
            // Cache is an accelerator only — on any failure just report this caller.
            $map = [$actor_id => ['name' => $name, 'bracket_id' => $bid, 'ts' => $now]];
        }

        $presence = [];
        foreach ($map as $rid => $ent) {
            if (!is_array($ent)) {
                continue;
            }
            $presence[] = [
                'ReeveId'   => (int)$rid,
                'Name'      => (string)($ent['name'] ?? ''),
                'BracketId' => (int)($ent['bracket_id'] ?? 0),
            ];
        }
        return Success(['presence' => $presence]);
    }

    /**
     * PUBLIC — no auth. Cheap heartbeat: the current per-tournament seq cursor.
     * Reads Memcache first; on miss, reads ork_tournament_seq and repopulates.
     * Param: TournamentId. Returns Success(['Seq' => int]).
     */
    public function GetSeq($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        // The client may pass its last-known seq so we can detect a counter that has gone
        // backwards (see the resync note below).
        $known = (int)($request['Known'] ?? 0);

        $seq = Ork3::$Lib->ghettocache->counterGet('tnseq.' . $tournament_id);
        if ($seq === false || $seq === null) {
            // Cache miss — cold start, TTL expiry, OR a global Memcache flush wiped the
            // mirror. The ork_tournament_seq row is the persistent source of truth and
            // survives a flush, so reload from it and repopulate the mirror; the cursor
            // itself is never lost to a cache flush.
            $sr  = $this->q("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = $tournament_id");
            $seq = ($sr && $sr->next()) ? (int)$sr->last_seq : 0;
            Ork3::$Lib->ghettocache->counterSet('tnseq.' . $tournament_id, $seq, 60);
        }
        $seq = (int)$seq;

        // Self-heal signal: if the caller is already ahead of the authoritative cursor, the
        // seq was reset out from under it (e.g. the tournament's seq row was rebuilt after a
        // flush, or a stale-low cache value). Tell the client to fall back to a full resync
        // rather than silently stalling on events it can never receive. The tpl client acts
        // on this flag; older clients that don't send Known are unaffected.
        if ($known > 0 && $seq < $known) {
            return Success(['Seq' => $seq, 'Resync' => true]);
        }
        return Success(['Seq' => $seq]);
    }

    /**
     * PUBLIC — no auth (read-only delta feed). Ordered events with seq > Since. Who did it
     * (ActorId, ActorName) is only given to a caller with a valid Token, and the player a
     * reeve_* event is about (Payload.mundane_id) only to the tournament's managers.
     * If Since is ahead of the high-water mark, or behind the oldest retained
     * event, returns ['Resync' => true] so the client falls back to a full refresh.
     * Params: TournamentId, Since, [Token]. Returns Success(['Events' => [...], 'Seq' => int]).
     */
    public function GetChanges($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $since         = (int)($request['Since'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        $sr   = $this->q("SELECT last_seq FROM " . DB_PREFIX . "tournament_seq WHERE tournament_id = $tournament_id");
        $high = ($sr && $sr->next()) ? (int)$sr->last_seq : 0;

        if ($since > $high) {
            return Success(['Resync' => true, 'Seq' => $high]);
        }

        $mr     = $this->q("SELECT MIN(seq) AS m FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id");
        $minSeq = ($mr && $mr->next() && $mr->m !== null) ? (int)$mr->m : 0;
        if ($since > 0 && $minSeq > 0 && $since < $minSeq - 1) {
            return Success(['Resync' => true, 'Seq' => $high]);
        }

        $token     = (string)($request['Token'] ?? '');
        $loggedIn  = $token !== '' && valid_id(Ork3::$Lib->authorization->IsAuthorized($token));
        $isManager = $loggedIn && $this->check_auth(['Token' => $token, 'TournamentId' => $tournament_id]);

        $limit = 500;
        $rows = $this->q(
            "SELECT seq, bracket_id, type, payload, actor_id, actor_name, action_id
			   FROM " . DB_PREFIX . "tournament_event
			  WHERE tournament_id = $tournament_id AND seq > $since
			  ORDER BY seq ASC LIMIT $limit"
        );
        $events  = [];
        $lastSeq = $since;
        if ($rows) {
            while ($rows->next()) {
                $lastSeq  = (int)$rows->seq;
                $payload  = json_decode((string)$rows->payload, true);
                if (!$isManager && is_array($payload) && str_starts_with((string)$rows->type, 'reeve_')) {
                    unset($payload['mundane_id']);
                }
                $events[] = [
                    'Seq'       => (int)$rows->seq,
                    'BracketId' => $rows->bracket_id !== null ? (int)$rows->bracket_id : null,
                    'Type'      => (string)$rows->type,
                    'Payload'   => $payload,
                    'ActorId'   => $loggedIn && $rows->actor_id !== null ? (int)$rows->actor_id : null,
                    'ActorName' => $loggedIn ? (string)$rows->actor_name : '',
                    'ActionId'  => (string)$rows->action_id,
                ];
            }
        }

        // Truncation guard: if this batch filled the LIMIT and more events remain past the
        // last one returned, report the last DELIVERED seq — NOT the high-water mark — so the
        // client's next poll resumes from there and picks up the remainder. Reporting $high
        // here would make the client believe it caught up and silently skip events 501+.
        $reportSeq = (count($events) >= $limit && $lastSeq < $high) ? $lastSeq : $high;
        return Success(['Events' => $events, 'Seq' => $reportSeq]);
    }
}
