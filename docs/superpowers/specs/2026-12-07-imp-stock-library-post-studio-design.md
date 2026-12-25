# IMP — Integrated Marketing Platform: Stock Library + Post Studio (proof of concept)

Status: design, awaiting approval · Branch: `feature/marketing-platform` (cut from master)

## Intent

IMP is a new ORK module for marketing at the Amtgard, kingdom and park level. Long-term it will hold a social media planner, a copy/media generator, brand guidelines, a media kit library, downloadable resources and platform integrations (Zapier, direct posting). This proof of concept builds the first two pieces:

1. **A stock photo library** where every photo is properly released at upload time.
2. **A post studio** that turns a library photo into ready-to-post images: platform sizes, one-click looks, and branded frames (lower-third title, photo credit, heraldry badge), like the two Valkyrie Tournament examples the user supplied.

**Success:** a social media officer at any level can go from "I need a post" to a downloaded, correctly credited, on-brand image in about a minute, from a phone or a desktop.

## Goals

- A library that can be searched and tagged, scoped to Amtgard / kingdom / park, with use flowing down the hierarchy and sharing up through approval.
- A release record on every photo (the Amtgard Media Release, credit required or not) that the rest of the platform reads.
- A takedown path that pulls a photo from use quickly.
- A studio with on-image editing that exports platform-sized images entirely in the browser.
- IMP access that officers can grant to the actual social media volunteer.

## Non-goals (this PoC)

Scheduling or a post planner; direct posting or Zapier; caption copy generation; brand guidelines or media kits; video; public or player browsing of the library; uploads by ordinary players (planned later; the design must not block it); usage analytics.

## Anti-goals (failure even if it "works")

- A photo showing a minor, or a person who did not consent, stays in circulation after someone flags it.
- A credit-required photo leaves the studio without its credit.
- A photo becomes usable by anyone other than Amtgard and its recognized groups, including forks or other installations of the ORK.
- The studio is slower or clumsier than making the same post in Canva.
- IMP overrides a group's own colors or heraldry with its own branding.
- Studio chrome that looks medieval. The ORK screens follow `DESIGN.md`; only the generated *images* get display type and color.

## Constraints

- PHP/MySQL ORK layering: SQL only in `system/lib/ork3/class.Imp*.php`; `orkui/model` is the only membrane; controllers `Controller_Imp` (pages) + `Controller_ImpAjax` (JSON actions); templates in `revised-frontend` only (never `template/default`).
- UI follows `DESIGN.md` ("The Ledger Under Your Banner"): `--ork-*` tokens, light and dark verified, usable at phone width (44px targets, ≥12px text), `data-tip` tooltips, no native `alert`/`confirm`/`prompt`, DataTables for tabular queues, Flatpickr for any dates, FontAwesome 7.
- The high-res masters/renditions pipeline (PR #488) is **not on master**; IMP carries its own upload processing (below) and does not depend on that branch.
- The CMS ("OGRE") media library is **not on master**; IMP has its own storage.
- New migration(s) in `db-migrations/`, classified in `tools/ork-db/manifests/migration-classification.json5`.

## Approaches considered (decided: A)

- **A. Browser-rendered (chosen).** The studio draws on a `<canvas>`; download = exactly what is on screen; "all sizes" zips client-side. Server stores library, records, tags, queues. *Why:* the on-image editing studio the user picked needs instant feedback; no server load. *Trade-off accepted:* the credit-required lock is enforced client-side; bypassing it takes developer tools, which is out of reach for ordinary users (the project triages by what a user can do from the UI). Filters are implemented as our own pixel operations, not `ctx.filter` (uneven Safari support), so output is identical across browsers.
- **B. Server-rendered (GD).** The credit line can't be bypassed, but every edit is a round trip, text layout is crude, and it puts load on the server. Rejected: it defeats the speed goal.
- **C. Hybrid (browser preview, server final render).** The credit line can't be bypassed, but every template is implemented twice and the two drift apart. Kept as the upgrade path if the credit line ever has to be legally enforced; it needs no UI changes.

**Studio layout:** of three layout concepts reviewed (guided step flow, single editing studio, start-from-event), the user picked the **single editing studio**. Start-from-event is folded in as an optional entry (below).

## Decided design

### Scopes and visibility (user-decided)

A photo has an **owner scope**: Amtgard (no kingdom or park), a kingdom (principalities count as kingdoms), or a park.

- **Down is automatic.** An owner scope and every scope beneath it can use the photo, with no approval. Amtgard photos reach every kingdom and park; kingdom photos reach that kingdom's parks.
  - *Builder's call, flagged:* a principality and its parks also see the parent kingdom's photos, following `parent_kingdom_id`.
- **Up needs approval at every rung (user-decided).** Sharing climbs one rung at a time: park → its kingdom (or principality) → a principality's parent kingdom → Amtgard-wide. Each rung is approved by the IMP managers of the scope it is entering; ORK admins approve Amtgard-wide.
  - *My call:* the uploader, or an IMP manager of the photo's current highest scope, can request the next rung. A park photo reaches Amtgard only after its kingdom has accepted it, which keeps every rung's review meaningful.
  - While a request is pending, the photo stays usable at every scope it has already reached. A rejection carries a reason the uploader can see, and it can be re-requested.
  - Once approved, the photo is visible from the new scope downward. The original owner scope stays on record and keeps edit and takedown rights alongside the higher scope's managers.

### Access (decided: officers grant access)

- **IMP managers** of a scope are that scope's officers (existing `HasAuthority` edit on the park/kingdom); for Amtgard, ORK admins. Managers grant and revoke IMP access, work their scope's share and takedown queues, and edit or remove any photo owned by their scope.
- **IMP members** are players a manager has added to a scope's member list (new grant table: scope, player, granted by, when). Members (and managers) can browse the library visible to that scope, upload to that scope, use the studio, request share-up, and edit their own uploads' tags and title.
- A person with access to several scopes picks the working scope in the IMP header; the scope drives visibility, the default badge and the default colors.
- The model must allow a future "any player may upload" role without schema change (for example, a role column on the grant).

### Upload and release (user-decided)

The upload form is one page with the photo preview on top and the release section below it. It cannot be submitted until the release section is complete.

- **No-minors rule.** A plain, unmissable statement at the top of the form: *Photos may never show anyone under 18.* It also appears in the library header and in the takedown form.
- **Photographer.**
  - "I took this photo": the credit is prefilled from the uploader's persona and is editable (for example, to their social handle).
  - "Someone else took it": the uploader must enter the photographer's name, social handle or similar (required) and must tick that they have the photographer's permission.
- **Release (user-decided): the Amtgard Media Release** replaces CC0/CC BY. Its draft text is at `docs/legal/amtgard-media-release-v1.md` and **must pass legal review before production**.
  - It grants Amtgard International and its Affiliates (kingdoms, principalities, parks, sanctioned events and their organizers, Amtgard-wide bodies, and their official channels and acting officers and volunteers) a non-exclusive, perpetual, royalty-free right to use, edit and overlay the photo to promote Amtgard. **It grants no one else anything**, including forks or other installations of the ORK. This closes the fork gap that public licenses like CC0/CC BY can't.
  - The uploader chooses **Credit required** or **Credit not required**. That choice drives the studio's credit lock exactly as CC BY/CC0 did before.
  - The release version and credit choice are **locked after upload**. A mistake is fixed by removing the photo and re-uploading it.
  - The release is readable at a public `Imp/release` page, so a photographer can read it before agreeing.
- **Attestations**, all required checkboxes:
  - I have permission from the photographer (or I am the photographer).
  - Every identifiable person in this photo agreed to its use.
  - No one in this photo is under 18.
  - I grant the Amtgard Media Release for this photo, with the credit choice selected above.
- **Audit record** (my call): the uploader, the timestamp, the **release version** (`amr-1.0`) and the credit choice, so later wording changes don't rewrite history.
- **Metadata:**
  - title (required, short)
  - tags (free text; the form suggests tags already in use; normalized to lowercase and trimmed)
  - optional description
  - **focal point**: the uploader taps the subject; studio crops start centered on it (my call; this keeps the "centered on the subject" promise without face detection).

**Processing (server, GD):**
- Accept JPEG, PNG or WebP up to **5 MB** (user-decided). Anything larger is **downsized automatically in the browser** before upload (to a long edge of at most 4000px, stepping JPEG quality down and then shrinking until it fits), with a note to the uploader. The server enforces the same 5 MB ceiling on the upload and on every stored file.
- Apply EXIF orientation, then **re-encode**, which strips all EXIF data including GPS.
- Store a master downscaled to a long edge of ≤4000px (JPEG q90) plus two WebP renditions: `thumb` (~400px, for the grid) and `display` (~1600px, for the studio working image).
- The studio loads the master only for the final export.

**Storage and serving:** files live under an IMP assets directory with unguessable names and are **served through an access-checked controller endpoint**, so hidden or removed photos are actually unreachable. The directory must not be directly web-reachable (the builder picks the mechanism, for example an nginx deny rule or a directory outside the served tree).

### Tags and search

**Vocabulary.** One global tag vocabulary: a tag table plus a photo–tag join table.
- *My call:* tags are stored lowercase and trimmed, with inner spaces turned into hyphens (`ditch battle` becomes `ditch-battle`), so near-duplicates collapse on entry.

**Tag input (user-decided)** is used on upload and on photo edit:
- As the user types, a dropdown lists matching existing tags.
- If nothing matches exactly, the last option is **Create "…"**.
- **Enter** adds the highlighted tag, or creates the typed one, as a removable chip. The input then clears and keeps focus, so the user can keep typing the next tag.
- Backspace on an empty input removes the last chip.
- Built on the project's custom `kn-ac-results` dropdown pattern (never jQuery UI). Fully keyboard-operable.
- The same input, without the create option, is the tag filter in library search.

**Tag management in ORK Admin (user-decided).** ORK admins only. A DataTables list of every tag with its photo count, supporting:
- **rename**, which merges automatically if the new name already exists;
- **delete**, singly or in bulk; this removes the tag from its photos and never deletes the photos;
- **merge**: select several tags, pick or type the surviving tag, and every photo ends up tagged once with the survivor;
- a filter for **unused** tags (0 photos), for bulk cleanup.

Every tag admin action is logged.

**Starting set (user-decided: 50 tags, seeded by the migration):**

| Group | Tags |
|---|---|
| Fighting | `swordfighting`, `spellball`, `archery`, `shield`, `polearm`, `florentine`, `single-combat`, `melee`, `ditch-battle`, `battlegame`, `class-battle`, `quest`, `tournament`, `flag-capture` |
| Classes | `warrior`, `barbarian`, `monk`, `scout`, `assassin`, `paladin`, `anti-paladin`, `druid`, `healer`, `wizard`, `bard`, `monster`, `reeve` |
| Arts & sciences | `arts-and-sciences`, `garb`, `armor`, `weapon-making`, `sewing`, `leatherwork`, `crafting`, `performance`, `music`, `heraldry` |
| Ceremony & society | `court`, `awards`, `knighting`, `coronation`, `midreign`, `feast` |
| Gatherings & shots | `park-day`, `camping`, `newcomers`, `demo`, `group-photo`, `action-shot`, `portrait` |

**Search.**
- The library grid shows thumbnails, newest first, paginated.
- One search box matches title, tags, description and photographer credit.
- Filters: tags; license; owner level (Amtgard / kingdom / park); "uploaded by me".
- Results are always limited to what the working scope can see.

### Takedowns

Reports can only come from inside the ORK (user-decided). There is no public or outside reporting path: someone who sees a posted photo elsewhere goes to an officer, and that officer, being an IMP manager, takes the photo down directly.

- **Managers take down directly.** Every IMP manager who can see a photo has a **Take down** action on it. It asks for a reason (from the list below) and a note, then sets the photo to `removed` at once. *My call:* this applies to managers at any scope where the photo is visible, so an officer doesn't have to track down the owner scope first. Every direct takedown is logged with who did it, when, and why, and the owner scope's managers can see it.
- **Members request.** IMP members (non-managers) file a takedown request from the photo's detail view.
- **Reasons:** a pictured person didn't consent · the photographer didn't permit this · a minor appears · inappropriate · other (details required).
- **What a request does to the photo:** "didn't consent", "photographer" and "minor" requests hide the photo **immediately and everywhere** (status `hidden`) until a manager reviews it. Other reasons leave it visible while the request waits.
- **Who reviews requests:** the owner scope's managers, plus managers of any scope the photo has been shared up to; ORK admins can act on every queue.
- **Outcomes:**
  - **Reinstate**: the photo becomes `active` again.
  - **Remove**: the photo becomes `removed`, its files are deleted, and the metadata row and audit record are kept.
  - The requester can see the outcome.
- Downloads already made can't be recalled. Removal only stops the photo being offered for new posts.

### Post studio (single editing studio, Browser-rendered)

**Layout:**
- Desktop: a library filmstrip/search strip at the edge, the large canvas in the center, and a compact toolbar for size, look, frame and font, with the download buttons.
- Phone: the canvas fills the width and the toolbar becomes a bottom sheet.
- Editing happens **on the canvas**, with no side settings panel: tap the banner to type the title, drag the photo to pan, and pinch or scroll to zoom.

**Sizes, each with its own crop and all starting from the focal point:**

| Size | Pixels |
|---|---|
| Instagram square | 1080×1080 |
| Instagram portrait | 1080×1350 |
| Story/Reel | 1080×1920 |
| Facebook/X link landscape | 1200×630 |

**Looks:**
- None, Sepia, Black & White, and Tint (swatch plus strength).
- Brightness and contrast sliders.
- All are pixel operations, so the preview and the export match.

**Frames** (three templates plus none, modeled on the user's examples):
1. Full-width lower-third banner, with the badge on the left breaking out above the banner.
2. Lower-third banner with title and credit on the left; the badge on the right is a larger crest breaking out above the banner's top edge.
3. Corner watermark only: badge plus credit, no banner.
4. **None**: no frame.

**Frame options:**
- Badge: on/off and left/right flip.
- **Badge source:** the working scope's heraldry (kingdom or park); Amtgard scope uses `assets/images/clippy_large.png` (the phoenix).
- Banner color (user-decided): every banner **starts navy**. The user can switch it to any **solid** color, or to a **two-stop gradient** (two colors plus a direction), with a color picker. Nothing comes from kingdom settings in this release. A later **brand guidelines** tool will let each group save default palettes that the studio offers first; the banner-color control should be built so a saved palette can feed it.

**Fonts:** a short curated list drawn from the font files ORK already ships in `orkui/template/revised-frontend/style/fonts/` (a clean sans plus 3–4 display faces, such as Cinzel, Grenze Gotisch, IM Fell English and Pirata One). Only faces whose licenses allow embedding in images go in. They load with the `FontFace` API before drawing.

**Credit line:**
- Prefilled as `Photo: {credit}`.
- On **credit-required** photos it is always drawn and can't be turned off, only restyled within the frame.
  - In frame "None" it falls back to a small corner line.
- On **credit-not-required** photos it is an on/off toggle.

**Download:**
- **Download** exports the current size as JPEG q92.
- **Download all sizes** zips the four sizes in the browser (zip library pinned, builder's choice).
- On phones that support Web Share with files, a **Share** button opens the system share sheet, so a phone user can post straight to Instagram or Facebook.
- Each download offers a copyable caption attribution, for example `Photo: @JennaPhotos`.

**Start from an event (optional entry):** "Make a post for…" lists upcoming events of the working scope. Choosing one prefills the title with the event name and date. Everything else is the same studio.

No studio state is saved server-side in the PoC. A refresh starts over; the browser may keep the last session locally (builder's choice).

### Entry points

- An **IMP / Marketing** link on the revised-frontend Kingdom and Park profiles, visible to that scope's IMP members and managers.
- An ORK Admin entry for the Amtgard scope, the Amtgard share queue, and Tag management.
- Pages: Library (default), Upload, Studio, Queues (shares and takedown requests, managers only; DataTables), Access (managers).

## Production readiness (user-decided: treat as a real module)

IMP will ship to production, so the PoC is built to production standards:

- **On/off switch.** IMP is off by default. ORK admins turn it on for Amtgard scope; each kingdom's managers (or admins) turn it on for their kingdom and its parks. This uses an `ork_configuration` flag read as `(int)Value===1`. When IMP is off for a scope, its entry points are hidden and its routes refuse access.
- **Deploy order.** The migration deploys before the code. The new storage directory and its "not directly web-reachable" protection are part of the deploy steps, including the nginx config for staging and production.
- **Audit.** Uploads with attestations, share approvals and rejections, takedowns, and access grants are logged with actor and time, through the existing dangeraudit where it fits.
- **Docs.** An in-app docs page for officers covering releases, licenses, the no-minors rule, sharing, takedowns and the studio. The admin guide covers the Amtgard queue. A What's New entry goes in at release.
- **Credit enforcement stays browser-side (approach A).** This is a known, accepted limit for the first release. The server-rendered export (approach C) is the documented upgrade if attribution ever has to be enforced beyond what the UI allows.
- **Tests.** PHPUnit covers visibility across every rung (including principalities), permissions, attestation validation and status transitions. E2E specs cover upload → each share rung → studio export → takedown request hide → direct takedown.

## Open-source boundary (user-decided)

The ORK is Apache-2.0 open source; the stock library is not. Photo files live in gitignored storage, and their rows are installation data, never seeds. The repo's `NOTICE` and the in-app guide state that library content isn't covered by the code's license and gives forks no rights.

## Left to the builder

Exact schema and column names; route naming (routes collapse past the 3rd segment, so encode scope as one segment or split it in the controller); how files are served and protected; the zip library and its pin; how text is laid out on the canvas (wrapping and auto-shrink of long titles); exact rendition sizes and qualities; empty, loading and error states following `DESIGN.md`; PHPUnit coverage of visibility, permissions and attestation validation, plus e2e specs for upload → share approval → studio export → takedown hide.

**What's left for the builder to settle:**
- Which curated fonts have licenses that permit embedding them in images.
- Whether IMP needs its own dark-mode overrides beyond the `--ork-*` tokens.
