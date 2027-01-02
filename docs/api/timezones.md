# Timezones

Event, schedule, tournament and park-day times are the clock on the wall where
they happen, sent without an offset: `"EventStart": "2027-02-25 12:00:00"` means
noon at the event. That has not changed.

Answers that carry such times also carry `Timezone`, an IANA name such as
`America/Los_Angeles`, or `null` when it is not known. Combine the two to get the
exact moment:

    new DateTime($event['EventStart'], new DateTimeZone($event['Timezone']));

Use the name, not a fixed offset: a place's offset changes with daylight saving.

| Call | Where `Timezone` is |
|---|---|
| `Event/GetEventDetail`, `Event/GetEventDetails` | each of `CalendarEventDetails` |
| `Event/GetUpcomingRsvps` | each of `UpcomingRsvps` |
| `Event/GetKingdomUpcomingEventsWithoutRsvp` | each of `KingdomEvents` |
| `Event/GetActiveEventsAtScope` | each of `Events` |
| `Event/PlayAmtgard`, `Park/PlayAmtgard` | each of `ParkDays` |
| `Park/GetParkDays` | each of `ParkDays` |
| `Park/GetParkShortInfo` | `ParkInfo` and `KingdomInfo` |
| `Park/GetParkDetails` | the answer itself |
| `Kingdom/GetKingdomShortInfo`, `Kingdom/GetKingdomDetails` | `KingdomInfo` |
| `Kingdom/GetKingdoms` | each of `Kingdoms` |
| `Calendar/Next` | each event in `Dates` |
| `SearchService/Event`, `SearchService/CalendarDetail` | each event; it goes with `NextDate` or `EventStart` |
| `Report/TournamentReport`, `Report/EventAttendanceReport`, `Report/AttendanceSummary`, `Report/AttendanceForDate` | each row |

An event without a timezone of its own answers with its park's, then its
kingdom's. So does a park day or a park.

## Saving

The calls that save a kingdom, park, park day or event date accept `Timezone`
too. **Leave it out unless a person chose it.** A timezone that is sent counts as
chosen by hand and no longer follows the address. Send `""` to go back to
automatic. So do not copy `Timezone` from an answer into a save.

## Schedule embed

`EventEmbed/schedule/{event_id}/{detail_id}` adds `timezone` (the IANA name),
`timezone_label` (a short form such as `PT`) and `starts_at`, the event's start
with its offset: `2027-02-25T12:00:00-08:00`.
