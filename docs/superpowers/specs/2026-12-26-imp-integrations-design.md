# Marketing integrations: connected channels

Status: built on `claude/upbeat-goldberg-ej56uw`, on top of PR 628 (the Marketing suite).

A Planner channel can be connected to Discord, or to Zapier or Make, which reach Facebook Pages,
Instagram and most other sites. Someone on the team then presses **Send** in the post-now kit
instead of copying the post over by hand.

## Rulings this changes

| Earlier ruling | Now |
|---|---|
| "The ORK never posts for you" (PL-M3, the Channels page, the guides) | "The ORK never posts **by itself**". Every delivery is one press of Send by a person. |
| No passwords or tokens, ever (PL-M3) | Still no passwords. A webhook link is stored, encrypted, when an officer connects a channel. |
| Only a person sets Posted (PL-M8) | Discord confirms the message, so a person's Send marks the channel posted, in their name. Zapier and Make confirm only receipt, so a person still taps Mark posted. |
| Nothing runs on a clock (R39) | Unchanged. |

## Rules

- A step by step wizard (`imp-plan-connect.js`) walks officers through Discord, Zapier or Make.
- Officers and marketing leads connect, test and disconnect. Anyone who may mark a channel posted
  may send to it, including the officer's OK where the group asks for one.
- What goes out is the saved item at the version, and with the image, that the sender saw. Anything else
  is refused.
- A photo takedown also tells whoever sent a post that nobody has marked posted yet.
- One connection per channel. Changing the channel's platform or removing it deletes the connection.
- Discord posts ping nobody (`allowed_mentions` is empty).
- The item's title never leaves the ORK, because the Planner says only the team sees it.
- Each send is recorded before the request leaves. No clear answer (a timeout or a 5xx) is
  recorded as `unknown`, and sending again after `sent` or `unknown` takes a second yes.
- The feature is off until `IMP_SECRET_KEY` is set. See `docs/imp-deploy.md`, section 6a.

## What a webhook receives

`POST`, JSON:

```json
{
  "event": "post.send", "version": 1, "test": false, "send_id": 12, "group": "Ambient Forest",
  "channel": {"id": 3, "name": "Park Instagram", "platform": "instagram", "link": "https://www.instagram.com/ambientforest"},
  "post": {"id": 40, "caption": "…", "date": "2027-04-02", "time": "18:00", "time_zone": "America/Chicago"},
  "image": {"url": "https://…/imp-post/….jpg", "alt_text": "…", "width": 1080, "height": 1350, "credit": "Photo: …"}
}
```

`image` is null when the post has none, and `time` is empty when none is set. The image link needs
no login, works for three days, and stops when a photo in it is taken down.

`X-ORK-Signature: t={unix time},v1={hex}`, where the hex is HMAC-SHA256 of `{t}.{body}` with the
signing secret shown once when the channel is connected.

## Not built

- Scheduled sending. It would need a job runner, and a decision to change R39.
- Direct Facebook Page and Instagram posting (needs a Meta app and its review) and Bluesky.
- Posting to Facebook groups: Meta removed that from its API, so groups stay copy and paste.
