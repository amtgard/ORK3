# IMP suite — browser verification record (Task 91)

Run 2026-12-08 (evening, US Eastern; the DB clock was already 2026-12-09 UTC) on `feature/imp-suite` at `dcb6f5b50`, served from the worktree through the host proxy at `http://127.0.0.1:19082/orkui/`. I confirmed the proxy served the worktree: `Imp/release` gave 200, and the md5 of `imp-core.js` through the proxy matched the worktree's file.

**Accounts.** Only dedicated local test accounts were used, never `heraldsbridge` or `admin`. Each ran in its own headless Chromium context through Playwright, apart from the user's Chrome. The record names roles, not accounts; the run's own report keeps the account names.

| Role in the run | Why it has the role |
|---|---|
| Manager ("the park officer") | an officer of park 1136 Frostvein, kingdom 8 |
| Member ("the plain player") | a plain player of park 1136, given IMP membership of `p1136` for the run |
| Kingdom manager ("the kingdom officer"), used for the switcher, for reinstating and for the kingdom brand | a kingdom 8 officer |

**Setup.** Marketing was turned on for kingdom 8 for the run. I uploaded fixture photos through the upload form: a drawn JPEG with no people, credit required, credited to the uploader's persona (written `Photo: {persona}` below). I added one Instagram channel and one draft social item due in two days. Photo 17 was not touched. All of it was removed afterwards (see "Clean-up").

**Re-run (fix round 1).** Rows 3.2b, 3.4d, 3.5c, 4.8, 5.2, 5.3 and 5.4 were run again on 2026-12-08 (about 20:00 Eastern) on the same production code (HEAD `3fd59dc5b`, which adds only this record and `imp.spec.ts` to `dcb6f5b50`), with the fixtures they need built through the UI on the disposable dev DB by the same three roles:
- Marketing turned on for kingdom 8 by the kingdom officer, from Team & approvals (the on/off switch and its inline confirmation).
- A kingdom brand at `k8`, made by the kingdom officer in the Brand editor's getting-started steps: Purple `#5e2d79` (Primary) and Gold (Secondary), title font Cinzel, and an uploaded mark "VER91 k8 shield" (Add a mark, with the attestation). A different park brand at `p1136`, made the same way by the park officer: Green `#1e6b3a` and Silver, title font EB Garamond, mark "VER91 p1136 shield". Park 555 Hellig Brann was left without a brand: it has ORK heraldry and no brand of its own. Its heraldry file was copied into the worktree's gitignored `assets/heraldry/park` for the run, because the proxy serves the worktree's assets and they hold no heraldry. Park 1025 has neither.
- Two fixture photos through the upload form: a drawn JPEG with no people, "Someone else took it", credit "Test Photographer", credit required. One at `p1136` (the park officer's) and one at `k8` (the kingdom officer's, so the kingdom officer's studio at `p1025`, `p555` and `k8` had a photo).
- A Print Studio design at `p1136` (Recruit for my park) that uses the `p1136` photo, saved with Save.
- Press Use allowed on the `p1136` photo by its uploader, then Add to press kit as Public, both from the Photo Library panel.
- The About one-liner written in the `p1136` Brand editor; the media contact added (and so confirmed) on the Press Kit page; a public press release written and published in the press editor. The press page then went live with the brand page still off.

**Method.** Scripted browser walks:
- Step 2: every page × role × theme × viewport. Measured in the page:
  - `scrollWidth` against `innerWidth`;
  - the height of every visible control in `.imp-root`;
  - the computed font size of every text node;
  - `[title]` inside `.imp-root`;
  - computed colors in light and dark.
- Steps 3–6: flows driven as a user would. Clicks were real; the share sheet and QR scans were not available headless.
- PDFs: their page and trim boxes were parsed. They were rendered with macOS `sips`, which uses the same PDF engine as Preview, and checked by eye.

Theme was set through `localStorage.ork_theme`, which is how the site's toggle stores it. `html[data-theme]` was confirmed on every load.

**Ruling: the 44px rule is judged at 390px only — the house rule is "phone width: 44px touch targets", and desktop buttons are the shared 36px `.imp-btn`. Cost if wrong: about 70 desktop controls on 15 pages would need a taller desktop size.** I measured and listed the desktop counts anyway (see the Step 2 table).

## Step 1 — proxy

| # | Check | Result | Viewport | Theme | Note |
|---|---|---|---|---|---|
| 1.1 | `Imp/release` through the proxy | Pass | — | — | 200; `imp-core.js` md5 matches the worktree file |
| 1.2 | Test accounts sign in | Pass | — | — | all three accounts redirect to their profile |

## Step 2 — every gated page, member and manager

Each row covers four checks, in light and dark:
- no sideways scroll;
- no text under 12px;
- no `title` inside `.imp-root`;
- card, chip, badge and status-pill colors differ between the themes.

A dash in the "<44px" columns means no control was under 44px. Pages a member is refused are marked "refused (manager-only)". The member link check below confirms that a member is never offered a link to one.

| Page | Member 390 | Manager 390 | Member desktop | Manager desktop | <44px at 390 | <44px desktop (informational) |
|---|---|---|---|---|---|---|
| `Imp/home` | Pass | Pass | Pass | Pass | — | 2 (Help button, `imp-btn`) |
| `Imp/index` | Pass | Pass | Pass | Pass | — | — |
| `Imp/upload` | **Fail** | **Fail** | Pass | Pass | "Read the release" link, 18px tall (D1) | 3 |
| `Imp/studio` | Pass | Pass | Pass | Pass | — | 5 |
| `Imp/queues` | refused (manager-only) | Pass | refused | Pass | — | 2 |
| `Imp/access` | refused (manager-only) | Pass | refused | Pass | — | 5 |
| `ImpBrand/index` | Pass | Pass | Pass | Pass | — | 4 |
| `ImpPrint/index` | Pass | Pass | Pass | Pass | — | 2 |
| `ImpPrint/designs` | Pass | Pass | Pass | Pass | — | 2 |
| `ImpPress/index` | Pass | Pass | Pass | Pass | — | 7–8 |
| `ImpPress/edit` (`&new=factsheet`) | Pass | Pass | Pass | Pass | — | 6 |
| `ImpPlan/index` month | Pass | **Fail** | Pass | Pass | manager: "Up next" title link 19px (D2) | 54–55 (day "Add" buttons, chips) |
| `ImpPlan/index` week | Pass | **Fail** | Pass | Pass | manager: "Up next" title link 19px (D2) | 17–18 |
| `ImpPlan/index` list | **Fail** | **Fail** | Pass | Pass | item title link in the list 20px; manager also "Up next" 19px (D2) | 17–18 |
| `ImpPlan/item` (`&id=`) | Pass | Pass | Pass | Pass | — | 2 |
| `ImpPlan/campaigns` | Pass | Pass | Pass | Pass | — | 4 |
| `ImpPlan/channels` | refused (manager-only) | Pass | refused | Pass | — | 11 |
| `ImpPlan/mine` | Pass | Pass | Pass | Pass | — | 3 |

| # | Check | Result | Viewport | Theme | Note |
|---|---|---|---|---|---|
| 2.1 | Sideways scroll, every page and role | Pass | 390 + desktop | both | `scrollWidth` never above `innerWidth` (72 page loads × 2 themes) |
| 2.2 | Text under 12px | Pass | 390 + desktop | both | none found in `.imp-root` |
| 2.3 | `title` inside `.imp-root` | Pass | 390 + desktop | both | none found |
| 2.4 | Theme colors differ | Pass | 390 | both | I compared every element in `.imp-root` that paints a background or has text. Only these are the same in both themes: the navy header band with its white text, white labels on primary buttons, and brand swatches. All three are intended. Muted `dataTables_info` text (`#718096`) is also the same in both themes and reads on both. Cards (`#fff` → `#2d3748`), pills and badges (`#e2e8f0` → `#4a5568`) and status pills all change |
| 2.5 | A member is never offered a refusal | Pass | 390 + desktop | light | I fetched every `Route=Imp*` link the member sees on every page (20 distinct, nav, sub-nav and quick actions included) with the member's cookies: none landed on the refusal page. The Channels, Approvals and Team items are absent for the member |
| 2.6 | Image Studio with `&plan=`: export row | Pass | 390 | light | The row holds Attach to plan, Download and More. It is 94px tall with 44px buttons, so two rows. It has one primary button (Attach to plan) |
| 2.7 | Image Studio More list by keyboard | Pass | 390 | light | Enter opens it (`aria-expanded=true`, list visible); Escape closes it |
| 2.8 | Press Kit checklist seen by a member | Pass | 390 | light | 5 lines. The 2 "An officer needs to: …" lines carry no link. Both member links open pages, not refusals |

## Step 3 — success paths at 390px

| # | Check | Result | Viewport | Theme | Note |
|---|---|---|---|---|---|
| 3.1 | Park page Marketing button → home with this week | Pass | 390 | light | The park page link goes to `Imp/home/p1136`. The due item's row is in This week with **Make the image** (one tap) |
| 3.2a | Unbranded scope looks as before | Pass | 390 | light | Kingdom 8 and park 1136 have no brand row. The studio starts on fill `#14285a`, font `open-sans` and the server badge chain. The brand row is hidden |
| 3.2b | Branded scope's first render uses its brand, with no clicks | Pass | 390 | light | Image Studio (`&photo=`) and Print Studio (Recruit for my park), read from the controls and the drawn canvas. **`p1136`, its own brand:** the banner color swatch is `#1e6b3a`, the font reads "EB Garamond", the reset reads "Back to brand color", and the canvas band is `#1e6b3a`. The studio loads mark file 2 (the park's shield). The print doc starts on fill `#1e6b3a`, title font `eb-garamond` and badge mark 2. The kingdom's purple, Cinzel and shield never appear, so the kingdom brand does not override the park's own. **`p1025`, nothing of its own:** it inherits the kingdom: `#5e2d79`, "Cinzel", mark file 1, and the same in Print Studio. **`p555`, ORK heraldry but no brand:** the colors and font come from the kingdom (`#5e2d79`, Cinzel), but both studios load the park's own heraldry (`heraldry/park/00555.jpg`, badge `orkh-p555`), not the kingdom's shield, so park heraldry is not overridden. **`k8`:** `#5e2d79`, Cinzel, mark file 1 |
| 3.3a | Make the image → chip → Attach → Back to the plan → image on the item | Pass | 390 | light | The chip read "Making the image for: VER91 Thursday post · Fri 11 Dec". Then "Attached to VER91 Thursday post. Back to the plan". The item shows the thumbnail |
| 3.3b | Home **Post now** → kit → **Mark posted** | Pass | 390 | light | A Ready item due today shows **Post now**, which opens the kit. Kit buttons: "Share image" and "Download". Mark posted set the item to `posted`. It took 0.9 s from the kit, automated |
| 3.3c | **Share image** opens the share sheet on its first tap | Not run | — | — | Needs a real phone; headless Chromium has no share sheet |
| 3.4a | Credit on the plan item's caption | Pass | 390 | light | Caption: "Come fight with us. / Photo: {persona}" |
| 3.4b | Credit on the Image Studio export | Pass | 390 | light | The attached image's recorded text-on-image lists "Photo: {persona}". Credit fit is also covered by the `imp-core` node suites |
| 3.4c | Credit on the Print Studio PDF | Pass | desktop | light | Rendered the quarter-letter 4-up PDF: "Photo: {persona}" is in all four cells (also row 6.3) |
| 3.4d | Credit beside the Press Kit download | Pass | 390 | light | Signed out on `ImpPress/kit/p1136`: the press photo's download block reads "Photo: Test Photographer" directly before its Download button, in the same block. "With credit on the image" and "Copy credit" are offered too. The web-size file downloads signed out (200, `image/jpeg`) |
| 3.5a | Take the fixture photo down | Pass | 390 | light | The member reported it (no consent). The photo went `hidden`. Library or studio picker search for it went 1 → 0. Studio `&photo=` says "This photo is no longer available." A plan attach naming it is refused: "A photo in this image is no longer available. Make a new image." The Ready item was reset to Draft, as designed |
| 3.5b | Reinstate it | Pass | 390 | light | The kingdom manager reinstated it; the photo is `active` and search finds it again |
| 3.5c | Design reopens without it; press photo gone from the public page; both return on reinstate | Pass | 390 | light | The park officer added the plain player through Team & approvals. The plain player used Report → "A person in it didn't agree to its use" in the library panel and was told "… is hidden everywhere until an officer reviews your report". The photo went `hidden`. Reopened from Print Studio → Designs, the saved design opens with no photo and says "1 photo was taken down and removed from this design." Signed out, the press page has no press photo and `ImpPress/photo/1.web` gives 404. The kingdom officer reinstated it from the approvals queue (`Imp/queues/k8`: Reinstate, a note, "Reinstate the photo"). The design reopens with the photo again, and the press photo and its file (200) are back |

## Step 4 — shell behaviour

| # | Check | Result | Viewport | Theme | Note |
|---|---|---|---|---|---|
| 4.1 | Leave bar, dirty Image Studio, nav link | Pass | 390 | light | "Leave Image Studio? Your unsaved post will be lost." Stay keeps the page and hides the bar |
| 4.2 | Leave bar, dirty Print Studio | Pass | 390 | light | "Leave Print Studio? Your unsaved flyer will be lost." |
| 4.3 | Leave bar, dirty plan item | Pass | 390 | light | "Leave Planner? Your unsaved plan item will be lost." |
| 4.4 | Leave bar, dirty press item | Pass | 390 | light | Typed into the fact sheet body; the bar shows and Stay keeps the page |
| 4.5 | Leave bar, dirty brand editor | Pass | 390 | light | "Leave Brand? Your unsaved brand changes will be lost." |
| 4.6 | Leave bar through the "Working for" switcher | Pass | 390 | light | Tested on the kingdom officer's dirty studio (switcher: k8, p1025, p1136). The bar shows and Stay restores the previous option |
| 4.7 | No native dialog ever | Pass | 390 | light | A `dialog` listener ran on every page in Steps 3–6 and fired 0 times |
| 4.8 | Scope switch keeps module and page, drops `&plan=`, `&photo=` and `&event=` | Pass | 390 | light | `Imp/studio/p1136&photo=…&plan=…` → switch to k8 → `Imp/studio/k8`. Round 1: the page opened on `Imp/studio/p1136&event=18446&photo=…`, with event 18446 (a Frostvein event) taken, and switching to k8 landed on `Imp/studio/k8`. `ImpPrint/index/p1136&event=18446` → `ImpPrint/index/k8`. No leave bar on the clean pages, and no native dialog |
| 4.9 | Help opens on the module's guide and reaches the overview | Pass | 390 | light | On a plan item: "How Planner works" → overview "How Marketing works"; Escape closes |
| 4.10 | Spec §9 URLs open what they opened before | Pass | — | — | Through curl as member, manager and signed out. `Imp/index/p` and `&photo=`, upload, studio (`&photo`, `&event`) and release open. Queues and access are refused for the member (officer copy). Tags are ORK-admin only, as before. `Imp/file/{id}.thumb` and `.display` give 200 webp to roles and 404 signed out. Bare `Imp` and `Imp/index` go to `Imp/home/p1136` (an intended change). Every gated page signed out goes to Login |

## Step 5 — public surfaces, signed out

| # | Check | Result | Viewport | Theme | Note |
|---|---|---|---|---|---|
| 5.1 | 404 while off | Pass | 390 | light | `ImpBrand/public/p1136`, `ImpPress/kit/p1136` and `ImpPress/kit/k8` all give 404 |
| 5.2 | Brand page live when on: no nav, no persona, one accent rule; 404 and file 404s when off | Pass | 390 | light | The park officer turned it on with "Share our brand page" in the Brand editor. Signed out: 200 and the group name heading. No IMP nav, scope switcher or Help: only the standard ORK top bar. No persona: neither editor's persona is on the page, and the page data carries no persona field. One accent rule (`.imp-public-rule`): it is empty, in the brand's primary `#1e6b3a`. "Download brand sheet (PDF)" saved a 0.30 MB `%PDF` file, and "Download logos (zip)" a `PK` zip. Turned off in the editor: the page gives 404, and every mark file the page had served (`ImpBrand/file/2.display`, `.thumb`, `.master`) gives 404 signed out |
| 5.3 | A mark file downloads signed out | Pass | 390 | light | While the brand page was on: `ImpBrand/file/2.master` 200 `image/png` (12 KB), `.display` and `.thumb` 200 `image/webp`. All three gave 404 once the switch was off (row 5.2) |
| 5.4 | Press page live with the brand page off, order, downloads, removal line | Pass | 390 | light | Signed out: `ImpBrand/public/p1136` 404 and `ImpPress/kit/p1136` 200. No IMP nav and no persona; one accent rule in `#1e6b3a`. DOM order: header → one-liner → Media contact → News (the published release) → About → Press photos → Logos → footer. "Download brand sheet (PDF)" saved `frostvein-brand-sheet.pdf` (`%PDF`, 0.30 MB) and "Download logos (zip)" saved `frostvein-logos.zip` (`PK`, 1.26 MB), both signed out. The footer reads "Ask for a photo to be removed: see section 9 of the Amtgard Media Release". **Off:** when the kingdom officer turned Marketing off for kingdom 8 in Team & approvals, the page and every file it had served (`ImpPress/photo/1.thumb`, `.web`, `.hires` and `ImpPress/logo/p1136.mark-2.full`, `.orkh-a.full`) went from 200 to 404 |
| 5.5 | Print a Letter flyer and scan its QR with a phone | Not run | — | — | Needs a printer and a phone |

## Step 6 — print output

| # | Check | Result | Viewport | Theme | Note |
|---|---|---|---|---|---|
| 6.1 | `PS-25` Letter Home PDF | Pass | desktop | light | 8.50 × 11.00 in, 1 page, 0.33 MB; renders in the macOS PDF engine |
| 6.1b | `PS-25` Letter Print-shop PDF | Pass | desktop | light | page 8.75 × 11.25 in, TrimBox 8.50 × 11.00 in, 0.34 MB |
| 6.2 | `PS-33` Tabloid Print-shop at 390px | Pass | 390 | light | 11.25 × 17.25 in, trim 11 × 17 in, 0.41 MB. The largest canvas was 4.00 MP, measured through the canvas width and height setters. The cap holds |
| 6.2b | `PS-33` Letter PDF ≤ 5 s on desktop | Pass | desktop | light | 0.2 s from the click to the download |
| 6.3 | `PS-28` quarter-letter 4-up Home with a credit-required photo | Pass | desktop | light | Rendered: "Photo: {persona}" in all four cells; the credit caption is offered |
| 6.4 | `PS-27` PNG pHYs | Pass | desktop | light | `pHYs` = 11811 × 11811 px/m, unit 1 (300 dpi) |
| 6.5 | `PS-15`–`PS-17` QR scans at 1 m and in grayscale; the web address is never cut | Not run | — | — | Needs a printer and a phone. On the 4-up render the QR codes are whole with "Scan to find us". The address line was absent with no cut text |
| 6.6 | `PS-29` instructions sheet | Pass | desktop | light | "Print at Actual size (100%), not Fit to page." plus "Print one copy and scan it with your phone before you print the rest." |
| 6.7 | `PS-33` Share at 390px | Not run | 390 | light | The Share button is hidden headless, where files cannot be shared, so only the download buttons show. That is the stated fallback. A phone is needed for "Share now opens on the first tap" |
| 6.8 | Print Studio export row at 390px | **Fail** | 390 | light | D3: Download cannot be tapped |
| 6.9 | Event poster or handbill for a park with no events | **Fail** | 390 + desktop | light | D4: the download is blocked with a wrong message |

## Step 7 — suites

| # | Suite | Result | Note |
|---|---|---|---|
| 7.1 | `PU Imp` (1188 tests) | **Fail** (8) | D5 and D6: stale interim assertions and UTC-date assertions; see below |
| 7.2 | `NT tests/js/imp-*.test.js` | Pass | all green |
| 7.3 | `tests/e2e/imp.spec.ts` | Pass (11/11) | The real pages proved four selectors or copy wrong, all from intended spec §9 changes. I fixed them in this task (see "Changes to imp.spec.ts"). Round 1: 11/11 again after the Marketing-button selector change. "A plain player sees no Marketing button" also passes on its own while the park's press page is live and the profile shows the public "Press" link |
| 7.4 | `tests/e2e/imp-suite.spec.ts` | **Fail** (2 passed, 1 failed, 2 not run) | D7: "today" is taken from the DB's UTC date; after 19:00 Eastern the hub's local today is a day earlier. D8: clean-up looks for files in the main checkout's assets |

### Changes to `tests/e2e/imp.spec.ts`
All four were proved wrong by the real pages and follow intended changes in spec §9.
- The Kingdom Admin tab heading is now "Marketing", not "Marketing (IMP)".
- The Kingdom and Park Marketing buttons go to `Imp/home/{s}`, not `Imp/index/{s}`. The test now lands on home, then opens the library for its no-minors check.
- The plain-player check, and the "while IMP is off" check, target the Marketing button itself (`a.imp-mkt-btn`, or a link to `Imp/home` or `Imp/index`, in `MARKETING_BTN`). They do not match every `Route=Imp` link: the profile's public Press, Downloads and Brand links (spec §7.10) show for every viewer while those pages are live. (Round 1 replaced an interim "no `Route=Imp` link of any kind" assertion. That version failed whenever the park's press page was live.)
- The Queues approve outcome is in `#imp-shares-msg` ("… is approved."), not `#imp-q-status`.

The spec defaults `ORK3_E2E_IMP_ASSETS` to the main checkout's `assets/imp`. A run through the worktree proxy writes files under the worktree's own `assets/imp`, so set `ORK3_E2E_IMP_ASSETS=/var/www/ork.amtgard.com/.worktrees/imp-suite/assets/imp`. Otherwise the clean-up silently leaves photo files behind. Run env used:

```
ORK3_E2E_BASE_URL=http://127.0.0.1:19082/orkui/ ORK3_E2E_PASSWORD=<local test password> \
ORK3_E2E_IMP_PARK_OFFICER=<park officer> ORK3_E2E_IMP_KINGDOM_OFFICER=<kingdom officer> ORK3_E2E_IMP_PLAYER=<plain player> \
ORK3_E2E_IMP_KINGDOM=8 ORK3_E2E_IMP_PARK=1136 ORK3_E2E_IMP_SIBLING_PARK=555 \
ORK3_E2E_IMP_ASSETS=/var/www/ork.amtgard.com/.worktrees/imp-suite/assets/imp \
npx --no-install playwright test tests/e2e/imp.spec.ts --project=chromium
```

## Defects handed back

| ID | Page | Viewport / theme | Seen | Expected | Owning task |
|---|---|---|---|---|---|
| D1 | `Imp/upload` | 390, both | The card-head link "Read the release" is 18px tall | A 44px tap target at phone width | T17 (base IMP page on the shell) |
| D2 | `ImpPlan/index` month, week, list | 390, both | "Up next" item title links (`.impl-up-title`) are 19px tall; list-view title links (`td.impl-col-title a`) are 20px | 44px tap targets at phone width (e.g. `min-height:44px; display:inline-flex; align-items:center` under 600px) | T64 |
| D3 | `ImpPrint/index` export row | 390, both | Save design, Download, Make the matching post and Publish to Downloads are squeezed into one 374px row at 60px each. Labels spill over each other. A tap on Download lands on "Make the matching post" (`elementFromPoint` at Download's centre is `#impp-matching`), so a phone user cannot open the download sheet. See the screenshot description below | The row wraps like the Image Studio export row: at most two rows, one primary button, no overlap | T78 (Make the matching post), with T83 (Publish row) |
| D4 | `ImpPrint/index`, Event poster and Event handbill jobs | all | At a park with no upcoming events the job's QR is `kind:'event'` with `eventId:0`. `qrTarget()` returns null, so no code is ever fetched. Preflight then blocks every download with "The QR code is still loading. Check your connection and try again." That message is false, and the flyer cannot be downloaded | With no event to point at, say so and offer the choices ("Choose what the code opens", or fall back to the scope page), or allow `kind:'none'`. Never blame the connection | T36 (preflight `qr_wait`), with T24 (job defaults) |
| D5 | PHPUnit, stale interim assertions | — | Five tests still assert states from before later tasks shipped: `ImpBrandPureTest::testConstants` ("Plan Ruling P2: no SUITE_MODULE yet"), `ImpPressItemTest::testConstantsAndAttestationText` ("No SUITE_* constants in this task"), `ImpPrintFillTest::testConstantsAreTheDocumentedLists` ("Print Studio goes live in a later task"), `ImpPrintSuiteTest::testPrintIsShipped` (no `designs` page expected) and `ImpPlanItemTest::testGetShapeAccessAndPrivateItems` ("roll-up read access arrives later", 0 vs 3) | Update each to the shipped state | T8, T42, T23, T44/T52, T46 |
| D6 | PHPUnit, date and temp-dir assertions | — | `ImpBrandResolveTest::testLastChangeAndUpdatedForMembers` and `ImpPressKitTest::testAssetsShapeUsageAndAccent` expect `2026-12-08` but get `2026-12-09`: they compare a local date with a UTC date and fail every evening in the Americas. `ImpPhotoTest::test_tag_failure_on_create_rolls_back` asserts the shared `ork-imp-test` temp dir is empty, but other tests' files are in it, so it depends on run order | Compare like with like (both UTC or both local). Assert only the files this test made are gone | T8, T74, base IMP (`ImpPhotoTest`) |
| D7 | `tests/e2e/imp-suite.spec.ts` "due today and Ready" | — | `day(0)` is `CURDATE()` in the DB (UTC). The hub's "today" is the app's local date, so after 19:00 Eastern the item is "tomorrow" and shows Open, not Post now | Take "today" from the app's clock, e.g. `docker exec ork3-php8-app php -r 'echo date("Y-m-d");'` | T88 |
| D8 | `tests/e2e/imp-suite.spec.ts` clean-up | — | `find ${ASSETS}/plan …` throws when `assets/imp/plan` does not exist under the default (main checkout) path. `afterAll` then stops before deleting the item, channel, photo, brand switch and the kingdom enable row it inserted | Use `find … -delete 2>/dev/null \|\| true` (or test the dir first) and keep the DB clean-up running. Document `ORK3_E2E_IMP_ASSETS` for proxy runs | T88 |

D3 screenshot description, 390 × 844 on Print Studio after choosing a job: the bottom action row shows "Save des…" (navy), then two narrow white buttons whose labels "Download" and "Make the matching post" overprint each other, then a faded "Publish to Downloads" with "Save the design first." under it.

## Clean-up

The following were removed from `ork`:
- the run's photos (two fixture uploads and the photo the suite spec made), with their tags and takedowns;
- the plan items, channels and plan assets, with their asset-photo, item-channel, notice and log rows;
- the test brand row;
- the plain player's membership;
- kingdom 8's enable row (it was off before the run);
- the run accounts' `Imp*` danger-audit rows.

These files were deleted from the worktree's `assets/imp`:
- the three photo uploads;
- the photo `imp.spec.ts` left behind (D8);
- the plan attachment files.

Left untouched: photo 17 and photo 21 ("Haliax Prepares for Battle", uploaded at 19:06 by another session), kingdom 17's enable row, and the three test accounts' passwords.

The proxy on 19082 was already running when the task began (another session started it), so I left it running.

**Round 1 clean-up.** Marketing for kingdom 8 was turned off through the UI (row 5.4). Then the round's own rows were removed from `ork`:
- the two fixture photos, with their Press Use consent, takedown and tags;
- the saved design and its photo row;
- the press photo item, the press release and the kit row (media contact);
- both brand rows, their two marks and mark files, and their change log;
- the plain player's membership;
- the three roles' `Imp*` danger-audit rows from this round.

The two photos' and two marks' files were deleted from the worktree's `assets/imp`, and the copied park 555 heraldry file from `assets/heraldry/park`. Afterwards a full `imp.spec.ts` run (11/11) cleaned up after itself. No photo, brand, press, design or membership row from either round remains, and kingdom 8 is off again.
