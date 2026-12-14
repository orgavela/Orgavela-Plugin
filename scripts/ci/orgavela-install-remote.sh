#!/usr/bin/env bash
# Runs ON the OrgaVela host, fed over SSH by deploy-orgavela-ssh.yml:
#   bash -s -- <wp-root> <run-id> <upload|replace> <version> < this-file
# Installs the already transferred, checksum-verified package as plugin files.
# It never activates the plugin and never runs a migration.
#   upload:  first installation; refuses if the plugin directory exists.
#   replace: swaps an existing, INACTIVE plugin directory; on any failure the
#            previous directory is put back.
set -euo pipefail

# The whole body lives in main() and runs with stdin closed: the script itself
# arrives on stdin, and no command inside may swallow the rest of it.
main() {
  root="${1:-}"; run_id="${2:-}"; mode="${3:-}"; version="${4:-}"
  [[ "$run_id" =~ ^[0-9]+$ ]] || { echo 'Invalid run id.'; exit 1; }

  zip="$HOME/.uop-install-$run_id.zip"
  stage="$HOME/.uop-stage-$run_id"
  previous="$HOME/.uop-previous-$run_id"
  destination=''
  installed=0
  moved=0
  # From here on every exit removes the transferred package and the staging
  # directory; a failed replace puts the previous plugin directory back.
  cleanup() {
    code=$?
    if (( code != 0 )); then
      if (( installed == 1 )); then rm -rf -- "$destination"; fi
      if (( moved == 1 )); then
        mv -- "$previous" "$destination" && echo 'Previous plugin directory restored.'
      fi
    else
      rm -rf -- "$previous"
    fi
    rm -rf -- "$stage"
    rm -f -- "$zip"
    exit "$code"
  }
  trap cleanup EXIT

  [[ "$root" =~ ^/[a-zA-Z0-9._/-]+$ && "$root" != *..* && "${root,,}" != *dreamloud* ]] || { echo 'Invalid WordPress root.'; exit 1; }
  [[ "$mode" == upload || "$mode" == replace ]] || { echo 'Invalid mode.'; exit 1; }
  [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.[0-9]+)?$ ]] || { echo 'Invalid version.'; exit 1; }
  destination="$root/wp-content/plugins/uop-core"

  wp_cli() { wp --path="$root" --skip-plugins --skip-themes "$@"; }

  [[ -f "$root/wp-config.php" && -d "$root/wp-content/plugins" ]] || { echo 'No WordPress installation at the given root.'; exit 1; }
  home="$(wp_cli option get home)"
  [[ "$home" == 'https://orgavela.com' ]] || { echo 'Incorrect WordPress target.'; exit 1; }
  [[ ! -L "$destination" ]] || { echo 'Plugin path is a symbolic link; refused.'; exit 1; }

  if [[ "$mode" == upload ]]; then
    [[ ! -e "$destination" ]] || { echo 'Plugin already exists; use replace after deactivating it.'; exit 1; }
  else
    [[ -d "$destination" ]] || { echo 'No installed plugin to replace; use upload.'; exit 1; }
    # Read the stored option itself, so the answer does not depend on how the
    # command line tool treats plugins that are skipped for this call.
    # shellcheck disable=SC2016
    state="$(wp_cli eval '
      global $wpdb;
      if ( is_multisite() ) { echo "multisite"; return; }
      $stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", "active_plugins" ) );
      $active = maybe_unserialize( $stored );
      echo ( is_array( $active ) && in_array( "uop-core/uop-core.php", $active, true ) ) ? "active" : "inactive";
    ')"
    [[ "$state" == inactive ]] || { echo "Plugin state is '$state'; deactivate it before replacing. Nothing changed."; exit 1; }
  fi

  [[ -f "$zip" && ! -e "$stage" && ! -e "$previous" ]] || { echo 'Transferred package missing or leftovers of an earlier run present.'; exit 1; }
  mkdir -m 700 "$stage"
  unzip -q "$zip" -d "$stage"
  [[ -f "$stage/uop-core/uop-core.php" && -f "$stage/uop-core/vendor/autoload.php" ]] || { echo 'Package content incomplete.'; exit 1; }

  if [[ "$mode" == replace ]]; then
    mv -- "$destination" "$previous"
    moved=1
  fi
  mv -- "$stage/uop-core" "$destination"
  installed=1

  got="$(wp_cli plugin get uop-core --field=version)"
  [[ "$got" == "$version" ]] || { echo "Installed version '$got' differs from the built package '$version'."; exit 1; }
  echo "UOP plugin files installed ($mode, version $version) - NOT activated, no database migration."
}

main "$@" < /dev/null
