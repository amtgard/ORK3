<?php

/**
 * Beltline: self-service association requests (Squire, Man-at-Arms, Page,
 * Apprentice; Lord's Page is display-and-end only) and their confirmation
 * handshake.
 *
 * A player names someone as their sponsor or associate; the other party
 * confirms or declines from My Amtgard. Pending requests live only in
 * ork_beltline_request, so ork_awards holds confirmed associations only and the
 * ~100 readers of that table never see a pending one. confirm() inserts the
 * award row and end() revokes it (a Relinquish by the recipient or a Release by
 * the sponsor); nothing else here writes a beltline row, and promotions never
 * touch one.
 *
 * Every method is static and takes the acting player's uid, not a token, so this
 * class must never be added to the class list in orkservice/Json/index.php, and
 * no public method may take a first parameter named $request. startup.php
 * instantiates every class in this directory, so it declares no constructor.
 * Callers reach it through Model_Beltline. Eligibility lives in one place,
 * Award::BeltlineSponsorMatrix().
 *
 * Results are ['Status' => 0, ...] or ['Status' => 1|3|5, 'Error' => text,
 * 'Code' => machine code]: 1 bad request, 3 not allowed, 5 not signed in.
 */
class Beltline
{
    public const EXPIRY_DAYS           = 60;
    public const MAX_PENDING_OUTGOING  = 10;
    public const MAX_REQUESTS_PER_DAY  = 10;
    public const DECLINE_COOLDOWN_DAYS = 30;
    public const MAX_NOTE_CHARS        = 400;
    public const MIN_DATE              = '1983-01-01';   // Legend::MIN_YEAR
    public const CUSTOM_NAME_MIN       = 3;
    public const CUSTOM_NAME_MAX       = 60;                  // ork_awards.custom_name is varchar(64)

    /** ork_awards.revocation (varchar 50) for a self-service end, by the actor's side. */
    public const RELINQUISHED_REASON = 'Relinquished by recipient';
    public const RELEASED_REASON     = 'Released by sponsor';
    /** ork_awards.revocation for an association between two players who were merged into one. */
    public const MERGED_REASON       = 'Ended by player merge';

    public const SAVE_FAILED = 'That could not be saved, so nothing was changed. Please try again.';

    /** Shown wherever a player creates a self-association request (owner wording). */
    public const KINGDOM_GUIDANCE = "Every Kingdom has different traditions or guidelines on which associations are permissible. Your Kingdom may not allow At-Arms to take Pages, for example. Ensure you are following your Kingdom's standards for belted association.";

    /** @var bool|null memo of tableReady() */
    private static $tableReady = null;

    /** @var int|null memo of customTitleAwardId() */
    private static $customTitleAwardId = null;

    /** @var array<string, int> memo of baseAwardId(), by peerage */
    private static $baseAwardIds = [];

    /** @var bool|null memo of kaHasDisabled() */
    private static $kaHasDisabled = null;

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    /**
     * Confirmed (active ork_awards) associations for a player.
     *
     * @return array{Peers: list<array<string, mixed>>, Associates: list<array<string, mixed>>}
     */
    public static function forPlayer(int $mundaneId): array
    {
        try {
            return [
                'Peers'      => self::associations('peer', 'ma.mundane_id = ' . (int) $mundaneId),
                'Associates' => self::associations('associate', 'ma.given_by_id = ' . (int) $mundaneId),
            ];
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
            return ['Peers' => [], 'Associates' => []];
        }
    }

    /**
     * Pending requests waiting on, or sent by, $uid. Sweeps expired ones first.
     *
     * @return array{Incoming: list<array<string, mixed>>, Outgoing: list<array<string, mixed>>}
     */
    public static function pendingFor(int $uid): array
    {
        $empty = ['Incoming' => [], 'Outgoing' => []];
        if ($uid <= 0 || !self::tableReady()) {
            return $empty;
        }
        try {
            self::sweep($uid);
            $base = "r.status = 'pending' AND (r.sponsor_id = {$uid} OR r.associate_id = {$uid})";
            return [
                'Incoming' => self::pendingRows($uid, "{$base} AND r.requested_by_id <> {$uid}"),
                'Outgoing' => self::pendingRows($uid, "{$base} AND r.requested_by_id = {$uid}"),
            ];
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
            return $empty;
        }
    }

    /**
     * What the Add modal needs once a person is picked: the associate kingdom's
     * belt titles, each marked allowed or not for the sponsor.
     *
     * @return array<string, mixed>
     */
    public static function options(int $uid, string $otherIs, int $otherId): array
    {
        try {
            if ($uid <= 0) {
                return self::refuse(5, 'Not logged in', 'not_logged_in');
            }
            if ($otherIs !== 'peer' && $otherIs !== 'associate') {
                return self::refuse(1, 'Choose whether they are your peer or your associate.', 'bad_direction');
            }
            $me    = self::player($uid);
            $other = $otherId > 0 ? self::player($otherId) : null;
            $sponsorId   = $otherIs === 'associate' ? $uid : $otherId;
            $associateId = $otherIs === 'associate' ? $otherId : $uid;
            if ($otherId === $uid && $me !== null) {
                return self::optionsShell($me, $uid, $sponsorId, $associateId, "You can't name yourself.");
            }
            if ($other === null) {
                return self::refuse(1, 'Player not found.', 'player_not_found');
            }
            if ($me === null) {
                return self::refuse(1, 'Player not found.', 'player_not_found');
            }
            if (self::unavailable($other)) {
                return self::optionsShell($other, $otherId, $sponsorId, $associateId, self::unavailableText((string) $other['persona']));
            }
            $sponsor   = $otherIs === 'associate' ? $me : $other;
            $associate = $otherIs === 'associate' ? $other : $me;
            $ranks     = self::sponsorRanks($sponsorId);
            if ($ranks === []) {
                $text = "{$sponsor['persona']} has no Knight, Squire, Person-at-Arms or Paragon award on record, so they can't take an associate here. A Kingdom officer can record an association for you.";
                return self::optionsShell($other, $otherId, $sponsorId, $associateId, $text);
            }
            $titles = [];
            $rows = self::rows(
                'SELECT ka.kingdomaward_id AS ka_id, ka.award_id AS award_id, ka.name AS ka_name, a.name AS award_name, a.peerage AS peerage
                 FROM ' . DB_PREFIX . 'kingdomaward ka JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
                 WHERE ka.kingdom_id = ' . (int) $associate['kingdom_id'] . ' AND ka.is_title = 1 AND a.peerage IN (' . self::rankList() . ')' . self::kaEnabledSql(),
                [],
                ['ka_id', 'award_id', 'ka_name', 'award_name', 'peerage']
            );
            $labels = Award::ProtegePeerageLabels();
            $order  = array_flip(Award::BeltlineSelfServiceRanks());
            foreach ($rows as $r) {
                $allowed = in_array($r['peerage'], $ranks, true);
                $titles[] = [
                    'KingdomAwardId' => (int) $r['ka_id'],
                    'AwardId'        => (int) $r['award_id'],
                    'Label'          => (string) $r['ka_name'],
                    'Peerage'        => (string) $r['peerage'],
                    'IsAlias'        => (string) $r['ka_name'] !== (string) $r['award_name'],
                    'CountsAs'       => $labels[$r['peerage']]['one'] ?? (string) $r['peerage'],
                    'Allowed'        => $allowed,
                    'Reason'         => $allowed ? '' : Award::BeltlineSponsorIneligibleText((string) $r['peerage'], (string) $sponsor['persona']),
                ];
            }
            usort($titles, fn ($x, $y) => [$order[$x['Peerage']] ?? 99, (int) $x['IsAlias'], $x['Label']] <=> [$order[$y['Peerage']] ?? 99, (int) $y['IsAlias'], $y['Label']]);
            return [
                'Status'    => 0,
                'Other'     => ['MundaneId' => $otherId, 'Persona' => (string) $other['persona']],
                'Sponsor'   => ['MundaneId' => $sponsorId, 'Persona' => (string) $sponsor['persona']],
                'Associate' => ['MundaneId' => $associateId, 'Persona' => (string) $associate['persona']],
                'Titles'    => $titles,
                'Blocked'   => null,
                'CustomAlias' => self::customAliasOptions($ranks, (string) $sponsor['persona'], (int) $associate['kingdom_id'], true),
            ];
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
            return [
                'Status' => 0, 'Other' => ['MundaneId' => $otherId, 'Persona' => ''], 'Sponsor' => ['MundaneId' => 0, 'Persona' => ''],
                'Associate' => ['MundaneId' => 0, 'Persona' => ''], 'Titles' => [], 'Blocked' => self::SAVE_FAILED,
                'CustomAlias' => self::customAliasOptions([], '', 0, false),
            ];
        }
    }

    /**
     * True when the player holds an active (non-revoked) award whose effective
     * peerage is $peerage (alias-aware; legacy Woman-at-Arms rows count as Man-At-Arms).
     */
    public static function holdsPeerage(int $mundaneId, string $peerage): bool
    {
        if ($mundaneId <= 0 || !in_array($peerage, AwardExplorer::PEERAGE, true)) {
            return false;
        }
        try {
            if (in_array($peerage, Award::ProtegePeerages(), true)) {
                $where = Award::sqlProtegePredicate() . ' AND ' . Award::sqlProtegePeerage() . ' = :p';
            } else {
                $where = 'COALESCE(alias.peerage, a.peerage) = :p';
            }
            $rows = self::rows(
                'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'awards ma JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
                 LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
                 LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
                 WHERE ma.mundane_id = ' . (int) $mundaneId . ' AND (ma.revoked = 0 OR ma.revoked IS NULL) AND ' . $where,
                ['p' => $peerage],
                ['n']
            );
            return (int) ($rows[0]['n'] ?? 0) > 0;
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * The self-service ranks this player may give now, in matrix order.
     *
     * @return list<string>
     */
    public static function sponsorRanks(int $sponsorId): array
    {
        if ($sponsorId <= 0) {
            return [];
        }
        try {
            return Award::BeltlineSponsorRanksFor(self::heldPeerages($sponsorId));
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
            return [];
        }
    }

    /** Pending, unexpired requests waiting on $uid as responder. No sweep (cheap; used by the nav dot). */
    public static function pendingIncomingCount(int $uid): int
    {
        if ($uid <= 0) {
            return 0;
        }
        try {
            if (!self::tableReady()) {
                return 0;
            }
            $t = DB_PREFIX . 'beltline_request';
            $rows = self::rows(
                "SELECT (SELECT COUNT(*) FROM {$t} WHERE sponsor_id = {$uid} AND requested_by_id <> {$uid} AND status = 'pending' AND expires_at > NOW())
                      + (SELECT COUNT(*) FROM {$t} WHERE associate_id = {$uid} AND requested_by_id <> {$uid} AND status = 'pending' AND expires_at > NOW()) AS n",
                [],
                ['n']
            );
            return (int) ($rows[0]['n'] ?? 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------
    // Writes
    // ------------------------------------------------------------------

    /**
     * Ask another player to confirm an association. $otherIs reads from the
     * caller's side: 'associate' = they serve me (I am the sponsor); 'peer' =
     * I serve them (I am the associate).
     *
     * @return array<string, mixed>
     */
    public static function request(int $uid, string $otherIs, int $otherId, int $kingdomAwardId, string $date, string $note, string $customName = '', string $aliasPeerage = ''): array
    {
        try {
            if ($uid <= 0) {
                return self::refuse(5, 'Not logged in', 'not_logged_in');
            }
            $me = self::player($uid);
            if ($me === null || self::unavailable($me)) {
                return self::refuse(3, 'Your account cannot send beltline requests right now.', 'account_restricted');
            }
            if ($otherIs !== 'peer' && $otherIs !== 'associate') {
                return self::refuse(1, 'Choose whether they are your peer or your associate.', 'bad_direction');
            }
            if ($otherId === $uid) {
                return self::refuse(1, "You can't name yourself.", 'self');
            }
            $other = $otherId > 0 ? self::player($otherId) : null;
            if ($other === null) {
                return self::refuse(1, 'Player not found.', 'player_not_found');
            }
            $otherPersona = (string) $other['persona'];
            if (self::unavailable($other)) {
                return self::refuse(1, self::unavailableText($otherPersona), 'unavailable');
            }
            $sponsorId   = $otherIs === 'associate' ? $uid : $otherId;
            $associateId = $otherIs === 'associate' ? $otherId : $uid;
            $associate   = $otherIs === 'associate' ? $other : $me;
            $sponsor     = $otherIs === 'associate' ? $me : $other;

            $custom = trim($customName) !== '' || trim($aliasPeerage) !== '';
            $cleanName = '';
            $aliasAwardId = 0;
            if ($custom) {
                // Write-in alias: exactly one of (KingdomAwardId) or (CustomName + AliasPeerage).
                if ($kingdomAwardId > 0 || trim($customName) === '' || !in_array($aliasPeerage, Award::BeltlineSelfServiceRanks(), true)) {
                    return self::refuse(1, "That title can't be used for this association.", 'bad_title');
                }
                $cleanName = self::cleanCustomName($customName);
                if ($cleanName === null) {
                    return self::refuse(1, self::BAD_CUSTOM_NAME_TEXT, 'bad_custom_name');
                }
                $aliasAwardId = self::baseAwardId($aliasPeerage);
                $customKa = self::customTitleKingdomAwardId((int) $associate['kingdom_id']);
                if ($aliasAwardId <= 0 || $customKa <= 0) {
                    return self::refuse(1, "{$associate['persona']}'s Kingdom doesn't offer custom titles here. Pick a title from the list, or ask a Kingdom officer.", 'no_custom_title');
                }
                $kingdomAwardId = $customKa;
                $peerage = $aliasPeerage;
                $awardId = self::customTitleAwardId();
                $title = ['name' => $cleanName];
            } else {
                $title = self::titleRow($kingdomAwardId);
                if ($title === null || (int) $title['kingdom_id'] !== (int) $associate['kingdom_id'] || (int) $title['is_title'] !== 1
                    || !in_array($title['peerage'], Award::BeltlineSelfServiceRanks(), true)) {
                    return self::refuse(1, "That title can't be used for this association.", 'bad_title');
                }
                $peerage = (string) $title['peerage'];
                $awardId = (int) $title['award_id'];
            }
            if (!in_array($peerage, self::sponsorRanks($sponsorId), true)) {
                return self::refuse(1, Award::BeltlineSponsorIneligibleText($peerage, (string) $sponsor['persona']), 'sponsor_not_eligible');
            }
            $when = self::checkDate($date);
            if ($when === null) {
                return self::refuse(1, 'Enter a start date from January 1, 1983 through today.', 'bad_date');
            }
            $clean = self::cleanNote($note);
            if ($clean === null) {
                return self::refuse(1, 'The note can be at most ' . self::MAX_NOTE_CHARS . ' characters.', 'note_too_long');
            }
            $one = Award::ProtegePeerageLabels()[$peerage]['one'] ?? $peerage;
            if (self::activeAssociation($associateId, $sponsorId, $peerage) !== 0) {
                $text = $otherIs === 'associate'
                    ? "{$otherPersona} is already recorded as your {$one}."
                    : "You are already recorded as {$otherPersona}'s {$one}.";
                return self::refuse(1, $text, 'already_recorded');
            }
            $key = sprintf('%d:%d:%d', $sponsorId, $associateId, $awardId);
            if ($custom) {
                $key .= ':' . substr(md5(mb_strtolower($cleanName, 'UTF-8') . '|' . $peerage), 0, 8);
            }
            if (!self::tableReady()) {
                return self::refuse(1, self::SAVE_FAILED, 'save_failed');
            }
            // Expire both players' lapsed requests first: an expired-but-unswept row is
            // not open, yet it still holds its pending_key and would block the insert.
            self::sweep($uid);
            self::sweep($otherId);
            $dup = self::duplicateRefusal($key, $uid, $otherPersona);
            if ($dup !== null) {
                return $dup;
            }
            $t = DB_PREFIX . 'beltline_request';
            $cool = self::rows(
                "SELECT DATE_ADD(resolved_at, INTERVAL " . self::DECLINE_COOLDOWN_DAYS . " DAY) AS until FROM {$t}
                 WHERE sponsor_id = {$sponsorId} AND associate_id = {$associateId} AND award_id = {$awardId} AND requested_by_id = {$uid}
                   AND custom_name = :cn
                   AND status = 'declined' AND resolved_at > NOW() - INTERVAL " . self::DECLINE_COOLDOWN_DAYS . ' DAY
                 ORDER BY resolved_at DESC LIMIT 1',
                ['cn' => $cleanName],
                ['until']
            );
            if ($cool) {
                return self::refuse(1, "{$otherPersona} declined this recently. You can ask again after " . date('M j, Y', (int) strtotime((string) $cool[0]['until'])) . '.', 'cooldown');
            }
            $n = self::rows("SELECT COUNT(*) AS n FROM {$t} WHERE requested_by_id = {$uid} AND status = 'pending' AND expires_at > NOW()", [], ['n']);
            if ((int) $n[0]['n'] >= self::MAX_PENDING_OUTGOING) {
                return self::refuse(1, 'You have ' . self::MAX_PENDING_OUTGOING . ' requests waiting. Withdraw one or wait for an answer.', 'limit_pending');
            }
            $n = self::rows("SELECT COUNT(*) AS n FROM {$t} WHERE requested_by_id = {$uid} AND created_at > NOW() - INTERVAL 24 HOUR", [], ['n']);
            if ((int) $n[0]['n'] >= self::MAX_REQUESTS_PER_DAY) {
                return self::refuse(1, "You've sent " . self::MAX_REQUESTS_PER_DAY . ' requests today. Please try again tomorrow.', 'limit_daily');
            }

            global $DB;
            $DB->Clear();
            $DB->start_date  = $when;
            $DB->note        = $clean;
            $DB->pending_key = $key;
            $DB->custom_name = $cleanName;
            $ok = $DB->ExecuteChecked(
                "INSERT INTO {$t} (sponsor_id, associate_id, requested_by_id, award_id, kingdomaward_id, custom_name, alias_award_id, start_date, note, status, pending_key, created_at, expires_at)
                 VALUES ({$sponsorId}, {$associateId}, {$uid}, {$awardId}, " . (int) $kingdomAwardId . ', :custom_name, ' . ($aliasAwardId > 0 ? $aliasAwardId : 'NULL')
                . ", :start_date, :note, 'pending', :pending_key, NOW(), NOW() + INTERVAL " . self::EXPIRY_DAYS . ' DAY)'
            );
            $DB->Clear();
            if (!$ok) {
                // Do not trust lastInsertId(); a duplicate key reads back by its unique value.
                return self::duplicateRefusal($key, $uid, $otherPersona) ?? self::refuse(1, self::SAVE_FAILED, 'save_failed');
            }
            $id = self::lastId();
            if ($id <= 0) {
                return self::refuse(1, self::SAVE_FAILED, 'save_failed');
            }
            $responderId = $otherId;
            try {
                $nid = (new Notification())->AddWithId($responderId, 'beltline_request', self::noticeText('beltline_request', [
                    'Sponsor'   => (string) $sponsor['persona'],
                    'Associate' => (string) $associate['persona'],
                    'Other'     => (string) $me['persona'],
                    'Title'     => (string) $title['name'],
                    'Since'     => date('M Y', (int) strtotime($when)),
                    'AskedBy'   => $uid === $sponsorId ? 'sponsor' : 'associate',
                ]), self::profileLink($responderId));
                if ($nid > 0) {
                    self::exec("UPDATE {$t} SET notification_id = {$nid} WHERE beltline_request_id = {$id}");
                }
            } catch (Throwable $e) {
                error_log('Beltline: ' . $e->getMessage());
            }
            $row = self::pendingRows($uid, "r.beltline_request_id = {$id}")[0] ?? null;
            if ($row === null) {
                return self::refuse(1, self::SAVE_FAILED, 'save_failed');
            }
            return ['Status' => 0, 'Request' => $row];
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
            return self::refuse(1, self::SAVE_FAILED, 'save_failed');
        }
    }

    /**
     * The responder confirms: the award row is written (or an identical one the
     * officers recorded meanwhile is linked) and the request closes.
     *
     * @return array<string, mixed>
     */
    public static function confirm(int $uid, int $requestId): array
    {
        if ($uid <= 0) {
            return self::refuse(5, 'Not logged in', 'not_logged_in');
        }
        $ctx = [];
        $result = self::transaction(function () use ($uid, $requestId, &$ctx): array {
            $req = self::lockRequest($requestId);
            if ($req === null) {
                return self::refuse(1, 'That request no longer exists.', 'not_found');
            }
            $sponsorId = (int) $req['sponsor_id'];
            $assocId   = (int) $req['associate_id'];
            $reqBy     = (int) $req['requested_by_id'];
            if ($uid !== $sponsorId && $uid !== $assocId) {
                return self::refuse(3, "That request isn't addressed to you.", 'not_yours');
            }
            if ($uid === $reqBy) {
                return self::refuse(3, self::persona($uid === $sponsorId ? $assocId : $sponsorId) . ' has to confirm this request, not you.', 'not_yours');
            }
            if ($req['status'] !== 'pending' || (int) $req['expired'] === 1) {
                return self::refuse(1, 'This request is no longer open.', 'not_open');
            }
            $sponsor = self::player($sponsorId);
            $assoc   = self::player($assocId);
            if ($sponsor === null || $assoc === null || (int) $sponsor['is_legend'] === 1 || (int) $assoc['is_legend'] === 1) {
                return self::refuse(1, 'This request is no longer open.', 'not_open');
            }
            $customName = (string) ($req['custom_name'] ?? '');
            $aliasAwardId = (int) ($req['alias_award_id'] ?? 0);
            if ($customName !== '') {
                $title = self::customTitleRow($req, $assoc);
            } else {
                $title = self::titleRow((int) $req['kingdomaward_id']);
                if ($title !== null && ((int) $title['award_id'] !== (int) $req['award_id'] || (int) $title['is_title'] !== 1
                    || !in_array($title['peerage'], Award::BeltlineSelfServiceRanks(), true))) {
                    $title = null;
                }
            }
            if ($title === null) {
                return self::refuse(1, "That title can't be used for this association.", 'bad_title');
            }
            $peerage = (string) $title['peerage'];
            if (!in_array($peerage, self::sponsorRanks($sponsorId), true)) {
                $one = Award::ProtegePeerageLabels()[$peerage]['one'] ?? $peerage;
                return self::refuse(1, "{$sponsor['persona']} no longer has an award on record that lets them take a {$one}, so this can't be confirmed. A Kingdom officer can record it.", 'sponsor_not_eligible');
            }
            $awardsId = self::activeAssociation($assocId, $sponsorId, $peerage);
            if ($awardsId === 0) {
                global $DB;
                $DB->Clear();
                $DB->note = (string) $req['note'];
                $DB->start_date = (string) $req['start_date'];
                $DB->custom_name = $customName;
                $ok = $DB->ExecuteChecked(
                    'INSERT INTO ' . DB_PREFIX . 'awards (kingdomaward_id, award_id, mundane_id, given_by_id, `date`, note, park_id, kingdom_id,
                        at_park_id, at_kingdom_id, at_event_id, `rank`, unit_id, team_id, revoked, revoked_by_id, by_whom_id, entered_at, custom_name, alias_award_id, revocation)
                     VALUES (' . (int) $req['kingdomaward_id'] . ', ' . (int) $req['award_id'] . ", {$assocId}, {$sponsorId}, :start_date, :note, "
                    . (int) $sponsor['park_id'] . ', ' . (int) $sponsor['kingdom_id'] . ', ' . (int) $assoc['park_id'] . ', ' . (int) $assoc['kingdom_id']
                    . ", 0, 0, 0, 0, 0, 0, {$reqBy}, NOW(), :custom_name, " . ($customName !== '' ? $aliasAwardId : 'NULL') . ", '')"
                );
                $DB->Clear();
                if (!$ok) {
                    throw new RuntimeException('award insert failed');
                }
                $awardsId = self::lastId();
                if ($awardsId <= 0) {
                    throw new RuntimeException('award id missing');
                }
            }
            self::exec(
                "UPDATE " . DB_PREFIX . "beltline_request SET status = 'confirmed', pending_key = NULL, awards_id = {$awardsId}, resolved_at = NOW(), resolved_by_id = {$uid}
                 WHERE beltline_request_id = " . (int) $requestId
            );
            $ctx = compact('req', 'sponsor', 'assoc', 'title', 'awardsId', 'reqBy', 'sponsorId', 'assocId');
            return ['Status' => 0];
        });
        if ($result['Status'] !== 0) {
            return $result;
        }
        /** @var array<string, mixed> $ctx */
        $requesterPersona = self::persona((int) $ctx['reqBy']);
        self::afterCommit(function () use ($uid, $requestId, $ctx): void {
            $award = self::rows('SELECT * FROM ' . DB_PREFIX . 'awards WHERE awards_id = ' . (int) $ctx['awardsId']);
            Ork3::$Lib->dangeraudit->audit('Beltline::confirm', ['by_whom_id' => $uid, 'RequestId' => $requestId], 'Player', (int) $ctx['assocId'], null, $award[0] ?? null);
        });
        self::afterCommit(function () use ($ctx): void {
            (new Notification())->Retire((int) $ctx['req']['notification_id']);
        });
        self::afterCommit(function () use ($ctx, $requesterPersona): void {
            $responder = (int) $ctx['reqBy'] === (int) $ctx['sponsorId'] ? $ctx['assoc'] : $ctx['sponsor'];
            (new Notification())->AddWithId((int) $ctx['reqBy'], 'beltline_confirmed', self::noticeText('beltline_confirmed', [
                'Sponsor' => (string) $ctx['sponsor']['persona'], 'Associate' => (string) $ctx['assoc']['persona'],
                'Other' => (string) $responder['persona'], 'Title' => (string) $ctx['title']['name'],
                'Since' => '', 'AskedBy' => (int) $ctx['reqBy'] === (int) $ctx['sponsorId'] ? 'sponsor' : 'associate',
            ]), self::profileLink((int) $ctx['reqBy']));
        });
        self::bust((int) $ctx['sponsorId'], (int) $ctx['assocId']);

        $confirmerIsAssoc = $uid === (int) $ctx['assocId'];
        $rows = self::associations($confirmerIsAssoc ? 'peer' : 'associate', 'ma.awards_id = ' . (int) $ctx['awardsId']);
        return [
            'Status'      => 0,
            'RequestId'   => $requestId,
            'OtherIs'     => $confirmerIsAssoc ? 'peer' : 'associate',
            'Association' => $rows[0] ?? [],
        ];
    }

    /** The responder declines. @return array<string, mixed> */
    public static function decline(int $uid, int $requestId): array
    {
        return self::close($uid, $requestId, 'declined');
    }

    /** The requester withdraws. @return array<string, mixed> */
    public static function withdraw(int $uid, int $requestId): array
    {
        return self::close($uid, $requestId, 'withdrawn');
    }

    /**
     * Either party ends a confirmed association: the recipient Relinquishes, the
     * sponsor Releases. Recorded as a revocation an officer can restore.
     *
     * @return array<string, mixed>
     */
    public static function end(int $uid, int $awardsId): array
    {
        if ($uid <= 0) {
            return self::refuse(5, 'Not logged in', 'not_logged_in');
        }
        $ctx = [];
        $result = self::transaction(function () use ($uid, $awardsId, &$ctx): array {
            $rows = self::rows(
                'SELECT ma.awards_id AS awards_id, ma.mundane_id AS mundane_id, ma.given_by_id AS given_by_id, ma.revoked AS revoked,
                        COALESCE(NULLIF(ma.custom_name,\'\'), ka.name, a.name) AS title_name, ' . Award::sqlProtegePeerage() . ' AS peerage,
                        (' . Award::sqlProtegePredicate() . ') AS is_assoc
                 FROM ' . DB_PREFIX . 'awards ma JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
                 LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
                 LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
                 WHERE ma.awards_id = ' . (int) $awardsId . ' FOR UPDATE',
                [],
                ['awards_id', 'mundane_id', 'given_by_id', 'revoked', 'title_name', 'peerage', 'is_assoc']
            );
            if (!$rows) {
                return self::refuse(1, 'That association no longer exists.', 'not_found');
            }
            $row = $rows[0];
            if ((int) $row['revoked'] === 1) {
                return self::refuse(1, 'That association has already ended.', 'already_ended');
            }
            if ((int) $row['is_assoc'] !== 1) {
                return self::refuse(1, 'That is not a beltline association.', 'not_association');
            }
            $assocId = (int) $row['mundane_id'];
            $sponsorId = (int) $row['given_by_id'];
            if ($sponsorId <= 0 || ($uid !== $assocId && $uid !== $sponsorId)) {
                return self::refuse(3, "That association isn't yours to end.", 'not_yours');
            }
            if (Legend::isLegend($assocId) || Legend::isLegend($sponsorId)) {
                return self::refuse(3, Legend::REFUSED, 'legend');
            }
            $side   = $uid === $assocId ? 'recipient' : 'sponsor';
            $reason = $side === 'recipient' ? self::RELINQUISHED_REASON : self::RELEASED_REASON;
            self::exec(
                'UPDATE ' . DB_PREFIX . 'awards SET stripped_from = mundane_id, mundane_id = 0, revoked = 1, revoked_at = :revoked_at, revocation = :reason, revoked_by_id = ' . $uid
                . ' WHERE awards_id = ' . (int) $awardsId,
                ['reason' => $reason, 'revoked_at' => date('Y-m-d')]
            );
            $ctx = compact('row', 'assocId', 'sponsorId', 'side', 'reason');
            return ['Status' => 0];
        }, false);
        if ($result['Status'] !== 0) {
            return $result;
        }
        self::afterCommit(function () use ($uid, $awardsId, $ctx): void {
            Ork3::$Lib->dangeraudit->audit(
                'Beltline::end',
                ['by_whom_id' => $uid, 'AwardsId' => $awardsId, 'Side' => $ctx['side'], 'Reason' => $ctx['reason']],
                'Player',
                (int) $ctx['assocId'],
                $ctx['row'],
                null
            );
        });
        self::afterCommit(function () use ($ctx): void {
            $recipientEnded = $ctx['side'] === 'recipient';
            $toId = $recipientEnded ? (int) $ctx['sponsorId'] : (int) $ctx['assocId'];
            $type = $recipientEnded ? 'beltline_relinquished' : 'beltline_released';
            (new Notification())->AddWithId($toId, $type, self::noticeText($type, [
                'Sponsor' => self::persona((int) $ctx['sponsorId']), 'Associate' => self::persona((int) $ctx['assocId']),
                'Other' => '', 'Title' => (string) $ctx['row']['title_name'], 'Since' => '', 'AskedBy' => '',
            ]), self::profileLink($toId));
        });
        self::bust((int) $ctx['sponsorId'], (int) $ctx['assocId']);
        return ['Status' => 0, 'AwardsId' => $awardsId, 'Side' => $ctx['side'], 'Reason' => $ctx['reason']];
    }

    /**
     * A player ($fromId) is being merged into $toId; called by Player::MergePlayer
     * before the source row goes, so nothing here may leave a sponsor = associate pair:
     *  - every request between the two players is deleted (a pending one's notice is
     *    retired first);
     *  - a pending request between the merged-away player and a third party is
     *    re-pointed to the survivor, unless the survivor already has the same open
     *    request, in which case it is withdrawn and the third party is told; one that
     *    had lapsed is expired the way sweep() would;
     *  - resolved requests are re-pointed to the survivor;
     *  - an active association award between the two players (it would read as the
     *    survivor being their own peer) is ended as a revocation, like end().
     * One transaction; it joins the caller's if one is open (YapoMysql nests).
     * True on success.
     */
    public static function onMerge(int $fromId, int $toId): bool
    {
        $from = (int) $fromId;
        $to = (int) $toId;
        if ($from <= 0 || $to <= 0 || $from === $to) {
            return true;
        }
        $retire = [];
        $notices = [];
        $revoked = [];
        $result = self::transaction(function () use ($from, $to, &$retire, &$notices, &$revoked): array {
            if (self::tableReady()) {
                $t = DB_PREFIX . 'beltline_request';
                $pair = "((sponsor_id = {$from} AND associate_id = {$to}) OR (sponsor_id = {$to} AND associate_id = {$from}))";
                foreach (self::rows("SELECT status, IFNULL(notification_id, 0) AS nid FROM {$t} WHERE {$pair} FOR UPDATE", [], ['status', 'nid']) as $r) {
                    if ($r['status'] === 'pending') {
                        $retire[] = (int) $r['nid'];
                    }
                }
                self::exec("DELETE FROM {$t} WHERE {$pair}");

                $cols = ['id', 'sponsor_id', 'associate_id', 'requested_by_id', 'award_id', 'kingdomaward_id', 'custom_name', 'pending_key', 'nid', 'expired'];
                $open = self::rows(
                    "SELECT beltline_request_id AS id, sponsor_id, associate_id, requested_by_id, award_id, kingdomaward_id, custom_name, IFNULL(pending_key, '') AS pending_key,
                            IFNULL(notification_id, 0) AS nid, (expires_at <= NOW()) AS expired
                     FROM {$t} WHERE status = 'pending' AND (sponsor_id = {$from} OR associate_id = {$from}) FOR UPDATE",
                    [],
                    $cols
                );
                $survivor = self::persona($to);
                foreach ($open as $r) {
                    $id = (int) $r['id'];
                    $sponsor = (int) $r['sponsor_id'] === $from ? $to : (int) $r['sponsor_id'];
                    $assoc = (int) $r['associate_id'] === $from ? $to : (int) $r['associate_id'];
                    $reqBy = (int) $r['requested_by_id'] === $from ? $to : (int) $r['requested_by_id'];
                    $third = $sponsor === $to ? $assoc : $sponsor;
                    if ((int) $r['expired'] === 1) {
                        self::exec("UPDATE {$t} SET status = 'expired', pending_key = NULL, resolved_at = NOW(), resolved_by_id = NULL WHERE beltline_request_id = {$id}");
                        $retire[] = (int) $r['nid'];
                        $notices[] = [$reqBy, 'beltline_expired', ['Other' => $reqBy === $to ? self::persona($third) : $survivor, 'Title' => self::requestTitleName($r)]];
                        continue;
                    }
                    $parts = explode(':', (string) $r['pending_key'], 4);
                    $key = sprintf('%d:%d:%d', $sponsor, $assoc, (int) $r['award_id']) . (isset($parts[3]) ? ':' . $parts[3] : '');
                    $clash = self::rows(
                        "SELECT beltline_request_id AS id, requested_by_id, sponsor_id, associate_id, kingdomaward_id, custom_name, IFNULL(notification_id, 0) AS nid, (expires_at <= NOW()) AS expired
                         FROM {$t} WHERE pending_key = :k AND beltline_request_id <> {$id} FOR UPDATE",
                        ['k' => $key],
                        ['id', 'requested_by_id', 'sponsor_id', 'associate_id', 'kingdomaward_id', 'custom_name', 'nid', 'expired']
                    );
                    if ($clash && (int) $clash[0]['expired'] === 1) {
                        // A lapsed twin only holds the key: expire it, as sweep() would.
                        $c = $clash[0];
                        self::exec("UPDATE {$t} SET status = 'expired', pending_key = NULL, resolved_at = NOW(), resolved_by_id = NULL WHERE beltline_request_id = " . (int) $c['id']);
                        $retire[] = (int) $c['nid'];
                        $cOther = (int) $c['requested_by_id'] === (int) $c['sponsor_id'] ? (int) $c['associate_id'] : (int) $c['sponsor_id'];
                        $notices[] = [(int) $c['requested_by_id'], 'beltline_expired', ['Other' => self::persona($cOther), 'Title' => self::requestTitleName($c)]];
                        $clash = [];
                    }
                    if ($clash) {
                        // The survivor already has this open request with the third party.
                        self::exec("UPDATE {$t} SET status = 'withdrawn', pending_key = NULL, resolved_at = NOW(), resolved_by_id = {$to} WHERE beltline_request_id = {$id}");
                        $retire[] = (int) $r['nid'];
                        $notices[] = [$third, 'beltline_merged', ['Other' => $survivor, 'Title' => self::requestTitleName($r)]];
                        continue;
                    }
                    self::exec(
                        "UPDATE {$t} SET sponsor_id = {$sponsor}, associate_id = {$assoc}, requested_by_id = {$reqBy}, pending_key = :k WHERE beltline_request_id = {$id}",
                        ['k' => $key]
                    );
                    if ((int) $r['nid'] > 0) {
                        // The notice was the merged-away player's when they were the responder.
                        self::exec('UPDATE ' . DB_PREFIX . "notification SET mundane_id = {$to} WHERE notification_id = " . (int) $r['nid'] . " AND mundane_id = {$from}");
                    }
                }
                foreach (['sponsor_id', 'associate_id', 'requested_by_id', 'resolved_by_id'] as $col) {
                    self::exec("UPDATE {$t} SET {$col} = {$to} WHERE {$col} = {$from}");
                }
            }

            // ork_awards: MergePlayer re-points mundane_id and given_by_id next, so an active
            // association between the two would become the survivor's own belt. End it.
            $revoked = self::rows(
                'SELECT ma.* FROM ' . DB_PREFIX . 'awards ma JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
                 LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
                 LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
                 WHERE ((ma.mundane_id = ' . $from . ' AND ma.given_by_id = ' . $to . ') OR (ma.mundane_id = ' . $to . ' AND ma.given_by_id = ' . $from . '))
                   AND (ma.revoked = 0 OR ma.revoked IS NULL) AND ' . Award::sqlProtegePredicate() . ' FOR UPDATE'
            );
            if ($revoked) {
                $ids = implode(',', array_map(fn ($r) => (int) $r['awards_id'], $revoked));
                self::exec(
                    'UPDATE ' . DB_PREFIX . "awards SET stripped_from = {$to}, mundane_id = 0, given_by_id = {$to}, revoked = 1, revoked_at = :revoked_at, revocation = :reason, revoked_by_id = 0
                     WHERE awards_id IN ({$ids})",
                    ['reason' => self::MERGED_REASON, 'revoked_at' => date('Y-m-d')]
                );
            }
            return ['Status' => 0];
        }, false);
        if ($result['Status'] !== 0) {
            return false;
        }
        foreach (array_unique(array_filter($retire)) as $nid) {
            self::afterCommit(function () use ($nid): void {
                (new Notification())->Retire((int) $nid);
            });
        }
        foreach ($notices as [$toWhom, $type, $p]) {
            self::afterCommit(function () use ($toWhom, $type, $p): void {
                (new Notification())->AddWithId((int) $toWhom, $type, self::noticeText($type, $p), self::profileLink((int) $toWhom));
            });
        }
        foreach ($revoked as $row) {
            self::afterCommit(function () use ($row, $from, $to): void {
                Ork3::$Lib->dangeraudit->audit('Beltline::onMerge', ['FromMundaneId' => $from, 'ToMundaneId' => $to, 'AwardsId' => (int) $row['awards_id'], 'Reason' => self::MERGED_REASON], 'Player', $to, $row, null);
            });
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Pure helpers
    // ------------------------------------------------------------------

    public const BAD_CUSTOM_NAME_TEXT = 'Use 3 to 60 characters: letters, numbers, spaces, hyphens, apostrophes, periods, commas or ampersands, with at least one letter.';

    /**
     * A write-in title cleaned for storage, or null when it isn't acceptable:
     * tags stripped, whitespace collapsed, 3-60 characters of letters, digits,
     * space and - ' ’ . , &, with at least one letter. Case is preserved.
     */
    public static function cleanCustomName(string $name): ?string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', strip_tags($name)));
        $len = mb_strlen($clean, 'UTF-8');
        if ($len < self::CUSTOM_NAME_MIN || $len > self::CUSTOM_NAME_MAX) {
            return null;
        }
        if (!preg_match("/^[\\p{L}\\p{M}\\p{Nd} \\-'\u{2019}.,&]+$/u", $clean) || !preg_match('/\\p{L}/u', $clean)) {
            return null;
        }
        // ork_notification is utf8mb3: a letter outside the BMP would fail the notice insert
        // and the responder would never be told. Refuse it here instead.
        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $clean)) {
            return null;
        }
        return $clean;
    }

    /** Normalised Y-m-d, or null when not a real date from MIN_DATE through tomorrow (server clock). */
    public static function checkDate(string $date): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        if ($date < self::MIN_DATE || $date > date('Y-m-d', strtotime('+1 day'))) {
            return null;
        }
        return $date;
    }

    /**
     * The in-app notice for a beltline event, at most 400 characters. $p keys:
     * Sponsor, Associate, Other, Title, Since, AskedBy ('sponsor'|'associate').
     *
     * @param array<string, string> $p
     */
    public static function noticeText(string $type, array $p): string
    {
        $get = fn (string $k): string => mb_substr((string) ($p[$k] ?? ''), 0, 80);
        $title = (string) ($p['Title'] ?? '');
        switch ($type) {
            case 'beltline_request':
                $text = ($p['AskedBy'] ?? 'sponsor') === 'associate'
                    ? $get('Associate') . " says you took them as their {$title} (since " . ($p['Since'] ?? '') . '). Confirm or decline on your My Beltline card.'
                    : $get('Sponsor') . " has named you as their {$title} (since " . ($p['Since'] ?? '') . '). Confirm or decline on your My Beltline card.';
                break;
            case 'beltline_confirmed':
                $text = $get('Other') . ' confirmed your beltline request. ' . $get('Associate') . " is now recorded as {$title} to " . $get('Sponsor') . '.';
                break;
            case 'beltline_declined':
                $text = $get('Other') . " declined your beltline request ({$title}).";
                break;
            case 'beltline_merged':
                $text = 'A duplicate beltline request with ' . $get('Other') . " ({$title}) was closed because their ORK records were merged. The matching request is still open.";
                break;
            case 'beltline_expired':
                $text = 'Your beltline request to ' . $get('Other') . " ({$title}) expired without an answer. You can send it again.";
                break;
            case 'beltline_relinquished':
                $text = $get('Associate') . " relinquished their {$title} belt to you. It is recorded as a revocation; a park or Kingdom officer can restore it.";
                break;
            case 'beltline_released':
                $text = $get('Sponsor') . " released you as their {$title}. It is recorded as a revocation; a park or Kingdom officer can restore it.";
                break;
            default:
                return '';
        }
        return mb_substr($text, 0, 400);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** Decline or withdraw: lock the row, check the actor, close it. */
    private static function close(int $uid, int $requestId, string $to): array
    {
        if ($uid <= 0) {
            return self::refuse(5, 'Not logged in', 'not_logged_in');
        }
        $ctx = [];
        $result = self::transaction(function () use ($uid, $requestId, $to, &$ctx): array {
            $req = self::lockRequest($requestId);
            if ($req === null) {
                return self::refuse(1, 'That request no longer exists.', 'not_found');
            }
            $reqBy = (int) $req['requested_by_id'];
            if ($uid !== (int) $req['sponsor_id'] && $uid !== (int) $req['associate_id']) {
                return self::refuse(3, "That request isn't addressed to you.", 'not_yours');
            }
            if ($to === 'withdrawn' && $uid !== $reqBy) {
                return self::refuse(3, 'Only the person who sent a request can withdraw it.', 'not_yours');
            }
            if ($to === 'declined' && $uid === $reqBy) {
                return self::refuse(3, self::persona($uid === (int) $req['sponsor_id'] ? (int) $req['associate_id'] : (int) $req['sponsor_id']) . ' has to answer this request, not you.', 'not_yours');
            }
            if ($req['status'] !== 'pending' || (int) $req['expired'] === 1) {
                // Expired but not yet swept reads as expired, the same as confirm().
                return self::refuse(1, 'This request is no longer open.', 'not_open');
            }
            self::exec(
                "UPDATE " . DB_PREFIX . "beltline_request SET status = :st, pending_key = NULL, resolved_at = NOW(), resolved_by_id = {$uid}
                 WHERE beltline_request_id = " . (int) $requestId,
                ['st' => $to]
            );
            $ctx = ['req' => $req, 'reqBy' => $reqBy];
            return ['Status' => 0];
        });
        if ($result['Status'] !== 0) {
            return $result;
        }
        $req = $ctx['req'];
        self::afterCommit(function () use ($req): void {
            (new Notification())->Retire((int) $req['notification_id']);
        });
        if ($to === 'declined') {
            self::afterCommit(function () use ($req, $ctx, $uid): void {
                (new Notification())->AddWithId((int) $ctx['reqBy'], 'beltline_declined', self::noticeText('beltline_declined', [
                    'Other' => self::persona($uid), 'Title' => self::requestTitleName($req),
                ]), self::profileLink((int) $ctx['reqBy']));
            });
        }
        return ['Status' => 0, 'RequestId' => $requestId];
    }

    /** Expire this player's pending requests that ran out or involve a Legend. */
    private static function sweep(int $uid): void
    {
        if (!self::tableReady()) {
            return;
        }
        $t = DB_PREFIX . 'beltline_request';
        $expired = [];
        $result = self::transaction(function () use ($uid, $t, &$expired): array {
            $expired = self::rows(
                "SELECT r.beltline_request_id AS id, r.requested_by_id AS requested_by_id, r.sponsor_id AS sponsor_id, r.associate_id AS associate_id,
                        r.notification_id AS notification_id, r.kingdomaward_id AS kingdomaward_id, r.custom_name AS custom_name
                 FROM {$t} r JOIN " . DB_PREFIX . 'mundane s ON s.mundane_id = r.sponsor_id JOIN ' . DB_PREFIX . "mundane a ON a.mundane_id = r.associate_id
                 WHERE r.status = 'pending' AND (r.sponsor_id = {$uid} OR r.associate_id = {$uid})
                   AND (r.expires_at <= NOW() OR s.is_legend = 1 OR a.is_legend = 1) FOR UPDATE",
                [],
                ['id', 'requested_by_id', 'sponsor_id', 'associate_id', 'notification_id', 'kingdomaward_id', 'custom_name']
            );
            if ($expired) {
                $ids = implode(',', array_map(fn ($r) => (int) $r['id'], $expired));
                self::exec("UPDATE {$t} SET status = 'expired', pending_key = NULL, resolved_at = NOW(), resolved_by_id = NULL WHERE beltline_request_id IN ({$ids})");
            }
            return ['Status' => 0];
        });
        if ($result['Status'] !== 0) {
            return;
        }
        foreach ($expired as $r) {
            $other = (int) $r['requested_by_id'] === (int) $r['sponsor_id'] ? (int) $r['associate_id'] : (int) $r['sponsor_id'];
            self::afterCommit(function () use ($r): void {
                (new Notification())->Retire((int) $r['notification_id']);
            });
            self::afterCommit(function () use ($r, $other): void {
                (new Notification())->AddWithId((int) $r['requested_by_id'], 'beltline_expired', self::noticeText('beltline_expired', [
                    'Other' => self::persona($other), 'Title' => self::requestTitleName($r),
                ]), self::profileLink((int) $r['requested_by_id']));
            });
        }
    }

    /**
     * Confirmed associations. $side 'peer' = viewer is the associate (rows
     * name the sponsor); 'associate' = viewer is the sponsor.
     *
     * @return list<array<string, mixed>>
     */
    private static function associations(string $side, string $where): array
    {
        $peer = $side === 'peer';
        $rows = self::rows(
            'SELECT ma.awards_id AS AwardsId, ' . ($peer ? 'ma.given_by_id' : 'ma.mundane_id') . ' AS OtherId, m.persona AS Persona,
                    COALESCE(NULLIF(ma.custom_name,\'\'), ka.name, a.name) AS TitleName, ' . Award::sqlProtegePeerage() . ' AS Peerage, ma.date AS Date
             FROM ' . DB_PREFIX . 'awards ma
             JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
             LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
             JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ' . ($peer ? 'ma.given_by_id' : 'ma.mundane_id') . '
             WHERE ' . $where . ' AND ma.given_by_id > 0 AND ' . Award::sqlProtegePredicate() . ' AND (ma.revoked = 0 OR ma.revoked IS NULL)
             ORDER BY ' . Award::sqlProtegeOrder() . ', m.persona ASC',
            [],
            ['AwardsId', 'OtherId', 'Persona', 'TitleName', 'Peerage', 'Date']
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'AwardsId'                      => (int) $r['AwardsId'],
                $peer ? 'PeerId' : 'RecipientId' => (int) $r['OtherId'],
                'Persona'                       => (string) $r['Persona'],
                'TitleName'                     => (string) $r['TitleName'],
                'Peerage'                       => (string) $r['Peerage'],
                'Date'                          => (string) $r['Date'],
            ];
        }
        return $out;
    }

    /**
     * Pending-row shapes, from $uid's side.
     *
     * @return list<array<string, mixed>>
     */
    private static function pendingRows(int $uid, string $where): array
    {
        $t = DB_PREFIX . 'beltline_request';
        $rows = self::rows(
            "SELECT r.beltline_request_id AS rid, r.requested_by_id AS requested_by_id, r.sponsor_id AS sponsor_id, r.associate_id AS associate_id,
                    r.kingdomaward_id AS kaid, r.award_id AS award_id, IF(r.custom_name <> '', r.custom_name, ka.name) AS title_name, COALESCE(alias.peerage, a.peerage) AS peerage,
                    r.custom_name AS custom_name, IF(r.custom_name <> '', alias.peerage, '') AS alias_peerage, r.start_date AS start_date,
                    r.note AS note, r.created_at AS created_at, r.expires_at AS expires_at, IFNULL(r.notification_id, 0) AS nid, om.persona AS other_persona
             FROM {$t} r
             LEFT JOIN " . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = r.kingdomaward_id
             LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = r.award_id
             LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = r.alias_award_id
             LEFT JOIN ' . DB_PREFIX . "mundane om ON om.mundane_id = IF(r.sponsor_id = {$uid}, r.associate_id, r.sponsor_id)
             WHERE {$where} ORDER BY r.created_at DESC, r.beltline_request_id DESC",
            [],
            ['rid', 'requested_by_id', 'sponsor_id', 'associate_id', 'kaid', 'award_id', 'title_name', 'peerage', 'custom_name', 'alias_peerage', 'start_date', 'note', 'created_at', 'expires_at', 'nid', 'other_persona']
        );
        $out = [];
        foreach ($rows as $r) {
            $iAmSponsor = (int) $r['sponsor_id'] === $uid;
            $out[] = [
                'RequestId'      => (int) $r['rid'],
                'Direction'      => (int) $r['requested_by_id'] === $uid ? 'outgoing' : 'incoming',
                'OtherIs'        => $iAmSponsor ? 'associate' : 'peer',
                'OtherId'        => $iAmSponsor ? (int) $r['associate_id'] : (int) $r['sponsor_id'],
                'OtherPersona'   => (string) $r['other_persona'],
                'KingdomAwardId' => (int) $r['kaid'],
                'AwardId'        => (int) $r['award_id'],
                'TitleName'      => (string) $r['title_name'],
                'Peerage'        => (string) $r['peerage'],
                'CustomName'     => (string) $r['custom_name'],
                'AliasPeerage'   => (string) $r['alias_peerage'],
                'StartDate'      => (string) $r['start_date'],
                'Note'           => (string) $r['note'],
                'CreatedAt'      => (string) $r['created_at'],
                'ExpiresAt'      => (string) $r['expires_at'],
                'NotificationId' => (int) $r['nid'],
            ];
        }
        return $out;
    }

    /**
     * The distinct effective peerages (Knight, Paragon, Squire, Man-At-Arms)
     * the player holds on active awards. Aliases count through the effective peerage.
     *
     * @return list<string>
     */
    private static function heldPeerages(int $mundaneId): array
    {
        $rows = self::rows(
            'SELECT DISTINCT ' . Award::sqlProtegePeerage() . ' AS peerage
             FROM ' . DB_PREFIX . 'awards ma JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
             LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
             WHERE ma.mundane_id = ' . (int) $mundaneId . " AND (ma.revoked = 0 OR ma.revoked IS NULL)
               AND (COALESCE(alias.peerage, a.peerage) IN ('Knight','Paragon') OR " . Award::sqlProtegePredicate('ma', 'a', 'alias', 'ka', ['Squire', 'Man-At-Arms']) . ')',
            [],
            ['peerage']
        );
        $holders = ['Knight', 'Squire', 'Man-At-Arms', 'Paragon'];
        $out = [];
        foreach ($rows as $r) {
            if (in_array($r['peerage'], $holders, true)) {
                $out[] = (string) $r['peerage'];
            }
        }
        return $out;
    }

    /** awards_id of an active matching association row, or 0. */
    private static function activeAssociation(int $associateId, int $sponsorId, string $peerage): int
    {
        $rows = self::rows(
            'SELECT ma.awards_id AS awards_id FROM ' . DB_PREFIX . 'awards ma JOIN ' . DB_PREFIX . 'award a ON a.award_id = ma.award_id
             LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
             WHERE ma.mundane_id = ' . (int) $associateId . ' AND ma.given_by_id = ' . (int) $sponsorId . ' AND (ma.revoked = 0 OR ma.revoked IS NULL)
               AND ' . Award::sqlProtegePredicate() . ' AND ' . Award::sqlProtegePeerage() . ' = :peerage ORDER BY ma.awards_id LIMIT 1',
            ['peerage' => $peerage],
            ['awards_id']
        );
        return (int) ($rows[0]['awards_id'] ?? 0);
    }

    /** Refusal for an already-open request on this key, or null. */
    private static function duplicateRefusal(string $key, int $uid, string $otherPersona): ?array
    {
        $rows = self::rows(
            'SELECT beltline_request_id AS id, requested_by_id AS by_id FROM ' . DB_PREFIX . "beltline_request WHERE pending_key = :k AND status = 'pending' AND expires_at > NOW() LIMIT 1",
            ['k' => $key],
            ['id', 'by_id']
        );
        if (!$rows) {
            return null;
        }
        if ((int) $rows[0]['by_id'] === $uid) {
            return self::refuse(1, "You already asked {$otherPersona} about this. Waiting for their answer.", 'already_pending');
        }
        return self::refuse(1, "{$otherPersona} already asked you to confirm this.", 'incoming_exists', ['RequestId' => (int) $rows[0]['id']]);
    }

    /** @return array<string, mixed>|null the locked request row, with `expired` computed on the DB clock */
    private static function lockRequest(int $requestId): ?array
    {
        $rows = self::rows(
            'SELECT beltline_request_id, sponsor_id, associate_id, requested_by_id, award_id, kingdomaward_id, custom_name, alias_award_id, start_date, note, status, notification_id,
                    (expires_at <= NOW()) AS expired
             FROM ' . DB_PREFIX . 'beltline_request WHERE beltline_request_id = ' . (int) $requestId . ' FOR UPDATE',
            [],
            ['beltline_request_id', 'sponsor_id', 'associate_id', 'requested_by_id', 'award_id', 'kingdomaward_id', 'custom_name', 'alias_award_id', 'start_date', 'note', 'status', 'notification_id', 'expired']
        );
        return $rows[0] ?? null;
    }

    /** Title name a request shows: the write-in when there is one, else the kingdom title's name. @param array<string, mixed> $req */
    private static function requestTitleName(array $req): string
    {
        $custom = (string) ($req['custom_name'] ?? '');
        if ($custom !== '') {
            return $custom;
        }
        $ka = self::titleRow((int) $req['kingdomaward_id'], true);
        return (string) ($ka['name'] ?? '');
    }

    /**
     * Re-validate a pending write-in request at confirm time and shape it like titleRow().
     * Null when the name, the base rank or the associate kingdom's Custom Title no longer fit.
     *
     * @param array<string, mixed> $req
     * @param array<string, mixed> $assoc
     * @return array<string, mixed>|null
     */
    private static function customTitleRow(array $req, array $assoc): ?array
    {
        $name = self::cleanCustomName((string) $req['custom_name']);
        $alias = self::rows(
            'SELECT peerage FROM ' . DB_PREFIX . 'award WHERE award_id = ' . (int) $req['alias_award_id'] . ' AND is_title = 1',
            [],
            ['peerage']
        );
        $peerage = (string) ($alias[0]['peerage'] ?? '');
        $awardId = self::customTitleAwardId();
        $ka = self::customTitleKingdomAwardId((int) $assoc['kingdom_id']);
        if ($name === null || !in_array($peerage, Award::BeltlineSelfServiceRanks(), true) || $awardId <= 0
            || $ka <= 0 || $ka !== (int) $req['kingdomaward_id'] || $awardId !== (int) $req['award_id']) {
            return null;
        }
        return ['name' => $name, 'peerage' => $peerage, 'award_id' => $awardId, 'kingdomaward_id' => $ka];
    }

    /** award_id of the shared 'Custom Title' award; 0 if none. */
    private static function customTitleAwardId(): int
    {
        if (self::$customTitleAwardId === null) {
            $rows = self::rows("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Custom Title' AND officer_role = 'none' ORDER BY award_id LIMIT 1", [], ['award_id']);
            self::$customTitleAwardId = (int) ($rows[0]['award_id'] ?? 0);
        }
        return self::$customTitleAwardId;
    }

    /** The global title award (not Lord's Page) for a self-service peerage; 0 if none. */
    private static function baseAwardId(string $peerage): int
    {
        if (!in_array($peerage, Award::BeltlineSelfServiceRanks(), true)) {
            return 0;
        }
        if (!isset(self::$baseAwardIds[$peerage])) {
            $rows = self::rows('SELECT award_id FROM ' . DB_PREFIX . 'award WHERE peerage = :p AND is_title = 1 ORDER BY award_id LIMIT 1', ['p' => $peerage], ['award_id']);
            self::$baseAwardIds[$peerage] = (int) ($rows[0]['award_id'] ?? 0);
        }
        return self::$baseAwardIds[$peerage];
    }

    /** The kingdom's (enabled) Custom Title kingdomaward_id; 0 if it has none. */
    private static function customTitleKingdomAwardId(int $kingdomId): int
    {
        $awardId = self::customTitleAwardId();
        if ($kingdomId <= 0 || $awardId <= 0) {
            return 0;
        }
        $rows = self::rows(
            'SELECT ka.kingdomaward_id AS kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward ka WHERE ka.kingdom_id = ' . (int) $kingdomId . ' AND ka.award_id = ' . (int) $awardId
            . self::kaEnabledSql() . ' ORDER BY ka.kingdomaward_id LIMIT 1',
            [],
            ['kingdomaward_id']
        );
        return (int) ($rows[0]['kingdomaward_id'] ?? 0);
    }

    /**
     * The customAlias block of options(): one entry per self-service rank with the
     * same sponsor eligibility and Reason text the kingdom titles use.
     *
     * @param list<string> $sponsorRanks
     * @return array<string, mixed>
     */
    private static function customAliasOptions(array $sponsorRanks, string $sponsorPersona, int $associateKingdomId, bool $evaluateKingdom): array
    {
        $labels = Award::ProtegePeerageLabels();
        $ranks = [];
        $any = false;
        try {
            foreach (Award::BeltlineSelfServiceRanks() as $rank) {
                $base = self::baseAwardId($rank);
                $allowed = $base > 0 && in_array($rank, $sponsorRanks, true);
                $any = $any || $allowed;
                $ranks[] = [
                    'Peerage'     => $rank,
                    'Label'       => $labels[$rank]['one'] ?? $rank,
                    'BaseAwardId' => $base,
                    'Allowed'     => $allowed,
                    'Reason'      => $allowed || $sponsorPersona === '' ? '' : Award::BeltlineSponsorIneligibleText($rank, $sponsorPersona),
                ];
            }
            $available = $evaluateKingdom && $any && self::customTitleKingdomAwardId($associateKingdomId) > 0;
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
            $available = false;
        }
        return ['available' => $available, 'minLength' => self::CUSTOM_NAME_MIN, 'maxLength' => self::CUSTOM_NAME_MAX, 'ranks' => $ranks];
    }

    /**
     * A kingdom title for request()/confirm(); null when missing or disabled.
     * $includeDisabled is for naming an existing request's title in a notice only.
     *
     * @return array<string, mixed>|null
     */
    private static function titleRow(int $kingdomAwardId, bool $includeDisabled = false): ?array
    {
        if ($kingdomAwardId <= 0) {
            return null;
        }
        $rows = self::rows(
            'SELECT ka.kingdomaward_id AS kingdomaward_id, ka.kingdom_id AS kingdom_id, ka.award_id AS award_id, ka.name AS name, ka.is_title AS is_title, a.peerage AS peerage
             FROM ' . DB_PREFIX . 'kingdomaward ka JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id WHERE ka.kingdomaward_id = ' . (int) $kingdomAwardId
            . ($includeDisabled ? '' : self::kaEnabledSql()),
            [],
            ['kingdomaward_id', 'kingdom_id', 'award_id', 'name', 'is_title', 'peerage']
        );
        return $rows[0] ?? null;
    }

    /** @return array<string, mixed>|null */
    private static function player(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $cols = ['mundane_id', 'persona', 'park_id', 'kingdom_id', 'suspended', 'penalty_box', 'is_legend'];
        $rows = self::rows('SELECT ' . implode(', ', $cols) . ' FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $id, [], $cols);
        return $rows[0] ?? null;
    }

    private static function persona(int $id): string
    {
        $p = self::player($id);
        return $p === null ? '' : (string) $p['persona'];
    }

    /** @param array<string, mixed> $p */
    private static function unavailable(array $p): bool
    {
        return (int) $p['suspended'] !== 0 || (int) $p['penalty_box'] !== 0 || (int) $p['is_legend'] !== 0;
    }

    private static function unavailableText(string $persona): string
    {
        return "{$persona} can't confirm requests in the ORK. A Kingdom officer can record this for you.";
    }

    /** trim(strip_tags()) the note; null when it isn't valid UTF-8 or is over the limit. */
    private static function cleanNote(string $note): ?string
    {
        if (!mb_check_encoding($note, 'UTF-8')) {
            return null;
        }
        $clean = trim(strip_tags($note));
        return mb_strlen($clean, 'UTF-8') > self::MAX_NOTE_CHARS ? null : $clean;
    }

    private static function profileLink(int $recipientId): string
    {
        return (defined('UIR') ? UIR : '') . 'Player/profile/' . $recipientId;
    }

    /** Quoted self-service rank literals, from Award only. */
    private static function rankList(): string
    {
        return "'" . implode("','", Award::BeltlineSelfServiceRanks()) . "'";
    }

    /**
     * A Status 0 options() answer that offers no titles, with the reason.
     *
     * @param array<string, mixed> $other
     * @return array<string, mixed>
     */
    private static function optionsShell(array $other, int $otherId, int $sponsorId, int $associateId, string $blocked): array
    {
        return [
            'Status'    => 0,
            'Other'     => ['MundaneId' => $otherId, 'Persona' => (string) $other['persona']],
            'Sponsor'   => ['MundaneId' => $sponsorId, 'Persona' => self::persona($sponsorId)],
            'Associate' => ['MundaneId' => $associateId, 'Persona' => self::persona($associateId)],
            'Titles'    => [],
            'Blocked'   => $blocked,
            'CustomAlias' => self::customAliasOptions(self::sponsorRanks($sponsorId), self::persona($sponsorId), 0, false),
        ];
    }

    private static function bust(int ...$ids): void
    {
        foreach ($ids as $id) {
            try {
                Ork3::$Lib->player->bustPlayerProfileCaches($id);
            } catch (Throwable $e) {
                error_log('Beltline: ' . $e->getMessage());
            }
        }
    }

    /** A side effect after a committed transition: logged, never thrown. */
    private static function afterCommit(callable $effect): void
    {
        try {
            $effect();
        } catch (Throwable $e) {
            error_log('Beltline: ' . $e->getMessage());
        }
    }

    /** Is ork_beltline_request deployed? Memoised for the request; a yes is also cached across requests. */
    private static function tableReady(): bool
    {
        if (self::$tableReady === null) {
            try {
                self::$tableReady = self::schemaHas(
                    'table.beltline_request',
                    "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . DB_PREFIX . "beltline_request'"
                );
            } catch (Throwable $e) {
                return false;
            }
        }
        return self::$tableReady;
    }

    /** Does ork_kingdomaward have a `disabled` column here (it does in production)? Memoised like tableReady(). */
    private static function kaHasDisabled(): bool
    {
        if (self::$kaHasDisabled === null) {
            self::$kaHasDisabled = self::schemaHas(
                'column.kingdomaward.disabled',
                "SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '" . DB_PREFIX . "kingdomaward' AND column_name = 'disabled'"
            );
        }
        return self::$kaHasDisabled;
    }

    /** ' AND <alias>.disabled = 0' where the column exists, else ''. Every kingdom-title lookup uses it. */
    private static function kaEnabledSql(string $alias = 'ka'): string
    {
        return self::kaHasDisabled() ? " AND {$alias}.disabled = 0" : '';
    }

    /**
     * A schema probe ($sql selects COUNT(*) AS n). A yes is cached for a day, so
     * steady-state pages skip information_schema; a no is never cached, so a
     * deploy is seen on the next request. Throws when the probe itself fails.
     */
    private static function schemaHas(string $what, string $sql): bool
    {
        $call = 'Beltline.schema';
        $key = (defined('DB_DATABASE') ? DB_DATABASE : '') . '.' . DB_PREFIX . '.' . $what;
        $cache = null;
        try {
            $cache = Ork3::$Lib->ghettocache ?? null;
            if ($cache !== null && $cache->get($call, $key, 86400) === 1) {
                return true;
            }
        } catch (Throwable $e) {
            $cache = null;
        }
        $rows = self::rows($sql, [], ['n']);
        $yes = (int) ($rows[0]['n'] ?? 0) > 0;
        if ($yes && $cache !== null) {
            try {
                $cache->cache($call, $key, 1);
            } catch (Throwable $e) {
                // A cache miss next time is harmless.
            }
        }
        return $yes;
    }

    private static function lastId(): int
    {
        $rows = self::rows('SELECT LAST_INSERT_ID() AS id', [], ['id']);
        return (int) ($rows[0]['id'] ?? 0);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function refuse(int $status, string $error, string $code, array $extra = []): array
    {
        return ['Status' => $status, 'Error' => $error, 'Code' => $code] + $extra;
    }

    /**
     * A SELECT as rows. A failed read throws rather than reading as "nothing there".
     * $cols names the selected aliases; when empty every column comes back.
     *
     * @param array<string, scalar> $bind
     * @param list<string> $cols
     * @return list<array<string, mixed>>
     */
    private static function rows(string $sql, array $bind = [], array $cols = []): array
    {
        global $DB;
        $DB->Clear();
        foreach ($bind as $k => $v) {
            $DB->$k = $v;
        }
        $rs = $DB->DataSet($sql);
        if (!$rs || !in_array($rs->__ERROR[0][1], ['00000', null], true)) {
            $DB->Clear();
            throw new RuntimeException('read failed: ' . $sql);
        }
        $rows = [];
        while ($rs->Next()) {
            if ($cols) {
                $row = [];
                foreach ($cols as $c) {
                    $row[$c] = $rs->$c;
                }
                $rows[] = $row;
            } else {
                $rows[] = $rs->CurrentFieldSet();
            }
        }
        $DB->Clear();
        return $rows;
    }

    /**
     * A write, throwing if it fails.
     *
     * @param array<string, scalar> $bind
     */
    private static function exec(string $sql, array $bind = []): void
    {
        global $DB;
        $DB->Clear();
        foreach ($bind as $k => $v) {
            $DB->$k = $v;
        }
        $ok = $DB->ExecuteChecked($sql);
        $DB->Clear();
        if (!$ok) {
            throw new RuntimeException('write failed: ' . $sql);
        }
    }

    /**
     * Run $work in a transaction. A non-zero Status rolls back and is returned;
     * an exception rolls back and becomes save_failed. $needsTable refuses when
     * ork_beltline_request is not deployed.
     *
     * @return array<string, mixed>
     */
    private static function transaction(callable $work, bool $needsTable = true): array
    {
        global $DB;
        $DB->BeginTrans();
        try {
            if ($needsTable && !self::tableReady()) {
                $DB->RollbackTrans();
                return self::refuse(1, self::SAVE_FAILED, 'save_failed');
            }
            $result = $work();
            if ($result['Status'] !== 0) {
                $DB->RollbackTrans();
                return $result;
            }
            if (!$DB->CommitTrans()) {
                throw new RuntimeException('commit failed');
            }
        } catch (Throwable $e) {
            $DB->RollbackTrans();
            error_log('Beltline: ' . $e->getMessage());
            return self::refuse(1, self::SAVE_FAILED, 'save_failed');
        }
        return $result;
    }
}
