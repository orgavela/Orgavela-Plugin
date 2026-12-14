# Dokumenten-Inventar (`docs/` und `*.md` im Wurzelverzeichnis) – Stand origin/main 8631d5e

Erzeugt 2026-12-14 13:44 UTC. Größe und Zeilen aus dem Baum von main; „letzter Commit“ = `git log -1 origin/main -- <Datei>`; „Links alt“ = Anzahl der Vorkommen von `janjrre/Projekt-Wordpress-Plugin` in der Datei. „Veraltete Aussage“ bezieht sich nur auf den ersten Bildschirm (ca. erste 10–30 Zeilen) und nur auf Punkte, die gegen Repository- oder API-Daten geprüft wurden.

## Zählung

- Dateien: **55** (52 unter `docs/`, 3 `*.md` im Wurzelverzeichnis), zusammen 1 561 658 Bytes.

| Kategorie | Dateien | Bytes | Links auf alten Repo-Namen |
|---|---|---|---|
| log | 1 | 486 561 | 193 |
| plan/status | 8 | 352 913 | 162 |
| backup-o03-historisch | 26 | 338 601 | 84 |
| spezifikation | 4 | 244 952 | 0 |
| betrieb-aktuell | 9 | 104 662 | 48 |
| sonstiges | 7 | 33 969 | 7 |
| **Summe** | 55 | 1 561 658 | 494 |

- Vorkommen des alten Repository-Namens in diesen Dateien: **494** in 34 Dateien. Im gesamten main-Baum: 502 in 38 Dateien (zusätzlich `.github/workflows/deploy-orgavela-sftp.yml` 2, `.github/workflows/deploy-orgavela-ssh.yml` 2, `bin/dispatch-orgavela-workflow.sh` 3, `readme.txt` 1). Der neue Name `orgavela/Orgavela-Plugin` kommt 158-mal vor.
- Weitere Verweise auf das alte Konto im main-Baum: `janjrre/orgavela-backups` 62, `janjrre/dreamloud-portal` 51, `janjrre/dreamloud-backups` 7.
- Größte Dateien: `ASSISTANT_WORK_LOG.md` 486 561 B; `V1_ACCEPTANCE_PLAN.md` 120 585 B; `phase-2-v1-specification.md` 103 297 B; `phase-1-product-strategy.md` 98 297 B; `V1_STATUS.md` 67 128 B.
- Arbeitsprotokoll: 486 561 Bytes, 2 729 Zeilen, 164 Commits – 31 % aller Dokumenten-Bytes in einer Datei.
- Der Betreiberentscheid vom 06.12.2026 steht auf main nur in `EVALUATION_PLAN_1.0.0.md` und im Arbeitsprotokoll (beides seit 14.12.2026); die Plan-/Statusdateien enthalten ihn nur im offenen PR #81.
- Auf ungemergten Branches liegen weitere Dokumente und Protokollzeilen, die main fehlen (siehe branches.md): z. B. docs/pgp04-freeze-audit-20261020 mit 760, feat/gh05-synthetic-age-20261019 mit 318, docs/w0-o03-branch-protection-age-setup-20261013 mit 261, docs/m3-review-handoff-20261106 mit 160 Protokollzeilen (zeilenweiser Vergleich mit dem Protokoll auf main).

## Vorkommen des alten Repository-Namens je Datei (absteigend)

| Datei | Vorkommen |
|---|---|
| `docs/operations/ASSISTANT_WORK_LOG.md` | 193 |
| `docs/project/V1_STATUS.md` | 73 |
| `docs/operations/V1_ACCEPTANCE_PLAN.md` | 64 |
| `docs/operations/W0_O03_CIRCLECI_FREE_PILOT_2026-10-13.md` | 16 |
| `docs/operations/W0_O03_GH06_AGE_RELEASE_PREPARATION_2026-10-20.md` | 16 |
| `docs/operations/W0_ORGAVELA_READ_ONLY_AUDIT_2026-10-12.md` | 15 |
| `docs/operations/W0_O03_GITHUB_PRIVATE_BACKUP_RUNBOOK.md` | 12 |
| `docs/operations/W0_BASELINE_AND_RECOVERY.md` | 10 |
| `docs/project/V1_ACCEPTANCE_MATRIX.md` | 10 |
| `docs/operations/orgavela-ionos-sftp-deployment.md` | 9 |
| `docs/project/V1_MASTER_PLAN.md` | 9 |
| `docs/operations/W0_O03_BACKUP_RECOVERY_RUNBOOK.md` | 8 |
| `docs/operations/W0_O03_GITHUB_DREAMLOUD_AUDIT_2026-10-15.md` | 8 |
| `docs/operations/ORGAVELA_AUDIT_GITHUB_SECRETS.md` | 7 |
| `docs/operations/ORGAVELA_GOOGLE_DRIVE_BACKUP_SETUP.md` | 5 |
| `docs/operations/PGP05_SOURCE_CONSISTENCY_DESIGN_20261021.md` | 4 |
| `docs/operations/V1_PROGRESS.json` | 4 |
| `docs/operations/W0_O03_GH05_SYNTHETIC_PREPARATION.md` | 4 |
| `README.md` | 3 |
| `docs/operations/W0_O03_CIRCLECI_GITHUB_BACKUP_ASSESSMENT_2026-10-13.md` | 3 |
| `docs/operations/orgavela-ionos-ssh-deployment.md` | 3 |
| `AGENTS.md` | 2 |
| `docs/operations/PGP05_SYNTHETIC_ARCHIVE_RESTORE_GUARD_20261021.md` | 2 |
| `docs/operations/PGP05_SYNTHETIC_SNAPSHOT_PREFLIGHT_20261021.md` | 2 |
| `docs/operations/orgavela-direct-workflow-dispatch.md` | 2 |
| `docs/project/EVALUATION_PLAN_1.0.0.md` | 2 |
| `docs/operations/PGP05_ASSET_GATE_OFFLINE_20261021.md` | 1 |
| `docs/operations/W0_O03_DREAMLOUD_PARITY_ADR_2026-10-20.md` | 1 |
| `docs/operations/W0_O03_PGP04_PROTECTED_SYNTHETIC_RELEASE_PREFLIGHT.md` | 1 |
| `docs/operations/o03-synthetic-restore-org-migration.md` | 1 |
| `docs/operations/o04-orgavela-ssh-cron-readonly-runbook.md` | 1 |
| `docs/operations/o09-circleci-org-migration-runbook.md` | 1 |
| `docs/operations/orgavela-utf8mb4-recovery.md` | 1 |
| `docs/verification-m0.md` | 1 |

## Tabelle

| Datei | Größe (B) | Zeilen | letzter Commit | Commits | Kategorie | Links alt | Auffällig veraltete Aussage (erster Bildschirm) |
|---|---|---|---|---|---|---|---|
| `AGENTS.md` | 13609 | 80 | 2026-10-12 | 6 | sonstiges | 2 | Geltungsbereich nennt `janjrre/Projekt-Wordpress-Plugin`; „Ausgangszustand“: sieben offene gestapelte PRs #1–#6/#11 (heute 25 offene PRs, #2/#4/#5 geschlossen); beschreibt Deploy-Auslösung über `.github/deploy-requests/orgavela.json` – Verzeichnis fehlt auf main, Workflow an alten Repo-Namen gebunden. Korrektur des Repo-Namens liegt ungemergt in PR #35. |
| `README.md` | 3132 | 26 | 2026-10-12 | 4 | sonstiges | 3 | „Stand 12.10.2026“; „sieben gestapelte PRs #1–#6/#11 noch nicht in main gemergt“ (M0–M2 inzwischen über #60/#61 in main); Issue-Links auf altes Repository. |
| `THIRD-PARTY-NOTICES.md` | 453 | 5 | 2026-11-05 | 1 | sonstiges | 0 | Sagt, Action Scheduler werde erst mit der Queue-Infrastruktur angebunden; `src/Infrastructure/Queue/OutboxDispatcher.php` auf main referenziert ihn bereits. |
| `docs/development.md` | 5543 | 62 | 2026-11-05 | 1 | sonstiges | 0 | „Implement M0 before M1; do not implement M2 or product workflows“ – main enthält M2 (PR #61). Nennt WordPress 7.1.1 für PHP 8.4/8.5; `ci.yml` nutzt 7.1.4. |
| `docs/operations/ASSISTANT_WORK_LOG.md` | 486561 | 2729 | 2026-12-14 | 164 | log | 193 | Kopf „Status: 12.10.2026“, letzter Eintrag 2026-12-14. Einträge nicht chronologisch (Zeile 1044: 2026-11-05, Zeile 1165: 2026-10-22). 113 Überschriften der Ebene 2, gemischte Datumsformate. |
| `docs/operations/O01_O12_EXIT_GATES.json` | 12007 | 216 | 2026-11-07 | 6 | plan/status | 0 | Entscheid vom 06.12.2026 (IONOS-only) fehlt; `observed_as_of` 2026-11-07; O03-Eintrag beschreibt den nächsten Schritt der eigenen TLS-Dump-Pipeline. |
| `docs/operations/O01_O12_EXIT_PLAN_2026-11-05.md` | 9777 | 55 | 2026-11-05 | 1 | plan/status | 0 | Stand 05.11.2026; datierter Bericht. |
| `docs/operations/O03_ABORT_ONLY_2026-11-06.md` | 6514 | 33 | 2026-11-06 | 2 | backup-o03-historisch | 0 | „PR62/64 bleiben Draft und ungemergt“ – #64 wurde am 2026-11-07 gemergt. |
| `docs/operations/O03_BACKUP_ACCEPTANCE_TLS_BLOCKER_2026-11-07.md` | 5647 | 75 | 2026-11-07 | 1 | backup-o03-historisch | 0 | Stand 07.11.2026; beschreibt die Pipeline als „regulär integriert“ – Entscheid vom 06.12.2026 (IONOS-only) fehlt. |
| `docs/operations/O03_BOUNDED_CAPTURE_RESTORE_2026-11-06.md` | 9075 | 42 | 2026-11-06 | 2 | backup-o03-historisch | 0 | „auf Basis des offenen PR36“ – #36 wurde am 2026-11-07 gemergt. |
| `docs/operations/O03_DATABASE_TLS_EXCEPTION_2026-11-07.md` | 7446 | 83 | 2026-11-07 | 2 | backup-o03-historisch | 0 | Stellt die TLS-Ausnahme als freigegeben dar; laut Text in PR #81 ist sie widerrufen (nicht in main). |
| `docs/operations/O03_TLS_BRIDGE_2026-11-07.md` | 7113 | 107 | 2026-11-08 | 4 | backup-o03-historisch | 0 | „Die Betreiberfreigabe bd622f9 gilt weiter“ – laut PR #81 widerrufen (nicht in main). |
| `docs/operations/O04_WP_CRON_VISITOR_MODE_2026-11-05.md` | 6710 | 61 | 2026-11-05 | 2 | betrieb-aktuell | 0 | Stand 05.11.2026; nichts Veraltetes erkennbar. |
| `docs/operations/ORGAVELA_AUDIT_GITHUB_SECRETS.md` | 10426 | 68 | 2026-10-12 | 4 | betrieb-aktuell | 7 | Stand 12.10.2026; Links auf altes Repository. |
| `docs/operations/ORGAVELA_GOOGLE_DRIVE_BACKUP_SETUP.md` | 11565 | 66 | 2026-10-13 | 2 | backup-o03-historisch | 5 | Selbst als HISTORISCH markiert; der Hinweis nennt als „verbindlichen neuen“ Pfad IONOS + GitHub-Release-Assets – inzwischen ebenfalls beendet. |
| `docs/operations/PGP05_ASSET_GATE_OFFLINE_20261021.md` | 4789 | 32 | 2026-10-21 | 3 | backup-o03-historisch | 1 | Verweist auf Issue #27 im alten Repository; #27 ist seit 2026-12-06 not_planned geschlossen. |
| `docs/operations/PGP05_BACKUP_REPOSITORY_PIN_FIX_20261104.md` | 6179 | 39 | 2026-11-04 | 3 | backup-o03-historisch | 0 | Nennt PR #33 „Offline-Kandidat“ – am 2026-11-07 gemergt. |
| `docs/operations/PGP05_COLLECTOR_PORT_OFFLINE_20261023.md` | 5313 | 42 | 2026-10-23 | 1 | backup-o03-historisch | 0 | Datierter Stand 23.10.2026; PR #32 weiterhin Draft (zutreffend). |
| `docs/operations/PGP05_SOURCE_CONSISTENCY_DESIGN_20261021.md` | 8289 | 36 | 2026-10-21 | 1 | backup-o03-historisch | 4 | „Draft PR #29“ mit Link aufs alte Repository – #29 am 2026-11-07 gemergt. |
| `docs/operations/PGP05_SYNTHETIC_ARCHIVE_RESTORE_GUARD_20261021.md` | 7948 | 53 | 2026-10-21 | 3 | backup-o03-historisch | 2 | Nennt #28/#29/#30 als Drafts – #29/#30 gemergt, #28 offen und kein Draft. |
| `docs/operations/PGP05_SYNTHETIC_SNAPSHOT_PREFLIGHT_20261021.md` | 8364 | 55 | 2026-10-21 | 4 | backup-o03-historisch | 2 | „already-unmerged … PR #28“ (Link altes Repository) – Head von #28 ist vollständig in main. |
| `docs/operations/V1_ACCEPTANCE_PLAN.md` | 120585 | 613 | 2026-11-08 | 43 | plan/status | 64 | Entscheid vom 06.12.2026 (IONOS-only) fehlt; Kopf nennt als „aktuell geltendes O03-Backupziel“ IONOS **plus** privates GitHub-Repository (Entscheid 13.10.2026); „Projekt: janjrre/Projekt-Wordpress-Plugin“; „Bestandsaufnahme: 12.10.2026“. |
| `docs/operations/V1_PROGRESS.json` | 48672 | 1173 | 2026-11-08 | 84 | plan/status | 4 | Entscheid vom 06.12.2026 (IONOS-only) fehlt; `snapshot_date` 2026-10-12, `last_evidence_update_date` 2026-11-07; `backup_storage_check.repository` = orgavela/orgavela-backups. |
| `docs/operations/W0_BASELINE_AND_RECOVERY.md` | 16898 | 129 | 2026-10-12 | 3 | betrieb-aktuell | 10 | Status 12.10.2026 („W0 gestartet“), seither unverändert. |
| `docs/operations/W0_O03_BACKUP_RECOVERY_RUNBOOK.md` | 22140 | 124 | 2026-10-13 | 5 | backup-o03-historisch | 8 | Kopfhinweis nennt als aktuelle Strategie IONOS + verschlüsselte GitHub-Release-Assets (13.10.2026) – Entscheid vom 06.12.2026 (IONOS-only) fehlt. |
| `docs/operations/W0_O03_CIRCLECI_FREE_PILOT_2026-10-13.md` | 14541 | 87 | 2026-10-13 | 3 | backup-o03-historisch | 16 | Bezieht sich auf das bei CircleCI verbundene `janjrre/Projekt-Wordpress-Plugin`; „Pilot-PR erstellt“ (#17 seit 2026-10-13 offen). |
| `docs/operations/W0_O03_CIRCLECI_GITHUB_BACKUP_ASSESSMENT_2026-10-13.md` | 13884 | 67 | 2026-10-13 | 1 | backup-o03-historisch | 3 | „kein CircleCI-Projekt für OrgaVela verifiziert“ – CircleCI läuft seit 2026-11-05 auf main. |
| `docs/operations/W0_O03_DREAMLOUD_PARITY_ADR_2026-10-20.md` | 5128 | 31 | 2026-10-20 | 1 | backup-o03-historisch | 1 | „Entwurf auf Draft-PR #20“ (Link altes Repository); #20 weiterhin offen. |
| `docs/operations/W0_O03_GH03_ENCRYPTION_RECOVERY_ADR.md` | 7320 | 44 | 2026-11-07 | 3 | backup-o03-historisch | 0 | Selbst als SUPERSEDED markiert (20.10.2026); Nachfolger (OpenPGP) ebenfalls beendet. |
| `docs/operations/W0_O03_GH03_OWNER_OFFLINE_KEY_RUNBOOK.md` | 19505 | 169 | 2026-11-07 | 4 | backup-o03-historisch | 0 | Selbst als HISTORICAL markiert; verweist auf PGPony-Anleitung als „new operator process“. |
| `docs/operations/W0_O03_GH05_SYNTHETIC_PREPARATION.md` | 13633 | 85 | 2026-11-07 | 2 | backup-o03-historisch | 4 | „stacked on GH-03 Draft PR #18“ – #18 wird als merged geführt. |
| `docs/operations/W0_O03_GH06_AGE_RELEASE_PREPARATION_2026-10-20.md` | 49583 | 204 | 2026-10-20 | 20 | backup-o03-historisch | 16 | „Draft / noch keine … GH-06-Abnahme“; Verweis auf Draft PR #20. |
| `docs/operations/W0_O03_GITHUB_DREAMLOUD_AUDIT_2026-10-15.md` | 11252 | 71 | 2026-10-20 | 1 | backup-o03-historisch | 8 | „Repository: janjrre/Projekt-Wordpress-Plugin … main auf 0adacb4“. |
| `docs/operations/W0_O03_GITHUB_PRIVATE_BACKUP_RUNBOOK.md` | 64146 | 341 | 2026-10-20 | 1 | backup-o03-historisch | 12 | Titel/Kopf: „ausschließlich IONOS + privates GitHub-Backup-Repository“, „Verbindlicher Betreiberentscheid: 13.10.2026“ – Entscheid vom 06.12.2026 (IONOS-only) fehlt (Hinweis nur in PR #81). |
| `docs/operations/W0_O03_PGP04_PROTECTED_SYNTHETIC_RELEASE_PREFLIGHT.md` | 8010 | 58 | 2026-10-20 | 2 | backup-o03-historisch | 1 | „Branch angelegt bedeutet NICHT Branch geschützt“ – laut API ist der Branch heute geschützt und gesperrt. |
| `docs/operations/W0_O03_PGPONY_OPENPGP_MIGRATION_ADR_2026-10-20.md` | 8428 | 45 | 2026-10-20 | 2 | backup-o03-historisch | 0 | „Decision: APPROVED for future OrgaVela backup design“ – durch Entscheid 06.12.2026 überholt. |
| `docs/operations/W0_O03_PGPONY_OWNER_OFFLINE_KEY_RUNBOOK.md` | 4313 | 22 | 2026-10-20 | 2 | backup-o03-historisch | 0 | Zwei Stände im selben Dokument: Kopfnachtrag (20.10.2026) meldet bestätigte Wiederherstellung und erklärt die darunter stehende Statuszeile „instructions only … No new PGPony key … verified“ für überholt, ohne sie zu ersetzen. |
| `docs/operations/W0_ORGAVELA_READ_ONLY_AUDIT_2026-10-12.md` | 22501 | 146 | 2026-10-12 | 6 | betrieb-aktuell | 15 | Datierter Befund vom 12.10.2026; Links auf altes Repository. |
| `docs/operations/o03-synthetic-restore-org-migration.md` | 8476 | 57 | 2026-11-05 | 2 | backup-o03-historisch | 1 | Stand 04.11.2026 (vor dem Merge von PR #46 am 2026-11-05); nennt `orgavela/orgavela-backups` als Backup-Repository der beendeten Pipeline. |
| `docs/operations/o04-orgavela-ssh-cron-readonly-runbook.md` | 10001 | 79 | 2026-11-05 | 2 | betrieb-aktuell | 1 | „`DISABLE_WP_CRON=true` ist aktiv“ – laut O04_WP_CRON_VISITOR_MODE_2026-11-05.md seit 05.11.2026 auf `false` gesetzt. |
| `docs/operations/o09-circleci-org-migration-runbook.md` | 4713 | 30 | 2026-11-05 | 1 | betrieb-aktuell | 1 | „Der ungemergte PR #45“ und „main enthielt keine `.circleci/config.yml`“ – #45 am 2026-11-05 gemergt, Konfiguration ist auf main. |
| `docs/operations/orgavela-direct-workflow-dispatch.md` | 4750 | 51 | 2026-10-12 | 1 | betrieb-aktuell | 2 | „Gilt ausschließlich für `janjrre/Projekt-Wordpress-Plugin`“. |
| `docs/operations/orgavela-ionos-sftp-deployment.md` | 17753 | 120 | 2026-10-12 | 7 | betrieb-aktuell | 9 | Stand 12.10.2026; beschriebene Workflows sind an den alten Repository-Namen gebunden und laufen im jetzigen Repository nicht. |
| `docs/operations/orgavela-ionos-ssh-deployment.md` | 10910 | 88 | 2026-10-12 | 3 | betrieb-aktuell | 3 | Nennt Repository `janjrre/Projekt-Wordpress-Plugin` und die Request-Datei `.github/deploy-requests/orgavela.json`, die auf main nicht existiert. |
| `docs/operations/orgavela-utf8mb4-recovery.md` | 5299 | 44 | 2026-10-12 | 1 | sonstiges | 1 | Betrifft die WordPress.com-Testinstanz, die laut AGENTS.md kein Ziel mehr ist; Issue-Link aufs alte Repository. |
| `docs/project/EVALUATION_PLAN_1.0.0.md` | 22304 | 258 | 2026-12-14 | 3 | plan/status | 2 | Aktuell (14.12.2026); nichts Veraltetes erkennbar. |
| `docs/project/V1_ACCEPTANCE_MATRIX.md` | 36214 | 256 | 2026-11-08 | 52 | plan/status | 10 | Kopf „Version 1.0, 12.10.2026“ trotz letzter Änderung 2026-11-08. |
| `docs/project/V1_MASTER_PLAN.md` | 36226 | 292 | 2026-10-12 | 3 | plan/status | 9 | „Version 1.0 · Baseline 12. Oktober 2026“, seit 2026-10-12 unverändert; nennt als Repository die alte URL. |
| `docs/project/V1_STATUS.md` | 67128 | 349 | 2026-11-08 | 87 | plan/status | 73 | Entscheid vom 06.12.2026 (IONOS-only) fehlt; oberster Eintrag „Neuer O03-Stand, 08.11.2026“ beschreibt TLS-Dump-Fortschritt der beendeten Pipeline; mehrere überlagerte „aktuell“-Absätze. |
| `docs/specification/README.md` | 950 | 21 | 2026-10-12 | 1 | spezifikation | 0 | „Die Entwicklung beginnt ausschließlich mit Milestone 0 und Milestone 1“ – main enthält M2. |
| `docs/specification/phase-1-product-strategy.md` | 98297 | 2538 | 2026-10-12 | 1 | spezifikation | 0 | Recherche-Stand 20.09.2026; 125 unaufgelöste Zitat-Platzhalter („cite…turn…search…“) im Text. |
| `docs/specification/phase-2-v1-specification.md` | 103297 | 2361 | 2026-10-12 | 1 | spezifikation | 0 | Recherche-Stand 21.09.2026; 91 unaufgelöste Zitat-Platzhalter im Text. |
| `docs/specification/phase-3-specification-freeze.md` | 42408 | 916 | 2026-10-12 | 1 | spezifikation | 0 | Stand 21.09.2026; im ersten Bildschirm nichts erkennbar Veraltetes. |
| `docs/verification-alpha2.md` | 5017 | 22 | 2026-11-05 | 1 | sonstiges | 0 | Historischer Nachweis zu PR #1 (noch offen, durch #60 überholt); nennt WordPress 7.1.1, `ci.yml` nutzt 7.1.4. |
| `docs/verification-m0.md` | 916 | 13 | 2026-11-05 | 1 | sonstiges | 1 | CI-Link zeigt auf das alte Repository. |
