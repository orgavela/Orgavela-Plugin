#!/usr/bin/env bash
# Decides how much of the database matrix a run of ci.yml needs, so that the
# CI spends its minutes where they find something:
#   docs  only documentation changed: the checks of the job "quality", no database cell
#   core  a pull request that changes code: two cells at the two ends of the
#         supported range (PHP 8.3 + MySQL 8.0 + WordPress 6.9, PHP 8.5 +
#         MariaDB 11.8 + current WordPress), each with the browser smoke test
#   full  every cell: on main, in the weekly run, by hand, and for a pull
#         request that changes the CI itself
# A push to main counts as "docs" only when the commit before it has a green
# run on main; otherwise main gets every cell.
#
# In the CI:  test-scope.sh            reads EVENT, BEFORE, GITHUB_REPOSITORY and
#                                      the checkout; writes mode and matrix to GITHUB_OUTPUT
# Locally:    test-scope.sh --classify pull_request|push < list-of-changed-paths
set -euo pipefail

# The cells. Their names, "integration (<php>, <db>[, latest])", are the names of the checks.
core_cells='{"php":"8.3","db":"mysql:8.0"},{"php":"8.5","db":"mariadb:11.8","wp":"latest"}'
full_cells="$core_cells"',{"php":"8.3","db":"mariadb:10.11"},{"php":"8.4","db":"mysql:8.0"},{"php":"8.4","db":"mariadb:10.11"},{"php":"8.5","db":"mysql:8.0"},{"php":"8.5","db":"mariadb:10.11"},{"php":"8.5","db":"mysql:8.4","wp":"latest"}'

# True when every path read from standard input is documentation. An empty list is not.
docs_only() {
  local path seen=1
  while IFS= read -r path; do
    [[ -n "$path" ]] || continue
    seen=0
    case "$path" in
      THIRD-PARTY-NOTICES.md) return 1 ;; # part of the installation package
      docs/* | *.md | .github/ISSUE_TEMPLATE/* | .github/CODEOWNERS | .github/dependabot.yml) ;;
      *) return 1 ;;
    esac
  done
  return "$seen"
}

# True when the list changes how the CI itself runs.
touches_ci() {
  grep -qxE '\.github/workflows/ci\.yml|scripts/ci/test-scope\.sh'
}

classify() { # <event>, changed paths on standard input
  local files
  files="$(cat)"
  if docs_only <<< "$files"; then
    echo docs
  elif [[ "$1" == pull_request ]] && ! touches_ci <<< "$files"; then
    echo core
  else
    echo full
  fi
}

if [[ "${1:-}" == --classify ]]; then
  classify "${2:?event}"
  exit 0
fi

event="${EVENT:?}"
mode=full
case "$event" in
  pull_request)
    # The checkout is the merge commit of the pull request: its first parent is
    # the current main, so the difference is what the pull request changes.
    mode="$(git diff --name-only HEAD^1 HEAD | classify pull_request)"
    ;;
  push)
    before="${BEFORE:-}"
    if [[ "$before" =~ ^[0-9a-f]{40}$ && ! "$before" =~ ^0+$ ]] \
      && git fetch --quiet --no-tags --depth=1 origin "$before" 2> /dev/null; then
      mode="$(git diff --name-only "$before" HEAD | classify push)"
      if [[ "$mode" == docs ]]; then
        # Only documentation changed. That is enough only if the code was green
        # before; anything else (red, cancelled, still running, unreadable) runs every cell.
        green="$(gh api -X GET "repos/${GITHUB_REPOSITORY:?}/actions/workflows/ci.yml/runs" \
          -f head_sha="$before" -f branch=main -f event=push -f status=success -f per_page=1 \
          --jq '.total_count' 2> /dev/null || true)"
        if [[ ! "$green" =~ ^[0-9]+$ ]] || ((green < 1)); then
          echo "The commit before ($before) has no green run on main; running every cell."
          mode=full
        fi
      fi
    fi
    ;;
esac

case "$mode" in
  docs) cells="$core_cells" ;; # never expanded: the job "integration" is skipped
  core) cells="$core_cells" ;;
  *) mode=full cells="$full_cells" ;;
esac

echo "Test scope: $mode"
{
  echo "mode=$mode"
  echo "matrix={\"include\":[$cells]}"
} >> "${GITHUB_OUTPUT:?}"
{
  echo "### Test scope: $mode"
  case "$mode" in
    docs) echo "Only documentation changed: quality checks, no database cell." ;;
    core) echo "Pull request with code changes: PHP 8.3 + MySQL 8.0 + WordPress 6.9 and PHP 8.5 + MariaDB 11.8 + current WordPress. Every cell runs on main after the merge." ;;
    full) echo "Every cell of the matrix." ;;
  esac
} >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
