# Shared Form-Field Focus Highlight Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development or superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** Every text field, dropdown and textarea shows the same focus stroke, drawn by one shared rule that pages only parameterise.

**Architecture:** A new stylesheet `orkui/template/default/style/form-focus.css`, linked once in `default.theme`, owns the only field-focus rule and two custom properties. Pages with an accent set the colour property on their scope; special fields set a property too. All per-module field-focus highlight declarations are deleted, and a Node test fails if one comes back.

**Tech Stack:** CSS custom properties, `node --test` (`npm run test:js`), Playwright (headless Chromium).

**Spec:** the owner's request: "consistency between form field highlights, ensuring that each form field uses simple, referenced CSS instead of independent styles. I'm okay if the highlight color matches the page accent color where there is one found (such as in kingdom/park profiles) and uses the blue everywhere else."

## Global Constraints

- Stroke: solid, `--ork-focus-width: 2px`, `outline-offset: -1px`. Outline, not border or box-shadow, so nothing shifts and borderless fields still show 2px.
- Blue: `#2b6cb0` light, `#63b3ed` dark (`html[data-theme="dark"]`).
- Text-like inputs, `select`, `textarea` only. Checkboxes, radios, ranges, file, colour and buttons keep their own focus treatment.
- Customise only by setting `--ork-focus-color` / `--ork-focus-width` on a scope. The single `!important` lives in the shared rule (global dark input rules are keyed on `#theme_container`).
- Only highlight declarations (`outline*`, `border*` colour/style, `box-shadow`) are removed from old rules; focus background changes stay.
- Never edit or stage `class.Authorization.php`. No commits unless the owner asks.
- The tournament registration changes already in the tree are uncommitted and must survive.

## Accent map (all in `form-focus.css`)

| Scope | `--ork-focus-color` |
|---|---|
| `html:has(.kn-hero)` | `var(--kn-accent)` |
| `html:has(.pk-hero)` | `var(--pk-accent)` |
| `html:has(.pn-hero)` | player's `--pn-accent`, lightness capped (light) or floored (dark) so any chosen colour reaches 3:1 |
| `html:has(.ev-hero)` | `var(--ev-accent)` |
| `.rp-root` | `var(--rp-accent)` |
| `.sv-root, .sv-scope` | `var(--sv-accent)` (mixed with white in dark) |
| `.pe-root, .pe-help-overlay` | `var(--pe-accent)` |
| `.rm-wrap, .rm-modal-overlay` | `var(--rm-accent)` |
| everything else | the blue |
| fields on a dark header band | white |
| `.evb-entry-invalid` | `var(--ork-red-danger)` |
| `.evb-block-editing .evb-entry` | `--ork-focus-width: 0` (inline editor on a coloured block) |

Composite controls (a bordered box around a borderless input) add class `ork-field-group`: the box takes the stroke, the inner field does not.

## Review Focus

- A borderless input inside a rounded wrapper: one stroke on the visible box, never two.
- A pale or very dark player-chosen accent: stroke contrast of at least 3:1 against the field's surroundings.
- A field on a dark header band: stroke visible.
- Dark mode: the `#theme_container` input rules must not mute the stroke.
- Modals appended to `<body>`: they take the page accent, or the blue.

## Tasks

### Task 1: Guard test

**Files:** Create `tests/js/lib/focus-rules.js`, `tests/js/form-focus.test.js`.

**Interfaces:** Produces `findFieldFocusRules(rootDir) -> [{file, line, selector, declarations}]`, listing every rule outside `form-focus.css` whose selectors are all focus selectors, include one whose subject is a text control (tag, or a class/id used on one in markup), and which declares a highlight property.

- [x] Test `no module draws its own field focus highlight`: the list is empty.
- [x] Test `the shared stylesheet is linked and defines both properties`: `default.theme` links `form-focus.css`; it contains `--ork-focus-color` for light and dark and `--ork-focus-width: 2px`.
- [x] Run `npm run test:js`; both fail, the first listing the existing offenders.

### Task 2: Shared stylesheet

**Files:** Create `orkui/template/default/style/form-focus.css`; modify `default.theme` (link after `orkui.css`, `filemtime` cache-buster like its neighbours).

- [x] Implement tokens, the rule, the `ork-field-group` rule and the accent map.

### Task 3: Remove independent styles

**Files:** every file Task 1 lists (revised.css, event-board.css, reports.css, survey*.css, populationexplorer.css, court-planner.css, orkui.css, default.theme and templates, including the tournament-only rule).

- [x] Strip highlight declarations with a one-off script built on `findFieldFocusRules`; drop rules left empty; in mixed lists remove only the field selectors.
- [x] Replace the two `:focus-within` wrapper rules (`.pe-chips`, `.cp-cn-people-box`) with the `ork-field-group` class in their markup.
- [x] Read the whole diff; `npm run test:js` and `vendor/bin/phpunit -c phpunit.xml.dist` pass (known unrelated failures excepted); `php -l` on changed templates.

### Task 4: Browser verification

- [x] Headless sweep as a test account: on each route, force `:focus` (CDP `CSS.forcePseudoState`) on every text control, hidden modal fields included, in light and dark. Assert `outline-style: solid`, width `2px` (or an intentional 0), colour equal to the scope's `--ork-focus-color`.
- [x] Report fields with contrast below 3:1 and borderless fields inside bordered wrappers; fix through variables or `ork-field-group`, re-run.
- [x] Screenshots: kingdom, park, player, event, report, tournament, login; light, dark, 390px.
- [ ] Independent fresh-agent check of the same pages by real clicking and tabbing. (Partial: diff review and scripted focus only; its screenshot script was refused by the permission system.)
- [x] Sign out the test session; remove its password entry.
