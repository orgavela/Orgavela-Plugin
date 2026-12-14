#!/usr/bin/env bash
# Regression test for scripts/ci/orgavela-install-remote.sh, the part of the
# installation path that runs on the host.
# Usage: install-remote-test.sh <repo-dir> <uop-core.zip>
# Needs Docker and python3. A second package with another version number is
# derived from the given one. The disposable WordPress gets
# home = https://orgavela.com in its own throwaway database only; the Docker
# network is internal, nothing leaves it. Everything is removed on exit.
set -euo pipefail
[[ $# -eq 2 ]] || { echo "Usage: $0 <repo-dir> <uop-core.zip>" >&2; exit 64; }
repo="$(cd "$1" && pwd)"; v1="$(readlink -f "$2")"
work="$(mktemp -d)"; v2="$work/v2.zip"
net=uop-install-test-net; db=uop-install-test-db; vol=uop-install-test-wp; pass=uop_disposable_test
cleanup() { docker rm -f "$db" >/dev/null 2>&1 || true; docker volume rm -f "$vol" >/dev/null 2>&1 || true; docker network rm "$net" >/dev/null 2>&1 || true; }
trap 'cleanup; rm -rf "$work"' EXIT; cleanup
V2='9.9.8-rc.1'
V1="$(python3 - "$v1" "$v2" "$V2" <<'PY2'
import re, sys, zipfile
source, target, other = sys.argv[1:4]
with zipfile.ZipFile(source) as zin:
    header = re.search(rb'^ \* Version: (\S+)$', zin.read('uop-core/uop-core.php'), re.M)
    version = header.group(1).decode() if header else ''
    with zipfile.ZipFile(target, 'w', zipfile.ZIP_DEFLATED) as zout:
        for item in zin.infolist():
            data = zin.read(item.filename)
            if version and item.filename in ('uop-core/uop-core.php', 'uop-core/readme.txt'):
                data = data.replace(version.encode(), other.encode())
            zout.writestr(item, data)
print(version)
PY2
)"
[[ "$V1" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.[0-9]+)?$ && "$V1" != "$V2" ]] || { echo "Unexpected package version '$V1'." >&2; exit 1; }
chmod 755 "$work"; chmod 644 "$v2"
echo "Package under test: $V1; derived second package: $V2"
docker network create --internal "$net" >/dev/null
docker volume create "$vol" >/dev/null
docker run -d --name "$db" --network "$net" -e MYSQL_ROOT_PASSWORD="$pass" -e MYSQL_DATABASE=uop_test mariadb:10.11 >/dev/null
docker run --rm -v "$vol":/wp wordpress:php8.3-apache sh -c 'cp -a /usr/src/wordpress/. /wp/' >/dev/null
for _ in $(seq 1 60); do docker exec "$db" mariadb-admin ping -h 127.0.0.1 -p"$pass" --silent >/dev/null 2>&1 && break; sleep 2; done
docker run --rm --user 0 --network "$net" -e DB_HOST="$db" -e DB_PASS="$pass" -e V1="$V1" -e V2="$V2" \
  -v "$vol":/wp -v "$repo/scripts/ci/orgavela-install-remote.sh":/probe/install.sh:ro \
  -v "$v1":/probe/v1.zip:ro -v "$v2":/probe/v2.zip:ro wordpress:cli-php8.3 bash -c '
set -uo pipefail
mkdir -p /probe-bin /probe-home && export HOME=/probe-home
printf "#!/bin/sh\nexec /usr/local/bin/wp --allow-root \"\$@\"\n" > /probe-bin/wp && chmod +x /probe-bin/wp
export PATH="/probe-bin:$PATH"
sleep 3
wp config create --path=/wp --dbname=uop_test --dbuser=root --dbpass="$DB_PASS" --dbhost="$DB_HOST" --dbcharset=utf8mb4 --force >/dev/null
wp config set WP_HTTP_BLOCK_EXTERNAL true --raw --path=/wp >/dev/null
wp config set DISABLE_WP_CRON true --raw --path=/wp >/dev/null
wp core install --path=/wp --url=https://orgavela.com --title=Probe --admin_user=probe_admin --admin_password="$(head -c 20 /dev/urandom | od -An -tx1 | tr -d " \n")" --admin_email=probe@example.invalid --skip-email >/dev/null
plugin=/wp/wp-content/plugins/uop-core
pass=0; fail=0
ok()   { echo "PASS: $1"; pass=$((pass+1)); }
bad()  { echo "FAIL: $1"; fail=$((fail+1)); }
run()  { cp "/probe/$1.zip" "$HOME/.uop-install-$2.zip"; bash -s -- "$5" "$2" "$3" "$4" < /probe/install.sh; }
ver()  { wp --path=/wp --skip-plugins --skip-themes plugin get uop-core --field=version 2>/dev/null; }
clean_home() { [ -z "$(ls -A "$HOME" | grep -v "^\.wp-cli$" || true)" ]; }

out="$(run v1 101 upload "$V1" /wp 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(ver)" = "$V1" ] && ! wp --path=/wp plugin is-active uop-core && clean_home && ok "upload installs the files, inactive, no leftovers" || bad "upload ($rc): $out"
[ "$(stat -c %a "$plugin/uop-core.php")" = 644 ] && [ "$(stat -c %a "$plugin")" = 755 ] && ok "installed files keep the usual plugin permissions (644/755)" || bad "permissions: $(stat -c %a "$plugin/uop-core.php") / $(stat -c %a "$plugin")"

out="$(run v2 102 upload "$V2" /wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(ver)" = "$V1" ] && clean_home && ok "second upload is refused, existing files untouched" || bad "second upload ($rc): $out"

out="$(run v2 103 replace "$V2" /wp/../wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(ver)" = "$V1" ] && clean_home && ok "root with .. is refused, transferred package removed" || bad "dot-dot root ($rc): $out"

wp --path=/wp plugin activate uop-core >/dev/null 2>&1 || bad "activation of the probe plugin failed"
echo "INFO: is-active with --skip-plugins says: $(wp --path=/wp --skip-plugins plugin is-active uop-core && echo active || echo inactive) (plugin is really active)"
out="$(run v2 104 replace "$V2" /wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(ver)" = "$V1" ] && wp --path=/wp plugin is-active uop-core && clean_home && ok "replace of an active plugin is refused, nothing changed" || bad "replace while active ($rc): $out"

wp --path=/wp plugin deactivate uop-core >/dev/null 2>&1
out="$(run v2 105 replace 9.9.9 /wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(ver)" = "$V1" ] && clean_home && ok "version mismatch rolls back to the previous files" || bad "mismatch rollback ($rc): $out"

head -c 2000 /probe/v2.zip > "$HOME/.uop-install-106.zip"
out="$(bash -s -- /wp 106 replace "$V2" < /probe/install.sh 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(ver)" = "$V1" ] && clean_home && ok "damaged package leaves the previous files in place" || bad "damaged package ($rc): $out"

out="$(run v2 107 replace "$V2" /wp 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(ver)" = "$V2" ] && ! wp --path=/wp plugin is-active uop-core && clean_home && ok "replace swaps an inactive plugin, stays inactive, no leftovers" || bad "replace ($rc): $out"

wp --path=/wp option update home https://example.invalid >/dev/null
out="$(run v1 108 replace "$V1" /wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(ver)" = "$V2" ] && clean_home && ok "foreign target (home differs) is refused" || bad "foreign target ($rc): $out"
wp --path=/wp option update home https://orgavela.com >/dev/null

rm -rf "$plugin"
out="$(run v1 109 replace "$V1" /wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ ! -e "$plugin" ] && clean_home && ok "replace without an installed plugin is refused" || bad "replace without plugin ($rc): $out"

out="$(run v1 110 install "$V1" /wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ ! -e "$plugin" ] && clean_home && ok "unknown mode is refused, transferred package removed" || bad "unknown mode ($rc): $out"

# A leftover of an interrupted earlier run with the same id must stop the run
# and must not be deleted: it may hold the only copy of the previous files.
run v1 111 upload "$V1" /wp >/dev/null 2>&1
mkdir "$HOME/.uop-previous-112" && echo keep > "$HOME/.uop-previous-112/marker"
out="$(run v2 112 replace "$V2" /wp 2>&1)"; rc=$?
[ $rc -ne 0 ] && [ "$(ver)" = "$V1" ] && [ -f "$HOME/.uop-previous-112/marker" ] && ok "leftover of an earlier run stops the run and is kept" || bad "leftover ($rc): $out"
rm -rf "$HOME/.uop-previous-112"

# The script arrives on standard input; a command inside it must not be able
# to swallow the rest of it.
out="$(run v2 113 replace "$V2" /wp 2>&1)"; rc=$?
[ $rc -eq 0 ] && [ "$(ver)" = "$V2" ] && clean_home && echo "$out" | grep -q "NOT activated" && ok "script fed over standard input runs to its last line" || bad "stdin run ($rc): $out"

echo "RESULT: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
'
