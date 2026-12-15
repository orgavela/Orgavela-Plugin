#!/usr/bin/env bash
# Read-only checks before a release:
#   release-preconditions.sh <owner/repo> <commit> <version>
# Fails unless (1) no tag v<version> exists yet and (2) the CI workflow has a
# successful run on main for exactly this commit. Needs gh with read access.
set -euo pipefail
repo="${1:-}"; sha="${2:-}"; version="${3:-}"
[[ "$repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || { echo 'Invalid repository.' >&2; exit 2; }
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo 'Invalid commit.' >&2; exit 2; }
[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-(alpha|beta|rc)\.(0|[1-9][0-9]*))?$ ]] || { echo 'Invalid version.' >&2; exit 2; }

# An empty list means the tag is free; anything that is not a number is an
# error of the query and must not be read as "free".
tags="$(gh api "repos/$repo/git/matching-refs/tags/v$version" --jq "[.[] | select(.ref == \"refs/tags/v$version\")] | length")"
[[ "$tags" =~ ^[0-9]+$ ]] || { echo 'Could not read the tags.' >&2; exit 1; }
(( tags == 0 )) || { echo "Tag v$version already exists; a version number is published once." >&2; exit 1; }

runs="$(gh api -X GET "repos/$repo/actions/workflows/ci.yml/runs" -f head_sha="$sha" -f branch=main -f event=push -f status=success -f per_page=1 --jq '.total_count')"
[[ "$runs" =~ ^[0-9]+$ ]] || { echo 'Could not read the CI runs.' >&2; exit 1; }
(( runs >= 1 )) || { echo "No successful CI run on main for commit $sha." >&2; exit 1; }
echo "Preconditions met: tag v$version is free, CI is green for $sha."
