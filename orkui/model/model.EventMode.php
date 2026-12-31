<?php

require_once DIR_ORK3 . 'class.EventMode.php';
require_once DIR_MODEL . 'model.Attendance.php';

/**
 * Event Mode model: thin pass-through to the EventMode domain class (payload assembly,
 * privacy whitelist and cache policy live there) plus UI-only formatting (link preview).
 */
class Model_EventMode extends Model
{
    private $attModel;

    public function __construct()
    {
        parent::__construct();
        $this->attModel = new Model_Attendance();
    }

    /**
     * Result: 'ok' | 'wrong_detail' (missing or foreign detail id) | 'unknown_event' |
     * 'refused' | 'not_found'.
     * @return array{Result:string,Payload:?array}
     */
    public function get_payload(int $eventId, int $detailId, int $uid, string $token): array
    {
        // Not get_eventdetail_info: that hides a draft's occurrence, and "wrong occurrence" redirects.
        $own = (new EventPlanning())->AssertDetailBelongsToEvent(['EventId' => $eventId, 'EventCalendarDetailId' => $detailId]);
        if (empty($own['Belongs'])) {
            return ['Result' => 'wrong_detail', 'Payload' => null];
        }
        $r = $this->get_snapshot($eventId, $detailId, $uid, $token, '');
        if ($r['Result'] === 'not_found' && empty($this->attModel->get_event_info($eventId, true)[0]['EventId'])) {
            return ['Result' => 'unknown_event', 'Payload' => null];
        }
        return ['Result' => $r['Result'], 'Payload' => $r['Payload'] ?? null];
    }

    /**
     * Poll snapshot: Result, Full, Rev, RosterRev, then Payload (full) or
     * Counts/Me/Others (delta) plus Roster/RosterHidden when $rrev is not current.
     */
    public function get_snapshot(int $eventId, int $detailId, int $uid, string $token, string $rev, string $rrev = ''): array
    {
        return $this->EventMode->GetSnapshot($eventId, $detailId, $uid, $token, $rev, $rrev);
    }

    /** True when the viewer has an attendance row for the occurrence dated $day (Y-m-d). */
    public function signed_in_on(int $uid, int $detailId, string $day): bool
    {
        $vs = $this->EventMode->get_viewer_status(['MundaneId' => $uid, 'EventCalendarDetailId' => $detailId]);
        return in_array($day, (array)($vs['SignedInDates'] ?? []), true);
    }

    /**
     * Shared payload part (Rev, structure, Counts; never the roster) plus 'Result' => 'ok',
     * or ['Result' => 'refused'|'not_found'].
     */
    public function get_shared(int $eventId, int $detailId, string $token): array
    {
        return $this->EventMode->GetSharedPayload($eventId, $detailId, $token);
    }

    /** @return array{Me:array,Others:array} */
    public function get_personal(int $eventId, int $detailId, int $uid, string $token, array $shared): array
    {
        return $this->EventMode->GetPersonalPayload($eventId, $detailId, $uid, $token, $shared);
    }

    /** Prompt candidates for the base controller (T6). Throws RuntimeException when the query fails. */
    public function prompt_candidates(int $uid): array
    {
        return $this->EventMode->active_occurrences_for_player(['MundaneId' => $uid]);
    }

    /** The occurrence a link without one opens: running, else next, else latest past; 0 for none. */
    public function default_occurrence_id(int $eventId): int
    {
        return $this->EventMode->default_occurrence_id($eventId);
    }

    /** Drop the shared Counts/Roster cache for an occurrence. */
    public function bust_shared_for_detail(int $detailId): void
    {
        $this->EventMode->bust_shared_for_detail($detailId);
    }

    /** Drop the viewer's memoised Me/Others so the next poll rebuilds it. */
    public function bust_personal(int $uid): void
    {
        $this->EventMode->bust_personal($uid);
    }

    /**
     * Logged-out preview card for require_login (DESIGN §12.7). Published events only;
     * anything else returns null so a draft's name never leaks to a visitor.
     */
    public function link_preview(int $eventId, int $detailId): ?array
    {
        if ($this->EventMode->GetEventStatus($eventId) !== 'published') {
            return null;
        }
        $infoRows = $this->attModel->get_event_info($eventId, false);
        $info = is_array($infoRows) ? ($infoRows[0] ?? []) : [];
        $cd = $detailId > 0 ? $this->attModel->get_eventdetail_info($detailId) : null;
        if (empty($info['EventId']) || !is_array($cd) || (int)($cd['EventId'] ?? 0) !== $eventId) {
            return null;
        }
        $start = EventMode::NaiveDateTime($cd['EventStart'] ?? '');
        $end = EventMode::NaiveDateTime($cd['EventEnd'] ?? '');
        $dates = '';
        if ($start !== '') {
            $dates = date('D j M Y', strtotime($start));
            if ($end !== '' && substr($end, 0, 10) !== substr($start, 0, 10)) {
                $dates .= ' – ' . date('D j M Y', strtotime($end));
            }
        }
        $where = trim(implode(', ', array_filter([(string)($cd['City'] ?? ''), (string)($cd['Province'] ?? '')])));
        $name = (string)($info['Name'] ?? 'Event');
        $img = (!empty($info['HasHeraldry']) ? Common::event_image_url(DIR_EVENT_HERALDRY, HTTP_EVENT_HERALDRY, $eventId) : '');
        $og = [
            'title' => $name . ' – Event Mode',
            'url' => UIR . 'EventMode/index/' . $eventId . '/' . $detailId,
            'description' => trim($dates . ($where !== '' ? ' · ' . $where : '')),
        ];
        if ($img !== '') {
            $og['image'] = $img;
        }
        return [
            'og' => $og,
            'kicker' => 'Event Mode',
            'heading' => $name,
            'lines' => [$dates, $where],
            'image' => $img,
            'button' => 'Log in to enter Event Mode',
        ];
    }
}
