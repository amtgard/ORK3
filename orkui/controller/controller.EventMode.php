<?php

/**
 * Event Mode: the attendee app shell (mobile, installable-feeling, offline-tolerant).
 * Route: EventMode/index/{event_id}/{detail_id}
 *
 * Read-only page. No POST handling: writes go through the existing Ajax endpoints.
 */
class Controller_EventMode extends Controller
{
    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        $this->data['page_title'] = 'Event Mode';
    }

    public function index($p = null)
    {
        $this->load_model('Event');
        $this->load_model('EventMode');

        $params   = explode('/', (string)($p ?? ''));
        $eventId  = (int)preg_replace('/[^0-9]/', '', $params[0] ?? '');
        $detailId = (int)preg_replace('/[^0-9]/', '', $params[1] ?? '');

        if ($eventId <= 0) {
            header('Location: ' . UIR);
            exit;
        }

        // Logged out: the link's own face (rendered in the default theme, because the
        // Event Mode theme is only switched in below, after login succeeds).
        $return = 'EventMode/index/' . $eventId . ($detailId > 0 ? '/' . $detailId : '');
        if (!$this->require_login($return, function () use ($eventId, $detailId) {
            $d = $detailId > 0 ? $detailId : (int)$this->Event->get_default_occurrence_id($eventId);
            return $this->EventMode->link_preview($eventId, $d);
        })) {
            return;
        }

        $uid   = (int)$this->session->user_id;
        $token = (string)($this->session->token ?? '');
        $r = $this->EventMode->get_payload($eventId, $detailId, $uid, $token);
        $result = (string)($r['Result'] ?? '');
        if ($result === 'wrong_detail') {
            // Missing or foreign detail id: canonical URL (same rule as Event/detail).
            $picked = (int)$this->Event->get_default_occurrence_id($eventId);
            if ($picked > 0) {
                header('Location: ' . UIR . 'EventMode/index/' . $eventId . '/' . $picked);
            } else {
                header('Location: ' . UIR . 'Event/detail/' . $eventId);
            }
            exit;
        }
        if ($result !== 'ok' || !is_array($r['Payload'] ?? null)) {
            header('Location: ' . ($result === 'unknown_event' ? UIR : UIR . 'Event/detail/' . $eventId . '/' . $detailId));
            exit;
        }

        $payload = $r['Payload'];
        $this->settings->theme_template = 'eventmode';
        $this->template = '../revised-frontend/EventMode_index.tpl';
        $this->data['no_index'] = true;
        $this->data['page_title'] = (string)$payload['Event']['Name'];
        $this->data['page_title_verbatim'] = true;
        $this->data['EventMode'] = $payload;
        $this->data['EventModeWelcome'] = isset($_GET['welcome']);
    }
}
