# ORK3: instructions for AI coding assistants

Read this at the start of every session in this repository. It applies to any assistant
or agent working here (Claude, Codex, Copilot, Cursor and others) and is just as useful
to a person making a change by hand.

`CLAUDE.md` only points here, so this file is the single copy to edit.

## Working in this repository

**Setup.** Everything runs in Docker; the [README](README.md) has the quick start and the
local credentials. The app is `ork3-php8-app`, the database `ork3-php8-db`, and the
PHPUnit sandbox `ork3-php8-test-db`.

**Tests.** Run what your change touches before you open a pull request, and add to it:
PHP tests go in `tests/Unit` or `tests/Integration`, JavaScript tests in `tests/js`.

```bash
composer install                                        # once
ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist   # PHP; integration tests use the sandbox DB, never the dev DB
npm run test:js                                         # JavaScript
npx playwright test tests/e2e/<spec>.spec.ts            # browser tests, against the running dev site
```

`docs/megiddo/refactor/06-test-framework.md` explains the fixtures and the sandbox.

**Database changes.** A schema change is a dated SQL file in `db-migrations/`
(`YYYY-MM-DD-what-it-does.sql`). Migrations are applied by hand and nothing records which
have run, so name every migration in the pull request description; on production it runs
before the code is pulled. After any schema change, `docker restart ork3-php8-app`: the
app caches table schemas in APCu for 24 hours and will otherwise not see new columns.

**This repository is public.** Never commit keys, passwords, hostnames, server paths or
player data. `config.dev.php` is tracked with every key blank; `config.php` and `.env`
files are ignored and stay that way. Do not describe production in commits, pull requests
or issues.

**Players' real names, emails and other personal details are private by default.** The
player profile sets the rule: an anonymous visitor never sees them, a logged-in member
sees only what the player turned on in the design modal (Show Mundane First Name, Show
Mundane Last Name, Show Email), and officers with edit authority over the player's park or
Kingdom, and ORK admins, see everything. The officer-set Restricted flag hides a player
from members even when they opted in. Any list, feed, export or search that carries a real
name must apply this rule for the viewer, not just check Restricted: use
`ork_roster_name_visibility()` and `ork_roster_apply_name_visibility()` in
`system/lib/ork3/common.php`, and apply them after any shared cache, since one cached
payload serves every viewer. The 2026 roster leak (issue #634) came from checking the one
flag the author knew about.

**Conventions in what users see.**

- Write "Kingdom" with a capital K in player-facing text, as the game does.
- Use the site's styled dialogs (`orkAlert` and `orkConfirm`, defined in
  `orkui/template/revised-frontend/script/revised.js`), never `alert()` or `confirm()`.
- Check dark mode (`html[data-theme="dark"]`) and a phone-width viewport for any template
  or CSS change.
- A released feature gets a line in `orkui/whats_new_content.php`.

**Designs and plans** live in `docs/superpowers/specs/` and `docs/superpowers/plans/`,
date-prefixed. Write one before building anything larger than a bug fix.

**Pull requests** go from a fork branch to `amtgard/ORK3`, based on `master` unless a
maintainer names a release branch. The description says why the change exists, what it
does, how it was tested, which migrations or configuration it needs, and ends with the
`Docs:` line described below.

## Keep the in-app documentation current

The ORK ships its own help library: **ORK Documentation** in the site menu, plus the small
book buttons beside headings that open the matching article. Players and officers read it
in place of asking on Discord, so an article that describes last month's screen is worse
than no article.

**When a change alters what a user sees or does, update the documentation in the same
branch, without being asked.** Treat it as part of the change, like a migration or a test.

### Does this change need a doc update?

Yes, when it:

- adds a feature, page, report, button, setting or permission a user can reach;
- changes how an existing one behaves, what it is called, where it is found, or who may use it;
- removes one.

No, when it is invisible to users: a refactor, a performance fix, a test, a migration with
no visible effect, a bug fix that restores what the article already says, or tooling.

If you are unsure, read the article for that area. If any sentence in it is now wrong, it
needs the update.

### Where everything lives

| What | File |
| --- | --- |
| Articles and the welcome-screen task list | `orkui/template/default/script/orkdoc-data.js` |
| The viewer (rarely needs changing) | `orkui/template/default/script/orkdoc.js`, `orkui/template/default/style/orkdoc.css`, `orkui/template/default/docs_modal.tpl` |
| Release notes and What's New (separate from the docs, also kept current) | `orkui/whats_new_content.php` |

### What to do

1. **Look for an existing article first.** Search `orkdoc-data.js` for the feature's name.
   Most changes belong in an article that already exists. Edit it so that it describes
   the feature as it is after your change.
2. **Add an article only for something new.** Put it in the section it belongs to, in this shape:

   ```js
   {
     id: 'regalia-preferences',          // lowercase, digits, dashes; unique; never rename a shipped id
     title: 'Regalia Preferences',
     audience: 'player',                 // 'player', 'officer' or 'admin': who the article is for
     since: '3.5.9',                     // the release that introduced the feature
     related: ['design-my-profile'],     // ids of articles a reader would want next
     body: '<h2>…</h2>' + '<p>…</p>'     // HTML; <h3> headings become the "On this page" list
   }
   ```

3. **Link, do not repeat.** To point at another article:
   `<a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>`.
4. **Add a task** to `ORKDOC_TASKS` when the feature is something people would look for by
   what they want to do: `{label: 'Print a scroll', article: 'print-my-scrolls', audience: 'player'}`.
5. **Add a help button** beside the heading of a new screen or dialog, pointing at its article:

   ```html
   <button type="button" class="orkdoc-help-btn"
     data-tip="Learn more about Regalia Preferences in the ORK help library."
     aria-label="Learn more about Regalia Preferences in the ORK help library."
     onclick="if(window.orkDocOpen)orkDocOpen('regalia-preferences')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
   ```

6. **If you remove or rename a feature,** remove or rewrite its article and every link,
   task and help button that points at it.

### How to write an article

- Write for a player or officer who has never seen the screen. Say what they will see and
  what to click, in the order they will do it. Use the words that are on the screen.
- Say who can do it when not everyone can ("Park and kingdom officers can…").
- Describe what is released. Do not document plans, internals, table names or code.
- Use the callout styles already in the file for tips, notes and warnings. Mark anything
  that cannot be undone as a warning.
- Do not invent behaviour. If you have not confirmed how something works from the code or
  by running it, find out before you write it down.

### Check your work

```bash
node --test tests/js/orkdoc-links.test.js
```

This fails when a help button, link or task points at an article that does not exist, when
two articles share an id, or when an article is missing a required field. It cannot tell
whether an article is accurate; that is your job and the reviewer's.

### Say what you did

In the pull request description, add a line starting `Docs:` that names the articles you
changed or added, or says `Docs: none needed` with the reason. Reviewers look for it.
