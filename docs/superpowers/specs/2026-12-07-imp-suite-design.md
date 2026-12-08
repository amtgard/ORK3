# IMP suite — consolidated design spec

Date: 2026-12-07. Branch: `feature/imp-suite` (from `feature/marketing-platform` @ 7515e73e5). Status: design, revised after the plan-quality, architecture and marketing reviews (2026-12-08; Rulings R40–R56 and the reworded R22 and R23).

IMP is the Integrated Marketing Platform. Today it is one module: a photo library and a post studio. This spec turns it into a suite of six sub-modules behind one frame, and adds four new sub-modules.

## 1. Intent and why

**The request.** "Photo Library and Image Studio become sub-modules within the overall Integrated Marketing Platform module." Four sub-modules are added:

| New sub-module | What the user asked for |
|---|---|
| Print Studio | Flyers and posters in several designs and layouts, built on the Photo Library and Image Studio, with QR code generation. |
| Press Kit & Downloads | A repository of easy-to-download material for press: PDFs, letters and the like. |
| Brand Guidelines | Color palettes, official logos and heraldry, preferred fonts. These must be usable in the other modules (for example, quick access to palettes). |
| Marketing Planner | Calendar-based planning of social posts, marketing efforts and campaigns, integrated with the other modules (for example, plan an Instagram post for next Thursday and make its image in Image Studio). |

**Why it is worth building.** Amtgard marketing is done by volunteers who change every six months, work from a phone, have no design training, and mostly promote the next event. Today a group's look, its plan and its press material live in one officer's head and leave with that officer. The suite keeps them with the group:

- **Brand** records the look once, and every other module starts from it.
- **The studios** turn a library photo into a post or a flyer that carries the brand and the photo credit without the volunteer thinking about either.
- **The Planner** says what is due this week and hands over the image and caption at posting time.
- **The Press Kit** answers "send me your logo and a fact sheet" with one link.

**What success looks like.**

- From the Marketing button on a Kingdom or Park page, a volunteer sees what is due this week and is one tap from starting it, on a phone.
- A branded scope's first render in either studio uses its colors, font and mark with no clicks.
- A planned post can be made, attached back to its plan item, and posted from a phone in under a minute.
- No photo leaves any module without the rules it entered with: no minors, credit when required, gone when taken down.
- Every IMP URL that works today still opens what it opened before.

## 2. How to read this spec

Ten requirement files sit behind this spec, two per area (shell, brand, print, press kit, planner), in `/Users/averykrouse/GitHub/ORK-tobias/ORK3-tobias/.superpowers/sdd/2026-12-07-imp-suite/reqs/`. The `*-marketing.md` files hold the user stories and acceptance criteria. The `*-design.md` files hold class signatures, table definitions, copy strings and test lists.

Order of authority:

1. `suite-constraints.md` and `imp-base-constraints.md` (same folder, one level up). Nothing here relaxes them.
2. This spec. Where it differs from a module design file, this spec wins. Every such difference is listed in section 8.
3. The module `*-design.md` file, for anything this spec does not mention.
4. The module `*-marketing.md` file, for acceptance criteria and exact copy.

Story IDs used below are the ones in the requirement files: shell `M1`–`M10`, `S1`–`S8`; brand `M1`–`M12`, `S1`–`S8` (written `B-M1` here); print `PS-nn`; press `S-MUST-n`, `S-SHOULD-n`; planner `PL-Mn`, `PL-Sn`.

Terms:

- **Scope**: Amtgard, a kingdom or principality, or a park. Written as the tuple `(kingdom_id, park_id)` in code and as the token `a`, `k{id}` or `p{id}` in URLs.
- **Member / manager**: the two existing `ImpAccess` roles at a scope. ORK admins are managers everywhere.
- **Shell**: the frame every IMP page shares (header, navigation, scope switcher, help, context chip, leave guard) plus the home page.
- **Provider**: a sub-module's main lib class, which registers the module with the shell.
- **Ladder**: a scope and its ancestors, from `ImpAccess::ancestors()` (park, principality, kingdom, Amtgard).

## 3. Suite structure and navigation

### 3.1 Modules

The user-facing name of the suite is **Marketing**. "IMP" stays in code, routes and file names.

| Key | Nav label (page title) | Provider class | Landing route | Sub-nav pages | Help topic | Shows the no-minors line |
|---|---|---|---|---|---|---|
| `home` | Home (Marketing home) | built in | `Imp/home/{s}` | — | `imp` | no |
| `planner` | Planner | `ImpPlan` | `ImpPlan/index/{s}` | Plan · Campaigns · My items · Channels (managers) | `planner` | item page only |
| `library` | Photo Library | built in | `Imp/index/{s}` | Browse · Upload · My reports | `imp` | yes |
| `image` | Image Studio | built in | `Imp/studio/{s}` | — | `image` | yes |
| `print` | Print Studio | `ImpPrint` | `ImpPrint/index/{s}` | Make · Designs | `print` | yes |
| `press` | Press Kit (Press Kit & Downloads) | `ImpPress` | `ImpPress/index/{s}` | Kit · Downloads | `press` | yes |
| `brand` | Brand (Brand Guidelines) | `ImpBrand` | `ImpBrand/index/{s}` | — | `brand` | no |
| `team` | Team & approvals (managers only) | built in | `Imp/queues/{s}` | Approvals · Team · Tags (ORK admins) | `imp` | no |

Rules:

- The suite nav lists modules in the order above. A module appears only when it is shipped (its provider class exists and declares itself) and the viewer may open at least one of its pages. There are no "coming soon" items.
- A member never sees a nav item, quick action or button that leads to a refusal. Manager-only things are absent for members, not disabled.
- Queues, Access and Tags leave the module strip and become **Team & approvals**. Their URLs do not change.
- Upload and My reports become sub-nav pages of the Photo Library. Their URLs do not change.
- Under 600px the suite nav collapses to one button that opens a list (an in-page disclosure, not a native select). The sub-nav is a segmented row with no sideways scroll.
- The header shows an eyebrow "Marketing · {scope name}", the module's icon and title, the **Working for** scope switcher, the Brand quick panel button (when Brand is shipped), and Help.

### 3.2 Home page (hub)

`Imp/home/{s}` is a to-do list, not a dashboard. It is rendered on the server from one `ImpSuite::hub()` call. Blocks, in order, each omitted when empty:

1. Needs-you strip (managers with waiting items).
2. **This week**: Planner items for today plus six days, with an Overdue group first. Each row has one next action (Make the image, Make the flyer, Add the press letter, Post now, or Open). **Post now** opens the item's post-now kit and is the action for a Ready or Scheduled post that is due today or past due. Only a row in the Overdue group also carries a small second control, "Did this go out? Mark posted". Marking posted is the record after posting, never a row's primary action (Ruling R42). Until the Planner is shipped this block is **Coming up**: the scope's next events, each with "Make a post".
3. Quick actions, at most six, only for shipped modules: Make a post, Make a flyer, Upload photos, Plan something, Get our logo & colors, Press kit.
4. **Needs you** (managers): every item waiting on a manager across the suite.
5. Your reports (takedown outcomes not yet acknowledged), Team review nudge, Getting-started checklist, Events with nothing planned, From your kingdom, Our brand, Recently made.

"This week" uses the server's local date (Ruling R30).

### 3.3 Scope switching, leave guard, context chip

- Switching scope keeps the same module and page in the new scope. An item page falls back to that module's landing page. A manager-only page in a scope where the viewer is a member falls back to that scope's home. A disabled scope goes to its Team page. Request parameters (`plan`, `photo`, `event` and the rest) are dropped.
- A page with unsaved work registers it with `ImpShell.registerDirty(thing, fn)`. Shell-rendered links and any link marked `data-imp-guard` then show an in-page bar: "Leave {module}? Your unsaved {thing} will be lost. [Stay] [Leave]". There is no `beforeunload` dialog.
- A module opened for another module's item shows the shell's **context chip** under the header, for example "Making the image for: Instagram blast · Thu 10 Dec — Back to plan". Only the shell draws this chip. No module draws its own banner.

### 3.4 Entry points

| Where | What |
|---|---|
| Kingdom and Park hero | One **Marketing** button, to `Imp/home/{s}`. Its badge is the Needs-you count for managers. No other hero buttons are added by any sub-module. |
| Kingdom and Park profile, links area | Text links from one shell call (section 7.10): "Press", "Downloads", "Brand", each only when its public or player surface is live. |
| Park page, About tab, park-days block | "Make a recruiting flyer" (members of an enabled scope), to `ImpPrint/index/p{id}&job=recruit`. |
| Event page hero | One **Promote** button for members of the hosting scope. It opens an in-page menu: Plan promotion (Planner), Make a post (Image Studio), Make a flyer (Print Studio); only shipped modules are listed. |
| Kingdom Admin Tasks | "Turn on Marketing tools", to `Imp/access/k{id}` (as today, reworded). |
| ORK Admin | "Marketing (IMP)", to `Imp/home/a` when Amtgard is on, else `Imp/access/a`. |

### 3.5 Permissions

One permission model, the existing `ImpAccess`. No new roles, grants or per-module switches. One on/off flag per kingdom governs the whole suite.

| Module | Members may | Managers also |
|---|---|---|
| Home | See This week, quick actions, own report outcomes, mark posted | See Needs you, team review, manager checklist steps |
| Photo Library, Image Studio | As today | As today |
| Brand | Read the resolved brand, copy and download from it | Edit the brand, upload marks, turn the public brand page on |
| Print Studio | Make, save and export designs; save changes to a scope design | Rename or delete others' designs; save over or flag templates |
| Press Kit | Draft text items; upload documents and graphics; add press photos; publish at Players or IMP-team audience; ask for Public | Publish at Public and change Public items; media contact; hide inherited items |
| Planner | Create and edit any item or campaign in the scope; mark posted; attach | Channels and settings; delete others' items; reassign; sign off |

The uploader of a photo, and only the uploader, gives or withdraws Press Use consent for it.

## 4. Shared architecture

### 4.1 Code layout (one convention for every sub-module)

Each new sub-module has its own files and does not add actions to `controller.Imp.php`, `controller.ImpAjax.php` or `model.Imp.php`:

| Layer | Planner | Print Studio | Press Kit | Brand |
|---|---|---|---|---|
| Lib (`system/lib/ork3/`) | `class.ImpPlan.php` (provider facade) + `class.ImpPlan{Item,Asset,Channel,Campaign,Anchor,Template,Reminder,Series,Feed,File}.php` | `class.ImpPrint.php`, `class.ImpPrintQr.php`, `class.ImpDesign.php` | `class.ImpPress.php` + `class.ImpPress{Kit,Public,Media,Consent,Text,Brand}.php` | `class.ImpBrand.php`, `class.ImpBrandMedia.php` |
| Model (`orkui/model/`) | `model.ImpPlan.php` | `model.ImpPrint.php` | `model.ImpPress.php` | `model.ImpBrand.php` |
| Controllers | `ImpPlan`, `ImpPlanAjax` | `ImpPrint`, `ImpPrintAjax` | `ImpPress`, `ImpPressAjax` | `ImpBrand`, `ImpBrandAjax` |
| Templates | `ImpPlan_*.tpl` | `ImpPrint_*.tpl` | `ImpPress_*.tpl` | `ImpBrand_*.tpl`, `Imp_brand_quick.tpl` |
| CSS / JS | `imp-plan.css`, `imp-plan-*.js` | `imp-print.css`, `imp-print-*.js`, `imp-pdf.js` | `imp-press.css`, `imp-press-*.js` | `imp-brand.css`, `imp-brand-*.js` |
| Storage under `DIR_IMP` | `plan/{yyyymm}/` | none (designs are data) | `press/{yyyymm}/` | `brand/{yyyymm}/` |
| Help file (`docs/`) | `imp-planner-guide.md` | `imp-print-guide.md` | `imp-press-guide.md` | `imp-brand-guide.md` |
| Test fixture | `ImpPlanFixture` | `ImpPrintFixture` | `ImpPressFixture` | `ImpBrandFixture` |

- SQL stays in the lib. Controllers and templates call models only. A module's own model is a model, so this keeps `orkui/model` as the only membrane (Ruling R2).
- Every page controller uses the shell's `trait ImpPage` (`impBoot`, `impGate`, `impLanding`, `impContext`, `impDeny`, `impUid`). Every Ajax controller uses `trait ImpAjaxBase`. No module writes its own gate. Every method of both traits is `protected`: the router calls any public controller method as an action, so a public helper would be a route (Ruling R55).
- **Module models are closed.** `Model::__call` forwards an unknown method to a fresh, actor-less lib instance whenever `class.{Name}.php` exists, which is true for `ImpBrand`, `ImpPrint`, `ImpPress` and `ImpPlan`. Each `Model_ImpX` therefore overrides `__call` to throw `BadMethodCallException` and reaches its lib only through the `Ork3::$Lib` singleton after `setActor()`, as `Model_Imp` does (Ruling R55).
- **JSON inside `<script>`.** Every page config is printed with `json_encode($x, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)`, the existing `Imp_studio.tpl` pattern. Text a member typed (a title, a caption, a campaign name) can then neither close the script element nor turn the config into `false` (Ruling R47).
- Every scoped page route takes the scope token as its one route segment. Everything else is a query parameter.
- Ajax responses are `{status: 0|1|3|5, …}` with lowercase keys. CSRF is the one session token from `Model_Imp::csrf_token()`, sent as `X-CSRF-Token`. A module's script calls its own controller with `ImpApi.post('ImpPlanAjax/itemsave', fields)`: an action that contains `/` is a full route.
- Sub-modules do not edit `class.ImpSuite.php`, `Imp_header.tpl`, `imp-shell*.js`, `imp.css` or `tests/Support/ImpOrgFixture.php`. Shared files that several modules must touch are listed in section 10 and are edited one task at a time.

### 4.2 The provider contract

A sub-module registers by declaring two constants on its provider class:

```php
public const SUITE_MODULE = 'planner';                 // 'planner' | 'print' | 'press' | 'brand'
public const SUITE_PAGES  = [                           // top-level pages; the first is the landing page
    'plan'     => ['label' => 'Plan',     'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
    'channels' => ['label' => 'Channels', 'icon' => 'fa-share-nodes',   'route' => 'ImpPlan/channels', 'manager' => true],
];
```

A page row may carry `'nav' => false`. Such a **hidden page** is reachable through `ImpSuite::route($key, $token, $query, $page)` but is never listed in the nav, the sub-nav or the page's `Urls` map, and a scope switch on it goes to the module's first page. It is how one module links to another module's editor without hardcoding its URL. The Press Kit declares its editor this way (`'edit' => [..., 'route' => 'ImpPress/edit', 'nav' => false]`, Ruling R41).

The shell calls the optional instance methods below through `ImpSuite::ask()`, which catches every `Throwable`, logs it and treats the answer as "nothing". A module bug shows as a missing block, never as a broken page. Each method checks the actor's access to the scope itself, runs at most two indexed queries, and returns route strings without `UIR`. Providers are shared `Ork3::$Lib` singletons, so `ask()` and the park-transfer hooks set the provider's actor for the call and restore the previous one afterwards (Ruling R55).

| Method | Implemented by | Returns | Used for |
|---|---|---|---|
| `suitePendingCount(int $k, int $p): int` | Planner (sign-off), Press Kit (awaiting publish) | items waiting on a manager | hero badge, nav count, Needs you |
| `suitePendingItems(int $k, int $p, int $limit): array` | same | `[{Id, What, Who, Since, Urgent, UrgentLabel, Route}]` | Needs you, Approvals "Other approvals" |
| `suiteRecent(int $k, int $p, int $limit): array` | Print Studio, Planner | `[{Title, UpdatedAt, Route}]` | hub Recently made |
| `suiteCalendarEntries(int $k, int $p, string $from, string $to): array` | Press Kit | `[{Date, Time, Title, Route, Icon, Kind}]` | read-only chips on the Planner calendar |
| `suiteProfileLinks(int $k, int $p, int $uid): array` | Brand, Press Kit | `[{Label, Icon, Route}]` | Kingdom and Park profile links |
| `suitePhotoStatus(int $photoId, string $status): void` | Planner; Press Kit (second wave, with publish from a design) | — | push side of takedown propagation (section 7.8) |
| `suiteParkRows(int $parkId, int $newKingdomId): int` and `suiteParkTransferred(int $parkId, int $newKingdomId): bool` | all four | row count; success | park transfer (section 7.9; not called through `ask()`) |
| `suiteNavCount`, `suiteWeek`, `suiteMarkPosted`, `suitePlannedEventIds`, `suiteContext`, `suiteSharedDown` | Planner | as `shell-design.md` section 9.2, except `suiteWeek` rows: `Next` is `make_image`, `make_flyer`, `add_press`, `post_now` or `open` (never `mark_posted`), and each row adds `MarkPosted` (bool) and `KitRoute` (the item's post-now kit) | hub, nav count, context chip |
| `resolve(int $k, int $p, string $audience): array` | Brand | envelope with `Brand` (section 7.3) | header, hub, every consumer |
| `pressView(int $k, int $p): array` and `ownFacts(int $k, int $p): array` | Brand | the two actor-free reads of section 7.3 | the Press Kit only (`ImpPressBrand`, `ImpPressKit`); not offered by any model or Ajax action |

### 4.3 Shared front-end code, and what happens to `imp-core.js`

`imp-core.js` is Image Studio's pure layout engine with eight node test files (`tests/js/imp-core.*.test.js`). The question is whether Print Studio should share canvas code with Image Studio by extraction.

**Decision: no extraction of drawing code.** Print Studio gets its own pure engine and painter, and composes what `imp-core.js` already exports.

| File | Owner | Role | Rule |
|---|---|---|---|
| `imp-core.js` | Image Studio | Pure layout, text fitting, color, looks, crop, zip, credit | Not refactored. One additive change is allowed in this effort: export the existing `fitCredit` function. Every existing export keeps its name, arguments and results. The eight existing suites must pass unedited after every task. |
| `imp-studio.js` | Image Studio | The post studio page | Its drawing code stays where it is. Two things move out verbatim: the font registry and loaders (to `imp-fonts.js`) and the pixel pass of `keyWhiteGround` (to `ImpBrandCore.keyWhite`; the studio keeps its canvas wrapper). |
| `imp-fonts.js` (new) | shared | `ImpFonts`: the one font registry (`FONTS`, `GROUPS`, `byKey`, `css`, `creditWeight`, `load`, `state`, and `STATE`, the live load-state map that the studio keeps reading as `fontState`), each face also carrying `brandable` and `source` | The registry part is pure and node-testable; the loaders need a browser. `ImpBrandCore.FONTS`, `FONT_GROUPS` and `fontByKey` are aliases that read `ImpFonts`. |
| `imp-print-core.js` (new) | Print Studio | `ImpPrintCore`: products, physical-unit type floors, layouts as pure functions returning a display list, preflight, QR geometry | Composes `ImpCore` exports (`fitText`, `fitBox`, `graphemes`, `contrastRatio`, `readableText`, `toneStops`, `applyLook`, `extractPalette`, `initialCrop`, `createHistory`, `altText`, `crc32`, `creditLine`, `fitCredit` and others). Never edits them. |
| `imp-print-paint.js`, `imp-print-export.js` (new) | Print Studio | Draw a display list; render in strips; write PDF, PNG and screen JPEG | — |
| `imp-pdf.js` (new) | Print Studio, used by Brand | `ImpPdf`: the suite's only PDF writer. Browser-side, pure, node-tested. Places JPEG and lossless images, filled rectangles and lines; sets TrimBox, BleedBox and document info. Text is rasterized at 300 dpi. | There is no PHP PDF writer. |
| `imp-brand-core.js` (new) | Brand | `ImpBrandCore`: the pure brand functions every consumer uses (section 7.3) | Carries its own small copy of the luminance, contrast and metal math, with a node parity test against `ImpCore`. |

Why this is safe for Image Studio: a flyer and a post share colors, fonts, looks, heraldry and the credit rule through pure functions, but not line-for-line geometry, so nothing in the studio's 2,900 lines of state-bound drawing code is moved. The two extractions are verbatim moves behind local aliases (`var FONTS = ImpFonts.FONTS`), so the rest of the studio is untouched. The acceptance check is: for a scope with no brand anywhere on its ladder, Image Studio renders exactly as it does today, and the existing node suites and `tests/e2e/imp.spec.ts` pass with only the copy and markup changes the shell makes.

### 4.4 Other shared pieces

- **QR codes.** One lib class, `ImpPrintQr`, wraps `system/lib/phpqrcode`, returns the module matrix (`Size`, `Rows`, error correction Q) and owns every rule about what a code may point to (public routes only, no draft events, warning on a non-production host). The browser draws the matrix as vector rectangles. Brand's brand sheet gets its matrix from the same class.
- **Public URLs.** `ImpSuite::publicUrl(string $route)` builds every URL that is printed, encoded in a QR code, shown as a public link, or stored for another person (bell notices, calendar-feed links). It uses the config constant `IMP_PUBLIC_URL` when defined. Otherwise it falls back to `HTTP_UI_REMOTE`, with a leading `http://` rewritten to `https://` when the host is a production host (`ImpSuite::PRODUCTION_HOSTS`). `HTTP_UI_REMOTE` follows the request's `Host` header, so the fallback is not a fixed address: `ImpPrintQr` then adds the preflight warning `qr_no_public_base` ("This server has no fixed public address. Ask an ORK admin before printing.") to ORK-made QR targets, and production must define the constant (Ruling R23 as revised, R49). No stored or printed link is built from `UIR`.
- **Sharing a file on a phone.** `navigator.share({files})` is called synchronously from the tap's own click handler with a `File` that already exists. Nothing asynchronous (a fetch, a render, an `await`) sits between the tap and the call, because WebKit spends the tap's activation otherwise. The Planner's post-now kit prefetches each image when the kit renders; Print Studio renders on **Share** and shares on **Share now**, as Image Studio already does (Ruling R52).
- **Public page chrome.** The public brand page and the public press page share one partial, `Imp_public_head.tpl`: neutral chrome, the group's full name and primary mark, and one 4px rule in the brand's primary color. No text is ever set on a brand color. Gated tool pages never use brand colors as chrome.
- **File serving.** Every stored file is under `DIR_IMP`, which nginx already denies, and is served only through an access-checked action (`Imp/file`, `ImpBrand/file`, `ImpPlan/file`, `ImpPress/file`, `ImpPress/photo`, `ImpPress/logo`). Every refusal is the same bare 404.
- **Uploaded images** are re-encoded by GD in every module (strips metadata, proves the bytes are an image). An upload that is not a library photo and can reach a public page or a print (a Brand mark, a Press Kit graphic, a Planner image made elsewhere) needs its uploader's attestation first (section 7.8). The 5 MB ceiling applies to every uploaded and stored image in every module. Press Kit documents (PDF, DOCX, ODT) may be up to 8 MB.
- **Reminders** use the ORK's in-app bell only (`ork_notification`). No module sends email.
- **Nothing runs on a clock.** Scheduled publishing, expiry, review dates, reminders and takedown side effects are computed when a page is read. No cron job is added.

## 5. Per-module requirements and design

Each module lists what is in the first wave (MUST) and the second wave (SHOULD). The second wave is built on the same branch after every module's first wave has passed review (Ruling R35). LATER items in the requirement files are not built.

### 5.1 Shell and home page

Detail: `shell-design.md`.

MUST:

- `M1`–`M3` Home page with This week (or Coming up), Needs you and quick actions.
- `M4` Two-level navigation replacing the flat tab strip.
- `M5` "Working for" scope switching that keeps module and page, with the leave guard.
- `M6` Every existing URL keeps working (section 9), covered by `ImpRouteTest`.
- `M7` Context chip and the handoff parameters (section 7.1).
- `M8` Entry points (section 3.4).
- `M9` Help per module: `ImpAjax/help` takes a topic key and opens on the current module's guide, with a link to the overview.
- `M10` One permission model, explained once on the Team page.

SHOULD: `S1` Our brand card, `S2` events with nothing planned, `S3` first-run checklist, `S4` reign-change team review, `S5` waiting counts in the switcher, `S6` From your kingdom, `S7` Promote on the event page, `S8` Recently made.

Design: one new lib class `ImpSuite` (module registry, nav, switch targets, hub aggregate, the single pending count, handoff context, marks). Two small tables hold acknowledgements. `Model_Imp::queue_counts()` returns `ImpSuite::pendingCounts()`, so the hero badge, the nav count and Needs you are one number.

Changes from `shell-design.md`:

- The Planner's provider is `ImpPlan`, not `ImpPlanner`.
- `impGate()` also sets `$this->data['ImpBrand']` (the member brand, through `ask('brand', 'resolve', …)`, `null` on any failure or when Brand is not shipped). The header includes `Imp_brand_quick.tpl` when that value is an array.
- The header loads `imp-fonts.js` before the brand scripts.
- The hub's Brand card decides "saved" from `brand.own.any`, not from `from` values.
- `ImpSuite` gains `publicUrl()`, `photoStatusChanged()`, `profileLinks()`, `eventActions()` and the park-transfer loop (sections 7.8–7.10). `promoteRoute()` becomes one row of `eventActions()`.
- The provider contract gains `suiteCalendarEntries`, `suiteProfileLinks`, `suitePhotoStatus`, `suiteParkRows` and `suiteParkTransferred`.

### 5.2 Photo Library (existing; becomes a sub-module)

No change to release, credit, takedown, sharing or search rules. Additions, all additive:

| Addition | From | Detail |
|---|---|---|
| Sub-nav Browse · Upload · My reports; header "Upload" button | Shell | `&reports=1` opens My reports |
| "Make a flyer" beside "Make a post" in the photo panel | Print Studio | Only when Print Studio is shipped and the photo's `CanPost` is true |
| "Add to press kit", "In press kits: n", Press Use state in the photo panel | Press Kit | Mounted by `ImpPressLibrary.mount()`; payload key `press` added to `ImpAjax/photo` |
| Optional Press Use checkbox on Upload | Press Kit | A consent failure never fails the upload |
| "Press use allowed" search filter | Press Kit | New optional `press` filter on `ImpPhoto::search` |
| "Used in the plan" line in the photo panel (second wave) | Planner | From `Model_ImpPlan::asset_uses_of_photo()` |

### 5.3 Image Studio (existing; becomes a sub-module)

"Studio" and "post studio" read "Image Studio" in all UI and docs. Its route, parameters, sizes, export format and credit rules do not change. Four modules add to it. Their edits are one ordered series of tasks (section 10), not parallel work:

| Order | From | Additions |
|---|---|---|
| 1 | Shell | Registers unsaved work (`registerDirty('post', …)`); emits `ImpShell.emit('export', …)` after each export; prefills title and date from a plan context; honours `&size=`; keeps `&plan=` and `&size=` in the URL |
| 2 | Shared | Font registry moves to `imp-fonts.js`; `fitCredit` exported from `imp-core.js` |
| 3 | Brand (`B-M12`) | Opens on the brand's fill, title font and primary mark; "Your brand" swatch row first; reset reads "Back to brand color" (or "Back to navy" on the floor); "Which mark" list; brand colors first in Tint and Duotone; hashtag row in the caption; clear-space warning; "Your group's brand was updated. Apply it?" bar. `studioBadge()` and `ImpConfig.badge` stay as the mark for a page that has no `window.ImpBrand` (Brand's resolve failed or Brand is not shipped), so that case opens exactly as today; a brand object, when present, wins. The phoenix stays as the image-load-error fallback (Ruling R44). |
| 4 | Print Studio | "Make a flyer from this" beside Download; reads a `from=print` handoff (section 7.5). This task also builds the export row's phone layout: at 600px and under, an optional full-width lead button, then Download and an in-page **More** disclosure holding the rest. |
| 5 | Planner (`PL-M6`) | "Attach to plan" and "Attach all sizes this post needs" (section 7.4); "{N} planned posts" in "Make a post for…". With a plan context the attach button is the row's only primary button and its lead button; Download becomes secondary. |

Image Studio does not save designs in this release (Ruling R24).

### 5.4 Brand Guidelines

Detail: `brand-design.md`. Stories: `brand-marketing.md`.

MUST:

- `B-M1` One brand page per scope showing the resolved brand and where each value came from.
- `B-M2` Guided start from heraldry (Colors, Font, Hashtags & accounts), usable on a phone in under five minutes.
- `B-M3` Managers edit inline on the page members read; every change is logged.
- `B-M4` Palette of 1–6 colors with readability advice; one-tap copy of a hex code.
- `B-M5` Marks: the linked ORK heraldry plus up to six uploaded marks, each with full-color, for-dark-grounds and one-color versions; one primary mark; clear space, minimum size, blazon.
- `B-M6` Title and body fonts from the registry's locally hosted faces.
- `B-M7` Words: short name, taglines, hashtags, accounts, website, About text, required lines.
- `B-M8` Voice words, voice paragraph, Do and Don't rules, with an Internal flag.
- `B-M9` Quick brand panel in the header of every gated page.
- `B-M10` Brand sheet PDF and logo pack zip, generated from the current brand.
- `B-M11` Public brand page, off by default.
- `B-M12` The consumer contract, with Image Studio adopting it.

SHOULD: `S1` auto-drafted About, `S2` brand-changed bar in open studios, `S3` effective-DPI function for print, `S4` one-color version maker, `S5` caption helper, `S6` profile link, `S7` starter rules for Amtgard editors, `S8` change list.

Design essentials:

- One row per scope in `ork_imp_brand`, with bounded lists as JSON columns. Marks, mark files and the change log are child tables.
- **Identity** (palette with its fill, each font, taglines, primary mark) resolves to the nearest rung of the ladder that has a value. **Guidance** (hashtags, required lines, voice, rules, About) accumulates down the ladder, grouped by source. Accounts and website are the scope's own only; ancestors' accounts appear as "Also tag".
- No locks: an ancestor never forces or hides a child's identity. A rung contributes only while IMP is on for it.
- The floor is never empty: navy `#14285a`, Open Sans, and the heraldry chain ending in the Amtgard phoenix. No consumer keeps its own fallback.
- Brands are resolved live when a page opens, never snapshotted. Exports are frozen by nature.
- No SVG, no font uploads, no computed CMYK, no stored account credentials. Amtgard's brand ships empty.
- Every mark upload needs the attestation "This is not a photograph of people." (`ImpBrand::MARK_ATTEST`). Marks are served to signed-out visitors and placed by Print Studio outside the library's no-minors and takedown rules (Ruling R50).
- The brand sheet PDF is lossless (flate strips through `ImpPdf`, JPEG only where the browser has no `CompressionStream`): its job is to state exact colors and show crisp marks.

Changes from `brand-design.md`:

- Own controllers and model (section 4.1) instead of traits on `Controller_Imp`, `Controller_ImpAjax` and `Model_Imp`. Method names and signatures stand. Routes become `ImpBrand/index/{s}`, `ImpBrand/public/{s}`, `ImpBrand/file/{fileId}.{size}`. Ajax actions become `ImpBrandAjax/{get, save, reset, markupload, marksave, markremove, public, log}`.
- `ImpBrand` declares `SUITE_MODULE = 'brand'` and implements `suiteProfileLinks`, `suiteParkRows` and `suiteParkTransferred`.
- The font registry lives in `imp-fonts.js` (section 4.3).
- Brand is the one home of About text for the whole suite (section 7.3). `ork_imp_brand` gains `about_one VARCHAR(200)` for the one-line version. The About draft (`S1`) moves into the first wave because the Press Kit's go-live needs About text.
- The QR matrix for the brand sheet comes from `ImpPrintQr` through `Model_ImpBrand`, not through a method on `Model_Imp`.
- The profile link reads "Brand" (the Press Kit supplies its own links).
- The public URL is built by `ImpSuite::publicUrl()`.
- `ImpBrand` gains two actor-free reads for the Press Kit, `pressView()` and `ownFacts()` (section 7.3, Ruling R40). `Model_ImpBrand::brand_resolve()` accepts only the audiences `member` and `public`.

### 5.5 Print Studio

Detail: `print-design.md`. Stories: `print-marketing.md`.

MUST:

- `PS-01`–`PS-04` Start from a job (Recruit for my park, Event poster, Event handbill, Demo table sign, Site sign); shipped print layouts; edit on the canvas; one-line "what is Amtgard" copy.
- `PS-05`–`PS-07` Fill from an ORK event or the park's park days; generated dates whose weekday cannot be wrong.
- `PS-10`–`PS-12` Photo picker with print-fitness badges; live effective-resolution meter; enforced credit.
- `PS-15`–`PS-17`, `PS-24` QR code to a public, real destination, built to scan, checkable before printing.
- `PS-20`, `PS-21` "Ready to print?" preflight and readable-size floors.
- `PS-25`, `PS-27`–`PS-29`, `PS-33` Print-ready PDF in Home and Print-shop modes; 300 dpi PNG; n-up sheets with cut lines; printing instructions; works on a phone.
- `PS-30` Save and reopen designs, per scope. `PS-35` Same access as the rest of IMP. `PS-50` Entry points on the event and park pages.
- Products: Letter and A4 flyers, Tabloid and A3 posters, half- and quarter-letter and A5/A6 handbills.

SHOULD: `PS-22` "See it photocopied", `PS-26` credit in PDF properties, `PS-31` templates that flow down, `PS-32` "For screens" JPEG, crop marks, pocket card, table sign and site sign products, "Make the matching post".

Design essentials:

- Browser-rendered like Image Studio. The server stores design data and answers rule questions (event and park-day fill, QR targets, design access).
- A layout is a pure function returning a display list. One painter draws any display list on a canvas, in strips of at most 4 megapixels, so Tabloid and A3 work on a phone.
- No text ever sits on the photo. Text, credit and QR code live on a band or on paper.
- The photo crop is stored as focus and zoom so one design reflows to every product.
- Only library photos, the group's heraldry and Brand marks may be placed. There are no ad-hoc image uploads.
- Saved designs are data, never images, in the suite-level table `ork_imp_design` (`module = 'print'`). Thumbnails are drawn in the browser. A hidden or removed photo drops out when a design is reopened and blocks export.
- Saving is explicit, with a local draft and a `rev` conflict check. Delete is a soft delete. `ImpDesign::summary()` carries the current `Rev` and `ImpDesign::photoIds($designId)` lists the stored photos, so other modules can prove what a design-derived file contains (section 7.4, Ruling R43).
- The web address printed under a QR code is whole or absent, never cut. It wraps only at URL break points; if it still does not fit, it is left out and preflight warns "The web address didn't fit under the code at this size. People without a camera can't reach it." A cut address is a wrong fact printed 200 times.
- A new design for a scope with no saved brand starts on the suite's one floor, navy `#14285a` with Open Sans, and the Color panel lists "From your heraldry" first with a one-line nudge. `print-design` §11.4's heraldry-color and Cinzel defaults do not apply (Ruling R51).
- On a phone the finished file can go to the system share sheet (**Share**, then **Share now**; section 4.4).

Changes from `print-design.md`:

- `imp-fonts.js` is the registry's real home (the first of its two cases).
- `imp-core.js` gets the one additive `fitCredit` export; `imp-print-core.js` uses it instead of restating it.
- The park-transfer edit to `class.Park.php` is replaced by `suiteParkRows` / `suiteParkTransferred` (section 7.9). Finding a park's designs by `park_id` alone stays.
- `Model_Imp::qr_matrix()` is not added. The matrix is `ImpPrintQr::matrixEnvelope()` reached through each module's own model.
- On the event page, Print Studio contributes a row to the shell's Promote menu instead of its own two buttons.
- "Publish to Downloads" needs only `imp-press-publish.js` (there is no `imp-press-api.js`).
- QR base URL uses `ImpSuite::publicUrl()`.
- The plan handoff follows section 7.4: `ImpConfig.plan` from `Model_ImpPlan::item_handoff()` for prefill and attach, the shell chip for display.

### 5.6 Press Kit & Downloads

Detail: `presskit-design.md`. Stories: `presskit-marketing.md`.

MUST:

- `S-MUST-1` Go-live checklist. `S-MUST-4` Media contact as a role, confirmed by an officer. `S-MUST-5` Public press page: one fast page, no login, no form.
- `S-MUST-2`, `S-MUST-3` About text and logos, own and inherited, taken from Brand (see changes below).
- `S-MUST-6`, `S-MUST-7` Press photos linked from the Photo Library, public only with the uploader's Press Use consent.
- `S-MUST-8`, `S-MUST-9` Upload documents and graphics; versions that keep their link.
- `S-MUST-10` Show until and Review by. `S-MUST-11` Players downloads. `S-MUST-12` Safe serving. `S-MUST-13` Download counts without personal data. `S-MUST-14` Audit.
- Item types: fact sheet, press release, statement, press photo, document, graphic. Audiences: IMP team, Players (any signed-in account), Public.

SHOULD: `S-SHOULD-1` scheduled releases, `-2` live ORK facts, `-3` logo pack, `-4` press kit for an event, `-5` kingdom items on park pages, `-6` publish from Print Studio, `-7` copy as email, `-8` review prompt at reign change.

Design essentials:

- Members draft; only managers publish at Public or change a Public item. Text items keep a live body and a draft body.
- Text is plain text. No Markdown, no HTML.
- Photos are never uploaded into the kit, and a press photo is a link to the library, never a copy. The one copy the kit can hold is a PDF published from a Print Studio design (second wave); section 7.8 says how a takedown reaches it. Graphics are uploaded with the attestation "This is not a photograph of people."
- Items flow down the ladder read-only; nothing flows up. A child may hide an inherited item from its own public page.
- The public page exists only while IMP is on for the scope and its checklist is complete; otherwise it is a plain 404. A Public file link keeps working whenever its item is public, live and unblocked.
- The public page reads in the order a reporter asks: header (name, heraldry, the accent rule) → one-liner → media contact → **News** (releases and statements together, newest first) → About → fact sheet → press photos → logos with usage notes and the Brand item → documents and graphics → footer. The footer always carries the Press Use link and the line "Ask for a photo to be removed:", followed by the takedown contact when `IMP_TAKEDOWN_CONTACT` is set, else by a link to section 9 of the media release (Ruling R53).
- The Players downloads page has two frames: a viewer with a role at the scope sees it inside the Marketing shell; any other signed-in player sees the public page chrome.
- Press Use consent (`press-1.0`) is a separate, versioned, withdrawable grant in its own table. It never alters `release_version` or `credit_required`. Its text is a new legal draft, `docs/legal/amtgard-press-use-v1.md`, and joins the deploy runbook's legal hard gate.
- A credit-required press photo carries `Photo: {credit}` in its file name, in embedded IPTC fields and in a printed line beside the download, with a second download "With credit on the image", drawn from the full-size file so it is usable in print (Ruling R26).

Changes from `presskit-design.md`:

- **No About item type.** The About section of the kit and of the public page is Brand's About stack (`ImpBrandCore.aboutStack`). `ork_imp_press_item.type` drops `'about'`. The checklist line "Write your About text" links to Brand's About editor (its route comes from `ImpSuite::route('brand', …)`) and is done when the scope's brand has a short About. The starter draft is Brand's.
- The checklist's required lines are: IMP on; media contact confirmed; the scope's brand has a short About; the scope has a mark of its own (ORK heraldry on file or a non-internal uploaded mark). "Add something to hand out" stays recommended. Each line says whether only a manager can finish it (IMP on, media contact, About text). A member sees such an undone line without a link, as "An officer needs to: {label}", and is never sent to a page where they can do nothing.
- **Logos come from Brand.** The public press page, `ImpPressKit::isLive()` and the profile links run with no signed-in actor, and the press page must work while the brand page is off (Ruling R14). `ImpPressBrand` and `ImpPressKit` therefore read Brand only through the two actor-free methods `ImpBrand::pressView($k, $p)` and `ImpBrand::ownFacts($k, $p)` (section 7.3, Ruling R40), never through `resolve(…, 'member')` (it needs a role and carries internal marks, rules and personas) and never through `own()`. `ImpPressBrand` serves mark bytes through `ImpPress/logo` under the press page's own gate, using `ImpBrand::fileRef()` and `ImpBrandMedia::path()`. There is no `pressAssets()` method. On the public page a scope's own non-internal marks show; an ancestor contributes its uploaded primary mark only when that ancestor's own press page is live or its brand page is on, otherwise its ORK heraldry. Usage notes are the non-internal Do and Don't rules plus each mark's clear space and minimum size.
- **Logo pack and brand sheet** are Brand's `ImpBrandKit.logoZip()` and `ImpBrandKit.sheetPdf()` with `includeInternal: false`, shown as the kit's built-in, non-deletable Brand item marked "Updated {brand.updated}". The team view passes `window.ImpBrand`. The public page has no header and no member brand: it emits `window.ImpPressBrand`, the press-view brand whose every mark URL is `ImpPress/logo/{token}.{logoKey}.{variant}`, with the brand sheet's QR matrix computed on the server. No URL on the public press page points at `ImpBrand/file/`.
- **No generated PDF of releases or fact sheets** in this release. The read page has a print stylesheet. `ImpPressPdf` and the `ImpPress/pdf` route are not built.
- `ImpPress` declares `SUITE_MODULE = 'press'` and implements `suitePendingCount`, `suitePendingItems`, `suiteCalendarEntries`, `suiteProfileLinks`, `suiteParkRows` and `suiteParkTransferred`, and in the second wave `suitePhotoStatus` (section 7.8). It does not edit `Model_Imp::queue_counts`. Its `SUITE_PAGES` are Kit, Downloads and the hidden `edit` page (section 4.2).
- Help topic key is `press`. The leave guard is `ImpShell.registerDirty('press item', fn)`. Ajax goes through `ImpApi` with full routes.
- Uploaded graphics are capped at 5 MB (documents stay at 8 MB). Storage is `DIR_IMP . 'press/{yyyymm}/'`.
- The "Attach to plan" action on a saved item uses `ImpPlanLink.attachKit()` (section 7.7), not a custom event.
- `ork_imp_press_item.show_until` and `review_by` stay `DATE NULL` and are cleared with `NULLIF(:v, '')` (section 6.1, Ruling R45).
- For the Planner, `pickerItems()` and `itemRef()` return `Audience` and a `PublicUrl` that is a link a journalist can open (the item is public, live and unblocked) or `''`.

### 5.7 Marketing Planner

Detail: `planner-design.md`. Stories: `planner-marketing.md`.

MUST:

- `PL-M1` Calendar in month, week and list views; list is the phone default.
- `PL-M2` Add and edit a social post: quick add in the calendar, a post-shaped card, per-channel character counts, no silent overwrite.
- `PL-M3` Channels: the group's own accounts, set up by managers. No passwords or tokens, ever.
- `PL-M4`, `PL-M5` Promotion timelines for ORK events as suggestions the user ticks; "Shift N items" when an event moves; skip and cancellation notice when it is cancelled.
- `PL-M6` Make the image in Image Studio and attach it back (section 7.4).
- `PL-M7` Post-now kit: Copy caption, Share image, Open channel, Mark posted. Share image works from the first tap on an iPhone: each row's image is prefetched as a file when the kit renders (section 4.4). The item card offers **Post now** whenever the item has a usable image, whatever its status.
- `PL-M8` Statuses: Draft, Ready, Scheduled, Posted, Skipped for posts; To do, In progress, Done, Skipped for other work. Posted is set only by a person.
- `PL-M9` Campaigns with a goal, a date range, gap spotting, a retro note and Copy campaign.
- `PL-M10` Print runs, press outreach, event listings, newsletters and in-person work on the same calendar.
- `PL-M11` Assignment and in-app reminders with caps. `PL-M12` Read-only roll-up of child scopes. `PL-M13` Takedowns reach attachments and posted copies. `PL-M14` Access and a change log. `PL-M15` Phone, dark mode, keyboard.

SHOULD: `PL-S1` ask parks to share, `-S2` private items, `-S3` recurring items and park days, `-S4` reuse last time's plan, `-S5` my items across scopes, `-S6` iCal feed, `-S7` officer sign-off, `-S8` cadence and quiet groups, `-S9` results the ORK knows, `-S10` per-channel captions and brand words, `-S11` attach an image made elsewhere, `-S12` hand-over, `-S13` print and CSV, `-S14` item history, `-S15` getting started.

Design essentials:

- Items belong to the scope, not to a person. Any member may create and edit; deleting is for the creator or a manager.
- An item links to an ORK event by `event_calendardetail_id` and `event_id` and remembers its offset from the event's start, so a moved event can shift its plan.
- Times are wall-clock times with the IANA zone of the browser that set them. The lib stores UTC due times, and all reminder SQL compares against `UTC_TIMESTAMP()`.
- An attachment remembers the library photos it was made from. Its availability is derived from those photos' status, never stored.
- Reminders are created lazily when a Planner page loads or the bell is read, de-duplicated by a claim row. Their links are stored for other people, so they are built with `ImpSuite::publicUrl()`; so are the calendar feed's links, and a social post's feed link opens its post-now kit.
- The roll-up view is read-only for everyone. Officers keep the climbing authority `ImpAccess` already gives them (Ruling R28).

Changes from `planner-design.md`:

- A facade class `ImpPlan` (`Ork3::$Lib->impplan`) declares `SUITE_MODULE = 'planner'` and `SUITE_PAGES`, and implements the shell's `suite*` methods as thin adapters over the Planner's own classes: `suiteWeek` over `ImpPlanReminder::week` (its `Next` for a Ready or Scheduled post that is due is `post_now`; section 3.2), `suiteNavCount` over the badge, `suitePendingCount` / `suitePendingItems` over sign-off items, `suiteSharedDown` over asks, `suiteMarkPosted` over the status rules, `suitePhotoStatus` over `ImpPlanAsset::onPhotoStatus`. The hub's coarse channel value is mapped here (`facebook_page` and `facebook_group` to `facebook`; a print item to `print`; a press item to `press`; everything else to `other`).
- `Controller_ImpPlan` uses `ImpPage::impGate()`; it has no gate of its own. `ImpPlan_subnav.tpl` is not built; the shell draws the sub-nav.
- The landing page accepts the shell's parameters: `&new=1` (opens a new item), `&event={event_id}` (opens that event's next occurrence with Plan promotion) and `&item={id}` (opens the item).
- In URLs `event` always means `ork_event.event_id`; an occurrence is `detail` (section 7.1). `ImpPlan/item/{s}&new=1&detail={id}` replaces `&event={detailId}`.
- `ImpPlan/mine/{s}` takes a scope token for the page frame; it still lists every scope.
- The studio banner (`#imp-plan-banner`) is not built; the shell chip replaces it. `ImpPlanLink.banner()` is dropped.
- `window.ImpPlanDirty` is replaced by `ImpShell.registerDirty('plan item', fn)`. `ImpApi.to()` is not added.
- The takedown hook in `ImpTakedown` and the park-transfer edit in `ImpAccess` are replaced by the shell-owned hooks (sections 7.8, 7.9).
- Print Studio routes are `ImpPrint/index/{s}` (section 7.1). Press Kit entries come from `ImpPress::pickerItems()` and `ImpPress::itemRef()`; other modules' calendar entries come from `suiteCalendarEntries`. Brand values come from `window.ImpBrand` in the shape of section 7.3; the item page carries no copy of the brand in its own config (Ruling R10).
- `ImpPlanLink` gains `attachKit()`.
- The manager's "Add channels" starter list is prefilled from the brand's own handles when there are any.
- The item page sets `$impShowRule = true` because it shows and attaches images.

## 6. Consolidated data model and migration plan

### 6.1 Rules for every new table

- Prefix `ork_imp_`. InnoDB, `utf8mb4_unicode_ci`. `CREATE TABLE IF NOT EXISTS`. No foreign keys (house style). No seed rows.
- Scope columns are `kingdom_id INT NOT NULL DEFAULT 0, park_id INT NOT NULL DEFAULT 0`, as everywhere in IMP.
- Nothing is assigned `null`. Columns are `NOT NULL` with `''`, `0` or `'1000-01-01'`, except `*_at DATETIME NULL` stamps that mean "has not happened" and two named date columns: `ork_imp_press_item.show_until DATE NULL` and `review_by DATE NULL`, where NULL means "not set". Those two are written as `NULLIF(:v, '')`, so `''` clears them (Ruling R45).
- **No existing table is altered.** In particular `ork_imp_photo` is untouched; `release_version` and `credit_required` stay immutable.
- The column definitions are the ones in each module's design file, with the changes listed below.

### 6.2 Tables (30)

| Module | Table | Holds | Notes |
|---|---|---|---|
| Shell | `ork_imp_user_mark` | A person's acknowledgements (`reports_seen`) | |
| Shell | `ork_imp_scope_mark` | A person's marks on a scope (`checklist_dismissed`, `team_reviewed`) | Deleted for a park that moves kingdoms |
| Brand | `ork_imp_brand` | One row per scope: palette, fill, fonts, words, voice, rules, public switch | Adds `about_one VARCHAR(200) NOT NULL DEFAULT ''`; `locks` reserved, always `''` |
| Brand | `ork_imp_brand_mark` | Uploaded marks, and settings for the linked ORK heraldry | |
| Brand | `ork_imp_brand_mark_file` | One file per mark version (`full`, `dark`, `mono`) | |
| Brand | `ork_imp_brand_log` | Change log: who, when, element, before, after | |
| Print | `ork_imp_design` | Saved designs as JSON; `module` column (`'print'` now, `'image'` reserved) | Suite-level table |
| Print | `ork_imp_design_photo` | Which library photos a design places | |
| Press | `ork_imp_press_kit` | One row per scope: media contact, quota, officer signature | |
| Press | `ork_imp_press_item` | Kit items | `type` is `ENUM('factsheet','release','statement','photo','document','graphic')` (no `'about'`) |
| Press | `ork_imp_press_version` | File versions of an item | |
| Press | `ork_imp_press_version_photo` | Library photos inside a published design PDF | |
| Press | `ork_imp_press_hide` | Inherited items a child scope hides from its public page | |
| Press | `ork_imp_press_download` | Counts per item, version, day and viewer kind; no personal data | |
| Press | `ork_imp_photo_press` | Press Use consent per photo | A new table beside `ork_imp_photo`, not new columns on it |
| Planner | `ork_imp_plan_setting` | Per-scope settings (default post time, sign-off, onboarding) | |
| Planner | `ork_imp_plan_channel` | The group's accounts | |
| Planner | `ork_imp_plan_campaign`, `ork_imp_plan_campaign_event` | Campaigns and their linked event occurrences | |
| Planner | `ork_imp_plan_item`, `ork_imp_plan_item_channel` | Items and their per-channel posting state | |
| Planner | `ork_imp_plan_asset`, `ork_imp_plan_asset_photo` | Attachments (image, PDF, or design reference) and their source photos | `kind='design'` rows hold `ref_id = imp_design_id` |
| Planner | `ork_imp_plan_item_kit` | Press Kit items linked to a plan item | `kit_item_id` = `ork_imp_press_item` id |
| Planner | `ork_imp_plan_log` | Change log; rows outlive the item | |
| Planner | `ork_imp_plan_notice` | Reminder ledger, one row per notice ever sent | |
| Planner | `ork_imp_plan_series`, `ork_imp_plan_series_occurrence` | Recurring items | Second wave (`PL-S3`) |
| Planner | `ork_imp_plan_dismissal` | A child scope declined a parent's ask | Second wave (`PL-S1`) |
| Planner | `ork_imp_plan_feed` | Private calendar feed tokens | Second wave (`PL-S6`) |

Cross-module references are plain integer ids with no constraint: a Planner asset to a design, a Planner item to a kit item, a kit version to a design and to photos, a design to photos, a Planner asset to photos. Every reader treats a missing or inactive target as "unavailable".

### 6.3 Migration plan

Five files, one per module, so five builders never edit one SQL file. They are independent (no foreign keys, no `ALTER`) and idempotent, so the order is a convention, not a dependency:

| Order | File | Tables |
|---|---|---|
| 1 | `db-migrations/2026-12-08a-imp-suite-shell.sql` | 2 |
| 2 | `db-migrations/2026-12-08b-imp-brand.sql` | 4 |
| 3 | `db-migrations/2026-12-08c-imp-print.sql` | 2 |
| 4 | `db-migrations/2026-12-08d-imp-press.sql` | 7 |
| 5 | `db-migrations/2026-12-08e-imp-planner.sql` | 15 |

For each file:

1. Header comment in the style of `2026-12-07-imp-foundation.sql`, listing each table.
2. Apply to both local databases: `docker exec -i ork3-php8-db mariadb -uroot -proot ork < <file>` and the same with `ork3-php8-test-db` / `ork_test`.
3. Reload php-fpm, because column lists are cached: `docker exec ork3-php8-app sh -c 'kill -USR2 $(pgrep -f "php-fpm: master")'`.
4. Add one line to `tools/ork-db/manifests/migration-classification.json5`: `{ "class": "S", "render": "full", "notes": "…; CREATE TABLE IF NOT EXISTS, DDL only, idempotent" }`.
5. Add the file to the migration step of `docs/imp-deploy.md`, after the foundation file.

Before merge, a table or column whose feature did not ship is removed from its file (data must be useful and used); the integration task reports each one and a mechanical fix task removes it. Migrations deploy before code.

A task that finds a missing column or index after the tables exist edits the `CREATE TABLE` in its module's file and applies the same change to the two local databases with a one-off `ALTER TABLE` on that one `ork_imp_*` table. It then checks `SHOW CREATE TABLE` against the file, reloads php-fpm and extends the schema test. The `ALTER` is never committed, and no table is dropped (Ruling R48).

Deploy additions beyond SQL: the config constants `IMP_PUBLIC_URL` (required in production) and `IMP_TAKEDOWN_CONTACT`; the three new subfolders of `assets/imp/` (already inside the denied and backed-up folder); the legal hard gate, required before any press page or public brand page is switched on: the media release, the Press Use text and a working `IMP_TAKEDOWN_CONTACT` address (section 9 of the release promises one).

## 7. Cross-module contracts

This section is the one consistent set. Where a module design names something differently, the name here is the contract.

### 7.1 URL parameters

All are optional query parameters after the route. Scope switching drops them.

| Parameter | Meaning | Read by |
|---|---|---|
| `photo` | A library photo id | Image Studio, Print Studio, Photo Library |
| `event` | `ork_event.event_id`, always. A reader that needs an occurrence takes the next upcoming one. | Image Studio, Print Studio, Planner landing |
| `detail` | `ork_event_calendardetail.event_calendardetail_id` (one occurrence) | Planner new item |
| `plan` | A Planner item id; makes the context chip and enables attach | Image Studio, Print Studio, Press Kit editor |
| `size` | An Image Studio size key | Image Studio |
| `format` | A Print Studio product key | Print Studio |
| `replace` | A Planner asset id that the next attach replaces | Image Studio, Print Studio |
| `design`, `template`, `job` | Open a saved design; open a copy of a template; start a job | Print Studio |
| `from` | `print` or `studio`: a studio-to-studio handoff is waiting (section 7.5) | Image Studio, Print Studio |
| `new`, `item` | Start a new item; open an item | Planner landing |

No module hardcodes another module's URL. PHP uses `ImpSuite::route($moduleKey, $token, $query, $page)` (or `Model_Imp::suite_route()`); JavaScript uses `ImpShell.url(moduleKey, query)`. Both return `''` when the module is not shipped, and the caller then renders nothing. `$page` may name a hidden page (section 4.2), which is how the hub and the Planner reach `ImpPress/edit`.

### 7.2 JavaScript globals and events

| Global | Owner | Purpose |
|---|---|---|
| `ImpShell` | Shell | `scope`, `module`, `config()`, `url()`, `context()`, `clearContext()`, `registerDirty()`, `go()`, `confirmLeave()`, `setWaiting()`, `on/off/emit`, `openHelp()` |
| `ImpApi` | existing | `post`, `get`, `upload`; an action containing `/` is a full route |
| `ImpConfig` | each page | Page data. `ImpConfig.plan` is reserved for the Planner handoff object; `ImpConfig.planner` is the Planner's own page data |
| `ImpBrand` | Brand, emitted by the header | The resolved member brand for the working scope, or absent |
| `ImpPressBrand`, `ImpPressBrandQr` | Press Kit, emitted by the public press page only | The press-view brand (no internal values; logo URLs under `ImpPress/logo`) and the brand sheet's QR matrix |
| `ImpBrandCore`, `ImpBrandUi`, `ImpBrandKit` | Brand | Pure contract functions; DOM helpers (copy, swatch, font load, brand-changed watcher, caption helper); brand sheet and logo zip |
| `ImpFonts` | shared | The font registry and loaders |
| `ImpPdf` | Print Studio | The PDF writer |
| `ImpPlanLink` | Planner | The one attach-to-plan interface (section 7.4) |
| `ImpPressPublish`, `ImpPressLibrary` | Press Kit | Publish-to-Downloads sheet; photo panel block |

Bus events on `ImpShell`: `export` (a studio emits it after a successful export, with `{module, kind, sizes, photoIds, credit, alt, files}`) and `designsaved` (Print Studio). They are for listeners such as the Recently made block. Nothing attaches a file to a plan item because of an event (Ruling R18).

### 7.3 Brand Guidelines, consumed by every module

**Delivery.** PHP: `Ork3::$Lib->impbrand->resolve($k, $p, 'member' | 'public')` returns `['Status', 'Error', 'Brand']`, reached through `Model_ImpBrand::brand_resolve()` or, for the header and hub, through the shell. JavaScript: `window.ImpBrand` on every gated page, emitted once by the header. A page does not repeat the brand inside its own config. Refresh: `ImpBrandAjax/get` with `{scope, etag?}`.

**Actor-free reads for the Press Kit (Ruling R40).** The `member` audience needs a role at the scope, the `public` audience needs the brand page's own switch, and `own()` needs a manager. None of them can serve the public press page. Two lib methods can, and only `ImpPressBrand` and `ImpPressKit` call them; no model or Ajax action offers them:

- `ImpBrand::pressView(int $k, int $p): array` → `['Status', 'Error', 'Brand']`. No actor check. Status 3 unless the scope exists and IMP is on for it. `Brand` is the same `v: 1` object, stripped as the `public` audience is (guarantee 4), with two differences: it does not require the scope's `public_on`, and it keeps every enabled rung's non-internal uploaded marks, each with `from`. Each `sources[token]` row also carries `publicOn`, so the Press Kit can apply the ancestor rule of section 5.6.
- `ImpBrand::ownFacts(int $k, int $p): array` → `['HasAbout' => bool, 'HasMark' => bool]` for the go-live checklist. No actor check and nothing else returned.

**Shape.** The object in `brand-design.md` section 5 (`v: 1`) is the contract: `scope`, `etag`, `updated`, `own`, `palette[]`, `fill`, `fonts`, `marks[]`, `words`, `voice`, `sources`, `public`, `lastChange`. Guarantees:

1. `palette`, `fill`, `fonts` and `marks` are never empty. `palette[0]` is the primary color and `marks[0]` the primary mark.
2. Mark URLs are same-origin and root-relative, so canvases never taint.
3. Every value carries `from`, a key of `sources`. A value is the scope's own when `from === scope.token`.
4. The `public` audience and the press view have no internal marks, notes or rules, no personas, and `lastChange` is null.
5. `words.about[]` holds `{one, short, long, from}` per rung, own first. This is the only About text in the suite.
6. Hashtags carry no `#`. Required hashtags and required lines are offered prefilled, never forced into anyone's text.
7. Nothing in the brand can hide, shrink below the existing floor, or recolor a photo credit.

**Who uses what.**

| Consumer | Uses | Rule |
|---|---|---|
| Image Studio | `brandFill`, `brandFonts`, `brandMarkFor`, `brandSwatches`, `dropNear`, `clearSpaceIssue`, `hashtagLine`, `ImpBrandUi.watch` / `changedBar` / `captionHelper` | Defaults only. Anything the user changed stays changed. |
| Print Studio | The same, with `brandMarkFor(brand, ground, {print: true, mono})` and the version's `master` file; `markDpi`; palette roles for layout slots; `words.requiredLines` as the offered footer; `words.website` as the default QR target | A saved design keeps its own colors; the brand only orders the choices. |
| Planner | Palette (campaign colors first), `words.hashtags`, names, `voice` ("How we sound" strip), `captionHelper` | The Planner adds no styling of its own. |
| Press Kit | `aboutStack`, `marks` (through `ImpPressBrand`, from `pressView()`), `ImpBrandKit.sheetPdf` / `logoZip`, `brand.updated`, primary color for the public accent rule | Nothing is copied or stored. The public page never receives the member brand. |
| Shell | `own.any`, `palette`, `fonts`, `marks[0]` | Hub card and checklist. |

**Quick access.** The header's Brand button opens a panel on every gated page with swatches (tap to copy a hex code), font names, the primary mark download, hashtags (Copy all) and own handles. It reads `window.ImpBrand` and makes no request.

### 7.4 Planner to the studios, and attaching work back

The same pattern serves Image Studio, Print Studio and the Press Kit editor.

1. **Deep link.** The Planner (or the hub) links with `ImpSuite::route()`:
   - Image: `Imp/studio/{s}&plan={itemId}&size={key}[&event][&photo][&replace]`
   - Print: `ImpPrint/index/{s}&plan={itemId}&format={key}[&event][&replace]`; reopening a linked design adds `&design={id}`
   - Press: `ImpPress/edit/{s}&new=release&date={Y-m-d}&plan={itemId}`, built as `ImpSuite::route('press', $token, ['new' => 'release', 'date' => …, 'plan' => …], 'edit')` through the Press Kit's hidden `edit` page
2. **Chip.** The receiving controller calls `impContext($scope, '<module key>')`. The shell asks the Planner's `suiteContext()` and draws the chip with "Back to plan". An item offered down from a parent scope gives `CanAttach = false` and "Back to Marketing home".
3. **Handoff object.** The receiving controller also puts `Model_ImpPlan::item_handoff($itemId, $k, $p, $replace)` into `ImpConfig.plan` and loads `imp-plan-link.js`. It is `null` when the item is not in the scope, the viewer cannot edit it, or it is locked. Otherwise it carries `ItemId`, `Title`, `Kind` (`image`, `print` or `press`), `Sizes`, `Format`, `EventId`, `EventDetailId`, `ReplaceAssetId`, `Remaining` and `BackUrl`.
4. **Prefill.** A new canvas or document takes the title, date, event and size or format from the handoff object when present, else from the chip context. An event in the URL fills first.
5. **Attach.** When `ImpPlanLink.active()`, the module shows **Attach to plan** beside its export or save action. It is always an explicit tap:

| Call | Used by | Stores |
|---|---|---|
| `ImpPlanLink.attach({blob, kind: 'image' \| 'pdf', origin: 'studio' \| 'print', sizeKey, altText, photoIds, filename, designId, rev})` | Image Studio; Print Studio for a PDF of 5 MB or less (`origin: 'print'` requires `designId` and `rev`) | A re-encoded file under `plan/`, with alt text, the server-written credit line and the source photo ids |
| `ImpPlanLink.attachDesign({designId, rev, label, photoIds, formatKey})` | Print Studio, after a save | A reference row (`kind = 'design'`); never goes stale |
| `ImpPlanLink.attachKit({kitItemId, label})` | Press Kit editor, after a save | A row in `ork_imp_plan_item_kit` |
| `ImpPlanLink.sizesNeeded()`, `backUrl()`, `done(el, n, readyOk)` | all | "Attach all sizes this post needs"; the confirmation "Attached to {title}" with "Back to the plan". Every image, PDF and design attach reply carries `ready_ok`; when it is true the link opens the item's post-now kit (`&kit=1`). |

6. **The server decides.** `ImpPlanAjax/attach` writes the credit line from the photos' own records and refuses when any source photo is not placeable. No studio can attach a taken-down photo or drop a required credit. When the photo is credit-required, `Photo: {credit}` is appended to the item's caption (removable there; the image keeps it).
   **Design-derived files (Ruling R43).** A file or reference made from a saved design (`attachDesign`, `attach` with `origin: 'print'`, and section 7.6's publish) carries the design id and the `rev` it was exported from. The server refuses with "Save the design first." when the design is not readable from the target scope or its `rev` differs, and it records the union of the browser's photo ids and `ImpDesign::photoIds($designId)`. The browser's list is never the only source, and the studios disable Attach and Publish while the canvas has unsaved changes. Image Studio has no saved designs (Ruling R24), so its photo ids come from the browser and each is checked as placeable.
7. **Back in the Planner.** The item shows attachments as thumbnails by size with Download, Replace (reopens the studio with the same context plus `&replace=`) and Remove. A design reference shows "Open the design". The item card shows **Post now**, which opens the post-now kit in place, whenever the item has a usable image (or "image made elsewhere" is ticked), whatever its status. A Draft item that just got its image is one tap from the kit.

### 7.5 Studio to studio

"Make the matching post" (Print to Image) and "Make a flyer from this" (Image to Print) carry one object in `sessionStorage['imp.handoff.v1']`: `{v, from, at, scope, photoId, focus, title, eventId, date, place, font, fill, look}`. It is written just before `ImpShell.go(ImpShell.url(target, {photo, event, from}))` and removed by the reader, which ignores it when it is over ten minutes old or for another scope or photo. Without it the target still opens on the same photo and event.

### 7.6 Print Studio to Press Kit

"Publish to Downloads" on a saved design calls `ImpPressPublish.open({scope, designId, rev, title, photoIds, getPdf, onDone})`. The Press Kit stores the PDF (8 MB ceiling, PDF sniff) as a new document item or a new version of the item that design was published to before, and records the design id and the photo ids under the design-derived rule of section 7.4 (the server adds the design's own stored photos). If any of those photos is later hidden, the item is withheld and flagged for its managers. If one is removed, the PDF file itself is deleted (section 7.8). A template's kit item links "Customize this for your park" to `ImpPrint/index/{s}&template={designId}`.

### 7.7 Planner and Press Kit

- A Planner press item links kit entries picked from `ImpPress::pickerItems($k, $p)`; each shows **Copy download link** when the entry's `PublicUrl` is not empty, and otherwise the note "Not public. Ask an officer to make it public before sending it to the press." A removed entry reads as unavailable through `ImpPress::itemRef()`.
- A kit item shows "Used in: Pitch to {outlet}, {date}" from the Planner (`Model_ImpPlan::item_kit_uses()`), second wave.
- Scheduled releases, Show-until dates and Review-by dates appear on the Planner calendar as read-only chips through `suiteCalendarEntries`.
- "Add the press letter" on a press item, and on the hub's week row, opens the Press Kit editor with the plan context through the hidden `edit` page (section 7.4).

### 7.8 Photo rules in every module, and takedowns

Rules that hold wherever a library photo is shown, placed or exported:

| Rule | Image Studio | Print Studio | Planner | Press Kit |
|---|---|---|---|---|
| Only placeable photos (`active`, visible to the scope) | existing | picker and reopen | server check on attach | picker; live read |
| Credit-required photo always carries `Photo: {credit}` | on the image | printed at 7 pt or larger, inside trim and safe area, on every copy of an n-up sheet; export refused without it | on the attached image; appended to the caption | file name, IPTC and printed line; optional on-image version |
| No minors | header line | header line; only library photos, heraldry and attested Brand marks can be placed | header line on the item page; attestation for outside images | header line on team pages; graphics attested "not a photograph of people" |
| A copy is never kept where a takedown cannot reach it | no server state | designs are data; thumbnails drawn live | attachment blocked when any source photo is not active; its file deleted when a photo is removed | press photos are links; a PDF published from a design is withheld while a photo is hidden and its file is deleted when a photo is removed |

Brand marks are not library photos and sit outside takedowns, so every mark upload carries the attestation "This is not a photograph of people." (Ruling R50).

Takedown propagation has two halves:

- **Derived state (the guarantee).** Whether a design, attachment or kit item is usable is computed from `ork_imp_photo.status` every time it is read. Nothing stores a "still fine" flag that could go stale.
- **Push (the side effects).** After its commit, `ImpTakedown` calls `ImpSuite::photoStatusChanged($photoId, $status)`, which asks every shipped provider's `suitePhotoStatus()`. The Planner uses it to drop unposted items back to Draft and to send the bell notice "A photo you posted on {channel} on {date} was taken down. Please remove that post." The Planner also runs the same pass lazily on page load, so a missed call only delays the notice. The Press Kit uses the hook for the one copy it can hold: when a photo becomes `removed`, it deletes the file of every published design PDF that contains the photo and stamps the version deleted. The item stays, blocked, with "Re-export from Print Studio". It runs the same pass lazily when the team view loads (Ruling R46). A failure here never blocks a takedown.

### 7.9 Park transfer

`ImpAccess::onParkTransferred()` stays the single hook. `Park::TransferPark` and `Park::SetParkDetails` call it after the park's own move has been committed, so the hook's transaction covers Marketing rows only. It:

1. Adds every shipped provider's `suiteParkRows($parkId, $newKingdomId)` to its "anything to move?" count. This runs before the transaction. A provider that throws here is caught and logged and counts as one module with rows, so the transaction path runs and fails cleanly. No exception leaves the hook.
2. Inside its existing transaction, calls every shipped provider's `suiteParkTransferred($parkId, $newKingdomId)`. A `false` or a thrown error rolls back every Marketing row of the park (IMP's own and every module's), as a failure of IMP's own rows does today. The park itself has already moved.
3. Deletes the park's `ork_imp_scope_mark` rows.

Providers run as the transferring admin, and their previous actor is restored afterwards.

**Finishing a failed move (Ruling R54).** After a failure the park is in its new kingdom while its Marketing rows still name the old one, and saving the park again does nothing because the kingdom no longer changes. `ImpAccess::finishParkMove(int $parkId)` (managers of the park) reads the park's current kingdom and runs `onParkTransferred()` again; it is idempotent. The park's Team page calls it for a manager and shows an inline notice when rows are still waiting. The failure text names the place: "The park's Marketing data couldn't be moved. Open Marketing → Team for this park to finish the move."

Each provider updates `kingdom_id` on its own park rows and opens no transaction of its own. After a transfer the park keeps its own brand, designs, plan and kit; inherited values and items come from the new ladder on the next read.

### 7.10 Public surfaces and profile links

| Surface | Route | Live when |
|---|---|---|
| Media release (existing) | `Imp/release` | always |
| Press Use text | `ImpPress/pressuse` | always |
| Public brand page | `ImpBrand/public/{s}` | IMP on for the scope and the manager's "Share our brand page" switch on |
| Public press page | `ImpPress/kit/{s}` (items at `ImpPress/read`) | IMP on for the scope and the go-live checklist complete; it does not need the brand page's switch, and every check runs with no signed-in viewer |
| Public files | `ImpPress/file`, `ImpPress/photo`, `ImpPress/logo`, `ImpBrand/file` | the item or mark is public and unblocked and its scope has IMP on |
| Calendar feed | `ImpPlan/feed/{token}.ics` | a valid, unrevoked token; access re-checked per fetch |

- The two public pages are independent switches for different audiences. They link to each other when both are live.
- A page that is not live answers 404 and reveals nothing about the scope. Public pages carry `noindex` unless the group listed them on its profile.
- No public page shows a member's name, a persona, audit data, or an email nobody typed in for that purpose.
- Profile links come from one call, `Model_Imp::suite_profile_links($k, $p, $uid)`: "Press" (press page live), "Downloads" (signed-in viewer and Players items exist), "Brand" (brand page on and listed). The Kingdom and Park controllers and templates are edited once, by the shell.

## 8. Conflicts between the module designs, resolved

| # | Conflict | Resolution | Ruling |
|---|---|---|---|
| 1 | Brand adds traits to `Controller_Imp` / `Model_Imp`; the other three use their own controllers and models | Every sub-module has its own controller pair and model | R2 |
| 2 | Shell expects provider `ImpPlanner`; the Planner has no such class and routes as `ImpPlan/…` | A facade class `ImpPlan` is the provider | R3 |
| 3 | Shell consumes `suite*` lib methods; the Planner and Press Kit offer differently named model methods and edit `queue_counts` | The shell's names are the contract; the modules implement them | R4 |
| 4 | Five migration files with clashing dates and no order, against "one new migration file" | One file per module, lettered `2026-12-08a`–`e` | R5 |
| 5 | Font registry moved to `imp-fonts.js` (Print) and to `imp-brand-core.js` (Brand) | `imp-fonts.js` is the home; `ImpBrandCore` aliases it | R7 |
| 6 | Print says `imp-core.js` is not edited; Press Kit needs `fitCredit` exported; Print restates it | One additive export; both consume it | R6 |
| 7 | Press Kit wants a server-side PDF writer; Print Studio's writer is browser-only | No PHP writer; releases and fact sheets get a print stylesheet | R9 |
| 8 | Press Kit calls `ImpBrand::pressAssets()` with file paths; Brand offers `resolve()` with URLs | `ImpPressBrand` adapts Brand's actor-free `pressView()` and serves bytes under its own gate | R13, R40 |
| 9 | About text exists in Brand (stack) and in the Press Kit (item type) | Brand is the one home | R11 |
| 10 | Logo pack built by both Brand and the Press Kit | Brand's `ImpBrandKit.logoZip()` only | R13 |
| 11 | Brand says one public switch shared with the Press Kit; the Press Kit has its own go-live rule | Two independent public pages | R14 |
| 12 | Brand adds "Brand & press" to profiles; the Press Kit adds "Press" and "Downloads"; both edit the same four files | One shell call builds the links | R15 |
| 13 | Shell adds Promote to the event hero; Print adds "Make a flyer" and "Make a post" there | One Promote button with a menu | R16 |
| 14 | Studio banner (Planner) against context chip (Shell) | Shell chip only | R17 |
| 15 | Attach by the studio calling `ImpPlanLink` (Planner) against the Planner listening for `export` (Shell); Print does both | Explicit `ImpPlanLink` calls only | R18 |
| 16 | Leave guard written three ways (`registerDirty`, `ImpPlanDirty`, `setDirty`) | `ImpShell.registerDirty` only | R19 |
| 17 | `ImpApi` extended three ways (full route, `ImpApi.to()`, `imp-press-api.js`) | Full-route form only | R19 |
| 18 | `event` means an event id (Shell, studios) or an occurrence id (Planner) | `event` is the event id; `detail` is the occurrence | R20 |
| 19 | Planner assumed `Imp/print/{s}`; Print uses `ImpPrint/index/{s}` | `ImpPrint/index/{s}` | R2 |
| 20 | Takedown hook written into `ImpTakedown` by the Planner alone | One shell hook, any provider | R21 |
| 21 | Park transfer handled four ways (inside the transaction, after the commit, in `class.Park.php`, by park id only) | One loop inside the existing transaction; a failed move is finished from the Team page | R22, R54 |
| 22 | Help key `imp-press` (Press Kit) against `press` (Shell); modules editing the help whitelist | Shell keys; `ImpSuite::HELP_FILES` is the whitelist | R4 |
| 23 | Brand inserts its panel into `Imp_header.tpl`; the shell forbids modules editing the header | The shell owns the include line; Brand owns the partial | R8 |
| 24 | Print reads the brand from `window.ImpBrand` or `ImpConfig.brand`; Brand says the header emits it once | `window.ImpBrand` only | R10 |
| 25 | Brand rules "no brand color as chrome"; the Press Kit's public page takes an accent color | One accent rule on public pages only | R25 |
| 26 | Press Kit accepts 8 MB images; the base rule caps every image at 5 MB | Graphics 5 MB, documents 8 MB | R27 |
| 27 | Press photo credit in metadata, not pixels, against "never leaves without its full credit" | Accepted, tied to the Press Use text | R26 |
| 28 | Planner marketing says a parent can never edit a child's items; `ImpAccess` gives officers climbing authority | `ImpAccess` stands; the roll-up view is read-only | R28 |
| 29 | Shell lists reminders, roll-up and sign-off as LATER; the Planner makes them MUST or SHOULD | The Planner's own requirements apply | R29 |
| 30 | Hub dates are server-local; Planner dates are UTC | The hub passes its local date; the facade converts | R30 |
| 31 | No-minors line: the shell says Planner pages may omit it; the Planner shows and uploads images | Shown on the item page | R31 |
| 32 | Brand handles (one per platform) and Planner channels (accounts) both record social accounts | Two lists with different jobs; one-way prefill | R32 |
| 33 | Print's "logos restricted to some scopes" against Brand's no-locks rule | Not built | R33 |
| 34 | Three storage subfolders named `brand/`, `plan/`, `docs/` | `brand/`, `plan/`, `press/` | R27 |
| 35 | Public URLs built from `HTTP_UI_REMOTE` (Brand) or `IMP_PUBLIC_URL` (Print) | `ImpSuite::publicUrl()` | R23, R49 |
| 36 | Sub-nav drawn by `ImpPlan_subnav.tpl` (Planner) or by the shell | The shell | R4 |
| 37 | Brand's cleanup removes `studioBadge()`; section 9 keeps today's badge chain for a scope with no brand | The badge chain stays as the no-brand fallback | R44 |
| 38 | "Never NULL" (section 6.1) against the Press Kit's `show_until IS NULL` | Two named `DATE NULL` columns | R45 |
| 39 | Press Kit "never holds a copy" against a PDF published from a design | The PDF is deleted when a photo in it is removed | R46 |
| 40 | Print's heraldry-color and Cinzel defaults for an unbranded scope against the one floor | Navy and Open Sans; heraldry colors one tap away | R51 |
| 41 | Hub row action "Mark posted" (shell) against the post-now kit as the posting moment (Planner) | "Post now" is primary; "Mark posted" only on overdue rows | R42 |
| 42 | Planner bell links built from `UIR` against "public URLs come from `publicUrl()`" | `ImpSuite::publicUrl()` for every stored link | R49 |

## 9. What must stay backwards compatible

The existing Photo Library and Image Studio keep working for anyone with a bookmark, an open tab or a script.

**URLs and their gates**

- `Imp/index/{s}` (with or without `&photo=`) opens the Photo Library. It is never re-pointed at the home page.
- `Imp/upload/{s}`, `Imp/studio/{s}[&photo][&event]`, `Imp/queues/{s}`, `Imp/access/{s}`, `Imp/tags`, `Imp/release`, `Imp/file/{id}.{size}` keep their behaviour, gates and templates.
- Bare `Imp` and `Imp/index` (no scope) change on purpose: they land on the home page of the viewer's first enabled scope. A viewer with no scope gets the same refusal, reworded to "Marketing tools".
- The Kingdom and Park Marketing buttons change on purpose: they always go to the home page, which lists waiting items first.

**Ajax**

- Every existing `ImpAjax/*` action keeps its name, inputs and response shape. Additions are new keys only (`press` on `photo`, `press_error` on `upload`, `key` / `title` / `release` on `help`, `Modules` on the pending counts).
- `ImpAjax/help` with `Doc=imp` returns the same `html` as before.
- `ImpApi.post/get/upload` with a bare action still target `ImpAjax/`.

**Photo rules and stored data**

- No existing table is altered. `release_version` and `credit_required` stay immutable after upload.
- Status values (`active|hidden|removed`, `pending|approved|rejected`, `open|reinstated|removed`), the four core sizes, JPEG quality 0.92, the 5 MB ceiling, the credit format `Photo: {credit}` and the exact line "Photos may never show anyone under 18." do not change.
- The photo file sweep keeps ignoring everything that is not a photo folder; the new `brand/`, `plan/` and `press/` subfolders are outside its glob.
- The kingdom on/off flag in `ork_configuration` keeps its meaning and now governs the whole suite.

**Image Studio behaviour**

- For a scope with no brand anywhere on its ladder, the studio's first render, banner color (navy), font (Open Sans), badge chain (park heraldry, kingdom heraldry, phoenix), swatch rows and reset label are exactly today's.
- `imp-core.js` keeps every export. Its eight node suites pass unedited.
- `ImpConfig` keys the studio and library read today stay, `badge` included; new keys are additions.
- The studio keeps reading the font load state as `fontState`, now an alias of `ImpFonts.STATE`.
- The export path, credit lock and credit-fit logic are not changed by any module. Attach to plan runs through the same export path.

**Code other code depends on**

- `Model_Imp::queue_counts()` keeps its `Shares`, `Takedowns` and `Total` keys.
- The element id `imp-tab-queues-n` that `imp-admin.js` updates stays on the Approvals count.
- `tests/Support/ImpOrgFixture.php` keeps its interface; only the shell adds two cleanup deletes.
- `ImpAccess` method signatures do not change; `finishParkMove()` is an addition. Gate refusal texts are reworded from "photo library" to "Marketing tools"; status codes and payloads are the same. The park-move failure text and the one sentence in `Park::impMoveWarning()` are reworded to say where the move is finished (section 7.9).

**Intended visible changes** (so they are not mistaken for regressions): the tab strip becomes the two-level nav; "Library for" becomes "Working for"; "Studio" becomes "Image Studio"; the My reports header button becomes a sub-nav item; `tests/e2e/imp.spec.ts` is updated for exactly these.

## 10. Build order

Shared files are edited by one task at a time, in this order. Parallel work happens only inside a module's own files.

| Wave | Work | Runs |
|---|---|---|
| 0 | Shell slices 1–3: registry and pure rules; migration, marks and counts; the frame (`ImpPage`, `ImpAjaxBase`, header, `imp-shell*.js`, existing pages on the new header). Then the shared pieces: `imp-fonts.js` extraction and the `fitCredit` export. | serial |
| 1 | Shell hub, handoff and entry points. Brand lib, page, editors, quick panel. Print lib, engine, painter, `imp-pdf.js`, QR, designs. Planner lib, calendar, item card, channels, campaigns, reminders. Press Kit lib, team view, editor, public page, serving. | parallel, one builder per module |
| 2 | Seams, each one task: Image Studio adoption in the order of section 5.3 (Brand, Print, Planner); Photo Library additions (Print, then Press Kit); upload form and photo search (Press Kit); brand sheet and logo pack (needs `ImpPdf` and QR); Press Kit logos and Brand item (needs Brand); Planner to Print and Press Kit attach; Print to Press Kit publish; takedown and park-transfer hooks; profile links, Promote menu, park recruiting link; `controller.Player.php` reminder sweep. | serial |
| 3 | Second wave (SHOULD stories), per module. | parallel, seams serial |
| 4 | Help guides, deploy runbook, e2e updates, full QA. | serial |

Shared files and who may edit them: `imp-studio.js`, `Imp_studio.tpl`, `controller.Imp.php::studio` (wave 2, section 5.3 order); `imp-library.js`, `Imp_index.tpl`, `Imp_upload.tpl`, `imp-upload.js`, `controller.ImpAjax.php`, `class.ImpPhoto.php::search` (wave 2, Press Kit and Print seams); `class.ImpAccess.php`, `class.ImpTakedown.php`, `class.Park.php` (one sentence), `controller.Kingdom.php`, `controller.Park.php`, `controller.Event.php` and their templates (shell tasks only); `imp.css` (shell tasks, plus the export-row phone rules by the studio-to-studio seam); `tests/bootstrap.php`, `migration-classification.json5`, `docs/imp-deploy.md`, `docs/imp-guide.md`, `config.dist.php` (one-line appends).

## 11. Testing and verification

- **TDD.** Every lib rule gets a failing PHPUnit integration test first. Every pure JavaScript function gets a node test.
- **Commands** (from the worktree root): `ENVIRONMENT=TEST php ../../vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=/private/tmp/claude-501/s/356919898956/scratchpad/phpunit-cache --filter Imp` and `node --no-maglev --test tests/js/imp-*.test.js`.
- **After every task that touches a shared file**: the full `--filter Imp` run and every `tests/js/imp-*.test.js` suite must be green, including the eight existing `imp-core` suites unedited.
- **Parity tests** keep twin tables in step: brand color math (PHP and JS, one fixture file), brandable font keys (`ImpBrand::FONT_KEYS` against `ImpFonts`), Planner platforms and size keys (PHP against JS and `imp-core.js`).
- **Contract tests** added by this spec:
  - `ImpRouteTest` asserts every URL in section 9 for a member, a manager and an admin fixture.
  - A provider test asserts each shipped provider's `suite*` methods return the shapes of section 4.2, through `ImpSuite::setProviders()` and for real.
  - A takedown test hides a photo used by a design, a plan attachment, a published design PDF and a press photo, and asserts all four are withheld and the Planner notice is sent once. It then removes the photo and asserts the published PDF's file and the plan attachment's file are gone from disk.
  - A park-transfer test moves a park that has rows in every module and asserts every row follows, that a provider failure (a `false` and a throw) rolls every Marketing row back without an exception, and that `finishParkMove()` then moves every row.
  - A signed-out press test: with the checklist complete and the brand page off, the public press page renders with About and a logo, and neither it nor `kit()` contains an `ImpBrand/file/` URL, an internal mark name, an internal rule, a voice note or a persona.
  - A script-safety test: a plan item title, a design name, a press item title and a campaign name of `</script><b>X` (and an invalid UTF-8 byte) never appear raw in a page, and each page's config still decodes.
  - A design-derived test: an attach or publish with an empty photo list still records the design's photos; a stale `rev` and another kingdom's design are refused.
  - A no-brand test asserts the floor (navy, Open Sans, phoenix) for a scope with nothing saved on its ladder.
- **Browser checks near merge**, with a dedicated test account, never the user's accounts: light and dark themes; 390px and desktop; no sideways scroll; 44px targets; the leave bar; each public page logged out, and its 404 after its switch goes off; a scanned QR code from a printed Letter page.
- **Print output checks**, which only a real render can prove: the Home and Print-shop PDFs open in a PDF viewer with the right page and trim sizes; a Tabloid export at 390px stays under the 4-megapixel strip cap and 25 MB; every cell of an n-up sheet carries the credit; the PNG's physical size reads back as 300 dpi; the smallest QR code scans from 1 m and after a grayscale print; the printing instructions sheet; Share on a phone opens the share sheet on the first tap in the post-now kit and in Print Studio.
- The full e2e suite runs once near merge, not during build-out.

## 12. Non-goals

Not built in this effort, in any module:

- Posting to, reading from, or storing credentials for any social network. No scheduling inside the ORK beyond recording a plan.
- Email, push or SMS from any module. No journalist contact database. No gated downloads.
- New roles, per-module permissions or per-module on/off switches.
- New composer or npm dependencies, or any downloaded third-party code.
- A server-side PDF writer, selectable text in PDFs, CMYK, PDF/X, ICC profiles or spot colors.
- SVG or font uploads; ZIP or macro-enabled document uploads.
- Ad-hoc image uploads into Print Studio, or photo uploads into the Press Kit.
- Saved designs in Image Studio.
- Locks that let an ancestor force a child's brand; brand compliance checks on export; brands for units, households or events.
- AI-written captions or generated artwork.
- Analytics from outside platforms; per-person download tracking.
- Multi-page or double-sided print pieces; formats above A3; award scrolls (Scrollery owns those).
- A public Planner calendar or a public photo library.
- Cron jobs.
- Every item marked LATER in the requirement files.

Failures even if everything "works": a credit-required photo leaves without its credit; a taken-down photo stays usable anywhere; an existing link breaks; a member sees a button that leads to a refusal; a second permission model appears; a kingdom's brand overrides a park's own heraldry or colors; tool pages look medieval or take on group colors; an unconfirmed person's contact details are published; a calendar fills with auto-made overdue items.

## 13. Rulings

Each is: what — why — cost if wrong. The user was not available; every decision below was made without them.

**Structure**

- R1. Ruling: this spec overrides the module design files where they differ, and the module design files remain the detailed reference for everything else — five designs were written in parallel and each guessed at the others; rewriting 750 KB of detail here would create a sixth version to drift — cost if wrong: a builder reads a superseded name in a design file; section 8 lists every one.
- R2. Ruling: every sub-module has its own controller pair, model, CSS and JS, including Brand, whose routes become `ImpBrand/…` and `ImpBrandAjax/…` — four builders appending to three files of 330 to 2,300 lines would collide, and one convention is easier to plan than two; a module's model is still `orkui/model`, so the membrane rule holds — cost if wrong: a reviewer reads "controllers call `Model_Imp` only" literally; then `Model_Imp` gains one-line pass-throughs and nothing else moves.
- R3. Ruling: the Planner's provider is a small facade class `ImpPlan`; the shell registry names it instead of `ImpPlanner` — the Planner's work is spread over ten classes and the shell needs one object to ask — cost if wrong: one `provider` string.
- R4. Ruling: the shell's contract names win (`suite*` lib methods, help topic keys, shell-drawn sub-nav, `ImpSuite::HELP_FILES` as the help whitelist) — the shell is built first and every module plugs into it — cost if wrong: thin adapter methods that could have been direct calls.
- R5. Ruling: five migration files, one per module, named `2026-12-08a` to `2026-12-08e` — the tables are independent and idempotent, and one shared SQL file would be edited by five builders at once; I read the constraint's "one new migration file" as one per module — cost if wrong: concatenate the five into one file; no statement changes.
- R6. Ruling: no shared canvas code is extracted from Image Studio; Print Studio gets its own pure display-list engine, and `imp-core.js` receives exactly one additive export (`fitCredit`) — the studio's drawing code is bound to its own state and guarded by eight test suites, while a flyer needs physical units and strips that the post engine does not have — cost if wrong: a flyer and its matching post share colors, fonts, looks and credit rules but not geometry, and a later refactor could unify the two engines behind the same pure functions.
- R7. Ruling: `imp-fonts.js` is the single home of the font registry; `ImpBrandCore` reads it — both Print and Brand tried to move it, and a registry is not brand logic — cost if wrong: `ImpBrandCore` is no longer free of dependencies; it depends on one small pure file.
- R8. Ruling: the shell owns the header line that includes Brand's quick panel and the `impGate()` line that loads the brand, both guarded by "Brand is shipped" — keeps "modules never edit the header" true — cost if wrong: none; the same two lines, different owner.
- R9. Ruling: `ImpPdf` in the browser is the only PDF writer; press releases and fact sheets get a print stylesheet and no generated PDF; `ImpPressPdf` is not built — a second writer or selectable text needs font embedding, which is outside every design — cost if wrong: a journalist who wants a release as a PDF uses the browser's Save as PDF.
- R10. Ruling: the resolved brand reaches pages only as `window.ImpBrand` from the header — one copy, no extra request — cost if wrong: a page that skips the header has no brand and must call `ImpBrandAjax/get`.

**Single sources of truth**

- R11. Ruling: Brand is the one home of About text; the Press Kit has no About item and renders Brand's About stack; Brand gains a one-line About and its draft helper moves to the first wave — two editable About texts per scope is exactly the "five slightly different versions" failure both requirement files warn about, and keeping it in Brand keeps module dependencies one-way (Press Kit depends on Brand, never the reverse) — cost if wrong: About loses the Press Kit's member-drafts, manager-publishes step and its own Review-by date; only managers edit it and edits go live at once.
- R12. Ruling: saved designs live in the suite-level table `ork_imp_design`; the Planner and Press Kit refer to a design by id and never copy it — a reference cannot go stale or outlive a takedown — cost if wrong: a deleted design leaves an "unavailable" reference, which each reader already handles.
- R13. Ruling: the Press Kit takes logos, usage notes, the logo pack and the brand sheet from Brand through one adapter, serving logo bytes under its own gate — one official logo, one zip builder — cost if wrong: the adapter is one file to change.
- R14. Ruling: the public brand page and the public press page are separate switches; neither requires the other — a group may want a press page without publishing its internal-facing brand guide, and the press checklist already makes going live deliberate — cost if wrong: two decisions for an officer instead of one; the pages link to each other.
- R15. Ruling: profile links for all modules come from one shell call, and the Kingdom and Park files are edited once — two modules were about to edit the same four files with overlapping links — cost if wrong: none.
- R16. Ruling: the event page gets one Promote button with a menu of Plan promotion, Make a post and Make a flyer — three designs each added buttons to a crowded hero — cost if wrong: one more tap to reach "Make a flyer" from an event.

**Handoffs**

- R17. Ruling: only the shell draws the "you are working on a plan item" chip — one pattern in three places, as the Planner's own requirements asked — cost if wrong: none.
- R18. Ruling: attaching to a plan item is always an explicit "Attach to plan" tap that calls `ImpPlanLink`; nothing attaches on the `export` event — downloading a draft is not the same as finishing, and two paths risk double attachments — cost if wrong: one tap more than automatic attachment.
- R19. Ruling: one leave-guard interface (`ImpShell.registerDirty`) and one Ajax form (`ImpApi` with a full route) — three variants were proposed for each — cost if wrong: none.
- R20. Ruling: in every URL `event` is the ORK event id and `detail` is one occurrence — Image Studio's existing `&event=` already means the event id, and an event is an event — cost if wrong: a link built with only `event` opens the next occurrence, not a past one.
- R21. Ruling: one takedown hook, `ImpSuite::photoStatusChanged()`, with availability always derived at read time — a stored flag can go stale and a hook can be missed; deriving makes the hook a convenience — cost if wrong: one extra join when an attachment, design or kit item is read.
- R22. Ruling (reworded in review): park transfer runs every module's update inside the one existing IMP transaction, and any failure rolls back every Marketing row of the park; the park itself has already moved, and the move is finished from the park's Team page (R54) — the park's own save is committed before the hook runs, so "rolls the transfer back" was never what the code does; a park whose Marketing rows move by halves is worse than one whose rows wait together — cost if wrong: a bug in one module's update leaves a park's Marketing data under its old kingdom until someone opens the Team page; the error is logged and the admin who moved the park is told where to finish.
- R23. Ruling (extended in review, see R49): every public, printed or stored URL is built by `ImpSuite::publicUrl()` from `IMP_PUBLIC_URL`, else `HTTP_UI_REMOTE` — a QR code or press link must not follow whatever host an officer happened to browse on — cost if wrong: production must define one constant; the deploy runbook says so, and until it does preflight warns on every ORK-made QR code.
- R24. Ruling: Image Studio does not save designs in this release; `ork_imp_design.module` reserves `'image'` — nobody asked for it and it would mean a second studio rewrite — cost if wrong: "Replace" on a plan image reopens the studio with the item's context, not the exact design.

**Rules and limits**

- R25. Ruling: the two public pages share one header with neutral chrome and a single 4px rule in the brand's primary color; gated tool pages never use brand colors as chrome — a press room should look like the group's, but text on an arbitrary brand color cannot be guaranteed readable — cost if wrong: the public pages look plainer than a bespoke page.
- R26. Ruling: a credit-required press photo satisfies "never leaves without its full credit" by carrying `Photo: {credit}` in its file name, in IPTC metadata and in a printed line beside the download, with "With credit on the image" as a second download; the Press Use consent text must describe exactly this — editorial desks reject watermarked files, and the uploader opts in to press use knowing how the credit travels — cost if wrong: if review reads the suite rule as "visible on the pixels", the on-image version becomes the only public download and must be drawn on the server, which needs a bundled text face; no schema or URL changes.
- R27. Ruling: every uploaded image in every module is capped at 5 MB and re-encoded; Press Kit documents are capped at 8 MB; storage subfolders are `brand/`, `plan/` and `press/` — the base rule says every image, and 8 MB fits the upload limit already deployed — cost if wrong: a large infographic must be exported smaller.
- R28. Ruling: `ImpAccess` authority stands in the Planner: a kingdom officer is a manager of its parks and can edit a park's plan by opening that park's Planner; the roll-up view itself is read-only — "no second permission system" outranks the Planner requirement that a parent can never edit — cost if wrong: a park objects; officers can already edit its photos, events and roster, and private items are the release valve.
- R29. Ruling: the Planner's in-app bell reminders, roll-up and sign-off are in scope even though the shell requirements list them as LATER — the Planner's own requirements make them MUST or SHOULD, and the bell is not email — cost if wrong: more to build and test in the Planner.
- R30. Ruling: the hub's "today" and "this week" use the server's local date; the Planner stores UTC and its facade converts — the ORK has no per-user time zone — cost if wrong: an item near midnight shows on the neighbouring day for someone far from the server's zone.
- R31. Ruling: the no-minors line shows on the Planner item page (it shows and attaches images) and not on the calendar, Brand, Team or public pages — the line follows photos — cost if wrong: one flag per page.
- R32. Ruling: Brand handles and Planner channels stay two lists; the Planner's starter list is prefilled from Brand once — handles are the public "follow us" list, one per platform; channels are the working list of places the team posts, several per platform and some private — cost if wrong: an account renamed in one place is stale in the other.
- R33. Ruling: Print Studio's "logos restricted to some scopes" is not built — Brand has no locks between rungs by ruling, and usage limits are written as Do and Don't rules — cost if wrong: a restricted mark is offered to a scope that should not use it, with only a written rule against it.
- R34. Ruling: the Press Use consent text is a new legal draft that must pass the same counsel review as the media release before launch — the release grants nothing to outside press — cost if wrong: launch waits on legal review; until then no library photo can be public in a press kit.

**Scope and sequence**

- R35. Ruling: build every module's MUST stories first and SHOULD stories as a second wave on the same branch; tables for second-wave features are in the migrations from the start, and any table whose feature does not ship is removed before merge — the designs cover every SHOULD and total thirty tables, and a first wave that works end to end is worth more than five half-finished modules — cost if wrong: a second-wave feature slips to a later release and its table is deleted from the migration.
- R36. Ruling: shared files are edited only by serial seam tasks in a fixed order (section 10) — `imp-studio.js` alone is edited by four modules — cost if wrong: wave 2 is slower than fully parallel work.
- R37. Ruling: the suite is called "Marketing" in the UI and "IMP" in code; the modules are Planner, Photo Library, Image Studio, Print Studio, Press Kit and Brand — the Kingdom and Park button already says Marketing, and volunteers do not know the acronym — cost if wrong: label copy only.
- R38. Ruling: one on/off flag per kingdom governs every module, and unshipped modules are invisible — per-module switches multiply "why can't I see X" questions, and placeholders make the tool look unfinished — cost if wrong: a kingdom that wants only one tool sees them all; `ImpSuite::shipped()` is the one place a later filter would go.
- R39. Ruling: nothing runs on a clock; all time-based behaviour is computed on read — the ORK has no job runner for IMP — cost if wrong: a reminder or a scheduled release appears at the first page load after its time, not at the exact minute.

**Review revisions (2026-12-08)**

Three reviews read this spec and its plan: plan quality (13 findings), architecture and security (14) and marketing practice (17). Every finding was applied except where a ruling below says otherwise. A finding is cited as PQ-n, A-n or M-n.

- R40. Ruling: the Press Kit reads Brand through two actor-free lib methods, `ImpBrand::pressView()` and `ImpBrand::ownFacts()`; PQ-2's fix (a third `resolve()` audience, `'press'`) is not applied as written, and A-1's fix is — the public press page, `isLive()` and the profile links run with no signed-in viewer, the `member` audience would publish internal marks, rules and personas, and an audience string travels through `Model_ImpBrand::brand_resolve()` and an Ajax action, where a caller could ask for it; a method with two named callers cannot be reached by passing a string — cost if wrong: fold `pressView` into `resolve($k, $p, 'press')`; one caller changes.
- R41. Ruling: a `SUITE_PAGES` row may be hidden (`'nav' => false`), and the Press Kit's editor is declared that way; the Planner declares no hidden item page (PQ-3's side suggestion is not applied) — the hub and the Planner must reach `ImpPress/edit` with `new`, `date` and `plan` intact without hardcoding its URL, while the hub's Planner rows already carry the Planner's own `OpenRoute` and `KitRoute` — cost if wrong: one more registry line for the Planner.
- R42. Ruling: the hub's primary action for a Ready or Scheduled post that is due is **Post now**, which opens the post-now kit; "Mark posted" is a small second control on overdue rows only — the success test is "posted from a phone in under a minute", posting happens in the kit, and a one-tap "Mark posted" on the hub records posts that never went out, marks every channel at once and never captures the live-post link a takedown notice needs — cost if wrong: a volunteer who already posted from another app needs one more tap (open the kit, then Mark posted).
- R43. Ruling: for anything made from a saved design the server names the photos: the request carries the design id and `rev`, a stale or unreadable design is refused with "Save the design first.", and the stored photo list is the union of the browser's ids and `ImpDesign::photoIds()` — a dropped id in the browser would silently break the takedown guarantee and the credit line, and the server already holds the truth — cost if wrong: a volunteer must save before attaching or publishing; one extra tap.
- R44. Ruling: `studioBadge()` and `ImpConfig.badge` stay as Image Studio's mark when no brand object reaches the page — section 9 forbids changing a no-brand studio, and `window.ImpBrand` is absent whenever Brand's resolve fails; section 9 outranks the section 5.3 cleanup — cost if wrong: one server call kept that a later cleanup can remove.
- R45. Ruling: `ork_imp_press_item.show_until` and `review_by` are `DATE NULL`, the two named exceptions to section 6.1, written as `NULLIF(:v, '')` — the live and review-due rules already read NULL as "not set", `'1000-01-01'` would read as expired, and `''` is rejected by strict mode — cost if wrong: none; two columns.
- R46. Ruling: when a photo is removed, the Press Kit deletes the file of every published design PDF that contains it (push through `suitePhotoStatus`, and lazily when the team view loads); while a photo is only hidden the file is withheld and kept — a published PDF is a copy of the photo's pixels, and a removal (the minor-safety case) must reach every copy, as it reaches the library's files and the Planner's attachments — cost if wrong: a reinstated-after-removal photo cannot bring the PDF back; it is re-exported from Print Studio.
- R47. Ruling: every `<script>` JSON emission uses `JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE`; A-8 is applied except for its `JSON_HEX_APOS | JSON_HEX_QUOT`, which are required only for JSON printed into an HTML attribute (and stay pinned on the brand quick panel) — `JSON_HEX_TAG` is what stops `</script>`, the quote flags protect attribute contexts, and existing source-contract assertions read literal quotes — cost if wrong: add the two flags and change those assertions to decode the config first.
- R48. Ruling: a schema change after the tables exist is an edit to the `CREATE TABLE` plus a one-off local `ALTER TABLE`, checked with `SHOW CREATE TABLE`; A-14's problem is accepted and its fix (drop and recreate the table) is not — parallel builders share the test database, a dropped table takes their fixture rows with it, and destructive steps are ruled out for this unattended run — cost if wrong: a local table can drift from its file; the `SHOW CREATE TABLE` check and the schema test are the guard.
- R49. Ruling: links stored for other people (bell notices, feed links) and copied public links are built with `ImpSuite::publicUrl()`, never `UIR`; without `IMP_PUBLIC_URL` the fallback upgrades `http://` to `https://` for a production host, ORK-made QR targets never raise the "not secure" warning, and preflight instead warns that the server has no fixed public address — `HTTP_UI_REMOTE` follows the request's `Host` header, so a crafted header could otherwise put a foreign link in someone else's bell, and a warning on every default flyer teaches volunteers to ignore preflight — cost if wrong: a non-production host that should be https is not upgraded; it defines the constant.
- R50. Ruling: every Brand mark upload requires the attestation "This is not a photograph of people.", worded by `ImpBrand::MARK_ATTEST`; A-13 is applied except that the sentence is Brand's own constant, not `ImpPress::attestationText()` — marks reach public pages and print outside the library's no-minors and takedown rules, and Brand must not depend on the Press Kit (R11 keeps that dependency one-way) — cost if wrong: two constants hold the same sentence.
- R51. Ruling: a new flyer for a scope with no saved brand starts on navy and Open Sans, with heraldry colors offered first in the Color panel and a one-line nudge — one floor across both studios is what the no-brand contract and the Image Studio compatibility check require — cost if wrong: unbranded parks' first flyers all look the same until someone taps a heraldry swatch or sets up Brand.
- R52. Ruling: file sharing on a phone is always called synchronously from the tap with a file that already exists: the post-now kit prefetches each row's image, and Print Studio uses Share then Share now — WebKit refuses a share that follows a fetch or a render, and the kit is the phone-first posting moment — cost if wrong: extra mobile data for kits nobody shares (about one image per channel row).
- R53. Ruling: the public press page follows the order of the requirement and the module design (one-liner, media contact, News with releases and statements together, About, fact sheet, photos, logos, documents), and its footer always carries the removal line — a reporter's first questions are who this is and what is new, and a statement on a bad-news day must not sit below the fact sheet — cost if wrong: section order and one footer line.
- R54. Ruling: a failed Marketing move after a park transfer is finished from the park's Team page through `ImpAccess::finishParkMove()`, and a provider that throws while counting fails the move cleanly instead of escaping — the park's own move is already committed, saving the park again does nothing, and with four more modules in the path a failure is more likely than before — cost if wrong: one idempotent call on each Team page load for a park manager.
- R55. Ruling: module models override `__call` to throw, both controller traits are `protected` throughout, and `ask()` and the hooks restore a provider's actor — the base model forwards unknown methods to an actor-less lib instance, the router treats public methods as actions, and providers are shared singletons; each is a quiet way around the membrane or the audit trail — cost if wrong: three small guards and their tests.
- R56. Ruling: two fixes land in a different task than the finding named, with the same outcome: the export row's phone layout is built once by the studio-to-studio seam and only used by the Planner seam (M-4), and the Team page's finish-the-move call reaches the lib through a `Model_Imp` method added by the frame task (A-3); no task changes wave — two seam tasks restyling one row would fight, `model.Imp.php` is already taken in the hooks task's wave, and the wave structure must stay file-disjoint — cost if wrong: none for the user; a reviewer finds the change one task away from where the finding pointed.
