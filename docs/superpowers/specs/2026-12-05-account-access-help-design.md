# Account Access Help (in-person QR account recovery) — design

Approved by the user 2026-12-05 (automatic login after save was the one open call; approved by "go ahead").

## Intent
A player who says "I can't get into the ORK anymore" is standing next to an officer. The officer opens
**Update Account** on that player, clicks **Account Helper**, and shows a QR code good for 15 minutes.
The player scans it and, on a tokenized logged-out page, resets their password, optionally changes their
username, and registers an email for future recovery.

## Goals
- Recovery works with no email on file (the usual failure: dead or missing email, so Forgot Password is no help).
- Only officers who could already edit that player and change their password can issue a code.
- Short-lived, single-use, revocable.

## Non-goals / anti-goals
- No new way to take over an account: nothing here grants more power than the existing Update Account password field.
- Does not lift suspensions or penalty-box status.
- No emailing of codes; no remote recovery.

## Approaches considered
1. **Dedicated recovery-token table + public controller (chosen).** Mirrors the SelfReg flow (`ork_selfreg_link`,
   `Controller_SelfReg`, `QR` controller). Single use, revocable, auditable.
2. Reuse `ork_selfreg_link`. Rejected: mixes "create an account at a park" with "take over an existing account".
3. Stateless signed link. Rejected: cannot be made single-use or cancelled when a newer code is issued.

## Design
- **Button:** "Account Helper" (QR icon), bottom-left of the Update Account modal footer, in the slot
  Move Player uses (both can show; stack/space accordingly). Shown only when `$canEditAdmin && !$isOwnProfile`,
  the player is not a Legend, and the player is not an ORK admin unless the viewer is one. Server enforces the same rules.
- **Code issue:** domain method on `Player` (or a new small class) creates a 48-hex token, stores only its hash,
  `expires_at = now + 15 min`, `created_by`, `mundane_id`. Issuing a new code for a player invalidates any open
  one. QR rendered server-side via `system/lib/phpqrcode` (no CDN). Modal shows QR, a countdown, and a Regenerate action.
- **Recovery page** (`Recovery/index/{token}`, logged-out OK; a logged-in visitor still sees it):
  - Top line: "This recovery tool is tied to {Persona} ({Real Name}). If that isn't you, please tell the officer that gave you this code."
  - New password + confirm (required, 8+ chars).
  - Username prefilled with "You can change this"; if changed must be 4+ chars and unused (token-gated availability check, like SelfReg).
  - Email, prefilled when one is on file, with "To help with future account recovery, please provide an email address."
    Saving without a valid email shows: "To complete account recovery, you are required to provide a valid email address."
  - Invalid / expired / used token pages say so and tell the player to ask the officer for a new code.
- **Save:** in one transaction-style domain call: re-validate token, re-check the issuing officer still has authority,
  target still not Legend; set password (same `SaltPassword` scheme, re-salted, as in `UpdatePlayer`), username, email;
  mark token used; delete the player's other sessions; audit-log (issuer, player, IP; never the password).
  Then log the phone in via the normal login path (so suspended/penalty-box players are still refused with the standard message).
- **Layers:** SQL only in `system/lib/ork3/`; controller -> `orkui/model` -> lib. Migration in `db-migrations/` and
  classified in `migration-classification.json5`. Dark mode and mobile checked for the modal button and recovery page.

## Left to the builder
Table/column names, exact CSS, audit-log wiring, copy for error states other than those specified, tests
(integration for issue/redeem/expiry/reuse/authority; JS only if needed).
