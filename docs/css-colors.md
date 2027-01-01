# Colours in the ORK stylesheets

Font sizes, corners and shadows: [css-sizes.md](css-sizes.md).

Use a `--ork-*` variable for every ordinary colour. That is what lets dark mode, and any later theme, change the site from one place. A hardcoded colour is right only when the colour itself means something, such as a rank, a status or a neighborhood.

## Which variable to use

They all live in `orkui/template/default/style/tokens.css`: the light values first, then a dark block that holds only what differs.

A rule that uses variables is already right in dark mode. Do not write a `html[data-theme="dark"]` copy of it. Write one only when dark mode needs a *different variable*, and put it next to the rule it changes. The site-wide dark defaults for links, headings and form fields sit in `orkui.css` inside `:where()`, so any class overrides them.

| For | Use |
|---|---|
| Page, card, nested panel | `--ork-bg`, `--ork-card-bg`, `--ork-bg-inset` |
| Header bands, hover | `--ork-bg-secondary`, `--ork-surface-hover` |
| Text, from strongest to faintest | `--ork-text-strong`, `--ork-text`, `--ork-text-secondary`, `--ork-text-muted` |
| Text on a filled button or pill | `--ork-text-on-accent` |
| Outer edge, line inside a card, form field | `--ork-border`, `--ork-divider`, `--ork-input-border` |
| Links, selected pill, focus outline | `--ork-link`, `--ork-accent`, `--ork-focus-ring` |
| Buttons | No variable: give the button a class from [`buttons.css`](../orkui/template/default/style/buttons.css). See "Buttons" below |
| Status words and icons on a normal surface | `--ork-status-success`, `-warning`, `-danger`, `-info` |
| Message boxes | `--ork-alert-success-bg`, `-border`, `-text`, and the same for `warning`, `danger`, `info` |
| Edges of pale coloured boxes | `--ork-line-info`, `--ork-line-success`, `--ork-line-danger`, `--ork-line-danger-soft` |
| Text in a pale blue box, hovered blue links | `--ork-text-info` |
| Quiet red box, deep blue fill, image backdrop | `--ork-bg-danger-soft`, `--ork-bg-navy`, `--ork-bg-backdrop` |
| Tooltips | `--ork-tip-bg`, `--ork-tip-text` |
| On/off switches | `--ork-toggle-on`, `--ork-toggle-off`, `--ork-toggle-knob` |
| Edge of a focused form field | `--ork-input-focus` |
| Green icon buttons | `--ork-success-bright` |
| Small badges | `--ork-badge-green-bg`, `-text`, and the other badge colours |
| Dots, bars and icons | `--ork-success-bright`, `--ork-star`, `--ork-red-danger`, `--ork-link`, `--ork-mark-purple` |
| Pale purple or orange box | `--ork-soft-purple`, `--ork-soft-orange`, edges `--ork-line-purple`, `-orange`, `-teal` |
| Solid gold, purple or gray with white text | `--ork-fill-gold`, `--ork-fill-purple`, `--ork-fill-gray` |
| See-through tint for hover, selected or highlighted | `--ork-wash-blue`, `--ork-wash-strong-blue`, and the same for green, red, gold, orange, purple, teal |
| Text over a picture or dark band | `--ork-on-dark`, `-soft`, `-muted`, `-faint` |
| Light glass over a picture or dark band | `--ork-glass-faint`, `--ork-glass`, `-strong`, `-solid`, edges `--ork-glass-line`, `-strong` |
| Darkening | `--ork-shade`, `--ork-shade-strong`, `--ork-scrim` (page behind a dialog), `--ork-scrim-strong` |

## Buttons

`buttons.css` sets the colour of every button by what it does. Add one of these classes and do not write button colours anywhere else.

| Colour | Class | For |
|---|---|---|
| Blue | `ork-btn-primary` | Add, Create, Search, Run, Sign in, Next, Print, OK |
| Green | `ork-btn-success` | Save, Submit, Update, Grant, Publish, Restore |
| Solid red | `ork-btn-danger` | The step that deletes, revokes, merges or suspends |
| Red outline | `ork-btn-danger-quiet` | Clear, Remove, Reset, or a button that only opens the confirm step |
| Grey | `ork-btn-neutral` | Cancel, Close, Back |

On a page with no button class of its own, add `ork-btn` for the size: `class="ork-btn ork-btn-success"`. Selected tabs, filters and pills keep their own colours.

## Adding a theme

A theme is a recolouring of light or dark, so it needs no rules of its own. Navy is the example. It is on trial: open any page with `&ork_theme=navy` (or `?ork_theme=navy`) to switch it on, after which the theme button includes it.

1. Copy the navy block at the end of `tokens.css` and rename it: `html[data-theme="dark"][data-palette="emerald"]`. Use `data-theme="light"` for a theme based on light.
2. Set the surfaces, text, links, primary and gray buttons, blue and gray tones, and report colours. Leave status tones and colours with a fixed meaning alone.
3. Add a line to `THEMES` in `orkui/template/default/script/theme.js`. Leave out `trial` to offer it to everyone.

Keep text at 4.5:1 or better on `--ork-card-bg`, `--ork-bg-secondary` and `--ork-bg-tertiary`.

## Status colours

Good, waiting, blocked and similar states share one set of tones: green, gold, orange, red, blue, purple, teal and gray. A feature picks a tone. It does not get its own shade of it.

## Colours with a fixed meaning

These have one base variable each, and lighter or darker shades are mixed from it with `color-mix`. A theme should not change them.

| Meaning | Variables |
|---|---|
| Neighborhoods: battle, sword, crown, flame, serpent | `--ork-nb-*` |
| First, second, third | `--ork-place-gold`, `-silver`, `-bronze`, number on top `--ork-place-ink` |
| Rank picker: already held, being given | `--ork-rank-held`, `--ork-rank-next` |
| Legends and In Memoriam | `--ork-parchment-*` |
| Printed court cards | `--ork-paper`, `--ork-paper-ink`, `--ork-paper-ink-soft` |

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
| Ladder rank pill | Rank 1 to 10 as a teal to gold ramp, M inverted. Deliberately avoids true green and red so a rank never reads as approved or rejected. | `rank-pill.css` | Already one shared component. |

### Categories and types

| Feature | What the colours mean | Where | To standardize later |
|---|---|---|---|
| Calendar crowns | Kingdom monarch gold, kingdom regent silver, principality monarch steel blue (matching the map pins), principality regent light steel. | `Kingdomnew_index.tpl` |  |
| Calendar item types | Filter buttons coloured by what they show: park events purple, calendar items slate, park days gold. | `Parknew_index.tpl`, `Kingdomnew_index.tpl` |  |
| Kingdom map details | Dark red for kingdom parks and steel blue for principality parks, matching the map pins. | `revised.css` |  |
| In-person and online attendance | Indigo in person, sky blue online. | `Reports_attendance.tpl` |  |

### Artwork

| Feature | What the colours mean | Where | To standardize later |
|---|---|---|---|
| Scrollery certificates | Printed parchment and ink. A certificate looks the same in every theme. | `scrollery.css`, `scrollery-hand.css`, `scrollery-signature.css`, `scroll/` |  |
| Profile designer | The colours players can pick, and small sample pictures of what each option does. | `Playernew_index.tpl` |  |
| Kingdom map directions | Parchment panel that matches the old-map frame. The same in both themes. | `revised.css` |  |
| Google Calendar button | Google's own blue. | `Kingdomnew_index.tpl` |  |

### Colours in scripts (not checked)

- `survey-results.js`: Chart series, sequential and diverging palettes, with light and dark versions.
- `revised.js`: Kingdom and principality map pins, and contrast picks for hero colours. It also has ordinary greys that are not deliberate.
- `evb-image.js`: The exported schedule image, always drawn in light colours.
