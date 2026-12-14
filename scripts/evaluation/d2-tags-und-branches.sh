#!/usr/bin/env bash
# Einmaliges Aufraeumen nach der Betreiberentscheidung D2 vom 14.12.2026:
# Archiv-Tags setzen und ueberholte Branches loeschen.
#
# Ohne Argument: Probelauf, es wird nichts veraendert.
# Mit --apply:   Tags anlegen und Branches loeschen.
#
# Sicherungen:
# - Ein Branch wird nur geloescht, wenn seine Spitze noch genau dem Commit
#   entspricht, der am 14.12.2026 geprueft wurde. Sonst wird er uebersprungen.
# - Branches mit Commits, die main nicht hat, werden nur geloescht, wenn ihr
#   Archiv-Tag vorhanden ist und auf denselben Commit zeigt.
# - Wiederholbar: Vorhandene Tags und bereits geloeschte Branches werden erkannt.
#
# Braucht die GitHub-CLI (gh) mit Schreibrecht auf das Repository.
# Nach erfolgreichem Lauf werden dieses Skript und sein Workflow entfernt.
set -euo pipefail

REPO='orgavela/Orgavela-Plugin'
MODE='dry-run'
if [[ "${1:-}" == '--apply' ]]; then
  MODE='apply'
elif [[ $# -gt 0 ]]; then
  echo "Unbekanntes Argument: $1" >&2
  exit 2
fi
if [[ "${GITHUB_REPOSITORY:-$REPO}" != "$REPO" ]]; then
  echo "Falsches Repository: ${GITHUB_REPOSITORY}" >&2
  exit 2
fi

done_count=0
skip_count=0
fail_count=0

# Gibt den Commit einer Referenz aus; leer, wenn es sie nicht gibt.
ref_sha() {
  local out
  out="$(gh api "repos/$REPO/git/ref/$1" --jq '.object.sha' 2>/dev/null)" || out=''
  if [[ "$out" =~ ^[0-9a-f]{40}$ ]]; then
    echo "$out"
  fi
}

ensure_tag() {
  local tag="$1" sha="$2" current
  current="$(ref_sha "tags/$tag")"
  if [[ "$current" == "$sha" ]]; then
    echo "  Tag $tag: vorhanden"
    return 0
  fi
  if [[ -n "$current" ]]; then
    echo "  FEHLER: Tag $tag zeigt auf $current statt $sha"
    fail_count=$((fail_count + 1))
    return 1
  fi
  if [[ "$MODE" != 'apply' ]]; then
    echo "  Tag $tag: wuerde auf ${sha:0:7} angelegt"
    return 0
  fi
  if gh api -X POST "repos/$REPO/git/refs" -f ref="refs/tags/$tag" -f sha="$sha" >/dev/null &&
     [[ "$(ref_sha "tags/$tag")" == "$sha" ]]; then
    echo "  Tag $tag: angelegt auf ${sha:0:7}"
    done_count=$((done_count + 1))
    return 0
  fi
  echo "  FEHLER: Tag $tag konnte nicht angelegt werden"
  fail_count=$((fail_count + 1))
  return 1
}

delete_branch() {
  local branch="$1" sha="$2" current
  current="$(ref_sha "heads/$branch")"
  if [[ -z "$current" ]]; then
    echo "  Branch $branch: bereits geloescht"
    return 0
  fi
  if [[ "$current" != "$sha" ]]; then
    echo "  UEBERSPRUNGEN: Branch $branch hat sich geaendert (${current:0:7} statt ${sha:0:7})"
    skip_count=$((skip_count + 1))
    return 0
  fi
  if [[ "$MODE" != 'apply' ]]; then
    echo "  Branch $branch: wuerde geloescht (${sha:0:7})"
    return 0
  fi
  if gh api -X DELETE "repos/$REPO/git/refs/heads/$branch" >/dev/null; then
    echo "  Branch $branch: geloescht (${sha:0:7})"
    done_count=$((done_count + 1))
    return 0
  fi
  echo "  FEHLER: Branch $branch nicht geloescht. Ist er noch geschuetzt? (Settings > Branches)"
  fail_count=$((fail_count + 1))
  return 1
}

# Ohne lesbare API waere "Referenz fehlt" nicht von "kein Zugriff" zu unterscheiden.
if [[ -z "$(ref_sha 'heads/main')" ]]; then
  echo 'Kein Zugriff auf die GitHub-API oder main nicht gefunden; nichts veraendert.' >&2
  exit 2
fi

echo "Modus: $MODE"
while read -r action branch sha tag; do
  [[ -n "$action" ]] || continue
  [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "Ungueltiger Eintrag: $action $branch" >&2; exit 2; }
  case "$action" in
    tag)
      echo "Sichern: $tag"
      ensure_tag "$tag" "$sha" || true
      ;;
    tag+delete)
      echo "Sichern und loeschen: $branch"
      if ensure_tag "$tag" "$sha"; then
        delete_branch "$branch" "$sha" || true
      fi
      ;;
    delete)
      echo "Loeschen (Inhalt liegt auf main): $branch"
      delete_branch "$branch" "$sha" || true
      ;;
    *)
      echo "Unbekannte Aktion: $action" >&2
      exit 2
      ;;
  esac
done <<'PLAN'
tag - 027af05041123e59ff2802edcd1d0ac41b14e44c archive/stack-m6
tag - 4fb50cbf495e482441eb35b5b41507866380cda2 archive/m3-port
tag - da3538b24db84c3c3c739b572f0ebb4c89bed6a9 archive/p4-chain
tag - 630a62c3e518e82a7049275bfaeff8869f5b4dcb archive/p4-02
tag - 3464b4893706228a34487bf5afc25536ca5f79fa archive/backup-pipeline
tag+delete ci/circleci-free-pilot-o03 c478b4c9e74fa8bc73db16945ff9cb2a4270d2da archive/ci/circleci-free-pilot-o03
tag+delete ci/pgp05-stacked-offline-20261021 3f24c2cf1b1dd1137981d665b5d056631b0a64f2 archive/ci/pgp05-stacked-offline-20261021
tag+delete circleci-project-setup 58afc688f975826e718814550414ca52584a04f0 archive/circleci-project-setup
tag+delete docs/m3-review-handoff-20261106 704178928133c46afa4f0765ba71d474d8c33c18 archive/docs/m3-review-handoff-20261106
tag+delete docs/o03-dump-client-work-review d0bf48c2f6b73d0eb56e61da80cb718e24a26041 archive/docs/o03-dump-client-work-review
tag+delete docs/o03-ionos-abort-work-verification 5faf0d10c9bed78b7af050a6b113ea55ebf74f39 archive/docs/o03-ionos-abort-work-verification
tag+delete docs/o03-tls-work-verification-20261107 a97b4f69bf1a71a9d3e19a04244f1bae68999ced archive/docs/o03-tls-work-verification-20261107
tag+delete docs/ov00-baseline-20261104 cd521a3517bae7e4d0d500afeb401a53670e883e archive/docs/ov00-baseline-20261104
tag+delete docs/pgp04-freeze-audit-20261020 fdd7cc7c0247849dded23d4de3b3cfed12eb1e87 archive/docs/pgp04-freeze-audit-20261020
tag+delete docs/pgp05-context-created-attestation-20261022 ea29bfbc71ead5c060ce6533a60e103543131c19 archive/docs/pgp05-context-created-attestation-20261022
tag+delete docs/w0-o03-branch-protection-age-setup-20261013 0d493bbdffd869e2af9ae5560b7a1fe96b9cff72 archive/docs/w0-o03-branch-protection-age-setup-20261013
tag+delete feat/gh05-synthetic-age-20261019 4e800a26562a4a04ae8428d95146cb451330b1bc archive/feat/gh05-synthetic-age-20261019
tag+delete feat/pgp05-readonly-live-binding-preflight-20261021 028ee716f7ed496944710f9058cae8f6066b10de archive/feat/pgp05-readonly-live-binding-preflight-20261021
tag+delete feat/pgp05-readonly-ssh-metadata-check-20261021 8c4b445ea5dced969f63b0f30e0e371342f64680 archive/feat/pgp05-readonly-ssh-metadata-check-20261021
tag+delete test/orgavela-age-release-o03 eba067913eb0290b2a95e40029f77e3b803ed924 archive/test/orgavela-age-release-o03
tag+delete test/orgavela-app-auth-readonly-20261105 c54e5db71c9195c6a90219f42b16663a40b85df1 archive/test/orgavela-app-auth-readonly-20261105
tag+delete test/orgavela-github-release-o03 a03b0e079ad0f8bd782574abd5b0ed581bf3c12a archive/test/orgavela-github-release-o03
delete ci/gh06-age-release-synthetic-isolated-20261020 3823e84efc9a420cf8ec16b1b0c17207d1e6504b -
delete ci/gh06-context-smoke-isolated-20261020 810954e5d1d5c71dc1e47dbdef137f903633abce -
delete ci/o03-exact-integrated-evidence a0ecafc750f2c1993595cefcf66b3abf0bf37858 -
delete docs/o03-authorized-database-tls-exception bd622f9fa9e926d7af866676af1a0224cb9d92c0 -
delete docs/o03-backup-acceptance-result de5b1f654d0a6909da02414c33471f39f5d20011 -
delete docs/o03-final-backup-acceptance 224a4c86d7d914c9ff140db145e88e7358ba3fac -
delete docs/o03-final-exception-evidence 6ab69a4227afc9fd7b7b21299bd84cbe988e3319 -
delete docs/o03-live-probe-evidence-20261107 fe087d7b40a92c65b0a69e48a1c8185339b41d22 -
delete docs/o03-o04-evidence-refresh-20261105 cfa6db53bac3feb230c290f78bfeabf34ddba211 -
delete docs/o09-pr45-merge-evidence-20261105 e24d4e002e3c8a71a2be55ad95e34076c76950a1 -
delete feat/gh06-synthetic-age-release-20261020 42f5a811bb52533a65344557b55925bc4729c0d1 -
delete feat/o03-authorized-unverified-db-tls 3ee6961a3d7e0e561043fe17361794418202aa74 -
delete feat/o03-bounded-capture-restore-20261106 ddf3b16545f0e55f3139e0a0fd852f6a7b118aa0 -
delete feat/o03-compatible-dump-client 405425366414e529dfbc38e18cda27913c29e9bf -
delete feat/o03-pgpony-openpgp-migration-20261020 7fc5af57b19f5313f2b630379b9ed210ee1f405b -
delete feat/o03-real-backup-acceptance-20261107 ce567c8ccd9f9b5746ed9bc1ca316b6bf157f87f -
delete feat/o08-scheduled-readonly-cron-monitor-20261105 7183d922e3b21be556dfa13f75d775e966ba8e53 -
delete feat/pgp05-dreamloud-collector-port-20261023 4955568462c016532d0fa4671f88e92b82c5e475 -
delete feat/pgp05-offline-ciphertext-gate-20261021 c991fde47da41f23e003172e89f40d0f9544a86e -
delete feat/pgp05-source-consistency-model-20261021 aeae4026de526415a03a398dcbbf3039e97862fe -
delete feat/pgp05-synthetic-archive-restore-guard-20261021 5ace1b7139c3539543c16c5550ecd7a78d604e25 -
delete feat/pgp05-synthetic-snapshot-preflight-20261021 a06189073b3e8511344e28b338af88e27f5be46b -
delete fix/o03-explicit-system-ca 02474cdff933fc21d011e56ed73c47f0434e4895 -
delete fix/o03-orgavela-synthetic-restore-20261104 37af60209a279f7e80e2b96d427fb09d8fa00a8a -
delete fix/o03-peer-binding-capability 003a77cb8be8495f8cad310787b900f700b4243a -
delete fix/o03-portable-ustar-metadata a4ccadc7a8b6ebcc732503bf88329a960fdb5080 -
delete fix/o03-provider-ca-ownership 5c48e23be1cb7af108186e19099967aa88fd4309 -
delete fix/o03-registration-abort d2fbe89d8584620a84fc7357969d51f007319c3a -
delete fix/o03-safe-tls-diagnosis 2d93a3f148453ab4bc4ea6b00e7be92e195edc05 -
delete fix/o03-tls-bridge-backpressure c5fd00c387da109724753ea88c16f3ae6401503b -
delete fix/o03-tls-peer-diagnostics 5fd0138c6c88708160bcb3d2b93348bcd5ad5b30 -
delete fix/o04-orgavela-readonly-cron-audit-20261104 6b20318ee9e7b8487401573026e34013efadeb80 -
delete fix/o04-wp-cron-auto-health-20261105 a194edb4d89e50a2fb6bb459f8ff53f23f68a2fa -
delete fix/o08-manual-strict-monitor-input-20261105 b25206be73a47bcb9a410d2331559343672b9dc3 -
delete fix/o09-circleci-bootstrap-20261105 8c95f97c17b2953282166bafbad433caa5ceff2c -
delete fix/pgp05-backup-repo-pin-20261104 5ebe9e498c80bbadc137accfcb726af2875d5c71 -
delete integration/o03-reviewed-engine-main-20261107 a75fc7bca225a64849fa0b130da1de54dc214c26 -
delete integration/o09-m0-m1-foundation-20261105 f840ded3522523f68150bf90495cee6f1c635ea3 -
delete integration/o09-m2-identity-20261105 60f6fe1ef2e313abd9777677f6a50e2f37d09ee1 -
delete ops/o00-o12-evidence-and-dispatch-cleanup-20261105 9804613091da44bf286d46a4f4d146e85297902e -
delete ops/o01-o04-one-time-metadata-audits-20261105 cf77a3a3354b9cdbd9ec085e74091e20bddf0d90 -
delete ops/o03-retry-readonly-backup-preflight-20261105 317ca159ffc1cf9f6d3fe7e3dfc699b63a488db2 -
delete ops/o04-audit-evidence-and-cleanup-20261105 7e171d7897e5843c217f70f6b8da072278ac52ab -
delete ops/o04-readonly-cron-one-shot-20261105 943d6039db4bd1a7cf652339f2fe2164ba000559 -
delete policy/ionos-only-20261206 93a6991b048b619159b61c7872507a32395ab919 -
delete security/pgp04-synthetic-release-20261020 62c9524f09d9f0ad0e4eea0648cb1be14b051f0f -
delete security/pgp04-synthetic-release-v2-20261020 bead6a3386958bfc3f1bbc4c13b925506777ef5e -
delete security/pgp04-synthetic-release-v3-20261021 3c9f0bb8bd85fb97e09b84c870fb42fdf491a8de -
delete test/o08-dual-ci-monitor-verification-20261105 bab15bb4bcbb7758e76036151de5e90f36b6f357 -
PLAN

echo "Ergebnis: $done_count ausgefuehrt, $skip_count uebersprungen, $fail_count fehlgeschlagen (Modus: $MODE)"
[[ "$fail_count" -eq 0 ]]
