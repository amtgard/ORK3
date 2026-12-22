# WaiverForever fixtures

Built from the WaiverForever API docs (`docs.txt` snapshot, fetched 2026-12-21; line numbers refer to it). Every file carries a `_source` key naming its lines and our changes. The docs' examples are placeholders in places (`<tracking_id>`, `"subscription id"`); we replaced those with realistic values. No authenticated call was ever made.

`waiver.json` is a bare Waiver (as the docs example shows); `waiver_enveloped.json` is the same wrapped in `{result,msg,data}` (as the docs schema says). The client accepts both.
