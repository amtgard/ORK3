# Font sizes, corners and shadows

The variables live in `orkui/template/default/style/tokens.css`. Use the nearest step for anything new. Colours have their own guide: [css-colors.md](css-colors.md).

## Font sizes

Use the `--ork-font-size-*` steps for ordinary text: 9, 10, 11, 12, 13, 14, 15, 16, 18, 20, 22, 28, 32 and 36px. They are written in rem, so text grows for people who enlarge it in their browser. The sizes below stay hardcoded because each one is tied to a specific job.

| Feature | Why it stays | Where | Count |
|---|---|---|---|
| 16px form fields | iPhones zoom the page when a focused field is under 16px. The size must stay at exactly 16px even if the scale changes later. | `revised.css`, `orkui.css`, `reports.css`, `survey.css`, `survey-build.css`, `survey-results.css`, `court-planner.css`, `populationexplorer.css`, `event-board.css`, `Court_detail.tpl`, `QualTest_take.tpl`, `SignIn_index.tpl`, `Survey_index.tpl`, `Playernew_index.tpl`, `SelfReg_form.tpl` | 34 |
| Scrollery certificates and their page | Sizes are part of the artwork and its text fitting. The page also loads without the site theme, so the variables do not exist there. | `Scrollery_render.tpl`, `scroll/_text.tpl`, `scrollery.css`, `scrollery-hand.css`, `scrollery-signature.css` | 35 |
| Court Cards | Real 4 x 3.5 inch cards in point sizes, so the preview matches the printout. | `.cp-card*` in `Court_detail.tpl` | 17 |
| Print styles | Paper sizes, separate from the screen. | `@media print` in `Court_detail.tpl`, `Reports_laddergrid.tpl`, `Admin_guide.tpl`; the print header in `StateOfAmtgard_index.tpl` | 8 |
| Text written into a new window | The new window does not load the variables. Covers the dietary summary printout, inline sizes in the RSVP and attendance tables that printing copies, and the "Preparing the Scrollery scrolls" tab. | `Eventnew_index.tpl`, `Court_detail.tpl` | 9 |
| Large one-off sizes, 40px and up | Big result, error and empty-state icons, quiz scores and the years-played number. | `QualTest_take.tpl`, `Playernew_index.tpl`, `Playernew_reconcile.tpl`, `SelfReg_form.tpl`, `SignIn_index.tpl`, `Reports_beltlineexplorer.tpl`, `.acr-state-icon` in `revised.css` | 10 |
| Tiny marks, under 9px | Reorder arrows, compact badges, small icons inside chips and chart month labels. No step is within 10%. Includes the 0.1px jQuery UI resize handle. | `Court_detail.tpl`, `Parknew_index.tpl`, `Playernew_index.tpl`, `Reports_heraldry.tpl`, `Admin_index.tpl`, `Scrollery_create.tpl`, `orkui.css` | 10 |
| Relative sizes (em, %) | They scale with the text around them. Includes the recap pages, which are sized entirely this way. | `Recap_index.tpl`, `Recap_trends.tpl`, `Reports_roster.tpl` and others | 124 |
| Zero, `inherit`, `initial`, `large` and one old IE hack | Zero hides text. `large` is only in the ORKremental game. | `revised.css`, `default.tpl`, `Admin_player.tpl`, `QualTest_take.tpl`, `Playernew_index.tpl`, `Reports_orkremental.tpl` | 17 |

### Sizes set through other variables

- **Award list density** (`--cp-row-font`, `--cp-row-num`, `--cp-chip-font` in `Court_detail.tpl`): the cozy, comfortable and compact settings each have their own sizes.
- **Survey page on wide screens** (`.sv-root` in `survey.css`): from 900px wide, `--ork-font-size-sm` becomes 14px and `--ork-font-size-base` becomes 15px, so the survey reads larger on a monitor. The other steps do not change there.

### Next steps chosen instead of the nearest one

The nearest step would have made two different sizes equal, so these went one step further. All are still within 10%.

| Rule | Was | Now | Kept different from |
|---|---|---|---|
| `.si-btn-primary` on phones | 17px | 18px | 16px on larger screens |
| `.pna-congrats-banner` | 12.5px | 13px | its phone size, 11.5px, now 12px |
| `.dp-al-name` | 12.5px | 13px | `.dp-al-seg`, 11.5px, now 12px |
| `.sc-seg--mini .sc-seg-btn` | 11.5px | 11px | the full-size button, 12px |
| `.evb-help-in code` | 12.5px | 13px | other code in the same help, 12px |
| `.ev-rsvp-portal .ev-rsvp-menu-item` | 12.5px | 13px | the same item outside the portal, 12px |
| Help titles in the award and population explorers | 17px | 18px | section headings, 16px |

### Not covered

Font sizes in `.js` files, chart options (`fontSize: '11px'`) and sizes set by script (`el.style.fontSize`) were not changed.

## Corners and shadows

Use a `--ork-radius-*` or `--ork-shadow-*` variable from `orkui/template/default/style/tokens.css`. Every shadow variable has a light and a dark value.

### Corners

| Variable | Size | For |
|---|---|---|
| `--ork-radius-xs` | 3px | Swatches, thin bars, tiny tags |
| `--ork-radius-sm` | 4px | Small tags, small buttons |
| `--ork-radius-md` | 6px | Buttons, form fields |
| `--ork-radius-lg` | 8px | Cards and panels |
| `--ork-radius-xl` | 10px | Larger cards, count badges |
| `--ork-radius-2xl` | 12px | Dialogs, sign-in cards, soft badges |
| `--ork-radius-pill` | 999px | Fully round ends, whatever the height |

Use `50%` for a circle and `0` to square off a corner. Corners can be mixed: `var(--ork-radius-lg) var(--ork-radius-lg) 0 0`.

### Shadows

| Variable | For |
|---|---|
| `--ork-shadow-card` | Resting card, nearly flat in dark mode |
| `--ork-shadow-tile` | Resting card that stays raised in dark mode |
| `--ork-shadow-card-hover` | The same card when hovered |
| `--ork-shadow-raised` | Selected tab or segment |
| `--ork-shadow-knob` | Moving part of a switch or slider |
| `--ork-shadow-dropdown` | Menus, popovers, and tiles that lift a long way on hover |
| `--ork-shadow-tooltip` | Small help bubbles |
| `--ork-shadow-float` | Toasts and bars floating over the page |
| `--ork-shadow-bar`, `--ork-shadow-bar-strong` | Footer inside a page; bar fixed to the bottom of the screen |
| `--ork-shadow-panel` | Stand-alone page card, such as sign-in |
| `--ork-shadow-dialog`, `--ork-shadow-modal` | Small confirmations; large dialogs |
| `--ork-shadow-focus`, `-focus-wide`, `-focus-indigo`, `-focus-green` | Focused form fields |

### Corners and shadows left on purpose

#### Shadows

| Feature | Why it stays | Where |
|---|---|---|
| Schedule board blocks | Stripe, selection ring, drag and conflict layers are stacked in one shadow and depend on each other. | `event-board.css` |
| Selected, pinned and unsaved rings | The ring is the only sign of the state, and its colour matches the feature. Includes court mode choice, status blocks, pinned parks and kingdoms, current quiz step, selected beltline node, unsaved settings. | `Court_detail.tpl`, `Court_list.tpl`, `Kingdomnew_index.tpl`, `Parknew_index.tpl`, `Playernew_index.tpl`, `QualTest_take.tpl`, `Reports_beltlineexplorer.tpl`, `Reports_laddergrid.tpl`, `default.tpl`, `reports.css`, `revised.css` |
| Strong keyboard focus rings | Solid or darker than a normal field focus, for controls with no other focus sign. | `Court_detail.tpl`, `QualTest_manage.tpl`, `QualTest_question.tpl`, `Reports_laddergrid.tpl`, `Weather_index.tpl` |
| Row markers | A coloured bar inside the left edge: open row, needs attention, passed to local, dismissed, granted, unread. | `Court_detail.tpl`, `recs-manager.css`, `Playernew_index.tpl` |
| Badge and tab edges | Thin inner lines on staged, given and skipped badges, and the underline of the selected court tab. | `Court_detail.tpl`, `Court_list.tpl`, `court-planner.css`, `Kingdomnew_index.tpl`, `Parknew_index.tpl` |
| Rank picker | The chosen rank lifts and gets a green or blue ring for held or given. | `revised.css`, `court-planner.css`, `recs-manager.css`, `rank-filter.css` |
| Pulses | Glow frames of an animation. Each frame has to match the next. | `default.theme`, `Admin_permissions_global.tpl`, `Eventnew_index.tpl`, `Playernew_index.tpl`, `revised.css` |
| Swatch and dot edges | Keep a pale swatch visible on a pale page. | `Playernew_index.tpl`, `recs-manager.css`, `revised.css` |
| Heraldry frames | Frame the artwork. | `Atlas_index.tpl`, `revised.css`, `orkui.css` (lightbox) |
| Kingdom map | Brown shadow that belongs to the old-map frame. | `revised.css` |
| Buttons on a banner photo | A heavier shadow keeps them readable on any picture. | `revised.css` |
| Call-to-action glow | Begin test button, welcome card and icon. | `QualTest_take.tpl`, `Playernew_index.tpl` |
| Live page | Gold toast glow and the ringed search results. | `Live_index.tpl` |
| One of a kind | Top navigation bar, survey results side drawer, survey prompt underline, Google Maps window in dark mode. | `orkui.css`, `survey-results.css`, `survey-build.css`, `revised.css` |
| Edge line on dark tooltips | A border drawn as a shadow. | `Kingdomnew_index.tpl`, `Parknew_index.tpl`, `revised.css` |

#### Corners

| Feature | Why it stays | Where |
|---|---|---|
| Heraldry and thumbnails | Frames around artwork. | `Atlas_index.tpl`, `Unit_index.tpl`, `Reports_heraldry.tpl`, `Search_unit.tpl`, `Unit_unitlist.tpl`, `default.tpl`, `court-planner.css`, `orkui.css`, `revised.css` |
| Printed court card | Drawn to paper measurements. | `Court_detail.tpl` |
| Court hero icon | A 72px tile with the only 16px corner. | `revised.css` |
| Report table edge | PHP writes half of the value. | `Admin_permissions.tpl` |

#### Pages these variables do not reach

`Scrollery_render.tpl` does not load `tokens.css`, so the stylesheets it shares (`scrollery.css`, `scrollery-hand.css`, `scrollery-signature.css`) and the certificates in `scroll/` keep plain values.

### To standardize later

- `Court_list.tpl`, `Kingdomnew_index.tpl` and `Parknew_index.tpl` repeat the same court badge edges and mode rings.
- The schedule board repeats its block shadow with and without a stripe. A small set of `--evb-*` variables would cover it.
