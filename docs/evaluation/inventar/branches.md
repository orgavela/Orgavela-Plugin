# Branch-Inventar orgavela/Orgavela-Plugin

Erzeugt 2026-12-14 13:47 UTC aus dem lokalen Checkout (`git for-each-ref refs/remotes/origin`) und der REST-API (`/branches`, `/pulls?state=all`). Vergleichsbasis: `origin/main` = 8631d5e. Nur gelesen, nichts verändert.

**Lesehilfe**

- *hinter / vor main*: Commits, die nur main bzw. nur der Branch hat (`git rev-list --left-right --count origin/main...Branch`). „ohne gemeinsame Historie“ = `git merge-base` findet keinen gemeinsamen Vorfahren.
- *in main (git)*: `git branch -r --merged origin/main`. Squash-Merges erscheinen dort als „nein“; bei den 16 Squash-PRs #45, #46, #48–#61 wurde geprüft, dass der Baum der Branch-Spitze mit dem Baum des Squash-Commits auf main identisch ist.
- *Schutz*: Feld `protected` der Branch-API; „gesperrt“ = `lock_branch.enabled` in `/branches/<b>/protection`.
- *Disposition* ist ein Vorschlag aus den geprüften Fakten, keine ausgeführte Aktion.

## Zählung

- Remote-Branches gesamt: **86** (Branch-Liste der API und lokale Remote-Refs stimmen in Namen und Spitzen überein; einzige Abweichung ist der Sitzungsbranch, der während der Inventur weiterlief).
- Nach Kategorie: backup-o03 47, produkt-stack 17, ops 13, docs 5, sonstiges 2, integration 2.
- Nach Disposition: löschen (gemergt) 48, nach Neuaufsetzen löschen 15, archivieren (Tag) 13, klären 6, behalten 4.
- Von git als gemergt gemeldet: 31 (einschließlich main selbst) → 30 Branches außer main.
- Ohne gemeinsame Historie mit main: 16 (15 Branches des alten Produkt-Stapels mit Root e740bbd „Initial commit“ vom 2026-09-21, dazu staging/uop-plugin-package).
- Branches ohne eigenen PR (nie Head eines PR): 15.
- Aktivitätslog der API (`/activity`): 86 Branch-Erstellungen, **0 Branch-Löschungen**, 2 Force-Pushes (beide github-actions[bot] auf staging/uop-plugin-package).

## Tabelle

| Branch | Tip | Tip-Datum | hinter / vor main | in main (git) | PR als Head | Basis für PR | Schutz | Kategorie | Disposition | Hinweis |
|---|---|---|---|---|---|---|---|---|---|---|
| `ci/circleci-free-pilot-o03` | c478b4c | 2026-10-13 | 376 / 3 | nein | #17 (open, Draft) | #19 (open) | – | backup-o03 | archivieren (Tag) | PR #17 offen (Draft, dirty); Basis des offenen PR #19. |
| `ci/gh06-age-release-synthetic-isolated-20261020` | 3823e84 | 2026-10-20 | 551 / 2 | nein | #24 (merged) | – | – | backup-o03 | löschen (gemergt) | #24 per Squash in test/orgavela-age-release-o03 gemergt (nicht main), Baum identisch mit eba0679. |
| `ci/gh06-context-smoke-isolated-20261020` | 810954e | 2026-10-20 | 551 / 1 | nein | #23 (merged) | – | – | backup-o03 | löschen (gemergt) | #23 per Squash in test/orgavela-age-release-o03 gemergt (nicht main), Baum identisch mit cb22a2b. |
| `ci/o03-exact-integrated-evidence` | a0ecafc | 2026-11-07 | 36 / 0 | ja | #69 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `ci/pgp05-stacked-offline-20261021` | 3f24c2c | 2026-10-21 | 316 / 1 | nein | – | – | – | backup-o03 | archivieren (Tag) | Kein PR; 1 Commit (.circleci/config.yml). |
| `circleci-project-setup` | 58afc68 | 2026-10-13 | 377 / 1 | nein | – | – | – | ops | klären | Kein PR. 1 Commit: CircleCI-Standardvorlage „say-hello“; durch .circleci/config.yml auf main überholt – Löschkandidat. |
| `claude/dreamy-goodall-tybmph` | 1d3fcfb | 2026-12-14 | 0 / 7 | nein | #82 (merged) | – | – | sonstiges | behalten | Aktiver Sitzungsbranch der laufenden Evaluation; PR #82 gemergt (damals Spitze 8631d5e = main). Wird parallel zu dieser Inventur weitergeschrieben: beim Erzeugen dieser Datei 7 Commits vor main (Spitze 1d3fcfb), nur docs/evaluation/** und scripts/evaluation/**. |
| `docs/m3-review-handoff-20261106` | 7041789 | 2026-11-07 | 320 / 63 | nein | – | – | – | produkt-stack | klären | Kein PR. Zweigt bei 65c0e74 von #62 ab (29 eigene Commits): M3-Editor-Fixes, scripts/testing/m3-ci-workbench.py, 5 neue Ops-Dokumente und 160 Worklog-Zeilen, die in main fehlen. |
| `docs/o03-authorized-database-tls-exception` | bd622f9 | 2026-11-07 | 23 / 0 | ja | – | – | – | backup-o03 | löschen (gemergt) | Kein PR; vollständig in main. |
| `docs/o03-backup-acceptance-result` | de5b1f6 | 2026-11-07 | 25 / 0 | ja | #73 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `docs/o03-dump-client-work-review` | d0bf48c | 2026-11-07 | 14 / 1 | nein | – | – | – | backup-o03 | archivieren (Tag) | Kein PR; 1 Commit (Worklog-Eintrag, 3 Zeilen fehlen in main). |
| `docs/o03-final-backup-acceptance` | 224a4c8 | 2026-11-07 | 30 / 0 | ja | – | – | – | backup-o03 | löschen (gemergt) | Kein PR; vollständig in main. |
| `docs/o03-final-exception-evidence` | 6ab69a4 | 2026-11-07 | 15 / 0 | ja | #77 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `docs/o03-ionos-abort-work-verification` | 5faf0d1 | 2026-11-07 | 40 / 1 | nein | – | – | – | backup-o03 | archivieren (Tag) | Kein PR; 1 Commit (Worklog-Eintrag, 3 Zeilen fehlen in main). |
| `docs/o03-live-probe-evidence-20261107` | fe087d7 | 2026-11-07 | 41 / 0 | ja | #67 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `docs/o03-o04-evidence-refresh-20261105` | cfa6db5 | 2026-11-05 | 330 / 5 | nein (Squash-Merge; Baum = Merge-Commit) | #52 (merged) | – | – | docs | löschen (gemergt) |  |
| `docs/o03-tls-work-verification-20261107` | a97b4f6 | 2026-11-07 | 24 / 1 | nein | – | – | – | backup-o03 | archivieren (Tag) | Kein PR; 1 Commit (Worklog-Eintrag, 3 Zeilen fehlen in main). |
| `docs/o09-pr45-merge-evidence-20261105` | e24d4e0 | 2026-11-05 | 334 / 1 | nein (Squash-Merge; Baum = Merge-Commit) | #49 (merged) | – | – | docs | löschen (gemergt) |  |
| `docs/ov00-baseline-20261104` | cd521a3 | 2026-11-04 | 336 / 11 | nein | #35 (open) | – | – | docs | klären | Enthält u. a. die AGENTS.md-Korrektur auf den neuen Repository-Namen (Commit cd521a3) – auf main fehlt sie; dirty. |
| `docs/pgp04-freeze-audit-20261020` | fdd7cc7 | 2026-10-21 | 337 / 85 | nein | – | – | – | backup-o03 | archivieren (Tag) | Kein PR; 85 Commits; 760 Worklog-Zeilen fehlen in main. |
| `docs/pgp05-context-created-attestation-20261022` | ea29bfb | 2026-10-23 | 336 / 47 | nein | – | – | – | backup-o03 | archivieren (Tag) | Kein PR; 47 Commits. |
| `docs/v1-masterplan-zustaendigkeiten` | 3fae9a8 | 2026-11-06 | 320 / 3 | nein | #63 (open) | – | – | docs | klären | Masterplan 2.12 (Zuständigkeiten); dirty. |
| `docs/w0-o03-branch-protection-age-setup-20261013` | 0d493bb | 2026-10-19 | 336 / 103 | nein | #18 (merged) | #20 (open) | – | backup-o03 | archivieren (Tag) | PR #18 laut API „merged“ (merge_commit_sha = Head 0d493bb), aber 103 Commits sind von main aus nicht erreichbar; 261 Worklog-Zeilen fehlen in main. Basis des offenen PR #20. |
| `feat/gh05-synthetic-age-20261019` | 4e800a2 | 2026-10-20 | 336 / 135 | nein | #20 (open, Draft) | #21 (open) | – | backup-o03 | archivieren (Tag) | 135 Commits nicht in main; 318 Worklog-Zeilen fehlen in main. Basis des offenen PR #21. |
| `feat/gh06-synthetic-age-release-20261020` | 42f5a81 | 2026-10-20 | 460 / 0 | ja | #21 (open, Draft), #22 (closed-unmerged) | #25 (open) | – | backup-o03 | löschen (gemergt) | Vollständig in main, aber PR #21 noch offen und Basis des offenen PR #25 – PRs zuerst schließen. |
| `feat/m0-m1-foundation-persistence` | 115b827 | 2026-09-22 | 555 / 14 (ohne gemeinsame Historie) | nein | #1 (open) | #2 (closed-unmerged) | – | produkt-stack | nach Neuaufsetzen löschen | Wurzel des alten Stapels (Root e740bbd, keine gemeinsame Historie mit main). Inhalt über #60 neu in main; Diff zum #60-Squash in src/, tests/, schema/, uop-core.php: 1 Datei (+20 Zeilen Test). |
| `feat/m2-identity-authorization` | 32ea108 | 2026-10-08 | 555 / 30 (ohne gemeinsame Historie) | nein | #2 (closed-unmerged) | #3 (open) | – | produkt-stack | nach Neuaufsetzen löschen | PR #2 ungemergt geschlossen; Inhalt über #61 in main (4 von 66 Dateien in src/tests/schema weichen ab). Basis des offenen PR #3. |
| `feat/m3-profiles-events-forms` | e70597e | 2026-10-08 | 555 / 67 (ohne gemeinsame Historie) | nein | #3 (open, Draft) | #4 (closed-unmerged) | – | produkt-stack | nach Neuaufsetzen löschen | Alter M3-Stand; neuere M3-Variante in #62 (15 Dateien, +1017/−138 Unterschied in src/assets/tests). |
| `feat/m4-registration-capacity` | 59ec511 | 2026-10-09 | 555 / 140 (ohne gemeinsame Historie) | nein | #4 (closed-unmerged) | #5 (closed-unmerged) | – | produkt-stack | nach Neuaufsetzen löschen | PR #4 ungemergt geschlossen; M4-Code existiert nur auf dem Stapel. |
| `feat/m5-consent-privacy-communications` | ea8d377 | 2026-10-09 | 555 / 255 (ohne gemeinsame Historie) | nein | #5 (closed-unmerged) | #6 (open) | – | produkt-stack | nach Neuaufsetzen löschen | PR #5 ungemergt geschlossen; M5-Code existiert nur auf dem Stapel. Basis des offenen PR #6. |
| `feat/m6-admin-portal-rest` | 027af05 | 2026-10-12 | 555 / 509 (ohne gemeinsame Historie) | nein | #6 (open, Draft) | #11 (open) | – | produkt-stack | nach Neuaufsetzen löschen | M6; enthält 4 Workflow-Dateien, die es auf main nicht gibt. |
| `feat/o03-authorized-unverified-db-tls` | 3ee6961 | 2026-11-07 | 22 / 0 | ja | #74 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `feat/o03-bounded-capture-restore-20261106` | ddf3b16 | 2026-11-07 | 288 / 0 | ja | #64 (merged) | #65 (merged) | – | backup-o03 | löschen (gemergt) |  |
| `feat/o03-compatible-dump-client` | 4054253 | 2026-11-07 | 12 / 0 | ja | #78 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `feat/o03-pgpony-openpgp-migration-20261020` | 7fc5af5 | 2026-10-20 | 371 / 0 | ja | #25 (open, Draft) | – | – | backup-o03 | löschen (gemergt) | Vollständig in main, PR #25 noch offen. |
| `feat/o03-real-backup-acceptance-20261107` | ce567c8 | 2026-11-07 | 38 / 0 | ja | #68 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `feat/o08-scheduled-readonly-cron-monitor-20261105` | 7183d92 | 2026-11-05 | 329 / 5 | nein (Squash-Merge; Baum = Merge-Commit) | #53 (merged) | – | – | ops | löschen (gemergt) |  |
| `feat/p4-02-independent-consent-gate-20261104` | 630a62c | 2026-11-04 | 555 / 603 (ohne gemeinsame Historie) | nein | #37 (open, Draft) | – | – | produkt-stack | nach Neuaufsetzen löschen | Stapelspitze A (P4-02, Seitenast von feat/p4-age-evidence). |
| `feat/p4-03-scheduler-health-20261104` | 3e466ad | 2026-11-04 | 555 / 639 (ohne gemeinsame Historie) | nein | #42 (open, Draft) | #43 (open) | – | produkt-stack | nach Neuaufsetzen löschen |  |
| `feat/p4-age-evidence` | a34f419 | 2026-10-12 | 555 / 590 (ohne gemeinsame Historie) | nein | #11 (open, Draft) | #37 (open), #38 (open) | – | produkt-stack | nach Neuaufsetzen löschen | P4-01; Quelle des ZIP auf staging/uop-plugin-package (4f2c4df). |
| `feat/pgp05-dreamloud-collector-port-20261023` | 4955568 | 2026-11-07 | 286 / 0 | ja | #33 (merged) | #36 (merged) | – | backup-o03 | löschen (gemergt) |  |
| `feat/pgp05-offline-ciphertext-gate-20261021` | c991fde | 2026-11-07 | 282 / 0 | ja | #28 (open) | #29 (merged) | – | backup-o03 | löschen (gemergt) | Vollständig in main, PR #28 noch offen (Basis gesperrt → blocked). |
| `feat/pgp05-readonly-live-binding-preflight-20261021` | 028ee71 | 2026-10-21 | 316 / 1 | nein | – | – | – | backup-o03 | archivieren (Tag) | Kein PR; 1 Commit (2 Skripte + Doku). |
| `feat/pgp05-readonly-ssh-metadata-check-20261021` | 8c4b445 | 2026-10-23 | 336 / 18 | nein | #32 (open, Draft) | – | – | backup-o03 | archivieren (Tag) | PR #32 offen (Draft, dirty); 18 Commits. |
| `feat/pgp05-source-consistency-model-20261021` | aeae402 | 2026-11-07 | 284 / 0 | ja | #30 (merged) | #31 (merged) | – | backup-o03 | löschen (gemergt) |  |
| `feat/pgp05-synthetic-archive-restore-guard-20261021` | 5ace1b7 | 2026-11-07 | 285 / 0 | ja | #31 (merged) | #33 (merged) | – | backup-o03 | löschen (gemergt) |  |
| `feat/pgp05-synthetic-snapshot-preflight-20261021` | a061890 | 2026-11-07 | 283 / 0 | ja | #29 (merged) | #30 (merged) | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-explicit-system-ca` | 02474cd | 2026-11-07 | 32 / 0 | ja | #71 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-orgavela-synthetic-restore-20261104` | 37af602 | 2026-11-05 | 331 / 8 | nein (Squash-Merge; Baum = Merge-Commit) | #46 (merged) | – | – | backup-o03 | löschen (gemergt) | Squash-Merge #46 (synthetische Restore-Probe). |
| `fix/o03-peer-binding-capability` | 003a77c | 2026-11-07 | 17 / 0 | ja | #76 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-portable-ustar-metadata` | a4ccadc | 2026-11-08 | 7 / 0 | ja | #80 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-provider-ca-ownership` | 5c48e23 | 2026-11-07 | 27 / 0 | ja | #72 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-registration-abort` | d2fbe89 | 2026-11-07 | 289 / 0 | ja | #65 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-safe-tls-diagnosis` | 2d93a3f | 2026-11-07 | 34 / 0 | ja | #70 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-tls-bridge-backpressure` | c5fd00c | 2026-11-07 | 10 / 0 | ja | #79 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o03-tls-peer-diagnostics` | 5fd0138 | 2026-11-07 | 19 / 0 | ja | #75 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `fix/o04-orgavela-readonly-cron-audit-20261104` | 6b20318 | 2026-11-05 | 335 / 20 | nein (Squash-Merge; Baum = Merge-Commit) | #45 (merged) | – | – | ops | löschen (gemergt) |  |
| `fix/o04-wp-cron-auto-health-20261105` | a194edb | 2026-11-05 | 324 / 10 | nein (Squash-Merge; Baum = Merge-Commit) | #58 (merged) | – | – | ops | löschen (gemergt) |  |
| `fix/o08-manual-strict-monitor-input-20261105` | b25206b | 2026-11-05 | 328 / 1 | nein (Squash-Merge; Baum = Merge-Commit) | #54 (merged) | – | – | ops | löschen (gemergt) |  |
| `fix/o09-circleci-bootstrap-20261105` | 8c95f97 | 2026-11-05 | 336 / 3 | nein (Squash-Merge; Baum = Merge-Commit) | #48 (merged) | – | – | ops | löschen (gemergt) |  |
| `fix/p4-03-atomic-guardian-claim-quota-20261104` | 17adc7b | 2026-11-04 | 555 / 622 (ohne gemeinsame Historie) | nein | #39 (open, Draft) | #40 (open) | – | produkt-stack | nach Neuaufsetzen löschen |  |
| `fix/p4-03-reviewer-subject-separation-20261104` | b67a1ea | 2026-11-04 | 555 / 593 (ohne gemeinsame Historie) | nein | #38 (open, Draft) | #39 (open) | – | produkt-stack | nach Neuaufsetzen löschen |  |
| `fix/pgp05-backup-repo-pin-20261104` | 5ebe9e4 | 2026-11-07 | 287 / 0 | ja | #36 (merged) | #64 (merged) | – | backup-o03 | löschen (gemergt) |  |
| `integration/o03-reviewed-engine-main-20261107` | a75fc7b | 2026-11-07 | 44 / 0 | ja | #66 (merged) | – | – | backup-o03 | löschen (gemergt) |  |
| `integration/o09-m0-m1-foundation-20261105` | f840ded | 2026-11-05 | 322 / 4 | nein (Squash-Merge; Baum = Merge-Commit) | #60 (merged) | – | – | integration | löschen (gemergt) | Squash-Merge #60 (2846109), Baum identisch. |
| `integration/o09-m2-identity-20261105` | 60f6fe1 | 2026-11-05 | 321 / 12 | nein (Squash-Merge; Baum = Merge-Commit) | #61 (merged) | – | – | integration | löschen (gemergt) | Squash-Merge #61 (d21976b), Baum identisch. |
| `integration/o09-m3-forms-events-20261105` | 4fb50cb | 2026-11-06 | 320 / 37 | nein | #62 (open, Draft) | – | – | produkt-stack | behalten | Aktuellster M3-Integrationsstand auf neuer main-Historie; mergeable_state dirty. |
| `main` | 8631d5e | 2026-12-14 | 0 / 0 | ja | – | 41 PRs | geschützt | sonstiges | behalten | Default-Branch; geschützt nur gegen Force-Push/Löschen (siehe settings.md). |
| `ops/o00-o12-evidence-and-dispatch-cleanup-20261105` | 9804613 | 2026-11-05 | 325 / 9 | nein (Squash-Merge; Baum = Merge-Commit) | #57 (merged) | – | – | ops | löschen (gemergt) |  |
| `ops/o01-o04-one-time-metadata-audits-20261105` | cf77a3a | 2026-11-05 | 327 / 1 | nein (Squash-Merge; Baum = Merge-Commit) | #55 (merged) | – | – | ops | löschen (gemergt) |  |
| `ops/o03-retry-readonly-backup-preflight-20261105` | 317ca15 | 2026-11-05 | 326 / 1 | nein (Squash-Merge; Baum = Merge-Commit) | #56 (merged) | – | – | backup-o03 | löschen (gemergt) | Squash-Merge #56; Einmal-Dispatcher für Backup-Preflight. |
| `ops/o04-audit-evidence-and-cleanup-20261105` | 7e171d7 | 2026-11-05 | 332 / 3 | nein (Squash-Merge; Baum = Merge-Commit) | #51 (merged) | – | – | ops | löschen (gemergt) |  |
| `ops/o04-readonly-cron-one-shot-20261105` | 943d603 | 2026-11-05 | 333 / 1 | nein (Squash-Merge; Baum = Merge-Commit) | #50 (merged) | – | – | ops | löschen (gemergt) |  |
| `policy/ionos-only-20261206` | c2e9219 | 2026-12-06 | 6 / 8 | nein | #81 (open) | – | – | docs | behalten | Betreiberentscheid 06.12.2026 in 7 Plan-/Statusdateien; auf main noch nicht enthalten. CI: Job quality rot (Stand 06.12.). |
| `security/pgp04-synthetic-release-20261020` | 62c9524 | 2026-10-20 | 337 / 0 | ja | – | – | geschützt + gesperrt (lock) | backup-o03 | löschen (gemergt) | Vollständig in main; Branch gesperrt (lock_branch, enforce_admins, Löschen verboten) – Schutz vorher aufheben. |
| `security/pgp04-synthetic-release-v2-20261020` | bead6a3 | 2026-10-20 | 330 / 0 | ja | – | #26 (open) | geschützt + gesperrt (lock) | backup-o03 | löschen (gemergt) | Vollständig in main; gesperrt; Basis des offenen PR #26. |
| `security/pgp04-synthetic-release-v3-20261021` | 3c9f0bb | 2026-10-21 | 327 / 0 | ja | #26 (open, Draft) | #28 (open) | geschützt + gesperrt (lock) | backup-o03 | löschen (gemergt) | Vollständig in main; gesperrt; Head des offenen PR #26 und Basis des offenen PR #28. |
| `staging/uop-plugin-package` | fd85ae2 | 2026-10-12 | 555 / 1 (ohne gemeinsame Historie) | nein | – | – | – | ops | klären | Kein PR. Verwaister Bot-Branch (eigene Root): uop-core.zip + package-provenance.txt für WordPress.com-Staging (Issue #12); 2 Force-Pushes durch github-actions[bot]. |
| `test/o04-cli-cron-dispatch-20261104` | 94e2ae4 | 2026-11-04 | 555 / 645 (ohne gemeinsame Historie) | nein | #43 (open, Draft) | #44 (open) | – | produkt-stack | nach Neuaufsetzen löschen | Thema O04 (Cron-Nachweis), auf Produktcode gestapelt. |
| `test/o04-ionos-http-cron-20261104` | da3538b | 2026-11-04 | 555 / 650 (ohne gemeinsame Historie) | nein | #44 (open, Draft) | – | – | produkt-stack | nach Neuaufsetzen löschen | Stapelspitze B: enthält die gesamte lineare Kette M0…M6, P4-01, P4-03, O04 (147 PHP-Dateien in src/, main: 50). Thema O04, aber auf Produktcode gestapelt. |
| `test/o08-dual-ci-monitor-verification-20261105` | bab15bb | 2026-11-05 | 323 / 5 | nein (Squash-Merge; Baum = Merge-Commit) | #59 (merged) | – | – | ops | löschen (gemergt) |  |
| `test/orgavela-age-release-o03` | eba0679 | 2026-10-20 | 551 / 2 | nein | – | #22 (closed-unmerged), #23 (merged), #24 (merged) | geschützt | backup-o03 | archivieren (Tag) | Geschützt (nicht gesperrt); enthält die Squash-Merges #23/#24; Basis des geschlossenen #22. |
| `test/orgavela-app-auth-readonly-20261105` | c54e5db | 2026-11-05 | 336 / 8 | nein | #47 (open, Draft) | – | – | ops | klären | Diagnose-Workflow für GitHub-App; Draft, dirty. |
| `test/orgavela-github-release-o03` | a03b0e0 | 2026-10-14 | 376 / 8 | nein | #19 (open, Draft) | – | geschützt + gesperrt (lock) | backup-o03 | archivieren (Tag) | Geschützt und gesperrt; PR #19 offen. |
| `test/p4-03-multiple-representatives-20261104` | fdea9a2 | 2026-11-04 | 555 / 626 (ohne gemeinsame Historie) | nein | #40 (open, Draft) | #41 (open) | – | produkt-stack | nach Neuaufsetzen löschen |  |
| `test/p4-03-scheduler-dispatch-20261104` | 3cdcf8d | 2026-11-04 | 555 / 630 (ohne gemeinsame Historie) | nein | #41 (open, Draft) | #42 (open) | – | produkt-stack | nach Neuaufsetzen löschen |  |

## Stapelstruktur (per `git merge-base --is-ancestor` geprüft)

- **Alter Produkt-Stapel (linear, eigene Historie):** feat/m0-m1 → feat/m2 → feat/m3 → feat/m4 → feat/m5 → feat/m6 → feat/p4-age-evidence → fix/p4-03-reviewer-subject-separation → fix/p4-03-atomic-guardian-claim-quota → test/p4-03-multiple-representatives → test/p4-03-scheduler-dispatch → feat/p4-03-scheduler-health → test/o04-cli-cron-dispatch → test/o04-ionos-http-cron. Seitenast: feat/p4-age-evidence → feat/p4-02-independent-consent-gate.
- **main hat zwei Root-Commits** (d059585 vom 2026-10-12 und 6f885c5 vom 2026-10-20); der ursprüngliche „Initial commit“ e740bbd liegt nur noch auf dem Produkt-Stapel.
- **Backup-Ketten:** ci/circleci-free-pilot-o03 → test/orgavela-github-release-o03; docs/w0-o03-branch-protection-age-setup → feat/gh05-synthetic-age (feat/gh06 ist **kein** Nachfahre von feat/gh05, obwohl PR #21 das so abbildet); feat/gh06 → feat/o03-pgpony; security/pgp04 v2 → v3 → feat/pgp05-offline-ciphertext-gate → … → integration/o03-reviewed-engine-main (in main).
