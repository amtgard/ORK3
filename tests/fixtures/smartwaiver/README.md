# SmartWaiver v4 fixtures

Built from the SmartWaiver v4 API docs (docs.txt snapshot). Line numbers refer to that snapshot.

| File | Source | Changes |
|---|---|---|
| `templates.json` | `GET v4/templates` example 200, L4872-4895 | none |
| `settings.json` | `GET v4/settings` fields, L5700-5725 (docs show only a 401 example) | invented 200 body from the field list; `rollingExpiration` `"365D"` placed under `settings.console` (the field list does not make the nesting explicit, so the provider also accepts it at `settings.rollingExpiration`) |
| `prefill.json` | `POST v4/templates/{id}/prefill` example 200, L3354-3366 | `expiration` 86400 |
| `waivers-list.json` | `GET v4/waivers` example 200, L5935-5985; fields L6246-6270 | `externalId` and `prefillId` added to the first item; second item added (newer, unverified, expired) to test "newest match" |
| `waiver.json` | `GET v4/waivers/{id}` example 200, L6302-6400 | adult participant, `verified: true`, `expirationDate` `2018-01-24`, `externalId` added |
| `waiver-minor.json` | as above | `participants[0].isMinor` and `minorExpired` true, guardian kept |
| `error-404.json` | example 404, L6460 | none |
| `error-400.json` | example 400 | none |
| `error-429.json` | docs describe a normal JSON body plus a `Retry-After` header (L171-173) but give no example | invented body; tests supply `Retry-After: 17` |
| `webhook-form.txt` | webhook payload fields `unique_id`, `event` (L7939) | form-encoded sample with an extra `credential` |
| `webhook.json` | same | JSON sample |
