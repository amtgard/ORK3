# API v2 spec tooling

Home of the OpenAPI 3.1 spec build for the v2 REST API (`orkservice/Api/`).

- `php tools/api-spec/build.php` builds `orkservice/Api/spec/openapi.v2.json` and the compiled tables in `orkservice/Api/generated/` (added by later tasks).
- `php tools/api-spec/build.php --check` verifies the committed output is current.
- Lint: `node_modules/.bin/redocly lint orkservice/Api/spec/openapi.v2.json`.

Tools come from `vendor/` (swagger-php, `composer install --ignore-platform-req=ext-redis`) and `node_modules/` (`@redocly/cli`, `openapi-typescript`, `rapidoc`; `npm ci`). In a worktree, set `ORK_API_TOOLS_ROOT` to the checkout that has them installed.

This directory currently holds only this file; the build scripts arrive with later tasks.
