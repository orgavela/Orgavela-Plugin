# Archiv 2026

Eingefrorene Planstände und das frühere Arbeitsprotokoll. Diese Dateien wurden mit der Freigabe der Roadmap am 14.12.2026 (Entscheidung D3) hierher verschoben und werden nicht mehr fortgeschrieben. **Sie sind keine Arbeitsanweisung und keine Statusquelle.** Gültig sind die [Roadmap](../../ROADMAP.md), der [Status](../../STATUS.md) und die [Entscheidungen](../../ENTSCHEIDUNGEN.md).

| Datei | Was sie war | Abgelöst durch |
|---|---|---|
| `V1_ACCEPTANCE_PLAN.md` | normativer Masterplan mit 71 Paketen, O01–O12, W0–W7, R01–R18 | Roadmap |
| `V1_MASTER_PLAN.md` | erläuternde Roadmap dazu | Roadmap |
| `V1_PROGRESS.json` | Zählquelle „62 von 71 implementiert“ | `docs/status.json` mit Stufen je Paket |
| `V1_STATUS.md` | Statusbericht | Status |
| `V1_ACCEPTANCE_MATRIX.md` | Testfälle zu den Freigabeprüfungen R01–R18 | Roadmap, Abschnitt 6; Status |
| `ASSISTANT_WORK_LOG.md` | Arbeitsprotokoll vom 12.10. bis 14.12.2026 | Pull Requests, Änderungsprotokoll, Abnahmeberichte, Entscheidungen |
| `O01_O12_EXIT_GATES.json`, `O01_O12_EXIT_PLAN_2026-11-05.md` | Betriebspunkte O01–O12 | Roadmap 0.2.0 und 0.9.0 |
| `O04_WP_CRON_VISITOR_MODE_2026-11-05.md` | Untersuchung der Zeitsteuerung auf der Seite vor dem Reset | Bestandsaufnahme E6, Roadmap 0.9-A |
| `W0_BASELINE_AND_RECOVERY.md`, `W0_ORGAVELA_READ_ONLY_AUDIT_2026-10-12.md` | Ausgangslage und Lese-Prüfung der Seite vor dem Reset | Bestandsaufnahme E6 |
| `o09-circleci-org-migration-runbook.md` | Anleitung für CircleCI, das nicht mehr benutzt wird | – |
| `orgavela-utf8mb4-recovery.md` | Anleitung zur Zeichensatz-Korrektur auf der früheren Instanz bei WordPress.com (archiviert am 15.12.2026) | – |

Hinweise zum Lesen:

- Die alten Zahlen (62 von 71, M0–M7 0 von 8, P4 0 von 4, R01–R18 0 von 18) gehören zu einem Zählmodell, das nicht mehr gilt. Was aus den alten Paketnummern geworden ist, steht in der Roadmap, Abschnitt 5.
- Verweise innerhalb der archivierten Dateien sind nicht nachgeführt. Viele zeigen auf Dateien, die es nicht mehr gibt, auf frühere Pfade oder auf den früheren Namen des Repositorys.
- Der zugehörige Prüf-Workflow (`orgavela-operations-closeout-gate`) und sein Skript sind mit dem Archivieren entfernt worden; letzter Stand davor: `f2993b4`.
