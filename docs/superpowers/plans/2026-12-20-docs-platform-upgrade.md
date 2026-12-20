# Docs Platform Upgrade (from Impeccable critique, 2026-12-20)

Scope chosen: findability first, then everything except annotated screenshots (O15) and "Was this helpful?" feedback (O16).
File: `orkui/template/default/docs_modal.tpl`. Baseline score 22/40.

## Shared data/API contract (all work packages obey this)
- **Open API:** `orkDocOpen(articleId?, anchorId?)` — opens the modal, optionally at an article (and h3 anchor). `orkDocOpen()` with no args restores last place for the session (else welcome).
- **Deep links:** URL hash `#help/<articleId>[/<anchorId>]`; opening pushes history, Back steps out/closes, load with a `#help/...` hash auto-opens. h3 anchors get ids `<slug-of-heading>` generated at render time.
- **Article fields (data, optional):** `audience: 'player' | 'officer' | 'admin'` (replaces/extends `officer:true`, which stays valid = 'officer'), `since: '3.5.x'` (badge), `related: ['article-id', ...]`.
- **Cross-links inside bodies:** `<a href="#help/<articleId>" class="orkdoc-xref" data-doc="<articleId>">Title</a>` — click navigates inside the modal.
- **Callouts:** `<blockquote class="orkdoc-callout orkdoc-callout--tip|note|warning|officer"><strong>Tip:</strong> …</blockquote>` (variants styled in CSS with `--ork-*` tokens, icon + text label; legacy plain `<blockquote>` still renders).
- **Task index:** `ORKDOC_TASKS = [{label:'Give an award', article:'giving-awards', anchor?:'…', audience:'player|officer|admin'}]` rendered on the welcome screen.
- **Contextual help buttons (outside the modal):** `<button type="button" class="orkdoc-help-btn" data-tip="Learn more about Court Planner in the ORK help library." aria-label="Learn more about Court Planner in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('court-planner')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>`; CSS for `.orkdoc-help-btn` lives in docs_modal.tpl (it is included on every page). Only on pages with a matching article; revised-frontend theme only; no `title` tooltips, no native dialogs.

## Work packages
- **E1 Engine (CSS + JS outside ORKDOC_DATA):** deep links/history/remember state; role-based welcome (3 paths, recently viewed, task index); xref + Related block; callout CSS (tip/note/warning/officer) + dark; audience chips + player filter (admin articles collapsed for non-admins' view); "On this page" TOC (≥5 h3s); search v2 (tokenized AND, stem, rank, snippets in main pane, highlight in article, synonym map, no-result help with Discord fallback); keyboard (`/`, arrows, Enter, `[` `]`); mobile (search + index in main pane, scrim, 44px targets); a11y (dialog role, aria-modal, focus trap, return focus, `aria-expanded`, real hrefs, visible focus, crown sr text); dark-mode heading band fix; left-align paragraphs; hide duplicate leading h2 title; since badges; print / "open as page" view; replace hex literals with `--ork-*` tokens where an equivalent exists.
- **C1/C2/C3 Content (ORKDOC_DATA only, split by section ranges):** add `audience`/`since`/`related`; convert "see **X**" to xrefs; convert blockquotes to callout variants (every "permanent/cannot be undone" → warning); convert prose procedures to `<ol>` steps with the bold button first; remove duplicated leading `<h2>` title; author `ORKDOC_TASKS` (20–30 entries, C1 owns it).
- **H1 Hooks:** add `.orkdoc-help-btn` to revised-frontend pages that have a matching article (Court Planner, Admin Tasks cards, attendance entry, Recommendations / Manage Recs, Survey builder, Qualification Tests, Move Player/Merge, Event planning, Sign-In Links, Scrollery, Reports index, Principalities…).
- **L1 Lazy-load (after all above):** move `ORKDOC_DATA`/`ORKDOC_TASKS` into a separate cached JS file fetched on first open, keep search working, no flash.

## Verification
php -l; node parse; unique ids; every `related`/xref/task target exists; Chrome: desktop + 390px iframe + dark, deep link, Back, keyboard-only walk, search; detector rerun.
