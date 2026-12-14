#!/usr/bin/env bash
# Disposable WordPress integration environment for a UOP Core checkout.
# Usage: uop-itest.sh <plugin-dir> [db-image] [name-suffix] [-- command...]
# Default command: composer test:integration + WP-CLI activate/deactivate.
# Everything is synthetic and removed on exit; no outbound network is needed.
set -euo pipefail
plugin="$(cd "$1" && pwd)"; db_image="${2:-mariadb:10.11}"; sfx="${3:-a}"
shift $(( $# < 3 ? $# : 3 )); [[ "${1:-}" == "--" ]] && shift
net="uop-it-$sfx"; db="uop-db-$sfx"; vol="uop-wp-$sfx"; pass="uop_disposable_test"
cleanup() { docker rm -f "$db" >/dev/null 2>&1 || true; docker volume rm -f "$vol" >/dev/null 2>&1 || true; docker network rm "$net" >/dev/null 2>&1 || true; }
trap cleanup EXIT; cleanup
docker network create "$net" >/dev/null
docker volume create "$vol" >/dev/null
docker run -d --name "$db" --network "$net" -e MYSQL_ROOT_PASSWORD="$pass" -e MYSQL_DATABASE=uop_test "$db_image" >/dev/null
docker run --rm -v "$vol":/wp wordpress:php8.3-apache sh -c 'cp -a /usr/src/wordpress/. /wp/' >/dev/null
for i in $(seq 1 60); do docker exec "$db" sh -c "mysqladmin ping -h 127.0.0.1 -p$pass --silent || mariadb-admin ping -h 127.0.0.1 -p$pass --silent" >/dev/null 2>&1 && break; sleep 2; done
wp() { docker run --rm --user 0 --network "$net" -e UOP_TEST_ALLOW_DATABASE=1 -e WP_ROOT=/wp -e COMPOSER_ALLOW_SUPERUSER=1 \
  -v "$vol":/wp -v "$plugin":/wp/wp-content/plugins/uop-core -w /wp/wp-content/plugins/uop-core wordpress:cli-php8.3 "$@"; }
admin_pw="$(openssl rand -hex 20)"
wp sh -c "sleep 3; wp --allow-root config create --path=/wp --dbname=uop_test --dbuser=root --dbpass=$pass --dbhost=$db --dbcharset=utf8mb4 --dbprefix=uop_ci_ --force >/dev/null \
 && wp --allow-root config set WP_DEBUG true --raw --path=/wp >/dev/null && wp --allow-root config set WP_HTTP_BLOCK_EXTERNAL true --raw --path=/wp >/dev/null && wp --allow-root config set AUTOMATIC_UPDATER_DISABLED true --raw --path=/wp >/dev/null && wp --allow-root config set DISABLE_WP_CRON true --raw --path=/wp >/dev/null \
 && wp --allow-root core install --path=/wp --url=http://127.0.0.1:8080 --title=UOP-Test --admin_user=uop_test_admin --admin_password=$admin_pw --admin_email=uop@example.invalid --skip-email >/dev/null \
 && wp --allow-root core version --path=/wp"
if [[ $# -gt 0 ]]; then wp "$@"; else
  wp sh -c 'php vendor/bin/phpunit -c phpunit.integration.xml && wp --allow-root plugin activate uop-core --path=/wp && wp --allow-root plugin deactivate uop-core --path=/wp'
fi
