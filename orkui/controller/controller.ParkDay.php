<?php

class Controller_ParkDay extends Controller
{
    /** One park day as a calendar file, for "Add to calendar" links. Public, like the park page. */
    public function ics($parkDayId = null)
    {
        $this->load_model('ParkDay');
        $ics = $this->ParkDay->ics((int) preg_replace('/[^0-9]/', '', (string) $parkDayId));
        if ($ics === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo "This park day is no longer listed.\n";
            exit;
        }
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="park-day.ics"');
        header('Cache-Control: no-cache, must-revalidate');
        echo $ics;
        exit;
    }
}
