#!/bin/sh

# Pass deployment-specific container env through to php-fpm. The sysv
# `service` wrapper below scrubs the environment before starting the fpm
# master, so the pool's clear_env=no has nothing to inherit. This script IS
# started with the container env, so materialize the vars into the pool
# config here. Idempotent across container restarts (delete-then-append).
#
# Empty values are skipped: `env[X] = ""` stops php-fpm from starting, and
# config/bootstrap.php fills anything missing from the repo .env and the
# mounted secrets file.
#
# ENVIRONMENT is deliberately NOT written here. The dev and staging images
# bake `env[ENVIRONMENT] = DEV` into the pool; the production image bakes
# nothing, and PHP reads "no ENVIRONMENT" as production. Deriving it at
# container start would put a production container in DEV mode whenever its
# compose file happened to carry ENVIRONMENT=DEV (the legacy prod files do).
POOL=/etc/php/8.1/fpm/pool.d/www.conf
if [ -f "$POOL" ]; then
	sed -i '/^env\[.*\] = ""$/d; /^env\[ORK3_/d; /^env\[CF_/d; /^env\[AMAZON_SES_/d; /^env\[CARTO_/d; /^env\[HOST_ENV_/d' "$POOL"
	for v in ORK3_DB_HOST ORK3_DB_USER ORK3_DB_PASSWORD ORK3_DB_DATABASE ORK3_DB_PROFILE \
		ORK3_TEST_DB_HOST ORK3_TEST_DB_PORT CF_API_TOKEN CF_ZONE_ID CARTO_API_KEY \
		AMAZON_SES_HOST AMAZON_SES_USERNAME AMAZON_SES_PASSWORD AMAZON_SES_FROM_EMAIL AMAZON_SES_PORT \
		HOST_ENV_SECRETS_DIR HOST_ENV_VAULT_RUNTIME_DIR; do
		val=$(printenv "$v") && [ -n "$val" ] && echo "env[$v] = \"$val\"" >> "$POOL"
	done
fi

# /var/log may be a fresh host mount (docker/compose.prod.yml).
mkdir -p /var/log/nginx
/usr/sbin/service nginx start
/usr/sbin/service php8.1-fpm start
/usr/sbin/service memcached start

while true; do sleep 1; done
