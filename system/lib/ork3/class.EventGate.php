<?php

/**
 * Gate Mode: what the people at an event's gate need on one screen. Who is expected,
 * who has arrived, what they paid for, and registering someone new.
 *
 * Everything here is for those who may take the occurrence's attendance, except
 * GetTickets(), which gives a player their own tickets. A ticket without an RSVP is
 * never part of the public RSVP list or its counts.
 */
class EventGate extends Ork3
{
    public const METHODS = ['cash', 'card', 'online', 'other'];

    /** The most tickets one request may record, and the most credits one check-in may give. */
    private const MAX_TICKETS = 20;
    private const MAX_CREDITS = 10;

    /** How long a newcomer has to fill in the registration form. */
    private const NEWCOMER_LINK_SECONDS = 900;

    private const CHECKIN_OPENS_BEFORE = 86400;

    /** Matches shown per group of a player search. */
    private const SEARCH_LIMIT = 15;

    /**
     * SQL for whether player m is banned outright or serving a suspension; an event
     * treats them alike. The suspended flag outlives its end date until something
     * clears it.
     */
    public static function BannedSql(): string
    {
        return "(m.penalty_box = 1 OR (m.suspended = 1 AND (m.suspended_until IS NULL
            OR CAST(m.suspended_until AS CHAR) LIKE '0000%' OR m.suspended_until >= '" . date('Y-m-d') . "')))";
    }

    // ---- Reads for the gate -------------------------------------------------

    /**
     * What the gate page needs once: the occurrence, its ticket types, and the parks
     * a newcomer may join.
     */
    public function GetGate($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $types = [];
        $this->db->Clear();
        $fees = $this->db->DataSet(
            'SELECT admission_type, cost FROM ' . DB_PREFIX . 'event_fees
             WHERE event_calendardetail_id = ' . $gate['DetailId'] . ' ORDER BY sort_order, event_fees_id'
        );
        while ($fees && $fees->Next()) {
            $types[] = ['Type' => (string) $fees->admission_type, 'Cost' => (float) $fees->cost];
        }

        return [
            'Status' => Success(),
            'Event' => array_diff_key($gate, ['ActorId' => 1]),
            'TicketTypes' => $types,
            'Parks' => $this->newcomerParks($gate),
        ];
    }

    /**
     * Everyone the gate is dealing with, and the payment log. Pass back the Version of
     * the last answer: when nothing has changed only that comes back, so many devices
     * can ask every few seconds.
     */
    public function GetState($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $detailId = $gate['DetailId'];
        $version = $this->version($detailId);
        if ($version !== '' && $version === (string) ($request['Version'] ?? '')) {
            return ['Status' => Success(), 'Version' => $version, 'Changed' => false];
        }

        return [
            'Status' => Success(),
            'Version' => $version,
            'Changed' => true,
            'OccurrenceStatus' => $gate['OccurrenceStatus'],
            'People' => $this->people($detailId),
            'Payments' => $this->payments($detailId),
        ];
    }

    /** One player's arrival card, whether or not the event has heard of them before. */
    public function GetCard($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $people = valid_id($mundaneId) ? $this->people($gate['DetailId'], $mundaneId, true) : [];
        if (!$people) {
            return InvalidParameter('Player not found.');
        }

        return [
            'Status' => Success(),
            'Person' => $people[0],
            'Payments' => $this->payments($gate['DetailId'], $mundaneId),
        ];
    }

    /**
     * Players by name, nearest first, in the groups the event's Attendance tab uses:
     * the host park, the kingdom, everyone else. A banned player who matches is always
     * among them, however many others do.
     */
    public function SearchPlayers($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $query = trim((string) ($request['Query'] ?? ''));
        $parkId = $gate['ParkId'];
        $kingdomId = $gate['KingdomId'];
        // "kcg: name" and "kcg:ar name" say where to look, so there is nothing to group.
        $byAbbreviation = preg_match('/^[a-z0-9]{2,3}:[a-z0-9*]{0,3}\s+\S/i', $query) === 1;
        $groups = [];
        if (!$byAbbreviation && $kingdomId > 0) {
            if ($parkId > 0) {
                $groups['park'] = ['Park Members', 'kingdom_own', $parkId];
            }
            $groups['kingdom'] = ['Kingdom Members', 'kingdom_own', 0];
            $groups['else'] = ['Everyone Else', 'kingdom_exclude', 0];
        } else {
            $groups['else'] = ['Players', 'kingdom_all', 0];
        }

        $search = new SearchService();
        $base = [
            'Query' => $query,
            'KingdomId' => $kingdomId,
            'IncludeInactive' => true,
            'IncludeSuspended' => true,
            'Limit' => self::SEARCH_LIMIT,
        ];
        $found = [];
        $seen = [];
        $cut = false;
        foreach ($groups as $key => [, $scope, $scopePark]) {
            $found[$key] = [];
            $rows = $search->ScopedPlayerSearch($base + ['Scope' => $scope, 'ScopeParkId' => $scopePark]);
            $cut = $cut || count($rows) >= self::SEARCH_LIMIT;
            foreach ($rows as $row) {
                if (!isset($seen[$row['MundaneId']])) {
                    $seen[$row['MundaneId']] = true;
                    $found[$key][] = $row;
                }
            }
        }
        if ($cut) {
            foreach ($search->ScopedPlayerSearch($base + ['Scope' => 'kingdom_all', 'OnlyBanned' => true]) as $row) {
                if (isset($seen[$row['MundaneId']])) {
                    continue;
                }
                $key = isset($found['park']) && $row['ParkId'] === $parkId ? 'park'
                    : (isset($found['kingdom']) && $row['KingdomId'] === $kingdomId ? 'kingdom' : 'else');
                $seen[$row['MundaneId']] = true;
                $found[$key][] = $row;
            }
        }

        $banned = $this->bannedAmong(array_keys($seen));
        $out = [];
        foreach ($groups as $key => [$label]) {
            if ($found[$key]) {
                $out[] = ['Label' => $label, 'Players' => array_map(static fn (array $row): array => [
                    'MundaneId' => $row['MundaneId'],
                    'Persona' => (string) $row['Persona'],
                    'Abbr' => trim(($row['KAbbr'] ?? '') . ':' . ($row['PAbbr'] ?? ''), ':'),
                    'Active' => $row['Active'] === 1,
                    'Banned' => isset($banned[$row['MundaneId']]),
                ], $found[$key])];
            }
        }

        return ['Status' => Success(), 'Groups' => $out];
    }

    // ---- Check-in -----------------------------------------------------------

    /**
     * Checks a player in. A banned player is refused unless ConfirmBanned is sent: the
     * monarchy may allow it, but never without the gate having been told.
     */
    public function CheckIn($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $credits = $request['Credits'] ?? 1;
        if (!valid_id((int) ($request['ClassId'] ?? 0))) {
            return InvalidParameter('Choose a class.');
        }
        if (!is_numeric($credits) || (float) $credits <= 0 || (float) $credits > self::MAX_CREDITS) {
            return InvalidParameter('Credits must be more than 0 and no more than ' . self::MAX_CREDITS . '.');
        }
        if ($gate['OccurrenceStatus'] === 'cancelled') {
            return InvalidParameter('This event has been cancelled.');
        }
        if (!$gate['CheckinOpen']) {
            return InvalidParameter('Check-in opens ' . $gate['CheckinOpensLabel'] . '.');
        }
        $person = valid_id($mundaneId) ? ($this->people($gate['DetailId'], $mundaneId)[0] ?? null) : null;
        if ($person === null) {
            return InvalidParameter('Player not found.');
        }
        if ($person['AttendanceId'] > 0) {
            return InvalidParameter($person['Persona'] . ' is already checked in.');
        }
        if ($person['Banned'] && empty($request['ConfirmBanned'])) {
            return InvalidParameter($person['Persona'] . ' is banned. Contact a member of the monarchy immediately.');
        }

        $r = Ork3::$Lib->attendance->AddAttendance([
            'Token' => $request['Token'],
            'EventCalendarDetailId' => $gate['DetailId'],
            'MundaneId' => $mundaneId,
            'ClassId' => (int) $request['ClassId'],
            'Credits' => (float) $credits,
            'Date' => Event::DefaultAttendanceDate($gate['EventStart'], $gate['EventEnd']),
            'ReactivateInactive' => true,
        ]);
        if ((int) ($r['Status'] ?? 1) !== 0) {
            return $r;
        }

        return ['Status' => Success(), 'AttendanceId' => (int) $r['Detail']];
    }

    /** Takes back a check-in on this occurrence. */
    public function UndoCheckIn($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $attendanceId = (int) ($request['AttendanceId'] ?? 0);
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'attendance WHERE attendance_id = ' . $attendanceId
            . ' AND event_calendardetail_id = ' . $gate['DetailId'] . ' LIMIT 1'
        );
        if (!$row || !$row->Next()) {
            return InvalidParameter('That check-in was already undone.');
        }
        $r = Ork3::$Lib->attendance->RemoveAttendance([
            'Token' => $request['Token'],
            'AttendanceId' => $attendanceId,
        ]);

        return (int) ($r['Status'] ?? 1) === 0 ? ['Status' => Success()] : $r;
    }

    // ---- Payments -----------------------------------------------------------

    /**
     * Records what a player paid for, one row per ticket. A player who has not RSVP'd
     * is told once, and asked to join the list; it is never done for them.
     *
     * Tickets: [['Type' => string, 'Amount' => number], …]. Type is one of the event's
     * admission types, or any text for something else. RequestToken (32 hex digits) is
     * the caller's name for this request: sending it again records nothing new.
     */
    public function AddPayment($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $mundaneId = (int) ($request['MundaneId'] ?? 0);
        $method = (string) ($request['Method'] ?? '');
        $note = trim((string) ($request['Note'] ?? ''));
        $requestToken = strtolower((string) ($request['RequestToken'] ?? ''));
        $tickets = $request['Tickets'] ?? null;
        if (!in_array($method, self::METHODS, true)) {
            return InvalidParameter('Choose how they paid.');
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $requestToken)) {
            return InvalidParameter('RequestToken is required.');
        }
        if (mb_strlen($note) > 200) {
            return InvalidParameter('The note can be up to 200 characters.');
        }
        if (!is_array($tickets) || !$tickets || count($tickets) > self::MAX_TICKETS) {
            return InvalidParameter('Choose what they paid for.');
        }
        $lines = [];
        foreach (array_values($tickets) as $ticket) {
            $type = trim((string) (is_array($ticket) ? ($ticket['Type'] ?? '') : ''));
            $amount = is_array($ticket) ? ($ticket['Amount'] ?? null) : null;
            if ($type === '' || mb_strlen($type) > 100) {
                return InvalidParameter('Say what the payment is for, in up to 100 characters.');
            }
            if (!is_numeric($amount) || (float) $amount < 0 || (float) $amount >= 100000) {
                return InvalidParameter('Enter an amount of 0 or more for ' . $type . '.');
            }
            $lines[] = [$type, number_format((float) $amount, 2, '.', '')];
        }
        if (Legend::isLegend($mundaneId)) {
            return NoAuthorization(Legend::REFUSED);
        }
        $before = valid_id($mundaneId) ? ($this->people($gate['DetailId'], $mundaneId)[0] ?? null) : null;
        if ($before === null) {
            return InvalidParameter('Player not found.');
        }

        $values = [];
        $this->db->Clear();
        $this->db->method = $method;
        $this->db->note = $note;
        $this->db->request_token = $requestToken;
        $this->db->recorded_at = date('Y-m-d H:i:s');
        foreach ($lines as $i => [$type, $amount]) {
            $this->db->{'type' . $i} = $type;
            $values[] = "({$gate['DetailId']}, {$mundaneId}, :type{$i}, {$amount}, :method, :note, {$gate['ActorId']}, :recorded_at, :request_token, {$i})";
        }
        // One statement, so all of the tickets are recorded or none. IGNORE is for the
        // repeated request; whatever else goes wrong leaves the token with no rows.
        $this->db->Execute(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'event_payment
             (event_calendardetail_id, mundane_id, ticket_type, amount, method, note, recorded_by, recorded_at, request_token, line)
             VALUES ' . implode(', ', $values)
        );
        $this->db->Clear();
        $this->db->request_token = $requestToken;
        $rows = $this->db->DataSet(
            'SELECT event_payment_id FROM ' . DB_PREFIX . 'event_payment
             WHERE request_token = :request_token AND mundane_id = ' . $mundaneId . '
               AND event_calendardetail_id = ' . $gate['DetailId'] . ' ORDER BY line'
        );
        $ids = [];
        while ($rows && $rows->Next()) {
            $ids[] = (int) $rows->event_payment_id;
        }
        if (count($ids) !== count($lines)) {
            return ProcessingError('The payment could not be recorded. Please try again.');
        }

        if ($before['Rsvp'] === '' && !$before['Tickets'] && $before['AttendanceId'] === 0
            && !$gate['Ended'] && !$gate['IsDraft'] && $gate['OccurrenceStatus'] !== 'cancelled') {
            $this->inviteToRsvp($gate, $mundaneId);
        }

        return ['Status' => Success(), 'PaymentIds' => $ids];
    }

    /**
     * Voids payments on this occurrence, or with Restore puts voided ones back. Voided
     * rows stay in the log with who voided them.
     */
    public function VoidPayment($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($request['PaymentIds'] ?? []))));
        if (!$ids || count($ids) > self::MAX_TICKETS) {
            return InvalidParameter('Choose a payment.');
        }
        $restore = !empty($request['Restore']);
        $where = ' WHERE event_calendardetail_id = ' . $gate['DetailId'] . ' AND event_payment_id IN (' . implode(',', $ids) . ')';
        $this->db->Clear();
        $found = $this->db->DataSet('SELECT DISTINCT mundane_id FROM ' . DB_PREFIX . 'event_payment' . $where);
        $players = [];
        while ($found && $found->Next()) {
            $players[] = (int) $found->mundane_id;
        }
        if (!$players) {
            return InvalidParameter('Payment not found.');
        }
        $this->db->Clear();
        if (!$restore) {
            $this->db->voided_at = date('Y-m-d H:i:s');
        }
        $ok = $this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'event_payment SET '
            . ($restore ? 'voided_by = NULL, voided_at = NULL' : 'voided_by = ' . $gate['ActorId'] . ', voided_at = :voided_at')
            . $where . ' AND voided_at IS ' . ($restore ? 'NOT NULL' : 'NULL')
        );
        if (!$ok) {
            return ProcessingError('The payment could not be changed. Please try again.');
        }
        if (!$restore) {
            foreach ($players as $playerId) {
                $this->withdrawInvite($gate, $playerId);
            }
        }

        return ['Status' => Success()];
    }

    // ---- Newcomers ----------------------------------------------------------

    /**
     * A one-time registration link for someone with no ORK account. They fill it in on
     * their own phone, join the park chosen here, and appear at the gate to be checked
     * in. Those who may take attendance may make one, for the event's host park or any
     * other park of its kingdom.
     */
    public function CreateNewcomerLink($request): array
    {
        [$gate, $error] = $this->open($request);
        if ($error !== null) {
            return $error;
        }
        if ($gate['Ended']) {
            return InvalidParameter('This event has ended.');
        }
        $parks = array_column($this->newcomerParks($gate), 'ParkId');
        $parkId = (int) ($request['ParkId'] ?? 0);
        if (!in_array($parkId, $parks, true)) {
            return InvalidParameter('Choose the park they are joining.');
        }
        $token = bin2hex(random_bytes(24));
        $this->db->Clear();
        $this->db->token = $token;
        $this->db->created_at = date('Y-m-d H:i:s');
        $this->db->expires_at = date('Y-m-d H:i:s', time() + self::NEWCOMER_LINK_SECONDS);
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'selfreg_link (token, park_id, created_by, created_at, expires_at, event_calendardetail_id)
             VALUES (:token, ' . $parkId . ', ' . $gate['ActorId'] . ', :created_at, :expires_at, ' . $gate['DetailId'] . ')'
        );
        if (!$ok) {
            return ProcessingError('Could not make a registration code. Please try again.');
        }

        return ['Status' => Success(), 'LinkToken' => $token, 'SecondsRemaining' => self::NEWCOMER_LINK_SECONDS];
    }

    /**
     * The event a player has just registered at, for the "show this at the gate" page.
     * Null unless this very player used this link.
     */
    public function GetNewcomerWelcome(string $linkToken, int $mundaneId): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $linkToken) || !valid_id($mundaneId)) {
            return null;
        }
        $this->db->Clear();
        $this->db->token = $linkToken;
        $row = $this->db->DataSet(
            'SELECT e.event_id, e.name, cd.event_calendardetail_id
             FROM ' . DB_PREFIX . 'selfreg_link l
             JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_calendardetail_id = l.event_calendardetail_id
             JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             WHERE l.token = :token AND l.used_by = ' . $mundaneId . ' LIMIT 1'
        );
        if (!$row || !$row->Next()) {
            return null;
        }

        return [
            'EventId' => (int) $row->event_id,
            'EventCalendarDetailId' => (int) $row->event_calendardetail_id,
            'EventName' => (string) $row->name,
        ];
    }

    // ---- A player's own tickets ----------------------------------------------

    /**
     * The tickets a player holds, by occurrence: this one, or without one every
     * published occurrence that has not ended. For the player themselves. Callers must
     * not show it to anyone else.
     *
     * @return list<array<string, mixed>>
     */
    public function GetTickets(int $mundaneId, int $detailId = 0): array
    {
        if (!valid_id($mundaneId)) {
            return [];
        }
        $lastDay = 'DATE(CASE WHEN cd.event_end >= cd.event_start THEN cd.event_end ELSE cd.event_start END)';
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT cd.event_calendardetail_id, e.event_id, e.name, cd.event_start, cd.event_end, cd.occurrence_status,
                    p.ticket_type, r.status AS rsvp, IF(' . $lastDay . " < '" . date('Y-m-d') . "', 1, 0) AS ended,
                    EXISTS (SELECT 1 FROM " . DB_PREFIX . 'attendance a WHERE a.mundane_id = p.mundane_id
                            AND a.event_calendardetail_id = p.event_calendardetail_id) AS arrived
             FROM ' . DB_PREFIX . 'event_payment p
             JOIN ' . DB_PREFIX . 'event_calendardetail cd ON cd.event_calendardetail_id = p.event_calendardetail_id
             JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             LEFT JOIN ' . DB_PREFIX . 'event_rsvp r ON r.event_calendardetail_id = p.event_calendardetail_id AND r.mundane_id = p.mundane_id
             WHERE p.mundane_id = ' . $mundaneId . " AND p.voided_at IS NULL AND COALESCE(e.status, 'published') = 'published'
               AND " . ($detailId > 0 ? 'cd.event_calendardetail_id = ' . $detailId : $lastDay . " >= '" . date('Y-m-d') . "'") . '
             ORDER BY cd.event_start, cd.event_calendardetail_id, p.event_payment_id'
        );
        $events = [];
        while ($rows && $rows->Next()) {
            $id = (int) $rows->event_calendardetail_id;
            $events[$id] ??= [
                'EventId' => (int) $rows->event_id,
                'EventCalendarDetailId' => $id,
                'EventName' => (string) $rows->name,
                'EventStart' => (string) $rows->event_start,
                'EventEnd' => (string) $rows->event_end,
                'OccurrenceStatus' => (string) $rows->occurrence_status,
                'Rsvp' => (string) ($rows->rsvp ?? ''),
                // Whether to ask them to join the RSVP list.
                'AskToRsvp' => ($rows->rsvp ?? '') === '' && !(int) $rows->ended && !(int) $rows->arrived
                    && (string) $rows->occurrence_status !== 'cancelled',
                'Tickets' => [],
            ];
            $events[$id]['Tickets'][] = (string) $rows->ticket_type;
        }

        return array_values($events);
    }

    /**
     * Those who hold a ticket but have not RSVP'd, for whoever tells people about the
     * event or counts heads for it. Officers and staff only.
     *
     * @return list<int>
     */
    public function PaidWithoutRsvp(int $detailId): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT DISTINCT p.mundane_id FROM ' . DB_PREFIX . 'event_payment p
             LEFT JOIN ' . DB_PREFIX . 'event_rsvp r ON r.event_calendardetail_id = p.event_calendardetail_id AND r.mundane_id = p.mundane_id
             WHERE p.event_calendardetail_id = ' . $detailId . ' AND p.voided_at IS NULL AND r.rsvp_id IS NULL'
        );
        $ids = [];
        while ($rows && $rows->Next()) {
            $ids[] = (int) $rows->mundane_id;
        }

        return $ids;
    }

    /** Whether anything was ever recorded in this occurrence's payment log, voided or not. */
    public function HasPayments(int $detailId): bool
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'event_payment WHERE event_calendardetail_id = ' . $detailId . ' LIMIT 1'
        );

        return (bool) ($row && $row->Next());
    }

    // ---- Internals ----------------------------------------------------------

    /**
     * Checks the caller and loads the occurrence.
     *
     * @return array{0: array<string, mixed>, 1: ?array}
     */
    private function open(array $request): array
    {
        $actorId = (int) Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if ($actorId <= 0) {
            return [[], BadToken()];
        }
        $eventId = (int) ($request['EventId'] ?? 0);
        $detailId = (int) ($request['EventCalendarDetailId'] ?? 0);
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT e.name, e.status, e.kingdom_id, e.park_id, cd.at_park_id, cd.event_start, cd.event_end, cd.occurrence_status
             FROM ' . DB_PREFIX . 'event_calendardetail cd
             JOIN ' . DB_PREFIX . 'event e ON e.event_id = cd.event_id
             WHERE cd.event_calendardetail_id = ' . $detailId . ' AND e.event_id = ' . $eventId . ' LIMIT 1'
        );
        if (!$row || !$row->Next()) {
            return [[], InvalidParameter('Event occurrence not found.')];
        }
        $gate = [
            'ActorId' => $actorId,
            'EventId' => $eventId,
            'DetailId' => $detailId,
            'Name' => (string) $row->name,
            'IsDraft' => (string) ($row->status ?? 'published') !== 'published',
            'KingdomId' => (int) $row->kingdom_id,
            'ParkId' => (int) $row->at_park_id ?: (int) $row->park_id,
            'EventStart' => (string) $row->event_start,
            'EventEnd' => (string) $row->event_end,
            'OccurrenceStatus' => (string) $row->occurrence_status,
        ];
        if (!(new EventPlanning())->CanManageEventDetail($actorId, $eventId, $detailId, 'attendance')) {
            return [[], NoAuthorization()];
        }
        $startTs = (int) strtotime($gate['EventStart']);
        $endTs = max($startTs, (int) strtotime($gate['EventEnd']));
        $opensTs = $startTs - self::CHECKIN_OPENS_BEFORE;
        $gate['Ended'] = $endTs > 0 && date('Y-m-d', $endTs) < date('Y-m-d');
        $gate['CheckinOpen'] = ($startTs <= 0 || time() >= $opensTs) && $gate['OccurrenceStatus'] !== 'cancelled';
        $gate['CheckinOpensLabel'] = $startTs > 0 ? date('D, M j \a\t g:i A', $opensTs) : '';

        return [$gate, null];
    }

    /**
     * @param list<int> $mundaneIds
     * @return array<int, true> those of them who are banned, by id
     */
    private function bannedAmong(array $mundaneIds): array
    {
        if (!$mundaneIds) {
            return [];
        }
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT m.mundane_id FROM ' . DB_PREFIX . 'mundane m WHERE ' . self::BannedSql()
            . ' AND m.mundane_id IN (' . implode(',', array_map('intval', $mundaneIds)) . ')'
        );
        $banned = [];
        while ($rows && $rows->Next()) {
            $banned[(int) $rows->mundane_id] = true;
        }

        return $banned;
    }

    /** Changes whenever anything GetState() returns about this occurrence does. */
    private function version(int $detailId): string
    {
        $sum = static fn (string $columns): string => "COALESCE(CONCAT(COUNT(*), ':', SUM(CRC32(CONCAT_WS('|', {$columns})))), '')";
        $where = ' WHERE event_calendardetail_id = ' . $detailId . ')';
        $this->db->Clear();
        $row = $this->db->DataSet(
            "SELECT CONCAT_WS('/',
                (SELECT " . $sum('rsvp_id, mundane_id, status') . ' FROM ' . DB_PREFIX . 'event_rsvp' . $where . ',
                (SELECT ' . $sum('attendance_id, mundane_id, class_id, credits') . ' FROM ' . DB_PREFIX . 'attendance' . $where . ',
                (SELECT ' . $sum("event_payment_id, mundane_id, COALESCE(voided_at, '')") . ' FROM ' . DB_PREFIX . 'event_payment' . $where . ',
                (SELECT ' . $sum('selfreg_id, used_by') . ' FROM ' . DB_PREFIX . 'selfreg_link' . $where . ',
                (SELECT occurrence_status FROM ' . DB_PREFIX . 'event_calendardetail' . $where . ') AS version'
        );

        return ($row && $row->Next()) ? md5((string) $row->version) : '';
    }

    /**
     * The people of one occurrence: RSVP'd, holding a ticket, checked in, or registered
     * at its gate. With $mundaneId that one player, whatever they are to the event.
     * $lastClass adds LastClassId, which reads the player's whole attendance.
     *
     * @return list<array<string, mixed>>
     */
    private function people(int $detailId, int $mundaneId = 0, bool $lastClass = false): array
    {
        $on = ' WHERE event_calendardetail_id = ' . $detailId;
        $source = $mundaneId > 0
            ? 'SELECT ' . $mundaneId . ' AS mundane_id'
            : 'SELECT mundane_id FROM ' . DB_PREFIX . 'event_rsvp' . $on
                . ' UNION SELECT mundane_id FROM ' . DB_PREFIX . 'attendance' . $on
                . ' UNION SELECT mundane_id FROM ' . DB_PREFIX . 'event_payment' . $on . ' AND voided_at IS NULL'
                . ' UNION SELECT used_by FROM ' . DB_PREFIX . 'selfreg_link' . $on . ' AND used_by > 0';
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT m.mundane_id, m.persona, m.active, m.waivered, ' . self::BannedSql() . ' AS banned, m.penalty_box, m.suspended_until, m.is_legend, m.has_image,
                    p.name AS park_name, p.abbreviation AS park_abbr, k.name AS kingdom_name, k.abbreviation AS kingdom_abbr,
                    r.status AS rsvp, a.attendance_id, a.credits, a.entered_at, a.entry_method, c.name AS class_name, bw.persona AS by_persona,
                    EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'selfreg_link l WHERE l.event_calendardetail_id = ' . $detailId . ' AND l.used_by = m.mundane_id) AS is_new'
                    . ($lastClass ? ',
                    (SELECT la.class_id FROM ' . DB_PREFIX . 'attendance la JOIN ' . DB_PREFIX . 'class lc ON lc.class_id = la.class_id AND lc.active = 1
                     WHERE la.mundane_id = m.mundane_id ORDER BY la.date DESC, la.attendance_id DESC LIMIT 1) AS last_class_id' : '') . '
             FROM (' . $source . ') src
             JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = src.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id
             LEFT JOIN ' . DB_PREFIX . 'event_rsvp r ON r.event_calendardetail_id = ' . $detailId . ' AND r.mundane_id = m.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'attendance a ON a.attendance_id = (
                 SELECT MIN(a2.attendance_id) FROM ' . DB_PREFIX . 'attendance a2
                 WHERE a2.event_calendardetail_id = ' . $detailId . ' AND a2.mundane_id = m.mundane_id)
             LEFT JOIN ' . DB_PREFIX . 'class c ON c.class_id = a.class_id
             LEFT JOIN ' . DB_PREFIX . 'mundane bw ON bw.mundane_id = a.by_whom_id
             ORDER BY m.persona, m.mundane_id'
        );
        $people = [];
        while ($rows && $rows->Next()) {
            $id = (int) $rows->mundane_id;
            $until = (string) ($rows->suspended_until ?? '');
            $until = ($until === '' || str_starts_with($until, '0000') || (int) $rows->penalty_box === 1) ? '' : substr($until, 0, 10);
            $person = [
                'MundaneId' => $id,
                'Persona' => trim((string) $rows->persona) !== '' ? (string) $rows->persona : 'Player ' . $id,
                'Park' => (string) ($rows->park_name ?? ''),
                'Kingdom' => (string) ($rows->kingdom_name ?? ''),
                'Abbr' => trim(($rows->kingdom_abbr ?? '') . ':' . ($rows->park_abbr ?? ''), ':'),
                'Image' => (int) $rows->has_image
                    ? HTTP_PLAYER_IMAGE . Common::resolve_image_ext(DIR_PLAYER_IMAGE, sprintf('%06d', $id)) : '',
                'Active' => (int) $rows->active === 1,
                'Waivered' => (int) $rows->waivered === 1,
                'Banned' => (int) $rows->banned === 1,
                'BannedUntil' => $until,
                'IsLegend' => (int) $rows->is_legend === 1,
                'IsNew' => (int) $rows->is_new === 1,
                'Rsvp' => (string) ($rows->rsvp ?? ''),
                'Tickets' => [],
                'AttendanceId' => (int) ($rows->attendance_id ?? 0),
                'ClassName' => (string) ($rows->class_name ?? ''),
                'Credits' => (float) ($rows->credits ?? 0),
                'ArrivedLabel' => $rows->entered_at ? date('D g:i A', (int) strtotime((string) $rows->entered_at)) : '',
                'ArrivedBy' => (string) $rows->entry_method === 'signin_link' ? 'self sign-in' : (string) ($rows->by_persona ?? ''),
            ];
            if ($lastClass) {
                $person['LastClassId'] = (int) ($rows->last_class_id ?? 0);
            }
            $people[$id] = $person;
        }

        $this->db->Clear();
        $tickets = $this->db->DataSet(
            'SELECT mundane_id, ticket_type FROM ' . DB_PREFIX . 'event_payment' . $on . ' AND voided_at IS NULL'
            . ($mundaneId > 0 ? ' AND mundane_id = ' . $mundaneId : '') . ' ORDER BY event_payment_id'
        );
        while ($tickets && $tickets->Next()) {
            if (isset($people[(int) $tickets->mundane_id])) {
                $people[(int) $tickets->mundane_id]['Tickets'][] = (string) $tickets->ticket_type;
            }
        }

        return array_values($people);
    }

    /** @return list<array<string, mixed>> newest first, voided ones included */
    private function payments(int $detailId, int $mundaneId = 0): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT ep.*, m.persona, rb.persona AS recorded_persona, vb.persona AS voided_persona
             FROM ' . DB_PREFIX . 'event_payment ep
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ep.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'mundane rb ON rb.mundane_id = ep.recorded_by
             LEFT JOIN ' . DB_PREFIX . 'mundane vb ON vb.mundane_id = ep.voided_by
             WHERE ep.event_calendardetail_id = ' . $detailId . ($mundaneId > 0 ? ' AND ep.mundane_id = ' . $mundaneId : '') . '
             ORDER BY ep.event_payment_id DESC'
        );
        $payments = [];
        while ($rows && $rows->Next()) {
            $payments[] = [
                'PaymentId' => (int) $rows->event_payment_id,
                'MundaneId' => (int) $rows->mundane_id,
                'Persona' => (string) ($rows->persona ?? ''),
                'Type' => (string) $rows->ticket_type,
                'Amount' => (float) $rows->amount,
                'Method' => (string) $rows->method,
                'Note' => (string) $rows->note,
                'By' => (string) ($rows->recorded_persona ?? ''),
                'AtLabel' => date('D M j, g:i A', (int) strtotime((string) $rows->recorded_at)),
                'Voided' => $rows->voided_at !== null,
                'VoidedBy' => (string) ($rows->voided_persona ?? ''),
            ];
        }

        return $payments;
    }

    /**
     * The host park first, then the other active parks of the event's kingdom.
     *
     * @return list<array{ParkId: int, Name: string}>
     */
    private function newcomerParks(array $gate): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT park_id, name FROM ' . DB_PREFIX . "park WHERE active = 'Active' AND park_id > 0
               AND (park_id = {$gate['ParkId']} OR (kingdom_id > 0 AND kingdom_id = {$gate['KingdomId']}))
             ORDER BY park_id = {$gate['ParkId']} DESC, name"
        );
        $parks = [];
        while ($rows && $rows->Next()) {
            $parks[] = ['ParkId' => (int) $rows->park_id, 'Name' => (string) $rows->name];
        }

        return $parks;
    }

    private function eventLink(array $gate): string
    {
        return (defined('UIR') ? UIR : '') . 'Event/detail/' . $gate['EventId'] . '/' . $gate['DetailId'];
    }

    private function inviteToRsvp(array $gate, int $mundaneId): void
    {
        $name = mb_strlen($gate['Name']) > 120 ? mb_substr($gate['Name'], 0, 119) . '…' : $gate['Name'];
        try {
            Ork3::$Lib->notification->Add(
                $mundaneId,
                'event_ticket',
                "It looks like you're attending {$name}! Confirm and join the RSVP list so your friends and fellow Amtgarders will know you're coming.",
                $this->eventLink($gate)
            );
        } catch (\Throwable $e) {
            // The payment is recorded; a notice that fails must not undo that.
            logtrace('EventGate::inviteToRsvp', $e->getMessage());
        }
    }

    /** Takes back the unread invitation of a player whose last ticket was voided. */
    private function withdrawInvite(array $gate, int $mundaneId): void
    {
        if ($this->GetTickets($mundaneId, $gate['DetailId'])) {
            return;
        }
        $this->db->Clear();
        $this->db->link = $this->eventLink($gate);
        $this->db->Execute(
            'DELETE FROM ' . DB_PREFIX . 'notification WHERE mundane_id = ' . $mundaneId . "
             AND type = 'event_ticket' AND read_at IS NULL AND link = :link"
        );
    }
}
