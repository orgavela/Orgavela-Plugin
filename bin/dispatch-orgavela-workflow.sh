#!/usr/bin/env bash
# OrgaVela-only GitHub Actions launcher, to be run in an authorized gh CLI session.
# The package is built inside the started run from the current commit of main;
# the SHA-256 argument is optional and, if given, must match that package.
set -euo pipefail
repo='orgavela/Orgavela-Plugin'
[[ $# -ge 2 ]] || { echo "Usage: $0 sftp probe | sftp install orgavela.com [SHA256] | ssh probe | ssh upload|replace orgavela.com [SHA256]" >&2; exit 64; }
transport="$1"
action="$2"
shift 2
case "$transport" in
  sftp) workflow="deploy-orgavela-sftp.yml"; writes='install' ;;
  ssh) workflow="deploy-orgavela-ssh.yml"; writes='upload replace' ;;
  *) echo "Unknown transport" >&2; exit 64 ;;
esac
target=""
checksum=""
if [[ "$action" == probe && $# -eq 0 ]]; then
  :
elif [[ " $writes " == *" $action "* && ( $# -eq 1 || $# -eq 2 ) ]]; then
  target="$1"
  checksum="${2:-}"
  [[ "$target" == orgavela.com ]] || { echo "Refusing unsafe target" >&2; exit 65; }
  [[ -z "$checksum" || "$checksum" =~ ^[0-9a-fA-F]{64}$ ]] || { echo "Refusing malformed hash" >&2; exit 65; }
else
  echo "Refusing unsupported action or arguments" >&2
  exit 64
fi
command -v gh >/dev/null || { echo "GitHub CLI is missing" >&2; exit 69; }
gh auth status >/dev/null 2>&1 || { echo "Authenticate GitHub CLI privately, never paste a token into chat" >&2; exit 77; }
case "$transport" in
  sftp)
    gh workflow run "$workflow" --repo "$repo" --ref main \
      -f "operation=$action" -f "target_domain=$target" -f "expected_sha256=$checksum"
    ;;
  ssh)
    gh workflow run "$workflow" --repo "$repo" --ref main \
      -f "operation=$action" -f "confirm_target=$target" -f "expected_sha256=$checksum"
    ;;
esac
echo "Dispatch submitted, run not yet verified. Check https://github.com/$repo/actions"
