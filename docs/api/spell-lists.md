# ORK JSON service: SpellList

For developers of spell list generators. A standard format for a list, a free rules check, and a way to report finished lists.

**Reporting is optional, and appreciated.** It shows Amtgard which spells people take and which nobody does.
No login is needed. See [rules-of-play.md](rules-of-play.md) for the classes and spells.

| Method | |
|---|---|
| `SpellList/CheckList` | Is this list legal, and what does it cost? Stores nothing |
| `SpellList/SubmitList` | The same check, and stores the list if it is legal |

## The format

```json
{
  "Format": 1,
  "Edition": "V8.08",
  "Class": "wizard",
  "Level": 6,
  "LookThePart": true,
  "Picks": [
    {"AbilityId": 181, "Level": 6},
    {"AbilityId": 62, "Level": 4, "Count": 2},
    {"AbilityId": 59, "Level": 1},
    {"AbilityId": 129, "Level": 3, "Experienced": 1}
  ]
}
```

* `Picks` is what the player bought or chose, for martial classes too: the option at a pick-one level, the Archetype, the Look The Part pick.
  Leave out what the class always has.
* **`AbilityId` is the Amtgard ID**, one permanent number per ability, the same in every app and every edition. See
  [the Amtgard ID](rules-of-play.md#the-amtgard-id). Use it as the key in your own app too.
* **`Level`** is the level the ability is printed at for the class, or `"ltp"` for a Look The Part pick. A class can have an ability at more than one level.
* If your app does not have the IDs yet, send the `Ability` name in place of `AbilityId`, or the `Row` from `RulesOfPlay/GetClass`. The answer
  contains the `AbilityId` of every pick, so you can use `CheckList` to convert old lists.
* `Count` is how many were bought (default 1).
* `Experienced` goes on the spell it is used on, with how many of them (default 0). `Experienced` itself is also a pick, as it was bought.
* **`Edition`** says which rules the list was made with, as text with a `V`. Always send it: the same `AbilityId` can have other rules in another edition.
  Without it, the current edition is used. To see whether an old list is still legal, check it with the new `Edition`.

[JSON Schema](https://github.com/baltinerdist/amtgard-rop/blob/main/data/schema/v1/spell-list.schema.json) ·
[examples](https://github.com/baltinerdist/amtgard-rop/tree/main/data/examples). The same format works for moving lists between apps.
There you can add a `Name`; do not send it here.

## Sending a list

Send it as `request[List]`: a JSON string, or nested form fields (what jQuery's `$.post` makes of an object). Use POST.

```js
const body = new URLSearchParams({ call: 'SpellList/SubmitList', 'request[List]': JSON.stringify(list), 'request[ListKey]': key })
const answer = await (await fetch('https://ork.amtgard.com/orkservice/Json/index.php', {
  method: 'POST', body, headers: { 'X-ORK-Client': 'MyLists/1.0' },
})).json()
```

`SubmitList` needs two more things:

* **`ListKey`**: a random id that you make once and save with the list (`crypto.randomUUID()`). Sending a list again with the same key replaces
  the earlier report, so an edited list is counted once.
* **Your app's name**, in the `X-ORK-Client` header or in `request[Client]`. The version is ignored.

**When to send:** when the player saves, prints or shares the list, not on every change. Send it in the background and ignore a failure: a
player at an event may have no signal.

## The answer

| Field | |
|---|---|
| `Status` | `Status.Status` is `0` if the list could be read, legal or not. Otherwise `Status.Error` says what is wrong with the request |
| `Legal` | `true` or `false` |
| `Problems` | What is not legal: `Text` to show the player, and `AbilityId`, `Level` and `Row` if it is about one pick |
| `MagicPoints` | `Available` and `Spent`, with what Archetypes change. `null` for martial classes |
| `List` | Your list in the standard format, with `AbilityId`, `Level`, `Row`, `Ability` and `Name` filled in for every pick |
| `Stored` | `SubmitList` only. An illegal list, or a Magic User list with nothing in it, is not stored |

The check does not know the player, so it cannot tell whether they have reached that level, or a level a class requires in another class.

## What is kept

The edition, class, level, Look The Part, the picks, the app's name and the day. **Nothing about the player:** no account, token, IP address
or list name. `ListKey` is stored only as a hash, so please make it random and not a user id.

Suggested wording for your app: "Saved lists are shared anonymously with Amtgard to help balance the rules."

## For ORK developers

`db-migrations/2026-12-23b-spell-list-reports.sql` makes the two tables. The report queries are in
[USAGE-STATISTICS.md](https://github.com/baltinerdist/amtgard-rop/blob/main/database/ork3/USAGE-STATISTICS.md). At most 20,000 new lists are stored per day,
so that a broken app cannot fill the table. To remove an app's reports: `DELETE FROM ork_rop_list_report WHERE client = '...'`.
