# IMP (photo library) — Deploy Runbook

For whoever deploys the ORK. IMP ships **off**: no kingdom has it until a manager turns it on. Even
so, the server has to be ready before the code goes live, and one legal step has to finish before
anyone turns it on in production.

## 0. Hard gate: the Amtgard Media Release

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

## 1. Migration first, then code

Run the migration **before** the new code is served. The IMP pages and actions read the
`ork_imp_*` tables, and the Kingdom and Park pages check `ork_imp_enabled` to decide whether to
show the Marketing button.

```bash
mariadb -u<user> -p <database> < db-migrations/2026-12-07-imp-foundation.sql
```

It is idempotent (`CREATE TABLE IF NOT EXISTS`, `ADD COLUMN IF NOT EXISTS` for the takedown
requester columns added after the first copy of the file, `INSERT IGNORE` for the 50 seeded tags),
so it is safe to run again, and a database that ran an earlier copy picks up the new columns. It creates `ork_imp_photo`, `ork_imp_tag`, `ork_imp_photo_tag`, `ork_imp_share`,
`ork_imp_takedown`, `ork_imp_member` and `ork_imp_enabled`. It does not turn IMP on anywhere.

## 2. Reload php-fpm after the migration

Yapo caches each table's column list in APCu for 24 hours. New tables read as empty to the web
workers until php-fpm reloads (the CLI is unaffected, so a CLI check can look fine while the site
isn't). Reload the fpm master after the migration and after any later IMP column change. PID 1 in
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

## 6. After the deploy

1. Check a kingdom page. With IMP off, officers see **Admin Tasks → Marketing (IMP)** and nobody
   sees a Marketing button.
2. Only after the release gate (step 0) clears: a kingdom manager turns IMP on from the Access
   page, uploads one test photo, and confirms that it shows in the library, that `Imp/file` serves
   it, and that `/assets/imp/...` answers 404.
3. If a page shows stale results after a deploy, flush memcache (GhettoCache keeps entries for up
   to 30 minutes).

## Checklist

- [ ] Media Release reviewed by counsel, DRAFT banner removed, merged (before turning IMP on)
- [ ] `db-migrations/2026-12-07-imp-foundation.sql` run on the production database
- [ ] App image rebuilt and container recreated (nginx config and php.ini baked in)
- [ ] php-fpm reloaded after the migration (or the container recreated afterwards)
- [ ] `/assets/imp/` answers 404; fpm `upload_max_filesize` 8M and `post_max_size` 10M
- [ ] Upstream proxy body limit ≥ 10 MB
- [ ] `DIR_IMP` defined in production `config.php`; `assets/imp/` writable by uid 33
- [ ] `assets/imp/` added to file backups
- [ ] Takedown contact role address set in the release and `Imp_release.tpl`, and its mailbox monitored
- [ ] `bin/imp-sweep-files.php --apply` scheduled in cron as uid 33
