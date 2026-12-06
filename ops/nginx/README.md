# Host nginx configuration (production)

Production's **host** nginx config is not managed by this repository. It lives on
the prod box at `/etc/nginx/` and is edited by hand. What's here are the pieces
worth keeping under version control, so they can be reviewed and restored.

Not to be confused with:

- `nginx.ork3.config` — the nginx config *inside* the app container, baked at build time.
- `staging/nginx-ork-staging.conf` — staging's host config, which *is* tracked.

## The blue/green trap

`greenblue.sh` deploys by rebuilding the app container in the other colour and
re-pointing nginx at it:

```bash
rm "/etc/nginx/sites-enabled/default"
ln -s "/etc/nginx/sites-available/$TARGET_COLOR" "/etc/nginx/sites-enabled/default"
service nginx restart
```

So `sites-enabled/default` is **disposable** — it is deleted on every deploy.
Anything you add there survives until the next colour swap and then vanishes.
`sites-available/blue` and `sites-available/green` are the real files, and they
must be kept in step: whatever one has, the other needs, or the config
flip-flops depending on which colour happens to be live.

Edit the colour files, never `sites-enabled/default`, and keep shared config in
a snippet included from both.

## snippets/dev-downloads.conf

Serves the redacted developer database and assets archive at
`https://ork.amtgard.com/dev-downloads/` behind Basic auth, so they don't have
to be hosted on someone's personal domain. See the "Producing a redacted
database" section of the main [README](../../README.md).

To deploy or restore it:

```bash
# 1. the snippet itself
sudo cp ops/nginx/snippets/dev-downloads.conf /etc/nginx/snippets/
sudo chmod 644 /etc/nginx/snippets/dev-downloads.conf

# 2. include it from BOTH colours, inside the port-443 server block,
#    above `location / { proxy_pass ... }`
#       include snippets/dev-downloads.conf;

# 3. check and reload
sudo nginx -t && sudo service nginx reload
```

Two things the snippet depends on, neither of them in git:

| | |
|---|---|
| `/var/www/ork-dev-downloads/` | the files, owned `ubuntu:ubuntu`, outside the repo so deploys never touch them |
| `/etc/nginx/.htpasswd-devdownloads` | credentials, `640 root:www-data`. Add a user with `htpasswd -B /etc/nginx/.htpasswd-devdownloads <name>` (drop `-c`, which truncates the file) |

The directory is deliberately **not** in `robots.txt`. A `Disallow` line would
advertise it; the Basic auth is what actually protects it, and the snippet also
sends `X-Robots-Tag: noindex, nofollow, noarchive`.

## API v2 (`/api/v2/`): edge runbook

Audience: the upstream `amtgard/ORK3` infrastructure maintainer (decision U12).
Agents change no Cloudflare rule and no production config; everything below is
applied by the maintainer. API v2 general availability waits on their written
confirmation that **origin ingress is Cloudflare-only** (precondition H-14).

### What the repo changes

`nginx.ork3.config` (baked into every image: `Dockerfile.dev`, `Dockerfile.prod`,
`Dockerfile.nginx-php8`) gains `location ^~ /api/v2/`, which sends every request to
`orkservice/Api/index.php` with the original URI intact in `REQUEST_URI` (PHP strips the
leading `/api`), plus `location = /api` redirecting to the explorer. PHP owns CORS for
this location, OPTIONS preflights included (`Authorization`, `X-Ork-Key`, GET/POST/PUT/
PATCH/DELETE), so the v1 nginx-answered preflight is deliberately not used here. The
location declares its own `add_header`, which stops inheritance of the server-level
`Access-Control-Allow-Origin *`. It goes live at the next blue/green rebuild. Staging bakes
the same file, so `staging/nginx-ork-staging.conf` (a host vhost proxying everything) needs
no edit.

### Cloudflare rules (maintainer applies)

1. Skip the browser challenge for `/api/v2/*`; the origin authenticates and rate limits.
2. Extend the "Allow CORS preflight (OPTIONS) on API paths" rule to `/api/v2/*`. A
   preflight carries no custom headers, so without it the edge blocks it.
3. Add an edge rate-limit rule on `/api/v2/*` as an outer guard only.
4. `/api/v2/openapi.json` needs no rule of its own (the origin requires a key and a login, U9).
5. Leave the existing `X-Ork-Key` skip rules for `/orkservice/*` until v1 retirement. After
   V-03 ships, add a rule letting `X-Ork-Key` values starting with `ork_` through to v1 (the
   origin then validates them).
6. **No "Cache Everything" or any edge cache rule on `/api/v2/*`.** Cloudflare ignores `Vary`
   other than `Accept-Encoding` and would serve one key's or one origin's response (including
   its `Access-Control-Allow-Origin`) to another caller.
7. **Restrict origin ingress to Cloudflare IP ranges** (firewall/security group, or
   authenticated origin pulls). nginx trusts `CF-Connecting-IP` from the host-proxy range
   (`set_real_ip_from`), so if the origin is reachable directly the header can be forged and
   every per-IP limit, login throttling included, is bypassable. Report back whether done.

### Configuration constants

Environment variables read by `config.php` (defaults in `config.dist.php`):

| Constant | Meaning | Default |
|---|---|---|
| `ORK_API_KEY_PEPPER`, `ORK_API_KEY_PEPPER_VERSION`, `ORK_API_KEY_PEPPER_PREVIOUS` | Key-hash pepper, its version, and the prior pepper during rotation | dev pepper / 1 / empty |
| `ORK_API_CURSOR_SECRET` | Signs pagination cursors | dev secret |
| `ORK_API_IDEMPOTENCY_SECRET` | Keys the stored idempotency request hash (CL-IDEM) | dev secret |
| `ORK_API_SESSION_MAX_AGE_DAYS` | Absolute session age accepted on v2; 0 = off | 180 |
| `ORK_API_GEOCODE_DAILY_GLOBAL`, `ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL` | Site-wide daily caps on paid upstreams | 500 / 1000 |
| `ORK_API_V2_ENABLED` | v2 on/off switch | 1 |
| `ORK_API_DOCS_KEY` | Publishable docs key shown to the explorer | empty |
| `ORK_API_V1_DEPRECATION_DATE` | v1 deprecation date header | empty |

Generate the pepper, the cursor secret and the idempotency secret with
`openssl rand -base64 48` (production must set all three; the dev fallbacks apply only when
`ENVIRONMENT` is DEV/TEST). Outside DEV/TEST an empty, under-32-byte or dev-default
`ORK_API_IDEMPOTENCY_SECRET` makes every write sent with an `Idempotency-Key` answer 503
`unavailable`, with one `ORK_API_IDEMPOTENCY_SECRET is empty...` line in the PHP error log.

**Idempotency secret (CL-IDEM):** `ork_api_idempotency.request_hash` is an HMAC under this
secret, and credential-named body fields (password, token, secret, ...) are replaced by a keyed
digest before hashing; a response carrying such a field is stored without its body. Rotating
the secret needs no migration: a retry whose original row was hashed under the old secret gets
422 `idempotency_key_reuse` (never a second write) until the row expires (24 h). The same holds
for rows written before CL-IDEM shipped (unkeyed SHA-256). Do not truncate the table on deploy:
that would turn those retries into cache misses that repeat the write. Treat the secret like the
pepper: a database reader who also has it can again test guesses offline.

**Pepper rotation:** set `ORK_API_KEY_PEPPER_PREVIOUS` to the current pepper, set
`ORK_API_KEY_PEPPER` to the new one, increment `ORK_API_KEY_PEPPER_VERSION`, deploy. Rows
re-hash to the new version on use. Once no row older than the new version is still in use
(`SELECT COUNT(*) FROM ork_api_key WHERE hash_version < <new>`, and check their
`last_used_at`), clear `PREVIOUS`. Keys never used during the window must be rotated: a row
two versions old no longer verifies.

### Deploy notes

- Production `ENVIRONMENT` must never be `TEST`.
- API `max_execution_time` must be 300 s or less (the actor-session created-age rule
  depends on it).
- F-31 deploy order: widen migration, then code, then the digest migration. The digest
  migration rebuilds `ork_mundane` and holds a table lock for that window; schedule it
  accordingly.
- The nginx config is image-baked: the `/api/v2/` location is live only after the next
  blue/green rebuild.

### Scheduled jobs

There is no shared job runner; each `bin/*.php` carries its own cron line. For
`bin/api-maintenance.php` (copied from its header). `HTTP_HOST` must be the public site host:
the site config builds its URL constants from it, and the notice sent when an acting-key
request expires links to the owner page through them.

```
# /etc/cron.d/ork-api-maintenance
15 3 * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/api-maintenance.php >> /var/log/ork-api-maintenance.log 2>&1
```

The daily run purges audit rows, expires unanswered acting-key requests (7 days), purges
expired idempotency rows, the survey-respondent idempotency rows and stale actor sessions, and
checks the database clock. Two steps also run hourly, on their own lines: the actor-session
backstop for crashed requests, and the respondent purge (CL-P3C; may run every 10 minutes):

```
# /etc/cron.d/ork-api-maintenance-hourly
5 * * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/api-maintenance.php --only=actor-sessions >> /var/log/ork-api-maintenance.log 2>&1
7 * * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/api-maintenance.php --only=respondent-idempotency >> /var/log/ork-api-maintenance.log 2>&1
```

After every deploy or database move, run the clock check alone and treat a non-zero exit as a
failed deploy: `php bin/api-maintenance.php --only=db-clock`.

### Staging

Staging runs `ENVIRONMENT=DEV` (`Dockerfile.nginx-php8`, `docker-compose.staging.yml`)
behind Cloudflare Access (an email allow-list, which also blocks API clients). The DEV
exemptions (the `_path` fallback, pepper, cursor-secret and idempotency-secret fail-open) therefore apply on a
publicly reachable host. Recommended: set a real `ORK_API_KEY_PEPPER`,
`ORK_API_CURSOR_SECRET` and `ORK_API_IDEMPOTENCY_SECRET` there, and consider making the DEV exemptions also require a
non-staging host (`default.theme` already recognises `staging.amtgard.com`). No code
changes here.

### Incidents

- **Leaked key:** suspend it in the Admin UI, read its usage and `ork_api_audit` rows by key
  id for the exposure window, rotate, tell the owner.
- **Compromised player or officer account:** delete all their sessions through the admin
  session tools or `DestroySessionsForUser`, review `request.write` and
  `request.read_sensitive` audit rows by actor, revoke keys they own.
- **Database copy leaving production (decision E1):** the developers' copy of the nightly
  backup excludes `ork_session` rows and blanks `ork_mundane.token`, the password-verifier
  columns (`ork_credential`, and any password hash on `ork_mundane`), the IdP access and
  refresh tokens in `ork_idp_auth`, `ork_api_key.secret_hash` and `ork_api_idempotency`
  bodies. Production disaster-recovery backups stay intact. Local login then works through
  test accounts only. This scrub is a prerequisite for whoever produces the dump.
- **Audit shipping:** send the PHP error log and the `ork_api_audit` stream to storage the
  application user cannot modify.
