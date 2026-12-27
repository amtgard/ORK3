<?php

class CalendarItem extends Ork3
{
    public function __construct()
    {
        parent::__construct();
        $this->item = new yapo($this->db, DB_PREFIX . 'calendar_item');
    }

    /**
     * Permission: park.calendar.manage at the item's park or kingdom, with the legacy
     * AUTH_CREATE grant as the fallback arm. A calendar item is a first-class piece of
     * published content -- it appears on a kingdom or park calendar next to events --
     * but it had no permission of its own, so no role could be given it.
     *
     * Park before kingdom: an item carrying a ParkId belongs to that park, and a
     * kingdom-scope grant still satisfies the park check through the RBAC cascade.
     *
     * Public and static so the UI's CanEdit flag (CalendarItemAjax) asks this exact
     * gate instead of re-spelling it. The underscore keeps
     * this token-free check off the JSON service should the class ever be whitelisted.
     */
    public static function can_manage($mundane_id, $kingdom_id, $park_id): bool
    {
        if (!valid_id($mundane_id)) {
            return false;
        }
        if (valid_id($park_id)) {
            return Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'park.calendar.manage', 'park', $park_id, AUTH_CREATE);
        }
        if (valid_id($kingdom_id)) {
            return Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'park.calendar.manage', 'kingdom', $kingdom_id, AUTH_CREATE);
        }
        return false;
    }

    public function CreateCalendarItem($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        $park_id    = (int)($request['ParkId']    ?? 0);

        if (!valid_id($kingdom_id) && !valid_id($park_id)) {
            return InvalidParameter(null, 'A kingdom or park is required.');
        }
        if (!self::can_manage($mundane_id, $kingdom_id, $park_id)) {
            return NoAuthorization();
        }

        // If park given, always record its parent kingdom_id for scoped queries.
        if (valid_id($park_id) && !valid_id($kingdom_id)) {
            global $DB;
            $DB->Clear();
            $rs = $DB->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int)$park_id . ' LIMIT 1');
            if ($rs && $rs->Next()) {
                $kingdom_id = (int)$rs->kingdom_id;
            }
        }

        $name = trim((string)($request['Name'] ?? ''));
        if (!strlen($name)) {
            return InvalidParameter(null, 'Name is required.');
        }

        $allDay = !empty($request['AllDay']) ? 1 : 0;
        [$start, $end] = $this->normalizeDates($request['EventStart'] ?? '', $request['EventEnd'] ?? '', $allDay);
        if (!$start || !$end) {
            return InvalidParameter(null, 'Start and end dates are required.');
        }

        $this->item->clear();
        $this->item->kingdom_id  = $kingdom_id;
        $this->item->park_id     = valid_id($park_id) ? $park_id : 0;
        $this->item->name        = substr($name, 0, 120);
        $this->item->description = (string)($request['Description'] ?? '');
        $this->item->all_day     = $allDay;
        $this->item->event_start = $start;
        $this->item->event_end   = $end;
        $this->item->is_officer_only = !empty($request['IsOfficerOnly']) ? 1 : 0;
        $this->item->is_locals_only  = !empty($request['IsLocalsOnly']) ? 1 : 0;
        $this->item->color       = $this->normalizeColor($request['Color'] ?? '');
        $this->item->created_by  = (int)$mundane_id;
        $this->item->created     = date('Y-m-d H:i:s');
        $this->item->save();

        return Success($this->item->calendar_item_id);
    }

    public function UpdateCalendarItem($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $id         = (int)($request['CalendarItemId'] ?? 0);
        if (!valid_id($id)) {
            return InvalidParameter(null, 'Invalid calendar item id.');
        }

        $this->item->clear();
        $this->item->calendar_item_id = $id;
        if (!$this->item->find()) {
            return InvalidParameter(null, 'Calendar item not found.');
        }

        if (!self::can_manage($mundane_id, (int)$this->item->kingdom_id, (int)$this->item->park_id)) {
            return NoAuthorization();
        }

        $name = trim((string)($request['Name'] ?? ''));
        if (!strlen($name)) {
            return InvalidParameter(null, 'Name is required.');
        }

        $allDay = !empty($request['AllDay']) ? 1 : 0;
        [$start, $end] = $this->normalizeDates($request['EventStart'] ?? '', $request['EventEnd'] ?? '', $allDay);
        if (!$start || !$end) {
            return InvalidParameter(null, 'Start and end dates are required.');
        }

        $this->item->name        = substr($name, 0, 120);
        $this->item->description = (string)($request['Description'] ?? '');
        $this->item->all_day     = $allDay;
        $this->item->event_start = $start;
        $this->item->event_end   = $end;
        $this->item->is_officer_only = !empty($request['IsOfficerOnly']) ? 1 : 0;
        $this->item->is_locals_only  = !empty($request['IsLocalsOnly']) ? 1 : 0;
        $this->item->color       = $this->normalizeColor($request['Color'] ?? '');
        $this->item->save();

        return Success($id);
    }

    public function DeleteCalendarItem($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $id         = (int)($request['CalendarItemId'] ?? 0);
        if (!valid_id($id)) {
            return InvalidParameter(null, 'Invalid calendar item id.');
        }

        $this->item->clear();
        $this->item->calendar_item_id = $id;
        if (!$this->item->find()) {
            return InvalidParameter(null, 'Calendar item not found.');
        }

        if (!self::can_manage($mundane_id, (int)$this->item->kingdom_id, (int)$this->item->park_id)) {
            return NoAuthorization();
        }

        $this->item->delete();
        return Success();
    }

    public function GetCalendarItem($request)
    {
        $id = (int)($request['CalendarItemId'] ?? 0);
        if (!valid_id($id)) {
            return InvalidParameter();
        }
        $this->item->clear();
        $this->item->calendar_item_id = $id;
        if (!$this->item->find()) {
            return InvalidParameter();
        }
        return [
            'CalendarItemId' => (int)$this->item->calendar_item_id,
            'KingdomId'      => (int)$this->item->kingdom_id,
            'ParkId'         => (int)$this->item->park_id,
            'Name'           => $this->item->name,
            'Description'    => $this->item->description,
            'AllDay'         => (int)$this->item->all_day,
            'EventStart'     => $this->item->event_start,
            'EventEnd'       => $this->item->event_end,
            'IsOfficerOnly'  => (int)$this->item->is_officer_only,
            'IsLocalsOnly'   => (int)$this->item->is_locals_only,
            'Color'          => $this->normalizeColor($this->item->color ?? ''),
            'Status'         => Success(),
        ];
    }

    // Calendar item colors are stored as #rrggbb. Accept any valid 6-digit hex
    // (the UI offers a fixed palette but a freeform hex is harmless), otherwise
    // fall back to the default slate.
    private function normalizeColor($color)
    {
        $color = trim((string)$color);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : '#64748b';
    }

    // Pick a readable text color (dark or white) for a given #rrggbb background using
    // perceived luminance — so a solid-color pill/bar stays legible on light hues (yellow)
    // and dark ones alike. Shared by the kingdom/park list + calendar render paths.
    public static function TextColorFor($hex)
    {
        $hex = ltrim(trim((string)$hex), '#');
        if (strlen($hex) !== 6) {
            return '#ffffff';
        }
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        $lum = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
        return $lum > 0.6 ? '#1a202c' : '#ffffff';
    }

    // Visibility check for officer-only items:
    //   ORK admins always see; otherwise the caller must hold a row in ork_officer
    //   matching the item's scope (park_id when set, else kingdom_id with park_id=0).
    public static function IsOfficer($mundane_id, $kingdom_id, $park_id)
    {
        if (!valid_id($mundane_id)) {
            return false;
        }
        if (Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_CREATE)) {
            return true;
        }
        global $DB;
        $DB->Clear();
        $mid = (int)$mundane_id;
        if (valid_id($park_id)) {
            $sql = "SELECT 1 AS ok FROM " . DB_PREFIX . "officer
			        WHERE mundane_id = {$mid} AND park_id = " . (int)$park_id . " LIMIT 1";
        } elseif (valid_id($kingdom_id)) {
            $sql = "SELECT 1 AS ok FROM " . DB_PREFIX . "officer
			        WHERE mundane_id = {$mid} AND kingdom_id = " . (int)$kingdom_id . "
			          AND park_id = 0 LIMIT 1";
        } else {
            return false;
        }
        $rs = $DB->DataSet($sql);
        return ($rs && $rs->Next()) ? true : false;
    }

    // Visibility check for locals-only items:
    //   ORK admins always see; otherwise the caller's home park/kingdom must
    //   match the item's scope (park_id when set, else kingdom_id).
    public static function IsLocal($mundane_id, $kingdom_id, $park_id)
    {
        if (!valid_id($mundane_id)) {
            return false;
        }
        if (Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_CREATE)) {
            return true;
        }
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet("SELECT kingdom_id, park_id FROM " . DB_PREFIX . "mundane WHERE mundane_id = " . (int)$mundane_id . " LIMIT 1");
        if (!$rs || !$rs->Next()) {
            return false;
        }
        if (valid_id($park_id)) {
            return (int)$rs->park_id === (int)$park_id;
        }
        if (valid_id($kingdom_id)) {
            return (int)$rs->kingdom_id === (int)$kingdom_id;
        }
        return false;
    }

    // Returns true if $mundane_id may see an item given its officer/locals flags.
    // Both gates compose: each set flag must independently pass (admins always pass).
    public static function CanSee($mundane_id, $kingdom_id, $park_id, $is_officer_only, $is_locals_only = 0)
    {
        if ($is_officer_only && !self::IsOfficer($mundane_id, $kingdom_id, $park_id)) {
            return false;
        }
        if ($is_locals_only  && !self::IsLocal($mundane_id, $kingdom_id, $park_id)) {
            return false;
        }
        return true;
    }

    private function normalizeDates($start, $end, $allDay)
    {
        $start = trim((string)$start);
        $end   = trim((string)$end);
        if (!$start) {
            return [null, null];
        }
        if (!$end) {
            $end = $start;
        }

        if ($allDay) {
            // Accept either 'Y-m-d' or 'Y-m-d H:i:s'; keep just the date and pin times.
            $s = substr($start, 0, 10);
            $e = substr($end, 0, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $e)) {
                return [null, null];
            }
            if ($e < $s) {
                $e = $s;
            }
            return [$s . ' 00:00:00', $e . ' 23:59:59'];
        }

        // Timed: accept 'Y-m-d\TH:i' or 'Y-m-d H:i' or 'Y-m-d H:i:s'.
        $start = str_replace('T', ' ', $start);
        $end   = str_replace('T', ' ', $end);
        if (strlen($start) === 16) {
            $start .= ':00';
        }
        if (strlen($end)   === 16) {
            $end   .= ':00';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $start)) {
            return [null, null];
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $end)) {
            return [null, null];
        }
        if ($end < $start) {
            $end = $start;
        }
        return [$start, $end];
    }
}
