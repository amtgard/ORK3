<?php

class Event extends Ork3
{
    public function __construct()
    {
        parent::__construct();
        $this->event = new yapo($this->db, DB_PREFIX . 'event');
        $this->detail = new yapo($this->db, DB_PREFIX . 'event_calendardetail');
        $this->rsvp = new yapo($this->db, DB_PREFIX . 'event_rsvp');
    }

    public static function IsAllowedRsvpStatus($status)
    {
        return in_array($status, ['going', 'interested'], true);
    }

    /** What goes before an occurrence's name in a list or calendar title: '' while it is on. */
    public static function StatusPrefix(string $occurrenceStatus): string
    {
        return ['cancelled' => 'Cancelled: ', 'postponed' => 'Postponed: '][$occurrenceStatus] ?? '';
    }

    /**
     * The date an event sign-in should be credited to: today while the event is
     * running, otherwise the event's first day. Before this, the RSVP tab's two
     * check-in paths credited "today" (one in UTC, one in server time), so a
     * late sign-in two weeks after a tournament was dated two weeks late.
     *
     * @param string|null $start event_start, 'Y-m-d H:i:s' (or any strtotime form)
     * @param string|null $end   event_end, same form; empty / zero-date means single day
     * @param string|null $today 'Y-m-d' override for tests; defaults to the server's date
     */
    public static function DefaultAttendanceDate(?string $start, ?string $end, ?string $today = null): string
    {
        $today = $today ?: date('Y-m-d');
        $startTs = ($start && $start !== '0000-00-00 00:00:00') ? strtotime($start) : false;
        if ($startTs === false) {
            return $today;
        }
        $first = date('Y-m-d', $startTs);
        $endTs = ($end && $end !== '0000-00-00 00:00:00') ? strtotime($end) : false;
        $last = ($endTs !== false && $endTs >= $startTs) ? date('Y-m-d', $endTs) : $first;
        if ($today >= $first && $today <= $last) {
            return $today;
        }
        return $first;
    }

    /**
     * Keep a submitted sign-in date only when it is a real date inside the
     * event's days; otherwise fall back to DefaultAttendanceDate(). The client
     * supplies the date, so the server does not take its word for it.
     */
    public static function ClampAttendanceDate(?string $posted, ?string $start, ?string $end, ?string $today = null): string
    {
        $fallback = self::DefaultAttendanceDate($start, $end, $today);
        $posted = trim((string) $posted);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $posted) || !checkdate((int) substr($posted, 5, 2), (int) substr($posted, 8, 2), (int) substr($posted, 0, 4))) {
            return $fallback;
        }
        $startTs = ($start && $start !== '0000-00-00 00:00:00') ? strtotime($start) : false;
        if ($startTs === false) {
            return $posted;
        }
        $first = date('Y-m-d', $startTs);
        $endTs = ($end && $end !== '0000-00-00 00:00:00') ? strtotime($end) : false;
        $last = ($endTs !== false && $endTs >= $startTs) ? date('Y-m-d', $endTs) : $first;
        return ($posted >= $first && $posted <= $last) ? $posted : $fallback;
    }

    private function _normalizeRsvpStatus($status, $coerceInvalid = false)
    {
        $status = (string)$status;
        if (self::IsAllowedRsvpStatus($status)) {
            return $status;
        }
        return $coerceInvalid ? 'going' : null;
    }

    private function _isDetailEnded($detailId, $gateMode = 'datetime')
    {
        $this->detail->clear();
        $this->detail->event_calendardetail_id = (int)$detailId;
        if (!$this->detail->find()) {
            return null;
        }
        // A zero event_end ('0000-00-00 ...' parses to year 0) or one before the
        // start (a mistyped year) is not a real end: judge by the start DAY
        // instead, the same fallback GetUpcomingRsvps uses.
        $startTs = strtotime((string)$this->detail->event_start);
        $endTs = strtotime((string)$this->detail->event_end);
        if (!$startTs || $startTs <= 0) {
            return false;
        }
        $hasRealEnd = $endTs && $endTs >= $startTs;
        if ($gateMode === 'datetime' && $hasRealEnd) {
            return $endTs < time();
        }
        if ($gateMode === 'datetime' || $gateMode === 'date_only') {
            return date('Y-m-d', $hasRealEnd ? $endTs : $startTs) < date('Y-m-d');
        }
        return false;
    }

    private function _getRsvpCountsInternal($detailId)
    {
        $this->db->Clear();
        $rs = $this->db->DataSet("
			SELECT
				SUM(CASE WHEN status = 'going' THEN 1 ELSE 0 END) AS going_count,
				SUM(CASE WHEN status = 'interested' THEN 1 ELSE 0 END) AS interested_count
			FROM " . DB_PREFIX . "event_rsvp
			WHERE event_calendardetail_id = " . (int)$detailId);
        $going = 0;
        $interested = 0;
        if ($rs && $rs->Next()) {
            $going = (int)$rs->going_count;
            $interested = (int)$rs->interested_count;
        }
        return [
            'Going' => $going,
            'Interested' => $interested,
            'Total' => $going + $interested,
        ];
    }

    private function _rsvpOkResponse(array $fields)
    {
        $response = $fields;
        $response['Status'] = Success();
        return $response;
    }

    public function GetRsvpStatus($request)
    {
        $detailId = (int)($request['EventCalendarDetailId'] ?? 0);
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($detailId) || !valid_id($mundaneId)) {
            return InvalidParameter('EventCalendarDetailId and MundaneId are required.');
        }
        $this->rsvp->clear();
        $this->rsvp->event_calendardetail_id = $detailId;
        $this->rsvp->mundane_id = $mundaneId;
        $status = '';
        if ($this->rsvp->find()) {
            $status = (string)$this->rsvp->status;
        }
        return $this->_rsvpOkResponse(['RsvpStatus' => $status]);
    }

    public function SetRsvp($request)
    {
        $detailId = (int)($request['EventCalendarDetailId'] ?? 0);
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        $coerceInvalid = !empty($request['CoerceInvalidStatus']);
        $status = $this->_normalizeRsvpStatus($request['Status'] ?? '', $coerceInvalid);
        if ($status === null) {
            return InvalidParameter('Invalid RSVP status.');
        }
        if (!valid_id($detailId) || !valid_id($mundaneId)) {
            return InvalidParameter('EventCalendarDetailId and MundaneId are required.');
        }
        // On-behalf RSVPs too: the target, not the caller, is who the guard checks.
        if (Legend::isLegend($mundaneId)) {
            return NoAuthorization(Legend::REFUSED);
        }

        $auth = $this->_authorizeRsvpActor($request, $detailId, $mundaneId);
        if ($auth !== null) {
            return $auth;
        }

        $gateMode = (string)($request['EndDateGate'] ?? 'none');
        if ($gateMode !== 'none') {
            $ended = $this->_isDetailEnded($detailId, $gateMode);
            if ($ended === null) {
                return InvalidParameter('Event not found.');
            }
            if ($ended) {
                return InvalidParameter('Event has ended.');
            }
        }

        $allowToggleOff = !empty($request['AllowToggleOff']);
        // A cancelled occurrence takes no new RSVPs. Pressing the same button again to
        // take one back still works; WithdrawRsvp and RemoveRsvp are not affected.
        if ($this->_isDetailCancelled($detailId)
            && !($allowToggleOff && $this->_currentRsvpStatus($detailId, $mundaneId) === $status)) {
            return InvalidParameter('This event has been cancelled.');
        }
        $this->db->Clear();
        $this->db->Execute('START TRANSACTION');
        $existing = $this->db->DataSet(
            "SELECT rsvp_id, status FROM " . DB_PREFIX . "event_rsvp
			 WHERE event_calendardetail_id = " . (int)$detailId . " AND mundane_id = " . (int)$mundaneId . " LIMIT 1"
        );
        $myStatus = $status;
        $toggledOff = false;
        if ($existing && $existing->Next()) {
            if ((string)$existing->status === $status) {
                if ($allowToggleOff) {
                    $this->db->Clear();
                    $ok = $this->db->Execute("DELETE FROM " . DB_PREFIX . "event_rsvp WHERE rsvp_id = " . (int)$existing->rsvp_id);
                    if ($ok === false) {
                        $this->db->Execute('ROLLBACK');
                        return InvalidParameter('Could not update RSVP.');
                    }
                    $myStatus = '';
                    $toggledOff = true;
                } else {
                    $this->db->Clear();
                    $ok = $this->db->Execute(
                        "UPDATE " . DB_PREFIX . "event_rsvp SET status = '" . $status . "', modified = NOW()
						 WHERE rsvp_id = " . (int)$existing->rsvp_id
                    );
                    if ($ok === false) {
                        $this->db->Execute('ROLLBACK');
                        return InvalidParameter('Could not update RSVP.');
                    }
                }
            } else {
                $this->db->Clear();
                $ok = $this->db->Execute(
                    "UPDATE " . DB_PREFIX . "event_rsvp SET status = '" . $status . "', modified = NOW()
					 WHERE rsvp_id = " . (int)$existing->rsvp_id
                );
                if ($ok === false) {
                    $this->db->Execute('ROLLBACK');
                    return InvalidParameter('Could not update RSVP.');
                }
            }
        } else {
            $this->db->Clear();
            $ok = $this->db->Execute(
                "INSERT INTO " . DB_PREFIX . "event_rsvp (event_calendardetail_id, mundane_id, status, modified)
				 VALUES (" . (int)$detailId . ", " . (int)$mundaneId . ", '" . $status . "', NOW())"
            );
            if ($ok === false) {
                $this->db->Execute('ROLLBACK');
                return InvalidParameter('Could not create RSVP.');
            }
        }
        $this->db->Execute('COMMIT');

        $counts = $this->_getRsvpCountsInternal($detailId);
        return $this->_rsvpOkResponse([
            'MyStatus' => $myStatus,
            'ToggledOff' => $toggledOff,
            'Going' => $counts['Going'],
            'Interested' => $counts['Interested'],
            'Total' => $counts['Total'],
        ]);
    }

    private function _isDetailCancelled(int $detailId): bool
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT 1 FROM ' . DB_PREFIX . 'event_calendardetail
             WHERE event_calendardetail_id = ' . $detailId . " AND occurrence_status = 'cancelled' LIMIT 1"
        );

        return (bool) ($row && $row->Next());
    }

    private function _currentRsvpStatus(int $detailId, int $mundaneId): string
    {
        $this->db->Clear();
        $row = $this->db->DataSet(
            'SELECT status FROM ' . DB_PREFIX . 'event_rsvp
             WHERE event_calendardetail_id = ' . $detailId . ' AND mundane_id = ' . $mundaneId . ' LIMIT 1'
        );

        return ($row && $row->Next()) ? (string) $row->status : '';
    }

    public function WithdrawRsvp($request)
    {
        $detailId = (int)($request['EventCalendarDetailId'] ?? 0);
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($detailId) || !valid_id($mundaneId)) {
            return InvalidParameter('EventCalendarDetailId and MundaneId are required.');
        }

        $auth = $this->_authorizeRsvpActor($request, $detailId, $mundaneId);
        if ($auth !== null) {
            return $auth;
        }

        $this->rsvp->clear();
        $this->rsvp->event_calendardetail_id = $detailId;
        $this->rsvp->mundane_id = $mundaneId;
        if ($this->rsvp->find()) {
            $this->rsvp->delete();
        }

        $counts = $this->_getRsvpCountsInternal($detailId);
        return $this->_rsvpOkResponse([
            'MyStatus' => '',
            'Going' => $counts['Going'],
            'Interested' => $counts['Interested'],
            'Total' => $counts['Total'],
        ]);
    }

    /**
     * Token required. Own RSVP always OK; other MundaneId needs RemoveRsvp-equivalent authority.
     * @return array|null error response, or null when authorized
     */
    private function _authorizeRsvpActor(array $request, int $detailId, int $targetMundaneId): ?array
    {
        $actorId = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!valid_id($actorId)) {
            return BadToken();
        }
        if ((int) $actorId === (int) $targetMundaneId) {
            return null;
        }

        $this->detail->clear();
        $this->detail->event_calendardetail_id = $detailId;
        if (!$this->detail->find()) {
            return InvalidParameter('Event occurrence not found.');
        }
        $eventId = (int) $this->detail->event_id;
        if (Ork3::$Lib->authorization->HasAuthority($actorId, AUTH_EVENT, $eventId, AUTH_EDIT)) {
            return null;
        }
        if ((new EventPlanning())->StaffMayTakeAttendance((int) $actorId, $detailId)) {
            return null;
        }

        return NoAuthorization();
    }

    /**
     * Token required; manage or attendance authority on the occurrence.
     * @return array|null error response, or null when authorized
     */
    private function _authorizeRsvpListViewer(array $request, int $detailId): ?array
    {
        $actorId = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!valid_id($actorId)) {
            return BadToken();
        }
        $this->detail->clear();
        $this->detail->event_calendardetail_id = $detailId;
        if (!$this->detail->find()) {
            return InvalidParameter('Event occurrence not found.');
        }
        $eventId = (int) $this->detail->event_id;
        $planning = new EventPlanning();
        if ($planning->CanManageEventDetail((int) $actorId, $eventId, $detailId, 'manage')
            || $planning->CanManageEventDetail((int) $actorId, $eventId, $detailId, 'attendance')) {
            return null;
        }

        return NoAuthorization();
    }

    public function RemoveRsvp($request)
    {
        $detailId = (int)($request['EventCalendarDetailId'] ?? 0);
        $targetMundaneId = (int)($request['TargetMundaneId'] ?? $request['MundaneId'] ?? 0);
        if (!valid_id($detailId) || !valid_id($targetMundaneId)) {
            return InvalidParameter('EventCalendarDetailId and TargetMundaneId are required.');
        }

        $auth = $this->_authorizeRsvpActor($request, $detailId, $targetMundaneId);
        if ($auth !== null) {
            return $auth;
        }

        $this->rsvp->clear();
        $this->rsvp->event_calendardetail_id = $detailId;
        $this->rsvp->mundane_id = $targetMundaneId;
        if ($this->rsvp->find()) {
            $this->rsvp->delete();
        }
        return Success();
    }

    public function GetRsvpCounts($request)
    {
        $detailId = (int)($request['EventCalendarDetailId'] ?? 0);
        if (!valid_id($detailId)) {
            return InvalidParameter('EventCalendarDetailId is required.');
        }
        $counts = $this->_getRsvpCountsInternal($detailId);
        return $this->_rsvpOkResponse($counts);
    }

    public function GetRsvpCountsBatch($request)
    {
        $detailIds = $request['EventCalendarDetailIds'] ?? [];
        if (!is_array($detailIds) || empty($detailIds)) {
            return $this->_rsvpOkResponse(['Items' => []]);
        }
        $idList = implode(',', array_map('intval', $detailIds));
        $this->db->Clear();
        $countResult = $this->db->DataSet(
            "SELECT event_calendardetail_id, status, COUNT(*) AS cnt
			 FROM " . DB_PREFIX . "event_rsvp
			 WHERE event_calendardetail_id IN ({$idList})
			 GROUP BY event_calendardetail_id, status"
        );
        $rsvpCounts = [];
        if ($countResult) {
            while ($countResult->Next()) {
                $did = (int)$countResult->event_calendardetail_id;
                if (!isset($rsvpCounts[$did])) {
                    $rsvpCounts[$did] = ['Going' => 0, 'Interested' => 0, 'Total' => 0];
                }
                $key = $countResult->status === 'interested' ? 'Interested' : 'Going';
                $rsvpCounts[$did][$key] = (int)$countResult->cnt;
                $rsvpCounts[$did]['Total'] += (int)$countResult->cnt;
            }
        }
        $items = [];
        foreach ($detailIds as $rawId) {
            $did = (int)$rawId;
            $counts = $rsvpCounts[$did] ?? ['Going' => 0, 'Interested' => 0, 'Total' => 0];
            $items[] = array_merge(['EventCalendarDetailId' => $did], $counts);
        }
        return $this->_rsvpOkResponse(['Items' => $items]);
    }

    public function GetUserRsvpStatusesBatch($request)
    {
        $detailIds = $request['EventCalendarDetailIds'] ?? [];
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        if (!is_array($detailIds) || empty($detailIds) || !valid_id($mundaneId)) {
            return $this->_rsvpOkResponse(['Items' => []]);
        }
        $idList = implode(',', array_map('intval', $detailIds));
        $this->db->Clear();
        $userResult = $this->db->DataSet(
            "SELECT event_calendardetail_id, status FROM " . DB_PREFIX . "event_rsvp
			 WHERE event_calendardetail_id IN ({$idList}) AND mundane_id = " . (int)$mundaneId
        );
        $userRsvp = [];
        if ($userResult) {
            while ($userResult->Next()) {
                $userRsvp[(int)$userResult->event_calendardetail_id] = (string)$userResult->status;
            }
        }
        $items = [];
        foreach ($detailIds as $rawId) {
            $did = (int)$rawId;
            $items[] = [
                'EventCalendarDetailId' => $did,
                'RsvpStatus' => $userRsvp[$did] ?? '',
            ];
        }
        return $this->_rsvpOkResponse(['Items' => $items]);
    }

    public function GetRsvpSummaryBatch($request)
    {
        $detailIds = $request['EventCalendarDetailIds'] ?? [];
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        $countsResponse = $this->GetRsvpCountsBatch(['EventCalendarDetailIds' => $detailIds]);
        if ($countsResponse['Status']['Status'] != 0) {
            return $countsResponse;
        }
        $userStatuses = [];
        if (valid_id($mundaneId) && !empty($detailIds)) {
            $userResponse = $this->GetUserRsvpStatusesBatch([
                'EventCalendarDetailIds' => $detailIds,
                'MundaneId' => $mundaneId,
            ]);
            if ($userResponse['Status']['Status'] == 0) {
                foreach ($userResponse['Items'] as $item) {
                    $userStatuses[(int)$item['EventCalendarDetailId']] = $item['RsvpStatus'];
                }
            }
        }
        $items = [];
        foreach ($countsResponse['Items'] as $item) {
            $did = (int)$item['EventCalendarDetailId'];
            $items[] = [
                'EventCalendarDetailId' => $did,
                'Going' => (int)$item['Going'],
                'Interested' => (int)$item['Interested'],
                'Total' => (int)$item['Total'],
                'RsvpStatus' => $userStatuses[$did] ?? '',
            ];
        }
        return $this->_rsvpOkResponse(['Items' => $items]);
    }

    public function GetRsvpList($request)
    {
        $detailId = (int)($request['EventCalendarDetailId'] ?? 0);
        if (!valid_id($detailId)) {
            return InvalidParameter('EventCalendarDetailId is required.');
        }
        $auth = $this->_authorizeRsvpListViewer($request, $detailId);
        if ($auth !== null) {
            return $auth;
        }
        $this->db->Clear();
        $r = $this->db->DataSet(
            "SELECT m.mundane_id, m.persona, m.is_legend, er.status, m.waivered, " . EventGate::BannedSql() . " AS banned, p.park_id, p.abbreviation AS park_abbr,
			        k.kingdom_id, k.abbreviation AS kingdom_abbr, la.class_id AS last_class_id, c.name AS last_class_name
			 FROM " . DB_PREFIX . "event_rsvp er
			 JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = er.mundane_id
			 LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = m.park_id
			 LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
			 LEFT JOIN (
			   SELECT mundane_id, MAX(attendance_id) AS last_aid FROM " . DB_PREFIX . "attendance GROUP BY mundane_id
			 ) la_max ON la_max.mundane_id = m.mundane_id
			 LEFT JOIN " . DB_PREFIX . "attendance la ON la.attendance_id = la_max.last_aid
			 LEFT JOIN " . DB_PREFIX . "class c ON c.class_id = la.class_id
			 WHERE er.event_calendardetail_id = " . (int)$detailId . "
			 ORDER BY er.status, m.persona"
        );
        $list = [];
        if ($r) {
            while ($r->Next()) {
                $list[] = [
                    'MundaneId' => (int)$r->mundane_id,
                    'Persona' => $r->persona,
                    'IsLegend' => (bool)(int)$r->is_legend,
                    'Status' => $r->status,
                    'Waivered' => (bool)$r->waivered,
                    'Banned' => (bool)(int)$r->banned,
                    'KingdomId' => $r->kingdom_id,
                    'KingdomAbbr' => $r->kingdom_abbr,
                    'ParkId' => $r->park_id,
                    'ParkAbbr' => $r->park_abbr,
                    'LastClassId' => $r->last_class_id,
                    'LastClassName' => $r->last_class_name,
                ];
            }
        }
        return $this->_rsvpOkResponse(['RsvpPlayers' => $list]);
    }

    // A player's own RSVPs, from the My Amtgard dashboard and the profile card.
    // An occurrence stays listed until it has ENDED, not until it starts: players
    // use this list to jump straight to the event they are standing at today, so
    // it has to survive the moment the event begins. The window is the end DAY,
    // not the end instant -- a multi-day occurrence whose last day is stored with
    // a midnight end time is still running that day -- and an occurrence with a
    // missing or zero event_end falls back to its start date.
    //
    // The cutoff date comes from PHP, NOT from CURDATE(). PHP runs
    // America/Chicago (config.php) while MySQL runs UTC, so CURDATE() rolls over
    // to tomorrow at 7 PM Central -- and every event still running that evening
    // would be compared against tomorrow's date and dropped. That is the exact
    // window this method exists to cover, so both sides of the comparison have
    // to be read off the same clock.
    public function GetUpcomingRsvps($request)
    {
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($mundaneId)) {
            return InvalidParameter('MundaneId is required.');
        }
        $today = date('Y-m-d');
        $this->db->Clear();
        $r = $this->db->DataSet(
            "SELECT er.event_calendardetail_id, e.event_id, e.name AS event_name, cd.event_start, cd.event_end,
			        cd.occurrence_status
			 FROM " . DB_PREFIX . "event_rsvp er
			 JOIN " . DB_PREFIX . "event_calendardetail cd ON cd.event_calendardetail_id = er.event_calendardetail_id
			 JOIN " . DB_PREFIX . "event e ON e.event_id = cd.event_id
			 WHERE er.mundane_id = " . (int)$mundaneId . "
			   AND (e.status IS NULL OR e.status = 'published')
			   AND DATE(CASE WHEN cd.event_end >= cd.event_start THEN cd.event_end ELSE cd.event_start END) >= '" . $today . "'
			 ORDER BY cd.event_start ASC"
        );
        $list = [];
        if ($r) {
            while ($r->Next()) {
                $list[] = [
                    'EventCalendarDetailId' => (int)$r->event_calendardetail_id,
                    'EventId' => (int)$r->event_id,
                    'EventName' => $r->event_name,
                    'EventStart' => $r->event_start,
                    'EventEnd' => $r->event_end,
                    'OccurrenceStatus' => (string)$r->occurrence_status,
                ];
            }
        }
        return $this->_rsvpOkResponse(['UpcomingRsvps' => $list]);
    }

    public function GetKingdomUpcomingEventsWithoutRsvp($request)
    {
        $kingdomId = (int)($request['KingdomId'] ?? 0);
        $mundaneId = (int)($request['MundaneId'] ?? 0);
        $limit = (int)($request['Limit'] ?? 6);
        if (!valid_id($kingdomId) || !valid_id($mundaneId)) {
            return InvalidParameter('KingdomId and MundaneId are required.');
        }
        if ($limit <= 0) {
            $limit = 6;
        }
        $this->db->Clear();
        $r = $this->db->DataSet(
            "SELECT DISTINCT cd.event_calendardetail_id, e.event_id, e.name AS event_name, cd.event_start, cd.event_end,
			        p.abbreviation AS park_abbreviation
			 FROM " . DB_PREFIX . "event_calendardetail cd
			 JOIN " . DB_PREFIX . "event e ON e.event_id = cd.event_id
			 LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = e.park_id
			 WHERE e.kingdom_id = " . (int)$kingdomId . "
			   AND (e.status IS NULL OR e.status = 'published')
			   AND cd.occurrence_status = 'scheduled'
			   AND cd.event_start > NOW()
			   AND cd.event_calendardetail_id NOT IN (
			     SELECT event_calendardetail_id FROM " . DB_PREFIX . "event_rsvp WHERE mundane_id = " . (int)$mundaneId . "
			   )
			 ORDER BY cd.event_start ASC LIMIT " . (int)$limit
        );
        $list = [];
        if ($r) {
            while ($r->Next()) {
                $list[] = [
                    'EventCalendarDetailId' => (int)$r->event_calendardetail_id,
                    'EventId' => (int)$r->event_id,
                    'EventName' => $r->event_name,
                    'EventStart' => $r->event_start,
                    'EventEnd' => $r->event_end,
                    'ParkAbbreviation' => $r->park_abbreviation,
                ];
            }
        }
        return $this->_rsvpOkResponse(['KingdomEvents' => $list]);
    }

    // GhettoCache-backed wrapper around Common::Geocode. Saves of the same address
    // (common during edits) skip the synchronous Google round-trip.
    private function _geocodeCached($address, $city, $province, $postalCode)
    {
        $ckey = Ork3::$Lib->ghettocache->key([
            'a' => strtolower(trim((string)$address)),
            'c' => strtolower(trim((string)$city)),
            'p' => strtolower(trim((string)$province)),
            'z' => strtolower(trim((string)$postalCode)),
        ]);
        if (($cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.Geocode', $ckey, 86400)) !== false) {
            return $cached;
        }
        $result = Common::Geocode($address, $city, $province, $postalCode);
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.Geocode', $ckey, $result);
    }

    public function CreateEvent($request)
    {
        logtrace("CreateEvent()", $request);
        $log = '';
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        // Common event setup
        $this->event->clear();
        $this->event->kingdom_id = $request['KingdomId'];
        $this->event->park_id = $request['ParkId'];
        $this->event->mundane_id = $request['MundaneId'];
        $this->event->unit_id = $request['UnitId'];
        $this->event->name = $request['Name'];
        $this->event->modified = date('Y-m-d H:i:s');

        if (valid_id($request['MundaneId']) && !valid_id($request['UnitId'])) {
            $this->event->kingdom_id = 0;
            $this->event->park_id = 0;
            $this->event->unit_id = 0;
            $this->event->save();
        } elseif (valid_id($request['UnitId'])) {
            $this->event->kingdom_id = 0;
            $this->event->park_id = 0;
            $this->event->save();
        } elseif (valid_id($request['ParkId']) && valid_id($request['KingdomId']) && valid_id($mundane_id)
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $request['ParkId'], AUTH_CREATE)) {
            $park = new yapo($this->db, DB_PREFIX . 'park');
            $park->clear();
            $park->park_id = $request['ParkId'];
            if ($park->find()) {
                $this->event->mundane_id = 0;
                $this->event->unit_id = 0;
                $this->event->save();
            } else {
                return InvalidParameter(null, 'Problem processing request.');
            }
        } elseif (valid_id($request['KingdomId']) && valid_id($mundane_id)
                        && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $request['KingdomId'], AUTH_CREATE)) {
            $kingdom = new yapo($this->db, DB_PREFIX . 'kingdom');
            $kingdom->clear();
            $kingdom->kingdom_id = $request['KingdomId'];
            if ($kingdom->find()) {
                $this->event->park_id = 0;
                $this->event->mundane_id = 0;
                $this->event->unit_id = 0;
                $this->event->save();
            } else {
                return InvalidParameter(null, 'Problem processing request.');
            }
        } else {
            // Bailout without committing
            return NoAuthorization();
        }

        $eventStatus = (string)($request['Status'] ?? 'published');
        if ($eventStatus === 'draft') {
            $this->event->status = 'draft';
            $this->event->save();
        }

        Ork3::$Lib->heraldry->SetEventHeraldry($request);

        return Success($this->event->event_id);
    }

    public function GetEvents($request)
    {
        $this->event->clear();
        if (isset($request['LimitTo']) && $request['LimitTo'] === true) {
            $this->event->kingdom_id = 0;
            $this->event->park_id = 0;
            $this->event->unit_id = 0;
            $this->event->mundane_id = 0;
        }

        if (valid_id($request['KingdomId'])) {
            $this->event->kingdom_id = $request['KingdomId'];
        }
        if (valid_id($request['ParkId'])) {
            $this->event->park_id = $request['ParkId'];
        }
        if (valid_id($request['UnitId'])) {
            $this->event->unit_id = $request['UnitId'];
        }
        if (valid_id($request['MundaneId'])) {
            $this->event->mundane_id = $request['MundaneId'];
        }
        $events = array();
        if ($this->event->find()) {
            do {
                $events[] = array(
                    'EventId' => $this->event->event_id,
                    'KingdomId' => $this->event->kingdom_id,
                    'ParkId' => $this->event->park_id,
                    'UnitId' => $this->event->unit_id,
                    'MundaneId' => $this->event->mundane_id,
                    'Name' => $this->event->name
                );
            } while ($this->event->next());
        }
        return $events;
    }

    /**
     * Slim event lookup for legacy Event/index redirect (T-INF-02). Empty for a draft:
     * the redirect puts the name in a public URL.
     *
     * @return array{Name: string, KingdomId: int}
     */
    public function GetEventSummaryForRedirect(int $eventId): array
    {
        if (!valid_id($eventId)) {
            return ['Name' => '', 'KingdomId' => 0];
        }
        $this->db->Clear();
        $rs = $this->db->query(
            'SELECT name, kingdom_id FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $eventId
            . " AND (status IS NULL OR status = 'published') LIMIT 1"
        );
        if ($rs && $rs->size() > 0 && $rs->next()) {
            return [
                'Name' => (string) $rs->name,
                'KingdomId' => (int) $rs->kingdom_id,
            ];
        }

        return ['Name' => '', 'KingdomId' => 0];
    }

    /**
     * Kingdom-scoped event templates for tournament creation UI (R-18).
     *
     * @return list<array{EventId: int, Name: string, ParkId: int, ParkName: string}>
     */
    public function GetEventTemplatesForKingdom(int $kingdomId): array
    {
        if (!valid_id($kingdomId)) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT e.event_id, e.name, p.park_id, p.name AS park_name
             FROM ' . DB_PREFIX . 'event e
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = e.park_id
             WHERE e.kingdom_id = ' . (int) $kingdomId . ' ORDER BY e.name'
        );
        $templates = [];
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $templates[] = [
                    'EventId' => (int) $rs->event_id,
                    'Name' => (string) $rs->name,
                    'ParkId' => (int) $rs->park_id,
                    'ParkName' => (string) ($rs->park_name ?? ''),
                ];
            }
        }

        return $templates;
    }

    public function GetEvent($request)
    {
        $this->event->clear();
        $this->event->event_id = $request['EventId'];
        $response = array();
        if (valid_id($request['EventId']) && $this->event->find()) {
            $response['KingdomId'] = $this->event->kingdom_id;
            $response['ParkId'] = $this->event->park_id;
            $response['MundaneId'] = $this->event->mundane_id;
            $response['Name'] = $this->event->name;
            $response['HasHeraldry'] = $this->event->has_heraldry;
            $response['HeraldryUrl'] = $this->event->has_heraldry ? Ork3::$Lib->heraldry->GetHeraldryUrl(array('Type' => 'Event','Id' => $request['EventId'])) : Ork3::$Lib->heraldry->GetHeraldryUrl(array('Type' => 'Event','Id' => 0));
            // Banner image fields — read via raw SQL to sidestep any stale Yapo
            // schema cache (these columns were added late in the event-planning
            // expansion).
            global $DB;
            $DB->Clear();
            $bRow = $DB->DataSet('SELECT has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int)$request['EventId']);
            if ($bRow && $bRow->Next()) {
                $response['HasBanner']      = (int)$bRow->has_banner;
                $response['BannerShowLogo'] = (int)$bRow->banner_show_logo;
                $response['BannerVignette'] = (int)$bRow->banner_vignette;
                $response['BannerOffsetX']  = (int)$bRow->banner_offset_x;
                $response['BannerOffsetY']  = (int)$bRow->banner_offset_y;
            } else {
                $response['HasBanner']      = 0;
                $response['BannerShowLogo'] = 1;
                $response['BannerVignette'] = 1;
                $response['BannerOffsetX']  = 50;
                $response['BannerOffsetY']  = 50;
            }
            $response['Status'] = Success();
        } else {
            $response['Status'] = InvalidParameter();
        }
        return $response;
    }

    public function GetEventDetail($request)
    {
        logtrace("GetEventDetail()", $request);
        $this->detail->clear();
        $this->detail->event_calendardetail_id = $request['EventCalendarDetailId'];
        $response = array();
        if (valid_id($request['EventCalendarDetailId']) && $this->detail->find()) {
            $response['CalendarEventDetails'] = array();
            $nr = array();
            $nr['EventCalendarDetailId'] = $this->detail->event_calendardetail_id;
            $nr['EventId'] = $this->detail->event_id;
            $nr['AtParkId'] = $this->detail->at_park_id;
            $nr['Current'] = $this->detail->current;
            $nr['Price'] = $this->detail->price;
            $nr['EventStart'] = $this->detail->event_start;
            $nr['EventEnd'] = $this->detail->event_end;
            $nr['Description'] = $this->detail->description;
            $nr['Url'] = $this->detail->url;
            $nr['UrlName'] = $this->detail->url_name;
            $nr['Address'] = $this->detail->address;
            $nr['Province'] = $this->detail->province;
            $nr['PostalCode'] = $this->detail->postal_code;
            $nr['City'] = $this->detail->city;
            $nr['Country'] = $this->detail->country;
            $nr['Geocode'] = $this->detail->google_geocode;
            $nr['Location'] = $this->detail->location;
            $nr['MapURL'] = $this->detail->map_url;
            $nr['MapUrlName'] = $this->detail->map_url_name;
            $nr['Modified'] = $this->detail->modified;
            $nr['OccurrenceStatus'] = $this->detail->occurrence_status;
            $nr['StatusNote'] = (string)$this->detail->status_note;
            $response['CalendarEventDetails'][] = $nr;
            $response['Status'] = Success();
        } else {
            logtrace('Event->GetEventDetail()', array($request, $this->detail, $this->detail->lastSql()));
            $response['Status'] = InvalidParameter();
        }
        return $response;
    }

    public function GetEventDetails($request)
    {
        $this->detail->clear();
        $this->detail->event_id = $request['EventId'];
        if ($request['Current']) {
            $this->detail->current = 1;
        }
        $response = array();
        if (valid_id($request['EventId']) && $this->detail->find(array('event_start DESC'), 'AND', ($request['Current'] ? 1 : null))) {
            $response['CalendarEventDetails'] = array();
            do {
                $nr = array();
                $nr['EventCalendarDetailId'] = $this->detail->event_calendardetail_id;
                $nr['EventId'] = $this->detail->event_id;
                $nr['AtParkId'] = $this->detail->at_park_id;
                $nr['Current'] = $this->detail->current;
                $nr['Price'] = $this->detail->price;
                $nr['EventStart'] = $this->detail->event_start;
                $nr['EventEnd'] = $this->detail->event_end;
                $nr['Description'] = $this->detail->description;
                $nr['Url'] = $this->detail->url;
                $nr['UrlName'] = $this->detail->url_name;
                $nr['Address'] = $this->detail->address;
                $nr['Province'] = $this->detail->province;
                $nr['PostalCode'] = $this->detail->postal_code;
                $nr['City'] = $this->detail->city;
                $nr['Country'] = $this->detail->country;
                $nr['Geocode'] = $this->detail->google_geocode;
                $nr['Location'] = $this->detail->location;
                $nr['MapURL'] = $this->detail->map_url;
                $nr['MapUrlName'] = $this->detail->map_url_name;
                $nr['Modified'] = $this->detail->modified;
                $nr['OccurrenceStatus'] = $this->detail->occurrence_status;
                $nr['StatusNote'] = (string)$this->detail->status_note;
                $response['CalendarEventDetails'][] = $nr;
            } while ($this->detail->next());
            $response['Status'] = Success();
        } else {
            $response['Status'] = InvalidParameter();
        }
        return $response;
    }

    private const ENDS_BEFORE_START = 'The event cannot end before it starts.';

    /**
     * Whether an occurrence's end is before its start. An end that is empty or a zero
     * date means "not given" and passes, and so does a date that cannot be read (it is
     * not this check's to judge). An end with no time of day covers that whole day.
     */
    public static function EndsBeforeStart(?string $start, ?string $end): bool
    {
        $start = trim((string) $start);
        $end = trim((string) $end);
        if ($start === '' || $end === '' || str_starts_with($start, '0000') || str_starts_with($end, '0000')) {
            return false;
        }
        $startTs = strtotime($start);
        $endTs = strtotime(preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) ? $end . ' 23:59:59' : $end);

        return $startTs !== false && $endTs !== false && $endTs < $startTs;
    }

    public function CreateEventDetails($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        if ($mundane_id > 0 && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $request['EventId'], AUTH_CREATE)) {
            if (self::EndsBeforeStart($request['EventStart'] ?? '', $request['EventEnd'] ?? '')) {
                return InvalidParameter(self::ENDS_BEFORE_START);
            }

            if (valid_id($request['Current']) && valid_id($request['EventId'])) {
                // find()+save() clears the flag on ONE prior occurrence, so an
                // event with two or more of them ended up with several rows still
                // holding current = 1. PlayAmtgard filters on current = 1, so the
                // public "play Amtgard near me" feed could list the same event
                // twice or surface a stale occurrence. SetCurrent already used a
                // set-based UPDATE for exactly this reason; match it.
                $this->db->Clear();
                $this->db->Execute('UPDATE ' . DB_PREFIX . 'event_calendardetail SET current = 0 WHERE event_id = ' . (int)$request['EventId']);
            }

            // BR-054: no "Held At" park and no address/city/province given -> default to
            // the parent event's own park so the occurrence still shows a location.
            if (!valid_id($request['AtParkId'] ?? 0)
                && trim((string)($request['Address'] ?? '')) === ''
                && trim((string)($request['City'] ?? '')) === ''
                && trim((string)($request['Province'] ?? '')) === '') {
                $this->db->Clear();
                $_evpark = $this->db->DataSet('SELECT park_id FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int)$request['EventId']);
                if ($_evpark && $_evpark->Next() && valid_id($_evpark->park_id)) {
                    $request['AtParkId'] = (int)$_evpark->park_id;
                }
            }

            $details   = $this->_geocodeCached($request['Address'], $request['City'], $request['Province'], $request['PostalCode']);
            $geocode   = ($details && isset($details['Geocode'])) ? json_decode($details['Geocode']) : null;
            $latitude  = ($geocode && isset($geocode->results[0])) ? $geocode->results[0]->geometry->location->lat : 0.0;
            $longitude = ($geocode && isset($geocode->results[0])) ? $geocode->results[0]->geometry->location->lng : 0.0;

            // Use a fresh yapo instance so this is always an INSERT, not an UPDATE
            $newDetail = new yapo($this->db, DB_PREFIX . 'event_calendardetail');
            $newDetail->event_id       = $request['EventId'];
            if (valid_id($request['AtParkId'])) {
                $newDetail->at_park_id = $request['AtParkId'];
            }
            $newDetail->current        = $request['Current'];
            $newDetail->price          = $request['Price'];
            $newDetail->event_start    = $request['EventStart'];
            $newDetail->event_end      = $request['EventEnd'];
            $newDetail->description    = trim($request['Description']);
            $newDetail->url            = $request['Url'];
            $newDetail->url_name       = $request['UrlName'];
            $newDetail->address        = isset($details['Address']) ? $details['Address'] : $request['Address'];
            $newDetail->province       = isset($details['Province']) ? $details['Province'] : $request['Province'];
            $newDetail->postal_code    = isset($details['PostalCode']) ? $details['PostalCode'] : $request['PostalCode'];
            $newDetail->city           = isset($details['City']) ? $details['City'] : $request['City'];
            $newDetail->country        = $request['Country'];
            $newDetail->map_url        = $request['MapUrl'];
            $newDetail->map_url_name   = $request['MapUrlName'];
            if (!empty($request['EventType'])) {
                $newDetail->event_type = $request['EventType'];
            }
            $newDetail->modified       = date('Y-m-d H:i:s');
            $newDetail->google_geocode = $details ? $details['Geocode'] : null;
            $newDetail->location       = $details ? $details['Location'] : null;
            $newDetail->latitude       = $latitude;
            $newDetail->longitude      = $longitude;
            $newDetail->save();
            Ork3::$Lib->ghettocache->bust_event_search((int) $request['EventId']);
            $newDetailId = (int) $newDetail->event_calendardetail_id;
            $history = new EventHistory();
            $history->Record(
                __CLASS__ . '::' . __FUNCTION__,
                (int) $mundane_id,
                (int) $request['EventId'],
                $newDetailId,
                [],
                array_intersect_key($history->OccurrenceSnapshot($newDetailId), ['event_start' => 1, 'event_end' => 1])
            );
            return Success($newDetailId);
        } else {
            return NoAuthorization();
        }
    }

    public function GetActiveEventsAtScope($request)
    {
        // Returns published events whose [event_start, event_end] range covers
        // the given Date, scoped to a park or kingdom. "Scope" semantics:
        //   - park scope: events where ork_event.park_id = scope_id, OR events
        //     whose calendar detail is hosted at this park (cd.at_park_id = scope_id).
        //   - kingdom scope: kingdom-level events (ork_event.kingdom_id = scope_id
        //     AND ork_event.park_id = 0). Park-owned events at parks within the
        //     kingdom are not surfaced here; the caller queries park scope for those.
        // Ordered by event_start ASC. Drafts excluded.
        $scope    = strtolower((string)($request['Scope'] ?? ''));
        $scopeId  = (int)($request['ScopeId'] ?? 0);
        $date     = (string)($request['Date'] ?? '');
        if (!$scopeId || !$date || !in_array($scope, ['park','kingdom'], true)) {
            return ['Status' => InvalidParameter(), 'Events' => []];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return ['Status' => InvalidParameter(), 'Events' => []];
        }
        // GhettoCache: 60s TTL keyed by scope + scope_id + date.
        $cacheKey = Ork3::$Lib->ghettocache->key(['Scope' => $scope, 'ScopeId' => $scopeId, 'Date' => $date]);
        if (($cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $cacheKey, 60)) !== false) {
            return $cached;
        }
        $dStart = $date . ' 00:00:00';
        $dEnd   = $date . ' 23:59:59';
        if ($scope === 'park') {
            $where = "(e.park_id = {$scopeId} OR cd.at_park_id = {$scopeId})";
        } else {
            $where = "e.kingdom_id = {$scopeId} AND e.park_id = 0";
        }
        $sql = "
			SELECT e.event_id, e.name, e.has_heraldry, e.status,
			       cd.event_calendardetail_id, cd.event_start, cd.event_end, cd.at_park_id
			FROM ork_event e
			JOIN ork_event_calendardetail cd ON cd.event_id = e.event_id
			WHERE {$where}
			  AND COALESCE(e.status, 'published') = 'published'
			  AND cd.occurrence_status <> 'cancelled'
			  AND cd.event_start <= '{$dEnd}'
			  AND cd.event_end   >= '{$dStart}'
			ORDER BY cd.event_start ASC, e.event_id ASC";
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        $events = [];
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $eid = (int)$rs->event_id;
                if ($eid) {
                    $events[] = [
                        'EventId'              => $eid,
                        'Name'                 => (string)$rs->name,
                        'EventStart'           => (string)$rs->event_start,
                        'EventEnd'             => (string)$rs->event_end,
                        'EventCalendarDetailId' => (int)$rs->event_calendardetail_id,
                        'AtParkId'             => (int)$rs->at_park_id,
                        'HasHeraldry'          => (int)$rs->has_heraldry,
                    ];
                }
            }
        }
        $response = ['Status' => Success(), 'Events' => $events];
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $cacheKey, $response);
    }

    public function SetCurrent($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        $this->detail->clear();
        $this->detail->event_calendardetail_id = $request['EventCalendarDetailId'];
        if (valid_id($request['EventCalendarDetailId']) && $this->detail->find()) {
            $event_id = $this->detail->event_id;
        } else {
            return InvalidParameter();
        }
        if ($mundane_id > 0 && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $event_id, AUTH_CREATE)) {
            if (valid_id($request['EventCalendarDetailId']) && $this->detail->find()) {
                $this->db->query('START TRANSACTION');
                if ($request['Current']) {
                    $sql = 'update ' . DB_PREFIX . 'event_calendardetail set current = 0 where event_id = ' . $event_id;
                    $this->db->query($sql);
                }

                $this->detail->clear();
                $this->detail->event_calendardetail_id = $request['EventCalendarDetailId'];
                $this->detail->find();
                $this->detail->current = 1;
                $saveResult = $this->detail->save();
                if (!$saveResult) {
                    $this->db->query('ROLLBACK');
                    return ProcessingError('Failed to set current detail.');
                }
                $this->db->query('COMMIT');

                logtrace("SetCurrent()", array($request, $this->detail->lastSql()));

                return Success($this->detail->event_calendardetail_id);
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function DeleteEventDetail($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        $this->detail->clear();
        $this->detail->event_calendardetail_id = $request['EventCalendarDetailId'];
        if (valid_id($request['EventCalendarDetailId']) && $this->detail->find()) {
            $event_id = $this->detail->event_id;
        } else {
            return InvalidParameter();
        }
        if ($mundane_id > 0 && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $event_id, AUTH_CREATE)) {
            if (Ork3::$Lib->attendance->HasAttendance(array( 'Filter' => 'Event', 'Value' => $request['EventCalendarDetailId'] ))) {
                return InvalidParameter('This event occurrence cannot be deleted because attendance has already been entered for it.');
            }
            // The RSVPs would go with the row, and the people behind them would not be told.
            if ($this->_getRsvpCountsInternal((int)$request['EventCalendarDetailId'])['Total'] > 0) {
                return InvalidParameter('This event occurrence cannot be deleted because people have RSVP\'d to it. Cancel it instead, and they will be told.');
            }
            if ((new EventGate())->HasPayments((int)$request['EventCalendarDetailId'])) {
                return InvalidParameter('This event occurrence cannot be deleted because payments have been recorded for it. Cancel it instead.');
            }
            // B5: Expire any scoped attendance links before the detail row goes away.
            // Once the B3 FK CASCADE migration is deployed, link rows will be hard-deleted
            // automatically; this UPDATE provides graceful expiration first so staff UIs
            // can render "expired" instead of "missing" during the brief window before
            // the cascade runs.
            $_detail_id = (int)$request['EventCalendarDetailId'];
            $this->db->Clear();
            $this->db->Execute("UPDATE " . DB_PREFIX . "attendance_link SET expires_at = NOW() - INTERVAL 1 SECOND WHERE event_calendardetail_id = " . $_detail_id);
            $this->detail->clear();
            $this->detail->event_calendardetail_id = $request['EventCalendarDetailId'];
            if ($this->detail->find()) {
                // Hard-deleting an occurrence used to write no audit row at all.
                $prior_state = [
                    'event_calendardetail_id' => (int)$this->detail->event_calendardetail_id,
                    'event_id'    => (int)$this->detail->event_id,
                    'event_start' => $this->detail->event_start,
                    'event_end'   => $this->detail->event_end,
                    'description' => $this->detail->description,
                    'address'     => $this->detail->address,
                    'city'        => $this->detail->city,
                    'province'    => $this->detail->province,
                    'postal_code' => $this->detail->postal_code,
                    'country'     => $this->detail->country,
                    'price'       => $this->detail->price,
                    'current'     => (int)$this->detail->current,
                ];
                $this->detail->delete();
                Ork3::$Lib->dangeraudit->audit(
                    __CLASS__ . '::' . __FUNCTION__,
                    $request,
                    'Event',
                    (int)$event_id,
                    $prior_state,
                    null
                );
                return Success();
            } else {
                return ProcessingError('Event Calendar Detail is missing after it was found.  Race conditions eminent!');
            }
        }
        return NoAuthorization();
    }

    public function PlayAmtgard($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!$mundane_id || $mundane_id <= 0) {
            return NoAuthorization();
        }

        $key = Ork3::$Lib->ghettocache->key($request);
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $key, 60)) !== false) {
            return $cache;
        }

        $latitude  = (float)($request['latitude']  ?? 0);
        $longitude = (float)($request['longitude'] ?? 0);
        // B8: Validate strtotime BEFORE calling date(); date(false) silently becomes
        // '1970-01-01' which would return thousands of historical rows.
        if (isset($request['start'])) {
            $_start_ts = strtotime((string)$request['start']);
            if ($_start_ts === false) {
                return InvalidParameter('Invalid date range.');
            }
            $start = date("Y-m-d", $_start_ts);
        } else {
            $start = date("Y-m-d");
        }
        $_end_raw = $request['end'] ?? $request['start'] ?? 'now + 90 days';
        $_end_ts  = strtotime((string)$_end_raw);
        if ($_end_ts === false) {
            return InvalidParameter('Invalid date range.');
        }
        $end = date("Y-m-d", $_end_ts);
        // Validate dates are proper Y-m-d format (belt-and-suspenders).
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            return InvalidParameter('Invalid date range.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            return InvalidParameter('Invalid date range.');
        }
        $distance = max(1, (float)($request['distance'] ?? 25));
        $limit    = min(100, max(1, (int)($request['limit'] ?? 12)));

        $sql = "SELECT 
              k.kingdom_id, p.park_id, k.name kingdom_name, p.name park_name, cd.event_id, cd.event_calendardetail_id,
              cd.description, cd.url, cd.url_name, cd.address, cd.province, cd.postal_code, cd.map_url, cd.map_url_name, cd.google_geocode, cd.location, cd.latitude, cd.longitude,
              cd.event_start, cd.event_end,
              e.name as event_name,
              u.unit_id, u.name as unit_name,
              concat(year(cd.event_start), '-', lpad(week(cd.event_start), 2, '0')) starts_about,
              ( 3959 * acos( cos( radians($latitude) ) * cos( radians( cd.latitude ) ) * cos( radians( cd.longitude ) - radians($longitude) ) + sin( radians($latitude) ) * sin(radians(cd.latitude)) ) ) AS distance 
            FROM 
              ork_event_calendardetail cd
                left join ork_event e on e.event_id = cd.event_id
                  left join ork_kingdom k on e.kingdom_id = k.kingdom_id
                  left join ork_park p on e.park_id = p.park_id
                  left join ork_unit u on e.unit_id = u.unit_id
            WHERE
              event_start between '$start' and '$end' and current = 1
              and (e.status is null or e.status = 'published') and cd.occurrence_status = 'scheduled'
            HAVING distance < $distance
            ORDER BY starts_about asc, distance asc LIMIT $limit";

        $r = $this->db->query($sql);
        $response = array();
        if ($r !== false && $r->size() > 0) {
            $response['ParkDays'] = array();
            while ($r->next()) {
                $response['ParkDays'][] = array(
                        'EventId' => $r->event_id,
                        'DetailId' => $r->event_calendardetail_id,
                        'KingdomId' => $r->kingdom_id,
                        'ParkId' => $r->park_id,
                        'UnitId' => $r->unit_id,
                        'ParkName' => $r->park_name,
                        'KingdomName' => $r->kingdom_name,
                        'UnitName' => $r->unit_name,
                        'Description' => $r->description,
                        'EventName' => $r->event_name,
                        'Url' => $r->url,
                        'UrlName' => $r->url_name,
                        'Address' => $r->address,
                        'Province' => $r->province,
                        'PostalCode' => $r->postal_code,
                        'MapUrl' => $r->map_url,
                        'MapUrlName' => $r->map_url_name,
                        'GoogleGeocode' => $r->google_geocode,
                        'Location' => $r->location,
                        'Latitude' => $r->latitude,
                        'Longitude' => $r->longitude,
                        'Start' => $r->event_start,
                        'End' => $r->event_end,
                        'Distance' => $r->distance,
                        'StartsAbout' => $r->starts_about
                    );
            }
            $response['Status'] = Success();
        } else {
            $response['Status'] = InvalidParameter();
        }
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $key, $response);
    }

    public function SetEventDetails($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        logtrace("SetEventDetails()", $request);

        if (!valid_id($mundane_id)) {
            return NoAuthorization();
        }
        if (!valid_id($request['EventCalendarDetailId'] ?? '')) {
            return InvalidParameter('');
        }

        $this->db->Clear();
        $staffCheck = $this->db->DataSet('SELECT 1 FROM ' . DB_PREFIX . 'event_staff WHERE event_calendardetail_id = ' . (int)$request['EventCalendarDetailId'] . ' AND mundane_id = ' . (int)$mundane_id . ' AND can_manage = 1 LIMIT 1');
        $isStaffManager = $staffCheck && $staffCheck->Next();

        // Load the occurrence FIRST, then authorize against the event it actually
        // belongs to -- never against the caller-supplied EventId. Setting both
        // event_id and the primary key before find() is not an ownership filter:
        // YapoWhere::GenerateSql drops every non-PK field from the WHERE clause
        // once the primary key is set, so the lookup collapses to
        // "WHERE event_calendardetail_id = ?" and matches any occurrence in any
        // kingdom.
        $this->detail->clear();
        $this->detail->event_calendardetail_id = $request['EventCalendarDetailId'];
        if (!$this->detail->find()) {
            return InvalidParameter('');
        }
        $owning_event_id = (int)$this->detail->event_id;

        if (!$isStaffManager && !Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $owning_event_id, AUTH_EDIT)) {
            return NoAuthorization();
        }

        if (self::EndsBeforeStart($request['EventStart'] ?? '', $request['EventEnd'] ?? '')) {
            return InvalidParameter(self::ENDS_BEFORE_START);
        }
        $history = new EventHistory();
        $prior = $history->OccurrenceSnapshot((int)$request['EventCalendarDetailId']);

        $hasAddress = !empty(trim(($request['Address'] ?? '') . ($request['City'] ?? '') . ($request['Province'] ?? '') . ($request['PostalCode'] ?? '')));
        $details  = $hasAddress ? $this->_geocodeCached($request['Address'], $request['City'], $request['Province'], $request['PostalCode']) : false;
        $geocode  = ($details && !empty($details['Geocode'])) ? json_decode($details['Geocode']) : null;

        $oldStart = (string)$this->detail->event_start;
        $oldEnd = (string)$this->detail->event_end;

        // event_id is deliberately NOT reassigned from the request. Editing an
        // occurrence must never re-parent it onto a different event.
        $this->detail->price = $request['Price'];
        $this->detail->event_start = $request['EventStart'];
        $this->detail->event_end = $request['EventEnd'];
        $this->detail->description = trim($request['Description']);
        $this->detail->url = $request['Url'];
        $this->detail->url_name = $request['UrlName'];
        if ($hasAddress) {
            $this->detail->address    = isset($details['Address']) ? $details['Address'] : $request['Address'];
            $this->detail->province   = isset($details['Province']) ? $details['Province'] : $request['Province'];
            $this->detail->postal_code = isset($details['PostalCode']) ? $details['PostalCode'] : $request['PostalCode'];
            $this->detail->city       = isset($details['City']) ? $details['City'] : $request['City'];
            $this->detail->country    = $request['Country'];
        } else {
            $this->detail->address     = '';
            $this->detail->province    = '';
            $this->detail->postal_code = '';
            $this->detail->city        = '';
            $this->detail->country     = '';
        }
        $this->detail->map_url = $request['MapUrl'];
        $this->detail->map_url_name = $request['MapUrlName'];
        $this->detail->event_type = $request['EventType'] ?? null;
        $this->detail->modified = date('Y-m-d H:i:s');
        $this->detail->google_geocode = $details ? $details['Geocode'] : null;
        $this->detail->location = $details ? $details['Location'] : null;
        $this->detail->latitude = ($geocode && isset($geocode->results[0])) ? $geocode->results[0]->geometry->location->lat : null;
        $this->detail->longitude = ($geocode && isset($geocode->results[0])) ? $geocode->results[0]->geometry->location->lng : null;
        Ork3::$Lib->heraldry->SetEventHeraldry($request);
        // The new dates and the schedule move land together or not at all.
        $this->db->BeginTrans();
        $this->detail->save();
        if (!$this->_shiftScheduleWithDates((int)$request['EventCalendarDetailId'], $oldStart, $oldEnd, (string)$request['EventStart'], (string)$request['EventEnd'])) {
            $this->db->RollbackTrans();
            return InvalidParameter('Could not move the schedule items to the new dates. No changes were saved.');
        }
        $this->db->CommitTrans();
        // Recorded once the change is really saved; a rolled back edit leaves no history.
        $history->Record(
            __CLASS__ . '::' . __FUNCTION__,
            (int)$mundane_id,
            $owning_event_id,
            (int)$request['EventCalendarDetailId'],
            $prior,
            $history->OccurrenceSnapshot((int)$request['EventCalendarDetailId'])
        );
        if (valid_id($request['Current'])) {
            logtrace("SetEventDetails", array( 'Token' => $request['Token'], 'EventId' => $request['EventId'], 'EventCalendarDetailId' => $request['EventCalendarDetailId'], 'Current' => 1));
            $this->SetCurrent(array( 'Token' => $request['Token'], 'EventCalendarDetailId' => $request['EventCalendarDetailId'], 'Current' => 1));
        }
        logtrace('SetEventDetails', $request);
        Ork3::$Lib->ghettocache->bust_event_search($owning_event_id);
        return Success();
    }

    /**
     * Carry an occurrence's schedule items along when its dates move. Each item
     * keeps its time of day and length; its day follows ork_schedule_day_map()
     * (same weekday where the new window has one, else the nearest day).
     * One UPDATE; the caller wraps it with the date save in a transaction.
     *
     * @return bool false when the UPDATE failed (caller rolls back)
     */
    private function _shiftScheduleWithDates(int $detailId, string $oldStart, string $oldEnd, string $newStart, string $newEnd): bool
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT DISTINCT DATE(start_time) AS d FROM ' . DB_PREFIX . 'event_schedule WHERE event_calendardetail_id = ' . $detailId
        );
        $days = [];
        while ($rows && $rows->Next()) {
            $days[] = (string)$rows->d;
        }
        if (!$days) {
            return true;
        }
        $map = ork_schedule_day_map($oldStart, $oldEnd, $newStart, $newEnd, $days);
        if (!$map) {
            return true;
        }
        $cases = '';
        $moving = [];
        foreach ($map as $from => $to) {
            $delta = (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
            if ($delta !== 0) {
                $cases .= " WHEN '" . $from . "' THEN " . $delta;
                $moving[] = "'" . $from . "'";
            }
        }
        if (!$moving) {
            return true;
        }
        // MySQL applies SET left to right on the already-updated row, so end_time
        // goes first: its CASE must still see the item's ORIGINAL start date.
        $interval = 'INTERVAL CASE DATE(start_time)' . $cases . ' END DAY';
        $this->db->Clear();
        return (bool)$this->db->ExecuteChecked(
            'UPDATE ' . DB_PREFIX . 'event_schedule
             SET end_time = DATE_ADD(end_time, ' . $interval . '),
                 start_time = DATE_ADD(start_time, ' . $interval . ')
             WHERE event_calendardetail_id = ' . $detailId . ' AND DATE(start_time) IN (' . implode(',', $moving) . ')'
        );
    }

    public function DeleteEvent($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        if (!valid_id($mundane_id)) {
            return BadToken();
        }

        $event_id = (int)($request['EventId'] ?? 0);
        if (!valid_id($event_id)) {
            return InvalidParameter('EventId is required.');
        }

        if (!Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $event_id, AUTH_EDIT)) {
            return NoAuthorization();
        }

        // Refuse if any calendar details exist (event has scheduled occurrences)
        $this->detail->clear();
        $this->detail->event_id = $event_id;
        if ($this->detail->find()) {
            return InvalidParameter('Cannot delete an event that has scheduled occurrences.');
        }

        $this->event->clear();
        $this->event->event_id = $event_id;
        if ($this->event->find()) {
            $this->event->delete();
            return Success();
        }
        return InvalidParameter('Event not found.');
    }

    public function SetEvent($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);

        if (valid_id($mundane_id) && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $request['EventId'], AUTH_EDIT)) {
            $this->event->clear();
            $this->event->event_id = $request['EventId'];
            $response = array();
            if (valid_id($request['EventId']) && $this->event->find()) {
                $history = new EventHistory();
                $prior = $history->EventSnapshot((int)$request['EventId']);
                if (is_numeric($request['KingdomId'])) {
                    $this->event->kingdom_id = $request['KingdomId'];
                }
                if (is_numeric($request['ParkId'])) {
                    $this->event->park_id = $request['ParkId'];
                    $p = Ork3::$Lib->park->GetParkShortInfo(array('ParkId' => $request['ParkId']));
                    if ($p['Status']['Status'] != 0) {
                        return $p['Status'];
                    } else {
                        $this->event->kingdom_id = $p['KingdomId'];
                    }
                }
                if (is_numeric($request['MundaneId'])) {
                    $this->event->mundane_id = $request['MundaneId'];
                }
                if (is_numeric($request['UnitId'])) {
                    $this->event->unit_id = $request['UnitId'];
                }
                if (trimlen($request['Name'])) {
                    $this->event->name = $request['Name'];
                }
                $this->event->save();
                $history->Record(
                    __CLASS__ . '::' . __FUNCTION__,
                    (int)$mundane_id,
                    (int)$request['EventId'],
                    0,
                    $prior,
                    $history->EventSnapshot((int)$request['EventId'])
                );
                Ork3::$Lib->heraldry->SetEventHeraldry($request);
                logtrace("SetEvent", array($request, $this->event));
                Ork3::$Lib->ghettocache->bust_event_search((int) $request['EventId']);
                return Success();
            } else {
                return InvalidParameter('Event Id is not a valid id.');
            }
        } else {
            return NoAuthorization();
        }
    }

    // ---- Cross-kingdom event sharing -------------------------------------
    // Sharing is a kingdom prerogative: requires AUTH_KINGDOM/edit over the
    // TARGET kingdom (the one being shared INTO), not the event's owner. Park
    // officers cannot share. Only published events are shareable, never the
    // event's own owning kingdom (no-op). Display-only — never affects
    // ownership, attendance, or reporting.

    public function ShareEventToKingdom($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $event_id   = (int)($request['EventId'] ?? 0);
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        if ($mundane_id <= 0) {
            return NoAuthorization();
        }
        if (!valid_id($event_id) || !valid_id($kingdom_id)) {
            return InvalidParameter();
        }

        // Kingdom prerogative: AUTH_KINGDOM/edit over the TARGET kingdom. This
        // gate runs BEFORE the event is loaded so an unauthorized caller can
        // never distinguish "not found" / "draft" / "own kingdom" — otherwise
        // the endpoint is an oracle for draft events and event ownership.
        if (!Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $kingdom_id, AUTH_EDIT)) {
            return NoAuthorization();
        }

        // Load the event: must exist, be published, and not already own this kingdom.
        global $DB;
        $DB->Clear();
        $row = $DB->DataSet("SELECT kingdom_id, COALESCE(status,'published') AS status FROM " . DB_PREFIX . "event WHERE event_id = " . $event_id . " LIMIT 1");
        if (!$row || !$row->Next()) {
            return InvalidParameter('Event not found.');
        }
        $owning_kingdom = (int)$row->kingdom_id;
        $status         = (string)$row->status;
        if ($status !== 'published') {
            return InvalidParameter('Only published events can be shared.');
        }
        if ($owning_kingdom === $kingdom_id) {
            return InvalidParameter('Event already belongs to this kingdom.');
        }

        // Idempotent insert.
        $DB->Clear();
        $DB->Execute("INSERT IGNORE INTO " . DB_PREFIX . "event_kingdom_share (event_id, kingdom_id, shared_by_mundane_id, created) VALUES (" . $event_id . ", " . $kingdom_id . ", " . (int)$mundane_id . ", NOW())");
        return Success();
    }

    public function UnshareEventFromKingdom($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $event_id   = (int)($request['EventId'] ?? 0);
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        if ($mundane_id <= 0) {
            return NoAuthorization();
        }
        if (!valid_id($event_id) || !valid_id($kingdom_id)) {
            return InvalidParameter();
        }

        // Either side of the association may revoke it: an officer of the TARGET
        // kingdom (it is on their Events tab) or an officer of the event's OWNING
        // kingdom (it is their event being co-listed). Loading the owner here is
        // safe: unlike the share path, this reveals nothing to a caller who fails
        // both checks — they get a plain NoAuthorization() either way.
        global $DB;
        $DB->Clear();
        $ev = $DB->DataSet("SELECT kingdom_id FROM " . DB_PREFIX . "event WHERE event_id = " . $event_id . " LIMIT 1");
        $owning_kingdom = ($ev && $ev->Next()) ? (int)$ev->kingdom_id : 0;

        $may_unshare = Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $kingdom_id, AUTH_EDIT)
            || (valid_id($owning_kingdom)
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $owning_kingdom, AUTH_EDIT));
        if (!$may_unshare) {
            return NoAuthorization();
        }

        $DB->Clear();
        $DB->Execute("DELETE FROM " . DB_PREFIX . "event_kingdom_share WHERE event_id = " . $event_id . " AND kingdom_id = " . $kingdom_id);
        return Success();
    }

    // Kingdoms the viewer may share this event INTO: every active kingdom for
    // which HasAuthority(AUTH_KINGDOM, edit) holds (park grants do NOT qualify,
    // and this is the same check the share write path makes). Excludes the
    // event's own owning kingdom; each entry carries whether it is already shared.
    public function GetShareableKingdomsForEvent($request)
    {
        $mundane_id     = (int)($request['MundaneId'] ?? 0);
        $event_id       = (int)($request['EventId'] ?? 0);
        $owning_kingdom = (int)($request['OwningKingdomId'] ?? 0);
        if ($mundane_id <= 0 || !valid_id($event_id)) {
            return ['Status' => Success(), 'Kingdoms' => []];
        }

        // Fast path: authority over ANY kingdom requires either a true
        // all-zero-scope global-admin row, or some grant scoped to a kingdom
        // (possibly an ancestor, which HasAuthority reaches by walking
        // parent_kingdom_id). A viewer with neither cannot share anywhere, so
        // skip the per-kingdom loop entirely rather than asking HasAuthority
        // the same question once per kingdom. Most logged-in viewers of an
        // event page are in exactly this case.
        global $DB;
        $DB->Clear();
        $gate = $DB->DataSet(
            "SELECT 1 FROM " . DB_PREFIX . "authorization
             WHERE mundane_id = " . $mundane_id . "
               AND (
                     (kingdom_id > 0 AND role IN ('create','edit','admin'))
                  OR (role = 'admin' AND park_id = 0 AND kingdom_id = 0 AND unit_id = 0 AND event_id = 0)
                   )
             LIMIT 1"
        );
        if (!$gate || !$gate->Next()) {
            return ['Status' => Success(), 'Kingdoms' => []];
        }

        // Candidate set = every kingdom except the event's own. Each candidate
        // is then filtered through the SAME HasAuthority() call the write path
        // uses, so the rendered buttons cannot disagree with the gate: this
        // picks up principality traversal (a grant on a parent kingdom confers
        // authority over its children) and true global-admin grants, both of
        // which a hand-rolled ork_authorization query missed. Deliberately NOT
        // filtered on k.active — the write gate does not check it either, and
        // any extra predicate here re-creates the display/enforcement split
        // this method exists to close.
        $DB->Clear();
        $rows = $DB->DataSet(
            "SELECT k.kingdom_id, k.name AS kingdom_name
             FROM " . DB_PREFIX . "kingdom k
             WHERE k.kingdom_id <> " . $owning_kingdom . "
             ORDER BY k.name"
        );
        $candidates = [];
        if ($rows) {
            while ($rows->Next()) {
                $candidates[] = [(int)$rows->kingdom_id, (string)$rows->kingdom_name];
            }
        }

        $alreadyShared = [];
        $DB->Clear();
        $sh = $DB->DataSet("SELECT kingdom_id FROM " . DB_PREFIX . "event_kingdom_share WHERE event_id = " . $event_id);
        if ($sh) {
            while ($sh->Next()) {
                $alreadyShared[(int)$sh->kingdom_id] = true;
            }
        }

        $kingdoms = [];
        foreach ($candidates as $candidate) {
            list($kid, $kname) = $candidate;
            if (!Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $kid, AUTH_EDIT)) {
                continue;
            }
            $kingdoms[] = [
                'KingdomId'   => $kid,
                'KingdomName' => $kname,
                'IsShared'    => isset($alreadyShared[$kid]),
            ];
        }
        return ['Status' => Success(), 'Kingdoms' => $kingdoms];
    }

    public function GetSharedKingdomsForEvent($request)
    {
        $event_id = (int)($request['EventId'] ?? 0);
        if (!valid_id($event_id)) {
            return ['Status' => InvalidParameter(), 'KingdomIds' => []];
        }
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet(
            "SELECT s.kingdom_id, k.name AS kingdom_name
             FROM " . DB_PREFIX . "event_kingdom_share s
             LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = s.kingdom_id
             WHERE s.event_id = " . $event_id . "
             ORDER BY k.name"
        );
        $ids      = [];
        $kingdoms = [];
        if ($rs) {
            while ($rs->Next()) {
                $kid        = (int)$rs->kingdom_id;
                $ids[]      = $kid;
                $kingdoms[] = [
                    'KingdomId'   => $kid,
                    'KingdomName' => (string)$rs->kingdom_name,
                ];
            }
        }
        return ['Status' => Success(), 'KingdomIds' => $ids, 'Kingdoms' => $kingdoms];
    }
}
