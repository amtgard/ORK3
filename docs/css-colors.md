# Colours in the ORK stylesheets

Font sizes, corners and shadows: [css-sizes.md](css-sizes.md).

Use a `--ork-*` variable for every ordinary colour. That is what lets dark mode, and any later theme, change the site from one place. A hardcoded colour is right only when the colour itself means something, such as a rank, a status or a neighborhood.

## Which variable to use

All of them have light and dark values. They live in `orkui/template/default/style/tokens.css` and at the top of `orkui.css` in the same folder.

| For | Use |
|---|---|
| Page, card, nested panel | `--ork-bg`, `--ork-card-bg`, `--ork-bg-inset` |
| Header bands, hover | `--ork-bg-secondary`, `--ork-surface-hover` |
| Text, from strongest to faintest | `--ork-text-strong`, `--ork-text`, `--ork-text-secondary`, `--ork-text-muted`, `--ork-text-lighter` |
| Text on a filled button or pill | `--ork-text-on-accent` |
| Outer edge, line inside a card, form field | `--ork-border`, `--ork-divider`, `--ork-input-border` |
| Links, selected pill, focus outline | `--ork-link`, `--ork-accent`, `--ork-focus-ring` |
| Buttons | `--ork-btn-primary-bg`, `--ork-btn-secondary-bg`, `--ork-btn-danger-bg`, each with a `-hover-bg` version |
| Status words and icons on a normal surface | `--ork-status-success`, `-warning`, `-danger`, `-info` |
| Message boxes | `--ork-alert-success-bg`, `-border`, `-text`, and the same for `warning`, `danger`, `info` |
| Edges of pale coloured boxes | `--ork-line-info`, `--ork-line-success`, `--ork-line-danger`, `--ork-line-danger-soft` |
| Text in a pale blue box, hovered blue links | `--ork-text-info` |
| Quiet red box, deep blue fill, image backdrop | `--ork-bg-danger-soft`, `--ork-bg-navy`, `--ork-bg-backdrop` |
| Tooltips | `--ork-tip-bg`, `--ork-tip-text` |
| Green, bright blue and teal buttons with white text | `--ork-btn-success-bg`, `--ork-btn-bright-bg`, `--ork-btn-teal-bg` |
| On/off switches | `--ork-toggle-on`, `--ork-toggle-off`, `--ork-toggle-knob` |
| Edge of a focused form field | `--ork-input-focus` |
| Green icon buttons | `--ork-success-bright` |
| Small badges | `--ork-badge-green-bg`, `-text`, and the other badge colours |

## Similar shades

When several hardcoded colours are within 10% of each other in every channel, they become one:

- If an existing variable is within that range, use it.
- If not, add a variable set to their average, weighted by how often each is used.

Keep two shades apart when the difference shows something, such as a button and its hover, and do not let text contrast drop below 4.5:1.

## The check

`node bin/check-css-colors.js` fails when a change adds a hardcoded colour, or uses an `--ork-*` variable that nothing defines. It runs before each commit and on pull requests. Colours that were already there do not fail it.

If it stops you:

1. Use a variable from the table above. This is nearly always the answer.
2. If the colour means something, add the rule to `docs/css-intentional-colors.json`, then run `node bin/check-css-colors.js --write-docs`.
3. For a single exception, say why on the same line: `color: #1877f2; /* color-ok: Facebook brand blue */`

`node bin/check-css-colors.js --report` shows how many are left to convert in each file.

The check does not read colours in `.js` files, print styles, or black and white shadows.

## Intentional colours

These are set aside: the cleanup leaves them alone, and themes should not change them. The last column notes where one feature's colours are defined more than once.

Plain success and error messages are not listed. They should use the alert and status variables.

<!-- catalogue: written by bin/check-css-colors.js --write-docs -->

### Awards and ranks

| Feature | What the colours mean | Where | To standardize later |
|---|---|---|---|
| Neighborhoods (ladder grid) | The five neighborhoods: battle blue, sword slate, crown gold, flame red, serpent green. Used on column groups, knighted cells, hovers and filter pills. | `Reports_laddergrid.tpl` | Each colour is repeated across headers, cells, hovers and pills. One small set per neighborhood would cover them all. |
| Ladder grid court marks | Crown gold, added green, recommended amber and removed red while building a court from the ladder grid. Masters purple. | `reports.css`, `Reports_laddergrid.tpl` |  |
| Ladder rank pill | Rank 1 to 10 as a teal to gold ramp, M inverted. Deliberately avoids true green and red so a rank never reads as approved or rejected. | `rank-pill.css` | Already one shared component. |
| Rank picker circles | Held ranks green, ranks being given or recommended blue, already on this court orange. | `revised.css`, `court-planner.css`, `recs-manager.css`, `Scrollery_create.tpl` | Three separate versions with different greens and blues. |
| Ladder maxed and master | Gold for a maxed ladder or a master. | `revised.css` |  |
| Class level badges | At max level, about to level, just levelled. | `revised.css` |  |
| Class progress on the dashboard | Green bar while levelling, orange at the top level. Green dots are weeks attended. | `Playernew_index.tpl` |  |
| Dashboard celebrations | Gold for congratulations and anniversaries, green for a welcome. | `Playernew_index.tpl` |  |
| Bonus credits | Gold star and badge. | `Playernew_index.tpl` |  |
| Court award types | Award type on a court: ladder, title, award, paragon, masterhood, knighthood, custom, note. | `Court_detail.tpl` | Peerage colours differ between here and State of Amtgard. |
| State of Amtgard peerages | Knight red, paragon purple, master teal. | `StateOfAmtgard_index.tpl` | See Court award types. |
| Beltline roles | Squire, man-at-arms, woman-at-arms, page, lord's page. | `Reports_beltlineexplorer.tpl`, `reports.css` |  |
| Top placings | Gold, silver and bronze for first to third. | `Admin_topparks.tpl`, `reports.css`, `StateOfAmtgard_index.tpl` | Two different sets of gold, silver and bronze. |
| Legend status and Memories | Gold treatment reserved for Legends. | `Legend_index.tpl`, `revised.css` |  |
| In Memoriam pill | Parchment tan beside a deceased player's name, so it never reads as a status or a warning. | `orkui.css` |  |

### Artwork

| Feature | What the colours mean | Where | To standardize later |
|---|---|---|---|
| jQuery UI theme | The stock ui-lightness theme that ships with the date picker library, matched to its image files. | `orkui.css` | Dark mode already uses the site variables. Light mode could follow if the picker is restyled. |
| Scrollery certificates | Printed parchment and ink. A certificate looks the same in every theme. | `scrollery.css`, `scrollery-hand.css`, `scrollery-signature.css`, `scroll/` |  |
| Printed court packet | Sheets and cards are paper in both themes: white with dark ink and ruled lines, so the preview matches what prints. | `Court_detail.tpl` |  |
| Profile designer | The colours players can pick, and small sample pictures of what each option does. | `Playernew_index.tpl` |  |
| Profile header text | Light text over the player's own picture or gradient. The same in both themes. | `Playernew_index.tpl` |  |
| Page headers | Starting colour behind the banner at the top of kingdom, park, event list and court pages. Dark in both themes, and usually replaced by the colour of the heraldry. | `revised.css`, `court-planner.css` |  |
| Kingdom map directions | Parchment panel that matches the old-map frame. The same in both themes. | `revised.css` |  |
| Google Calendar button | Google's own blue. | `Kingdomnew_index.tpl` |  |

### Categories and types

| Feature | What the colours mean | Where | To standardize later |
|---|---|---|---|
| Calendar crowns | Kingdom monarch gold, kingdom regent silver, principality monarch steel blue (matching the map pins), principality regent light steel. | `Kingdomnew_index.tpl` |  |
| Calendar item types | Filter buttons coloured by what they show: park events purple, calendar items slate, park days gold. | `revised.css`, `Parknew_index.tpl`, `Kingdomnew_index.tpl` |  |
| Kingdom map details | Dark red for kingdom parks and steel blue for principality parks, matching the map pins. | `revised.css` |  |
| Online park day badge | Marks a park day that is held online. | `revised.css` |  |
| In-person and online attendance | Indigo in person, sky blue online. | `Reports_attendance.tpl` |  |
| Officer pills | Purple marks officer-only calendar items. | `revised.css` | The same class is also styled gold earlier in revised.css, from an older use. One of the two rules is probably left over. |
| Event schedule categories | One bold colour per category with white text in both themes. | `event-board.css` | The colours themselves come from the event data and script, so only the white text shows up here. |
| Park day purpose | Park day green, fighter practice red, arts purple, other gold. | `revised.css` |  |
| Company, household and event units | Company, household, event, inactive or retired. | `Search_unit.tpl`, `Unit_unitlist.tpl` | The same badges are defined on two pages. |
| Park and kingdom events | Tells park events from kingdom events. | `revised.css` |  |
| Meal cards and tags | Feast orange; dietary green, allergen red. | `Eventnew_index.tpl` |  |

### Workflow and status

| Feature | What the colours mean | Where | To standardize later |
|---|---|---|---|
| Recommendation badges | Has it, already master, retired, passed to local, granted, below rank. | `recs-manager.css`, `revised.css` |  |
| Recommendation age | Green to red as a recommendation gets older. | `revised.css`, `Court_detail.tpl` | The same scale with two sets of colours. |
| Court status | Draft, published, complete, staged, granted, skipped. | `Court_detail.tpl`, `Court_list.tpl`, `court-planner.css`, `Kingdomnew_index.tpl`, `Parknew_index.tpl` | The same statuses are defined in four or more files. |
| Recommendations Manager tracking | Pending, working and done. | `recs-manager.css` | Court_detail.tpl already has a named --cp-trk-* set for the same idea, so it needs no entry here. This could share it. |
| Court awards that need a maker | Orange for a scroll or regalia with nobody assigned, green once nothing is missing. | `Court_detail.tpl` |  |
| Court artisans | Purple marks who is making a scroll or regalia, matching the Assigned tracking colour. | `Court_detail.tpl` |  |
| Live court sync and saves | Green when synced or just saved, orange while reconnecting. | `Court_detail.tpl` |  |
| Court line flags | Passed from a local group, from a recommendation, monarchy only, cleared. | `Court_detail.tpl`, `Parknew_index.tpl`, `Kingdomnew_recommendations_panel.tpl` |  |
| Court record outcomes | Given, skipped, walk-on. | `Court_record.tpl` |  |
| Public and internal notes | Green for text read aloud or shown, yellow for internal notes. | `Court_detail.tpl`, `court-planner.css` |  |
| Qualification test status | Passed, expired, none, blocked. | `QualTest_take.tpl`, `Playernew_index.tpl` |  |
| Quiz answers and results | Correct green, wrong red; passed and failed results. | `QualTest_take.tpl`, `QualTest_questions.tpl`, `Playernew_index.tpl`, `Reports_test_results.tpl` | Written once for the test page and again for the profile. |
| Question set versions | Live green, draft purple, needs attention orange. | `QualTest_questions.tpl`, `QualTest_question.tpl` |  |
| Survey status | Draft, open, closed. | `Survey_index.tpl` |  |
| RSVP | Going green, interested gold. | `revised.css`, `Search_event.tpl` |  |
| Draft events | Orange for an event that is not published yet. | `revised.css` |  |
| Yes and no switches | Yes green, no red. | `revised.css` |  |
| Member report rows | Suspended red, dues for life green, no waiver orange. | `reports.css`, `Unit_index.tpl` |  |
| Voting eligibility | Eligible rows green, active members blue, with check, cross and warning marks. | `Reports_voting_eligible.tpl` |  |
| Park activity | Overdue gold, never red. | `Admin_parkactivity.tpl` |  |
| Dues status | Current and dues for life. | `revised.css` |  |
| Audit log actions | Colour per kind of action, and old, new and changed values. | `Admin_auditlog.tpl` |  |
| Permission roles | Create green, edit blue, admin red. | `Admin_permissions.tpl`, `Admin_permissions_global.tpl` |  |
| Permissions pages | Green instead of the report indigo, so these pages stand apart from ordinary reports. | `Admin_permissions.tpl`, `Admin_permissions_global.tpl` | One small set of variables, like the report indigo, would cover both pages. |
| Server health | Busy workers indigo, idle workers and live status green. | `Admin_serverhealth.tpl` |  |
| Schedule board save state | Saved, saving, offline. | `event-board.css`, `survey-build.css` |  |
| Monarchy only | Purple marks a recommendation or note that only the monarchy can see. | `_monarchy_only_assets.tpl` |  |

### Ratings, levels and trends

| Feature | What the colours mean | Where | To standardize later |
|---|---|---|---|
| Dietary severity | Mild gold, severe red. | `Eventnew_index.tpl`, `Playernew_index.tpl` | The same scale is defined on two pages. |
| Weather warnings | Caution gold, warning red. | `Weather_index.tpl`, `Parknew_index.tpl` |  |
| Up and down trends | Growth green, decline red. | `revised.css`, `Reports_release_utilization.tpl` |  |
| State of Amtgard park health | New and lost parks, good and bad ratios, risk levels. | `StateOfAmtgard_index.tpl` |  |
| Expiring links | Timer turns gold, then red. | `SelfReg_form.tpl` |  |

### Colours in scripts (not checked)

- `survey-results.js`: Chart series, sequential and diverging palettes, with light and dark versions.
- `revised.js`: Kingdom and principality map pins, and contrast picks for hero colours. It also has ordinary greys that are not deliberate.
- `evb-image.js`: The exported schedule image, always drawn in light colours.
