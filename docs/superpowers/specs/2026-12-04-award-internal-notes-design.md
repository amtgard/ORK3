# Court comment fields and Officer Only note on award details — short design (approved 2026-12-04)

**Intent.** An officer lost award reasons by (most likely) typing them into Internal Notes. Make public and private text
obviously different, and make the private note findable from the player's profile.

**Goals**
- Add Award / Add Title modal: Public Comment first, Internal Notes second.
- Public text boxes (add modal, expanded court rows incl. JS-built rows, Grant modal Reason/Citation, Record Court
  citation boxes incl. walk-on): faint green background, megaphone icon bottom right.
- Internal Notes boxes (add modal, expanded rows): faint yellow background, eye-slash icon bottom right.
- Icons sit clear of the resize handle, never block clicks, text does not run under them. Light and dark mode.
- (i) award details popup: "Officer Only" section with the court line's internal note, only when the award came from a
  completed court and has a note.

- The popup heads it "Internal Notes from Court Plan"; the box shows "{court name in bold} - M/D/YYYY", then the note.

**Added at code review.** The recipient never gets the note, even when they manage the court. A note that is a Monarchy
Only recommendation's reason also requires the viewer to be able to see that recommendation.

**Non-goals.** Publishing internal notes anywhere; changing what finalize writes; the other data-loss paths found during
triage (Grant before autosave, undo-stage clearing the comment); backfill or migration.

**Constraints.** Who sees the note = whoever passes `Court::canManage(viewer, kingdom_id, park_id)` for the conferring
court (the planner's own gate). Server omits the field for everyone else, anonymous included. SQL stays in
`system/lib/ork3/`. `default.theme` pages (planner, Recs Manager) do not load `revised.css`.

**Approaches.** (a) Reuse the planner permission — picked: no one new sees notes. (b) Any officer of the recipient's park
or kingdom — rejected: widens the audience of text written for the court's own managers.
