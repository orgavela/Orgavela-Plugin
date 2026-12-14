# Pull-Request-Inventar orgavela/Orgavela-Plugin

Erzeugt 2026-12-14 13:47 UTC aus `GET /pulls?state=all&per_page=100` (Seite 1: 71 Einträge, Seite 2: leer) sowie `GET /pulls/<n>` für alle offenen PRs.

**Korrektur zur Aufgabenstellung:** Die Nummern 1–82 verteilen sich auf **71 Pull Requests und 11 Issues** (#7–#10, #12–#16, #27, #34). Es gibt keine 82 PRs.

## Zählung

- Zustand: offen 25, gemergt 42, ungemergt geschlossen 4.

| Kategorie | offen | gemergt | ungemergt geschlossen | Summe |
|---|---|---|---|---|
| backup-o03 | 8 | 27 | 1 | 36 |
| produkt-stack | 13 | 0 | 3 | 16 |
| ops | 1 | 10 | 0 | 11 |
| docs | 3 | 2 | 0 | 5 |
| integration | 0 | 2 | 0 | 2 |
| sonstiges | 0 | 1 | 0 | 1 |

- Offene PRs: 25, davon Draft: 20; Basis `main`: 8, Basis anderer Branch (gestapelt): 17.
- mergeable_state der offenen PRs: unstable 10, dirty 7, clean 6, blocked 2.
- Gemergte PRs nach Basis: main 33, anderer Branch 9.
- Autor aller 71 PRs: janjrre. Labels, Assignees, Milestones: bei keinem PR gesetzt. Stichprobe Reviews (#45, #60, #61, #66, #80, #82): keine Freigabe (APPROVED), nur Kommentare des Autors oder nichts.
- PR-Beschreibungen mit dem alten Repository-Namen `janjrre/Projekt-Wordpress-Plugin`: 22 (#1–#6, #17–#23, #28–#33, #45, #46, #48).
- Alle 70 verschiedenen Head-Branches der 71 PRs existieren noch (kein Branch wurde je gelöscht).

## Alle PRs

| # | Titel | Head → Basis | Zustand | Draft | erstellt | geschlossen | Kategorie | mergeable_state (nur offen) | CI am Head (nur offen) | Hinweis |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | UOP Core: Milestone 0 und 1 mit vollständigem 28-Tabellen-Schema | `feat/m0-m1-foundation-persistence` → `main` | open | nein | 2026-09-21 | – | produkt-stack | dirty | Actions: failure 1; success 23 | Durch #60 überholt (M0/M1 neu integriert); Historie ohne gemeinsamen Vorfahren mit main. |
| 2 | UOP Core M2: Identity, Authorization, Audit und Transactional Outbox | `feat/m2-identity-authorization` → `feat/m0-m1-foundation-persistence` | closed-unmerged | ja | 2026-10-08 | 2026-11-07 | produkt-stack | – | – | Ungemergt geschlossen; Inhalt über #61 in main. |
| 3 | UOP Core M3: Profile Values, Conditions, Events und immutable Forms | `feat/m3-profiles-events-forms` → `feat/m2-identity-authorization` | open | ja | 2026-10-08 | – | produkt-stack | clean | Actions: cancelled 1; success 23 | Basis-PR #2 ist geschlossen; neuere M3-Fassung in #62. |
| 4 | UOP Core M4: Registrations, Capacity, Waitlists – implementation complete | `feat/m4-registration-capacity` → `feat/m3-profiles-events-forms` | closed-unmerged | nein | 2026-10-08 | 2026-11-07 | produkt-stack | – | – | Ungemergt geschlossen; M4 nur auf dem Stapel. |
| 5 | UOP Core M5: Consent, Privacy, Communications & Export — review ready | `feat/m5-consent-privacy-communications` → `feat/m4-registration-capacity` | closed-unmerged | nein | 2026-10-09 | 2026-11-07 | produkt-stack | – | – | Ungemergt geschlossen; M5 nur auf dem Stapel. |
| 6 | [Draft] UOP Core M6: REST, Admin & Member Portal | `feat/m6-admin-portal-rest` → `feat/m5-consent-privacy-communications` | open | ja | 2026-10-09 | – | produkt-stack | unstable | Actions: cancelled 7; skipped 1; success 19 | Basis-PR #5 ist geschlossen. |
| 11 | P4-01: Eventbezogene Altersatteste V2, Fail-closed Eligibility und Admin/REST-Härtung | `feat/p4-age-evidence` → `feat/m6-admin-portal-rest` | open | ja | 2026-10-11 | – | produkt-stack | unstable | Actions: cancelled 15; success 18 | P4-01 (Issue #7). |
| 17 | W0/O03: CircleCI Free für OrgaVela zunächst geheimnisfrei testen | `ci/circleci-free-pilot-o03` → `main` | open | ja | 2026-10-13 | – | backup-o03 | dirty | Actions: keine Check-Runs; Status: ci/circleci: offline-connection-smoke=success | Beendete Backup-Pipeline (CircleCI-Pilot W0/O03). |
| 18 | docs(o03): GitHub main protection verified; offline age recovery setup | `docs/w0-o03-branch-protection-age-setup-20261013` → `main` | merged | ja | 2026-10-13 | 2026-11-07 | backup-o03 | – | – | Als merged geführt, Head 0d493bb aber nicht von main erreichbar (siehe branches.md). |
| 19 | test(o03): PC-free synthetic GitHub Releases E2E with ephemeral CI encryption | `test/orgavela-github-release-o03` → `ci/circleci-free-pilot-o03` | open | ja | 2026-10-14 | – | backup-o03 | clean | Actions: keine Check-Runs; Status: ci/circleci: synthetic-github-release-e2e=success | Beendete Backup-Pipeline. |
| 20 | feat(o03): Dreamloud-style two-job synthetic age backup parity (default off) | `feat/gh05-synthetic-age-20261019` → `docs/w0-o03-branch-protection-age-setup-20261013` | open | ja | 2026-10-19 | – | backup-o03 | clean | Actions: keine Check-Runs | Beendete Backup-Pipeline. |
| 21 | feat(o03): GH-06 synthetic native age immutable GitHub Release transport (default off) | `feat/gh06-synthetic-age-release-20261020` → `feat/gh05-synthetic-age-20261019` | open | ja | 2026-10-20 | – | backup-o03 | clean | Actions: keine Check-Runs | Beendete Backup-Pipeline; Head vollständig in main. |
| 22 | [SUPERSEDED by #23] ci(o03): avoid broad GH06 context smoke PR | `feat/gh06-synthetic-age-release-20261020` → `test/orgavela-age-release-o03` | closed-unmerged | nein | 2026-10-20 | 2026-10-20 | backup-o03 | – | – | Titel: SUPERSEDED by #23. |
| 23 | ci(o03): isolated empty-context smoke for protected GH06 test branch | `ci/gh06-context-smoke-isolated-20261020` → `test/orgavela-age-release-o03` | merged | nein | 2026-10-20 | 2026-10-20 | backup-o03 | – | – | In Testbranch gemergt, nicht in main. |
| 24 | ci(o03): guarded synthetic age immutable GitHub Release E2E – manual approval | `ci/gh06-age-release-synthetic-isolated-20261020` → `test/orgavela-age-release-o03` | merged | nein | 2026-10-20 | 2026-10-20 | backup-o03 | – | – | In Testbranch gemergt, nicht in main. |
| 25 | docs/test(o03): PGPony OpenPGP migration after Dreamloud parity audit | `feat/o03-pgpony-openpgp-migration-20261020` → `feat/gh06-synthetic-age-release-20261020` | open | ja | 2026-10-20 | – | backup-o03 | clean | Actions: keine Check-Runs | Beendete Backup-Pipeline; Head vollständig in main. |
| 26 | fix(PGP04): V3 synthetic-only release writer after missing gh package | `security/pgp04-synthetic-release-v3-20261021` → `security/pgp04-synthetic-release-v2-20261020` | open | ja | 2026-10-21 | – | backup-o03 | blocked | Actions: keine Check-Runs; Status: ci/circleci: pgp04-synthetic-source=success, ci/circleci: pgp04-synthetic-release-manual/pgp04-owner-approval=success, ci/circleci: pgp04-context-sha-token-smoke=success, ci/circleci: pgp04-synthetic-release-writer=success | Beendete Backup-Pipeline; Head vollständig in main; Basis gesperrt. |
| 28 | feat(PGP-05): offline synthetic-only ciphertext asset validation gate | `feat/pgp05-offline-ciphertext-gate-20261021` → `security/pgp04-synthetic-release-v3-20261021` | open | nein | 2026-10-21 | – | backup-o03 | blocked | Actions: success 1 | Beendete Backup-Pipeline; Head vollständig in main; Basis gesperrt; kein Draft. |
| 29 | feat(PGP-05): synthetic snapshot consistency preflight and OpenPGP-only handoff | `feat/pgp05-synthetic-snapshot-preflight-20261021` → `feat/pgp05-offline-ciphertext-gate-20261021` | merged | nein | 2026-10-21 | 2026-11-07 | backup-o03 | – | – |  |
| 30 | feat(PGP-05): synthetic source-consistency simulation and real-capture security design | `feat/pgp05-source-consistency-model-20261021` → `feat/pgp05-synthetic-snapshot-preflight-20261021` | merged | nein | 2026-10-21 | 2026-11-07 | backup-o03 | – | – |  |
| 31 | feat(PGP-05): reject unsafe decrypted synthetic backup archives (offline only) | `feat/pgp05-synthetic-archive-restore-guard-20261021` → `feat/pgp05-source-consistency-model-20261021` | merged | nein | 2026-10-21 | 2026-11-07 | backup-o03 | – | – |  |
| 32 | PGP05: reuse Dreamloud direct SSH metadata transport | `feat/pgp05-readonly-ssh-metadata-check-20261021` → `main` | open | ja | 2026-10-21 | – | backup-o03 | dirty | Actions: keine Check-Runs; Status: ci/circleci: pgp05-offline-security=success, ci/circleci: pgp05-metadata-one-shot/approve-pgp05-metadata=success, ci/circleci: pgp05-reviewed-ssh-metadata=success | Beendete Backup-Pipeline. |
| 33 | PGP-05: Dreamloud-Collector und verschlüsselten Writer offline für OrgaVela portieren | `feat/pgp05-dreamloud-collector-port-20261023` → `feat/pgp05-synthetic-archive-restore-guard-20261021` | merged | nein | 2026-10-23 | 2026-11-07 | backup-o03 | – | – |  |
| 35 | docs(OV-00/W0): Live-Baseline und kostenlose Betreiber-Dauerfreigaben | `docs/ov00-baseline-20261104` → `main` | open | nein | 2026-11-04 | – | docs | dirty | Actions: keine Check-Runs | Enthält AGENTS.md-Korrektur des Repository-Namens. |
| 36 | fix(PGP-05): pin writer to migrated OrgaVela backup repository | `fix/pgp05-backup-repo-pin-20261104` → `feat/pgp05-dreamloud-collector-port-20261023` | merged | nein | 2026-11-04 | 2026-11-07 | backup-o03 | – | – |  |
| 37 | P4-02: ADR 314 und unabhängige Consent-Entscheidungsprüfung (isolierter Prototyp) | `feat/p4-02-independent-consent-gate-20261104` → `feat/p4-age-evidence` | open | ja | 2026-11-04 | – | produkt-stack | clean | Actions: success 19 | P4-02 (Issue #8). |
| 38 | fix(P4-03): unabhängige Guardian-Prüfung auch gegenüber betroffener Person absichern | `fix/p4-03-reviewer-subject-separation-20261104` → `feat/p4-age-evidence` | open | ja | 2026-11-04 | – | produkt-stack | unstable | Actions: cancelled 8; success 17 | P4-03 (Issue #9). |
| 39 | fix(P4-03): Guardian-Claim-Rate-Limit gegen veraltete Cachewerte atomar absichern | `fix/p4-03-atomic-guardian-claim-quota-20261104` → `fix/p4-03-reviewer-subject-separation-20261104` | open | ja | 2026-11-04 | – | produkt-stack | unstable | Actions: cancelled 7; success 18; Status: CircleCI Pipeline=error | P4-03. |
| 40 | P4-03: Mehrfachvertretung unabhängig absichern und Guardian-Prüfroutine dokumentieren | `test/p4-03-multiple-representatives-20261104` → `fix/p4-03-atomic-guardian-claim-quota-20261104` | open | ja | 2026-11-04 | – | produkt-stack | unstable | Actions: cancelled 7; success 17; Status: CircleCI Pipeline=error | P4-03. |
| 41 | P4-03/O04: Action-Scheduler-Ausführung der Guardian-Quota-Retention in CI nachweisen | `test/p4-03-scheduler-dispatch-20261104` → `test/p4-03-multiple-representatives-20261104` | open | ja | 2026-11-04 | – | produkt-stack | unstable | Actions: cancelled 8; success 16; Status: CircleCI Pipeline=error | P4-03/O04. |
| 42 | P4-03/O04: Scheduler-Ausfälle und Verspätungen datensparsam im Control Center anzeigen | `feat/p4-03-scheduler-health-20261104` → `test/p4-03-scheduler-dispatch-20261104` | open | ja | 2026-11-04 | – | produkt-stack | unstable | Actions: cancelled 8; success 17; Status: CircleCI Pipeline=error | P4-03/O04. |
| 43 | O04: unabhängigen, auf Guardian beschränkten WP-CLI-Cron-Lauf nachweisen | `test/o04-cli-cron-dispatch-20261104` → `feat/p4-03-scheduler-health-20261104` | open | ja | 2026-11-04 | – | produkt-stack | unstable | Actions: cancelled 8; success 16; Status: CircleCI Pipeline=error | O04, auf Produktcode gestapelt. |
| 44 | O04: echte OrgaVela-IONOS-Baseline und unabhängigen HTTP-WP-Cron in CI nachweisen | `test/o04-ionos-http-cron-20261104` → `test/o04-cli-cron-dispatch-20261104` | open | ja | 2026-11-04 | – | produkt-stack | unstable | Actions: success 16; Status: CircleCI Pipeline=error | O04, auf Produktcode gestapelt. |
| 45 | O04/W0: OrgaVela-SSH-Read-only-Audit nach Organisationsumzug reparieren und Cron-Inventur absichern | `fix/o04-orgavela-readonly-cron-audit-20261104` → `main` | merged | nein | 2026-11-04 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 46 | W0/O03: synthetische OrgaVela-Restore-Probe nach GitHub-Organisationsumzug wieder ausführbar machen | `fix/o03-orgavela-synthetic-restore-20261104` → `main` | merged | nein | 2026-11-04 | 2026-11-05 | backup-o03 | – | – | Squash-Merge. |
| 47 | O09: OrgaVela-GitHub-App lesend verifizieren und Branch-/CircleCI-Diagnose automatisieren | `test/orgavela-app-auth-readonly-20261105` → `main` | open | ja | 2026-11-05 | – | ops | dirty | Actions: success 1; Status: CircleCI Pipeline=error | GitHub-App-Diagnose. |
| 48 | O09: CircleCI-Konfiguration im Hauptzweig bootstrappen (ohne Live-Zugriff) | `fix/o09-circleci-bootstrap-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 49 | docs(o09): PR #45 Merge und erfolgreichen CircleCI-main-Lauf protokollieren | `docs/o09-pr45-merge-evidence-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | docs | – | – | Squash-Merge. |
| 50 | O04: einmaligen lesenden IONOS-Cron-Audit über vorhandenen GitHub-App-Token auslösen | `ops/o04-readonly-cron-one-shot-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 51 | O04: IONOS-Cron-Lesetest dokumentieren und Einmal-Dispatch sicher entfernen | `ops/o04-audit-evidence-and-cleanup-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 52 | W0: echte Cron-Lesemessung, O03-Main-Restore und aktuelle Backup-Hürden synchronisieren | `docs/o03-o04-evidence-refresh-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | docs | – | – | Squash-Merge. |
| 53 | O08: tägliche rein lesende OrgaVela-Scheduler-Prüfung und Fail-closed-Monitoring | `feat/o08-scheduled-readonly-cron-monitor-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 54 | O08: optional strengen Cron-Status bei echtem lesendem Workflow-Dispatch prüfen | `fix/o08-manual-strict-monitor-input-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 55 | W0: einmalig Schema, Backup-Preflight und strengen Cron-Audit auf IONOS lesen | `ops/o01-o04-one-time-metadata-audits-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 56 | O03: ausgefallene lesende Backup-Vorprüfung einzeln wiederholen | `ops/o03-retry-readonly-backup-preflight-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | backup-o03 | – | – | Squash-Merge. |
| 57 | W0–W7: O01–O12 echte Betriebsbelege, NO-GO-Integritätsgate und Dispatcher-Rückbau | `ops/o00-o12-evidence-and-dispatch-cleanup-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 58 | O04/O08: aktivierten WordPress-Cron überwachen und versehentliches Abschalten erkennen | `fix/o04-wp-cron-auto-health-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 59 | O08: gemeinsamen Cron-Negativtest mit 18 Fail-closed-Fällen in GitHub und CircleCI integrieren | `test/o08-dual-ci-monitor-verification-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | ops | – | – | Squash-Merge. |
| 60 | O09: UOP M0/M1 Foundation sicher auf aktuellen OrgaVela-main integrieren | `integration/o09-m0-m1-foundation-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | integration | – | – | Squash-Merge. |
| 61 | O09: M2 Identity, Policy und Outbox auf aktueller Foundation integrieren | `integration/o09-m2-identity-20261105` → `main` | merged | nein | 2026-11-05 | 2026-11-05 | integration | – | – | Squash-Merge. |
| 62 | O09 M3: Profile, Events und Formular-Builder auf M2 integrieren (Review) | `integration/o09-m3-forms-events-20261105` → `main` | open | ja | 2026-11-05 | – | produkt-stack | dirty | Actions: success 8; Status: ci/circleci: source-integrity=success | M3-Neuintegration auf main-Historie. |
| 63 | V1-Masterplan 2.12: Zuständigkeiten je Arbeitspaket | `docs/v1-masterplan-zustaendigkeiten` → `main` | open | nein | 2026-11-06 | – | docs | dirty | Actions: success 9; Status: ci/circleci: source-integrity=success | Masterplan 2.12. |
| 64 | O03: begrenzter SSH-Capture und private WordPress-Recovery | `feat/o03-bounded-capture-restore-20261106` → `fix/pgp05-backup-repo-pin-20261104` | merged | nein | 2026-11-06 | 2026-11-07 | backup-o03 | – | – |  |
| 65 | O03: isolierte Abbruchprobe und Eskalation bei überlebenden Prozessen | `fix/o03-registration-abort` → `feat/o03-bounded-capture-restore-20261106` | merged | nein | 2026-11-06 | 2026-11-07 | backup-o03 | – | – |  |
| 66 | O03: geprüfte Abort-Engine regulär in main integrieren | `integration/o03-reviewed-engine-main-20261107` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – | 423 Commits; bringt die O03-Engine (Root 6f885c5) nach main. |
| 67 | O03: echte IONOS-Recovery- und Abbruchbelege dokumentieren | `docs/o03-live-probe-evidence-20261107` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 68 | O03: TLS-Dump und Restore exakt des veröffentlichten Snapshots vorbereiten | `feat/o03-real-backup-acceptance-20261107` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 69 | O03: Truth-Gate auf jeder relevanten Engine-SHA prüfen | `ci/o03-exact-integrated-evidence` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 70 | O03: echte TLS-Sperre ohne private Fehlermeldungen eingrenzen | `fix/o03-safe-tls-diagnosis` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 71 | O03: expliziten System-CA-Speicher für TLS-Probe und Dump verwenden | `fix/o03-explicit-system-ca` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 72 | O03: geschützten Systemtruststore ohne feste UID-0-Annahme prüfen | `fix/o03-provider-ca-ownership` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 73 | O03: integrierte Pipeline und verbleibende IONOS-TLS-Sperre belegen | `docs/o03-backup-acceptance-result` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 74 | O03: freigegebene Datenbank-TLS-Ausnahme mit ehrlichen Backupnachweisen | `feat/o03-authorized-unverified-db-tls` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 75 | O03: classify TLS peer acquisition failure without private diagnostics | `fix/o03-tls-peer-diagnostics` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 76 | O03: distinguish unsupported dump TLS binding from invalid peer value | `fix/o03-peer-binding-capability` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 77 | O03: record integrated TLS exception and confirmed IONOS dump client blocker | `docs/o03-final-exception-evidence` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 78 | O03: require backend TLS using pinned existing MariaDB 10.11.19 clients | `feat/o03-compatible-dump-client` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 79 | O03: prevent TLS proxy deadlock on full dump output pipes | `fix/o03-tls-bridge-backpressure` → `main` | merged | nein | 2026-11-07 | 2026-11-07 | backup-o03 | – | – |  |
| 80 | O03: portable USTAR metadata and scoped authenticated identity reads | `fix/o03-portable-ustar-metadata` → `main` | merged | nein | 2026-11-08 | 2026-11-08 | backup-o03 | – | – |  |
| 81 | O03: Betreiberentscheid IONOS-only und Ablösung eigener Backup-Pipeline | `policy/ionos-only-20261206` → `main` | open | nein | 2026-12-06 | – | docs | unstable | Actions: failure 1; skipped 1; success 7; Status: ci/circleci: source-integrity=success | Betreiberentscheid 06.12.2026 – noch nicht in main. |
| 82 | E0-03: cross-spawn-CI-Fix und Evaluationsplan bis 1.0.0 | `claude/dreamy-goodall-tybmph` → `main` | merged | nein | 2026-12-14 | 2026-12-14 | sonstiges | – | – | Sitzungs-PR (CI-Fix + Evaluationsplan). |

## Offene PRs, die überholt sind oder zur beendeten Backup-Pipeline gehören

| # | Grund (geprüft) |
|---|---|
| #1 | Überholt: M0/M1 wurde über #60 in main integriert; in src/, tests/, schema/ und uop-core.php weicht der Branch vom #60-Squash nur in 1 Datei ab; keine gemeinsame Historie mit main. |
| #3 | Teilweise überholt: Basis-PR #2 geschlossen, M3 liegt in neuerer Fassung in #62 vor. |
| #17 | Backup O03: CircleCI-Free-Pilot; dirty. |
| #19 | Backup O03: synthetischer GitHub-Release-Test; gestapelt auf #17. |
| #20 | Backup O03: GH-05 synthetisches age-Backup; gestapelt auf #18-Branch. |
| #21 | Backup O03: GH-06; Head (42f5a81) vollständig in main enthalten. |
| #25 | Backup O03: PGPony/OpenPGP-Migration; Head (7fc5af5) vollständig in main enthalten. |
| #26 | Backup O03: PGP04 V3; Head (3c9f0bb) vollständig in main enthalten; Basis-Branch gesperrt. |
| #28 | Backup O03: PGP-05 Asset-Gate; Head (c991fde) vollständig in main enthalten; Basis-Branch gesperrt. |
| #32 | Backup O03: PGP05 SSH-Metadatentransport; dirty. |

Nicht in diese Liste gehört #81: Er dokumentiert die Beendigung der Pipeline und ist die einzige Stelle, an der die Plan-/Statusdateien den Entscheid vom 06.12.2026 enthalten.
