<?php

class Calendar extends Ork3 {

	private const PERIODS = array('Week' => '7 day', 'Month' => '1 month', 'Year' => '1 year');

	public function __construct() {
		parent::__construct();
	}

	/** Every published event and park day in the Type (Week, Month or Year) that starts on Date. */
	public function Next($request) {
		return $this->_next($request['Type'] ?? '', $request['Date'] ?? '');
	}

	public function NextWeek($request) {
		return $this->_next('Week', $request['Date'] ?? '');
	}

	public function NextMonth($request) {
		return $this->_next('Month', $request['Date'] ?? '');
	}

	public function NextYear($request) {
		return $this->_next('Year', $request['Date'] ?? '');
	}

	private function _next($type, $date) {
		$start = is_string($date) ? strtotime($date) : false; // false for '' too
		if ($start === false || !is_string($type) || !isset(self::PERIODS[$type])) {
			return array('Status' => InvalidParameter('Type must be Week, Month or Year, and Date a date.'), 'Dates' => array());
		}
		$from = date('Y-m-d H:i:s', $start);
		$this->db->Clear();
		$end = $this->db->DataSet("select date_add('$from', interval " . self::PERIODS[$type] . ") as at");
		$end->Next();
		$to = $end->at;
		return array('Status' => Success(), 'Dates' => array_merge($this->_events($from, $to), $this->_park_days($from, $to)));
	}

	private function _events($from, $to) {
		$response = array();
		$this->db->Clear();
		$events = $this->db->query("select event.event_id, detail.event_calendardetail_id, event.name, detail.event_start, detail.event_end, detail.url, detail.description
			from " . DB_PREFIX . "event event
				join " . DB_PREFIX . "event_calendardetail detail on detail.event_id = event.event_id
			where event_start >= '$from' and event_end <= '$to' and (event.status is null or event.status = 'published')");
		if ($events !== false && $events->size() > 0) while ($events->next()) {
			$response[] = array(
					'DateStart' => $events->event_start,
					'DateEnd' => $events->event_end,
					'Time' => '',
					'EventCalendarDetailId' => $events->event_calendardetail_id,
					'Title' => $events->name,
					'Url' => HTTP_UI . 'Event/index/' . $events->event_id,
					'Description' => $events->description
				);
		}
		return Ork3::$Lib->timezone->addToEvents($response);
	}

	/** Each day an active park meets, from the first day up to but not on the last. */
	private function _park_days($from, $to) {
		$days = (int)round((strtotime(substr($to, 0, 10)) - strtotime(substr($from, 0, 10))) / 86400);
		$this->db->Clear();
		$parkdays = $this->db->query("select park.name, park.park_id, parkday.parkday_id, parkday.recurrence, parkday.week_of_month, parkday.week_day,
				parkday.month_day, parkday.start_date, parkday.week_interval, parkday.purpose, parkday.description, parkday.time
			from " . DB_PREFIX . "park park
				join " . DB_PREFIX . "parkday parkday on parkday.park_id = park.park_id
			where park.active = 'Active'");
		$dates = array();
		$ids = array();
		if ($parkdays !== false && $parkdays->size() > 0) while ($parkdays->next()) {
			$rule = array(
					'Recurrence' => $parkdays->recurrence,
					'WeekDay' => $parkdays->week_day,
					'WeekOfMonth' => $parkdays->week_of_month,
					'MonthDay' => $parkdays->month_day,
					'StartDate' => $parkdays->start_date,
					'WeekInterval' => $parkdays->week_interval
				);
			foreach (ork_parkday_next_occurrences($rule, substr($from, 0, 10), $days, $days) as $date) {
				$ids[] = (int)$parkdays->parkday_id;
				$dates[] = array(
						'DateStart' => $date,
						'DateEnd' => $date,
						'Time' => $parkdays->time,
						'Title' => $parkdays->name . " ({$parkdays->purpose})",
						'Url' => HTTP_UI . 'Park/profile/' . $parkdays->park_id,
						'Description' => $parkdays->description
					);
			}
		}
		$zones = Ork3::$Lib->timezone->forParkDays(array_unique($ids));
		foreach ($ids as $i => $id) {
			$dates[$i]['Timezone'] = $zones[$id] ?? null;
		}
		return $dates;
	}
}

?>
