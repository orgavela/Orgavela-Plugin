# Skript-Inventar (`scripts/` und `bin/`) – Stand origin/main 8631d5e

Erzeugt 2026-12-14 13:46 UTC. Referenzen per Textsuche über den gesamten main-Baum (Dateiname mit Endung bzw. Pfad; bei Python zusätzlich `import`/`from`-Zeilen; Glob-Treffer des Workflows `pgp05-offline-regression.yml` sind als solche markiert).

## Zählung

- Dateien gesamt: **72**, 473 793 Bytes (`bin/`: 4 Dateien, 5 398 B; `scripts/`: 68 Dateien, 468 395 B).
- Nur für die beendete Backup-Pipeline: **63 Dateien, 431 941 Bytes** = 91 % der Bytes – davon `scripts/ci/production_backup/`: 39 Dateien / 287 536 B, lose in `scripts/ci/`: 24 Dateien / 144 405 B.
- Von den 24 losen Backup-Skripten wird **keines** von einem Workflow oder der CircleCI-Konfiguration auf main aufgerufen; sie verweisen nur untereinander (12 davon – die Testdateien – werden von gar keiner anderen Datei außer Doku referenziert).
- Zu klären: 1 Datei (scripts/ci/orgavela-synthetic-restore.sh, 5955 B).
- Nicht backup-bezogen: 8 Dateien, 35897 Bytes.
- `bin/dispatch-orgavela-workflow.sh` wird von keinem Workflow, Skript oder Manifest referenziert (nur in 2 Doku-Dateien) und startet die beiden Deploy-Workflows, die an den alten Repository-Namen gebunden sind.
- Sprache laut `GET /languages`: PHP 298 904 B, Python 292 043 B, Shell 79 128 B, JavaScript 3 760 B – der Python-Anteil stammt vollständig aus `scripts/ci`.

## Tabelle

| Datei | Größe (B) | Workflow / CircleCI (main) | Andere Skripte / Manifeste | Doku-Dateien | Nur Backup-Pipeline? | Zweck / Hinweis |
|---|---|---|---|---|---|---|
| `bin/build.mjs` | 294 | – | package.json | 0 | nein | Build-Schritt (`npm run build`). |
| `bin/dispatch-orgavela-workflow.sh` | 1581 | – | – | 2 | nein | Startet die beiden Deploy-Workflows per `gh`; enthält 3× den alten Repository-Namen. |
| `bin/package.php` | 1827 | ci.yml | tests/packaging.php | 2 | nein | Erzeugt das reproduzierbare Plugin-ZIP. |
| `bin/schema-manifest.mjs` | 1696 | ci.yml | – | 2 | nein | Prüft das Schema-Manifest gegen die Spezifikation. |
| `scripts/ci/orgavela-cron-evaluator-tests.sh` | 3992 | orgavela-readonly-audit.yml, .circleci/config.yml | – | 2 | nein | Offline-Tests des Cron-Evaluators (O08). |
| `scripts/ci/orgavela-cron-status-evaluate.sh` | 1858 | orgavela-readonly-audit.yml, .circleci/config.yml | orgavela-cron-evaluator-tests.sh, orgavela-readonly-audit.sh | 1 | nein | Bewertet Cron-Status aus dem Audit (O08). |
| `scripts/ci/orgavela-github-release-age-remote-e2e.sh` | 6435 | – | test_orgavela_age_release_offline.py | 1 | ja |  |
| `scripts/ci/orgavela-openpgp-synthetic-handoff.sh` | 5156 | – | test-orgavela-openpgp-synthetic-handoff.sh | 0 | ja |  |
| `scripts/ci/orgavela-openpgp-synthetic-pack.sh` | 7698 | – | test-orgavela-openpgp-synthetic-pack.sh, orgavela-openpgp-synthetic-handoff.sh | 0 | ja |  |
| `scripts/ci/orgavela-operations-closeout-check.py` | 7537 | orgavela-operations-closeout-gate.yml | – | 2 | nein | O01–O12-Nachweisprüfung. |
| `scripts/ci/orgavela-pgpony-synthetic-release-writer.sh` | 8594 | – | test-orgavela-pgp04-release-guards.sh | 0 | ja |  |
| `scripts/ci/orgavela-readonly-audit.sh` | 17112 | o09-circleci-bootstrap-check.yml, orgavela-readonly-audit.yml, o04-premerge-security-review.yml, .circleci/config.yml | – | 6 | nein | Read-only-SSH-Audit (Modi sftp/probe/schema/backup-preflight/cron). |
| `scripts/ci/orgavela-synthetic-restore.sh` | 5955 | orgavela-restore-rehearsal.yml | – | 4 | klären (O03-Restore-Probe, synthetisch) | Synthetischer Dump/Restore in Wegwerf-MariaDB. |
| `scripts/ci/orgavela-upload-github-release-age-synthetic.sh` | 9160 | – | orgavela-github-release-age-remote-e2e.sh, test_orgavela_age_release_offline.py | 1 | ja |  |
| `scripts/ci/orgavela_backup_parity.py` | 8363 | – | test_orgavela_backup_parity.py | 2 | ja |  |
| `scripts/ci/orgavela_gh05_synthetic_age.py` | 6965 | – | orgavela_backup_parity.py, test_orgavela_gh05_synthetic_age.py | 1 | ja |  |
| `scripts/ci/orgavela_pgp05_asset_gate.py` | 6654 | – | test_orgavela_pgp05_real_gpg_fixture.py, test_orgavela_pgp05_synthetic_snapshot.py, orgavela_pgp05_synthetic_snapshot.py, test_orgavela_pgp05_asset_gate.py … (+1) | 1 | ja |  |
| `scripts/ci/orgavela_pgp05_offline_writer.py` | 2819 | – | test_orgavela_pgp05_synthetic_snapshot.py | 1 | ja |  |
| `scripts/ci/orgavela_pgp05_source_boundary.py` | 6989 | – | test_orgavela_pgp05_source_boundary.py | 2 | ja |  |
| `scripts/ci/orgavela_pgp05_synthetic_archive_verify.py` | 7137 | – | test_orgavela_pgp05_synthetic_archive_verify.py | 1 | ja |  |
| `scripts/ci/orgavela_pgp05_synthetic_snapshot.py` | 10808 | – | test_orgavela_pgp05_synthetic_snapshot.py, test_orgavela_pgp05_synthetic_archive_verify.py | 1 | ja |  |
| `scripts/ci/production_backup/README.md` | 4070 | – | – | 0 | ja |  |
| `scripts/ci/production_backup/__init__.py` | 82 | – | – | 0 | ja |  |
| `scripts/ci/production_backup/abort_cli.py` | 1464 | – | test_transport.py | 1 | ja |  |
| `scripts/ci/production_backup/capture_cli.py` | 2269 | – | README.md, test_transport.py | 3 | ja |  |
| `scripts/ci/production_backup/collector.py` | 9133 | – | test_collector_port.py, capture_cli.py, execution_identity.py, test_execution_identity.py … (+13) | 0 | ja |  |
| `scripts/ci/production_backup/crypto.py` | 9301 | – | test_collector_port.py, capture_cli.py, temporary_key_roundtrip.py, restore_recipient.py … (+6) | 0 | ja |  |
| `scripts/ci/production_backup/database_tls_policy.py` | 1166 | – | synthetic_tls_probe.py, transport.py, crypto.py, recovery.py … (+3) | 1 | ja |  |
| `scripts/ci/production_backup/execution_identity.py` | 8177 | – | capture_cli.py, test_execution_identity.py, publish_cli.py, abort_cli.py | 0 | ja |  |
| `scripts/ci/production_backup/fixtures.py` | 2233 | – | test_collector_port.py, test_execution_identity.py, temporary_key_roundtrip.py, synthetic_restore_rehearsal.py … (+3) | 0 | ja |  |
| `scripts/ci/production_backup/github_api.py` | 3327 | – | test_collector_port.py, capture_cli.py, crypto.py, publish_cli.py … (+5) | 2 | ja |  |
| `scripts/ci/production_backup/isolated_restore.py` | 10877 | – | test_execution_identity.py, synthetic_tls_probe.py, README.md, synthetic_restore_rehearsal.py … (+4) | 2 | ja |  |
| `scripts/ci/production_backup/lib/backup_capture_safety.php` | 19323 | pgp05-offline-regression.yml (glob *.php (php -l)) | synthetic_tls_probe.py, test_capture_helpers.php, README.md, synthetic_abort_worker.php … (+1) | 0 | ja |  |
| `scripts/ci/production_backup/lib/backup_process_safety.php` | 5022 | pgp05-offline-regression.yml (glob *.php (php -l)) | synthetic_tls_probe.py, synthetic_abort_rehearsal.py, collector.py, backup_capture_safety.php | 0 | ja |  |
| `scripts/ci/production_backup/lib/backup_tls_bridge.php` | 9277 | pgp05-offline-regression.yml (glob *.php (php -l)) | synthetic_tls_probe.py, collector.py | 0 | ja |  |
| `scripts/ci/production_backup/lib/backup_wp_config.php` | 2610 | pgp05-offline-regression.yml (glob *.php (php -l)) | test_capture_helpers.php, README.md, collector.py | 0 | ja |  |
| `scripts/ci/production_backup/offline_integration.py` | 1923 | pgp05-offline-regression.yml | test_collector_port.py, README.md | 0 | ja |  |
| `scripts/ci/production_backup/process.py` | 1830 | – | test_collector_port.py, crypto.py | 0 | ja |  |
| `scripts/ci/production_backup/publish_cli.py` | 1552 | – | README.md, test_transport.py | 2 | ja |  |
| `scripts/ci/production_backup/recovery.py` | 5500 | – | README.md, synthetic_restore_rehearsal.py, test_backup_acceptance.py, test_transport.py … (+1) | 2 | ja |  |
| `scripts/ci/production_backup/remote_capture.php` | 36845 | pgp05-offline-regression.yml (glob *.php (php -l)) | transport.py, test_tls_bridge.py, collector.py | 0 | ja |  |
| `scripts/ci/production_backup/remote_tls_negative.php` | 4784 | pgp05-offline-regression.yml (glob *.php (php -l)) | transport.py | 0 | ja |  |
| `scripts/ci/production_backup/requirements-test.txt` | 148 | pgp05-offline-regression.yml | README.md | 0 | ja |  |
| `scripts/ci/production_backup/restore_cli.py` | 1153 | – | README.md, test_transport.py | 2 | ja |  |
| `scripts/ci/production_backup/restore_recipient.py` | 2391 | – | capture_cli.py, crypto.py, recovery.py, publish_cli.py … (+2) | 0 | ja |  |
| `scripts/ci/production_backup/synthetic_abort_protocol.py` | 5808 | pgp05-offline-regression.yml | – | 2 | ja |  |
| `scripts/ci/production_backup/synthetic_abort_rehearsal.py` | 8220 | pgp05-offline-regression.yml | – | 0 | ja |  |
| `scripts/ci/production_backup/synthetic_abort_worker.php` | 5215 | pgp05-offline-regression.yml (glob *.php (php -l)) | synthetic_abort_rehearsal.py | 0 | ja |  |
| `scripts/ci/production_backup/synthetic_restore_rehearsal.py` | 7612 | – | – | 2 | ja |  |
| `scripts/ci/production_backup/synthetic_tls_probe.py` | 20632 | pgp05-offline-regression.yml | – | 0 | ja |  |
| `scripts/ci/production_backup/temporary_key_roundtrip.py` | 2442 | pgp05-offline-regression.yml | README.md | 0 | ja |  |
| `scripts/ci/production_backup/test_backup_acceptance.py` | 11599 | pgp05-offline-regression.yml (glob test_*.py) | – | 0 | ja |  |
| `scripts/ci/production_backup/test_capture_helpers.php` | 11511 | pgp05-offline-regression.yml | README.md | 0 | ja |  |
| `scripts/ci/production_backup/test_collector_port.py` | 14456 | pgp05-offline-regression.yml (glob test_*.py) | README.md | 1 | ja |  |
| `scripts/ci/production_backup/test_execution_identity.py` | 7035 | pgp05-offline-regression.yml (glob test_*.py) | – | 0 | ja |  |
| `scripts/ci/production_backup/test_tls_bridge.py` | 2056 | pgp05-offline-regression.yml (glob test_*.py) | – | 0 | ja |  |
| `scripts/ci/production_backup/test_transport.py` | 12908 | pgp05-offline-regression.yml (glob test_*.py) | – | 0 | ja |  |
| `scripts/ci/production_backup/transport.py` | 20856 | – | capture_cli.py, synthetic_tls_probe.py, test_tls_bridge.py, README.md … (+4) | 2 | ja |  |
| `scripts/ci/production_backup/trusted_core.py` | 1641 | – | test_execution_identity.py, isolated_restore.py | 0 | ja |  |
| `scripts/ci/production_backup/writer.py` | 11088 | – | test_orgavela_pgp05_synthetic_snapshot.py, test_collector_port.py, publish_cli.py, test_backup_acceptance.py … (+1) | 2 | ja |  |
| `scripts/ci/test-orgavela-openpgp-synthetic-handoff.sh` | 2280 | – | – | 0 | ja |  |
| `scripts/ci/test-orgavela-openpgp-synthetic-pack.sh` | 4198 | – | – | 0 | ja |  |
| `scripts/ci/test-orgavela-pgp04-release-guards.sh` | 1767 | – | – | 0 | ja |  |
| `scripts/ci/test-orgavela-pgpony-public-key.sh` | 3342 | – | – | 0 | ja |  |
| `scripts/ci/test_orgavela_age_release_offline.py` | 6136 | – | – | 1 | ja |  |
| `scripts/ci/test_orgavela_backup_parity.py` | 4890 | – | – | 2 | ja |  |
| `scripts/ci/test_orgavela_gh05_synthetic_age.py` | 3001 | – | – | 1 | ja |  |
| `scripts/ci/test_orgavela_pgp05_asset_gate.py` | 4550 | – | – | 1 | ja |  |
| `scripts/ci/test_orgavela_pgp05_real_gpg_fixture.py` | 3684 | – | – | 1 | ja |  |
| `scripts/ci/test_orgavela_pgp05_source_boundary.py` | 5157 | – | – | 2 | ja |  |
| `scripts/ci/test_orgavela_pgp05_synthetic_archive_verify.py` | 8367 | – | – | 1 | ja |  |
| `scripts/ci/test_orgavela_pgp05_synthetic_snapshot.py` | 10255 | – | – | 1 | ja |  |

## Zugehörige Dateien außerhalb von `scripts/` und `bin/`

| Datei | Größe (B) | Referenziert von | Nur Backup-Pipeline? |
|---|---|---|---|
| `.github/backup/orgavela-backup-candidate-public.asc` | 587 | scripts/ci/test-orgavela-pgpony-public-key.sh, production_backup/crypto.py, 3 weitere Backup-Skripte, 4 Doku-Dateien | ja |
| `.github/backup/orgavela-pgpony-candidate-policy.json` | 3386 | dieselben Backup-Skripte und Doku-Dateien | ja |
| `.github/audit-requests/orgavela-readonly.json` | 123 | `orgavela-readonly-audit.yml` (Push auf diese Datei löst den Audit aus) | nein – aktueller Inhalt: `operation: backup-preflight`, Request-ID vom 2026-10-12 |

## Nur auf Branches vorhandene Skripte (nicht Teil dieser Tabelle)

- `scripts/evaluation/composer-prime.py`, `scripts/evaluation/uop-itest.sh`: Commit 14a1f08 auf dem Sitzungsbranch claude/dreamy-goodall-tybmph (während dieser Inventur gepusht, noch nicht in main).
- `scripts/testing/m3-ci-workbench.py`: nur auf docs/m3-review-handoff-20261106. `scripts/staging-probe.mjs`: vom Workflow `uop-staging.yml` auf dem M6/P4-Stapel referenziert.
