# IMP (Marketing) — Deploy Runbook

For whoever deploys the ORK. IMP is the code name of the **Marketing** suite: the Photo Library,
Image Studio, Print Studio, Press Kit, Brand, the Planner and the shared home page. It ships
**off**: no kingdom has it until a manager turns it on, and one switch per kingdom covers every
tool. Even so, the server has to be ready before the code goes live, and the legal steps below
have to finish before anyone turns it on, or switches on a public page, in production.

## 0. Hard gate: the legal texts and the takedown contact

### 0a. The Amtgard Media Release

Every photo is uploaded under the **Amtgard Media Release**
(`docs/legal/amtgard-media-release-v1.md`, version `amr-1.0`). That text is still a **draft**. It
opens with a "DRAFT: pending legal review. Not in force." banner and has open `[COUNSEL: …]` notes.

**Do not turn IMP on for any kingdom, or for Amtgard-wide, in production until:**

1. counsel has reviewed the release and the open `[COUNSEL: …]` notes are resolved and removed;
2. the DRAFT banner is gone and the effective date is filled in;
3. the takedown contact is set: a role address (not a person's own mailbox) replaces the
   `[takedown contact address — set before launch]` placeholder in section 9 of the release and in
   `orkui/template/revised-frontend/Imp_release.tpl`, and someone reads that mailbox. Officers record
   a request that arrives there with **Take down → On behalf of someone** on the photo, which keeps
   who asked, how to reach them and when the request arrived;
4. the reviewed text is merged.

The code can be deployed before that, since every scope starts off. Turning a scope on is the step
this gate blocks. If the reviewed text changes the terms, the release version changes too
(`ImpPhoto::RELEASE_VERSION`), because every photo stores the version it was uploaded under.

### 0b. Public pages: required before any press page or public brand page is switched on

The suite adds two pages anyone can open without signing in: a group's public **press page**
(`ImpPress/kit/{scope}`, live once IMP is on and the group finishes its Press Kit checklist) and
its public **brand page** (`ImpBrand/public/{scope}`, live once IMP is on and a manager turns on
"Share our brand page"). Both start off. The following is **required before any press page or
public brand page is switched on** in production:

1. **The Amtgard Media Release** has cleared gate 0a.
2. **The Press Use text** (`docs/legal/amtgard-press-use-v1.md`, version `press-1.0`) has been
   reviewed by counsel the same way: its DRAFT banner and `[COUNSEL: …]` notes are gone, the
   effective date is filled in, and the reviewed text is merged. Press Use is the separate,
   optional permission an uploader gives so news media may use a photo; the public press page
   shows a photo only with it. Its public page is `ImpPress/pressuse`.
3. **A working `IMP_TAKEDOWN_CONTACT` address** is set in `config.php` (section 6). Section 9 of the
   release promises the public a way to ask for a photo to be removed. The press page footer
   shows "Ask for a photo to be removed:" followed by that address; without it the footer falls
   back to a link to section 9 of the release, which still shows the placeholder until 0a.3 is
   done. Use the same role address as the release, and make sure someone reads it.

Every press page and public brand page answers 404 until its own switch is on, so the code can
ship first; this gate decides when a group may flip that switch. Until it clears, ask kingdom
managers to leave the brand page's public switch off and not to finish the press checklist.

## 1. Migrations first, then code

**Migrations deploy before code.** Run every migration below **before** the new code is served.
The IMP pages and actions read the `ork_imp_*` tables, and the Kingdom, Park and Event pages ask
the suite what to show (the Marketing button, its count, the Promote menu, the profile links).

Run them in this order, the foundation file first:

```bash
mariadb -u<user> -p <database> < db-migrations/2026-12-07-imp-foundation.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-08a-imp-suite-shell.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-08b-imp-brand.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-08c-imp-print.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-08d-imp-press.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-08e-imp-planner.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-26a-imp-album.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-26c-imp-link.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-26e-imp-press-first-public.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-26f-imp-donation.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-26g-imp-photographer.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-26h-imp-lead.sql
mariadb -u<user> -p <database> < db-migrations/2026-12-27a-imp-plan-connection.sql
```

**Reload php-fpm after each one** (step 2), or once after the last if you run them together
before any request reaches the new code. A worker that cached a table's columns before its
migration reads the new columns as empty.

It is idempotent (`CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS` for the takedown
requester columns added after the first copy of the file, `INSERT IGNORE` for the 50 seeded tags),
so it is safe to run again, and a database that ran an earlier copy picks up the new columns. It creates `ork_imp_photo`, `ork_imp_tag`, `ork_imp_photo_tag`, `ork_imp_share`,
`ork_imp_takedown`, `ork_imp_member` and `ork_imp_enabled`. It does not turn IMP on anywhere.

The other files are the same kind: `CREATE TABLE IF NOT EXISTS`, no foreign keys, so each is safe to run
again. Four change a table an earlier file made, so they must run after it: `2026-12-26e` adds a
column to a press table (`2026-12-08d`), `2026-12-26f` and `2026-12-26g` change the photo
table and `2026-12-26h` the member table (the foundation file). Otherwise the order is a convention.

| File | Module | Tables |
|---|---|---|
| `2026-12-08a-imp-suite-shell.sql` | Home page and shell | `ork_imp_user_mark`, `ork_imp_scope_mark` |
| `2026-12-08b-imp-brand.sql` | Brand | `ork_imp_brand`, `ork_imp_brand_mark`, `ork_imp_brand_mark_file`, `ork_imp_brand_log` |
| `2026-12-08c-imp-print.sql` | Print Studio | `ork_imp_design`, `ork_imp_design_photo` |
| `2026-12-08d-imp-press.sql` | Press Kit | `ork_imp_press_kit`, `ork_imp_press_item`, `ork_imp_press_version`, `ork_imp_press_version_photo`, `ork_imp_press_hide`, `ork_imp_press_download`, `ork_imp_photo_press` |
| `2026-12-08e-imp-planner.sql` | Planner | 15 `ork_imp_plan_*` tables (settings, channels, campaigns, items, attachments, log, notices, series, feed tokens) |
| `2026-12-26a-imp-album.sql` | Photos | `ork_imp_album`, `ork_imp_album_photo` |
| `2026-12-26c-imp-link.sql` | Flyers | `ork_imp_link`, `ork_imp_link_day` (counted codes: `Route=Go/{code}`, answered in `orkui/index.php`) |
| `2026-12-26e-imp-press-first-public.sql` | Press | adds `first_public_at` to `ork_imp_press_item` (run after `2026-12-08d`) |
| `2026-12-26f-imp-donation.sql` | Photos | `ork_imp_donation`, `ork_imp_photo_player`; adds `pending` to `ork_imp_photo.status` (run after the foundation file) |
| `2026-12-26g-imp-photographer.sql` | Photos | adds `photographer_url` to `ork_imp_photo` (run after the foundation file) |
| `2026-12-26h-imp-lead.sql` | Team | adds the `lead` role to `ork_imp_member` (run after the foundation file) |
| `2026-12-27a-imp-plan-connection.sql` | Planner | `ork_imp_plan_connection`, `ork_imp_plan_send` (connected channels, section 6a) |

## 2. Reload php-fpm after each migration

Yapo caches each table's column list in APCu for 24 hours. New tables read as empty to the web
workers until php-fpm reloads (the CLI is unaffected, so a CLI check can look fine while the site
isn't). Reload the fpm master after each migration and after any later IMP column change. PID 1 in
the app container is not fpm:

```bash
docker exec <app container> sh -c 'kill -USR2 $(pgrep -f "php-fpm: master")'
```

Rebuilding and recreating the container (step 3) restarts fpm as well.

## 3. Rebuild the app image. A git pull alone is not enough.

The server settings IMP needs are baked into the image, not read from the checkout. All three app
Dockerfiles (`Dockerfile.prod`, used by `docker-compose.php8-app.prod.yml` and the blue/green
compose files; `Dockerfile.nginx-php8`, used by `docker-compose.staging.yml` and
`docker-compose.php8.yml`; and `Dockerfile.dev`, used by `docker-compose.php8-app.dev.yml`) do the following at build time:

- `COPY nginx.ork3.config` into the image. On this branch that file:
  - sets `client_max_body_size 10m;`, since uploads are capped at 5 MB with room for form fields;
  - adds `location ^~ /assets/imp/ { return 404; }`, so the stored originals are never served
    directly. Every byte goes through `Imp/file`, which checks who is asking and whether the photo
    is hidden or removed.
- set PHP's `upload_max_filesize = 8M` and `post_max_size = 10M` in `/etc/php/8.1/fpm/php.ini`.

A deploy that only pulls code into the bind-mounted checkout keeps the old image, so:

- **`/assets/imp/` stays web-reachable.** Anyone holding a file URL could fetch a hidden or
  taken-down photo while its files still exist.
- **Uploads are capped at PHP's 2 MB default**, and nginx refuses bodies over its 1 MB default.

Rebuild and recreate the container, for example:

```bash
docker compose -f docker-compose.php8-app.prod.yml up -d --build
```

Then check both settings:

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://<host>/assets/imp/.gitkeep        # expect 404
docker exec <app container> php -r 'echo ini_get("upload_max_filesize"), " ", ini_get("post_max_size"), "\n";'
# the CLI reads its own php.ini; to see the fpm values, grep the fpm file:
docker exec <app container> grep -E '^(upload_max_filesize|post_max_size)' /etc/php/8.1/fpm/php.ini
```

## 4. Any proxy in front must allow 10 MB bodies

If a load balancer, CDN or reverse proxy (Cloudflare, an outer nginx, a cloud LB) sits in front of
the container, its request-body limit must be **at least 10 MB**. Otherwise uploads fail there
before they reach the app, usually with a bare 413 that the upload form can't explain.

## 5. Storage: `assets/imp/`

Photos are stored on disk, not in the database, at `DIR_IMP`:

- `config.dist.php` and `config.dev.php` define `DIR_IMP` as `DIR_ASSETS . 'imp/'`. If the
  production `config.php` predates IMP and doesn't define it, `ImpMedia` falls back to the same
  path. Add the line anyway, so the location is explicit:

  ```php
  define('DIR_IMP', DIR_ASSETS . 'imp/');
  ```

  If you point it somewhere else, keep it out of the web root, or make sure the web server denies
  it as the `/assets/imp/` block does.
- The compose files bind-mount the host checkout (`.:/var/www/ork.amtgard.com`), so
  `assets/imp/` is the **host's** folder. php-fpm runs as `www-data` (uid 33) in the container,
  and that user must be able to create subfolders (`{yyyymm}/`) and files there:

  ```bash
  sudo chown -R 33:33 <checkout>/assets/imp && sudo chmod 2775 <checkout>/assets/imp
  ```

  If it can't write, uploads fail with "The photo couldn't be saved."
- The suite adds three subfolders, all **inside** `assets/imp/`, so the `/assets/imp/` deny
  block and the file backup already cover them. Each tool creates its own `{yyyymm}/` folders
  under them as uid 33, so the `chown`/`chmod` above is enough; don't create them by hand with
  another owner:
  - `assets/imp/brand/`: Brand logos (marks), served only through `ImpBrand/file`;
  - `assets/imp/plan/`: images attached to Planner items;
  - `assets/imp/press/`: Press Kit documents, graphics and published Print Studio PDFs, served
    only through `ImpPress/file`.

  The photo sweep below ignores all three; the Press Kit has its own sweep.
- If uploads answer "couldn't be saved", look in the PHP error log for `could not write to`: it
  names the folder.
- `.gitignore` ignores `assets/imp/*` (except `.gitkeep`), so a pull never touches stored photos
  and stored photos are never committed.
- **Backups:** `assets/imp/` must be in the **file** backups. Database dumps hold the photo rows but
  not the images, and a restored database without the folder leaves every photo broken. Restore
  them together.

### File sweep: `bin/imp-sweep-files.php`

A takedown deletes the photo's files right after it commits. If that delete fails (a permission
change, a killed worker) the files of a photo removed for "minor" or "no consent" stay on disk, and
the failure only reaches the PHP error log (`ImpMedia::delete: could not remove …`). An upload that
crashes between writing its files and saving its row leaves files no row names. The sweep finds both:

```bash
php bin/imp-sweep-files.php            # dry run: lists what it would delete, deletes nothing
php bin/imp-sweep-files.php --apply    # deletes them
```

- **Removed photos:** every file of a photo whose row is `removed` is deleted.
- **Orphans:** files no photo row names are deleted once they are more than 24 hours old (younger
  ones may belong to an upload that is still saving).
- **Missing masters:** an active or hidden photo whose master file is gone is reported, never
  changed. Restore the file from the file backup.

It exits 0 when everything is clean and 1 when a missing master or a failed delete needs a look.
Run it as the web user (uid 33), which owns the files, from cron:

```bash
# /etc/cron.d/ork-imp-sweep-files
40 3 * * * www-data /usr/bin/php /var/www/ORK3/bin/imp-sweep-files.php --apply >> /var/log/ork-imp-sweep-files.log 2>&1
```

**After any restore** (database or files), run it once without `--apply` and read the report before
deleting anything: a file backup newer than the database dump shows up as orphans, and an older one
as missing masters, and both mean the two backups don't match.

### Press file sweep: `bin/imp-press-sweep-files.php`

The same job for `assets/imp/press/`: it deletes the files of deleted press versions and items,
deletes files no version row names once they are over 24 hours old, and reports live versions
whose file is missing (restore those from the file backup).

```bash
php bin/imp-press-sweep-files.php            # dry run
php bin/imp-press-sweep-files.php --apply    # deletes them
```

It exits 0 when clean, 1 when something needs a look and 2 when it refused. Run it as uid 33 from
cron, ten minutes after the photo sweep, and read a dry run after any restore:

```bash
# /etc/cron.d/ork-imp-press-sweep-files
50 3 * * * www-data /usr/bin/php /var/www/ORK3/bin/imp-press-sweep-files.php --apply >> /var/log/ork-imp-press-sweep-files.log 2>&1
```

### Default photos: `bin/imp-load-defaults.php`

Seven photos by [facebook.com/jennaslarpphotos](https://www.facebook.com/jennaslarpphotos) ship in `tools/imp-defaults/` (titles, tags and crop points in
`photos.json`). Loaded into the Amtgard library, they show in every kingdom and park with Marketing
on, so nobody starts with an empty library. Credit is required on all of them; Press Use is not
granted. Marketing doesn't have to be on Amtgard-wide.

Run it once, by hand, after gate 0a clears. An **ORK admin** has to look at the photos and be able to
confirm the four upload statements (nobody under 18, everyone identifiable agreed, permission, the
release). Their player id is recorded as the uploader:

```bash
php bin/imp-load-defaults.php                       # lists the photos and the statements, writes nothing
php bin/imp-load-defaults.php --as=<player id> --confirm
```

Run it as uid 33. Running it again skips every photo already loaded and never brings back one that
was taken down. **After a takedown of a default photo, also delete its file from
`tools/imp-defaults/` and its entry from `photos.json`**: the takedown removes only the stored copy.

## 6. Settings in `config.php`: `IMP_PUBLIC_URL` and `IMP_TAKEDOWN_CONTACT`

`config.dist.php` shows both, commented out, after `DIR_IMP`. Add them to the production
`config.php`:

```php
define('IMP_PUBLIC_URL', 'https://ork.amtgard.com/orkui/');
define('IMP_TAKEDOWN_CONTACT', 'takedowns@example.org');   // the real role address
```

- **`IMP_PUBLIC_URL` is required in production.** It is the base of every link the suite prints,
  encodes or stores for someone else: the QR codes on Print Studio flyers, the links in Planner
  reminders and calendar feeds, and the public press and brand pages' own links. Without it they follow the
  request's Host header, so a flyer made through a staging host, an IP address or a proxy name
  prints a QR code that points there, and a printed QR code can't be fixed. Use the public
  address of the `orkui/` folder, with `https://` and a trailing `/`. While it is missing, ORK admins
  see a warning on Amtgard's **Team** page (`Imp/access/a`).
- **`IMP_TAKEDOWN_CONTACT`** is the role address for takedown requests (gate 0b.3). It must be a
  valid email address; anything else is ignored and the press page footer falls back to the
  release link. It isn't a secret, but it is shown publicly, so use a role address, not a
  person's own mailbox.

### 6a. Connected channels (optional): `IMP_SECRET_KEY` and `IMP_WEBHOOK_HOSTS`

Officers can connect a Planner channel to Discord, Zapier or Make, and the team then sends a post
with one button. It stays off, with no Connect button anywhere, until `IMP_SECRET_KEY` is set:

```php
define('IMP_SECRET_KEY', '<64 hex characters>');     // openssl rand -hex 32
// define('IMP_WEBHOOK_HOSTS', 'hooks.example.org'); // more webhook hosts, comma-separated
```

- **Keep the key out of the repository and back it up apart from the database.** It encrypts the
  stored webhook links. If it is lost or changed, every connected channel has to be connected again.
- The app container must be able to make outbound HTTPS requests to `discord.com`,
  `hooks.zapier.com` and `*.make.com`.
- `IMP_PUBLIC_URL` must be right: Zapier and Make fetch the post's image from it, through a signed
  link (`/imp-post/….jpg`) that works for three days and stops at once if a photo is taken down.
- **Exempt `/imp-post/` from the bot protection in front of the site.** Zapier, Make and sites such as
  Instagram fetch the image with no browser, so a Cloudflare challenge there makes posts fail or go out
  without their picture, while the Planner still says they were sent. Add a rule in the CDN/WAF that
  skips the challenge, and any bot or rate rule, when the URI path starts with `/imp-post/`, as is done
  for `/ics/`. It is safe to open: nginx serves only signed links there, and the ORK checks each one.
- The path itself comes from `nginx.ork3.config`, which is baked into the image: rebuild it (step 3).
- **Check it from outside**, on a machine that isn't on the server's network. In the setup wizard tap
  **Send a test**, copy `image: url` from the test in Zapier or Make, and run:

  ```bash
  curl -s -o /dev/null -w '%{http_code} %{content_type}\n' '<image url>'   # expect: 200 image/jpeg
  ```

  A `403` or `text/html` means the exemption isn't working yet. A `404` with a fresh link means the
  image wasn't rebuilt.
- Webhook links are accepted only for Zapier, Make and the exact hosts in `IMP_WEBHOOK_HOSTS`, so
  the server can't be pointed at an address inside its own network. Add only public hosts you trust.
- After the deploy, connect a test Discord channel and send one post with an image, then one
  through Zapier or Make.

## 7. After the deploy

1. Check a kingdom page. With IMP off, officers see **Admin Tasks → Turn on Marketing tools** and
   nobody sees a Marketing button.
2. **Each public page answers 404 while it is off.** For a kingdom with IMP off, and again for one
   with IMP on but no switch flipped, signed out:

   ```bash
   for r in 'ImpPress/kit/k<id>' 'ImpBrand/public/k<id>'; do
     curl -s -o /dev/null -w "%{http_code}  $r\n" "https://<host>/orkui/index.php?Route=$r"   # expect 404
   done
   ```

   `Imp/release` and `ImpPress/pressuse` are the only Marketing pages that answer 200 to a
   signed-out visitor at this point.
3. Only after the release gate (0a) clears: a kingdom manager turns IMP on from the Team page,
   uploads one test photo, and confirms that it shows in the library, that `Imp/file` serves it,
   and that `/assets/imp/...` answers 404 (also `/assets/imp/press/` and `/assets/imp/brand/`).
4. **Scan one QR code from a printed page.** In Print Studio make a flyer whose QR code points at
   a real public page, print it on paper, and scan it with a phone camera. It must open the
   production address (the `IMP_PUBLIC_URL` host), not the host you deployed through.
5. If a page shows stale results after a deploy, flush memcache (GhettoCache keeps entries for up
   to 30 minutes).

## Checklist

- [ ] Media Release reviewed by counsel, DRAFT banner removed, merged (before turning IMP on)
- [ ] Press Use text (`docs/legal/amtgard-press-use-v1.md`) reviewed and merged, and
      `IMP_TAKEDOWN_CONTACT` set to a monitored role address (before any press page or public
      brand page is switched on)
- [ ] `db-migrations/2026-12-07-imp-foundation.sql` run on the production database
- [ ] The five suite migrations run after it, in order (`2026-12-08a` … `2026-12-08e`), then
      `2026-12-26a-imp-album.sql`, `2026-12-26c-imp-link.sql`,
      `2026-12-26e-imp-press-first-public.sql`, `2026-12-26f-imp-donation.sql`,
      `2026-12-26g-imp-photographer.sql`, `2026-12-26h-imp-lead.sql` and
      `2026-12-27a-imp-plan-connection.sql`, before the new code is served
- [ ] App image rebuilt and container recreated (nginx config and php.ini baked in)
- [ ] php-fpm reloaded after each migration (or the container recreated afterwards)
- [ ] `IMP_PUBLIC_URL` defined in production `config.php`
- [ ] For connected channels only: `IMP_SECRET_KEY` defined and backed up, outbound HTTPS open, and
      one test post sent to Discord and one through Zapier or Make (6a)
- [ ] For connected channels only: `/imp-post/` exempted from the CDN/WAF challenge, and a test image
      link answers `200 image/jpeg` from outside (6a)
- [ ] `/assets/imp/` answers 404; fpm `upload_max_filesize` 8M and `post_max_size` 10M
- [ ] Upstream proxy body limit ≥ 10 MB
- [ ] `DIR_IMP` defined in production `config.php`; `assets/imp/` writable by uid 33
- [ ] `assets/imp/` added to file backups
- [ ] Takedown contact role address set in the release and `Imp_release.tpl`, and its mailbox monitored
- [ ] `bin/imp-sweep-files.php --apply` and `bin/imp-press-sweep-files.php --apply` scheduled in
      cron as uid 33
- [ ] Default photos looked through and loaded by an ORK admin (`bin/imp-load-defaults.php`)
- [ ] Press page and public brand page answer 404 while off; one printed QR code scanned
