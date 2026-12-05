# Award internal notes Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** Make public and internal court text visually distinct, and show the internal note to court managers on the (i) award popup.
**Architecture:** Markup/CSS only on the two court templates; one new field on `AwardProvenance`'s `Court` payload, rendered by `award-info-modal.js`. The tasks share no files.
**Spec:** `docs/superpowers/specs/2026-12-04-award-internal-notes-design.md` (read it first).

## Global Constraints
- Branch `feature/award-internal-notes`. Do NOT commit, stage, stash or switch branches. Never touch `system/lib/ork3/class.Authorization.php` (its local diff is intentional).
- Templates are plain PHP, not Smarty. Tooltips are `data-tip`, never `title`. No native confirm/alert.
- Dark mode via `html[data-theme="dark"]`; `orkui.css` has `#theme_container` textarea rules that beat plain class selectors, so verify specificity.
- SQL only in `system/lib/ork3/`.

## Review Focus
- Viewer who cannot manage the conferring court (anonymous, the recipient, another park's officer): the response has no internal note at all.
- JS-built court rows (new add, walk-on, heartbeat re-render) look the same as server-rendered rows.
- Inherited-rec ghost text, cleared and Monarchy Only states still lay out correctly over the tinted box.
- Long text never runs under the corner icon; icon never blocks clicks or the resize handle.
- Internal note with HTML characters or line breaks renders escaped, line breaks kept.

### Task 1: Court field styling and order
**Files:** Modify `orkui/template/default/Court_detail.tpl`, `orkui/template/default/Court_record.tpl` (editing these `default/` templates is correct: they are the only court pages).
**Produces:** wrapper `<div class="cp-fieldbox cp-fieldbox-public|cp-fieldbox-internal">` holding exactly the textarea plus `<i class="fas fa-bullhorn|fa-eye-slash cp-fieldbox-icon" aria-hidden="true">`.

- [ ] In `#cp-adhoc` modal, move the Public Comment field above Internal Notes. Keep all ids.
- [ ] Wrap public textareas: `#cp-adhoc-pubcomment`; `cp-pubcomment-{id}` (all server branches and every `cpPubCommentFieldHtml` return); `#cp-grant-reason`; Record Court `cp-rec-cite-textarea-{id}` (server and JS-built) and `#cp-rec-walkon-cite`. Wrap internal textareas: `#cp-adhoc-notes`; `cp-notes-{id}` (server and `cpAppendAwardRow`).
- [ ] CSS: faint green (public) / faint yellow (internal) textarea background in both themes; icon absolute bottom-right, left of the resize grip, `pointer-events:none`, muted green/amber; textarea padding keeps text clear of it. Existing green/yellow borders stay. Readonly/disabled Record Court textareas still read as disabled. Where a collapsed/hidden class toggles the textarea, the icon hides with it.
- [ ] Check every JS that walks from these textareas (parentNode, nextSibling, closest, innerHTML rebuild at the heartbeat sync) still works.
- [ ] Verify: `php -l` both files; render each page and check in the browser or by computed style if possible; say what was not verified.

### Task 2: Officer Only note in the award popup
**Files:** Modify `system/lib/ork3/class.AwardProvenance.php`, `orkui/template/revised-frontend/script/award-info-modal.js`, `orkui/template/revised-frontend/style/award-info.css`; Test `tests/Unit/AwardProvenanceTest.php` (plus a DB-backed test beside the existing `Court*Test.php` / `CourtFixture.php` if that harness fits).
**Produces:** `Court.InternalNote` (string) in the `award_info` payload, present only when `Ork3::$Lib->court->canManage($viewer, KingdomId, ParkId)` is true for the conferring court and the trimmed `court_award.notes` is non-empty. Otherwise the key is absent. Pure helper for the gate: `public static function internalNoteFor(string $notes, bool $viewerManagesCourt): ?string`.

- [ ] Failing test first: manager + `"  Regent objects  "` gives `"Regent objects"`; non-manager gives null; manager + `"   "` gives null. Run it, see it fail, implement, see it pass.
- [ ] `courtLine()` takes the viewer, selects `ca.notes`, adds the key through the helper; `canManage` is not called for viewer 0. Update the class docblock (court details otherwise mirror the public report; this one field does not).
- [ ] JS: own section after Court, icon `fa-eye-slash`, heading `Officer Only`, text escaped with `esc()`, line breaks preserved, faint yellow box readable in both themes; omitted when the key is absent. The per-page response cache needs no change.
- [ ] Verify the endpoint `PlayerAjax/award_info/{id}` anonymously against a given award on a completed court with a note (find one or report none exists): no `InternalNote`. Do not log in or out as `heraldsbridge`/`admin`.
- [ ] Run `vendor/bin/phpunit tests/Unit/AwardProvenanceTest.php`.
