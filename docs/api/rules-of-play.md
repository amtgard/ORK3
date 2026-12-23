# ORK JSON service: RulesOfPlay

For app developers: classes, abilities, spell lists and Archetypes from the Amtgard Rules of Play, for spell list generators and class sheets.
Public and read-only, no token needed.

    https://ork.amtgard.com/orkservice/Json/index.php?call=RulesOfPlay/<Method>

Fields are passed as `request[Field]`. `Status.Status` is `0` on success; otherwise `Status.Error` says what was wrong. Send the
`X-Ork-Key` and `X-ORK-Client` headers as described in [authorization.md](authorization.md).

| Method | Returns | Fields |
|---|---|---|
| `GetEditions` | Every rulebook edition loaded, newest first | |
| `GetClasses` | The playable classes: garb, equipment, Look The Part | `Edition` |
| `GetClass` | One class with its abilities, choices and spell list | `Class` or `ClassId` (required), `Level`, `Edition` |
| `GetAbilities` | Abilities with full rule text | `Class` or `ClassId`, `Type`, `School`, `Edition` |
| `GetAbility` | One ability, the class lines that have it, the Archetypes that give it | `AbilityId` or `Ability` (required), `Edition` |
| `GetAbilityHistory` | One ability in every edition, and what changed each time | `AbilityId` (required) |
| `GetModifiers` | What Archetypes and Experienced change | `Class` or `ClassId`, `Edition` |

`Edition` is a version such as `V8.08`. Without it you get the current edition. `Class` and `Ability` take the slug or the name.
`ClassId` is the same id as in `Attendance/GetClasses`.

## The Amtgard ID

**Every ability, spell, Trait and Archetype has one permanent number, its `AbilityId`. Use it as the key in your app.** The full list is in
[ability-ids.json](https://github.com/baltinerdist/amtgard-rop/blob/main/data/ability-ids.json).

* **It is the same in every edition**, also when the ability is renamed, moved to another level or reworded. It is never used for anything else.
* **`AbilityId` says which ability, `Edition` says which rules.** Fireball in V8.08 and a changed Fireball in a later edition have the same
  `AbilityId`. `GetAbility` with an `Edition` gives the rules of that edition, and old editions stay available. Always save the `Edition` with a list.
* **`GetAbilityHistory`** gives every version, oldest first, with `Changes` from the one before: `Field`, `From`, `To`, and `Class` for a change in what
  a class gets. `Ability` is `null` for an edition that does not have it.
* A class can have the same ability at two levels. To name one line of a class, use the class, the `Level` and the `AbilityId`. `Row` (`wizard/4/fireball`) is the
  same as readable text, but changes if the ability is renamed.

## Reading the answer

* **`Purchases`** is a Magic User's spell list. `MaxPurchases: null` means no limit.
* **`Abilities`** are what the class gains by level, one entry per printed line, so an ability can appear twice and both count. If `Choice` is set, the player only
  has it if they pick it: see `Choices`.
* **`LookThePart`** rows need Look The Part. If the class has `LookThePart.Choose`, the player picks that many.
* **`Frequency: null`** means always on. `Carry` is how many balls or arrows may be brought to the field, not a number of uses.
* **`Range`** on a class line is the range for that class. The one on the ability is as printed and may cover several classes.
* **Magic points.** A player of level N has `MagicPoints.PerLevel` points from each level 1 to N, plus the class's
  `LookThePart.MagicPoints` at level N. Points can be spent at their level or lower.

## Example

    curl -H 'X-Ork-Key: <key>' -H 'X-ORK-Client: MyLists/1.0' \
      'https://ork.amtgard.com/orkservice/Json/index.php?call=RulesOfPlay/GetClass&request[Class]=wizard&request[Level]=4'

One entry of `Purchases`:

    {"Row": "test-mage/1/zap", "AbilityId": 999, "Ability": "zap", "Name": "Zap", "Type": "Verbal",
     "School": "Flame", "Source": "purchase", "Level": 1, "Cost": 2, "MaxPurchases": 4, "Choice": null, "Category": "magical",
     "Frequency": {"Text": "1/Life Charge x3", "Per": "life", "Uses": 1, "Charge": 3, "Carry": null},
     "Range": "20'", "IsAmbulant": false, "IsSwift": false}

(A made-up spell. The rules are copyright Amtgard International.)

## For ORK developers

The tables come from `db-migrations/2026-12-23-rules-of-play.sql` and are empty until a data file is loaded. The data file is generated in the
[amtgard-rop](https://github.com/baltinerdist/amtgard-rop/tree/main/database/ork3) repository. It is not in this repository because it contains rule text
that is copyright Amtgard International. Until it is loaded, every method answers with an error status.
