# Dues Share: design

**Status:** approved 2026-12-22. Amends `2026-12-22-dues-treasury-integration-design.md` section 3.2.

## Intent
Some kingdoms take part of the dues their parks collect. It is usually quoted flat ("$3 of $12"), but people pay for any length of time, so it is configured as a percentage of the amount paid. Some kingdoms share nothing.

## Goals
- A kingdom (or principality) setting: Dues Share on or off.
- A default percentage, with an optional percentage per park level (`ork_parktitle`: Shire, Barony, ...). Blank uses the default; 0 exempts that level.
- Each dues payment into a park ledger earmarks `amount paid x rate`, rounded to the cent, using the park's level at that time.
- Guidance: a "$3 of $12 = 25%" calculator on the settings screen.

## Non-goals
- No per-park override.
- No change to amounts already recorded: each payment keeps the share it was saved with, through rate changes and level changes.
- No change to the legacy `DuesPaidToPark` ledger code or to dues reports.

## Behaviour
- **Who sets it:** officers with kingdom EDIT on that kingdom. Park officers cannot.
- **Whose settings apply:** the kingdom or principality the park's share is owed to under the existing integration rules.
- **Off (the default for everyone):** share is 0 and "owed to kingdom" panels are hidden, except where an amount is already owed or a payment is waiting, which stay until settled.
- **Suggested rate:** when never configured, the form suggests `KingdomDuesTake / DuesAmount` to 2 decimals. Nothing applies until saved and on.
- **Lifetime dues:** the percentage applies to the amount paid like any other payment (was $0).
- **`KingdomDuesTake`:** no longer drives the new screens. The value stays for the legacy ledger code.
- **Payment screens:** show "$X of this is owed to the kingdom" only when the share is above 0.
- **Failed reads:** a settings read that fails refuses the save with an error. It must not record a $0 share.

## Approaches
One rate table on the kingdom (chosen). A rate set park by park was ruled out: the share follows park level.

## Left to the builder
Storage (kingdom configuration keys or a table), placement of the settings on the kingdom admin screen, and endpoint shapes.
