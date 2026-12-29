# API v2 performance bench (H-08)

`bench.php` measures the v2 kernel the way PHP-FPM runs it: bootstrap cost, compiled-table loads under
opcache, `Router::match` worst cases, the full middleware onion on `GET /v2/ping` with a per-layer breakdown,
the per-request I/O the kernel does, and the ten most-called operations against a real database.

It is CLI only and read-only: the kernel is built with a no-op usage recorder and audit writer, a key
authenticator that never reads or touches `ork_api_key`, and an in-memory rate-limit store. The operation probe
runs the real handlers and their real queries. The `io` section times the two kernel writes (usage upsert, key
touch) only under `ENVIRONMENT=TEST`.

```sh
# The local mirror (ork), opcache on, PHP 8.1 as in production
docker exec -e ENVIRONMENT=DEV ork3-php8-app php -d opcache.enable_cli=1 \
    /var/www/ork.amtgard.com/tools/api-perf/bench.php --iterations=30 \
    --player=17323 --park=74 --date=2026-04-25 --kingdom=8 --event=14370 --search=smith

# Fixture scale (ork_test), including the kernel writes
docker exec -e ENVIRONMENT=TEST -e ORK3_TEST_DB_HOST=ork3-php8-test-db -e ORK3_TEST_DB_PORT=3306 ork3-php8-app \
    php -d opcache.enable_cli=1 /var/www/ork.amtgard.com/tools/api-perf/bench.php --only=kernel,io,ops ...
```

From a worktree, use `/var/www/ork.amtgard.com/.worktrees/<name>/tools/api-perf/bench.php`.
`--only=boot,tables,router,kernel,io,ops` picks sections. In one CLI process the first `require` of a table is
its compile cost and later ones are opcache hits; boot figures are cold (CLI opcache starts empty), so take
warm `startup.php` figures from PHP-FPM.

The traffic ranking behind the ten operations comes from `ork_api_tally` (v1 calls per endpoint) mapped through
`orkservice/Api/generated/v1-map.json`.
