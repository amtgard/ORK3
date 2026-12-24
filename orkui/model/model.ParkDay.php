<?php

class Model_ParkDay extends Model
{
    public function ics(int $parkDayId): ?string
    {
        return Ork3::$Lib->parkdaycalendar->Ics($parkDayId);
    }
}
